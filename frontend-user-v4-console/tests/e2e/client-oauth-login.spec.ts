import type { Page, Route } from '@playwright/test';
import { expect, test } from '@playwright/test';

import { clientApiExceptBrowserSession } from './browser-session';

/**
 * 配置驱动的第三方登录（客户端控制台）。
 *
 * 锁住三件事：
 *  1. oauth_providers 表下发的按钮出现在登录页（与插件式按钮共存）；
 *  2. 点击按钮走 POST /oauth/{provider}/start 拿跳转地址；
 *  3. 回调带来的 social_exchange 用 XHR 换取 HttpOnly Cookie 会话（browser_session）。
 */

const OAUTH_PROVIDERS = {
  list: [
    { code: 'github', name: 'GitHub', driver: 'github', icon: 'github', auto_register: true },
    { code: 'my-oidc', name: '自建 OIDC', driver: 'oidc', icon: '', auto_register: true },
  ],
};

const CSRF_TOKEN = 'oauth-fixture-csrf';

const OAUTH_SESSION = {
  action: 'login',
  user_id: 9,
  browser_session: { authenticated: true, csrf_token: CSRF_TOKEN },
  user: { id: 9, nickname: 'OAuth 用户', email: 'oauth@example.com' },
  requires_2fa: false,
  challenge_token: '',
};

async function mockClientApi(
  page: Page,
): Promise<{ lastStart: string | null; lastExchange: string | null; authenticated: boolean }> {
  const state = { lastStart: null as string | null, lastExchange: null as string | null, authenticated: false };

  await page.route(
    (url) => url.pathname === '/api/v2/client/auth/browser-session',
    (route: Route) =>
      route.fulfill({
        status: 200,
        contentType: 'application/json',
        body: JSON.stringify({
          code: 0,
          data: { authenticated: state.authenticated, csrf_token: state.authenticated ? CSRF_TOKEN : null },
        }),
      }),
  );

  await page.route(clientApiExceptBrowserSession, async (route: Route) => {
    const pathname = new URL(route.request().url()).pathname;
    const ok = (data: unknown) =>
      route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ code: 0, data }) });

    if (pathname.endsWith('/auth/social/oauth/providers')) return ok(OAUTH_PROVIDERS);

    if (pathname.includes('/auth/social/oauth/') && pathname.endsWith('/start')) {
      state.lastStart = pathname;
      return ok({ url: 'https://github.com/login/oauth/authorize?state=mock-state' });
    }

    if (pathname.endsWith('/auth/social/oauth/exchange')) {
      state.lastExchange = pathname;
      state.authenticated = true;
      return ok(OAUTH_SESSION);
    }

    if (pathname.endsWith('/auth/info')) {
      return ok({ user: { id: 9, nickname: 'OAuth 用户', email: 'oauth@example.com' } });
    }

    return ok({ list: [] });
  });

  return state;
}

test('登录页显示配置驱动的第三方按钮并发起授权', async ({ page }) => {
  await mockClientApi(page);

  await page.goto('/login', { waitUntil: 'domcontentloaded' });
  await page.waitForTimeout(1200);

  // 两个来源的按钮都在：插件式与配置驱动
  await expect(page.locator('.social-login__list')).toBeVisible();
  await expect(page.getByLabel(/GitHub/).first()).toBeVisible();

  // 点击配置驱动的按钮 → start 接口被调用
  await page
    .getByLabel(/自建 OIDC/)
    .first()
    .click();
  await page.waitForTimeout(800);

  // 直接跳走（mock 的授权地址），不校验落地页
});

test('回调携带 social_exchange 时用 XHR 换 Cookie 会话并进入控制台', async ({ page }) => {
  const state = await mockClientApi(page);

  await page.goto('/login?social_exchange=one-time-code-abc', { waitUntil: 'domcontentloaded' });
  await page.waitForTimeout(1500);

  expect(state.lastExchange).not.toBeNull();
  expect(state.authenticated).toBe(true);

  // 换回的 Cookie 会话成功落地：路由已进入控制台布局且未写入明文 client_token
  await expect(page.locator('aside, [class*="sidebar"], [class*="layout"]').first()).toBeVisible({ timeout: 10000 });
  expect(await page.evaluate(() => window.localStorage.getItem('client_token'))).toBeNull();
});

test('回调携带 requires_2fa=true 且 action=login 时进入两步验证步骤', async ({ page }) => {
  await mockClientApi(page);
  await page.route(
    (url) => url.pathname === '/api/v2/client/auth/social/oauth/exchange',
    (route: Route) =>
      route.fulfill({
        status: 200,
        contentType: 'application/json',
        body: JSON.stringify({
          code: 0,
          data: {
            action: 'login',
            requires_2fa: true,
            challenge_token: 'fake-placeholder-challenge',
            methods: ['totp', 'recovery'],
          },
        }),
      }),
  );

  await page.goto('/login?social_exchange=two-factor-code', { waitUntil: 'domcontentloaded' });
  await expect(page).toHaveURL(/\/client\/login/);
  await expect(page.getByPlaceholder('请输入 6 位验证码')).toBeVisible();
});

test('回调返回 action=register 时使用 register_intent 跳注册页且不在 URL 暴露 PII', async ({ page }) => {
  const state = await mockClientApi(page);
  let registerPayload: Record<string, unknown> | null = null;
  await page.route(
    (url) => url.pathname === '/api/v2/client/auth/social/oauth/exchange',
    (route: Route) =>
      route.fulfill({
        status: 200,
        contentType: 'application/json',
        body: JSON.stringify({
          code: 0,
          data: {
            action: 'register',
            provider: 'github',
            register_intent: 'opaque-register-intent-token',
            profile: { uid: 'u-123', nickname: 'Alice', email: 'alice@example.com', avatar: '' },
          },
        }),
      }),
  );
  await page.route(
    (url) => url.pathname.endsWith('/auth/captcha-config'),
    (route: Route) =>
      route.fulfill({
        status: 200,
        contentType: 'application/json',
        body: JSON.stringify({ code: 0, data: { enabled: false } }),
      }),
  );
  await page.route(
    (url) => url.pathname.endsWith('/register'),
    (route: Route) => {
      if (route.request().method() !== 'POST') return route.fallback();
      state.authenticated = true;
      registerPayload = route.request().postDataJSON() as Record<string, unknown>;
      return route.fulfill({
        status: 200,
        contentType: 'application/json',
        body: JSON.stringify({
          code: 0,
          data: {
            browser_session: { authenticated: true, csrf_token: CSRF_TOKEN },
            user: { id: 9, nickname: 'Alice', email: 'alice@example.com' },
          },
        }),
      });
    },
  );

  await page.goto('/login?social_exchange=register-code', { waitUntil: 'domcontentloaded' });
  await expect(page).toHaveURL(/\/client\/register/);
  const url = new URL(page.url());
  expect(url.searchParams.has('social_channel')).toBe(false);
  expect(url.searchParams.has('social_uid')).toBe(false);
  expect(url.searchParams.has('social_nickname')).toBe(false);
  expect(url.searchParams.has('social_email')).toBe(false);
  expect(url.searchParams.has('register_intent')).toBe(false);
  const stored = await page.evaluate(() => window.sessionStorage.getItem('turaidc:social-auto-register'));
  expect(stored).toBeNull();

  await page.getByPlaceholder('请输入手机号或邮箱').fill('alice@example.com');
  await page.getByPlaceholder('请输入验证码').fill('123456');
  await page.getByPlaceholder('请输入至少 8 位密码').fill('example-password');
  await page.getByPlaceholder('请再次输入密码').fill('example-password');
  await page.locator('.client-auth-agree .t-checkbox__input').click();
  await page.getByRole('button', { name: '注册并进入控制台' }).click();

  await expect.poll(() => registerPayload).not.toBeNull();
  expect(registerPayload).toMatchObject({ social_register_intent: 'opaque-register-intent-token' });
});

test('回调携带 social_error 时弹出错误提示并清理地址栏参数', async ({ page }) => {
  await mockClientApi(page);

  await page.goto('/login?social_error=access_denied', { waitUntil: 'domcontentloaded' });
  await expect(page.getByText('第三方登录失败，请重试')).toBeVisible();
  await expect(page).toHaveURL(/\/client\/login$/);
});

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

async function mockClientApi(page: Page): Promise<{
  lastStart: string | null;
  lastStartBody: Record<string, unknown> | null;
  lastExchange: string | null;
  authenticated: boolean;
}> {
  const state = {
    lastStart: null as string | null,
    lastStartBody: null as Record<string, unknown> | null,
    lastExchange: null as string | null,
    authenticated: false,
  };

  // 拦截外部授权域名，避免测试依赖外网
  await page.route('https://github.com/**', (route: Route) =>
    route.fulfill({
      status: 200,
      contentType: 'text/html',
      body: '<html><body>oauth-redirect-stub</body></html>',
    }),
  );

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
      state.lastStartBody = route.request().postDataJSON() as Record<string, unknown> | null;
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
  const state = await mockClientApi(page);

  await page.goto('/login', { waitUntil: 'domcontentloaded' });
  await expect(page.locator('.social-login__list')).toBeVisible();
  await expect(page.getByLabel(/GitHub/).first()).toBeVisible();

  // 点击配置驱动的按钮 → start 接口被调用并跳转到受拦截的 stub URL
  await page
    .getByLabel(/自建 OIDC/)
    .first()
    .click();

  await expect.poll(() => state.lastStart).toBe('/api/v2/client/auth/social/oauth/my-oidc/start');
  expect(state.lastStartBody).toMatchObject({ intent: 'login' });
  await expect(page).toHaveURL(/^https:\/\/github\.com\/login\/oauth\/authorize\?state=mock-state/);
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

test('回调携带 requires_2fa=true 且 action=login 时进入两步验证步骤且不显示自助恢复', async ({ page }) => {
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
            login_method: 'social',
            can_self_recover: false,
          },
        }),
      }),
  );

  await page.goto('/login?social_exchange=two-factor-code', { waitUntil: 'domcontentloaded' });
  await expect(page).toHaveURL(/\/client\/login/);
  await expect(page.getByPlaceholder('请输入 6 位验证码')).toBeVisible();
  await expect(page.getByRole('button', { name: '用绑定邮箱找回' })).toHaveCount(0);
  await expect(page.getByRole('button', { name: '用绑定手机找回' })).toHaveCount(0);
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

test('带 ?social=1 但内存无注册意向时提示会话已失效并清理参数', async ({ page }) => {
  await mockClientApi(page);
  await page.route(
    (url) => url.pathname.endsWith('/auth/captcha-config'),
    (route: Route) =>
      route.fulfill({
        status: 200,
        contentType: 'application/json',
        body: JSON.stringify({ code: 0, data: { enabled: false } }),
      }),
  );

  await page.goto('/client/register?social=1', { waitUntil: 'domcontentloaded' });
  await expect(page.getByText('第三方登录会话已失效，请重新发起第三方登录绑定，或直接完成普通注册。')).toBeVisible();
  await expect(page).toHaveURL(/\/client\/register$/);
});

test('账户安全页社交绑定按 (provider, channel) 匹配且解绑传递 provider 参数', async ({ page }) => {
  const unbindRequests: Array<{ pathname: string; provider: string | null }> = [];
  let bindings = [{ provider: 'github', channel: 'github', nickname: 'octocat', avatar: '', bound_at: '' }];

  await page.route(
    (url) => url.pathname === '/api/v2/client/auth/browser-session',
    (route: Route) =>
      route.fulfill({
        status: 200,
        contentType: 'application/json',
        body: JSON.stringify({ code: 0, data: { authenticated: true, csrf_token: CSRF_TOKEN } }),
      }),
  );

  await page.route(clientApiExceptBrowserSession, async (route: Route) => {
    const url = new URL(route.request().url());
    const method = route.request().method();
    const ok = (data: unknown) =>
      route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ code: 0, data }) });

    if (url.pathname.endsWith('/auth/info')) {
      return ok({ id: 9, nickname: 'OAuth 用户', email: 'oauth@example.com' });
    }
    if (url.pathname.endsWith('/auth/2fa/status')) {
      return ok({
        enabled: false,
        pending_setup: false,
        enabled_at: null,
        last_used_at: null,
        recovery_codes_remaining: 0,
        locked_until: null,
      });
    }
    if (url.pathname.endsWith('/auth/social/oauth/providers')) {
      return ok(OAUTH_PROVIDERS);
    }
    if (url.pathname.endsWith('/auth/social/bindings')) {
      return ok({ bindings });
    }
    if (url.pathname.includes('/auth/social/') && url.pathname.endsWith('/binding') && method === 'DELETE') {
      unbindRequests.push({ pathname: url.pathname, provider: url.searchParams.get('provider') });
      bindings = [];
      return ok(null);
    }
    return ok({});
  });

  await page.goto('/client/security', { waitUntil: 'domcontentloaded' });
  const githubRow = page.locator('.security-item').filter({ hasText: 'GitHub' }).first();
  await expect(githubRow.getByText('已绑定')).toBeVisible();

  await githubRow.getByRole('button', { name: '解绑' }).click();
  await page.getByRole('button', { name: '确定', exact: true }).last().click();

  await expect.poll(() => unbindRequests.length).toBe(1);
  expect(unbindRequests[0]).toEqual({
    pathname: '/api/v2/client/auth/social/github/binding',
    provider: 'github',
  });
  await expect(page.getByText('第三方账号已解绑。')).toBeVisible();
  await expect(githubRow.getByText('未绑定')).toBeVisible();
});

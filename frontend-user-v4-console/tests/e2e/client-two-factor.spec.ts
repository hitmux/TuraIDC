import type { Page, Route } from '@playwright/test';
import { expect, test } from '@playwright/test';

import { clientApiExceptBrowserSession, mockClientBrowserSession } from './browser-session';

/**
 * 客户端控制台两步验证登录。
 *
 * 覆盖密码登录被拦、验证码登录被拦、以及「未完成 2FA 之前不得建立会话」这条不变量。
 */
const ACCOUNT = 'two-factor@example.com';
const PASSWORD = 'Temp@123456';
const CSRF_TOKEN = 'two-factor-client-csrf';
const CHALLENGE = 'challenge-token-for-client';

const USER = {
  id: 7,
  email: ACCOUNT,
  phone: '',
  nickname: 'Two Factor Client',
  display_name: 'Two Factor Client',
  status: 1,
  cash_balance: '0.00',
  credit_limit: '0.00',
};

interface MockOptions {
  requireTwoFactor: boolean;
  calls?: string[];
}

interface SessionState {
  authenticated: boolean;
}

async function mockClientApi(page: Page, options: MockOptions): Promise<SessionState> {
  const session: SessionState = { authenticated: false };

  await page.route(
    (url) => url.pathname === '/api/v2/client/auth/browser-session',
    (route: Route) =>
      route.fulfill({
        contentType: 'application/json',
        body: JSON.stringify({
          code: 0,
          data: {
            authenticated: session.authenticated,
            csrf_token: session.authenticated ? CSRF_TOKEN : null,
          },
        }),
      }),
  );

  await page.route(clientApiExceptBrowserSession, async (route: Route) => {
    const url = new URL(route.request().url());
    options.calls?.push(url.pathname);

    const respond = (data: unknown) =>
      route.fulfill({
        contentType: 'application/json',
        body: JSON.stringify({ code: 0, data, message: 'ok' }),
      });

    if (url.pathname.endsWith('/auth/captcha-config')) {
      return respond({ enabled: false });
    }

    if (url.pathname.endsWith('/login/2fa')) {
      const body = route.request().postDataJSON() as { challenge_token?: string } | null;
      if (body?.challenge_token !== CHALLENGE) {
        return route.fulfill({
          status: 410,
          contentType: 'application/json',
          body: JSON.stringify({ code: 41000, data: { message: '验证会话已过期，请重新登录' } }),
        });
      }
      session.authenticated = true;
      return respond({
        browser_session: { authenticated: true, csrf_token: CSRF_TOKEN },
        user: USER,
      });
    }

    if (url.pathname.endsWith('/client/login') || url.pathname.endsWith('/auth/login-by-code')) {
      if (options.requireTwoFactor) {
        const isPasswordLogin = url.pathname.endsWith('/client/login');
        return respond({
          requires_2fa: true,
          challenge_token: CHALLENGE,
          methods: ['totp', 'recovery'],
          login_method: isPasswordLogin ? 'password' : 'code',
          can_self_recover: isPasswordLogin,
          expires_at: new Date(Date.now() + 300_000).toISOString(),
          expires_in: 300,
        });
      }
      session.authenticated = true;
      return respond({
        browser_session: { authenticated: true, csrf_token: CSRF_TOKEN },
        user: USER,
      });
    }

    if (url.pathname.endsWith('/auth/info')) {
      return respond(USER);
    }

    return respond({});
  });

  return session;
}

/** 确保明文 client_token 不出现在可读 cookie 或 localStorage 中（HttpOnly Cookie 会话红线） */
const hasPlaintextToken = (page: Page) =>
  page.evaluate(() => {
    const inCookie = document.cookie.split('; ').some((segment) => segment.startsWith('client_token='));
    const inStorage = window.localStorage.getItem('client_token') !== null;
    return inCookie || inStorage;
  });

test('密码登录返回 requires_2fa 时进入验证码步骤并建立正式会话', async ({ page }) => {
  const calls: string[] = [];
  const session = await mockClientApi(page, { requireTwoFactor: true, calls });

  await page.goto('/client/login', { waitUntil: 'domcontentloaded' });
  await page.getByPlaceholder('请输入手机号或邮箱').fill(ACCOUNT);
  await page.getByPlaceholder('请输入登录密码').fill(PASSWORD);
  await page.getByRole('button', { name: '登录', exact: true }).click();

  // 停在第二步，没有离开登录页
  await expect(page.getByPlaceholder('请输入 6 位验证码')).toBeVisible();
  await expect(page).toHaveURL(/\/client\/login/);
  expect(session.authenticated).toBe(false);
  expect(await hasPlaintextToken(page)).toBe(false);

  await page.getByPlaceholder('请输入 6 位验证码').fill('123456');
  await page.getByRole('button', { name: '验证并登录' }).click();

  await expect(page).not.toHaveURL(/\/client\/login/);
  expect(calls.some((path) => path.endsWith('/login/2fa'))).toBe(true);
  expect(session.authenticated).toBe(true);
  expect(await hasPlaintextToken(page)).toBe(false);
});

test('验证码登录同样被两步验证拦住', async ({ page }) => {
  const calls: string[] = [];
  const session = await mockClientApi(page, { requireTwoFactor: true, calls });

  await page.goto('/client/login', { waitUntil: 'domcontentloaded' });
  // 切到验证码登录页签
  await page.getByText('验证码登录', { exact: true }).click();
  await page.getByPlaceholder('请输入已注册的手机号或邮箱').fill(ACCOUNT);
  await page.getByPlaceholder('请输入验证码').fill('123456');
  await page.getByRole('button', { name: '登录', exact: true }).click();

  // 发码登录通过后同样进入 2FA 步骤，且尚未建立会话，并且不得展示自助恢复入口
  await expect(page.getByRole('button', { name: '验证并登录' })).toBeVisible();
  await expect(page.getByRole('button', { name: '用绑定邮箱找回' })).toHaveCount(0);
  await expect(page.getByRole('button', { name: '用绑定手机找回' })).toHaveCount(0);
  expect(session.authenticated).toBe(false);
  expect(await hasPlaintextToken(page)).toBe(false);
});

test('第二步支持恢复码，并展示恢复码输入框', async ({ page }) => {
  await mockClientApi(page, { requireTwoFactor: true });

  await page.goto('/client/login', { waitUntil: 'domcontentloaded' });
  await page.getByPlaceholder('请输入手机号或邮箱').fill(ACCOUNT);
  await page.getByPlaceholder('请输入登录密码').fill(PASSWORD);
  await page.getByRole('button', { name: '登录', exact: true }).click();

  await expect(page.getByPlaceholder('请输入 6 位验证码')).toBeVisible();
  await page.getByRole('button', { name: '用恢复码登录' }).click();
  await expect(page.getByPlaceholder('请输入一个未使用的恢复码')).toBeVisible();

  // 退回密码表单
  await page.getByRole('button', { name: '返回重新登录' }).click();
  await expect(page.getByPlaceholder('请输入登录密码')).toBeVisible();
});

test('进入自助恢复模式时隐藏主 TOTP 提交按钮', async ({ page }) => {
  await mockClientApi(page, { requireTwoFactor: true });

  await page.goto('/client/login', { waitUntil: 'domcontentloaded' });
  await page.getByPlaceholder('请输入手机号或邮箱').fill(ACCOUNT);
  await page.getByPlaceholder('请输入登录密码').fill(PASSWORD);
  await page.getByRole('button', { name: '登录', exact: true }).click();

  await expect(page.getByRole('button', { name: '验证并登录' })).toBeVisible();
  await page.getByRole('button', { name: '用绑定邮箱找回' }).click();
  await expect(page.getByRole('button', { name: '验证并登录' })).toBeHidden();
  await expect(page.getByRole('button', { name: '返回重新登录' })).toBeVisible();
});

test('账户安全页展示两步验证入口并能打开设置弹窗', async ({ page }) => {
  await mockClientBrowserSession(page);

  await page.route(clientApiExceptBrowserSession, async (route: Route) => {
    const url = new URL(route.request().url());
    const respond = (data: unknown) =>
      route.fulfill({ contentType: 'application/json', body: JSON.stringify({ code: 0, data, message: 'ok' }) });

    if (url.pathname.endsWith('/auth/2fa/status')) {
      return respond({
        enabled: false,
        pending_setup: false,
        enabled_at: null,
        last_used_at: null,
        recovery_codes_remaining: 0,
        locked_until: null,
      });
    }

    if (url.pathname.endsWith('/auth/info')) {
      return respond(USER);
    }

    return respond({});
  });

  await page.goto('/client/security', { waitUntil: 'domcontentloaded' });

  // 弹窗未打开时标题也在 DOM 里（隐藏），所以按安全项容器定位而不是全局文本
  const twoFactorItem = page.locator('.security-item').filter({ hasText: '两步验证' }).first();

  await expect(twoFactorItem).toBeVisible();
  // 通行密钥本期只做占位：入口可见，但明确标「即将上线」
  await expect(page.locator('.security-item').filter({ hasText: '通行密钥' }).first()).toBeVisible();

  await twoFactorItem.getByRole('button', { name: '管理', exact: true }).click();
  await expect(page.getByText('当前状态', { exact: true })).toBeVisible();
  await expect(page.getByRole('button', { name: '开始绑定验证器' })).toBeVisible();
});

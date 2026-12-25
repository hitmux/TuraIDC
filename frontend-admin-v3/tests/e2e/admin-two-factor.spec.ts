import type { Page, Route } from '@playwright/test';
import { expect, test } from '@playwright/test';

import { adminApiExceptBrowserSession } from './browser-session';

/**
 * 管理端两步验证登录。
 *
 * 关键断言不是「能登进去」，而是「后端说需要 2FA 时，前端绝不能在挑战阶段建立会话」：
 * 这条路径一旦写错，2FA 就只是装饰——路由守卫会直接放行。
 */
const ACCOUNT = 'admin-2fa';
const PASSWORD = 'Temp@123456';
const CSRF_TOKEN = 'two-factor-admin-csrf';
const CHALLENGE = 'challenge-token-for-test';

interface MockOptions {
  requireTwoFactor: boolean;
  calls?: string[];
}

interface SessionState {
  authenticated: boolean;
}

async function mockAuthApi(page: Page, options: MockOptions): Promise<SessionState> {
  const admin = { id: 1, username: ACCOUNT, nickname: ACCOUNT, permissions: ['*'], role: 'super_admin' };
  const session: SessionState = { authenticated: false };

  await page.route(
    (url) => url.pathname === '/api/v2/admin/auth/browser-session',
    (route: Route) => {
      return route.fulfill({
        contentType: 'application/json',
        body: JSON.stringify({
          code: 0,
          data: {
            authenticated: session.authenticated,
            csrf_token: session.authenticated ? CSRF_TOKEN : null,
          },
        }),
      });
    },
  );

  await page.route(adminApiExceptBrowserSession, async (route: Route) => {
    const url = new URL(route.request().url());
    options.calls?.push(url.pathname);

    const respond = (data: unknown, status = 200) =>
      route.fulfill({
        status,
        contentType: 'application/json',
        body: JSON.stringify({ code: status === 200 ? 0 : 42200, data, message: 'ok' }),
      });

    // 顺序很重要：/login/2fa 也包含 /login 片段
    if (url.pathname.endsWith('/login/2fa')) {
      const body = route.request().postDataJSON() as { challenge_token?: string; code?: string } | null;
      if (body?.challenge_token !== CHALLENGE) {
        return respond({ message: '验证会话已过期' }, 410);
      }
      session.authenticated = true;
      return respond({
        browser_session: { authenticated: true, csrf_token: CSRF_TOKEN },
        admin,
        features: {},
      });
    }

    if (url.pathname.endsWith('/login')) {
      if (options.requireTwoFactor) {
        return respond({
          requires_2fa: true,
          challenge_token: CHALLENGE,
          methods: ['totp', 'recovery'],
          expires_at: new Date(Date.now() + 300_000).toISOString(),
          expires_in: 300,
        });
      }
      session.authenticated = true;
      return respond({
        browser_session: { authenticated: true, csrf_token: CSRF_TOKEN },
        admin,
        features: {},
      });
    }

    if (url.pathname.endsWith('/auth/info')) {
      return respond({ admin, features: {} });
    }

    return respond({});
  });

  // 登录页提交前会拉人机验证配置；不 mock 会穿透到不存在的本地 API，拖慢首屏
  await page.route('**/api/v2/client/auth/captcha-config**', async (route: Route) => {
    await route.fulfill({
      contentType: 'application/json',
      body: JSON.stringify({ code: 0, data: { enabled: false } }),
    });
  });

  return session;
}

async function submitCredentials(page: Page) {
  await page.goto('/admin/login', { waitUntil: 'domcontentloaded' });

  const accountInput = page.getByPlaceholder('请输入管理员账号');
  const passwordInput = page.getByPlaceholder('请输入密码');
  await accountInput.fill(ACCOUNT);
  await passwordInput.fill(PASSWORD);
  // 多个 spec 并发时 dev server 编译忙，fill 之后 v-model 可能还没同步：
  // 先确认两个输入框真的带值再提交，否则表单校验会拦住请求、用例随机变红。
  await expect(accountInput).toHaveValue(ACCOUNT);
  await expect(passwordInput).toHaveValue(PASSWORD);
  await page.getByRole('button', { name: '登录', exact: true }).click();
}

/** 确保明文 admin_token 不出现在可读 cookie 或 localStorage 中（HttpOnly Cookie 会话红线） */
const hasPlaintextToken = (page: Page) =>
  page.evaluate(() => {
    const inCookie = document.cookie.split('; ').some((segment) => segment.startsWith('admin_token='));
    const inStorage = window.localStorage.getItem('admin_token') !== null;
    return inCookie || inStorage;
  });

test('需要两步验证时先进入验证码步骤，输码后才建立正式会话', async ({ page }) => {
  const calls: string[] = [];
  const session = await mockAuthApi(page, { requireTwoFactor: true, calls });

  await submitCredentials(page);

  // 停在第二步：密码表单已被验证码表单替换
  await expect(page.getByPlaceholder('请输入 6 位验证码')).toBeVisible();
  await expect(page.getByRole('button', { name: '验证并登录' })).toBeVisible();
  await expect(page).toHaveURL(/\/admin\/login/);

  // 最关键的断言：挑战阶段绝不能建立会话，也不能落任何明文 token
  expect(session.authenticated).toBe(false);
  expect(await hasPlaintextToken(page)).toBe(false);

  await page.getByPlaceholder('请输入 6 位验证码').fill('123456');
  await page.getByRole('button', { name: '验证并登录' }).click();

  await expect(page).not.toHaveURL(/\/admin\/login/);
  expect(calls.some((path) => path.endsWith('/login/2fa'))).toBe(true);
  expect(session.authenticated).toBe(true);
  expect(await hasPlaintextToken(page)).toBe(false);
});

test('未开启两步验证时保持原有一步登录', async ({ page }) => {
  const calls: string[] = [];
  const session = await mockAuthApi(page, { requireTwoFactor: false, calls });

  await submitCredentials(page);

  await expect(page).not.toHaveURL(/\/admin\/login/);
  // 一步登录不应触碰 2FA 端点
  expect(calls.some((path) => path.endsWith('/login/2fa'))).toBe(false);
  expect(session.authenticated).toBe(true);
  expect(await hasPlaintextToken(page)).toBe(false);
});

test('第二步可以切换到恢复码输入，也能退回密码登录', async ({ page }) => {
  const session = await mockAuthApi(page, { requireTwoFactor: true });

  await submitCredentials(page);
  await expect(page.getByPlaceholder('请输入 6 位验证码')).toBeVisible();

  // 「用恢复码登录」是 t-link（渲染成 <a>），不是 button
  await page.getByText('用恢复码登录', { exact: true }).click();
  await expect(page.getByPlaceholder('请输入一个未使用的恢复码')).toBeVisible();

  // 退回第一步：密码表单回来，且仍未建立会话
  await page.getByText('返回重新登录', { exact: true }).click();
  await expect(page.getByPlaceholder('请输入密码')).toBeVisible();
  expect(session.authenticated).toBe(false);
  expect(await hasPlaintextToken(page)).toBe(false);
});

test('顶栏下拉的两步验证入口经密码二次验证后展示绑定二维码', async ({ page }) => {
  await mockAuthApi(page, { requireTwoFactor: false });
  const setupPayloads: Array<Record<string, unknown> | null> = [];

  // 设置弹窗自己的接口：状态 → 未开启；开始绑定 → 校验密码并返回密钥与恢复码
  await page.route('**/api/v2/admin/auth/2fa/**', async (route: Route) => {
    const url = new URL(route.request().url());
    const respond = (data: unknown) =>
      route.fulfill({ contentType: 'application/json', body: JSON.stringify({ code: 0, data, message: 'ok' }) });

    if (url.pathname.endsWith('/2fa/status')) {
      return respond({
        enabled: false,
        pending_setup: false,
        enabled_at: null,
        last_used_at: null,
        recovery_codes_remaining: 0,
        locked_until: null,
      });
    }

    if (url.pathname.endsWith('/2fa/setup')) {
      setupPayloads.push(route.request().postDataJSON() as Record<string, unknown> | null);
      return respond({
        secret: 'JBSWY3DPEHPK3PXP',
        otpauth_uri: 'otpauth://totp/TuraIDC:admin-2fa?secret=JBSWY3DPEHPK3PXP&issuer=TuraIDC&digits=6&period=30',
        recovery_codes: ['ABCDE12345', 'FGHJK67890'],
        setup_token: 'setup-token-for-test',
        expires_in: 600,
      });
    }

    return respond({});
  });

  await submitCredentials(page);
  await expect(page).not.toHaveURL(/\/admin\/login/);

  await page.locator('.header-user-btn').click();
  // 下拉项由 t-dropdown teleport 到 body，且同类文本可能出现多份（含隐藏的测量节点），
  // 直接 getByText 会撞 strict mode 违规，这里按容器类名 + 文本定位第一项。
  await page.locator('.t-dropdown__item').filter({ hasText: '两步验证' }).first().click();

  await expect(page.getByText('当前状态', { exact: true })).toBeVisible();
  await expect(page.getByText('未开启', { exact: true })).toBeVisible();

  await page.getByRole('button', { name: '开始绑定验证器' }).click();

  // 先输入当前登录密码（验证不裁切前后空格）
  const passwordInput = page.getByPlaceholder('请输入当前登录密码');
  await expect(passwordInput).toBeVisible();
  await passwordInput.fill(' Temp@123456 ');
  await page.getByRole('button', { name: '验证并继续' }).click();

  // 绑定面板：密钥、恢复码、确认勾选都在，且密码原样提交
  await expect(page.getByText('JBSWY3DPEHPK3PXP', { exact: true })).toBeVisible();
  await expect(page.getByText('ABCDE12345', { exact: true })).toBeVisible();
  await expect(page.getByText('我已妥善保存恢复码', { exact: true })).toBeVisible();
  expect(setupPayloads).toEqual([{ password: ' Temp@123456 ' }]);
});

test('关闭两步验证后仅清理本地会话并跳转登录页，不重复请求 logout', async ({ page }) => {
  const calls: string[] = [];
  await mockAuthApi(page, { requireTwoFactor: false, calls });
  const disablePayloads: Array<Record<string, unknown> | null> = [];

  await page.route('**/api/v2/admin/auth/2fa/**', async (route: Route) => {
    const url = new URL(route.request().url());
    const respond = (data: unknown) =>
      route.fulfill({ contentType: 'application/json', body: JSON.stringify({ code: 0, data, message: 'ok' }) });

    if (url.pathname.endsWith('/2fa/status')) {
      return respond({
        enabled: true,
        pending_setup: false,
        enabled_at: '2026-12-20 10:00:00',
        last_used_at: null,
        recovery_codes_remaining: 8,
        locked_until: null,
      });
    }

    if (url.pathname.endsWith('/2fa/disable')) {
      disablePayloads.push(route.request().postDataJSON() as Record<string, unknown> | null);
      return respond({ ok: true });
    }

    return respond({});
  });

  await submitCredentials(page);
  await expect(page).not.toHaveURL(/\/admin\/login/);

  await page.locator('.header-user-btn').click();
  await page.locator('.t-dropdown__item').filter({ hasText: '两步验证' }).first().click();

  await expect(page.getByText('已开启', { exact: true })).toBeVisible();
  await page.getByRole('button', { name: '关闭两步验证' }).click();
  await page.getByPlaceholder('请输入当前登录密码').fill(' Temp@123456 ');
  await page.getByPlaceholder('请输入验证器 App 上的 6 位验证码').fill('654321');
  await page.getByRole('button', { name: '关闭两步验证' }).click();

  await expect(page).toHaveURL(/\/admin\/login/);
  expect(disablePayloads).toEqual([{ password: ' Temp@123456 ', code: '654321' }]);
  expect(calls.some((path) => path.endsWith('/auth/logout'))).toBe(false);
});

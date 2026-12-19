import type { Page, Route } from '@playwright/test';
import { expect, test } from '@playwright/test';

import { clientApiExceptBrowserSession } from './browser-session';

/**
 * 第三方登录入口（登录页）。
 *
 * 锁三件事：
 *  1. 后端下发渠道时按渠道渲染按钮，未下发时整块不出现（不能出现点了就报错的死按钮）；
 *  2. 图标必须是官方品牌图形（simple-icons 的 SVG path 或 TDesign 图标组件），
 *     不是手绘的字符/色块——用户明确要求用图标库或官方 SVG；
 *  3. 点击后向后端要跳转地址（前端不自己拼聚合服务 URL）。
 */

const PROVIDERS_WITH_TWO = {
  providers: [
    { provider: 'rainbow', channel: 'qq', label: 'QQ' },
    { provider: 'rainbow', channel: 'wx', label: '微信' },
  ],
  auto_register: false,
};

async function mockProviders(page: Page, payload: unknown) {
  await page.route('**/api/v2/client/auth/social/providers*', async (route: Route) => {
    await route.fulfill({
      status: 200,
      contentType: 'application/json',
      body: JSON.stringify({ code: 0, data: payload }),
    });
  });
}

test.describe('登录页第三方登录入口', () => {
  test('后端未下发渠道时整块不渲染', async ({ page }) => {
    await mockProviders(page, { providers: [], auto_register: false });

    await page.goto('/client/login');
    await expect(page.locator('.auth-shell')).toBeVisible();

    await expect(page.locator('.social-login')).toHaveCount(0);
  });

  test('按后端渠道渲染按钮且图标为品牌 SVG', async ({ page }) => {
    await mockProviders(page, PROVIDERS_WITH_TWO);

    await page.goto('/client/login');
    await expect(page.locator('.social-login')).toBeVisible();

    const buttons = page.locator('.social-login__button');
    await expect(buttons).toHaveCount(2);

    // 每个按钮里必须有一个品牌图形：simple-icons 的 svg 或图标库组件渲染出的 svg
    for (const channel of ['qq', 'wx']) {
      const button = page.locator(`.social-login__button[aria-label*="${channel === 'qq' ? 'QQ' : '微信'}"]`);
      await expect(button).toHaveCount(1);

      const svg = button.locator('svg');
      await expect(svg).toHaveCount(1);

      // 品牌 path 必须有实际图形数据，且带品牌色填充
      const pathInfo = await svg
        .locator('path')
        .first()
        .evaluate((el) => ({
          d: el.getAttribute('d') ?? '',
          fill: el.getAttribute('fill') ?? '',
        }));
      expect(pathInfo.d.length).toBeGreaterThan(20);
      expect(pathInfo.fill).toMatch(/^#[0-9A-F]{6}$/i);
    }
  });

  test('点击按钮向后端取跳转地址而不是自己拼 URL', async ({ page }) => {
    await mockProviders(page, PROVIDERS_WITH_TWO);

    let redirectRequested = false;
    await page.route('**/api/v2/client/auth/social/qq/redirect*', async (route: Route) => {
      redirectRequested = true;
      await route.fulfill({
        status: 200,
        contentType: 'application/json',
        body: JSON.stringify({
          code: 0,
          data: { redirect_url: 'https://example.invalid/stop-here', state: 's' },
        }),
      });
    });

    // 拦住真实跳转，避免测试进程离开页面
    await page.route('https://example.invalid/**', (route) => route.abort());

    await page.goto('/client/login');
    await page.locator('.social-login__button').first().click();

    await expect.poll(() => redirectRequested).toBe(true);
  });

  test('回调参数存在时向后端提交 code 与 state', async ({ page }) => {
    await mockProviders(page, PROVIDERS_WITH_TWO);

    let callbackPayload: Record<string, unknown> | null = null;
    await page.route('**/api/v2/client/auth/social/qq/callback*', async (route: Route) => {
      callbackPayload = route.request().postDataJSON() as Record<string, unknown>;
      await route.fulfill({
        status: 200,
        contentType: 'application/json',
        body: JSON.stringify({
          code: 0,
          data: {
            bound: false,
            auto_register: false,
            channel: 'qq',
            nickname: '测试',
            avatar: '',
            social_uid: 'uid',
            login_token: null,
          },
        }),
      });
    });

    await page.goto('/client/login?type=qq&code=test-code&state=test-state');

    await expect.poll(() => callbackPayload).not.toBeNull();
    expect(callbackPayload!.code).toBe('test-code');
    expect(callbackPayload!.state).toBe('test-state');
  });

  test('已绑定账号回调通过 BrowserSession 落地登录并跳转控制台', async ({ page }) => {
    let sessionAuthenticated = false;
    await page.route(
      (url) => url.pathname === '/api/v2/client/auth/browser-session',
      (route) =>
        route.fulfill({
          json: {
            code: 0,
            data: sessionAuthenticated
              ? { authenticated: true, csrf_token: 'social-csrf-token' }
              : { authenticated: false, csrf_token: null },
          },
        }),
    );
    await page.route(clientApiExceptBrowserSession, async (route: Route) => {
      const pathname = new URL(route.request().url()).pathname;
      const reply = (data: unknown) =>
        route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ code: 0, data }) });

      if (pathname.endsWith('/auth/social/providers')) {
        return reply(PROVIDERS_WITH_TWO);
      }
      if (pathname.endsWith('/auth/social/qq/callback')) {
        sessionAuthenticated = true;
        return reply({
          bound: true,
          auto_register: false,
          channel: 'qq',
          nickname: '测试用户',
          avatar: '',
          social_uid: 'uid-1',
          login_token: null,
          browser_session: { authenticated: true, csrf_token: 'social-csrf-token' },
          user: { id: 1, nickname: '测试用户', email: 'social@example.com' },
        });
      }
      if (pathname.endsWith('/auth/info')) {
        return reply({ id: 1, nickname: '测试用户', email: 'social@example.com', features: {} });
      }
      return reply({ list: [], total: 0 });
    });
    await page.route('**/api/v2/site/config*', (route) =>
      route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ code: 0, data: {} }) }),
    );

    const initialSession = page.waitForRequest(
      (request) => request.method() === 'GET' && new URL(request.url()).pathname.endsWith('/auth/browser-session'),
    );
    await page.goto('/client/login?type=qq&code=bound-code&state=bound-state');
    const request = await initialSession;
    expect(new URL(request.url()).pathname).toBe('/api/v2/client/auth/browser-session');
    expect(request.headers()['x-browser-session']).toBe('v1');
    await expect(page).toHaveURL(/\/client\/(dashboard|services|profile)/, { timeout: 15000 });
    await expect(page).not.toHaveURL(/\/client\/login/, { timeout: 15000 });
  });

  test('第三方跳转返回非 HTTP(S) 协议时拒绝导航并提示失败', async ({ page }) => {
    await page.route('**/api/v2/client/auth/browser-session*', (route) =>
      route.fulfill({ json: { code: 0, data: { authenticated: false, csrf_token: null } } }),
    );
    await page.route('**/api/v2/site/config*', (route) => route.fulfill({ json: { code: 0, data: {} } }));
    await mockProviders(page, PROVIDERS_WITH_TWO);
    await page.route('**/api/v2/client/auth/social/qq/redirect*', async (route: Route) => {
      await route.fulfill({
        status: 200,
        contentType: 'application/json',
        body: JSON.stringify({
          code: 0,
          data: { redirect_url: 'javascript:alert(1)', state: 's' },
        }),
      });
    });

    await page.goto('/client/login');
    await page.locator('.social-login__button').first().click();

    await expect(
      page.locator('.t-message.t-is-error').filter({ hasText: '无法发起第三方登录，请稍后重试' }),
    ).toBeVisible();
    await expect(page).toHaveURL(/\/client\/login/);
  });

  test('未绑定时仅暂存一次性注册意向，注册成功后清理', async ({ page }) => {
    await mockProviders(page, { ...PROVIDERS_WITH_TWO, auto_register: true });
    await page.route('**/api/v2/site/config*', (route) => route.fulfill({ json: { code: 0, data: {} } }));

    const registerIntent = 'a'.repeat(48);
    let registerPayload: Record<string, unknown> | null = null;
    await page.route('**/api/v2/client/**', async (route: Route) => {
      const url = new URL(route.request().url());
      const reply = (data: unknown) =>
        route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ code: 0, data }) });

      if (url.pathname.endsWith('/auth/browser-session')) {
        return reply({ authenticated: Boolean(registerPayload), csrf_token: registerPayload ? 'reg-csrf' : null });
      }
      if (url.pathname.endsWith('/auth/social/qq/callback')) {
        return reply({
          bound: false,
          auto_register: true,
          register_intent: registerIntent,
          channel: 'qq',
          nickname: '新用户',
          avatar: '',
          social_uid: 'uid-new',
          login_token: null,
        });
      }
      if (url.pathname.endsWith('/auth/captcha-config')) {
        return reply({ enabled: false });
      }
      if (url.pathname.endsWith('/register') && route.request().method() === 'POST') {
        registerPayload = route.request().postDataJSON() as Record<string, unknown>;
        return reply({
          browser_session: { authenticated: true, csrf_token: 'reg-csrf' },
          user: { id: 2, email: 'social-auto@example.test', features: {} },
        });
      }
      if (url.pathname.endsWith('/auth/info')) {
        return reply({ id: 2, email: 'social-auto@example.test', features: {} });
      }
      return reply({ list: [], total: 0 });
    });

    await page.goto(
      '/client/login?type=qq&code=secret-oauth-code&state=secret-oauth-state&redirect=%2Fclient%2Forders',
    );
    await expect(page).toHaveURL(/\/client\/register\?redirect=(?:%2F|\/)client(?:%2F|\/)orders$/, { timeout: 15000 });
    expect(page.url()).not.toContain('secret-oauth-code');
    expect(page.url()).not.toContain('secret-oauth-state');
    expect(page.url()).not.toContain(registerIntent);

    const stored = await page.evaluate(() => window.sessionStorage.getItem('turaidc:social-auto-register'));
    expect(stored).toContain(registerIntent);
    expect(stored).not.toContain('secret-oauth-code');
    expect(stored).not.toContain('secret-oauth-state');

    await page.getByPlaceholder('请输入手机号或邮箱').fill('social-auto@example.test');
    await page.getByPlaceholder('请输入验证码').fill('123456');
    await page.getByPlaceholder('请输入至少 8 位密码').fill('example-password');
    await page.getByPlaceholder('请再次输入密码').fill('example-password');
    await page.locator('.client-auth-agree .t-checkbox__input').click();
    await page.getByRole('button', { name: '注册并进入控制台' }).click();

    await expect.poll(() => registerPayload).not.toBeNull();
    expect(registerPayload).toMatchObject({ social_register_intent: registerIntent });
    expect(registerPayload).not.toHaveProperty('social_channel');
    expect(registerPayload).not.toHaveProperty('social_code');
    expect(registerPayload).not.toHaveProperty('social_state');
    await expect
      .poll(() => page.evaluate(() => window.sessionStorage.getItem('turaidc:social-auto-register')))
      .toBeNull();
  });
});

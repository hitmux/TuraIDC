import type { Page, Route } from '@playwright/test';
import { expect, test } from '@playwright/test';

import { adminApiExceptBrowserSession, mockAdminBrowserSession } from './browser-session';

/**
 * 第三方登录提供商配置（管理端）。
 *
 * 锁住三件事：
 *  1. 列表能渲染、密钥只显示「已配置/未配置」而不回显明文；
 *  2. 新增提供商走 POST、code 与 driver 一起提交；
 *  3. 启停开关直接落库（PUT enabled）。
 */

const ADMIN_INFO = {
  admin: { id: 1, username: 'e2e-oauth', nickname: 'OAuth 回归', permissions: ['*'] },
  features: {},
};

const PROVIDERS = [
  {
    id: 1,
    code: 'github',
    name: 'GitHub',
    driver: 'github',
    enabled: true,
    client_id: 'iv1-client-id',
    has_client_secret: true,
    auth_url: '',
    token_url: '',
    userinfo_url: '',
    scopes: 'read:user user:email',
    issuer: '',
    auto_register: true,
    sort_order: 0,
    icon: 'github',
    callback_url: 'https://api.example.com/api/v2/client/auth/social/oauth/callback',
  },
];

interface MockOptions {
  permissions?: string[];
  failPut?: boolean;
}

async function mockAdminApi(
  page: Page,
  options: MockOptions = {},
): Promise<{ lastWrite: { method: string; path: string; body: Record<string, unknown> | null } | null }> {
  const state: { lastWrite: { method: string; path: string; body: Record<string, unknown> | null } | null } = {
    lastWrite: null,
  };
  const adminInfo = {
    admin: {
      ...ADMIN_INFO.admin,
      permissions: options.permissions ?? ADMIN_INFO.admin.permissions,
    },
    features: {},
  };

  await page.route(adminApiExceptBrowserSession, async (route: Route) => {
    const pathname = new URL(route.request().url()).pathname;
    const method = route.request().method();
    const ok = (data: unknown) =>
      route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ code: 0, data }) });

    if (pathname.endsWith('/auth/info')) return ok(adminInfo);

    if (pathname.endsWith('/oauth-providers')) {
      if (method === 'GET') {
        return ok({
          list: PROVIDERS.map((item) => ({ ...item })),
          callback_url: PROVIDERS[0].callback_url,
        });
      }
      if (method === 'POST') {
        state.lastWrite = { method, path: pathname, body: route.request().postDataJSON() as Record<string, unknown> };
        return ok({ id: 2 });
      }
    }

    if (pathname.includes('/oauth-providers/')) {
      state.lastWrite = { method, path: pathname, body: route.request().postDataJSON() as Record<string, unknown> };
      if (method === 'PUT' && options.failPut) {
        return route.fulfill({
          status: 500,
          contentType: 'application/json',
          body: JSON.stringify({ code: 50000, message: '保存失败，上游异常' }),
        });
      }
      return ok({ id: Number(pathname.split('/').pop()) });
    }

    return ok({ list: [] });
  });

  return state;
}

async function seedAdminSession(page: Page): Promise<void> {
  await mockAdminBrowserSession(page);
}

test('第三方登录配置页渲染列表且密钥不回显（无头部说明卡片）', async ({ page }) => {
  await seedAdminSession(page);
  await mockAdminApi(page);

  await page.goto('/admin/oauth-providers', { waitUntil: 'domcontentloaded' });

  await expect(page.locator('.oauth-providers-page__head')).toHaveCount(0);
  await expect(page.locator('tr', { hasText: 'github' }).first()).toBeVisible();
  // 密钥列只有状态标签，绝不出现明文
  await expect(page.getByText('已配置')).toBeVisible();
  expect(await page.locator('table').first().textContent()).not.toContain('client-secret-plain');
  await expect(page.locator('code').first()).toContainText('/auth/social/oauth/callback');
});

test('新增提供商提交 POST 且编辑与启用开关均保留 icon', async ({ page }) => {
  const state = await mockAdminApi(page);
  await seedAdminSession(page);

  await page.goto('/admin/oauth-providers', { waitUntil: 'domcontentloaded' });
  await expect(page.locator('tr', { hasText: 'github' }).first()).toBeVisible();

  // 启停开关落库且保留 icon
  const switchEl = page.locator('.t-switch').first();
  await switchEl.click();

  await expect.poll(() => state.lastWrite?.method).toBe('PUT');
  expect(state.lastWrite?.body).toMatchObject({ enabled: false, icon: 'github' });

  // 编辑保存同样保留 icon
  await page.getByRole('button', { name: '编辑' }).first().click();
  await page.locator('.t-drawer').getByRole('button', { name: '保存' }).click();
  await expect.poll(() => state.lastWrite?.body?.icon).toBe('github');

  // 新增：默认关闭（enabled: false）
  await page.getByRole('button', { name: '新增提供商' }).click();
  await page.locator('.t-drawer input').first().fill('my-oidc');
  await page.locator('.t-drawer .t-form__item').nth(1).locator('input').first().fill('自建 OIDC');
  await page.locator('.t-drawer').getByRole('button', { name: '保存' }).click();

  await expect.poll(() => state.lastWrite?.method).toBe('POST');
  expect(state.lastWrite?.body).toMatchObject({ code: 'my-oidc', name: '自建 OIDC', enabled: false });
});

test('无 integration_plugin.manage 权限时隐藏写操作并禁用开关', async ({ page }) => {
  await mockAdminApi(page, { permissions: ['integration_plugin.view'] });
  await seedAdminSession(page);

  await page.goto('/admin/oauth-providers', { waitUntil: 'domcontentloaded' });
  await expect(page.locator('tr', { hasText: 'github' }).first()).toBeVisible();

  await expect(page.getByRole('button', { name: '新增提供商' })).toHaveCount(0);
  await expect(page.getByRole('button', { name: '编辑' })).toHaveCount(0);
  await expect(page.getByRole('button', { name: '删除' })).toHaveCount(0);
  await expect(page.locator('.t-switch').first()).toHaveClass(/t-is-disabled/);
});

test('切换启停接口报错时提示错误并回滚开关状态', async ({ page }) => {
  await mockAdminApi(page, { failPut: true });
  await seedAdminSession(page);

  await page.goto('/admin/oauth-providers', { waitUntil: 'domcontentloaded' });
  await expect(page.locator('tr', { hasText: 'github' }).first()).toBeVisible();

  const switchEl = page.locator('.t-switch').first();
  await expect(switchEl).toHaveClass(/t-is-checked/);
  await switchEl.click();

  await expect(page.getByText('保存失败，上游异常')).toBeVisible();
  await expect(switchEl).toHaveClass(/t-is-checked/);
});

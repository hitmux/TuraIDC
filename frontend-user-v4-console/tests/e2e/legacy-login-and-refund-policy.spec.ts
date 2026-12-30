import type { Page } from '@playwright/test';
import { expect, test } from '@playwright/test';

async function mockAuthEndpoints(page: Page) {
  await page.route('**/api/v2/client/auth/browser-session*', (route) =>
    route.fulfill({
      contentType: 'application/json; charset=utf-8',
      body: JSON.stringify({ code: 0, data: { authenticated: false, csrf_token: null } }),
    }),
  );

  await page.route('**/api/v2/site/config*', (route) =>
    route.fulfill({
      contentType: 'application/json; charset=utf-8',
      body: JSON.stringify({
        code: 0,
        data: {
          site_name: 'Hitmux Cloud',
          frontend_url: 'https://cloud.hitmux.com',
        },
      }),
    }),
  );

  await page.route('**/api/v2/client/auth/captcha-config*', (route) =>
    route.fulfill({
      contentType: 'application/json; charset=utf-8',
      body: JSON.stringify({ code: 0, data: { enabled: false, scenes: {} } }),
    }),
  );

  await page.route('**/api/v2/client/auth/social/providers*', (route) =>
    route.fulfill({
      contentType: 'application/json; charset=utf-8',
      body: JSON.stringify({ code: 0, data: { providers: [] } }),
    }),
  );
}

test('登录页展示 Hitmux 版权与老用户迁移重置密码引导并透传账号', async ({ page }) => {
  await mockAuthEndpoints(page);
  await page.goto('/client/login', { waitUntil: 'domcontentloaded' });

  const footer = page.locator('.auth-shell__footer');
  await expect(footer).toContainText('Copyright (c) 2026 Hitmux LLC');
  await expect(footer).toContainText('All rights reserved.');

  const migrationAlert = page.locator('.client-auth-migration-alert');
  await expect(migrationAlert).toBeVisible();

  await page.locator('#login-account input').fill('legacy-user@example.com');
  await migrationAlert.locator('a.client-auth-migration-alert__link').click();

  await expect(page).toHaveURL(/\/client\/forgot-password\?account=legacy-user(@|%40)example\.com/);
  await expect(page.locator('#forgot-account input')).toHaveValue('legacy-user@example.com');
});

test('注册页条款勾选包含独立退款协议入口', async ({ page }) => {
  await mockAuthEndpoints(page);
  await page.goto('/client/register', { waitUntil: 'domcontentloaded' });

  const agree = page.locator('.client-auth-agree');
  await expect(agree).toBeVisible();
  await expect(agree.locator('a[href="https://cloud.hitmux.com/terms"]')).toBeVisible();
  await expect(agree.locator('a[href="https://cloud.hitmux.com/refund-policy"]')).toBeVisible();
  await expect(agree.locator('a[href="https://cloud.hitmux.com/privacy"]')).toBeVisible();
});

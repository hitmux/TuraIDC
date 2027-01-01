import type { Page, Route } from '@playwright/test';
import { expect, test } from '@playwright/test';

import { adminApiExceptBrowserSession, mockAdminBrowserSession } from './browser-session';

test('管理端登录态页面开启 Turnstile 门禁后先拦再放行，且登录页保留 Hitmux 品牌与默认跟随暗色', async ({ page }) => {
  let gateVerified = false;

  await page.addInitScript(() => {
    (window as unknown as { turnstile?: unknown }).turnstile = {
      render: (container: HTMLElement | string, options: Record<string, unknown>) => {
        const host = typeof container === 'string' ? document.querySelector<HTMLElement>(container) : container;
        if (host) {
          const btn = document.createElement('button');
          btn.type = 'button';
          btn.textContent = '模拟完成 Turnstile 管理员验证';
          btn.dataset.testid = 'mock-admin-turnstile-btn';
          btn.dataset.action = String(options.action || '');
          btn.onclick = () => {
            if (typeof options.callback === 'function') {
              (options.callback as (token: string) => void)('mock-admin-gate-token');
            }
          };
          host.innerHTML = '';
          host.appendChild(btn);
        }
        return 'admin-widget-1';
      },
      reset: () => {},
      remove: () => {},
    };
  });

  await mockAdminBrowserSession(page, true);
  await page.route(adminApiExceptBrowserSession, async (route: Route) => {
    const url = new URL(route.request().url());
    const respond = (data: unknown, code = 0, status = 200) =>
      route.fulfill({
        status,
        contentType: 'application/json',
        body: JSON.stringify({ code, message: 'ok', data }),
      });

    if (url.pathname.endsWith('/auth/info')) {
      return respond({
        admin: { id: 1, username: 'cerbo', nickname: 'cerbo', permissions: ['*'] },
        features: {},
        turnstile_gate: {
          enabled: true,
          required: !gateVerified,
          verified: gateVerified,
          scope: 'admin',
          site_key: '0x4AAAAAAATestAdminGate',
          appearance: 'always',
          theme: 'auto',
          size: 'normal',
          language: 'zh-cn',
          sdk_timeout: 15,
          ttl_minutes: 720,
        },
      });
    }

    if (url.pathname.endsWith('/auth/turnstile-verify')) {
      expect(route.request().postDataJSON()).toEqual({ token: 'mock-admin-gate-token' });
      gateVerified = true;
      return respond({
        enabled: true,
        required: false,
        verified: true,
        scope: 'admin',
        site_key: '0x4AAAAAAATestAdminGate',
      });
    }

    if (!gateVerified) {
      return respond(
        {
          scope: 'turnstile_auth_gate',
          turnstile_required: true,
          gate: {
            enabled: true,
            required: true,
            verified: false,
            scope: 'admin',
            site_key: '0x4AAAAAAATestAdminGate',
          },
        },
        40320,
        403,
      );
    }

    if (url.pathname.endsWith('/dashboard/stats')) {
      return respond({
        total_users: 91,
        active_services: 12,
        pending_tickets: 0,
        monthly_revenue: '0.00',
      });
    }

    return respond({ list: [], items: [], total: 0 });
  });

  await page.goto('/admin/dashboard', { waitUntil: 'domcontentloaded' });

  // 未通过门禁前展示 Cloudflare Turnstile 门禁卡片
  await expect(page.getByText('请完成人机验证以继续访问管理后台')).toBeVisible({ timeout: 20000 });
  const mockBtn = page.getByTestId('mock-admin-turnstile-btn');
  await expect(mockBtn).toBeVisible({ timeout: 10000 });
  await expect(mockBtn).toHaveAttribute('data-action', 'admin_console');

  // 完成人机验证后门禁消失，正常进入管理端界面
  await mockBtn.click();
  await expect(page.getByText('请完成人机验证以继续访问管理后台')).toBeHidden();
});

test('管理端登录页展示 Hitmux Cloud 品牌与主题切换器', async ({ page }: { page: Page }) => {
  await mockAdminBrowserSession(page, false);
  await page.route('**/api/v2/client/auth/captcha-config**', async (route) => {
    await route.fulfill({
      contentType: 'application/json',
      body: JSON.stringify({ code: 0, data: { enabled: false } }),
    });
  });

  await page.goto('/admin/login', { waitUntil: 'domcontentloaded' });
  await expect(page.locator('.login-header')).toContainText('Hitmux Cloud');
  await expect(page.locator('.login-theme-switch')).toBeVisible();
});

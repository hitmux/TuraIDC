import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

import type { Page } from '@playwright/test';
import { expect, test } from '@playwright/test';

import { adminApiExceptBrowserSession, mockAdminBrowserSession } from './browser-session';

const USER_ID = 1;
const SERVICE_ID = 3885;
const DETAIL_PATH = `/v2/admin/users/${USER_ID}/services/${SERVICE_ID}`;

function localeDict() {
  const here = path.dirname(fileURLToPath(import.meta.url));
  const file = path.resolve(here, '../../src/locales/lang/zh_CN.json');
  return JSON.parse(fs.readFileSync(file, 'utf8')) as {
    services: {
      console: {
        openUpstreamAdmin: string;
        vncTab: {
          title: string;
          connect: string;
          openInNewWindow: string;
        };
      };
    };
  };
}

function buildCloudServiceDetail(supplierId: number): Record<string, unknown> {
  return {
    id: SERVICE_ID,
    name: '云服务器-安全回归',
    custom_service_name: '云服务器-安全回归',
    combined_display_name: '标准云服务器',
    product_display_name: '标准云服务器',
    product: { id: 10, name: '标准云服务器', type: 'vps', type_label: '云服务器', display_name: '标准云服务器' },
    machine_category: { key: 'cloud', label: '云服务器' },
    console_template: 'default',
    status: 1,
    status_label: '运行中',
    billing_cycle: 'monthly',
    billing_cycle_label: '月付',
    amount: '58.00',
    expires_at: '2026-11-01 00:00:00',
    connection: { hostname: 'hk12543', dedicated_ip: '1.2.3.4', internal_ip: '', port: 0 },
    upstream: { provider_key: 'zjmf', host_id: 168, supplier_id: supplierId, status: 'active' },
    actions: { refresh: true, module_status: true, power: true },
    user: { id: USER_ID, username: 'demo-user', email: 'demo@example.com' },
    specs: [],
  };
}

async function mockAdminServiceRoutes(
  page: Page,
  options: {
    permissions: string[];
    supplierApiUrl?: string;
    authenticated?: { value: boolean };
  },
) {
  const authState = options.authenticated ?? { value: true };
  await page.route(
    (url) => url.pathname === '/api/v2/admin/auth/browser-session',
    (route) =>
      route.fulfill({
        json: {
          code: 0,
          data: authState.value
            ? { authenticated: true, csrf_token: 'admin-regression-csrf' }
            : { authenticated: false, csrf_token: null },
        },
      }),
  );

  await page.route(adminApiExceptBrowserSession, async (route) => {
    const pathname = new URL(route.request().url()).pathname.replace(/^\/api/, '');
    const respond = (data: unknown) =>
      route.fulfill({ contentType: 'application/json', body: JSON.stringify({ code: 0, data }) });

    if (pathname.endsWith('/login')) {
      authState.value = true;
      return respond({ browser_session: { authenticated: true, csrf_token: 'admin-regression-csrf' } });
    }
    if (pathname.endsWith('/auth/info')) {
      return respond({
        admin: { id: 1, username: 'auditor', nickname: 'auditor', permissions: options.permissions },
      });
    }
    if (pathname === `${DETAIL_PATH}/config`) {
      return respond({ console_template: 'default', product_type: 'vps' });
    }
    if (pathname === DETAIL_PATH) {
      return respond(buildCloudServiceDetail(9));
    }
    if (pathname === '/v2/admin/suppliers/9') {
      return respond({
        supplier: {
          id: 9,
          name: '上游供应商',
          api_url: options.supplierApiUrl ?? 'https://upstream.example.test:8443/panel',
        },
      });
    }
    if (pathname === `${DETAIL_PATH}/console/capabilities`) {
      return respond({ supported: false, fetchable: false });
    }
    if (pathname === `${DETAIL_PATH}/vnc`) {
      return respond({
        url: 'https://vnc-gateway.example.test/launch?sig=abc',
        launch_mode: 'external',
      });
    }
    return respond({ list: [], total: 0, page: 1, page_size: 20 });
  });

  await page.route('**/api/v2/client/auth/captcha-config**', async (route) => {
    await route.fulfill({
      contentType: 'application/json',
      body: JSON.stringify({ code: 0, data: { enabled: false } }),
    });
  });
}

test('服务详情：过滤非 HTTP(S) 上游地址，外部 VNC 直接输出安全外链', async ({ page }) => {
  await mockAdminBrowserSession(page);
  await mockAdminServiceRoutes(page, {
    permissions: ['*'],
    supplierApiUrl: 'javascript:alert(1)',
  });

  await page.goto(`/admin/services/${SERVICE_ID}?user=${USER_ID}`, { waitUntil: 'domcontentloaded' });
  await page.waitForResponse((response) => response.url().includes('/suppliers/9'));

  const dict = localeDict();
  await expect(page.locator('a[href^="javascript:"]')).toHaveCount(0);
  await expect(page.getByText(dict.services.console.openUpstreamAdmin)).toHaveCount(0);

  await page.locator('.console-tabs .t-tabs__nav-item', { hasText: dict.services.console.vncTab.title }).click();
  await page.getByRole('button', { name: dict.services.console.vncTab.connect }).click();

  const externalLink = page.locator('.vnc-frame-shell a[href="https://vnc-gateway.example.test/launch?sig=abc"]');
  await expect(externalLink).toBeVisible();
  await expect(page.locator('.vnc-frame-shell iframe')).toHaveCount(0);
});

test('服务路由受 service.view 门控且带 query 的 redirect 登录回跳不被转义为 %3F', async ({ page }) => {
  const authState = { value: false };
  await mockAdminServiceRoutes(page, {
    permissions: ['service.manage'],
    authenticated: authState,
  });

  await page.goto(`/admin/services/${SERVICE_ID}?user=${USER_ID}`, { waitUntil: 'domcontentloaded' });
  await expect(page).toHaveURL(/\/admin\/login\?redirect=/);

  await page.getByPlaceholder('请输入管理员账号').fill('auditor');
  await page.getByPlaceholder('请输入密码').fill('Temp@123456');
  await page.getByRole('button', { name: '登录', exact: true }).click();

  await expect(page).toHaveURL(new RegExp(`/admin/services/${SERVICE_ID}\\?user=${USER_ID}$`), { timeout: 15000 });
  expect(page.url()).not.toContain('%3F');
  await expect(page.locator('.console-header-card')).toBeVisible();
});

test('仅有 product.list 权限而无 service.view 时拒绝进入服务列表并回退商品目录', async ({ page }) => {
  await mockAdminBrowserSession(page);
  await mockAdminServiceRoutes(page, {
    permissions: ['product.list'],
  });

  await page.goto('/admin/services', { waitUntil: 'domcontentloaded' });
  await expect(page).toHaveURL(/\/admin\/products/, { timeout: 15000 });
});

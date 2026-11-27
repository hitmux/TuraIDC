import type { Page } from '@playwright/test';
import { expect } from '@playwright/test';

const browserSessionPath = '/api/v2/admin/auth/browser-session';

export function adminApiExceptBrowserSession(url: URL) {
  return url.pathname.startsWith('/api/v2/admin/') && url.pathname !== browserSessionPath;
}

export async function mockAdminBrowserSession(page: Page, authenticated = true) {
  await page.route(
    (url) => url.pathname === browserSessionPath,
    (route) => {
      expect(route.request().method()).toBe('GET');
      expect(route.request().headers()['x-browser-session']).toBe('v1');
      expect(route.request().headers().authorization).toBeUndefined();
      return route.fulfill({
        json: { code: 0, data: { authenticated, csrf_token: authenticated ? 'admin-fixture-csrf' : null } },
      });
    },
  );
}

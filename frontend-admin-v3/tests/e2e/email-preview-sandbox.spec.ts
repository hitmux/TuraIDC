import { expect, test } from '@playwright/test';

import { adminApiExceptBrowserSession, mockAdminBrowserSession } from './browser-session';

const MALICIOUS_EMAIL_HTML = [
  '<!-- <head> -->',
  '<!doctype html>',
  '<html>',
  '<head>',
  '<meta http-equiv="refresh" content="0;url=https://evil.example/phish">',
  '<style>body { color: #1f2329; background: url( "https://evil.example/track.png" ); background-image: image-set("https://evil.example/set.png" 1x); behavior: url(x.htc) } .keep { font-weight: 700; } @import"https://evil.example/a.css"; @import/*c*/url("https://evil.example/b.css");</style>',
  '<style>.esc { background: \\75rl("https://evil.example/esc.png"); }</style>',
  '</head>',
  '<body onload="window.parent.__emailPreviewXss = true">',
  '<h2>正常邮件正文</h2>',
  '<p style="background: url( \'https://evil.example/inline.png\' )">工单通知内容</p>',
  '<script>window.parent.__emailPreviewXss = true;</script>',
  '<noembed><img src="x" onerror="window.parent.__emailPreviewXss = true"></noembed>',
  '<img src="https://evil.example/pixel.png" onerror="window.parent.__emailPreviewXss = true" alt="remote">',
  '<img src="\\/evil.example/backslash.png" alt="backslash">',
  '<iframe src="https://evil.example/frame"></iframe>',
  '<a href="javascript:alert(1)" ping="https://evil.example/ping">危险链接</a>',
  '<a href="\\/evil.example/redirect">反斜杠外链</a>',
  '<form id="clobber"><input name="nodeType"><input name="tagName"><input name="attributes"><input name="remove"><input name="parentNode"><input name="childNodes"></form>',
  '</body>',
  '</html>',
].join('');

const MALICIOUS_TEMPLATE_HTML = [
  '<!doctype html>',
  '<html>',
  '<head><style>.code { color: #165dff; }</style></head>',
  '<body>',
  '<div class="code">验证码：{{code}}</div>',
  '<script>window.parent.__templatePreviewXss = true;</script>',
  '<img src="x" onerror="window.parent.__templatePreviewXss = true">',
  '</body>',
  '</html>',
].join('');

test.describe('管理端邮件预览沙箱与 DOM 净化', () => {
  test('邮件日志详情抽屉使用 sandbox="" 且可靠剥离恶意载荷并注入 CSP', async ({ page }) => {
    await mockAdminBrowserSession(page);

    await page.route(adminApiExceptBrowserSession, (route) => {
      const { pathname } = new URL(route.request().url());

      if (pathname === '/api/v2/admin/auth/info') {
        return route.fulfill({
          json: {
            code: 0,
            data: {
              admin: {
                id: 1,
                username: 'security-admin',
                nickname: '安全审计员',
                permissions: ['*'],
              },
              features: {},
            },
          },
        });
      }

      if (pathname === '/api/v2/admin/logs/email') {
        return route.fulfill({
          json: {
            code: 0,
            data: {
              list: [
                {
                  id: 9001,
                  to_email: 'user@example.test',
                  subject: '恶意 HTML 邮件日志回归样本',
                  status: 'success',
                  template_code: 'ticket_replied',
                  provider: 'smtp',
                  content: MALICIOUS_EMAIL_HTML,
                  sent_at: '2026-12-15 10:00:00',
                  created_at: '2026-12-15 10:00:00',
                },
              ],
              total: 1,
              page: 1,
              page_size: 20,
            },
          },
        });
      }

      if (pathname === '/api/v2/admin/logs/email/9001') {
        return route.fulfill({
          json: {
            code: 0,
            data: {
              log: {
                id: 9001,
                channel: 'email',
                message: MALICIOUS_EMAIL_HTML,
                fields: {
                  to_email: 'user@example.test',
                  subject: '恶意 HTML 邮件日志回归样本',
                  status: 'success',
                  template_code: 'ticket_replied',
                  provider: 'smtp',
                  sent_at: '2026-12-15 10:00:00',
                  created_at: '2026-12-15 10:00:00',
                },
                created_at: '2026-12-15 10:00:00',
              },
            },
          },
        });
      }

      return route.fulfill({ json: { code: 0, data: { list: [], total: 0 } } });
    });

    await page.goto('/admin/logs/email');
    const detailButton = page.getByRole('button', { name: /详情|Detail/i }).first();
    await expect(detailButton).toBeVisible({ timeout: 20000 });
    await detailButton.click();

    const frame = page.locator('iframe.mail-preview-frame');
    await expect(frame).toBeVisible({ timeout: 20000 });
    await expect(frame).toHaveAttribute('sandbox', '');

    const srcdoc = (await frame.getAttribute('srcdoc')) || '';
    expect(srcdoc).toContain('Content-Security-Policy');
    expect(srcdoc).toContain("script-src 'none'");
    expect(srcdoc).toContain('正常邮件正文');
    expect(srcdoc).toContain('.keep { font-weight: 700; }');
    expect(srcdoc.toLowerCase()).not.toContain('<script');
    expect(srcdoc.toLowerCase()).not.toContain('<noembed');
    expect(srcdoc.toLowerCase()).not.toContain('onerror');
    expect(srcdoc.toLowerCase()).not.toContain('onload');
    expect(srcdoc.toLowerCase()).not.toContain('<iframe');
    expect(srcdoc.toLowerCase()).not.toContain('http-equiv="refresh"');
    expect(srcdoc.toLowerCase()).not.toContain('javascript:');
    expect(srcdoc.toLowerCase()).not.toContain('ping=');
    expect(srcdoc.toLowerCase()).not.toContain('@import');
    expect(srcdoc.toLowerCase()).not.toContain('image-set');
    expect(srcdoc.toLowerCase()).not.toContain('evil.example');
    expect(srcdoc.toLowerCase()).not.toContain('<form');
    expect(srcdoc).not.toContain('<!-- <head> -->');

    const xssTriggered = await page.evaluate(() =>
      Boolean((window as unknown as Record<string, unknown>).__emailPreviewXss),
    );
    expect(xssTriggered).toBe(false);
  });

  test('邮件模板详情预览使用 sandbox="" 且剥离模板内危险脚本', async ({ page }) => {
    await mockAdminBrowserSession(page);

    await page.route(adminApiExceptBrowserSession, (route) => {
      const { pathname } = new URL(route.request().url());

      if (pathname === '/api/v2/admin/auth/info') {
        return route.fulfill({
          json: {
            code: 0,
            data: {
              admin: {
                id: 1,
                username: 'security-admin',
                nickname: '安全审计员',
                permissions: ['*'],
              },
              features: {},
            },
          },
        });
      }

      if (pathname === '/api/v2/admin/notification-templates') {
        return route.fulfill({
          json: {
            code: 0,
            data: {
              list: [
                {
                  code: 'email_verify',
                  name: '邮箱验证码',
                  channel: 'email',
                  audience: 'user',
                  variables: ['code'],
                  subject: '验证码 {{code}}',
                  content: MALICIOUS_TEMPLATE_HTML,
                  is_enabled: true,
                },
              ],
            },
          },
        });
      }

      if (pathname === '/api/v2/admin/settings') {
        return route.fulfill({ json: { code: 0, data: { list: [] } } });
      }

      return route.fulfill({ json: { code: 0, data: { list: [], total: 0 } } });
    });

    await page.goto('/admin/notifications/email-templates/email_verify');

    const frame = page.locator('iframe.preview-frame');
    await expect(frame).toBeVisible({ timeout: 15000 });
    await expect(frame).toHaveAttribute('sandbox', '');

    const srcdoc = (await frame.getAttribute('srcdoc')) || '';
    expect(srcdoc).toContain('Content-Security-Policy');
    expect(srcdoc).toContain("script-src 'none'");
    expect(srcdoc).toContain('验证码：482915');
    expect(srcdoc.toLowerCase()).not.toContain('<script');
    expect(srcdoc.toLowerCase()).not.toContain('onerror');

    const xssTriggered = await page.evaluate(() =>
      Boolean((window as unknown as Record<string, unknown>).__templatePreviewXss),
    );
    expect(xssTriggered).toBe(false);
  });
});

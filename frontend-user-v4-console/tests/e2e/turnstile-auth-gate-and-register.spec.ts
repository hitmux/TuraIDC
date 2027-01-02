import type { Route } from '@playwright/test';
import { expect, test } from '@playwright/test';

import { clientApiExceptBrowserSession, mockClientBrowserSession } from './browser-session';

test('用户控制台登录态界面开启 Turnstile 门禁后拦截访问并在验证通过后解锁', async ({ page }) => {
  let gateVerified = false;

  await page.addInitScript(() => {
    (window as unknown as { turnstile?: unknown }).turnstile = {
      render: (container: HTMLElement | string, options: Record<string, unknown>) => {
        const host = typeof container === 'string' ? document.querySelector<HTMLElement>(container) : container;
        if (host) {
          const btn = document.createElement('button');
          btn.type = 'button';
          btn.textContent = '模拟完成 Turnstile 控制台验证';
          btn.dataset.testid = 'mock-client-turnstile-btn';
          btn.dataset.action = String(options.action || '');
          btn.onclick = () => {
            if (typeof options.callback === 'function') {
              (options.callback as (token: string) => void)('mock-client-gate-token');
            }
          };
          host.innerHTML = '';
          host.appendChild(btn);
        }
        return 'client-widget-1';
      },
      reset: () => {},
      remove: () => {},
    };
  });

  await mockClientBrowserSession(page, true);
  await page.route('**/api/v2/site/**', (route) =>
    route.fulfill({ json: { code: 0, data: { site_name: 'Hitmux Cloud' } } }),
  );
  await page.route(clientApiExceptBrowserSession, async (route: Route) => {
    const url = new URL(route.request().url());
    const respond = (data: unknown, code = 0, status = 200) =>
      route.fulfill({
        status,
        contentType: 'application/json',
        body: JSON.stringify({ code, message: 'ok', data }),
      });

    if (url.pathname.endsWith('/auth/info')) {
      return respond({
        id: 1001,
        email: 'demo@hitmux.example',
        nickname: 'HitmuxUser',
        display_name: 'HitmuxUser',
        features: {},
        turnstile_gate: {
          enabled: true,
          required: !gateVerified,
          verified: gateVerified,
          scope: 'client',
          site_key: '0x4AAAAAAATestClientGate',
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
      expect(route.request().postDataJSON()).toEqual({ token: 'mock-client-gate-token' });
      gateVerified = true;
      return respond({
        enabled: true,
        required: false,
        verified: true,
        scope: 'client',
        site_key: '0x4AAAAAAATestClientGate',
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
            scope: 'client',
            site_key: '0x4AAAAAAATestClientGate',
          },
        },
        40320,
        403,
      );
    }

    return respond({ list: [], items: [], total: 0 });
  });

  await page.goto('/client/dashboard', { waitUntil: 'domcontentloaded' });

  await expect(page.getByText('请完成人机验证以继续访问控制台')).toBeVisible();
  const mockBtn = page.getByTestId('mock-client-turnstile-btn');
  await expect(mockBtn).toBeVisible();
  await expect(mockBtn).toHaveAttribute('data-action', 'client_console');

  await mockBtn.click();
  await expect(page.getByText('请完成人机验证以继续访问控制台')).toBeHidden();
});

test('注册页支持交互式 Turnstile 验证并展示 FFraud 邮箱纠错建议', async ({ page }) => {
  await mockClientBrowserSession(page, false);
  await page.route('**/api/v2/site/**', (route) =>
    route.fulfill({ json: { code: 0, data: { site_name: 'Hitmux Cloud' } } }),
  );
  await page.route('**/api/v2/client/auth/captcha-config', (route) =>
    route.fulfill({
      json: {
        code: 0,
        data: {
          enabled: true,
          captcha_id: '0x4AAAAAAARegisterSiteKey',
          provider: 'turnstile',
          render_mode: 'inline',
          register_interactive: true,
          register_site_key: '0x4AAAAAAARegisterSiteKey',
          script_version: 'v-register-interactive',
          script_url: '/api/v2/client/auth/captcha-script',
          scenes: { client_register: true, email_code: true, phone_code: true },
        },
      },
    }),
  );
  await page.route('**/api/v2/client/auth/captcha-script**', (route) =>
    route.fulfill({
      contentType: 'application/javascript',
      body: `
        window.initGeetest4 = function (options, cb) {
          var onReadyCb = null;
          var onSuccessCb = null;
          var verifiedValue = '';
          var host = options.appendTo || options.container;
          var instance = {
            onReady: function (fn) { onReadyCb = fn; },
            onSuccess: function (fn) { onSuccessCb = fn; },
            onError: function () {},
            onClose: function () {},
            showCaptcha: function () {
              if (!host || host.querySelector('[data-testid="mock-register-turnstile"]')) return;
              var btn = document.createElement('button');
              btn.type = 'button';
              btn.textContent = '完成注册交互式 Turnstile';
              btn.dataset.testid = 'mock-register-turnstile';
              btn.dataset.interactive = String(Boolean(options.interactive));
              btn.dataset.scene = String(options.scene || '');
              btn.onclick = function () {
                verifiedValue = 'register-interactive-verify-1';
                if (onSuccessCb) onSuccessCb();
              };
              host.appendChild(btn);
            },
            getValidate: function () {
              return verifiedValue ? { token: verifiedValue, response: verifiedValue, provider: 'turnstile', widget_scope: 'register' } : null;
            },
            reset: function () { verifiedValue = ''; },
            destroy: function () { verifiedValue = ''; }
          };
          cb(instance);
          setTimeout(function () { if (onReadyCb) onReadyCb(); }, 0);
        };
      `,
    }),
  );
  await page.route('**/api/v2/client/auth/email-code', (route) =>
    route.fulfill({
      status: 422,
      contentType: 'application/json',
      body: JSON.stringify({
        code: 42221,
        message: '该邮箱不可用或域名无有效收信记录，您是否想输入 alice@gmail.com？',
        data: {
          scope: 'ffraud_reputation',
          check: 'email',
          reason_code: 'invalid_email',
          did_you_mean: 'alice@gmail.com',
        },
      }),
    }),
  );

  await page.goto('/client/register', { waitUntil: 'domcontentloaded' });

  const turnstileBtn = page.getByTestId('mock-register-turnstile');
  await expect(turnstileBtn).toBeVisible();
  await expect(turnstileBtn).toHaveAttribute('data-interactive', 'true');
  await expect(turnstileBtn).toHaveAttribute('data-scene', 'client_register');

  await page.getByPlaceholder('请输入手机号或邮箱').fill('alice@gmial.com');
  await turnstileBtn.click();
  await page.getByRole('button', { name: '发送验证码' }).click();

  await expect(page.getByText('邮箱疑似拼写有误，是否改为')).toBeVisible();
  await page.getByRole('button', { name: 'alice@gmail.com' }).click();
  await expect(page.getByPlaceholder('请输入手机号或邮箱')).toHaveValue('alice@gmail.com');
});

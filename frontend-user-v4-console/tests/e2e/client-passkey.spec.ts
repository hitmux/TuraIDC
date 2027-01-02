import type { Page, Route } from '@playwright/test';
import { expect, test } from '@playwright/test';

import { clientApiExceptBrowserSession, mockClientBrowserSession } from './browser-session';

/**
 * 客户端 Passkey（WebAuthn）。
 *
 * 锁住五件事：
 *  1. 登录页有「用通行密钥登录」入口，且在账号密码/验证码之后（纵向排列）；
 *  2. 未填账号时点它会提示先填账号，而不是静默失败；
 *  3. 安全设置页的通行密钥那一条读真实状态（已绑定 N 个）并能打开管理弹窗；
 *  4. 添加通行密钥必须先通过 Step-Up 二次认证并向 /auth/passkey/register/options 提交凭据；
 *  5. 删除通行密钥支持使用已有通行密钥调用 /auth/passkey/step-up/options 完成断言并附带 passkey_assertion 删除。
 */

const PASSKEY_ITEM = {
  id: 11,
  label: 'MacBook 触控 ID',
  transports: ['internal'],
  created_at: '2026-12-20T10:00:00+08:00',
  last_used_at: null as string | null,
};

interface MockRequestRecord {
  method: string;
  pathname: string;
  body: Record<string, unknown> | null;
}

async function mockClientApi(
  page: Page,
  options: { authenticated?: boolean; items?: Array<Record<string, unknown>> } = {},
) {
  const { authenticated = false } = options;
  let currentItems = [...(options.items ?? [PASSKEY_ITEM])];
  const calls: string[] = [];
  const requests: MockRequestRecord[] = [];

  await mockClientBrowserSession(page, authenticated);

  await page.route('**/api/v2/site/**', async (route: Route) => {
    await route.fulfill({
      status: 200,
      contentType: 'application/json',
      body: JSON.stringify({ code: 0, data: { site_name: '测试站点', captcha_enabled: false } }),
    });
  });

  await page.route(clientApiExceptBrowserSession, async (route: Route) => {
    const req = route.request();
    const pathname = new URL(req.url()).pathname;
    const method = req.method();
    let body: Record<string, unknown> | null = null;
    try {
      const parsed = req.postDataJSON();
      if (parsed && typeof parsed === 'object') {
        body = parsed as Record<string, unknown>;
      }
    } catch {
      body = null;
    }

    const ok = (data: unknown) =>
      route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ code: 0, data }) });
    calls.push(pathname);
    requests.push({ method, pathname, body });

    if (pathname.endsWith('/auth/passkey') && method === 'GET') return ok({ items: currentItems });

    if (pathname.endsWith('/auth/passkey/step-up/options') && method === 'POST') {
      return ok({
        publicKey: {
          challenge: 'c3RlcC11cC1jaGFsbGVuZ2U',
          rpId: 'localhost',
          timeout: 60000,
          allowCredentials: [{ type: 'public-key', id: 'Y3JlZGVudGlhbC1pZA' }],
          userVerification: 'required',
        },
        challenge_token: 'step-up-challenge-token',
      });
    }

    if (pathname.endsWith('/auth/passkey/register/options') && method === 'POST') {
      if (!body?.password && !body?.passkey_assertion) {
        return route.fulfill({
          status: 422,
          contentType: 'application/json',
          body: JSON.stringify({ code: 42200, message: '请先完成安全身份验证' }),
        });
      }
      return ok({
        publicKey: {
          challenge: 'cmVnaXN0ZXItY2hhbGxlbmdl',
          rp: { id: 'localhost', name: '测试站点' },
          user: { id: 'dXNlci05', name: 'user@example.com', displayName: '测试用户' },
          pubKeyCredParams: [{ type: 'public-key', alg: -7 }],
          timeout: 60000,
        },
        challenge_token: 'register-challenge-token',
      });
    }

    if (pathname.endsWith('/auth/passkey/register') && method === 'POST') {
      currentItems = [
        ...currentItems,
        {
          id: 12,
          label: '新增通行密钥',
          transports: ['internal'],
          created_at: '2026-12-21T10:00:00+08:00',
          last_used_at: null,
        },
      ];
      return ok({ credential: currentItems[currentItems.length - 1] });
    }

    if (/\/auth\/passkey\/\d+$/.test(pathname) && method === 'DELETE') {
      if (!body?.password && !body?.passkey_assertion) {
        return route.fulfill({
          status: 422,
          contentType: 'application/json',
          body: JSON.stringify({ code: 42200, message: '请先完成安全身份验证' }),
        });
      }
      const targetId = Number(pathname.split('/').pop());
      currentItems = currentItems.filter((item) => item.id !== targetId);
      return ok(null);
    }

    if (pathname.endsWith('/auth/passkey/login/options')) {
      return ok({
        publicKey: {
          challenge: 'bG9naW4tY2hhbGxlbmdl',
          rpId: 'localhost',
          timeout: 60000,
          allowCredentials: [{ type: 'public-key', id: 'Y3JlZGVudGlhbC1pZA' }],
          userVerification: 'required',
        },
        challenge_token: 'login-challenge-token',
      });
    }

    if (pathname.endsWith('/auth/2fa/status')) return ok({ enabled: false, pending_setup: false });
    if (pathname.endsWith('/auth/captcha-config')) return ok({ enabled: false, scene: 'client_login' });

    if (pathname.endsWith('/auth/info')) {
      return ok({
        id: 9,
        email: 'user@example.com',
        phone: '13800138000',
        has_password: true,
        two_factor_enabled: false,
        nickname: '测试用户',
        display_name: '测试用户',
      });
    }

    return ok({});
  });

  return { calls, requests };
}

async function stubWebAuthnCredentials(page: Page) {
  await page.addInitScript(() => {
    const toBuf = (text: string) => new TextEncoder().encode(text).buffer;
    Object.defineProperty(window, 'PublicKeyCredential', {
      configurable: true,
      value: class FakePublicKeyCredential {
        static isUserVerifyingPlatformAuthenticatorAvailable() {
          return Promise.resolve(true);
        }
      },
    });
    Object.defineProperty(navigator, 'credentials', {
      configurable: true,
      value: {
        create: async () => ({
          id: 'new-cred-id',
          rawId: toBuf('new-cred-id'),
          response: {
            clientDataJSON: toBuf('{"type":"webauthn.create"}'),
            attestationObject: toBuf('attestation-bytes'),
            getTransports: () => ['internal'],
          },
        }),
        get: async () => ({
          id: 'Y3JlZGVudGlhbC1pZA',
          rawId: toBuf('credential-id'),
          response: {
            clientDataJSON: toBuf('{"type":"webauthn.get"}'),
            authenticatorData: toBuf('auth-data-bytes'),
            signature: toBuf('sig-bytes'),
          },
        }),
      },
    });
  });
}

test.describe('客户端 Passkey', () => {
  test('登录页有通行密钥入口，且在账号密码之后纵向排列', async ({ page }) => {
    await mockClientApi(page);
    await page.goto('/client/login', { waitUntil: 'domcontentloaded' });

    const submit = page.getByRole('button', { name: '登录', exact: true }).first();
    const passkey = page.getByRole('button', { name: /通行密钥登录|Sign in with a passkey/ });
    await expect(passkey).toBeVisible();

    const submitBox = await submit.boundingBox();
    const passkeyBox = await passkey.boundingBox();
    // 通行密钥入口在提交按钮下方，而不是并排
    expect(passkeyBox?.y ?? 0).toBeGreaterThan((submitBox?.y ?? 0) + (submitBox?.height ?? 0) - 1);
  });

  test('未填账号时点通行密钥登录会提示先填账号', async ({ page }) => {
    await mockClientApi(page);
    await page.goto('/client/login', { waitUntil: 'domcontentloaded' });

    await page.getByRole('button', { name: /通行密钥登录|Sign in with a passkey/ }).click();
    await expect(page.getByText(/请先填写账号|Fill in your account/)).toBeVisible();
    await expect(page).toHaveURL(/\/client\/login/);
  });

  test('安全设置页展示已绑定的通行密钥数量并打开管理弹窗', async ({ page }) => {
    const { calls } = await mockClientApi(page, { authenticated: true });
    await page.goto('/client/security', { waitUntil: 'domcontentloaded' });

    // 安全页那一条读真实列表：有 1 个绑定就显示「已绑定 1 个」
    await expect(page.getByText('已绑定 1 个', { exact: true })).toBeVisible();
    expect(calls.some((item) => item.endsWith('/auth/passkey'))).toBe(true);

    // 安全页有多条「管理」按钮（两步验证 / 通行密钥），按所在行锁定通行密钥那条
    await page
      .locator('.security-item', { hasText: '通行密钥' })
      .getByRole('button', { name: /^(管理|Manage)$/ })
      .click();
    // 页面里多个弹窗常驻 DOM（未打开时 display:none），按内容锁定通行密钥那个
    await expect(page.locator('.t-dialog__body', { hasText: 'MacBook 触控 ID' })).toBeVisible();
    await expect(page.getByRole('button', { name: /添加通行密钥|Add passkey/ })).toBeVisible();
  });

  test('添加与删除通行密钥均携带 Step-Up 凭据（密码与已有通行密钥断言）', async ({ page }) => {
    await stubWebAuthnCredentials(page);
    const { requests } = await mockClientApi(page, { authenticated: true });
    await page.goto('/client/security', { waitUntil: 'domcontentloaded' });

    await page
      .locator('.security-item', { hasText: '通行密钥' })
      .getByRole('button', { name: /^(管理|Manage)$/ })
      .click();

    // 1. 密码 Step-Up 添加通行密钥
    await page.getByRole('button', { name: /添加通行密钥|Add passkey/ }).click();
    const stepUpDialog = page.locator('.t-dialog', {
      hasText: /验证身份以添加通行密钥|Verify identity to add passkey/,
    });
    await expect(stepUpDialog).toBeVisible();
    await stepUpDialog.locator('input[type="password"]').fill('Temp@123456');
    await stepUpDialog.getByRole('button', { name: /验证并继续|Verify and continue/ }).click();

    await expect(page.locator('.t-dialog__body', { hasText: '新增通行密钥' })).toBeVisible();
    const regOptReq = requests.find(
      (r) => r.pathname.endsWith('/auth/passkey/register/options') && r.method === 'POST',
    );
    expect(regOptReq?.body?.password).toBe('Temp@123456');

    // 2. 使用已有通行密钥 Step-Up 断言删除通行密钥
    const targetRow = page.locator('.passkey-dialog__item', { hasText: 'MacBook 触控 ID' });
    await targetRow.getByRole('button', { name: /^(删除|Delete)$/ }).click();
    const delDialog = page.locator('.t-dialog', {
      hasText: /验证身份以删除通行密钥|Verify identity to delete passkey/,
    });
    await expect(delDialog).toBeVisible();
    await delDialog.getByText(/已有通行密钥|Existing passkey/).click();
    await delDialog.getByRole('button', { name: /验证并继续|Verify and continue/ }).click();

    await expect(page.locator('.passkey-dialog__item', { hasText: 'MacBook 触控 ID' })).toHaveCount(0);
    const stepUpOptReq = requests.find(
      (r) => r.pathname.endsWith('/auth/passkey/step-up/options') && r.method === 'POST',
    );
    expect(stepUpOptReq).toBeTruthy();
    const delReq = requests.find((r) => r.pathname.endsWith('/auth/passkey/11') && r.method === 'DELETE');
    expect((delReq?.body?.passkey_assertion as Record<string, unknown> | undefined)?.challenge_token).toBe(
      'step-up-challenge-token',
    );
  });
});

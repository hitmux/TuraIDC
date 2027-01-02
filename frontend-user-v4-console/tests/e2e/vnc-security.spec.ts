import { Buffer } from 'node:buffer';

import type { Page, Route, WebSocketRoute } from '@playwright/test';
import { expect, test } from '@playwright/test';

const launchToken = '1'.repeat(48);
const freshToken = '2'.repeat(48);
const relayToken = '3'.repeat(48);
const sessionToken = 'existing-session-fixture';
const localApi = 'http://127.0.0.1:8000';
const independentApi = 'https://remote-api.example.test:8443';
const viewerPath = '/vnc/vnc.html';

function viewerUrl(apiBase: string, extraQuery: Record<string, string> = {}) {
  return `${viewerPath}?${new URLSearchParams({ api_base: apiBase, token: launchToken, ...extraQuery })}`;
}

function acceptVncConnection(socket: WebSocketRoute) {
  const desktopName = Buffer.from('VNC fixture');
  const serverInit = Buffer.alloc(24 + desktopName.length);
  serverInit.writeUInt16BE(16, 0);
  serverInit.writeUInt16BE(16, 2);
  // RFB ServerInit：16×16 桌面，32 位 RGB 像素格式。
  serverInit.set([32, 24, 0, 1, 0, 255, 0, 255, 0, 255, 16, 8, 0], 4);
  serverInit.writeUInt32BE(desktopName.length, 20);
  desktopName.copy(serverInit, 24);

  const handshakeReplies = [Buffer.from([1, 1]), Buffer.alloc(4), serverInit];
  socket.onMessage(() => {
    const reply = handshakeReplies.shift();
    if (reply) socket.send(reply);
  });
  socket.send(Buffer.from('RFB 003.008\n'));
}

async function captureUnregisteredRequests(
  page: Page,
  viewerOrigin: string,
  onSocket?: (socket: WebSocketRoute) => void,
) {
  const requests: string[] = [];
  const sockets: string[] = [];
  await page.route(
    (url) => url.origin !== viewerOrigin || url.pathname.includes('/v2/'),
    async (route) => {
      requests.push(route.request().url());
      await route.abort();
    },
  );
  await page.routeWebSocket(/.*/, (socket) => {
    sockets.push(socket.url());
    acceptVncConnection(socket);
    onSocket?.(socket);
  });
  await page.addInitScript(() => {
    document.addEventListener('readystatechange', () => {
      if (document.readyState !== 'interactive' || Object.hasOwn(WebSocket.prototype, 'send')) return;
      // Playwright 的替身将方法定义在父原型，noVNC 只检查直接原型和实例属性。
      const inherited = Object.getOwnPropertyDescriptors(Object.getPrototypeOf(WebSocket.prototype));
      for (const [name, descriptor] of Object.entries(inherited)) {
        if (name !== 'constructor' && !Object.hasOwn(WebSocket.prototype, name)) {
          Object.defineProperty(WebSocket.prototype, name, descriptor);
        }
      }
    });
  });
  return { requests, sockets };
}

async function fulfillApi(route: Route, data: Record<string, unknown>, status = 200) {
  await route.fulfill({
    status,
    headers: {
      'Access-Control-Allow-Origin': route.request().headers().origin || '*',
      'Access-Control-Allow-Credentials': 'true',
    },
    json: { code: status === 200 ? 0 : status * 100, data },
  });
}

async function mockDeploymentConfig(page: Page, apiBase: string) {
  await page.route('**/vnc/deployment-config.json', (route) => route.fulfill({ json: { apiBase } }));
}

for (const { title, apiBase, deployConfig, extraQuery } of [
  { title: '其他主机', apiBase: 'https://unconfigured.example.test/api' },
  { title: '未配置端口', apiBase: 'http://127.0.0.1:8123/api' },
  { title: '未配置路径', apiBase: `${localApi}/other` },
  { title: '空值', apiBase: '' },
  { title: '重复参数', apiBase: localApi, extraQuery: `&api_base=${encodeURIComponent(localApi)}` },
  { title: '缺部署配置', apiBase: localApi, deployConfig: '' },
]) {
  test(`API 基址不受信时不发起业务请求或连接（${title}）`, async ({ page, context, baseURL }) => {
    const { requests, sockets } = await captureUnregisteredRequests(page, new URL(baseURL!).origin);
    if (deployConfig !== undefined) await mockDeploymentConfig(page, deployConfig);
    await context.addCookies([{ name: 'tura_client_session', value: sessionToken, url: baseURL!, httpOnly: true }]);
    await page.addInitScript((token) => {
      sessionStorage.setItem(`turaidc:vnc-credentials:${token}`, JSON.stringify({ password: 'fixture' }));
    }, launchToken);
    const configRequest = page.waitForRequest('**/vnc/deployment-config.json');

    await page.goto(viewerUrl(apiBase, { service_id: '7' }) + (extraQuery || ''));

    await expect(page.locator('#noVNC_error')).toHaveClass(/show/);
    await expect(page.locator('#noVNC_error_message')).toContainText('VNC API 基址缺失或无效');
    expect(requests).toEqual([]);
    expect(sockets).toEqual([]);
    const configHeaders = await (await configRequest).allHeaders();
    expect(configHeaders.authorization).toBeUndefined();
    expect(configHeaders.cookie).toBeUndefined();
    expect(configHeaders.referer).not.toContain(launchToken);
    expect(
      await page.evaluate((key) => sessionStorage.getItem(key), `turaidc:vnc-credentials:${launchToken}`),
    ).toBeTruthy();
  });
}

for (const deployment of ['本地开发', '独立 API 域名和端口', '同源路径前缀']) {
  test(`从可信部署配置换取票据并连接（${deployment}）`, async ({ page, baseURL }) => {
    const viewerOrigin = new URL(baseURL!).origin;
    const { requests, sockets } = await captureUnregisteredRequests(page, viewerOrigin);
    const sameOrigin = deployment === '同源路径前缀';
    const apiOrigin = sameOrigin ? viewerOrigin : deployment === '本地开发' ? localApi : independentApi;
    const prefix = deployment === '本地开发' ? '' : '/gateway';
    const apiBase = `${apiOrigin}${prefix}/api`;
    if (deployment !== '本地开发') {
      await mockDeploymentConfig(page, sameOrigin ? `${prefix}/api` : apiBase);
    }

    await page.route(`${apiBase}/v2/site/config`, (route) => fulfillApi(route, {}));
    await page.route(`${apiBase}/v2/client/vnc-tokens/${launchToken}`, (route) => {
      expect(route.request().headers().authorization).toBeUndefined();
      return fulfillApi(route, { token: relayToken, relay_path: '/ws/vnc' });
    });
    const coreModule = page.waitForResponse('**/vnc/core/rfb.js');

    await page.goto(viewerUrl(`${apiOrigin}${prefix}`, { relay_path: '/ws/old-launch-route' }));

    const expectedSocket = `${apiOrigin.replace(/^http/, 'ws')}/ws/vnc?token=${relayToken}`;
    await expect.poll(() => sockets).toEqual([expectedSocket]);
    expect((await coreModule).ok()).toBe(true);
    await expect(page.locator('#btn_disconnect')).toBeEnabled();
    expect(requests).toEqual([]);
  });
}

test('启动票据过期后向可信 API 续票，连接地址来自新的换票结果', async ({ page, context, baseURL }) => {
  const viewerOrigin = new URL(baseURL!).origin;
  const { requests, sockets } = await captureUnregisteredRequests(page, viewerOrigin);
  const apiBase = `${independentApi}/gateway/api`;
  await mockDeploymentConfig(page, apiBase);
  await context.addCookies([{ name: 'tura_client_session', value: sessionToken, url: baseURL!, httpOnly: true }]);
  await page.route(`${apiBase}/v2/site/config`, (route) => fulfillApi(route, {}));
  await page.route(`${apiBase}/v2/client/vnc-tokens/${launchToken}`, (route) => fulfillApi(route, {}, 404));
  await page.route(`${apiBase}/v2/client/services/7/vnc`, async (route) => {
    expect(route.request().headers().authorization).toBeUndefined();
    expect(route.request().headers()['x-browser-session']).toBe('v1');
    await fulfillApi(route, {
      url: viewerUrl(`${independentApi}/gateway`, { token: freshToken, relay_path: '/ws/old-renewal-route' }),
    });
  });
  await page.route(`${apiBase}/v2/client/vnc-tokens/${freshToken}`, async (route) => {
    expect(route.request().headers().authorization).toBeUndefined();
    await fulfillApi(route, { token: relayToken, relay_path: '/ws/vnc' });
  });

  await page.goto(viewerUrl(`${independentApi}/gateway`, { service_id: '7', relay_path: '/ws/old-launch-route' }));

  await expect.poll(() => sockets).toEqual([`wss://remote-api.example.test:8443/ws/vnc?token=${relayToken}`]);
  await expect(page.locator('#btn_disconnect')).toBeEnabled();
  const renewedLocation = new URL(page.url());
  expect(renewedLocation.searchParams.get('token')).toBe(freshToken);
  expect(renewedLocation.searchParams.has('relay_path')).toBe(false);
  expect(requests).toEqual([]);
});

test('换票结果缺少站内相对 relay 路径时拒绝建立连接', async ({ page, baseURL }) => {
  const { requests, sockets } = await captureUnregisteredRequests(page, new URL(baseURL!).origin);
  await page.route(`${localApi}/api/v2/site/config`, (route) => fulfillApi(route, {}));
  await page.route(`${localApi}/api/v2/client/vnc-tokens/${launchToken}`, (route) =>
    fulfillApi(route, { token: relayToken, relay_path: `${localApi}/ws/vnc` }),
  );

  await page.goto(viewerUrl(localApi));

  await expect(page.locator('#noVNC_error_message')).toHaveText('VNC 中转地址无效');
  expect(requests).toEqual([]);
  expect(sockets).toEqual([]);
});

test('认证续票请求拒绝重定向', async ({ page, context, baseURL }) => {
  const { requests, sockets } = await captureUnregisteredRequests(page, new URL(baseURL!).origin);
  await context.addCookies([{ name: 'tura_client_session', value: sessionToken, url: baseURL!, httpOnly: true }]);
  await page.route(`${localApi}/api/v2/site/config`, (route) => fulfillApi(route, {}));
  await page.route(`${localApi}/api/v2/client/vnc-tokens/${launchToken}`, (route) => fulfillApi(route, {}, 404));
  await page.route(`${localApi}/api/v2/client/services/7/vnc`, (route) =>
    route.fulfill({
      status: 302,
      headers: { 'Access-Control-Allow-Origin': '*', Location: `${localApi}/api/redirect-target` },
    }),
  );

  await page.goto(viewerUrl(localApi, { service_id: '7' }));

  await expect(page.locator('#noVNC_error')).toHaveClass(/show/);
  expect(requests).toEqual([]);
  expect(sockets).toEqual([]);
});

test('连接建立后上游正常关闭仍显示重新尝试', async ({ page, baseURL }) => {
  let upstream: WebSocketRoute | undefined;
  await captureUnregisteredRequests(page, new URL(baseURL!).origin, (socket) => {
    upstream = socket;
  });
  await page.route(`${localApi}/api/v2/site/config`, (route) => fulfillApi(route, {}));
  await page.route(`${localApi}/api/v2/client/vnc-tokens/${launchToken}`, (route) =>
    fulfillApi(route, { token: relayToken, relay_path: '/ws/vnc' }),
  );

  await page.goto(viewerUrl(localApi, { service_id: '7' }));
  await expect(page.locator('#btn_disconnect')).toBeEnabled();
  expect(upstream).toBeDefined();
  await upstream!.close({ code: 1000 });

  await expect(page.locator('#btn_retry')).toBeVisible();
  await expect(page.locator('#btn_disconnect')).toBeDisabled();
});

test('VNC 页面声明严格 CSP 且拒绝非法站点 favicon', async ({ page, baseURL }) => {
  await captureUnregisteredRequests(page, new URL(baseURL!).origin);
  await page.route(`${localApi}/api/v2/site/config`, (route) =>
    fulfillApi(route, { site_favicon: 'data:image/svg+xml;base64,PHN2Zz4=' }),
  );
  await page.route(`${localApi}/api/v2/client/vnc-tokens/${launchToken}`, (route) =>
    fulfillApi(route, { token: relayToken, relay_path: '/ws/vnc' }),
  );

  await page.goto(viewerUrl(localApi));
  await expect(page.locator('#btn_disconnect')).toBeEnabled();

  const csp = (await page.locator('meta[http-equiv="Content-Security-Policy"]').getAttribute('content')) || '';
  expect(csp).toContain("script-src 'self'");
  expect(csp).toContain("object-src 'none'");
  expect(csp).toContain("base-uri 'none'");
  expect(csp).not.toContain("'unsafe-eval'");

  const iconHref = (await page.locator("link[rel~='icon']").first().getAttribute('href')) || '';
  expect(iconHref).not.toContain('svg+xml');
});

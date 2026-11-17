import { expect, test } from '@playwright/test';

test('VNC rejects an untrusted api_base before sending requests or opening a websocket', async ({ page }) => {
  const attackerRequests: string[] = [];
  const attackerSockets: string[] = [];

  page.on('request', (request) => {
    if (request.url().startsWith('https://attacker.example.test/')) {
      attackerRequests.push(request.url());
    }
  });
  page.on('websocket', (socket) => {
    if (socket.url().startsWith('wss://attacker.example.test/')) {
      attackerSockets.push(socket.url());
    }
  });

  await page.goto('/vnc/vnc.html?token=fixture-token&api_base=https%3A%2F%2Fattacker.example.test%2Fapi');
  await expect(page.locator('#noVNC_error')).toHaveClass(/show/);
  await expect(page.locator('#noVNC_error_message')).toContainText('VNC API 基址缺失或无效');
  expect(attackerRequests).toEqual([]);
  expect(attackerSockets).toEqual([]);
});

test('VNC keeps the configured local API sibling usable', async ({ page }) => {
  const apiRequests: string[] = [];
  page.on('request', (request) => {
    if (request.url().startsWith('http://127.0.0.1:8000/')) {
      apiRequests.push(request.url());
    }
  });

  await page.goto('/vnc/vnc.html?token=fixture-token&api_base=http%3A%2F%2F127.0.0.1%3A8000%2Fapi');
  await page.waitForTimeout(300);

  expect(apiRequests.some((url) => url.includes('/api/v2/client/vnc-tokens/fixture-token'))).toBe(true);
});

import type { Page } from '@playwright/test';
import { expect, test } from '@playwright/test';

import { mockClientBrowserSession } from './browser-session';

const GATEWAY = { key: 'epay', option_key: 'epay:wxpay', name: '易支付', payment_type: 'wxpay' };
const PAYMENT = {
  gateway: 'epay',
  payment_no: 'PAY-EPAY-E2E',
  poll_token: 'synthetic-epay-poll-token',
  qr_code: 'https://epay.example.test/qr',
  amount: '20.00',
};

async function mockPaymentApi(page: Page, paymentPath: string, statusPath: string) {
  let polls = 0;
  let paid = false;
  let nextPollFails = false;
  let tradeStatus = 'WAITING_CALLBACK';
  await mockClientBrowserSession(page);
  const isPaymentApi = (url: URL) =>
    url.pathname.startsWith('/api/v2/') && !url.pathname.endsWith('/auth/browser-session');
  await page.route(isPaymentApi, async (route) => {
    const url = new URL(route.request().url());
    const respond = (data: unknown) =>
      route.fulfill({ contentType: 'application/json', body: JSON.stringify({ code: 0, data }) });

    if (url.pathname.endsWith(paymentPath) && route.request().method() === 'POST') {
      expect(route.request().postDataJSON()).toMatchObject({ gateway: 'epay' });
      return respond(PAYMENT);
    }
    if (url.pathname.endsWith(statusPath)) {
      expect(url.searchParams.get('poll_token')).toBe(PAYMENT.poll_token);
      polls += 1;
      if (nextPollFails) {
        nextPollFails = false;
        return route.fulfill({
          status: 422,
          contentType: 'application/json',
          body: JSON.stringify({ code: 42200, message: '支付状态暂时不可用' }),
        });
      }
      return respond(
        paid ? { paid: true, trade_no: 'EPAY-E2E', balance: '20.00' } : { paid: false, trade_status: tradeStatus },
      );
    }
    if (url.pathname.endsWith('/auth/info')) {
      return respond({ id: 1, name: '测试用户', cash_balance: paid ? '20.00' : '0.00' });
    }
    if (url.pathname.endsWith('/invoices/1')) {
      return respond({
        invoice: {
          id: 1,
          basic: { invoice_no: 'INV-EPAY-E2E', status: paid ? 1 : 0, status_label: paid ? '已支付' : '待支付' },
          financial: { amount: '20.00', payable_amount: paid ? '0.00' : '20.00' },
          payment_options: {
            pay_methods: [GATEWAY],
            payment_security: { can_pay: !paid, session_token: 'synthetic-invoice-session' },
          },
        },
      });
    }
    if (url.pathname.endsWith('/recharge/gateways')) return respond({ list: [GATEWAY] });
    if (url.pathname.endsWith('/services')) return respond({ list: [], total: 0 });
    if (url.pathname.endsWith('/notifications/feed')) return respond({ list: [], unread_count: 0 });
    return respond({});
  });

  return {
    pollCount: () => polls,
    failNextPoll: () => {
      nextPollFails = true;
    },
    setTerminalStatus: (status: string) => {
      tradeStatus = status;
    },
    completeCallback: () => {
      paid = true;
    },
  };
}

test('易支付账单二维码等待回调，到账后停止轮询', async ({ page }) => {
  await page.clock.install();
  const paymentPath = '/invoices/1/pay/alipay';
  const payment = await mockPaymentApi(page, paymentPath, `${paymentPath}/status`);
  await page.goto('/client/invoices/1/pay');
  await page.getByRole('button', { name: '生成易支付二维码' }).click();
  const qr = page.locator('.dialog-qrcode svg');
  const errorMessage = page.locator('.t-message.t-is-error');
  await expect(qr).toBeVisible();

  for (const count of [1, 2]) {
    await page.clock.fastForward(5000);
    await expect.poll(payment.pollCount).toBe(count);
    await expect(errorMessage).toHaveCount(0);
    await expect(qr).toBeVisible();
    await expect(page.getByRole('button', { name: '我已完成支付，刷新状态' })).toBeEnabled();
  }

  payment.failNextPoll();
  await page.clock.fastForward(5000);
  await expect(errorMessage.filter({ hasText: '支付状态暂时不可用' })).toHaveCount(1);
  await expect(page.getByRole('button', { name: '我已完成支付，刷新状态' })).toBeEnabled();

  payment.completeCallback();
  await page.clock.fastForward(5000);
  await expect(qr).toBeHidden();
  await expect(page.getByText('账单已支付')).toBeVisible();
  await page.clock.fastForward(15000);
  expect(payment.pollCount()).toBe(4);
});

test('易支付充值二维码等待回调，到账后停止轮询', async ({ page }) => {
  await page.clock.install();
  const payment = await mockPaymentApi(page, '/recharge', `/recharge/${PAYMENT.payment_no}/status`);
  await page.goto('/client/recharge');
  await page.getByRole('button', { name: '生成易支付二维码' }).click();
  await page.getByRole('button', { name: '确认支付' }).click();
  await expect(page.locator('.qrcode-svg')).toBeVisible();
  await expect.poll(payment.pollCount).toBe(1);
  await expect(page.locator('.t-message.t-is-error')).toHaveCount(0);
  await expect(page.locator('.qrcode-subtitle')).toHaveText(
    '扫码后按收银台提示完成支付，付款成功本页会自动刷新；请勿重复支付。',
  );

  await page.clock.fastForward(2000);
  await expect.poll(payment.pollCount).toBe(2);
  await expect(page.locator('.t-message.t-is-error')).toHaveCount(0);
  await expect(page.locator('.qrcode-subtitle')).toHaveText(
    '扫码后按收银台提示完成支付，付款成功本页会自动刷新；请勿重复支付。',
  );
  await expect(page.locator('.qrcode-success')).toHaveCount(0);

  payment.completeCallback();
  await page.clock.fastForward(2000);
  await expect(page.locator('.qrcode-success')).toBeVisible();
  await page.clock.fastForward(6000);
  expect(payment.pollCount()).toBe(3);
});

test('易支付账单支付失败后关闭旧二维码并可重新生成', async ({ page }) => {
  await page.clock.install();
  const paymentPath = '/invoices/1/pay/alipay';
  const payment = await mockPaymentApi(page, paymentPath, `${paymentPath}/status`);
  await page.goto('/client/invoices/1/pay');
  const generateQrButton = page.getByRole('button', { name: '生成易支付二维码' });
  await generateQrButton.click();
  const qr = page.locator('.dialog-qrcode svg');
  await expect(qr).toBeVisible();

  payment.setTerminalStatus('FAILED');
  await page.clock.fastForward(5000);
  await expect(page.getByText('该笔支付失败')).toBeVisible();
  await expect(qr).toBeHidden();
  await expect(generateQrButton).toBeEnabled();
  await page.clock.fastForward(10000);
  expect(payment.pollCount()).toBe(1);
});

test('易支付充值关闭后清理旧二维码并停止轮询', async ({ page }) => {
  await page.clock.install();
  const payment = await mockPaymentApi(page, '/recharge', `/recharge/${PAYMENT.payment_no}/status`);
  await page.goto('/client/recharge');
  const generateQrButton = page.getByRole('button', { name: '生成易支付二维码' });
  await generateQrButton.click();
  await page.getByRole('button', { name: '确认支付' }).click();
  const qr = page.locator('.qrcode-svg');
  await expect(qr).toBeVisible();
  await expect.poll(payment.pollCount).toBe(1);
  await expect(page.locator('.qrcode-subtitle')).toHaveText(
    '扫码后按收银台提示完成支付，付款成功本页会自动刷新；请勿重复支付。',
  );

  payment.setTerminalStatus('TRADE_CLOSED');
  await page.clock.fastForward(2000);
  await expect(page.getByText('该笔支付已关闭', { exact: true }).last()).toBeVisible();
  await expect(qr).toBeHidden();
  await expect(generateQrButton).toBeEnabled();
  await page.clock.fastForward(6000);
  expect(payment.pollCount()).toBe(2);
});

test('刷新充值二维码时在途轮询不锁死提交按钮，且旧轮询回包不覆盖新订单', async ({ page }) => {
  await mockClientBrowserSession(page);

  let orderCount = 0;
  let releaseStalePoll: (() => void) | null = null;
  let stalePollStarted = false;

  await page.route(
    (url) => url.pathname.startsWith('/api/v2/') && !url.pathname.endsWith('/auth/browser-session'),
    async (route) => {
      const url = new URL(route.request().url());
      const respond = (data: unknown) =>
        route.fulfill({ contentType: 'application/json', body: JSON.stringify({ code: 0, data }) });

      if (url.pathname.endsWith('/recharge') && route.request().method() === 'POST') {
        orderCount += 1;
        return respond({
          gateway: 'epay',
          payment_no: `PAY-RACE-${orderCount}`,
          poll_token: `poll-token-${orderCount}`,
          qr_code: `https://epay.example.test/qr-${orderCount}`,
          amount: '20.00',
        });
      }

      if (url.pathname.endsWith('/recharge/PAY-RACE-1/status')) {
        stalePollStarted = true;
        await new Promise<void>((resolve) => {
          releaseStalePoll = resolve;
        });
        return respond({ paid: true, trade_no: 'STALE-PAID', balance: '999.00' });
      }

      if (url.pathname.endsWith('/recharge/PAY-RACE-2/status')) {
        return respond({ paid: false, trade_status: 'WAITING_CALLBACK' });
      }

      if (url.pathname.endsWith('/auth/info')) {
        return respond({ id: 1, name: '测试用户', cash_balance: '0.00' });
      }
      if (url.pathname.endsWith('/recharge/gateways')) return respond({ list: [GATEWAY] });
      if (url.pathname.endsWith('/services')) return respond({ list: [], total: 0 });
      if (url.pathname.endsWith('/notifications/feed')) return respond({ list: [], unread_count: 0 });
      return respond({});
    },
  );

  await page.goto('/client/recharge');
  await page.getByRole('button', { name: '生成易支付二维码' }).click();
  await page.getByRole('button', { name: '确认支付' }).click();
  await expect(page.locator('.qrcode-svg')).toBeVisible();
  await expect(page.getByText('PAY-RACE-1')).toBeVisible();
  await expect.poll(() => stalePollStarted).toBe(true);

  // 在 PAY-RACE-1 轮询仍在途时刷新二维码生成新单，提交按钮不得因轮询推进 seq 而被锁死在「正在生成二维码」
  await page.getByRole('button', { name: '刷新支付二维码' }).click();
  await page.getByRole('button', { name: '确认支付' }).click();
  await expect(page.getByText('PAY-RACE-2')).toBeVisible();
  const refreshButton = page.getByRole('button', { name: '刷新支付二维码' });
  await expect(refreshButton).toBeVisible();
  await expect(refreshButton).toBeEnabled();

  // 释放旧单迟到的「已支付」轮询回包：不得将新单误标为已支付
  releaseStalePoll?.();
  await page.waitForTimeout(200);
  await expect(page.locator('.qrcode-success')).toHaveCount(0);
  await expect(page.getByText('PAY-RACE-2')).toBeVisible();
});

test('充值下单在途时连续触发不会发出重复下单请求', async ({ page }) => {
  await mockClientBrowserSession(page);

  let postCount = 0;
  let releaseCreate: (() => void) | null = null;

  await page.route(
    (url) => url.pathname.startsWith('/api/v2/') && !url.pathname.endsWith('/auth/browser-session'),
    async (route) => {
      const url = new URL(route.request().url());
      const respond = (data: unknown) =>
        route.fulfill({ contentType: 'application/json', body: JSON.stringify({ code: 0, data }) });

      if (url.pathname.endsWith('/recharge') && route.request().method() === 'POST') {
        postCount += 1;
        await new Promise<void>((resolve) => {
          releaseCreate = resolve;
        });
        return respond(PAYMENT);
      }

      if (url.pathname.endsWith(`/recharge/${PAYMENT.payment_no}/status`)) {
        return respond({ paid: false, trade_status: 'WAITING_CALLBACK' });
      }
      if (url.pathname.endsWith('/auth/info')) return respond({ id: 1, name: '测试用户', cash_balance: '0.00' });
      if (url.pathname.endsWith('/recharge/gateways')) return respond({ list: [GATEWAY] });
      if (url.pathname.endsWith('/services')) return respond({ list: [], total: 0 });
      if (url.pathname.endsWith('/notifications/feed')) return respond({ list: [], unread_count: 0 });
      return respond({});
    },
  );

  await page.goto('/client/recharge');
  await page.getByRole('button', { name: '生成易支付二维码' }).click();
  await page.getByRole('button', { name: '确认支付' }).click();

  await expect.poll(() => postCount).toBe(1);
  const submittingBtn = page.getByRole('button', { name: /正在生成二维码/ });
  await expect(submittingBtn).toBeDisabled();
  expect(postCount).toBe(1);

  releaseCreate?.();
  await expect(page.locator('.qrcode-svg')).toBeVisible();
  await expect(page.getByRole('button', { name: '刷新支付二维码' })).toBeEnabled();
});

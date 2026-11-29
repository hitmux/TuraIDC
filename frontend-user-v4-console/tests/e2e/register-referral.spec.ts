import type { BrowserContext } from '@playwright/test';
import { expect, test } from '@playwright/test';

const referralCode = 'INVITE123';
const referralPlaceholder = '选填，如有邀请推荐可填写';
const referralCookieName = 'turaidc_referral_code';

async function referralCookie(context: BrowserContext) {
  return (await context.cookies()).find(({ name }) => name === referralCookieName);
}

async function storedReferralCode(context: BrowserContext) {
  const cookie = await referralCookie(context);
  return cookie ? JSON.parse(decodeURIComponent(cookie.value)).code : undefined;
}

const registrationCases = [
  { title: '邀请链接自动填写推荐码并随注册提交', query: referralCode },
  { title: '注册提交手动修改后的推荐码', query: `%20${referralCode}%20`, replacement: 'MANUAL123' },
];

for (const { title, query, replacement } of registrationCases) {
  test(title, async ({ page }) => {
    await page.route('**/api/v2/client/auth/captcha-config', (route) =>
      route.fulfill({ json: { code: 0, data: { enabled: false } } }),
    );
    await page.route('**/api/v2/client/register', (route) => route.fulfill({ json: { code: 0, data: {} } }));

    await page.goto(`/client/register?ref=${query}`, { waitUntil: 'domcontentloaded' });
    const referralInput = page.getByPlaceholder(referralPlaceholder);
    await expect(referralInput).toHaveValue(referralCode);
    if (replacement) {
      await referralInput.fill(replacement);
    }

    await page.getByPlaceholder('请输入手机号或邮箱').fill('referral@example.test');
    await page.getByPlaceholder('请输入验证码').fill('123456');
    await page.getByPlaceholder('请输入至少 8 位密码').fill('example-password');
    await page.getByPlaceholder('请再次输入密码').fill('example-password');
    await page.locator('.client-auth-agree .t-checkbox__input').click();
    await expect(page.locator('.client-auth-agree input[type="checkbox"]')).toBeChecked();

    const registrationRequest = page.waitForRequest(
      (request) => request.method() === 'POST' && new URL(request.url()).pathname === '/api/v2/client/register',
    );
    await page.getByRole('button', { name: '注册并进入控制台' }).click();
    expect((await registrationRequest).postDataJSON()).toMatchObject({ referral_code: replacement || referralCode });
  });
}

test('普通注册链接和无效推荐参数保留空白推荐码', async ({ page }) => {
  for (const query of ['', '?ref=%20', '?ref=FIRST&ref=SECOND', `?ref=${'A'.repeat(25)}`]) {
    await page.goto(`/client/register${query}`, { waitUntil: 'domcontentloaded' });
    await expect(page.getByPlaceholder(referralPlaceholder)).toHaveValue('');
  }
});

test('无效推荐参数会回退到已有的有效 Cookie', async ({ page, context, baseURL }) => {
  await context.addCookies([
    {
      name: referralCookieName,
      value: encodeURIComponent(JSON.stringify({ code: 'STORED123', capturedAt: Date.now() })),
      url: baseURL!,
    },
  ]);

  for (const query of ['', '?ref=%20', '?ref=FIRST&ref=SECOND', `?ref=${'A'.repeat(25)}`]) {
    await page.goto(`/client/register${query}`, { waitUntil: 'domcontentloaded' });
    await expect(page.getByPlaceholder(referralPlaceholder)).toHaveValue('STORED123');
  }
});

test('关闭 Cookie 时登录和注册往返仍保留推荐码及来源页面', async ({ page, context, baseURL }) => {
  await context.addCookies([{ name: referralCookieName, value: 'OLD123', url: baseURL! }]);
  await page.route('**/api/v2/site/config', (route) =>
    route.fulfill({ json: { code: 0, data: { referral_cookie_ttl_days: '0' } } }),
  );
  await page.goto('/client/register?ref=INVITE123&redirect=%2Fclient%2Fdashboard', { waitUntil: 'domcontentloaded' });

  await page.getByRole('link', { name: '立即登录' }).click();
  await expect(page).toHaveURL(/\/client\/login\?redirect=[^&]+&ref=INVITE123$/);
  await page.getByRole('link', { name: '现在注册' }).click();
  await expect(page).toHaveURL(/\/client\/register\?redirect=[^&]+&ref=INVITE123$/);
  await expect(page.getByPlaceholder(referralPlaceholder)).toHaveValue(referralCode);
  await expect.poll(() => referralCookie(context)).toBeUndefined();
});

test('邀请 Cookie 使用后台配置的有效期，普通注册链接可恢复推荐码', async ({ page, context }) => {
  await page.route('**/api/v2/site/config', (route) =>
    route.fulfill({ json: { code: 0, data: { referral_cookie_ttl_days: '12' } } }),
  );

  await page.goto('/client/register?ref=FIRST123', { waitUntil: 'domcontentloaded' });
  await expect.poll(() => storedReferralCode(context)).toBe('FIRST123');
  await page.goto('/client/register?ref=SECOND123', { waitUntil: 'domcontentloaded' });
  await expect.poll(() => storedReferralCode(context)).toBe('SECOND123');

  const cookie = await referralCookie(context);
  expect(cookie).toMatchObject({ path: '/', sameSite: 'Lax' });
  expect(Math.abs(cookie!.expires - Date.now() / 1000 - 12 * 86_400)).toBeLessThan(30);
  await page.goto('/client/register', { waitUntil: 'domcontentloaded' });
  await expect(page.getByPlaceholder(referralPlaceholder)).toHaveValue('SECOND123');
  await context.clearCookies({ name: referralCookieName });
  await page.reload({ waitUntil: 'domcontentloaded' });
  await expect(page.getByPlaceholder(referralPlaceholder)).toHaveValue('');
});

test('旧标签页的延迟配置响应不会覆盖新邀请', async ({ page, context }) => {
  const oldPage = await context.newPage();
  let replyToOldPage!: () => void;
  const waitForNewCookie = new Promise<void>((resolve) => {
    replyToOldPage = resolve;
  });
  const config = { code: 0, data: { referral_cookie_ttl_days: '12' } };
  await oldPage.route('**/api/v2/site/config', async (route) => {
    await waitForNewCookie;
    await route.fulfill({ json: config });
  });
  await page.route('**/api/v2/site/config', (route) => route.fulfill({ json: config }));

  await oldPage.goto('/client/register?ref=OLDER123', { waitUntil: 'domcontentloaded' });
  await expect(oldPage.getByPlaceholder(referralPlaceholder)).toHaveValue('OLDER123');
  await page.goto('/client/register?ref=LATEST123', { waitUntil: 'domcontentloaded' });
  await expect.poll(() => storedReferralCode(context)).toBe('LATEST123');
  const delayedResponse = oldPage.waitForResponse('**/api/v2/site/config');
  replyToOldPage();
  await (await delayedResponse).finished();
  await oldPage.evaluate(() => new Promise<void>((resolve) => requestAnimationFrame(() => resolve())));
  await page.goto('/client/register', { waitUntil: 'domcontentloaded' });
  await expect(page.getByPlaceholder(referralPlaceholder)).toHaveValue('LATEST123');
});

test('TTL 0 的新配置不会被旧标签页的延迟响应重新写入', async ({ page, context }) => {
  const oldPage = await context.newPage();
  let releaseOldResponse!: () => void;
  const oldResponseReleased = new Promise<void>((resolve) => {
    releaseOldResponse = resolve;
  });

  await oldPage.route('**/api/v2/site/config', async (route) => {
    await oldResponseReleased;
    await route.fulfill({ json: { code: 0, data: { referral_cookie_ttl_days: '30' } } });
  });
  await page.route('**/api/v2/site/config', (route) =>
    route.fulfill({ json: { code: 0, data: { referral_cookie_ttl_days: '0' } } }),
  );

  await oldPage.goto('/client/register?ref=OLDER123', { waitUntil: 'domcontentloaded' });
  await expect(oldPage.getByPlaceholder(referralPlaceholder)).toHaveValue('OLDER123');
  await page.goto('/client/register?ref=LATEST123', { waitUntil: 'domcontentloaded' });
  await expect.poll(() => referralCookie(context)).toBeUndefined();

  const delayedResponse = oldPage.waitForResponse('**/api/v2/site/config');
  releaseOldResponse();
  await (await delayedResponse).finished();
  await oldPage.evaluate(() => new Promise<void>((resolve) => requestAnimationFrame(() => resolve())));
  await expect.poll(() => referralCookie(context)).toBeUndefined();
});

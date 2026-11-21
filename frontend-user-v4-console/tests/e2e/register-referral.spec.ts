import { expect, test } from '@playwright/test';

const referralCode = 'INVITE123';
const referralPlaceholder = '选填，如有邀请推荐可填写';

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

import { expect, test } from '@playwright/test';

test('用户详情中批准、拒绝与撤销 API 申请', async ({ page }) => {
  let status = 'pending';
  const decisions: string[] = [];
  await page.addInitScript(() => {
    localStorage.setItem('admin_token', 'synthetic-api-review-token');
    localStorage.setItem('admin_last_active_at', String(Date.now()));
  });
  await page.route('**/api/v2/admin/**', async (route) => {
    const path = new URL(route.request().url()).pathname;
    let data: unknown = {};
    if (path.endsWith('/auth/info')) data = { admin: { id: 1, username: 'reviewer', permissions: ['*'] } };
    if (path.endsWith('/users/1')) data = { user: { id: 1, status: 1, email: 'synthetic@example.test' }, stats: {} };
    if (path.endsWith('/api-access')) {
      if (route.request().method() === 'PUT') {
        status = route.request().postDataJSON().decision;
        decisions.push(status);
      }
      data = { status, reason: '供应商自动化对接' };
    }
    await route.fulfill({ contentType: 'application/json', body: JSON.stringify({ code: 0, data }) });
  });
  await page.goto('/admin/users/1?tab=api-access');
  const panel = page.getByRole('region', { name: 'API 接入审批' });
  await expect(panel).toContainText('供应商自动化对接');
  await panel.getByRole('button', { name: '拒绝 API 申请' }).click();
  await expect(panel).toContainText('已拒绝');
  status = 'pending';
  await panel.getByRole('button', { name: '刷新状态' }).click();
  await panel.getByRole('button', { name: '批准 API 接入' }).click();
  await expect.poll(() => decisions, { message: '管理员决定应发往审批接口' }).toEqual(['rejected', 'approved']);
  await expect(panel).toContainText('已批准');
  await panel.getByRole('button', { name: '撤销 API 接入' }).click();
  await expect(panel).toContainText('已撤销');
  expect(decisions).toEqual(['rejected', 'approved', 'revoked']);
});

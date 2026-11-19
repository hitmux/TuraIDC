import { expect, test } from '@playwright/test';

test('用户详情中批准、拒绝与撤销 API 申请', async ({ page }) => {
  let status = 'pending';
  let version = 0;
  let reason = '供应商自动化对接';
  const decisions: { decision: string; version: number }[] = [];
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
        const decision = route.request().postDataJSON();
        decisions.push(decision);
        if (decision.version !== version) {
          await route.fulfill({ json: { code: 40900, message: 'API 申请状态已变化，请刷新后重试' }, status: 409 });
          return;
        }
        status = decision.decision;
        version++;
      }
      data = { status, reason, version };
    }
    await route.fulfill({ contentType: 'application/json', body: JSON.stringify({ code: 0, data }) });
  });
  await page.goto('/admin/users/1?tab=api-access');
  const panel = page.getByRole('region', { name: 'API 接入审批' });
  await expect(panel).toContainText('供应商自动化对接');
  await panel.getByRole('button', { name: '拒绝 API 申请' }).click();
  await expect(panel).toContainText('已拒绝');
  expect(decisions).toEqual([{ decision: 'rejected', version: 0 }]);
  status = 'pending';
  version++;
  await panel.getByRole('button', { name: '刷新状态' }).click();
  const approve = panel.getByRole('button', { name: '批准 API 接入' });
  await expect(approve).toBeEnabled();
  version++;
  reason = '新的备份系统对接';
  await approve.click();
  await expect(page.getByText('API 申请已更新，请查看最新申请后重新确认')).toBeVisible();
  await expect(panel).toContainText(reason);
  expect(decisions).toEqual([
    { decision: 'rejected', version: 0 },
    { decision: 'approved', version: 2 },
  ]);
  await approve.click();
  await expect(panel).toContainText('已批准');
  await panel.getByRole('button', { name: '撤销 API 接入' }).click();
  await expect(panel).toContainText('已撤销');
  expect(decisions).toEqual([
    { decision: 'rejected', version: 0 },
    { decision: 'approved', version: 2 },
    { decision: 'approved', version: 3 },
    { decision: 'revoked', version: 4 },
  ]);
});

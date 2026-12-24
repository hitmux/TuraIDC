import type { Page, Route } from '@playwright/test';
import { expect, test } from '@playwright/test';

import { adminApiExceptBrowserSession, mockAdminBrowserSession } from './browser-session';

// 卡片视图下的商品拖拽排序：表格视图早就有手柄，卡片视图此前完全缺失排序入口
const PRODUCTS = [
  { id: 11, name: '香港轻量', status: 1, lifecycle_status: 'active', monthly_price: '9.90', stock: 10 },
  { id: 12, name: '香港标准', status: 1, lifecycle_status: 'active', monthly_price: '19.90', stock: 10 },
  { id: 13, name: '香港旗舰', status: 1, lifecycle_status: 'active', monthly_price: '39.90', stock: 10 },
];

const CATEGORY_TREE = [
  {
    id: 56,
    name: '云服务器',
    parent_id: 0,
    level: 1,
    product_type: 'cloud_server',
    first_product_group_id: 56,
    first_product_group_code: 'cloud',
    status: 1,
    children: [] as unknown[],
  },
];

interface MockOptions {
  onSort?: (body: unknown) => void;
}

async function mockAdminApi(page: Page, options: MockOptions = {}) {
  const { onSort } = options;

  await mockAdminBrowserSession(page);

  await page.route(adminApiExceptBrowserSession, async (route: Route) => {
    const url = new URL(route.request().url());
    const method = route.request().method();
    const respond = (data: unknown) =>
      route.fulfill({ contentType: 'application/json', body: JSON.stringify({ code: 0, data }) });

    if (url.pathname.endsWith('/auth/info')) {
      return respond({ admin: { id: 1, username: 'card-drag', nickname: 'card-drag', permissions: ['*'] } });
    }
    if (url.pathname.endsWith('/product-types')) {
      return respond([{ value: 'cloud_server', label: '云服务器', usage_count: 3, product_type: 'cloud_server' }]);
    }
    if (url.pathname.endsWith('/product-groups/tree')) {
      return respond({ tree: CATEGORY_TREE });
    }
    if (url.pathname.endsWith('/products/sort-order') && method === 'POST') {
      onSort?.(route.request().postDataJSON());
      return respond({});
    }
    if (url.pathname.endsWith('/products') && method === 'GET') {
      return respond({ list: PRODUCTS, total: PRODUCTS.length, page: 1, page_size: 20 });
    }

    return respond({});
  });
}

test('卡片视图有拖拽手柄，拖动后按新顺序提交排序', async ({ page }) => {
  const payloads: unknown[] = [];
  await mockAdminApi(page, { onSort: (body) => payloads.push(body) });

  await page.goto('/admin/products', { waitUntil: 'domcontentloaded' });
  await page.getByRole('button', { name: '卡片式' }).click();

  const cards = page.locator('.product-record-card');
  await expect(cards).toHaveCount(3);

  // 卡片视图必须自带拖拽手柄（导出 isProductCardView 分支此前没有排序入口）
  const handles = page.locator('.product-record-drag');
  await expect(handles).toHaveCount(3);

  // 把第一张卡片拖到最后一张上；排序请求是拖完后再发的，必须等响应而不是立即断言。
  // 拖拽改成了实时让位：dragover 时按指针落在目标卡片的上下半区决定插入点，
  // 所以要显式拖到下半部，才能稳定表达「放到这一张之后」。
  const sortResponse = page.waitForResponse(
    (response) => response.url().endsWith('/products/sort-order') && response.request().method() === 'POST',
  );
  const lastCardBox = await cards.nth(2).boundingBox();
  await handles.first().dragTo(cards.nth(2), {
    targetPosition: { x: 12, y: Math.max((lastCardBox?.height ?? 80) - 8, 40) },
  });

  const body = (await sortResponse).request().postDataJSON() as { product_ids?: number[] };
  expect(body.product_ids).toEqual([12, 13, 11]);
  // onSort 在 route handler 里异步执行，waitForRequest 只等到请求发出；
  // 并行跑多个 spec 时 handler 还没跑完就断言会拿到空数组
  await expect.poll(() => payloads.length).toBe(1);
});

test('实时让位后 drop 命中被拖元素自身仍能提交排序（P2-10）', async ({ page }) => {
  const payloads: unknown[] = [];
  await mockAdminApi(page, { onSort: (body) => payloads.push(body) });

  await page.goto('/admin/products', { waitUntil: 'domcontentloaded' });
  await page.getByRole('button', { name: '卡片式' }).click();

  const cards = page.locator('.product-record-card');
  await expect(cards).toHaveCount(3);

  const sortResponse = page.waitForResponse(
    (response) => response.url().endsWith('/products/sort-order') && response.request().method() === 'POST',
  );

  // 模拟 dragover 实时重排后指针最终停在被拖卡片自身上触发 drop
  await page.evaluate(() => {
    const dt = new DataTransfer();
    const list = document.querySelectorAll('.product-record-card');
    const first = list[0] as HTMLElement;
    const second = list[1] as HTMLElement;
    const secondRect = second.getBoundingClientRect();

    first
      .querySelector('.product-record-drag')
      ?.dispatchEvent(new DragEvent('dragstart', { bubbles: true, cancelable: true, dataTransfer: dt }));
    second.dispatchEvent(
      new DragEvent('dragover', {
        bubbles: true,
        cancelable: true,
        dataTransfer: dt,
        clientX: secondRect.left + 12,
        clientY: secondRect.top + secondRect.height * 0.8,
      }),
    );
    // 重排完成后在被拖元素自身触发 drop
    first.dispatchEvent(new DragEvent('drop', { bubbles: true, cancelable: true, dataTransfer: dt }));
    first.dispatchEvent(new DragEvent('dragend', { bubbles: true, cancelable: true, dataTransfer: dt }));
  });

  const body = (await sortResponse).request().postDataJSON() as { product_ids?: number[] };
  expect(body.product_ids).toEqual([12, 11, 13]);
  await expect.poll(() => payloads.length).toBe(1);
});

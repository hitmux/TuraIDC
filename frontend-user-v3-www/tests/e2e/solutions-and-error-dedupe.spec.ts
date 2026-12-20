import type { Page } from "@playwright/test";
import { expect, test } from "@playwright/test";

async function mockSiteCatalog(page: Page, options: { failPurchaseContext?: boolean } = {}) {
  await page.route("**/api/v2/client/auth/browser-session*", (route) =>
    route.fulfill({
      contentType: "application/json; charset=utf-8",
      body: JSON.stringify({
        code: 0,
        data: { authenticated: false, csrf_token: null },
      }),
    }),
  );

  await page.route("**/api/v2/site/**", async (route) => {
    const pathname = new URL(route.request().url()).pathname.replace(/^\/api/, "");
    const respond = (data: unknown) =>
      route.fulfill({
        contentType: "application/json; charset=utf-8",
        body: JSON.stringify({ code: 0, message: "ok", data }),
      });

    if (pathname === "/v2/site/config") {
      return respond({ site_name: "Test Site", product_display_mode: "card" });
    }
    if (pathname === "/v2/site/product-purchase-context" && options.failPurchaseContext) {
      return route.fulfill({
        contentType: "application/json; charset=utf-8",
        body: JSON.stringify({ code: 42200, message: "目录服务暂时维护" }),
      });
    }
    if (pathname === "/v2/site/product-types") {
      return respond({
        list: [
          {
            id: 1,
            value: "vps",
            label: "云服务器",
            first_product_group_code: "vps",
            product_type: "cloud_server",
            product_count: 2,
            group_count: 1,
          },
        ],
      });
    }
    if (pathname === "/v2/site/product-groups") {
      return respond({ list: [] });
    }
    return respond({ list: [], total: 0 });
  });
}

test("解决方案列表与详情路径正常渲染且切换英文时标题同步更新", async ({ page }) => {
  await mockSiteCatalog(page);

  await page.goto("/solutions", { waitUntil: "domcontentloaded" });
  await expect(page.locator("h1.si-title")).toBeVisible({ timeout: 15000 });
  const cards = page.locator(".si-card");
  await expect(cards).toHaveCount(7);

  await page.locator('.si-card[href="/solutions/ecommerce"]').click();
  await expect(page).toHaveURL(/\/solutions\/ecommerce$/);
  await expect(page.locator("h1.sd-title")).toBeVisible({ timeout: 15000 });

  await page.evaluate(() => {
    window.localStorage.setItem("turaidc-locale:www", "en_US");
  });
  await page.reload({ waitUntil: "domcontentloaded" });
  await expect(page.locator("h1.sd-title")).toBeVisible({ timeout: 15000 });
  await expect(page.locator("h1.sd-title")).toContainText("E-Commerce Solution", { timeout: 15000 });
  await expect.poll(() => page.title(), { timeout: 15000 }).toContain("Industry solution");
});

test("商品目录业务错误经拦截器提示后不再重复弹错", async ({ page }) => {
  await mockSiteCatalog(page, { failPurchaseContext: true });

  await page.goto("/products", { waitUntil: "domcontentloaded" });
  await expect(page.locator(".el-message--error").filter({ hasText: "目录服务暂时维护" })).toHaveCount(1, {
    timeout: 15000,
  });
});

import type { Page } from "@playwright/test";
import { expect, test } from "@playwright/test";

async function mockPublicSite(page: Page) {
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
      return respond({
        site_name: "Hitmux Cloud",
        site_logo: "/branding/hitmux-logo.svg",
        site_favicon: "/branding/hitmux-logo.svg",
      });
    }
    if (pathname === "/v2/site/home") {
      return respond({
        hero: { slides: [] },
        notices: [],
        root_groups: [],
        product_types: [],
        group_catalog_map: {},
      });
    }
    if (pathname === "/v2/site/product-types") {
      return respond({ list: [] });
    }
    return respond({ list: [], total: 0 });
  });
}

test("无需登录的官网公开页面不触发 Turnstile 门禁且顶栏品牌字深色清晰可见", async ({ page }) => {
  await mockPublicSite(page);
  let turnstileVerifyCalled = false;
  await page.route("**/turnstile-verify*", (route) => {
    turnstileVerifyCalled = true;
    return route.abort();
  });

  await page.goto("/", { waitUntil: "domcontentloaded" });

  const brandText = page.locator("header .logo-brand-text");
  await expect(brandText).toBeVisible({ timeout: 15000 });
  await expect(brandText).toHaveText("Hitmux Cloud");

  // 首页浅色覆盖顶栏上的品牌字不能被覆写为纯白导致不可见
  const color = await brandText.evaluate((el) => getComputedStyle(el).color);
  expect(color).not.toBe("rgb(255, 255, 255)");

  // 公开页面不渲染 Turnstile 门禁、不触发登录态人机验证
  await expect(page.locator(".turnstile-auth-gate")).toHaveCount(0);
  expect(turnstileVerifyCalled).toBe(false);
});

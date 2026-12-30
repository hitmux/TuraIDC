import type { Page } from "@playwright/test";
import { expect, test } from "@playwright/test";

async function mockSiteApi(page: Page) {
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
        service_email: "support@hitmux.example",
        service_qq_group: "100000000",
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
    if (pathname.startsWith("/v2/site/legal/")) {
      return respond({ kind: pathname.split("/").pop(), sections: [] });
    }
    if (pathname === "/v2/site/product-types") {
      return respond({ list: [] });
    }
    return respond({ list: [], total: 0 });
  });
}

test("首页隐藏多余板块、展示 Hitmux 版权与法务入口", async ({ page }) => {
  await mockSiteApi(page);
  await page.goto("/", { waitUntil: "domcontentloaded" });

  const footer = page.locator("footer.site-footer");
  await expect(footer).toBeVisible({ timeout: 15000 });
  await expect(page.locator("header .logo-image--square")).toBeVisible();
  await expect(page.locator("header .logo-brand-text")).toHaveText("Hitmux Cloud");
  await expect(footer).toContainText("Copyright (c) 2026 Hitmux LLC");
  await expect(footer).toContainText("All rights reserved.");
  await expect(footer.locator('a[href="/refund-policy"]')).toBeVisible();
  await expect(footer.locator('a[href="/terms"]')).toBeVisible();
  await expect(footer.locator('a[href="/privacy"]')).toBeVisible();
  await expect(footer.locator('a[href="/open-source"]')).toHaveCount(0);
  await expect(footer.locator('a[href*="github.com/25Cloud/TuraIDC"]')).toHaveCount(0);

  // 默认隐藏 partners / solutions / ai_skill 板块
  await expect(page.locator(".home-partner-section, .home-solution-section, .home-ai-skill-section")).toHaveCount(0);
});

test("关于我们页面底部展示 TuraIDC 署名链接且桌面/移动端均可索引可见", async ({ page }) => {
  await mockSiteApi(page);
  await page.goto("/about", { waitUntil: "domcontentloaded" });

  const attribution = page.locator(".about-attribution");
  await expect(attribution).toBeVisible({ timeout: 15000 });
  await expect(attribution).toContainText("The core system is built on TuraIDC.");
  const link = attribution.locator('a[href="https://github.com/25Cloud/TuraIDC"]');
  await expect(link).toBeVisible();
  await expect(link).toHaveText("TuraIDC");

  // 搜索引擎不得通过 robots 排除关于我们页面
  const robotsContent = await page.locator('meta[name="robots"]').getAttribute("content");
  expect(robotsContent ?? "").not.toMatch(/noindex/i);

  // 移动端正常可见
  await page.setViewportSize({ width: 390, height: 844 });
  await expect(attribution).toBeVisible();
  await expect(link).toBeVisible();
});

test("退款协议独立页与旧站 URL 跳转兼容生效", async ({ page }) => {
  await mockSiteApi(page);

  await page.goto("/knowledgebaseview?id=2", { waitUntil: "domcontentloaded" });
  await expect(page).toHaveURL(/\/refund-policy$/);
  await expect(page.locator(".legal-card h1")).toContainText("退款协议");
  await expect(page.locator(".legal-body")).toContainText("适用范围");

  await page.goto("/knowledgebaseview?id=1", { waitUntil: "domcontentloaded" });
  await expect(page).toHaveURL(/\/terms$/);

  await page.goto("/knowledgebaseview?id=3", { waitUntil: "domcontentloaded" });
  await expect(page).toHaveURL(/\/privacy$/);

  await page.goto("/cart?fid=2", { waitUntil: "domcontentloaded" });
  await expect(page).toHaveURL(/\/products$/);

  await page.goto("/knowledgebase", { waitUntil: "domcontentloaded" });
  await expect(page).toHaveURL(/\/help$/);

  await page.goto("/news", { waitUntil: "domcontentloaded" });
  await expect(page).toHaveURL(/\/notices$/);

  await page.goto("/open-source", { waitUntil: "domcontentloaded" });
  await expect(page).toHaveURL(/\/about$/);
});

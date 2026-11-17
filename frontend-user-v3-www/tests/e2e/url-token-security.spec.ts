import { expect, test } from "@playwright/test";

for (const query of [
  "_token=url-token-fixture",
  "_token=url-token-fixture&_token=second-token-fixture",
]) {
  test(`URL 令牌不会恢复登录态：${query}`, async ({ page, context }) => {
    const authorizationHeaders: string[] = [];
    await context.addCookies([
      {
        name: "client_token",
        value: "old-token-fixture",
        url: "http://127.0.0.1:5176",
      },
    ]);
    await page.addInitScript(() => {
      localStorage.setItem("client_token", "old-token-fixture");
    });
    await page.route("**/api/**", async (route) => {
      authorizationHeaders.push(route.request().headers().authorization || "");
      await route.fulfill({
        contentType: "application/json",
        body: JSON.stringify({
          code: 0,
          message: "ok",
          data: { list: [], total: 0 },
        }),
      });
    });

    await page.goto(`/?${query}&keep=1#faq`);

    await expect(page).toHaveURL("http://127.0.0.1:5176/?keep=1#faq");
    await expect(page.locator("#app")).not.toBeEmpty();
    expect(
      await page.evaluate(() => localStorage.getItem("client_token")),
    ).toBeNull();
    expect(
      (await context.cookies()).some(
        (cookie) => cookie.name === "client_token",
      ),
    ).toBe(false);
    expect(
      authorizationHeaders.some((header) =>
        /url-token-fixture|second-token-fixture/.test(header),
      ),
    ).toBe(false);
  });
}

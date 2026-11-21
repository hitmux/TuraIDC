import { expect, test, type Page } from "@playwright/test";

async function mockWebsiteApi(page: Page) {
  const authorizationHeaders: string[] = [];
  const profileRequests: string[] = [];

  await page.route("**/api/**", async (route) => {
    const request = route.request();
    const authorization = request.headers().authorization || "";
    const isProfile = new URL(request.url()).pathname.endsWith("/auth/info");
    authorizationHeaders.push(authorization);
    if (isProfile) profileRequests.push(authorization);

    await route.fulfill({
      json: {
        code: 0,
        data: isProfile ? { nickname: "正常会话" } : { list: [], total: 0 },
      },
    });
  });

  return { authorizationHeaders, profileRequests };
}

const sessionToken = "existing-session-fixture";
const preservedQuery = "keep=1&tag=one&tag=two#faq";

for (const query of [
  "_token=url-token-fixture",
  "_token",
  "_token=",
  "_token=&_token=url-token-fixture",
  "_token=first-url-token&_token=second-url-token",
]) {
  test(`清理 _token 且保留 Cookie 会话（${query}）`, async ({
    page,
    context,
    baseURL,
  }) => {
    await context.addCookies([
      { name: "client_token", value: sessionToken, url: baseURL! },
    ]);
    const { authorizationHeaders, profileRequests } =
      await mockWebsiteApi(page);

    await page.goto(`/about?${query}&${preservedQuery}`);

    await expect(page).toHaveURL(`/about?${preservedQuery}`);
    await expect(page.locator(".header-user-name")).toHaveText("正常会话");
    expect(profileRequests).toEqual([`Bearer ${sessionToken}`]);
    expect(
      authorizationHeaders.every(
        (value) => !value || value === `Bearer ${sessionToken}`,
      ),
    ).toBe(true);
    expect(await context.cookies()).toEqual(
      expect.arrayContaining([
        expect.objectContaining({ name: "client_token", value: sessionToken }),
      ]),
    );
  });
}

test("兼容原有存储会话并继续用它请求用户资料", async ({ page, context }) => {
  const { profileRequests } = await mockWebsiteApi(page);
  await page.addInitScript(
    (token) => localStorage.setItem("client_token", token),
    sessionToken,
  );

  await page.goto(`/?_token=another-url-token&${preservedQuery}`);

  await expect(page).toHaveURL(`/?${preservedQuery}`);
  await expect(page.locator(".header-user-name")).toHaveText("正常会话");
  expect(profileRequests).toEqual([`Bearer ${sessionToken}`]);
  expect(await context.cookies()).toEqual(
    expect.arrayContaining([
      expect.objectContaining({ name: "client_token", value: sessionToken }),
    ]),
  );
});

test("匿名访问清理参数后仍以匿名身份加载页面", async ({ page, context }) => {
  const { authorizationHeaders, profileRequests } = await mockWebsiteApi(page);

  await page.goto(`/?_token=&_token=url-token-fixture&${preservedQuery}`);

  await expect(page).toHaveURL(`/?${preservedQuery}`);
  await expect(page.locator("#app")).not.toBeEmpty();
  await expect.poll(() => authorizationHeaders.length).toBeGreaterThan(0);
  expect(profileRequests).toEqual([]);
  expect(authorizationHeaders.every((value) => value === "")).toBe(true);
  expect(
    await page.evaluate(() => localStorage.getItem("client_token")),
  ).toBeNull();
  expect(
    (await context.cookies()).some((cookie) => cookie.name === "client_token"),
  ).toBe(false);
});

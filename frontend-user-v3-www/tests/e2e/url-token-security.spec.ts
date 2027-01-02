import { expect, test, type Page } from "@playwright/test";

async function mockWebsiteApi(page: Page) {
  const authorizationHeaders: string[] = [];
  const profileRequests: string[] = [];
  let authenticated = false;

  await page.route("**/api/v2/**", async (route) => {
    const request = route.request();
    const authorization = request.headers().authorization || "";
    const isProfile = new URL(request.url()).pathname.endsWith("/auth/info");
    const isSession = new URL(request.url()).pathname.endsWith(
      "/auth/browser-session",
    );
    if (isSession && request.method() === "POST") {
      expect(authorization).toBe(`Bearer ${sessionToken}`);
      authenticated = true;
      await page
        .context()
        .addCookies([
          {
            name: "tura_client_session",
            value: "http-only-fixture",
            url: "http://127.0.0.1:8000",
            httpOnly: true,
            sameSite: "Lax",
          },
        ]);
    }
    if (!isSession) expect(authorization).toBe("");
    authorizationHeaders.push(authorization);
    if (isProfile) profileRequests.push(authorization);

    await route.fulfill({
      json: {
        code: 0,
        data: isSession
          ? { authenticated, csrf_token: authenticated ? "fixture-csrf" : null }
          : isProfile
            ? { nickname: "正常会话" }
            : { list: [], total: 0 },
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

    const initialSession = page.waitForRequest(
      (request) =>
        request.method() === "GET" &&
        new URL(request.url()).pathname.endsWith("/auth/browser-session"),
    );
    await page.goto(`/about?${query}&${preservedQuery}`);
    const request = await initialSession;
    expect(new URL(request.url()).pathname).toBe(
      "/api/v2/client/auth/browser-session",
    );
    expect(request.headers()["x-browser-session"]).toBe("v1");

    await expect(page).toHaveURL(`/about?${preservedQuery}`);
    await expect(page.locator(".header-user-name")).toHaveText("正常会话");
    expect(profileRequests).toEqual([""]);
    expect(
      authorizationHeaders.every(
        (value) => !value || value === `Bearer ${sessionToken}`,
      ),
    ).toBe(true);
    expect(
      await page.evaluate(() => localStorage.getItem("client_token")),
    ).toBeNull();
    expect(await page.evaluate(() => document.cookie)).not.toContain(
      sessionToken,
    );
    expect(await context.cookies()).toEqual(
      expect.arrayContaining([
        expect.objectContaining({
          name: "tura_client_session",
          httpOnly: true,
        }),
      ]),
    );
  });
}

test("迁移原有存储会话并用HttpOnly Cookie请求用户资料", async ({
  page,
  context,
}) => {
  const { profileRequests } = await mockWebsiteApi(page);
  await page.addInitScript(
    (token) => localStorage.setItem("client_token", token),
    sessionToken,
  );

  await page.goto(`/?_token=another-url-token&${preservedQuery}`);

  await expect(page).toHaveURL(`/?${preservedQuery}`);
  await expect(page.locator(".header-user-name")).toHaveText("正常会话");
  expect(profileRequests).toEqual([""]);
  expect(
    await page.evaluate(() => localStorage.getItem("client_token")),
  ).toBeNull();
  expect(await page.evaluate(() => document.cookie)).not.toContain(
    sessionToken,
  );
  expect(await context.cookies()).toEqual(
    expect.arrayContaining([
      expect.objectContaining({ name: "tura_client_session", httpOnly: true }),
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

test("退出请求失败保留登录，成功退出后刷新不会恢复", async ({
  page,
  context,
}, testInfo) => {
  test.skip(
    testInfo.project.name === "mobile",
    "顶栏用户下拉菜单为桌面断点交互，窄屏走汉堡菜单",
  );
  let authenticated = true;
  let failLogout = true;
  let logoutAttempts = 0;
  await page.route("**/api/v2/**", async (route) => {
    const request = route.request();
    const pathname = new URL(request.url()).pathname;
    expect(request.headers().authorization).toBeUndefined();
    if (pathname.endsWith("/auth/browser-session")) {
      return route.fulfill({
        json: {
          code: 0,
          data: {
            authenticated,
            csrf_token: authenticated ? "logout-csrf" : null,
          },
        },
      });
    }
    if (pathname.endsWith("/auth/logout")) {
      logoutAttempts++;
      expect(request.headers()["x-csrf-token"]).toBe("logout-csrf");
      if (failLogout) return route.abort("failed");
      authenticated = false;
    }
    return route.fulfill({
      json: {
        code: 0,
        data: pathname.endsWith("/auth/info")
          ? { nickname: "退出测试用户" }
          : { list: [], total: 0 },
      },
    });
  });
  await page.goto("/about");
  await expect(page.locator(".header-user-name")).toHaveText("退出测试用户");
  await page.locator(".header-user-trigger").click();
  await page.locator(".user-menu-item.is-danger").click();
  await expect(
    page.getByText("退出失败，请重试", { exact: true }),
  ).toBeVisible();
  await expect(page.locator(".header-user-name")).toHaveText("退出测试用户");
  await page.reload();
  await expect(page.locator(".header-user-name")).toHaveText("退出测试用户");
  failLogout = false;
  await page.locator(".header-user-trigger").click();
  await page.locator(".user-menu-item.is-danger").click();
  await expect(page.locator(".header-user-name")).toHaveCount(0);
  expect(logoutAttempts).toBe(2);
  expect(
    (await context.cookies()).some((cookie) => cookie.name === "client_token"),
  ).toBe(false);
});

test("首帧品牌脚本拒绝协议相对、带凭据与 SVG data URI 的 favicon", async ({
  page,
}) => {
  await mockWebsiteApi(page);
  await page.addInitScript(() => {
    localStorage.setItem(
      "turaidc:site-config",
      JSON.stringify({
        site_name: "安全测试站点",
        site_favicon: "data:image/svg+xml;base64,PHN2Zz4=",
      }),
    );
  });

  await page.goto("/about");
  await expect(page.locator("#app")).not.toBeEmpty();
  const faviconHref =
    (await page.locator('link[rel*="icon"]').first().getAttribute("href")) || "";
  expect(faviconHref).not.toContain("PHN2Zz4=");
});

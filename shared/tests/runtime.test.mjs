import assert from "node:assert/strict";

import { deriveInitials } from "../runtime/branding.ts";
import { createSessionDriver } from "../runtime/session.ts";

assert.equal(deriveInitials("图拉云"), "图拉");
assert.equal(deriveInitials("Cloud Union"), "CU");

const storage = new Map();
// 每条 Cookie 记成 { key, value, domain }，domain 为空串表示 host-only。
// 真实浏览器允许同名 Cookie 按不同 domain 并存，document.cookie 会把它们
// 按顺序全部列出、且不暴露 domain。
const jar = [];
const cookieWrites = [];

function setJarCookie(key, value, domain = "") {
  for (let index = jar.length - 1; index >= 0; index -= 1) {
    if (jar[index].key === key && jar[index].domain === domain) {
      jar.splice(index, 1);
    }
  }
  jar.push({ key, value, domain });
}

function hasJarCookie(key) {
  return jar.some((item) => item.key === key);
}

const documentMock = {};
Object.defineProperty(documentMock, "cookie", {
  get() {
    return jar
      .map(
        (item) =>
          `${encodeURIComponent(item.key)}=${encodeURIComponent(item.value)}`,
      )
      .join("; ");
  },
  set(value) {
    cookieWrites.push(String(value));
    const [pair, ...parts] = String(value).split("; ");
    const [rawKey, rawValue = ""] = pair.split("=");
    const key = decodeURIComponent(rawKey);
    const domainPart = parts.find((part) => part.startsWith("domain="));
    const domain = domainPart ? domainPart.slice("domain=".length) : "";
    const maxAgePart = parts.find((part) => part.startsWith("max-age="));
    const dropSameSlot = () => {
      for (let index = jar.length - 1; index >= 0; index -= 1) {
        if (jar[index].key === key && jar[index].domain === domain) {
          jar.splice(index, 1);
        }
      }
    };
    if (maxAgePart === "max-age=0") {
      dropSameSlot();
      return;
    }
    dropSameSlot();
    jar.push({ key, value: decodeURIComponent(rawValue), domain });
  },
});

global.window = {
  location: { protocol: "http:", hostname: "" },
  localStorage: {
    getItem(key) {
      return storage.get(key) || null;
    },
    setItem(key, value) {
      storage.set(key, String(value));
    },
    removeItem(key) {
      storage.delete(key);
    },
  },
};
global.document = documentMock;

const calls = [];
const driver = createSessionDriver({
  tokenKey: "token",
  lastActiveKey: "active_at",
  apiBaseURL: "https://api.example.test/api",
  role: "client",
  fetchImpl: async (url, init) => {
    calls.push({ url, ...init });
    return Response.json({
      code: 0,
      data:
        init.method === "POST"
          ? { authenticated: true, csrf_token: "csrf-only" }
          : { authenticated: false, csrf_token: null },
    });
  },
});

setJarCookie("token", "old-bearer");
const restored = await Promise.all([
  driver.ensureSession(),
  driver.ensureSession(),
]);
assert.deepEqual(restored, [true, true]);
assert.equal(calls.length, 2);
assert.equal(calls[0].headers.Authorization, undefined);
assert.equal(calls[1].headers.Authorization, "Bearer old-bearer");
assert.equal(calls[1].credentials, "include");
assert.equal(hasJarCookie("token"), false);
assert.equal(
  cookieWrites.every((value) => value.includes("max-age=0")),
  true,
);
assert.deepEqual(await driver.requestHeaders("POST"), {
  "X-Browser-Session": "v1",
  "X-CSRF-TOKEN": "csrf-only",
});
assert.deepEqual(await driver.requestHeaders("GET"), {
  "X-Browser-Session": "v1",
});
assert.equal(driver.getSessionIdentity(), "csrf-only");
assert.equal(
  [...storage.values()].some((value) => value.includes("bearer")),
  false,
);
driver.clearSession();
assert.equal(driver.isLoggedIn(), false);
assert.equal(driver.getSessionIdentity(), "");

// HttpOnly 会话恢复不读取或重写 bearer，角色使用独立端点。
const adminCalls = [];
const admin = createSessionDriver({
  tokenKey: "admin_token",
  lastActiveKey: "admin_active",
  apiBaseURL: "/api///",
  role: "admin",
  fetchImpl: async (url, init) => {
    adminCalls.push({ url, ...init });
    return Response.json({
      code: 0,
      data: { authenticated: true, csrf_token: "admin-csrf" },
    });
  },
});
assert.equal(await admin.ensureSession(), true);
assert.equal(adminCalls[0].url, "/api/v2/admin/auth/browser-session");
assert.equal(adminCalls[0].headers.Authorization, undefined);
assert.equal(driver.isLoggedIn(), false);

// 网络失败保留待迁移凭据，重试成功才删除。
storage.set("retry_token", "legacy-local");
let retryCount = 0;
const retry = createSessionDriver({
  tokenKey: "retry_token",
  lastActiveKey: "retry_active",
  apiBaseURL: "/api",
  role: "client",
  fetchImpl: async (_url, init) => {
    if (++retryCount === 1) throw new Error("offline");
    return Response.json({
      code: 0,
      data: { authenticated: init.method === "POST", csrf_token: "retry-csrf" },
    });
  },
});
assert.equal(await retry.ensureSession(), false);
assert.equal(storage.get("retry_token"), "legacy-local");
assert.equal(await retry.ensureSession(), true);
assert.equal(storage.has("retry_token"), false);

// 同名历史 Cookie 跨域并存（host-only 旧值 + .主域 新值）：
// 1) 空闲判定必须取全部候选值中的最新时间戳，避免旧 host-only 误判超时；
// 2) acceptSession / clearSession 必须清理所有域变体的残留 Cookie。
global.window.location.hostname = "idc.25y.cn";
jar.length = 0;
const freshActivity = Date.now();
setJarCookie("cross_token", "stale-host-token", "");
setJarCookie("cross_active", "1", "");
setJarCookie("cross_token", "fresh-parent-token", ".25y.cn");
setJarCookie("cross_active", String(freshActivity), ".25y.cn");

const crossDomainDriver = createSessionDriver({
  tokenKey: "cross_token",
  lastActiveKey: "cross_active",
  apiBaseURL: "/api",
  role: "client",
  idleTimeoutMs: 60_000,
  cookieDomain: ".25y.cn",
  fetchImpl: async () =>
    Response.json({
      code: 0,
      data: { authenticated: true, csrf_token: "cross-csrf" },
    }),
});
assert.equal(await crossDomainDriver.ensureSession(), true);
assert.equal(crossDomainDriver.isSessionExpired(), false);
assert.equal(storage.get("cross_active"), String(freshActivity));
assert.equal(jar.filter((item) => item.key === "cross_token").length, 0);
assert.equal(jar.filter((item) => item.key === "cross_active").length, 0);

setJarCookie("cross_token", "leftover-host", "");
setJarCookie("cross_token", "leftover-parent", ".25y.cn");
setJarCookie("cross_active", "1", "");
setJarCookie("cross_active", "2", "25y.cn");
crossDomainDriver.clearSession();
assert.equal(jar.filter((item) => item.key === "cross_token").length, 0);
assert.equal(jar.filter((item) => item.key === "cross_active").length, 0);
global.window.location.hostname = "";

// 并发标签页先完成旋转时，仅重读 Cookie 状态，不重复交换。
setJarCookie("rotated_token", "already-rotated");
let rotationCount = 0;
const rotated = createSessionDriver({
  tokenKey: "rotated_token",
  lastActiveKey: "rotated_active",
  apiBaseURL: "/api",
  role: "client",
  fetchImpl: async (_url, init) => {
    rotationCount++;
    if (init.method === "POST")
      return Response.json({ code: 40100 }, { status: 401 });
    return Response.json({
      code: 0,
      data: { authenticated: rotationCount === 3, csrf_token: "new-csrf" },
    });
  },
});
assert.equal(await rotated.ensureSession(), true);
assert.equal(rotationCount, 3);
assert.equal(hasJarCookie("rotated_token"), false);

// 登出后迟到的恢复响应不得把客户端登录态复活。
let complete;
const pending = createSessionDriver({
  tokenKey: "race_token",
  lastActiveKey: "race_active",
  apiBaseURL: "/api",
  role: "client",
  fetchImpl: () =>
    new Promise((resolve) => {
      complete = resolve;
    }),
});
const waiting = pending.ensureSession();
pending.clearSession();
complete(
  Response.json({
    code: 0,
    data: { authenticated: true, csrf_token: "stale-csrf" },
  }),
);
assert.equal(await waiting, false);
assert.equal(pending.isLoggedIn(), false);

// Reloading an idle session must revoke the HttpOnly session before clearing activity.
storage.set("idle_active", String(Date.now() - 10000));
const idleCalls = [];
let idleCookie = true;
const idle = createSessionDriver({
  tokenKey: "idle_token",
  lastActiveKey: "idle_active",
  apiBaseURL: "/api",
  role: "client",
  idleTimeoutMs: 1000,
  fetchImpl: async (url, init) => {
    idleCalls.push({ url, ...init });
    if (url.endsWith("/logout")) {
      idleCookie = false;
      return Response.json({ code: 0 });
    }
    return Response.json({
      code: 0,
      data: { authenticated: idleCookie, csrf_token: "idle-csrf" },
    });
  },
});
assert.equal(await idle.ensureSession(), false);
assert.equal(idleCalls[1].url, "/api/v2/client/auth/logout");
assert.equal(idleCalls[1].headers["X-CSRF-TOKEN"], "idle-csrf");
assert.equal(storage.has("idle_active"), false);
assert.equal(await idle.ensureSession(true), false);
assert.equal(
  idleCalls.filter((call) => call.url.endsWith("/logout")).length,
  1,
);

// Storage denial must not break successful cookie authentication or local logout.
const savedStorage = window.localStorage;
window.localStorage = new Proxy(
  {},
  {
    get: () => () => {
      throw new Error("storage denied");
    },
  },
);
const blocked = createSessionDriver({
  tokenKey: "blocked_token",
  lastActiveKey: "blocked_active",
  apiBaseURL: "/api",
  role: "client",
  fetchImpl: async () =>
    Response.json({
      code: 0,
      data: { authenticated: true, csrf_token: "blocked-csrf" },
    }),
});
assert.equal(await blocked.ensureSession(), true);
blocked.touchSessionActivity();
blocked.clearSession();
assert.equal(blocked.isLoggedIn(), false);
window.localStorage = savedStorage;

// A failed logout preserves authenticated state and activity; successful retry clears both.
let logoutFails = true;
const logoutDriver = createSessionDriver({
  tokenKey: "logout_token",
  lastActiveKey: "logout_active",
  apiBaseURL: "/api",
  role: "client",
  fetchImpl: async (url) => {
    if (url.endsWith("/logout")) {
      if (logoutFails) throw new Error("offline");
      return Response.json({ code: 0 });
    }
    return Response.json({
      code: 0,
      data: { authenticated: true, csrf_token: "logout-csrf" },
    });
  },
});
await logoutDriver.ensureSession();
await assert.rejects(logoutDriver.logout(), /offline/);
assert.equal(logoutDriver.isLoggedIn(), true);
assert.equal(storage.has("logout_active"), true);
logoutFails = false;
await logoutDriver.logout();
assert.equal(logoutDriver.isLoggedIn(), false);
assert.equal(storage.has("logout_active"), false);

// A failed idle revoke cannot send a subsequent business write or reset the idle clock.
storage.set("failed_idle_active", String(Date.now() - 10000));
const failedIdle = createSessionDriver({
  tokenKey: "failed_idle_token",
  lastActiveKey: "failed_idle_active",
  apiBaseURL: "/api",
  role: "client",
  idleTimeoutMs: 1000,
  fetchImpl: async (url) => {
    if (url.endsWith("/logout")) throw new Error("offline");
    return Response.json({
      code: 0,
      data: { authenticated: true, csrf_token: "idle-csrf" },
    });
  },
});
await assert.rejects(failedIdle.requestHeaders("POST"), /已过期/);
assert.equal(failedIdle.isLoggedIn(), false);
assert.ok(Number(storage.get("failed_idle_active")) < Date.now() - 1000);

// Legacy activity cookies retain their timestamp when credentials migrate to HttpOnly.
const previousActivity = Date.now() - 500;
setJarCookie("legacy_active", String(previousActivity));
const legacyActivity = createSessionDriver({
  tokenKey: "legacy_activity_token",
  lastActiveKey: "legacy_active",
  apiBaseURL: "/api",
  role: "client",
  fetchImpl: async () =>
    Response.json({
      code: 0,
      data: { authenticated: true, csrf_token: "legacy-activity-csrf" },
    }),
});
assert.equal(await legacyActivity.ensureSession(), true);
assert.equal(storage.get("legacy_active"), String(previousActivity));

// BUG-H1: 未登录用户的陈旧 lastActiveKey 不得触发会话过期锁死，acceptSession(!authenticated) 应清理陈旧时间戳。
storage.set("stale_guest_active", String(Date.now() - 60000));
setJarCookie("stale_guest_active", String(Date.now() - 60000));
let staleGuestCalls = 0;
const staleGuest = createSessionDriver({
  tokenKey: "stale_guest_token",
  lastActiveKey: "stale_guest_active",
  apiBaseURL: "/api",
  role: "client",
  idleTimeoutMs: 1000,
  fetchImpl: async () => {
    staleGuestCalls += 1;
    return Response.json({
      code: 0,
      data: { authenticated: false, csrf_token: null },
    });
  },
});
assert.equal(await staleGuest.ensureSession(), false);
assert.equal(storage.has("stale_guest_active"), false);
assert.equal(hasJarCookie("stale_guest_active"), false);
assert.equal(staleGuest.isSessionExpired(), false);
// 已就绪且未认证时，再次 ensureSession 不应因陈旧时间戳反复打接口
assert.equal(await staleGuest.ensureSession(), false);
assert.equal(staleGuestCalls, 1);
// 未认证用户发起登录 POST 时，requestHeaders 必须放行而不能抛「登录会话已过期」
assert.deepEqual(await staleGuest.requestHeaders("POST"), {
  "X-Browser-Session": "v1",
});

// 直接调用 acceptSession({ authenticated: false }) 也必须清掉陈旧时间戳
storage.set("stale_guest_active", String(Date.now() - 60000));
staleGuest.acceptSession({ authenticated: false, csrf_token: null });
assert.equal(storage.has("stale_guest_active"), false);
assert.equal(staleGuest.isSessionExpired(), false);

// 即使 browser-session 网络失败，未认证状态下的陈旧时间戳也不应阻断后续登录请求头构造
storage.set("offline_guest_active", String(Date.now() - 60000));
const offlineGuest = createSessionDriver({
  tokenKey: "offline_guest_token",
  lastActiveKey: "offline_guest_active",
  apiBaseURL: "/api",
  role: "client",
  idleTimeoutMs: 1000,
  fetchImpl: async () => {
    throw new Error("network down");
  },
});
assert.equal(offlineGuest.isSessionExpired(), false);
assert.deepEqual(await offlineGuest.requestHeaders("POST"), {
  "X-Browser-Session": "v1",
});

// FE-04: 旧 Bearer 迁移返回 401/403（或 code=40100）且随后 GET 确认未登录时，必须清理旧凭据并就绪放行，避免死循环重试；
// HTTPS 下同步清理带 `; Secure` 的变体；5xx/网络错误则保留旧凭据以便后续重试。
for (const rejection of [
  { name: "401", status: 401, code: 40100 },
  { name: "403", status: 403, code: 40300 },
]) {
  const tokenKey = `stale_${rejection.name}_token`;
  const activeKey = `stale_${rejection.name}_active`;
  storage.set(tokenKey, "dead-legacy-local");
  setJarCookie(tokenKey, "dead-legacy-cookie");
  setJarCookie(activeKey, String(Date.now() - 1000));
  cookieWrites.length = 0;
  global.window.location.protocol = "https:";

  let fetchCount = 0;
  const rejectedDriver = createSessionDriver({
    tokenKey,
    lastActiveKey: activeKey,
    apiBaseURL: "/api",
    role: "client",
    fetchImpl: async (_url, init) => {
      fetchCount += 1;
      if (init.method === "POST") {
        return Response.json(
          { code: rejection.code, message: "invalid token" },
          { status: rejection.status },
        );
      }
      return Response.json({
        code: 0,
        data: { authenticated: false, csrf_token: null },
      });
    },
  });

  assert.equal(await rejectedDriver.ensureSession(), false);
  assert.equal(fetchCount, 3);
  assert.equal(storage.has(tokenKey), false);
  assert.equal(hasJarCookie(tokenKey), false);
  assert.equal(hasJarCookie(activeKey), false);
  assert.equal(
    cookieWrites.some(
      (entry) =>
        entry.startsWith(`${tokenKey}=;`) && entry.includes("; Secure"),
    ),
    true,
    "HTTPS 下清理旧 Cookie 应包含 Secure 变体",
  );
  // 已就绪为未登录态，二次 ensureSession 不应继续迁移或打接口
  assert.equal(await rejectedDriver.ensureSession(), false);
  assert.equal(fetchCount, 3);
  global.window.location.protocol = "http:";
}

storage.set("server_error_token", "keep-me-for-retry");
setJarCookie("server_error_token", "keep-me-cookie");
const serverErrorDriver = createSessionDriver({
  tokenKey: "server_error_token",
  lastActiveKey: "server_error_active",
  apiBaseURL: "/api",
  role: "client",
  fetchImpl: async (_url, init) => {
    if (init.method === "POST") {
      return Response.json(
        { code: 50000, message: "upstream busy" },
        { status: 500 },
      );
    }
    return Response.json({
      code: 0,
      data: { authenticated: false, csrf_token: null },
    });
  },
});
assert.equal(await serverErrorDriver.ensureSession(), false);
assert.equal(storage.get("server_error_token"), "keep-me-for-retry");
assert.equal(hasJarCookie("server_error_token"), true);

delete global.window;
delete global.document;
console.log("shared runtime tests passed");

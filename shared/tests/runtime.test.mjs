import assert from "node:assert/strict";

import { deriveInitials } from "../runtime/branding.ts";
import { createSessionDriver } from "../runtime/session.ts";

assert.equal(deriveInitials("图拉云"), "图拉");
assert.equal(deriveInitials("Cloud Union"), "CU");

const storage = new Map();
const cookies = new Map();
const cookieWrites = [];

const documentMock = {};
Object.defineProperty(documentMock, "cookie", {
  get() {
    return Array.from(cookies.entries())
      .map(([key, value]) => `${key}=${value}`)
      .join("; ");
  },
  set(value) {
    cookieWrites.push(String(value));
    const [pair, ...parts] = String(value).split("; ");
    const [rawKey, rawValue = ""] = pair.split("=");
    const key = decodeURIComponent(rawKey);
    const maxAgePart = parts.find((part) => part.startsWith("max-age="));
    if (maxAgePart === "max-age=0") {
      cookies.delete(key);
      return;
    }
    cookies.set(key, decodeURIComponent(rawValue));
  },
});

global.window = {
  location: { protocol: "http:" },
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

cookies.set("token", "old-bearer");
const restored = await Promise.all([
  driver.ensureSession(),
  driver.ensureSession(),
]);
assert.deepEqual(restored, [true, true]);
assert.equal(calls.length, 2);
assert.equal(calls[0].headers.Authorization, undefined);
assert.equal(calls[1].headers.Authorization, "Bearer old-bearer");
assert.equal(calls[1].credentials, "include");
assert.equal(cookies.has("token"), false);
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
  apiBaseURL: "/api",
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

// 并发标签页先完成旋转时，仅重读 Cookie 状态，不重复交换。
cookies.set("rotated_token", "already-rotated");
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
assert.equal(cookies.has("rotated_token"), false);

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
cookies.set('legacy_active', String(previousActivity));
const legacyActivity = createSessionDriver({
  tokenKey: 'legacy_activity_token', lastActiveKey: 'legacy_active', apiBaseURL: '/api', role: 'client',
  fetchImpl: async () => Response.json({ code: 0, data: { authenticated: true, csrf_token: 'legacy-activity-csrf' } }),
});
assert.equal(await legacyActivity.ensureSession(), true);
assert.equal(storage.get('legacy_active'), String(previousActivity));

// BUG-H1: 未登录用户的陈旧 lastActiveKey 不得触发会话过期锁死，acceptSession(!authenticated) 应清理陈旧时间戳。
storage.set("stale_guest_active", String(Date.now() - 60000));
cookies.set("stale_guest_active", String(Date.now() - 60000));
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
assert.equal(cookies.has("stale_guest_active"), false);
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

delete global.window;
delete global.document;
console.log("shared runtime tests passed");

const ACTIVITY_EVENTS = ["pointerdown", "keydown", "scroll", "focus"];
const ACTIVITY_TOUCH_INTERVAL_MS = 1000;

export interface BrowserSessionState {
  authenticated: boolean;
  csrf_token: string | null;
  user?: Record<string, unknown> | null;
  admin?: Record<string, unknown> | null;
  features?: Record<string, boolean>;
}

export interface SessionDriverOptions {
  /** 仅用于迁移并删除历史 JS 凭证，新的认证 Cookie 完全由服务端管理。 */
  tokenKey: string;
  lastActiveKey: string;
  apiBaseURL: string;
  role: "client" | "admin";
  idleTimeoutMs?: number;
  cookieDomain?: string;
  demo?: boolean;
  fetchImpl?: typeof fetch;
}

export interface SessionDriver {
  ensureSession: (_force?: boolean) => Promise<boolean>;
  acceptSession: (_state: BrowserSessionState) => void;
  logout: () => Promise<void>;
  clearSession: () => void;
  isLoggedIn: () => boolean;
  isSessionExpired: () => boolean;
  getSessionIdentity: () => string;
  getSessionState: () => BrowserSessionState | null;
  requestHeaders: (_method?: string) => Promise<Record<string, string>>;
  touchSessionActivity: () => void;
}

function readStorageItem(key: string) {
  if (typeof window === "undefined") return "";
  try {
    return window.localStorage.getItem(key) || "";
  } catch {
    return "";
  }
}

/**
 * 读取同名 Cookie 的全部候选值。
 * `document.cookie` 不暴露 domain，历史构建可能同时残留 host-only 与 `.主域` 多条同名 Cookie。
 */
function readCookieValues(name: string): string[] {
  if (typeof document === "undefined") {
    return [];
  }

  const prefix = `${encodeURIComponent(name)}=`;
  const segments = document.cookie ? document.cookie.split("; ") : [];
  const values: string[] = [];

  for (const segment of segments) {
    if (!segment.startsWith(prefix)) {
      continue;
    }

    try {
      const value = decodeURIComponent(segment.slice(prefix.length));
      if (value) {
        values.push(value);
      }
    } catch {
      /* Ignore malformed legacy cookie encodings. */
    }
  }

  return values;
}

/** 仅首次迁移读取历史 bearer，不为普通 API 请求提供凭据。 */
function readLegacyToken(key: string) {
  const fromCookie = readCookieValues(key)[0];
  if (fromCookie) {
    return fromCookie;
  }
  return readStorageItem(key);
}

/**
 * 列出同一站点所有可能残留过历史会话 Cookie 的域变体（host-only、配置域及父域后缀）。
 * 清理时覆盖全部候选域，防止旧 host-only Cookie 残留造成反复超时或迁移失败。
 */
function cookieDomainCandidates(primary?: string): (string | undefined)[] {
  const domains: (string | undefined)[] = [undefined];

  if (primary) {
    domains.push(primary);
  }

  const host =
    typeof window !== "undefined" && window.location
      ? String(window.location.hostname || "")
      : "";

  if (host && !/^\d+(\.\d+)*$/.test(host) && host !== "localhost") {
    const labels = host.split(".");
    for (let index = 1; index <= labels.length - 2; index += 1) {
      const suffix = labels.slice(index).join(".");
      domains.push(suffix, `.${suffix}`);
    }
  }

  return Array.from(new Set(domains));
}

function deleteLegacyCookie(name: string, cookieDomain?: string) {
  if (typeof document === "undefined") return;
  const domainPart = cookieDomain ? `; domain=${cookieDomain}` : "";
  const base = `${encodeURIComponent(name)}=; path=/; max-age=0; SameSite=Lax${domainPart}`;
  document.cookie = base;
  // HTTPS 环境下旧凭据可能带 Secure 标记写入，删除时补充带 Secure 的变体
  if (typeof window !== "undefined" && window.location?.protocol === "https:") {
    document.cookie = `${base}; Secure`;
  }
}

export function createSessionDriver(
  options: SessionDriverOptions,
): SessionDriver {
  const idleTimeoutMs = Number(options.idleTimeoutMs || 3 * 60 * 60 * 1000);
  const apiBaseURL = String(options.apiBaseURL || "");
  let baseEnd = apiBaseURL.length;
  while (baseEnd > 0 && apiBaseURL[baseEnd - 1] === "/") {
    baseEnd -= 1;
  }
  const base = apiBaseURL.slice(0, baseEnd);
  const endpoint = `${base}/v2/${options.role}/auth/browser-session`;
  const doFetch: typeof fetch =
    options.fetchImpl ?? ((input, init) => fetch(input, init));
  let authenticated = false;
  let csrfToken = "";
  let sessionState: BrowserSessionState | null = null;
  let ready = Boolean(options.demo);
  let pending: Promise<boolean> | null = null;
  let generation = 0;
  let memoryLastActiveAt = 0;

  function lastActiveAt() {
    // 兼顾 localStorage、内存与所有历史同名 Cookie 候选值，取最新时间戳，
    // 避免 host-only 旧时间戳遮蔽较新时间戳导致误判空闲超时。
    let latest = memoryLastActiveAt;
    const candidates = [
      readStorageItem(options.lastActiveKey),
      ...readCookieValues(options.lastActiveKey),
    ];
    for (const raw of candidates) {
      const timestamp = Number(raw);
      if (Number.isFinite(timestamp) && timestamp > latest) {
        latest = timestamp;
      }
    }
    return latest;
  }

  function activityExpired() {
    const last = lastActiveAt();
    return last > 0 && Date.now() - last >= idleTimeoutMs;
  }

  function removeStorage(key: string) {
    try {
      if (typeof window !== "undefined") window.localStorage.removeItem(key);
    } catch {
      /* Storage may be unavailable. */
    }
  }

  function clearLegacyCookies(key: string) {
    for (const domain of cookieDomainCandidates(options.cookieDomain)) {
      deleteLegacyCookie(key, domain);
    }
  }

  function clearLegacy() {
    clearLegacyCookies(options.tokenKey);
    clearLegacyCookies(options.lastActiveKey);
    removeStorage(options.tokenKey);
  }

  function touchSessionActivity() {
    if (!authenticated) return;
    if (activityExpired()) {
      void ensureSession(true);
      return;
    }
    memoryLastActiveAt = Date.now();
    try {
      if (typeof window !== "undefined")
        window.localStorage.setItem(
          options.lastActiveKey,
          String(memoryLastActiveAt),
        );
    } catch {
      /* Keep activity in memory. */
    }
  }

  function isSessionExpired() {
    return authenticated && activityExpired();
  }

  function acceptSession(state: BrowserSessionState, restored = false) {
    generation++;
    authenticated = state?.authenticated === true;
    csrfToken = authenticated ? String(state.csrf_token || "") : "";
    sessionState = authenticated ? state : null;
    ready = true;
    if (authenticated) {
      const previousActivity = lastActiveAt();
      clearLegacy();
      if (restored && previousActivity) {
        memoryLastActiveAt = previousActivity;
        try {
          if (typeof window !== "undefined")
            window.localStorage.setItem(
              options.lastActiveKey,
              String(previousActivity),
            );
        } catch {
          /* Keep activity in memory. */
        }
      }
      if (!restored || !lastActiveAt()) {
        if (!restored) {
          memoryLastActiveAt = 0;
          removeStorage(options.lastActiveKey);
        }
        touchSessionActivity();
      }
    } else {
      // 未登录时清理历史残留的活跃时间戳，避免后续请求或登录接口误判会话过期而被锁死。
      memoryLastActiveAt = 0;
      removeStorage(options.lastActiveKey);
      clearLegacyCookies(options.lastActiveKey);
    }
  }

  function clearSession() {
    generation++;
    authenticated = false;
    csrfToken = "";
    sessionState = null;
    ready = true;
    clearLegacy();
    memoryLastActiveAt = 0;
    removeStorage(options.lastActiveKey);
  }

  async function loadSession(): Promise<BrowserSessionState> {
    const response = await doFetch(endpoint, {
      method: "GET",
      credentials: "include",
      cache: "no-store",
      headers: { Accept: "application/json", "X-Browser-Session": "v1" },
    });
    const body = await response.json();
    if (!response.ok || body.code !== 0) throw new Error("无法恢复登录会话");
    let state = body.data as BrowserSessionState;
    if (!state.authenticated) {
      const legacy = readLegacyToken(options.tokenKey);
      if (legacy) {
        const migrated = await doFetch(endpoint, {
          method: "POST",
          credentials: "include",
          cache: "no-store",
          headers: {
            Accept: "application/json",
            "X-Browser-Session": "v1",
            Authorization: `Bearer ${legacy}`,
          },
        });
        const result = await migrated.json().catch((): null => null);
        if (!migrated.ok || result?.code !== 0) {
          const authRejected =
            migrated.status === 401 ||
            migrated.status === 403 ||
            result?.code === 40100;
          // 另一标签页可能已旋转旧凭据；只重读 Cookie 状态，绝不重复提交业务动作。
          const restored = await doFetch(endpoint, {
            method: "GET",
            credentials: "include",
            cache: "no-store",
            headers: { Accept: "application/json", "X-Browser-Session": "v1" },
          });
          const restoredBody = await restored.json().catch((): null => null);
          if (
            restored.ok &&
            restoredBody?.code === 0 &&
            restoredBody.data?.authenticated === true
          ) {
            state = restoredBody.data as BrowserSessionState;
          } else if (
            authRejected &&
            restored.ok &&
            restoredBody?.code === 0 &&
            restoredBody.data?.authenticated === false
          ) {
            // 服务端已明确拒绝旧 Bearer 且当前无有效会话：清理旧凭据后按未登录放行，避免刷新死循环。
            clearLegacy();
            state = restoredBody.data as BrowserSessionState;
          } else {
            throw new Error("无法迁移登录会话");
          }
        } else {
          state = result.data as BrowserSessionState;
        }
      }
    }
    return state;
  }

  async function revokeSession(state: BrowserSessionState) {
    if (!state.authenticated) return;
    const response = await doFetch(`${base}/v2/${options.role}/auth/logout`, {
      method: "POST",
      credentials: "include",
      cache: "no-store",
      headers: {
        Accept: "application/json",
        "X-Browser-Session": "v1",
        "X-CSRF-TOKEN": String(state.csrf_token || ""),
      },
    });
    const result = await response.json();
    if (
      (!response.ok || result.code !== 0) &&
      response.status !== 401 &&
      result.code !== 40100
    ) {
      throw new Error("退出失败，请重试");
    }
  }

  async function logout() {
    if (!options.demo) {
      if (pending) await pending;
      // The server determines whether the HttpOnly session still exists, even after local idle expiry.
      const state = await loadSession();
      await revokeSession(state);
    }
    clearSession();
  }

  async function ensureSession(force = false): Promise<boolean> {
    if (pending) return pending;
    if (ready && !force && !isSessionExpired()) return authenticated;
    if (options.demo) return authenticated;
    const startedGeneration = generation;
    pending = (async () => {
      try {
        const state = await loadSession();
        if (generation !== startedGeneration) return authenticated;
        if (state.authenticated && activityExpired()) {
          // 服务端确认会话仍存在但本地已闲置过期：标记为已认证但未清空时间戳，
          // 若撤销请求因网络失败，isSessionExpired() 仍保持 true 以阻断后续写请求。
          authenticated = true;
          await revokeSession(state);
          if (generation === startedGeneration) clearSession();
        } else if (generation === startedGeneration) acceptSession(state, true);
      } catch {
        // 网络故障时保留现有会话与待迁移凭证，后续请求可重新恢复。
      } finally {
        pending = null;
      }
      return authenticated && !activityExpired();
    })();
    return pending;
  }

  async function requestHeaders(
    method = "GET",
  ): Promise<Record<string, string>> {
    await ensureSession();
    if (isSessionExpired()) throw new Error("登录会话已过期");
    const headers: Record<string, string> = { "X-Browser-Session": "v1" };
    if (
      !["GET", "HEAD", "OPTIONS"].includes(method.toUpperCase()) &&
      csrfToken
    ) {
      headers["X-CSRF-TOKEN"] = csrfToken;
    }
    return headers;
  }

  return {
    ensureSession,
    acceptSession,
    logout,
    clearSession,
    isLoggedIn: () => authenticated && !activityExpired(),
    isSessionExpired,
    getSessionIdentity: () => csrfToken,
    getSessionState: () => (authenticated ? sessionState : null),
    requestHeaders,
    touchSessionActivity,
  };
}

const initializedTrackers = new Set<string>();
const pendingTouchTimers = new Map<string, number>();

export function initSessionActivityTracking(key: string, touch: () => void) {
  if (
    initializedTrackers.has(key) ||
    typeof window === "undefined" ||
    typeof document === "undefined"
  ) {
    return;
  }

  const scheduleTouch = () => {
    if (pendingTouchTimers.has(key)) {
      return;
    }

    const timer = window.setTimeout(() => {
      pendingTouchTimers.delete(key);
      touch();
    }, ACTIVITY_TOUCH_INTERVAL_MS);

    pendingTouchTimers.set(key, timer);
  };

  ACTIVITY_EVENTS.forEach((eventName) => {
    window.addEventListener(eventName, scheduleTouch, { passive: true });
  });

  document.addEventListener("visibilitychange", () => {
    if (document.visibilityState === "visible") {
      scheduleTouch();
    }
  });

  initializedTrackers.add(key);
}

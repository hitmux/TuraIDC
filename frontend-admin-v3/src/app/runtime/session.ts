import type { BrowserSessionState } from '@turaidc/shared/runtime';
import { createSessionDriver, initSessionActivityTracking } from '@turaidc/shared/runtime';

const driver = createSessionDriver({
  tokenKey: 'admin_token',
  lastActiveKey: 'admin_last_active_at',
  apiBaseURL: String(import.meta.env.VITE_API_BASE_URL || ''),
  role: 'admin',
  cookieDomain: (import.meta.env.VITE_SESSION_COOKIE_DOMAIN as string | undefined) || undefined,
  demo: import.meta.env.VITE_DEMO_MODE === 'true',
});

export const ensureAdminSession = driver.ensureSession;
export const acceptAdminSession = driver.acceptSession;
export const logoutAdminSession = driver.logout;
export const removeAdminSession = driver.clearSession;
export const isAdminLoggedIn = driver.isLoggedIn;
export const isAdminSessionExpired = driver.isSessionExpired;
export const getAdminSessionIdentity = driver.getSessionIdentity;
export const getAdminSessionState = driver.getSessionState;
export const adminSessionHeaders = driver.requestHeaders;
export const touchAdminSessionActivity = driver.touchSessionActivity;

export function observeAdminSession(payload: { browser_session?: BrowserSessionState } | undefined, url = '') {
  if (payload?.browser_session) {
    driver.acceptSession(payload.browser_session);
  } else if (
    import.meta.env.VITE_DEMO_MODE === 'true' &&
    /\/(?:login|login-by-code|register|login-as\/exchange)$/.test(url)
  ) {
    driver.acceptSession({ authenticated: true, csrf_token: 'demo-session' });
  }
}

let sessionWatchersInitialized = false;

/**
 * 初始化管理端会话活跃追踪与跨标签页登录态守卫：
 * 合并 window focus 与 document visibilitychange 监听，避免切回标签页时双发请求；
 * 登录页跳过自动刷新，防止无令牌状态下的刷新死循环。
 */
export function initAdminSessionActivityTracking() {
  if (sessionWatchersInitialized) {
    return;
  }
  sessionWatchersInitialized = true;

  initSessionActivityTracking('admin', () => driver.touchSessionActivity());
  if (typeof window === 'undefined' || typeof document === 'undefined') {
    return;
  }

  let initialReady = false;
  let reloading = false;
  let lastSyncAt = 0;
  let syncPending: Promise<void> | null = null;

  void driver.ensureSession().then(() => {
    initialReady = true;
  });

  const isLoginRoute = () => {
    const { pathname, hash } = window.location;
    return pathname.includes('/login') || hash.includes('/login');
  };

  const syncSessionOnResume = (options: { force?: boolean } = {}) => {
    if (reloading) {
      return Promise.resolve();
    }
    const now = Date.now();
    // 浏览器切回标签页会连续派发 visibilitychange 与 focus，短时间窗口内复用/节流合并为单次校验
    if (!options.force && (syncPending || now - lastSyncAt < 500)) {
      return syncPending ?? Promise.resolve();
    }

    lastSyncAt = now;
    const run = (async () => {
      try {
        const previouslyReady = initialReady;
        const wasLoggedIn = driver.isLoggedIn();
        const previousIdentity = driver.getSessionIdentity();
        await driver.ensureSession(true);
        initialReady = true;

        // 登录页本身允许处于未登录态，必须跳过自动 reload
        if (isLoginRoute()) {
          return;
        }

        const nowLoggedIn = driver.isLoggedIn();
        const currentIdentity = driver.getSessionIdentity();
        const sessionLost = wasLoggedIn && !nowLoggedIn;
        const identityChanged = previouslyReady && previousIdentity !== currentIdentity;
        if (sessionLost || identityChanged) {
          reloading = true;
          window.location.reload();
        }
      } catch {
        // 忽略：受限环境（禁用 Cookie 等）下读不到会话，不应打断页面
      } finally {
        if (syncPending === run) {
          syncPending = null;
        }
      }
    })();

    syncPending = run;
    return run;
  };

  document.addEventListener('visibilitychange', () => {
    if (document.visibilityState === 'visible') {
      void syncSessionOnResume();
    }
  });
  window.addEventListener('focus', () => {
    void syncSessionOnResume();
  });
  window.addEventListener('storage', (event) => {
    if (event.key === 'admin_last_active_at' && event.newValue === null) {
      void syncSessionOnResume({ force: true });
    }
  });
}

/**
 * 跨标签页登录态守卫。
 *
 * 令牌存在 Cookie 里、不在 localStorage，所以 `storage` 事件不会触发，
 * 多标签之间没有同步通道。真实场景是：在 A 标签退出登录或会话失效，
 * 切回 B 标签继续操作才发现已经被踢，表现为「莫名要重新登录」。
 *
 * 这里只在切回标签时校验一次，失效就 reload 交给路由守卫重新判定。
 * 为什么用 reload 而不是跳转：令牌已失效时表单本来也提交不了，
 * 而 reload 不依赖 router 实例、不引入新的事件协议，改动面最小。
 */
export function initAdminSessionCrossTabGuard() {
  initAdminSessionActivityTracking();
}

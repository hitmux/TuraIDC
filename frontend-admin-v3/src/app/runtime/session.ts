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

export function initAdminSessionActivityTracking() {
  initSessionActivityTracking('admin', () => driver.touchSessionActivity());
  if (typeof window !== 'undefined') {
    let initialReady = false;
    void driver.ensureSession().then(() => {
      initialReady = true;
    });
    const refresh = async () => {
      const previouslyReady = initialReady;
      const previous = driver.getSessionIdentity();
      await driver.ensureSession(true);
      // Reload account-bound stores and route permissions after another tab changes the cookie.
      if (previouslyReady && previous !== driver.getSessionIdentity()) window.location.reload();
    };
    window.addEventListener('focus', () => {
      void refresh();
    });
    window.addEventListener('storage', (event) => {
      if (event.key === 'admin_last_active_at' && event.newValue === null) void refresh();
    });
  }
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
  if (typeof window === 'undefined' || typeof document === 'undefined') {
    return;
  }

  let reloading = false;

  const check = async () => {
    // 同一页面生命周期只 reload 一次，避免判定条件失效时反复刷新
    if (reloading) {
      return;
    }

    // 读取 Cookie / 会话失败时不要在切换标签时抛未捕获异常：
    // 静默返回，交给下一次接口请求的 401 处理链路即可，
    // 与既有失效处理保持一致。
    try {
      // 登录页本身没有令牌，必须排除，否则会刷新死循环
      const { pathname, hash } = window.location;
      if (pathname.includes('/login') || hash.includes('/login')) {
        return;
      }

      if (!driver.isLoggedIn()) {
        return;
      }

      const previous = driver.getSessionIdentity();
      await driver.ensureSession(true);
      if (driver.isLoggedIn() && previous === driver.getSessionIdentity()) {
        return;
      }

      reloading = true;
      window.location.reload();
    } catch {
      // 忽略：受限环境（禁用 Cookie 等）下读不到会话，不应打断页面
    }
  };

  document.addEventListener('visibilitychange', () => {
    if (document.visibilityState === 'visible') {
      void check();
    }
  });
}

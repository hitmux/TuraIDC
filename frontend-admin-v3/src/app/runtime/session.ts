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

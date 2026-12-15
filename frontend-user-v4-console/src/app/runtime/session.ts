import type { BrowserSessionState } from '@turaidc/shared/runtime';
import { createSessionDriver, initSessionActivityTracking } from '@turaidc/shared/runtime';

const driver = createSessionDriver({
  tokenKey: 'client_token',
  lastActiveKey: 'client_last_active_at',
  apiBaseURL: String(import.meta.env.VITE_API_BASE_URL || ''),
  role: 'client',
  cookieDomain: (import.meta.env.VITE_SESSION_COOKIE_DOMAIN as string | undefined) || undefined,
  demo: import.meta.env.VITE_DEMO_MODE === 'true',
});

export const ensureClientSession = driver.ensureSession;
export const acceptClientSession = driver.acceptSession;
export const logoutClientSession = driver.logout;
export const removeClientSession = driver.clearSession;
export const isClientLoggedIn = driver.isLoggedIn;
export const isClientSessionExpired = driver.isSessionExpired;
export const getClientSessionIdentity = driver.getSessionIdentity;
export const getClientSessionState = driver.getSessionState;
export const clientSessionHeaders = driver.requestHeaders;
export const touchClientSessionActivity = driver.touchSessionActivity;

export function observeClientSession(payload: { browser_session?: BrowserSessionState } | undefined, url = '') {
  if (payload?.browser_session) {
    driver.acceptSession(payload.browser_session);
  } else if (
    import.meta.env.VITE_DEMO_MODE === 'true' &&
    /\/(?:login|login-by-code|register|login-as\/exchange|auth\/social\/[^/]+\/callback)$/.test(url)
  ) {
    driver.acceptSession({ authenticated: true, csrf_token: 'demo-session' });
  }
}

export function initClientSessionActivityTracking() {
  initSessionActivityTracking('client', () => driver.touchSessionActivity());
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
      if (event.key === 'client_last_active_at' && event.newValue === null) void refresh();
    });
  }
}

export function clearClientSessionArtifacts() {
  driver.clearSession();
  if (typeof window !== 'undefined') window.localStorage.removeItem('client_user');
}

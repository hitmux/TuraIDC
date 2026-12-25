import {
  createSessionDriver,
  initSessionActivityTracking,
} from "@turaidc/shared/runtime";
import type { BrowserSessionState } from "@turaidc/shared/runtime";

const hasViteEnv =
  typeof import.meta.env === "object" && Boolean(import.meta.env);

const driver = createSessionDriver({
  tokenKey: "client_token",
  lastActiveKey: "client_last_active_at",
  apiBaseURL: hasViteEnv ? String(import.meta.env.VITE_API_BASE_URL || "") : "",
  role: "client",
  cookieDomain: hasViteEnv
    ? (import.meta.env.VITE_SESSION_COOKIE_DOMAIN as string | undefined) ||
      undefined
    : undefined,
  demo: hasViteEnv && import.meta.env.VITE_DEMO_MODE === "true",
});

export const ensureClientSession = driver.ensureSession;
export const acceptClientSession = driver.acceptSession;
export const logoutClientSession = driver.logout;
export const removeClientSession = driver.clearSession;
export const isClientLoggedIn = driver.isLoggedIn;
export const isClientSessionExpired = driver.isSessionExpired;
export const getClientSessionIdentity = driver.getSessionIdentity;
export const clientSessionHeaders = driver.requestHeaders;
export const touchClientSessionActivity = driver.touchSessionActivity;

export function observeClientSession(
  payload: { browser_session?: BrowserSessionState } | undefined,
  url = "",
) {
  if (payload?.browser_session) driver.acceptSession(payload.browser_session);
  else if (
    hasViteEnv &&
    import.meta.env.VITE_DEMO_MODE === "true" &&
    /\/(?:login|login-by-code|register|login-as\/exchange)$/.test(url)
  ) {
    driver.acceptSession({ authenticated: true, csrf_token: "demo-session" });
  }
}

export function initClientSessionActivityTracking() {
  initSessionActivityTracking("client", () => driver.touchSessionActivity());
  if (typeof window !== "undefined") {
    let initialReady = false;
    void driver.ensureSession().then(() => {
      initialReady = true;
    });
    const refresh = async () => {
      const previouslyReady = initialReady;
      const previous = driver.getSessionIdentity();
      await driver.ensureSession(true);
      // Reload account-bound stores and route permissions after another tab changes the cookie.
      if (previouslyReady && previous !== driver.getSessionIdentity())
        window.location.reload();
    };
    window.addEventListener("focus", () => {
      void refresh();
    });
    window.addEventListener("storage", (event) => {
      if (event.key === "client_last_active_at" && event.newValue === null)
        void refresh();
    });
  }
}

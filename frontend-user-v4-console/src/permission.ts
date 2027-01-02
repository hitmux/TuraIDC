import 'nprogress/nprogress.css';

import { resolveSafeInternalPath } from '@turaidc/shared/runtime';
import NProgress from 'nprogress';
import { MessagePlugin } from 'tdesign-vue-next';

import { clientAuthApi } from '@/api/auth';
import { ensureClientSession, getClientSessionState, isClientLoggedIn } from '@/app/runtime/session';
import { markTurnstileGateSynced, syncTurnstileGateState, turnstileGateState } from '@/app/runtime/turnstileGate';
import { useSiteBrandingStore } from '@/app/stores/siteBranding';
import { t } from '@/locales';
import router from '@/router';
import { getPermissionStore, useUserStore } from '@/store';
import { resolveRedirectPath } from '@/utils/authRedirect';

const DYNAMIC_IMPORT_RELOAD_KEY = 'client-router-dynamic-import-reload';
const dynamicImportErrorPattern = /Failed to fetch dynamically imported module|Importing a module script failed/i;

// 共享在途 Promise：并发导航等待同一次 getUserInfo()，避免布尔锁导致的竞态放行。
let inFlightUserPromise: Promise<unknown> | null = null;
let inFlightGatePromise: Promise<unknown> | null = null;

NProgress.configure({ showSpinner: false });

function resolvePageTitle(raw: unknown) {
  if (typeof raw === 'string') {
    return raw;
  }
  if (raw && typeof raw === 'object' && 'zh_CN' in raw) {
    return String((raw as { zh_CN?: string }).zh_CN || '');
  }
  return '';
}

router.beforeEach(async (to, _from, next) => {
  NProgress.start();

  const siteBranding = useSiteBrandingStore();
  siteBranding.applyPageTitle(resolvePageTitle(to.meta.title));
  void siteBranding.fetchSiteConfig();

  const permissionStore = getPermissionStore();
  await permissionStore.initRoutes();

  // 刷新与跨端跳转时由后端确认 HttpOnly 会话，再决定路由准入。
  await ensureClientSession();
  const token = isClientLoggedIn();
  const allowGuestWithToken = to.name === 'ClientLoginAs';

  if (to.meta.guest) {
    if (token && !allowGuestWithToken) {
      next(resolveRedirectPath(to.query.redirect));
      return;
    }
    next();
    return;
  }

  if (to.meta.requireAuth) {
    if (!token) {
      useUserStore().clearLocalSession();
      next({
        path: '/client/login',
        query: { redirect: to.fullPath },
      });
      return;
    }

    const userStore = useUserStore();
    userStore.syncTokenFromSession();

    if (!userStore.profileHydrated || !userStore.userInfo.name) {
      const sessionUser = getClientSessionState()?.user;
      if (sessionUser && typeof sessionUser === 'object') {
        userStore.hydrateUserInfo(sessionUser);
      } else {
        if (!inFlightUserPromise) {
          inFlightUserPromise = userStore.getUserInfo().finally(() => {
            inFlightUserPromise = null;
          });
        }
        try {
          await inFlightUserPromise;
        } catch {
          userStore.clearLocalSession();
          next({
            path: '/client/login',
            query: { redirect: to.fullPath },
          });
          return;
        }
      }
    }

    // 非 auth/info 路径登录后（Passkey / 2FA / 验证码 / 第三方 OAuth 等），
    // 在进入受保护视图前补同步一次门禁状态，避免首屏闪现受保护页面或漏弹门禁。
    if (!turnstileGateState.synced) {
      if (!inFlightGatePromise) {
        inFlightGatePromise = clientAuthApi
          .turnstileGateStatus()
          .then((res) => {
            syncTurnstileGateState(res.data);
          })
          .catch(() => {
            // 非致命：若接口不可用仍由后端 40320 兜底拦截
          })
          .finally(() => {
            markTurnstileGateSynced();
            inFlightGatePromise = null;
          });
      }
      await inFlightGatePromise;
    }
  }

  // 可选功能校验：页面托管在核心、能力来自插件（见 backend App\Support\OptionalFeature）。
  // 插件停用或卸载后对应接口整体 404，直接输地址进来只会看到一片报错，退回控制台首页并说明原因。
  const requiredFeature = to.meta.requiresFeature;
  if (requiredFeature && useUserStore().features[requiredFeature] !== true) {
    MessagePlugin.warning(t('common.featureUnavailable'));
    next({ path: '/client/dashboard', replace: true });
    return;
  }

  next();
});

router.afterEach((to) => {
  if (typeof window !== 'undefined' && window.sessionStorage.getItem(DYNAMIC_IMPORT_RELOAD_KEY) === to.fullPath) {
    window.sessionStorage.removeItem(DYNAMIC_IMPORT_RELOAD_KEY);
  }
  NProgress.done();
});

router.onError((error, to) => {
  if (typeof window === 'undefined') {
    return;
  }

  const message = String(error?.message || '');
  if (!dynamicImportErrorPattern.test(message)) {
    MessagePlugin.error(message || '页面加载失败');
    return;
  }

  const fallbackPath = `${window.location.pathname}${window.location.search}${window.location.hash}`;
  const targetPath = resolveSafeInternalPath(
    typeof to?.fullPath === 'string' ? to.fullPath : fallbackPath,
    '/client/dashboard',
  );

  if (window.sessionStorage.getItem(DYNAMIC_IMPORT_RELOAD_KEY) === targetPath) {
    window.sessionStorage.removeItem(DYNAMIC_IMPORT_RELOAD_KEY);
    return;
  }

  window.sessionStorage.setItem(DYNAMIC_IMPORT_RELOAD_KEY, targetPath);
  window.location.assign(targetPath);
});

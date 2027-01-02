import 'nprogress/nprogress.css'; // progress bar style

import { resolveSafeInternalPath } from '@turaidc/shared/runtime';
import NProgress from 'nprogress'; // progress bar
import { MessagePlugin } from 'tdesign-vue-next';
import type { RouteRecordRaw } from 'vue-router';

import { adminAuthApi } from '@/api/auth';
import { acceptAdminSession, ensureAdminSession, getAdminSessionState } from '@/app/runtime/session';
import { markTurnstileGateSynced, syncTurnstileGateState, turnstileGateState } from '@/app/runtime/turnstileGate';
import { hasPermissionInList } from '@/constants/permissions';
import { t } from '@/locales';
import router from '@/router';
import { normalizeInternalAdminRedirect, UNMATCHED_HIDDEN_PATH } from '@/router/adminHistory';
import { getPermissionStore, useUserStore } from '@/store';
import type { UserInfo } from '@/types/interface';
import { resolveAdminHomePath } from '@/utils/route/adminHome';
import { PAGE_NOT_FOUND_ROUTE } from '@/utils/route/constant';
import { toUserMessage } from '@/utils/userMessage';

// 共享在途 Promise：并发导航等待同一次 getUserInfo()，避免重复拉取与路由重入。
let inFlightUserPromise: Promise<unknown> | null = null;
let inFlightGatePromise: Promise<unknown> | null = null;

NProgress.configure({ showSpinner: false });

router.beforeEach(async (to, from, next) => {
  NProgress.start();

  // 自定义隐藏管理入口模式下，未命中外部隐藏前缀的路径直接渲染 404，
  // 绝不跳往 /admin/login，避免重定向把隐藏前缀暴露在浏览器地址栏。
  if (to.path === UNMATCHED_HIDDEN_PATH) {
    next();
    NProgress.done();
    return;
  }

  const permissionStore = getPermissionStore();
  const { whiteListRouters } = permissionStore;

  const userStore = useUserStore();
  await ensureAdminSession();
  // 始终以 Cookie/session 中的 token 为准，避免 Pinia state 与 Cookie 不同步
  userStore.syncTokenFromSession();
  const token = userStore.authenticated;

  // 演示站：不管 token 在不在，登录页一律直接送进看板——访客点「管理端」就该看到界面，
  // 而不是一道没人给他账号密码的登录墙。
  if (import.meta.env.VITE_DEMO_MODE === 'true' && to.path === '/admin/login') {
    acceptAdminSession({ authenticated: true, csrf_token: 'demo-session' });
    next({ path: '/admin/dashboard', replace: true });
    NProgress.done();
    return;
  }

  if (token) {
    if (to.path === '/admin/login') {
      // 已登录访问登录页：放行（afterEach 会在落地后清理旧会话）
      next();
      return;
    }
    try {
      // 仅在动态路由未构建时拉取用户信息，避免每次导航都请求接口
      // （刷新或首次登录后 routesBuilt=false；后续跳转 routesBuilt=true 直接复用缓存）
      if (!permissionStore.routesBuilt || !userStore.userInfo?.name) {
        const sessionState = getAdminSessionState();
        const sessionAdmin = sessionState?.admin as (Partial<UserInfo> & { permissions?: string[] }) | null | undefined;
        if (sessionAdmin && typeof sessionAdmin === 'object') {
          userStore.hydrateUserInfo(sessionAdmin, sessionState?.features);
        } else {
          if (!inFlightUserPromise) {
            inFlightUserPromise = userStore.getUserInfo().finally(() => {
              inFlightUserPromise = null;
            });
          }
          await inFlightUserPromise;
        }

        if (import.meta.env.VITE_DEMO_MODE !== 'true' && !turnstileGateState.synced) {
          if (!inFlightGatePromise) {
            inFlightGatePromise = adminAuthApi
              .turnstileGateStatus()
              .then((status) => {
                syncTurnstileGateState(status);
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

        const requiredFeature = to.meta?.requiresFeature as string | undefined;
        if (requiredFeature && userStore.userInfo?.features?.[requiredFeature] !== true) {
          MessagePlugin.warning(t('permission.featureUnavailable'));
          next({ path: resolveAdminHomePath(userStore.userInfo?.permissions || []), replace: true });
          NProgress.done();
          return;
        }

        if (!permissionStore.routesBuilt) {
          const routeList = await permissionStore.buildAsyncRoutes(
            userStore.userInfo?.permissions || [],
            userStore.userInfo?.features || {},
          );
          routeList.forEach((item) => {
            router.addRoute(item as RouteRecordRaw);
          });
        }

        if (to.name === PAGE_NOT_FOUND_ROUTE.name) {
          // 动态添加路由后，使用 path + query 重新解析以匹配新增动态路由，避免 fullPath 内 `?` 被再次编码为 `%3F`
          next({ path: to.path, query: to.query, hash: to.hash, replace: true });
        } else {
          const rawRedirect = Array.isArray(from.query.redirect) ? from.query.redirect[0] : from.query.redirect;
          const normalizedRedirect = rawRedirect ? normalizeInternalAdminRedirect(rawRedirect) : '';
          const safeRedirect = resolveSafeInternalPath(
            normalizedRedirect || to.fullPath,
            resolveAdminHomePath(userStore.userInfo?.permissions || []),
          );
          // 站内回跳地址可能携带 query（如 /admin/services?user=1），直接传 string 交由 router 原生解析
          next(to.fullPath === safeRedirect ? { ...to, replace: true } : safeRedirect);
        }
        return;
      }

      // 可选功能校验：页面托管在核心、能力来自插件（如 AI 助手）。
      // 插件被停用或卸载后接口整体 404，直接输地址进来只会看到一片报错，退回首页并说明原因。
      const requiredFeature = to.meta?.requiresFeature as string | undefined;
      if (requiredFeature && userStore.userInfo?.features?.[requiredFeature] !== true) {
        MessagePlugin.warning(t('permission.featureUnavailable'));
        next({ path: resolveAdminHomePath(userStore.userInfo?.permissions || []), replace: true });
        NProgress.done();
        return;
      }

      // 权限校验：检查路由 meta.permission
      const requiredPermission = to.meta?.permission as string | undefined;
      if (requiredPermission && requiredPermission !== '') {
        const userPermissions = userStore.userInfo?.permissions || [];
        const hasPermission = hasPermissionInList(userPermissions, requiredPermission);
        if (!hasPermission) {
          MessagePlugin.warning(t('permission.noAccess'));
          // 回退到当前角色可访问的落地页而非硬编码主页：仅持非视图权限的角色
          // 若被反复重定向回 /admin/dashboard 会形成自循环，导致登录后页面卡死。
          next({ path: resolveAdminHomePath(userPermissions), replace: true });
          NProgress.done();
          return;
        }
      }

      if (router.hasRoute(to.name)) {
        next();
      } else {
        next(`/`);
      }
    } catch (error) {
      // getUserInfo 失败时仅跳转登录页，不在此处清除 token，
      // 避免 401/网络抖动等瞬时错误被放大为强制登出。
      // 真正的会话失效由登录页 onMounted 或用户主动登出处理。
      MessagePlugin.error(toUserMessage(error instanceof Error ? error.message : '', '登录状态已失效，请重新登录'));
      next({
        path: '/admin/login',
        query: { redirect: to.fullPath },
      });
      NProgress.done();
    }
  } else {
    /* white list router */
    if (whiteListRouters.includes(to.path)) {
      next();
    } else if (to.path === '/' || to.path === '/admin' || to.path === '/admin/') {
      next({ path: '/admin/login', replace: true });
    } else {
      next({
        path: '/admin/login',
        query: { redirect: to.fullPath },
      });
    }
    NProgress.done();
  }
});

router.afterEach((to) => {
  // 落地到登录页时，清理上一轮可能残留的动态路由与本地用户信息，
  // 但仅在确实没有有效 token 时才清除，避免误清正在使用的会话。
  if (to.path === '/admin/login') {
    const userStore = useUserStore();
    userStore.syncTokenFromSession();
    if (!userStore.authenticated) {
      userStore.resetLocalSession();
    }
    const permissionStore = getPermissionStore();
    permissionStore.restoreRoutes();
  }
  NProgress.done();
});

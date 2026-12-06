import { resolveSafeInternalPath } from "@turaidc/shared/runtime";
import { useAppStore } from "@/stores/app";
import { applyRouteMeta } from "@/utils/pageMeta";
import { ensureClientSession } from "@/app/runtime/session";

// 兜底公开站地址：VITE_PUBLIC_SITE_URL 未配置时用于 canonical/og:url。
// 旧值是历史演示域名（coyjs.cn），会随产物进全站 meta 误导排查，改为生产域名。
const DEFAULT_PUBLIC_SITE_URL = "https://idc.25y.cn";
const DYNAMIC_IMPORT_RELOAD_KEY = "www-router-dynamic-import-reload";
const dynamicImportErrorPattern =
  /Failed to fetch dynamically imported module|Importing a module script failed/i;

/**
 * 按当前路由重写页面 meta。
 * afterEach 只在路由切换时触发；语言切换不产生路由跳转，WebsiteLayout 在
 * locale 变化时直接调用本函数，让 title/description/structuredData 用当前
 * 语言重写（路由 meta 的文案字段已是读取时求值的 getter）。
 */
export function applyRouteMetaFor(to) {
  if (typeof window === "undefined") {
    return;
  }

  const appStore = useAppStore();
  applyRouteMeta(to, {
    siteUrl: import.meta.env.VITE_PUBLIC_SITE_URL || DEFAULT_PUBLIC_SITE_URL,
    siteName: appStore.siteName || "",
    browserTitle: appStore.browserTitle || "",
    siteLogo: appStore.siteLogo || "",
  });
}

export function registerClientGuards(router) {
  router.beforeEach(async (to) => {
    await ensureClientSession();
    if (!Object.prototype.hasOwnProperty.call(to.query, "_token")) {
      return true;
    }

    // 兼容旧链接时仅剥离 URL 参数，已有会话仍由正常的会话流程处理。
    const query = { ...to.query };
    delete query._token;

    return {
      path: to.path,
      query,
      hash: to.hash,
      replace: true,
    };
  });

  router.afterEach((to) => {
    // 同步 title / description / og:* / canonical / robots，避免动态页面沿用首页 meta
    applyRouteMetaFor(to);

    if (
      window.sessionStorage.getItem(DYNAMIC_IMPORT_RELOAD_KEY) === to.fullPath
    ) {
      window.sessionStorage.removeItem(DYNAMIC_IMPORT_RELOAD_KEY);
    }
  });

  router.onError((error, to) => {
    if (typeof window === "undefined") {
      return;
    }

    const message = String(error?.message || "");
    if (!dynamicImportErrorPattern.test(message)) {
      return;
    }

    const fallbackPath = `${window.location.pathname}${window.location.search}${window.location.hash}`;
    const targetPath = resolveSafeInternalPath(
      typeof to?.fullPath === "string" ? to.fullPath : fallbackPath,
      "/",
    );

    if (
      window.sessionStorage.getItem(DYNAMIC_IMPORT_RELOAD_KEY) === targetPath
    ) {
      window.sessionStorage.removeItem(DYNAMIC_IMPORT_RELOAD_KEY);
      return;
    }

    window.sessionStorage.setItem(DYNAMIC_IMPORT_RELOAD_KEY, targetPath);
    window.location.assign(targetPath);
  });
}

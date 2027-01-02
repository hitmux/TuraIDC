import type { HistoryState, RouterHistory } from 'vue-router';
import { createWebHistory } from 'vue-router';

type HistoryLocation = RouterHistory['location'];
type NavigationCallback = Parameters<RouterHistory['listen']>[0];

const INTERNAL_ADMIN_PREFIX = '/admin';
export const UNMATCHED_HIDDEN_PATH = '/__hidden_admin_not_found__';

/**
 * 归一化隐藏管理入口前缀：
 * - `/`、空字符串、相对路径或默认的 `/admin/` 返回 `''`（保持既有 `/admin/*` 路由不变）；
 * - 自定义子路径（如 `/control-7a91c4e6/`）返回无尾斜杠前缀 `/control-7a91c4e6`。
 */
export function normalizeAdminExternalBase(rawBase: string | undefined | null): string {
  const value = String(rawBase ?? '').trim();
  if (!value || value === '/' || !value.startsWith('/') || value.startsWith('//')) {
    return '';
  }

  const trimmed = value.replace(/\/+$/, '');
  if (!trimmed || trimmed === INTERNAL_ADMIN_PREFIX) {
    return '';
  }

  return trimmed;
}

export function getConfiguredAdminExternalBase(): string {
  return normalizeAdminExternalBase(import.meta.env.BASE_URL);
}

interface LocationParts {
  pathname: string;
  search: string;
  hash: string;
}

function splitLocation(location: string): LocationParts {
  let rest = location || '/';
  let hash = '';
  const hashIndex = rest.indexOf('#');
  if (hashIndex >= 0) {
    hash = rest.slice(hashIndex);
    rest = rest.slice(0, hashIndex);
  }

  let search = '';
  const queryIndex = rest.indexOf('?');
  if (queryIndex >= 0) {
    search = rest.slice(queryIndex);
    rest = rest.slice(0, queryIndex);
  }

  return {
    pathname: rest || '/',
    search,
    hash,
  };
}

function isSafeRelativePath(value: string): boolean {
  return value.startsWith('/') && !value.startsWith('//');
}

function rewriteRedirectQuery(search: string, transform: (redirectValue: string) => string): string {
  if (!search || !search.includes('redirect=')) {
    return search;
  }

  const params = new URLSearchParams(search.slice(1));
  const rawRedirect = params.get('redirect');
  if (!rawRedirect || !isSafeRelativePath(rawRedirect)) {
    return search;
  }

  const nextRedirect = transform(rawRedirect);
  if (nextRedirect === rawRedirect) {
    return search;
  }

  params.set('redirect', nextRedirect);
  const serialized = params.toString();
  return serialized ? `?${serialized}` : '';
}

function mapExternalPathnameToInternal(pathname: string, externalBase: string): string {
  if (pathname === externalBase || pathname === `${externalBase}/`) {
    return INTERNAL_ADMIN_PREFIX;
  }
  if (pathname.startsWith(`${externalBase}/`)) {
    const suffix = pathname.slice(externalBase.length);
    if (suffix === '/user' || suffix.startsWith('/user/')) {
      return suffix;
    }
    return `${INTERNAL_ADMIN_PREFIX}${suffix}`;
  }
  return UNMATCHED_HIDDEN_PATH;
}

function mapInternalPathnameToExternal(pathname: string, externalBase: string): string {
  if (pathname === '/' || pathname === INTERNAL_ADMIN_PREFIX || pathname === `${INTERNAL_ADMIN_PREFIX}/`) {
    return `${externalBase}/`;
  }
  if (pathname === '/login') {
    return `${externalBase}/login`;
  }
  if (pathname === '/user' || pathname.startsWith('/user/')) {
    return `${externalBase}${pathname}`;
  }
  if (pathname.startsWith(`${INTERNAL_ADMIN_PREFIX}/`)) {
    return `${externalBase}${pathname.slice(INTERNAL_ADMIN_PREFIX.length)}`;
  }
  return pathname;
}

/**
 * 将浏览器外部路径（如 `/control-7a91c4e6/login`）映射为管理端内部路由（`/admin/login`）。
 * 启用自定义隐藏前缀时，不匹配该前缀的路径（包括裸 `/admin/*`）不会落入管理端路由。
 */
export function toInternalAdminLocation(externalLocation: string, externalBase: string): string {
  const base = normalizeAdminExternalBase(externalBase);
  if (!base) {
    return externalLocation;
  }

  const { pathname, search, hash } = splitLocation(externalLocation);
  const internalPathname = mapExternalPathnameToInternal(pathname, base);
  const mapRedirect = (val: string) => normalizeInternalAdminRedirect(val, base);
  const internalSearch = rewriteRedirectQuery(search, mapRedirect);
  return `${internalPathname}${internalSearch}${hash}`;
}

/**
 * 将登录页/守卫中的 `redirect` 查询参数归一化为内部 `/admin/*` 路径。
 */
export function normalizeInternalAdminRedirect(
  rawRedirect: string,
  externalBase = getConfiguredAdminExternalBase(),
): string {
  const base = normalizeAdminExternalBase(externalBase);
  if (!base || !isSafeRelativePath(rawRedirect)) {
    return rawRedirect;
  }

  const { pathname, search, hash } = splitLocation(rawRedirect);
  if (pathname === INTERNAL_ADMIN_PREFIX || pathname.startsWith(`${INTERNAL_ADMIN_PREFIX}/`)) {
    return rawRedirect;
  }
  if (pathname === base || pathname === `${base}/` || pathname.startsWith(`${base}/`)) {
    return `${mapExternalPathnameToInternal(pathname, base)}${search}${hash}`;
  }
  return rawRedirect;
}

/**
 * 将管理端内部路由（如 `/admin/dashboard`）映射为浏览器对外地址（如 `/control-7a91c4e6/dashboard`）。
 */
export function toExternalAdminLocation(internalLocation: string, externalBase: string): string {
  const base = normalizeAdminExternalBase(externalBase);
  if (!base) {
    return internalLocation;
  }

  const { pathname, search, hash } = splitLocation(internalLocation);
  const externalPathname = mapInternalPathnameToExternal(pathname, base);
  const mapRedirect = (val: string) => toExternalAdminLocation(val, base);
  const externalSearch = rewriteRedirectQuery(search, mapRedirect);
  return `${externalPathname}${externalSearch}${hash}`;
}

/**
 * 创建支持隐藏管理入口前缀的浏览器 History 适配器。
 *
 * 当 Vite `base`（来自 `ADMIN_URL`）是自定义隐藏路径（例如 `/control-7a91c4e6/`）时，
 * 浏览器地址栏、历史栈、`<router-link>` 与 `redirect` 参数全部使用隐藏前缀，
 * 应用内部路由保持 `/admin/*` 不变且不对外泄露 `/admin`。
 */
export function createAdminWebHistory(rawBase?: string): RouterHistory {
  const externalBase = normalizeAdminExternalBase(rawBase);
  if (!externalBase) {
    return createWebHistory('/');
  }

  const rawHistory = createWebHistory('/');

  return {
    get base() {
      return rawHistory.base;
    },
    get location(): HistoryLocation {
      return toInternalAdminLocation(rawHistory.location, externalBase);
    },
    get state(): HistoryState {
      return rawHistory.state;
    },
    push(to: HistoryLocation, data?: HistoryState) {
      rawHistory.push(toExternalAdminLocation(to, externalBase), data);
    },
    replace(to: HistoryLocation, data?: HistoryState) {
      rawHistory.replace(toExternalAdminLocation(to, externalBase), data);
    },
    go(delta: number, triggerListeners?: boolean) {
      rawHistory.go(delta, triggerListeners);
    },
    listen(callback: NavigationCallback) {
      return rawHistory.listen((to, from, information) => {
        callback(toInternalAdminLocation(to, externalBase), toInternalAdminLocation(from, externalBase), information);
      });
    },
    createHref(location: HistoryLocation) {
      return rawHistory.createHref(toExternalAdminLocation(location, externalBase));
    },
    destroy() {
      rawHistory.destroy();
    },
  };
}

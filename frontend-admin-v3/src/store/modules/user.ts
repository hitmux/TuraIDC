import { defineStore } from 'pinia';

import { adminAuthApi } from '@/api/auth';
import { ensureAdminSession, isAdminLoggedIn, logoutAdminSession, removeAdminSession } from '@/app/runtime/session';
import { t } from '@/locales';
import { usePermissionStore } from '@/store';
import type { UserInfo } from '@/types/interface';

const InitUserInfo: UserInfo = {
  name: '', // 用户名，用于展示在页面右上角头像处
  roles: [], // 前端权限模型使用 如果使用请配置modules/permission-fe.ts使用
};

export const useUserStore = defineStore('user', {
  state: () => ({
    authenticated: isAdminLoggedIn(),
    userInfo: { ...InitUserInfo },
  }),
  getters: {
    roles: (state) => {
      return state.userInfo?.roles;
    },
  },
  actions: {
    async login(userInfo: Record<string, unknown>) {
      const username = String(userInfo.username || userInfo.account || '');
      const payload = {
        ...userInfo,
        username,
      };
      const res = (await adminAuthApi.login(payload)) as {
        admin?: Partial<UserInfo> & { permissions?: string[] };
        features?: Record<string, boolean>;
      };
      this.authenticated = isAdminLoggedIn();
      const admin = res.admin || {};
      const role = typeof admin.role === 'string' && admin.role ? admin.role : '';
      this.userInfo = {
        name: admin.nickname || admin.username || admin.email || t('common.administrator'),
        roles: role ? [role] : [],
        permissions: admin.permissions || [],
        features: res.features || {},
        ...admin,
      };
    },
    syncTokenFromSession() {
      this.authenticated = isAdminLoggedIn();
    },
    hydrateUserInfo(
      admin: Partial<UserInfo> & { permissions?: string[] },
      features?: Record<string, boolean>,
    ) {
      const role = typeof admin.role === 'string' && admin.role ? admin.role : '';
      this.userInfo = {
        ...admin,
        name: admin.nickname || admin.username || admin.email || t('common.administrator'),
        roles: role ? [role] : [],
        permissions: admin.permissions || [],
        features: features || admin.features || {},
      };
      this.syncTokenFromSession();
      return this.userInfo;
    },
    async getUserInfo() {
      await ensureAdminSession();
      const authenticated = isAdminLoggedIn();
      if (!authenticated) {
        this.authenticated = false;
        this.userInfo = { ...InitUserInfo };
        throw new Error(t('common.notLoggedIn'));
      }
      this.authenticated = authenticated;
      const res = (await adminAuthApi.info()) as {
        admin?: Partial<UserInfo> & { permissions?: string[] };
        features?: Record<string, boolean>;
      };
      const admin = res.admin || {};
      const role = typeof admin.role === 'string' && admin.role ? admin.role : '';
      this.userInfo = {
        name: admin.nickname || admin.username || admin.email || t('common.administrator'),
        roles: role ? [role] : [],
        permissions: admin.permissions || [],
        features: res.features || {},
        ...admin,
      };
      // 同步内存中的会话状态。
      this.syncTokenFromSession();
      return this.userInfo;
    },
    async logout() {
      await logoutAdminSession();
      this.authenticated = false;
      this.userInfo = { ...InitUserInfo };
      removeAdminSession();
    },
    // 仅清理本地会话（token + userInfo），不调用后端 logout 接口。
    // 用于落地登录页时清理已失效的残留会话，避免误触发后端调用。
    resetLocalSession() {
      this.authenticated = false;
      this.userInfo = { ...InitUserInfo };
      removeAdminSession();
    },
  },
  persist: {
    afterHydrate: () => {
      const permissionStore = usePermissionStore();
      permissionStore.initRoutes();
    },
    key: 'user',
    // 认证 Cookie 由后端管理；仅持久化展示资料，不持久化登录凭据。
    // 仅持久化 userInfo，减少刷新后重复请求 getUserInfo。
    pick: ['userInfo'],
  },
});

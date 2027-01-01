import { defineStore } from 'pinia';

import type { AdminTwoFactorVerifyLoginPayload } from '@/api/auth';
import { adminAuthApi, adminPasskeyApi, adminTwoFactorApi } from '@/api/auth';
import { ensureAdminSession, isAdminLoggedIn, logoutAdminSession, removeAdminSession } from '@/app/runtime/session';
import { resetTurnstileGateState, syncTurnstileGateState } from '@/app/runtime/turnstileGate';
import { t } from '@/locales';
import { usePermissionStore } from '@/store';
import type { UserInfo } from '@/types/interface';

const InitUserInfo: UserInfo = {
  name: '', // 用户名，用于展示在页面右上角头像处
  roles: [], // 前端权限模型使用 如果使用请配置modules/permission-fe.ts使用
};

/** 登录接口的返回：HttpOnly Cookie 会话（browser_session），或两步验证挑战 */
interface AdminLoginResponse {
  browser_session?: {
    authenticated: boolean;
    csrf_token: string | null;
  };
  admin?: Partial<UserInfo> & { permissions?: string[] };
  features?: Record<string, boolean>;
  requires_2fa?: boolean;
  challenge_token?: string;
  methods?: string[];
  expires_at?: string;
}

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
      const res = (await adminAuthApi.login(payload)) as AdminLoginResponse;

      // 已启用两步验证：这一步拿到的只是挑战，绝不能标记已登录或写入用户信息，
      // 否则前端会以为已登录、路由守卫放行，等于把 2FA 绕过去了。
      if (res?.requires_2fa === true) {
        return res;
      }

      this.applySession(res);
      return res;
    },
    /**
     * 两步验证登录第二步：凭 challenge_token + 验证码（或恢复码）建立正式 Cookie 会话。
     * 成功后与密码直登完全一致地落地会话。
     */
    async verifyTwoFactorLogin(data: AdminTwoFactorVerifyLoginPayload) {
      const res = (await adminTwoFactorApi.verifyLogin(data)) as AdminLoginResponse;
      this.applySession(res);
      return res;
    },
    /** Passkey 无密码登录：断言通过后与密码直登同构地落地 Cookie 会话 */
    async loginWithPasskey(data: {
      challenge_token: string;
      credential_id: string;
      client_data_json: string;
      authenticator_data: string;
      signature: string;
    }) {
      const res = (await adminPasskeyApi.login(data)) as AdminLoginResponse;
      this.applySession(res);
      return res;
    },
    /** 把一次成功登录的返回写进 store（密码直登、2FA 第二步与 Passkey 登录共用；Cookie 由响应拦截器 observeAdminSession 落地） */
    applySession(res: AdminLoginResponse) {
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
    hydrateUserInfo(admin: Partial<UserInfo> & { permissions?: string[] }, features?: Record<string, boolean>) {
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
        turnstile_gate?: unknown;
      };
      syncTurnstileGateState(res.turnstile_gate);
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
      resetTurnstileGateState();
    },
    // 仅清理本地会话（token + userInfo），不调用后端 logout 接口。
    // 用于落地登录页时清理已失效的残留会话，避免误触发后端调用。
    resetLocalSession() {
      this.authenticated = false;
      this.userInfo = { ...InitUserInfo };
      removeAdminSession();
      resetTurnstileGateState();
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

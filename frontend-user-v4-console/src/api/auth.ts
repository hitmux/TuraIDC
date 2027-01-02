import type { AxiosRequestConfig } from 'axios';

import type {
  ApiEnvelope,
  ClientAlipayAccount,
  ClientAuthSessionPayload,
  ClientNotificationPreferences,
  ClientUserInfo,
  ClientVerificationPayload,
} from '@/types/client';
import request from '@/utils/request';

type RequestConfig = AxiosRequestConfig & { silentError?: boolean };

const SILENT_ERROR_CONFIG: RequestConfig = { silentError: true };

function getEnvelope<T>(url: string, config?: RequestConfig) {
  return request.get<ApiEnvelope<T>, ApiEnvelope<T>>(url, config);
}

function postEnvelope<T>(url: string, data?: Record<string, unknown>, config?: RequestConfig) {
  return request.post<ApiEnvelope<T>, ApiEnvelope<T>>(url, data, config);
}

function putEnvelope<T>(url: string, data?: Record<string, unknown>) {
  return request.put<ApiEnvelope<T>, ApiEnvelope<T>>(url, data);
}

export const clientAuthApi = {
  login: (data: Record<string, unknown>) => postEnvelope<ClientAuthSessionPayload>('/v2/client/login', data),
  loginByCode: (data: Record<string, unknown>) =>
    postEnvelope<ClientAuthSessionPayload>('/v2/client/auth/login-by-code', data),
  register: (data: Record<string, unknown>) => postEnvelope<ClientAuthSessionPayload>('/v2/client/register', data),
  exchangeLoginAsCode: (data: Record<string, unknown>) =>
    postEnvelope<ClientAuthSessionPayload>('/v2/client/auth/login-as/exchange', data),
  verifyTwoFactorLogin: (data: ClientTwoFactorVerifyLoginPayload) =>
    postEnvelope<ClientAuthSessionPayload>('/v2/client/login/2fa', data),
  captchaConfig: () => request.get('/v2/client/auth/captcha-config'),
  info: () => getEnvelope<ClientUserInfo>('/v2/client/auth/info'),
  turnstileGateStatus: () =>
    getEnvelope<Record<string, unknown>>('/v2/client/auth/turnstile-gate', SILENT_ERROR_CONFIG),
  verifyTurnstileGate: (token: string) =>
    postEnvelope<Record<string, unknown>>('/v2/client/auth/turnstile-verify', { token }, SILENT_ERROR_CONFIG),
  updateProfile: (data: Record<string, unknown>) => request.put('/v2/client/auth/profile', data),
  changePassword: (data: Record<string, unknown>) => request.put('/v2/client/password', data),
  updatePhone: (data: ClientUpdatePhonePayload) => request.put('/v2/client/auth/phone', data),
  updateEmail: (data: ClientUpdateEmailPayload) => request.put('/v2/client/auth/email', data),
  alipayAccount: () => getEnvelope<ClientAlipayAccount>('/v2/client/auth/alipay-account'),
  updateAlipayAccount: (data: Record<string, unknown>) =>
    putEnvelope<ClientAlipayAccount>('/v2/client/auth/alipay-account', data),
  initVerification: (data: Record<string, unknown>) =>
    postEnvelope<ClientVerificationPayload>('/v2/client/verification/init', data, SILENT_ERROR_CONFIG),
  verificationQrcode: (data: Record<string, unknown>) =>
    postEnvelope<ClientVerificationPayload>('/v2/client/verification/qrcode', data, SILENT_ERROR_CONFIG),
  closeVerificationSession: (data: Record<string, unknown>) =>
    postEnvelope<ClientVerificationPayload>('/v2/client/verification/close', data, SILENT_ERROR_CONFIG),
  verificationStatus: (params?: Record<string, unknown>) =>
    getEnvelope<ClientVerificationPayload>('/v2/client/verification/status', { params, ...SILENT_ERROR_CONFIG }),
  restartVerification: () =>
    postEnvelope<ClientVerificationPayload>('/v2/client/verification/restart', undefined, SILENT_ERROR_CONFIG),
  verificationFeeConfig: () => request.get('/v2/client/verification/fee-config'),
  notificationPreferences: () => getEnvelope<ClientNotificationPreferences>('/v2/client/auth/notification-preferences'),
  updateNotificationPreferences: (data: Record<string, unknown>) =>
    putEnvelope<ClientNotificationPreferences>('/v2/client/auth/notification-preferences', data),
  sendPhoneCode: (data: Record<string, unknown>) => request.post('/v2/client/auth/phone-code', data),
  sendEmailCode: (data: Record<string, unknown>) => request.post('/v2/client/auth/email-code', data),
  resetPassword: (data: Record<string, unknown>) => request.post('/v2/client/auth/reset-password', data),
  logout: () => request.post('/v2/client/auth/logout'),

  // 第三方登录（彩虹聚合登录）
  socialProviders: () =>
    getEnvelope<{ providers: SocialProvider[]; auto_register: boolean }>('/v2/client/auth/social/providers', {
      ...SILENT_ERROR_CONFIG,
    }),
  socialRedirect: (channel: string, redirectUri: string) =>
    postEnvelope<{ redirect_url: string; state: string }>(
      `/v2/client/auth/social/${encodeURIComponent(channel)}/redirect`,
      {
        redirect_uri: redirectUri,
      },
    ),
  socialBindRedirect: (channel: string, redirectUri?: string) =>
    postEnvelope<{ redirect_url: string; state: string }>(
      `/v2/client/auth/social/${encodeURIComponent(channel)}/bind-redirect`,
      redirectUri ? { redirect_uri: redirectUri } : undefined,
    ),
  socialCallback: (channel: string, data: { code: string; state: string }) =>
    postEnvelope<SocialCallbackResult>(`/v2/client/auth/social/${encodeURIComponent(channel)}/callback`, data),
  socialBind: (channel: string, data: { code: string; state: string }) =>
    postEnvelope<{ channel: string; nickname: string }>(
      `/v2/client/auth/social/${encodeURIComponent(channel)}/bind`,
      data,
    ),
  socialUnbind: (channel: string, provider?: string) =>
    request.delete(`/v2/client/auth/social/${encodeURIComponent(channel)}/binding`, {
      params: provider ? { provider } : undefined,
    }) as Promise<ApiEnvelope<null>>,
  socialBindings: () => getEnvelope<{ bindings: SocialBinding[] }>('/v2/client/auth/social/bindings'),

  // 配置驱动的第三方登录（oauth_providers 表）：providers 给登录页按钮，
  // start 拿授权跳转地址，callback 由服务商整页重定向到后端，前端只用
  // exchange 把回调带来的一次性 code 换成正式结果（token 或 2FA 挑战）。
  oauthProviders: () =>
    getEnvelope<{ list: OAuthProviderSummary[] }>('/v2/client/auth/social/oauth/providers', {
      ...SILENT_ERROR_CONFIG,
    }),
  oauthStart: (provider: string, intent: 'login' | 'bind', redirectTo?: string) =>
    postEnvelope<{ url: string; state: string }>(`/v2/client/auth/social/oauth/${encodeURIComponent(provider)}/start`, {
      intent,
      // 绑定流程发起页传当前路径，回调完成后回到原地（个人中心）
      ...(redirectTo ? { redirect_to: redirectTo } : {}),
    }),
  oauthExchange: (code: string) => postEnvelope<OAuthExchangeResult>('/v2/client/auth/social/oauth/exchange', { code }),

  // 两步验证自助恢复（邮箱/手机验证码找回）：挑战一次性 + UA 绑定，
  // 核验通过即重置 2FA 并吊销全部会话，用户重新用密码登录。
  twoFactorSendEmailRecovery: (challengeToken: string, email: string) =>
    postEnvelope<{ recovered?: boolean }>('/v2/client/auth/2fa/recover/email', {
      challenge_token: challengeToken,
      email,
    }),
  twoFactorVerifyEmailRecovery: (challengeToken: string, email: string, code: string) =>
    postEnvelope<{ recovered: boolean }>('/v2/client/auth/2fa/recover/email/verify', {
      challenge_token: challengeToken,
      email,
      code,
    }),
  twoFactorSendPhoneRecovery: (challengeToken: string, phone: string) =>
    postEnvelope<{ recovered?: boolean }>('/v2/client/auth/2fa/recover/phone', {
      challenge_token: challengeToken,
      phone,
    }),
  twoFactorVerifyPhoneRecovery: (challengeToken: string, phone: string, code: string) =>
    postEnvelope<{ recovered: boolean }>('/v2/client/auth/2fa/recover/phone/verify', {
      challenge_token: challengeToken,
      phone,
      code,
    }),
};

/** 绑定 / 换绑手机号请求体 */
export interface ClientUpdatePhonePayload {
  phone: string;
  code: string;
  old_code?: string;
  password?: string;
  two_factor_code?: string;
  recovery_code?: string;
  [key: string]: unknown;
}

/** 绑定 / 换绑邮箱请求体 */
export interface ClientUpdateEmailPayload {
  email: string;
  code: string;
  old_code?: string;
  password?: string;
  two_factor_code?: string;
  recovery_code?: string;
  [key: string]: unknown;
}

/** 客户端 Passkey Step-Up 二次断言载荷 */
export interface ClientPasskeyAssertionPayload {
  challenge_token: string;
  credential_id: string;
  client_data_json: string;
  authenticator_data: string;
  signature: string;
}

/** 客户端 Passkey 敏感操作（注册挑战下发 / 删除凭证）的 Step-Up 请求体 */
export interface ClientPasskeyStepUpPayload {
  password?: string;
  code?: string;
  recovery_code?: string;
  email_code?: string;
  phone_code?: string;
  step_up_token?: string;
  passkey_assertion?: ClientPasskeyAssertionPayload;
  [key: string]: unknown;
}

/** 客户端 Passkey（WebAuthn）：无密码登录 + 自助管理，与管理员侧同一套动作名 */
export const clientPasskeyApi = {
  list: () => getEnvelope<{ items: ClientPasskeyCredential[] }>('/v2/client/auth/passkey'),
  stepUpOptions: () => postEnvelope<ClientPasskeyChallenge>('/v2/client/auth/passkey/step-up/options'),
  registerOptions: (data: ClientPasskeyStepUpPayload) =>
    postEnvelope<ClientPasskeyChallenge>('/v2/client/auth/passkey/register/options', data),
  register: (data: {
    challenge_token: string;
    client_data_json: string;
    attestation_object: string;
    label?: string;
    transports?: string[];
  }) => postEnvelope<{ credential: ClientPasskeyCredential }>('/v2/client/auth/passkey/register', data),
  remove: (credentialId: number, data: ClientPasskeyStepUpPayload) =>
    request.delete(`/v2/client/auth/passkey/${credentialId}`, { data }) as Promise<ApiEnvelope<null>>,
  loginOptions: (username: string) =>
    postEnvelope<ClientPasskeyChallenge>('/v2/client/auth/passkey/login/options', { username }, SILENT_ERROR_CONFIG),
  login: (data: {
    challenge_token: string;
    credential_id: string;
    client_data_json: string;
    authenticator_data: string;
    signature: string;
  }) => postEnvelope<ClientAuthSessionPayload>('/v2/client/auth/passkey/login', data, SILENT_ERROR_CONFIG),
};

export interface ClientPasskeyCredential {
  id: number;
  label: string;
  transports: string[];
  created_at: string | null;
  last_used_at: string | null;
}

export interface ClientPasskeyChallenge {
  publicKey: {
    challenge: string;
    rp?: { id?: string; name?: string };
    user?: { id: string; name?: string; displayName?: string };
    pubKeyCredParams?: PublicKeyCredentialParameters[];
    timeout?: number;
    excludeCredentials?: Array<{ id: string; type?: PublicKeyCredentialType; transports?: AuthenticatorTransport[] }>;
    authenticatorSelection?: AuthenticatorSelectionCriteria;
    attestation?: AttestationConveyancePreference;
    rpId?: string;
    allowCredentials?: Array<{ id: string; type?: PublicKeyCredentialType; transports?: AuthenticatorTransport[] }>;
    userVerification?: UserVerificationRequirement;
    extensions?: AuthenticationExtensionsClientInputs;
  };
  challenge_token: string;
}

/** 两步验证登录第二步的请求体：身份由 challenge_token 在服务端解出，不接受账号标识 */
export interface ClientTwoFactorVerifyLoginPayload {
  challenge_token: string;
  code?: string;
  recovery_code?: string;
  [key: string]: unknown;
}

/** 两步验证状态（不含任何密钥材料） */
export interface ClientTwoFactorStatus {
  enabled: boolean;
  pending_setup: boolean;
  enabled_at: string | null;
  last_used_at: string | null;
  recovery_codes_remaining: number;
  locked_until: string | null;
}

/** setup 的返回：明文密钥与恢复码只出现这一次 */
export interface ClientTwoFactorSetupResult {
  secret: string;
  otpauth_uri: string;
  recovery_codes: string[];
  setup_token: string;
  expires_in: number;
}

/** 关闭 / 重新生成恢复码的 step-up 请求体 */
export interface ClientTwoFactorStepUpPayload {
  password: string;
  code?: string;
  recovery_code?: string;
  [key: string]: unknown;
}

/**
 * 两步验证自助管理接口（登录态内）。
 *
 * 这里的错误由调用方自行提示（登录页的 2FA 步骤要与登录保持同一种提示体验），
 * 不用 silentError：拦截器的 toast 与各页面逻辑已经约定好 __handled 语义。
 */
export const clientTwoFactorApi = {
  status: () => getEnvelope<ClientTwoFactorStatus>('/v2/client/auth/2fa/status'),
  setup: (data: { password: string }) => postEnvelope<ClientTwoFactorSetupResult>('/v2/client/auth/2fa/setup', data),
  enable: (data: { setup_token: string; code: string }) => postEnvelope<null>('/v2/client/auth/2fa/enable', data),
  disable: (data: ClientTwoFactorStepUpPayload) => postEnvelope<null>('/v2/client/auth/2fa/disable', data),
  regenerateRecoveryCodes: (data: ClientTwoFactorStepUpPayload) =>
    postEnvelope<{ recovery_codes: string[] }>('/v2/client/auth/2fa/recovery-codes', data),
};

/** 后端 providers 接口返回的单个渠道 */
export interface SocialProvider {
  provider: string;
  channel: string;
  label: string;
  /** 可选图标键或 HTTPS 图标地址（配置驱动 OAuth 渠道自带 icon 字段） */
  icon?: string;
}

/** oauth_providers 表下发的登录按钮 */
export interface OAuthProviderSummary {
  code: string;
  name: string;
  driver: string;
  icon: string;
  auto_register: boolean;
}

/** exchange 一次性 code 换回的结果：登录 / 需要 2FA / 待补资料注册 / 绑定完成 */
export interface OAuthExchangeResult {
  action: 'login' | 'requires_2fa' | 'register' | 'bound';
  user_id?: number;
  browser_session?: {
    authenticated: boolean;
    csrf_token: string | null;
  };
  user?: Record<string, unknown>;
  requires_2fa?: boolean;
  challenge_token?: string;
  methods?: string[];
  login_method?: 'password' | 'code' | 'social';
  can_self_recover?: boolean;
  expires_at?: string;
  expires_in?: number;
  register_intent?: string;
  profile?: { uid: string; nickname: string; email: string; avatar: string };
  provider?: string;
}

/** 后端 callback 接口的返回体 */
export interface SocialCallbackResult {
  bound: boolean;
  auto_register: boolean;
  register_intent?: string | null;
  channel: string;
  nickname: string;
  avatar: string;
  social_uid: string;
  login_token: string | null;
  browser_session?: {
    authenticated: boolean;
    csrf_token: string | null;
  };
  /** 已启用两步验证：bound 仍为 true，但未建立会话，需要凭 challenge_token 完成第二步 */
  requires_2fa?: boolean;
  challenge_token?: string;
  methods?: string[];
  login_method?: 'password' | 'code' | 'social';
  can_self_recover?: boolean;
  expires_at?: string;
  user?: ClientUserInfo;
}

/** 已绑定的一条记录 */
export interface SocialBinding {
  provider: string;
  channel: string;
  nickname: string;
  avatar: string;
  bound_at: string;
}

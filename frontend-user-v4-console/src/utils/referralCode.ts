import type { LocationQuery } from 'vue-router';

import siteApi from '@/api/site';

export const REFERRAL_CODE_MAX_LENGTH = 24;

const COOKIE_NAME = 'turaidc_referral_code';
const SECONDS_PER_DAY = 86_400;
let latestInvitation = 0;

export function normalizeReferralCode(value: unknown): string {
  const code = typeof value === 'string' ? value.trim() : '';
  return code.length <= REFERRAL_CODE_MAX_LENGTH ? code : '';
}

export function authEntryQuery({ redirect, ref }: LocationQuery) {
  const referralCode = normalizeReferralCode(ref);
  return { ...(redirect ? { redirect } : {}), ...(referralCode ? { ref: referralCode } : {}) };
}

function readReferralCookie() {
  const prefix = `${COOKIE_NAME}=`;
  const cookie = document.cookie
    .split(';')
    .map((part) => part.trim())
    .find((part) => part.startsWith(prefix));
  try {
    const stored = JSON.parse(decodeURIComponent(cookie?.slice(prefix.length) ?? 'null'));
    if (typeof stored?.capturedAt !== 'number') return undefined;

    return { code: normalizeReferralCode(stored.code), capturedAt: stored.capturedAt };
  } catch {
    return undefined;
  }
}

export function readReferralCodeCookie(): string {
  return readReferralCookie()?.code ?? '';
}

export async function rememberReferralCode(code: string): Promise<void> {
  const invitation = ++latestInvitation;
  const capturedAt = Date.now();
  try {
    const response = await siteApi.config({ silentError: true });
    const value: unknown = response.data?.referral_cookie_ttl_days;
    if (typeof value !== 'string' || !/^\d{1,3}$/.test(value)) return;

    const days = Number(value);
    if (invitation !== latestInvitation || days > 365 || (readReferralCookie()?.capturedAt ?? 0) > capturedAt) return;

    const secure = window.location.protocol === 'https:' ? '; Secure' : '';
    const cookieValue = encodeURIComponent(JSON.stringify({ code, capturedAt }));
    document.cookie = `${COOKIE_NAME}=${cookieValue}; Path=/; Max-Age=${days * SECONDS_PER_DAY}; SameSite=Lax${secure}`;
  } catch {
    // 公开配置读取失败时，邀请链接上的推荐码仍可随注册表单提交。
  }
}

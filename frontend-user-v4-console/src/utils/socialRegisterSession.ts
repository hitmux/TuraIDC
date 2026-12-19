const SOCIAL_REGISTER_STORAGE_KEY = 'turaidc:social-auto-register';
const SOCIAL_REGISTER_TTL_MS = 10 * 60 * 1000;

export interface PendingSocialRegister {
  channel: string;
  code: string;
  state: string;
}

interface StoredSocialRegister extends PendingSocialRegister {
  expires_at: number;
}

export function savePendingSocialRegister(payload: PendingSocialRegister): void {
  if (typeof window === 'undefined') return;
  const channel = String(payload.channel || '').trim();
  const code = String(payload.code || '').trim();
  const state = String(payload.state || '').trim();
  if (!channel || !code || !state) return;

  const entry: StoredSocialRegister = {
    channel,
    code,
    state,
    expires_at: Date.now() + SOCIAL_REGISTER_TTL_MS,
  };
  try {
    window.sessionStorage.setItem(SOCIAL_REGISTER_STORAGE_KEY, JSON.stringify(entry));
  } catch {
    // sessionStorage 在受限隐私模式下可能不可用，静默忽略
  }
}

export function readPendingSocialRegister(): PendingSocialRegister | null {
  if (typeof window === 'undefined') return null;
  try {
    const raw = window.sessionStorage.getItem(SOCIAL_REGISTER_STORAGE_KEY);
    if (!raw) return null;
    const parsed = JSON.parse(raw) as Partial<StoredSocialRegister> | null;
    const expiresAt = Number(parsed?.expires_at || 0);
    const channel = String(parsed?.channel || '').trim();
    const code = String(parsed?.code || '').trim();
    const state = String(parsed?.state || '').trim();
    if (!channel || !code || !state || !Number.isFinite(expiresAt) || expiresAt <= Date.now()) {
      window.sessionStorage.removeItem(SOCIAL_REGISTER_STORAGE_KEY);
      return null;
    }
    return { channel, code, state };
  } catch {
    clearPendingSocialRegister();
    return null;
  }
}

export function clearPendingSocialRegister(): void {
  if (typeof window === 'undefined') return;
  try {
    window.sessionStorage.removeItem(SOCIAL_REGISTER_STORAGE_KEY);
  } catch {
    // 忽略受限存储异常
  }
}

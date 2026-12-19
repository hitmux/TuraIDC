const SOCIAL_REGISTER_STORAGE_KEY = 'turaidc:social-auto-register';
const SOCIAL_REGISTER_TTL_MS = 10 * 60 * 1000;

export interface PendingSocialRegister {
  register_intent: string;
}

interface StoredSocialRegister extends PendingSocialRegister {
  expires_at: number;
}

export function savePendingSocialRegister(registerIntent: string): boolean {
  if (typeof window === 'undefined') return false;
  const entry: StoredSocialRegister = {
    register_intent: registerIntent,
    expires_at: Date.now() + SOCIAL_REGISTER_TTL_MS,
  };
  try {
    window.sessionStorage.setItem(SOCIAL_REGISTER_STORAGE_KEY, JSON.stringify(entry));
    return true;
  } catch {
    return false;
  }
}

export function readPendingSocialRegister(): PendingSocialRegister | null {
  if (typeof window === 'undefined') return null;
  try {
    const raw = window.sessionStorage.getItem(SOCIAL_REGISTER_STORAGE_KEY);
    if (!raw) return null;
    const parsed = JSON.parse(raw) as Partial<StoredSocialRegister> | null;
    const expiresAt = Number(parsed?.expires_at || 0);
    const registerIntent = parsed?.register_intent;
    if (
      typeof registerIntent !== 'string' ||
      !registerIntent ||
      !Number.isFinite(expiresAt) ||
      expiresAt <= Date.now()
    ) {
      window.sessionStorage.removeItem(SOCIAL_REGISTER_STORAGE_KEY);
      return null;
    }
    return { register_intent: registerIntent };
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

const SOCIAL_REGISTER_STORAGE_KEY = 'turaidc:social-auto-register';
const SOCIAL_REGISTER_TTL_MS = 10 * 60 * 1000;

export interface PendingSocialRegister {
  register_intent: string;
}

interface StoredSocialRegister extends PendingSocialRegister {
  expires_at: number;
}

let pendingSocialRegister: StoredSocialRegister | null = null;

function clearLegacySocialRegisterStorage(): void {
  if (typeof window === 'undefined') return;
  try {
    window.sessionStorage.removeItem(SOCIAL_REGISTER_STORAGE_KEY);
  } catch {
    // 忽略受限存储异常
  }
}

export function savePendingSocialRegister(registerIntent: string): boolean {
  if (!registerIntent) {
    clearPendingSocialRegister();
    return false;
  }
  clearLegacySocialRegisterStorage();
  pendingSocialRegister = {
    register_intent: registerIntent,
    expires_at: Date.now() + SOCIAL_REGISTER_TTL_MS,
  };
  return true;
}

export function readPendingSocialRegister(): PendingSocialRegister | null {
  if (!pendingSocialRegister) return null;
  if (
    !pendingSocialRegister.register_intent ||
    !Number.isFinite(pendingSocialRegister.expires_at) ||
    pendingSocialRegister.expires_at <= Date.now()
  ) {
    clearPendingSocialRegister();
    return null;
  }
  return { register_intent: pendingSocialRegister.register_intent };
}

export function clearPendingSocialRegister(): void {
  pendingSocialRegister = null;
  clearLegacySocialRegisterStorage();
}

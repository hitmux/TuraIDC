import { reactive } from 'vue';

export interface TurnstileGatePayload {
  enabled?: boolean;
  required?: boolean;
  verified?: boolean;
  scope?: string;
  site_key?: string;
  appearance?: string;
  theme?: string;
  size?: string;
  language?: string;
  sdk_timeout?: number;
  ttl_minutes?: number;
  verified_until?: string | null;
}

export interface TurnstileGateState {
  synced: boolean;
  enabled: boolean;
  required: boolean;
  verified: boolean;
  siteKey: string;
  appearance: 'always' | 'interaction-only' | 'execute';
  theme: 'auto' | 'light' | 'dark';
  size: 'normal' | 'flexible' | 'compact';
  language: string;
  sdkTimeoutMs: number;
  verifiedUntil: string | null;
}

const DEFAULT_SDK_URL = 'https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit';

export const TURNSTILE_GATE_REQUIRED_CODE = 40320;

export const turnstileGateState = reactive<TurnstileGateState>({
  synced: false,
  enabled: false,
  required: false,
  verified: true,
  siteKey: '',
  appearance: 'always',
  theme: 'auto',
  size: 'normal',
  language: 'zh-cn',
  sdkTimeoutMs: 15000,
  verifiedUntil: null,
});

function normalizeAppearance(raw: unknown): TurnstileGateState['appearance'] {
  return raw === 'interaction-only' || raw === 'execute' ? raw : 'always';
}

function normalizeTheme(raw: unknown): TurnstileGateState['theme'] {
  return raw === 'light' || raw === 'dark' ? raw : 'auto';
}

function normalizeSize(raw: unknown): TurnstileGateState['size'] {
  return raw === 'flexible' || raw === 'compact' ? raw : 'normal';
}

export function syncTurnstileGateState(raw: unknown): void {
  if (!raw || typeof raw !== 'object' || Array.isArray(raw)) {
    return;
  }

  const payload = raw as TurnstileGatePayload;
  const enabled = payload.enabled === true && Boolean(String(payload.site_key || '').trim());
  const verified = !enabled || payload.verified === true || payload.required === false;

  turnstileGateState.synced = true;
  turnstileGateState.enabled = enabled;
  turnstileGateState.verified = verified;
  turnstileGateState.required = enabled && !verified;
  turnstileGateState.siteKey = enabled ? String(payload.site_key || '').trim() : '';
  turnstileGateState.appearance = normalizeAppearance(payload.appearance);
  turnstileGateState.theme = normalizeTheme(payload.theme);
  turnstileGateState.size = normalizeSize(payload.size);
  turnstileGateState.language = String(payload.language || 'zh-cn').trim() || 'zh-cn';
  const sdkTimeoutSec = Number(payload.sdk_timeout ?? 15);
  turnstileGateState.sdkTimeoutMs =
    Number.isFinite(sdkTimeoutSec) && sdkTimeoutSec >= 5 && sdkTimeoutSec <= 60 ? sdkTimeoutSec * 1000 : 15000;
  turnstileGateState.verifiedUntil = typeof payload.verified_until === 'string' ? payload.verified_until : null;
}

export function requireTurnstileGateFromError(payload: unknown): boolean {
  const data = (payload as { data?: { scope?: unknown; turnstile_required?: unknown; gate?: unknown } } | null)?.data;
  if (!data || typeof data !== 'object' || data.scope !== 'turnstile_auth_gate') {
    return false;
  }

  if (data.gate && typeof data.gate === 'object') {
    syncTurnstileGateState({
      ...(data.gate as TurnstileGatePayload),
      enabled: true,
      required: true,
      verified: false,
    });
  } else {
    turnstileGateState.synced = true;
    turnstileGateState.enabled = true;
    turnstileGateState.verified = false;
    turnstileGateState.required = true;
  }

  return true;
}

export function markTurnstileGateSynced(): void {
  turnstileGateState.synced = true;
}

export function resetTurnstileGateState(): void {
  turnstileGateState.synced = false;
  turnstileGateState.enabled = false;
  turnstileGateState.required = false;
  turnstileGateState.verified = true;
  turnstileGateState.siteKey = '';
  turnstileGateState.verifiedUntil = null;
}

export interface TurnstileApi {
  render: (container: HTMLElement | string, options: Record<string, unknown>) => string;
  reset?: (widgetId?: string) => void;
  remove?: (widgetId?: string) => void;
}

declare global {
  interface Window {
    turnstile?: TurnstileApi;
  }
}

let sdkPromise: Promise<TurnstileApi> | null = null;

export function loadTurnstileSdk(timeoutMs = 15000): Promise<TurnstileApi> {
  if (typeof window === 'undefined') {
    return Promise.reject(new Error('浏览器环境不可用'));
  }

  if (window.turnstile) {
    return Promise.resolve(window.turnstile);
  }

  if (sdkPromise) {
    return sdkPromise;
  }

  sdkPromise = new Promise<TurnstileApi>((resolve, reject) => {
    let settled = false;
    let scriptEl: HTMLScriptElement | null = null;
    const resetFailedScript = () => {
      if (scriptEl?.parentNode) {
        scriptEl.parentNode.removeChild(scriptEl);
      }
      sdkPromise = null;
    };
    const finish = (cb: () => void) => {
      if (settled) return;
      settled = true;
      window.clearTimeout(timer);
      cb();
    };

    const timer = window.setTimeout(() => {
      finish(() => {
        resetFailedScript();
        reject(new Error('Cloudflare Turnstile 加载超时，请检查网络或重试'));
      });
    }, timeoutMs);

    const onLoad = () => {
      finish(() => {
        if (window.turnstile) {
          resolve(window.turnstile);
        } else {
          resetFailedScript();
          reject(new Error('Cloudflare Turnstile 组件未正确加载'));
        }
      });
    };

    const onError = () => {
      finish(() => {
        resetFailedScript();
        reject(new Error('Cloudflare Turnstile 脚本加载失败，请稍后重试'));
      });
    };

    const existing = document.querySelector<HTMLScriptElement>('script[data-turnstile-sdk="v0"]');
    if (existing) {
      scriptEl = existing;
      existing.addEventListener('load', onLoad, { once: true });
      existing.addEventListener('error', onError, { once: true });
      return;
    }

    const script = document.createElement('script');
    scriptEl = script;
    script.src = DEFAULT_SDK_URL;
    script.async = true;
    script.defer = true;
    script.dataset.turnstileSdk = 'v0';
    script.onload = onLoad;
    script.onerror = onError;
    document.head.appendChild(script);
  });

  return sdkPromise;
}

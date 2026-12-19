import { sanitizeHttpUrl } from '@turaidc/shared/runtime';
import { MessagePlugin } from 'tdesign-vue-next';
import { onBeforeUnmount, ref } from 'vue';

import clientApi from '@/api/client';
import { t } from '@/locales';
import type { ServiceVncCredentials } from '@/types/client';

import { resolveErrorMessage, VNC_CREDENTIAL_STORAGE_PREFIX } from './useConsoleCore';

export interface UseConsoleVncOptions {
  serviceId: { value: number };
  actionLoading: { value: boolean };
  activeTab: { value: string };
}

const VNC_CREDENTIAL_TTL_MS = 10 * 60 * 1000;

export function useConsoleVnc(options: UseConsoleVncOptions) {
  const { serviceId, actionLoading, activeTab } = options;

  const vncUrl = ref('');
  const externalVncUrl = ref('');
  const storedCredentialKeys = new Set<string>();

  function sweepExpiredVncCredentials(targetWindow: Window | null = window) {
    const storage = targetWindow?.sessionStorage;
    if (!storage) return;
    const now = Date.now();
    try {
      for (let index = storage.length - 1; index >= 0; index -= 1) {
        const key = storage.key(index);
        if (!key || !key.startsWith(VNC_CREDENTIAL_STORAGE_PREFIX)) continue;
        try {
          const parsed = JSON.parse(storage.getItem(key) || '{}') as { saved_at?: number };
          const savedAt = Number(parsed?.saved_at || 0);
          if (!Number.isFinite(savedAt) || now - savedAt >= VNC_CREDENTIAL_TTL_MS) {
            storage.removeItem(key);
          }
        } catch {
          storage.removeItem(key);
        }
      }
    } catch {
      // sessionStorage 不可用时静默忽略
    }
  }

  function cleanupStoredVncCredentials() {
    try {
      for (const key of storedCredentialKeys) {
        window.sessionStorage?.removeItem?.(key);
      }
    } catch {
      // sessionStorage 不可用时静默忽略
    } finally {
      storedCredentialKeys.clear();
    }
  }

  onBeforeUnmount(cleanupStoredVncCredentials);

  function decorateVncUrl(rawUrl: unknown): string {
    const safeUrl = sanitizeHttpUrl(rawUrl, { allowRelative: true });
    if (!safeUrl) return '';
    try {
      const target = new URL(safeUrl, window.location.origin);
      if (target.protocol !== 'http:' && target.protocol !== 'https:') return '';
      target.searchParams.set('service_id', String(serviceId.value));
      return target.toString();
    } catch {
      return '';
    }
  }

  function extractVncLaunchToken(rawUrl: unknown): string {
    try {
      return new URL(String(rawUrl || ''), window.location.origin).searchParams.get('token') || '';
    } catch {
      return '';
    }
  }

  function normalizeVncCredentials(payload: unknown): ServiceVncCredentials | null {
    if (!payload || typeof payload !== 'object') return null;
    const source = payload as ServiceVncCredentials;
    const credentials: ServiceVncCredentials = {};
    const username = String(source.username || '').trim();
    const target = String(source.target || '').trim();
    const password = String(source.password || '').trim();

    if (username) credentials.username = username;
    if (target) credentials.target = target;
    if (password) credentials.password = password;

    return Object.keys(credentials).length > 0 ? credentials : null;
  }

  function storeVncCredentialsForUrl(rawUrl: string, payload: unknown, targetWindow: Window | null = window) {
    const token = extractVncLaunchToken(rawUrl);
    const credentials = normalizeVncCredentials(payload);
    if (!token || !credentials) return;

    sweepExpiredVncCredentials(targetWindow);
    const storageKey = `${VNC_CREDENTIAL_STORAGE_PREFIX}${token}`;
    try {
      targetWindow?.sessionStorage?.setItem?.(
        storageKey,
        JSON.stringify({ ...credentials, service_id: serviceId.value, saved_at: Date.now() }),
      );
      if (targetWindow === window) {
        storedCredentialKeys.add(storageKey);
      }
    } catch {
      // sessionStorage can be unavailable in restricted or cross-origin windows.
    }
  }

  async function requestVncUrl(targetWindow: Window | null = null): Promise<{ url: string; external: boolean }> {
    const res = await clientApi.serviceVnc(serviceId.value, { silentError: true });
    const url = String(res.data?.url || '').trim();
    if (!url) throw new Error(t('serviceConsole.errors.vncUrlMissing'));
    if (res.data?.launch_mode === 'external') {
      const safeExternalUrl = sanitizeHttpUrl(url);
      if (!safeExternalUrl) {
        throw new Error(t('serviceConsole.errors.vncUrlMissing'));
      }
      const parsed = new URL(safeExternalUrl);
      if (parsed.username || parsed.password) {
        throw new Error(t('serviceConsole.errors.vncUrlMissing'));
      }
      // 官方登录地址可能带签名，不附加图拉参数，也不写入本地 noVNC 凭据。
      return { url: safeExternalUrl, external: true };
    }
    const decoratedUrl = decorateVncUrl(url);
    if (!decoratedUrl) throw new Error(t('serviceConsole.errors.vncUrlMissing'));
    const credentials = res.data?.vnc_credentials;
    // window 模式只把凭据写入新窗口 sessionStorage，避免残留到父控制台窗口
    if (targetWindow) {
      storeVncCredentialsForUrl(decoratedUrl, credentials, targetWindow);
    } else {
      storeVncCredentialsForUrl(decoratedUrl, credentials);
    }
    return { url: decoratedUrl, external: false };
  }

  async function handleOpenVnc(mode: 'embed' | 'window' = 'embed') {
    const popup = mode === 'window' ? window.open('about:blank', '_blank') : null;
    if (mode === 'window' && !popup) {
      MessagePlugin.warning(t('serviceConsole.vnc.popupBlocked'));
      return;
    }

    if (popup) {
      popup.opener = null;
    }

    actionLoading.value = true;
    try {
      const { url, external } = await requestVncUrl(popup);
      externalVncUrl.value = external ? url : '';
      if (external) vncUrl.value = '';
      activeTab.value = 'vnc';
      if (mode === 'window' && popup) {
        popup.location.replace(url);
        MessagePlugin.success(t('serviceConsole.vnc.windowOpened'));
      } else if (!external) {
        vncUrl.value = url;
        MessagePlugin.success(t('serviceConsole.vnc.loaded'));
      }
    } catch (error: unknown) {
      if (popup) popup.close();
      MessagePlugin.error(resolveErrorMessage(error, t('serviceConsole.errors.vncUrlFailed')));
    } finally {
      actionLoading.value = false;
    }
  }

  return {
    vncUrl,
    externalVncUrl,
    handleOpenVnc,
  };
}

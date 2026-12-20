import { sanitizeHttpUrl } from '@turaidc/shared/runtime';
import { MessagePlugin } from 'tdesign-vue-next';
import { onBeforeUnmount, ref, watch } from 'vue';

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
  let vncRequest = 0;
  let opening = false;
  let pendingPopup: Window | null = null;

  function resetVnc() {
    vncRequest += 1;
    pendingPopup?.close();
    pendingPopup = null;
    if (opening) {
      opening = false;
      actionLoading.value = false;
    }
    vncUrl.value = '';
    externalVncUrl.value = '';
    cleanupStoredVncCredentials();
  }

  watch(() => serviceId.value, resetVnc, { flush: 'sync' });
  onBeforeUnmount(resetVnc);

  function sweepExpiredVncCredentials(targetWindow: Window | null = window) {
    try {
      const storage = targetWindow?.sessionStorage;
      if (!storage) return;
      const now = Date.now();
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

  function decorateVncUrl(rawUrl: unknown): string {
    const safeUrl = sanitizeHttpUrl(rawUrl, { allowRelative: true });
    if (!safeUrl) return '';
    try {
      const target = new URL(safeUrl, window.location.origin);
      if (target.protocol !== 'http:' && target.protocol !== 'https:') return '';
      if (target.origin !== window.location.origin || target.username || target.password) return '';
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

  function resolveVncUrl(data: Awaited<ReturnType<typeof clientApi.serviceVnc>>['data']): {
    url: string;
    external: boolean;
  } {
    const url = String(data?.url || '').trim();
    if (!url) throw new Error(t('serviceConsole.errors.vncUrlMissing'));
    if (data?.launch_mode === 'external') {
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
    return { url: decoratedUrl, external: false };
  }

  async function handleOpenVnc(mode: 'embed' | 'window' = 'embed') {
    if (opening) return;

    const popup = mode === 'window' ? window.open('about:blank', '_blank') : null;
    if (mode === 'window' && !popup) {
      MessagePlugin.warning(t('serviceConsole.vnc.popupBlocked'));
      return;
    }

    if (popup) {
      popup.opener = null;
    }

    const request = ++vncRequest;
    const requestedServiceId = serviceId.value;
    opening = true;
    pendingPopup = popup;
    actionLoading.value = true;
    try {
      const res = await clientApi.serviceVnc(requestedServiceId, { silentError: true });
      if (request !== vncRequest || requestedServiceId !== serviceId.value) return;
      const { url, external } = resolveVncUrl(res.data);
      if (!external) storeVncCredentialsForUrl(url, res.data?.vnc_credentials, popup ?? window);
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
      popup?.close();
      if (request !== vncRequest) return;
      MessagePlugin.error(resolveErrorMessage(error, t('serviceConsole.errors.vncUrlFailed')));
    } finally {
      if (request === vncRequest) {
        opening = false;
        pendingPopup = null;
        actionLoading.value = false;
      }
    }
  }

  return {
    vncUrl,
    externalVncUrl,
    handleOpenVnc,
  };
}

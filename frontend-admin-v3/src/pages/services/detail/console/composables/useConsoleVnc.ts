import { sanitizeHttpUrl } from '@turaidc/shared/runtime';
import { MessagePlugin } from 'tdesign-vue-next';
import { onBeforeUnmount, ref, watch } from 'vue';

import { t } from '@/locales';

import type { ServiceVncCredentials } from '../types';
import { createServiceConsoleApi } from './adminServiceApi';
import { resolveErrorMessage, VNC_CREDENTIAL_STORAGE_PREFIX } from './useConsoleCore';

export interface UseConsoleVncOptions {
  userId: number | string;
  serviceId: { value: number };
  actionLoading: { value: boolean };
  activeTab: { value: string };
}

const VNC_CREDENTIAL_TTL_MS = 10 * 60 * 1000;

export function useConsoleVnc(options: UseConsoleVncOptions) {
  const { userId, serviceId, actionLoading, activeTab } = options;

  const clientApi = createServiceConsoleApi(userId);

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
    cleanupStoredCredentials();
  }

  watch(() => serviceId.value, resetVnc, { flush: 'sync' });
  onBeforeUnmount(resetVnc);

  function cleanupStoredCredentials() {
    try {
      for (const key of storedCredentialKeys) window.sessionStorage?.removeItem(key);
    } catch {
      // sessionStorage 在受限环境中可能不可用。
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

    const storageKey = `${VNC_CREDENTIAL_STORAGE_PREFIX}${token}`;
    try {
      const storage = targetWindow?.sessionStorage;
      if (!storage) return;
      const now = Date.now();
      for (let index = storage.length - 1; index >= 0; index -= 1) {
        const key = storage.key(index);
        if (!key?.startsWith(VNC_CREDENTIAL_STORAGE_PREFIX)) continue;
        try {
          const savedAt = Number(JSON.parse(storage.getItem(key) || '{}')?.saved_at || 0);
          if (!Number.isFinite(savedAt) || now - savedAt >= VNC_CREDENTIAL_TTL_MS) storage.removeItem(key);
        } catch {
          storage.removeItem(key);
        }
      }
      storage.setItem(storageKey, JSON.stringify({ ...credentials, service_id: serviceId.value, saved_at: now }));
      if (targetWindow === window) storedCredentialKeys.add(storageKey);
    } catch {
      // sessionStorage can be unavailable in restricted or cross-origin windows.
    }
  }

  function resolveVncUrl(data: Awaited<ReturnType<typeof clientApi.serviceVnc>>['data']): {
    url: string;
    external: boolean;
  } {
    const url = String(data?.url || '').trim();
    if (!url) throw new Error(t('services.console.vncUrlMissing'));
    if (data?.launch_mode === 'external') {
      const safeExternalUrl = sanitizeHttpUrl(url);
      if (!safeExternalUrl) {
        throw new Error(t('services.console.vncUrlMissing'));
      }
      const parsed = new URL(safeExternalUrl);
      if (parsed.username || parsed.password) {
        throw new Error(t('services.console.vncUrlMissing'));
      }
      // 外部受签控制台链接直接安全打开，不拼装内部参数，也不在本地暂存 noVNC 凭据
      return { url: safeExternalUrl, external: true };
    }
    const decoratedUrl = decorateVncUrl(url);
    if (!decoratedUrl) throw new Error(t('services.console.vncUrlMissing'));
    return { url: decoratedUrl, external: false };
  }

  async function handleOpenVnc(mode: 'embed' | 'window' = 'embed') {
    if (opening) return;

    const popup = mode === 'window' ? window.open('about:blank', '_blank') : null;
    if (mode === 'window' && !popup) {
      MessagePlugin.warning(t('services.console.vncPopupBlocked'));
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
      const res = await clientApi.serviceVnc(requestedServiceId);
      if (request !== vncRequest || requestedServiceId !== serviceId.value) return;
      const { url, external } = resolveVncUrl(res.data);
      if (!external) storeVncCredentialsForUrl(url, res.data?.vnc_credentials, popup ?? window);
      externalVncUrl.value = external ? url : '';
      if (external) vncUrl.value = '';
      activeTab.value = 'vnc';
      if (mode === 'window' && popup) {
        popup.location.replace(url);
        MessagePlugin.success(t('services.console.vncWindowOpened'));
      } else if (!external) {
        vncUrl.value = url;
        MessagePlugin.success(t('services.console.vncLoaded'));
      }
    } catch (error: unknown) {
      popup?.close();
      if (request !== vncRequest) return;
      MessagePlugin.error(resolveErrorMessage(error, t('services.console.vncUrlFailed')));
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

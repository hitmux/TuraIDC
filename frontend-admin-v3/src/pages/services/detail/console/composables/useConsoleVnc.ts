import { sanitizeHttpUrl } from '@turaidc/shared/runtime';
import { MessagePlugin } from 'tdesign-vue-next';
import { ref } from 'vue';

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

export function useConsoleVnc(options: UseConsoleVncOptions) {
  const { userId, serviceId, actionLoading, activeTab } = options;

  const clientApi = createServiceConsoleApi(userId);

  const vncUrl = ref('');
  const externalVncUrl = ref('');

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

    try {
      targetWindow?.sessionStorage?.setItem?.(
        `${VNC_CREDENTIAL_STORAGE_PREFIX}${token}`,
        JSON.stringify({ ...credentials, service_id: serviceId.value, saved_at: Date.now() }),
      );
    } catch {
      // sessionStorage can be unavailable in restricted or cross-origin windows.
    }
  }

  async function requestVncUrl(targetWindow: Window | null = null): Promise<{ url: string; external: boolean }> {
    const res = await clientApi.serviceVnc(serviceId.value);
    const url = String(res.data?.url || '').trim();
    if (!url) throw new Error(t('services.console.vncUrlMissing'));
    if (res.data?.launch_mode === 'external') {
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
      MessagePlugin.warning(t('services.console.vncPopupBlocked'));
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
        MessagePlugin.success(t('services.console.vncWindowOpened'));
      } else if (!external) {
        vncUrl.value = url;
        MessagePlugin.success(t('services.console.vncLoaded'));
      }
    } catch (error: unknown) {
      if (popup) popup.close();
      MessagePlugin.error(resolveErrorMessage(error, t('services.console.vncUrlFailed')));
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

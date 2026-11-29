<template>
  <auth-shell
    :title="$t('auth.loginAsInProgress')"
    :nav-text="$t('clientAuth.loginAs.navText')"
    :nav-link-text="$t('auth.backToLogin')"
    nav-to="/client/login"
    :hero-title="$t('clientAuth.loginAs.heroTitle')"
    :hero-description="$t('clientAuth.loginAs.heroDescription')"
  >
    <div class="login-as-result" :class="`login-as-result--${status}`">
      <div class="login-as-result__icon">
        <check-circle-icon v-if="status === 'success'" />
        <error-circle-icon v-else-if="status === 'error'" />
        <loading-icon v-else />
      </div>
      <h3 class="login-as-result__title">{{ resultTitle }}</h3>
      <p class="login-as-result__desc">{{ resultSubtitle }}</p>
      <t-space>
        <t-button v-if="status === 'error'" theme="primary" @click="returnToAdminDetail">
          {{ $t('clientAuth.loginAs.retriggerFromAdmin') }}
        </t-button>
        <t-button v-if="status !== 'loading'" variant="outline" @click="router.push('/client/login')">
          {{ $t('auth.backToLogin') }}
        </t-button>
      </t-space>
    </div>
  </auth-shell>
</template>
<script setup lang="ts">
import { resolveSafeInternalPath } from '@turaidc/shared/runtime';
import { CheckCircleIcon, ErrorCircleIcon, LoadingIcon } from 'tdesign-icons-vue-next';
import { MessagePlugin } from 'tdesign-vue-next';
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';

import AuthShell from '@/components/auth/AuthShell.vue';
import { t } from '@/locales';
import { useUserStore } from '@/store';
import { toUserMessage } from '@/utils/userMessage';

interface RuntimeHandledError {
  __handled?: boolean;
  message?: string;
}

const route = useRoute();
const router = useRouter();
const userStore = useUserStore();
const status = ref<'loading' | 'success' | 'error'>('loading');
const errorReason = ref('');
const trustedAdminOrigins = resolveTrustedAdminOrigins();
const openerTargetOrigins = resolveOpenerTargetOrigins(trustedAdminOrigins);
const LOGIN_AS_READY_EVENT = 'turaidc:login-as-ready';
const LOGIN_AS_CODE_EVENT = 'turaidc:login-as-code';
const LOGIN_AS_MESSAGE_TIMEOUT_MS = 10000;
let messageTimer: number | null = null;

const redirectPath = computed(() => resolveSafeInternalPath(route.query.redirect, '/client/dashboard'));

const resultTitle = computed(() => {
  if (status.value === 'success') return t('clientAuth.loginAs.success');
  if (status.value === 'error') return t('clientAuth.loginAs.failed');
  return t('clientAuth.loginAs.processing');
});

const resultSubtitle = computed(() => {
  if (status.value === 'success') return t('clientAuth.loginAs.descriptionSuccess');
  if (status.value === 'error') return errorReason.value || t('clientAuth.loginAs.descriptionError');
  return t('clientAuth.loginAs.descriptionProcessing');
});

function parseOrigin(raw: unknown): string {
  const value = String(raw || '').trim();
  if (!value) return '';
  try {
    const parsed = new URL(value);
    if (parsed.protocol !== 'http:' && parsed.protocol !== 'https:') {
      return '';
    }
    return parsed.origin;
  } catch {
    return '';
  }
}

/**
 * 构建显式可信管理端来源白名单：仅允许当前同源与 VITE_ADMIN_SITE_URL 明确配置的管理端来源，
 * 绝不盲信任意 document.referrer，防止第三方页面借 window.opener 注入代登录凭证。
 */
function resolveTrustedAdminOrigins(): Set<string> {
  const origins = new Set<string>();
  if (typeof window !== 'undefined' && window.location?.origin) {
    origins.add(window.location.origin);
  }

  const configured = String(import.meta.env.VITE_ADMIN_SITE_URL || '').trim();
  if (configured) {
    for (const entry of configured.split(',')) {
      const origin = parseOrigin(entry);
      if (origin) {
        origins.add(origin);
      }
    }
  }

  return origins;
}

function resolveOpenerTargetOrigins(allowlist: Set<string>): string[] {
  const referrer = typeof document !== 'undefined' ? String(document.referrer || '').trim() : '';
  if (referrer) {
    const referrerOrigin = parseOrigin(referrer);
    if (!referrerOrigin || !allowlist.has(referrerOrigin)) {
      return [];
    }
    return [referrerOrigin];
  }

  // 部分环境会剥离 Referer；仅向白名单内的显式来源定向派发就绪信号，绝不使用 '*'
  return Array.from(allowlist);
}

function clearMessageTimer() {
  if (messageTimer !== null) {
    window.clearTimeout(messageTimer);
    messageTimer = null;
  }
}

async function runExchange(code: string) {
  if (!code) {
    status.value = 'error';
    errorReason.value = t('clientAuth.loginAs.credentialMissing');
    MessagePlugin.error(errorReason.value);
    return;
  }

  status.value = 'loading';
  errorReason.value = '';
  try {
    await userStore.exchangeLoginAsCode(code);
    status.value = 'success';
    MessagePlugin.success(t('clientAuth.loginAs.success'));
    await router.replace(redirectPath.value);
  } catch (error: unknown) {
    const runtimeError = error as RuntimeHandledError;
    status.value = 'error';
    errorReason.value = toUserMessage(runtimeError.message, t('clientAuth.loginAs.failed'));
    if (!runtimeError.__handled) {
      MessagePlugin.error(errorReason.value);
    }
  }
}

function handleMissingMessage(reason = t('clientAuth.loginAs.missingDefault')) {
  clearMessageTimer();
  status.value = 'error';
  errorReason.value = reason;
  MessagePlugin.error(reason);
}

function handleLoginAsMessage(event: MessageEvent) {
  if (!window.opener || event.source !== window.opener) {
    return;
  }

  if (!trustedAdminOrigins.has(event.origin) || !openerTargetOrigins.includes(event.origin)) {
    return;
  }

  if (event.data?.type !== LOGIN_AS_CODE_EVENT) {
    return;
  }

  const code = typeof event.data?.code === 'string' ? event.data.code.trim() : '';
  if (!code) {
    handleMissingMessage(t('clientAuth.loginAs.missingEmpty'));
    return;
  }

  clearMessageTimer();
  void runExchange(code);
}

function requestLoginAsCode() {
  if (!window.opener) {
    handleMissingMessage();
    return;
  }

  if (openerTargetOrigins.length === 0) {
    handleMissingMessage(t('clientAuth.loginAs.untrustedOrigin'));
    return;
  }

  status.value = 'loading';
  errorReason.value = '';
  clearMessageTimer();
  messageTimer = window.setTimeout(() => {
    handleMissingMessage(t('clientAuth.loginAs.missingTimeout'));
  }, LOGIN_AS_MESSAGE_TIMEOUT_MS);

  for (const origin of openerTargetOrigins) {
    try {
      window.opener.postMessage({ type: LOGIN_AS_READY_EVENT }, origin);
    } catch {
      // 忽略单个白名单来源的 postMessage 异常
    }
  }
}

/**
 * 管理端在首次握手结束后即移除监听并销毁一次性握手状态，原地重发就绪事件只会白等超时；
 * 引导管理员关闭本页并回到管理端用户详情页重新发起代登录。
 */
function returnToAdminDetail() {
  if (typeof window !== 'undefined' && window.opener && !window.opener.closed) {
    try {
      window.opener.focus();
    } catch {
      // 跨源窗口可能禁止 focus，忽略即可
    }
    window.close();
  }
  MessagePlugin.info(t('clientAuth.loginAs.retriggerHint'));
}

onMounted(() => {
  window.addEventListener('message', handleLoginAsMessage);
  requestLoginAsCode();
});

onBeforeUnmount(() => {
  clearMessageTimer();
  window.removeEventListener('message', handleLoginAsMessage);
});
</script>
<style lang="less" scoped>
.login-as-result {
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: var(--td-comp-margin-m);
  padding: var(--td-comp-paddingTB-xxl) var(--td-comp-paddingLR-l);
  text-align: center;
}

.login-as-result__icon {
  display: inline-flex;
  font-size: 3rem;
  line-height: 1;

  .login-as-result--success & {
    color: var(--td-success-color);
  }

  .login-as-result--error & {
    color: var(--td-error-color);
  }

  .login-as-result--loading & {
    color: var(--td-brand-color);
    animation: login-as-spin 1s linear infinite;
  }
}

.login-as-result__title {
  margin: 0;
  color: var(--td-text-color-primary);
  font: var(--td-font-title-large);
}

.login-as-result__desc {
  max-width: 22rem;
  margin: 0;
  color: var(--td-text-color-secondary);
  font: var(--td-font-body-medium);
}

@keyframes login-as-spin {
  to {
    transform: rotate(360deg);
  }
}
</style>

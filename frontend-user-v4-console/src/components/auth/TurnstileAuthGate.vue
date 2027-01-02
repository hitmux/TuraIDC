<template>
  <section class="turnstile-auth-gate" role="dialog" aria-modal="true" aria-labelledby="turnstile-gate-title">
    <div class="turnstile-auth-gate__card">
      <div class="turnstile-auth-gate__badge">Cloudflare Turnstile</div>
      <h2 id="turnstile-gate-title" class="turnstile-auth-gate__title">
        {{ $t('components.turnstileAuthGate.title') }}
      </h2>
      <p class="turnstile-auth-gate__desc">{{ $t('components.turnstileAuthGate.description') }}</p>

      <div class="turnstile-auth-gate__widget-wrap">
        <div v-if="loading && !errorMessage" class="turnstile-auth-gate__placeholder" aria-hidden="true">
          <t-loading size="small" :text="$t('components.turnstileAuthGate.loadingText')" />
        </div>
        <div ref="widgetContainer" class="turnstile-auth-gate__widget"></div>
      </div>

      <t-alert v-if="errorMessage" theme="error" :message="errorMessage" class="turnstile-auth-gate__alert" />

      <div class="turnstile-auth-gate__actions">
        <t-button variant="outline" :loading="loading || verifying" @click="reloadWidget">
          {{ $t('components.turnstileAuthGate.retry') }}
        </t-button>
        <t-button variant="text" theme="default" @click="handleLogout">
          {{ $t('components.turnstileAuthGate.logout') }}
        </t-button>
      </div>
    </div>
  </section>
</template>
<script setup lang="ts">
import { MessagePlugin } from 'tdesign-vue-next';
import { onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { useRouter } from 'vue-router';

import { clientAuthApi } from '@/api/auth';
import {
  loadTurnstileSdk,
  resetTurnstileGateState,
  syncTurnstileGateState,
  turnstileGateState,
} from '@/app/runtime/turnstileGate';
import { useUserStore } from '@/store';
import { toUserMessage } from '@/utils/userMessage';

const emit = defineEmits<{
  (event: 'verified'): void;
}>();

const router = useRouter();
const userStore = useUserStore();
const widgetContainer = ref<HTMLElement>();
const loading = ref(true);
const verifying = ref(false);
const errorMessage = ref('');
let widgetId: string | null = null;
let unmounted = false;
let renderSeq = 0;

function cleanupWidget() {
  if (widgetId !== null && typeof window !== 'undefined' && window.turnstile?.remove) {
    try {
      window.turnstile.remove(widgetId);
    } catch {
      // 忽略已移除组件抛出的异常
    }
  }
  widgetId = null;
}

async function submitToken(token: string) {
  if (verifying.value || !token) return;
  verifying.value = true;
  errorMessage.value = '';
  try {
    const res = await clientAuthApi.verifyTurnstileGate(token);
    syncTurnstileGateState(res.data);
    if (!turnstileGateState.required) {
      MessagePlugin.success('人机验证已通过');
      emit('verified');
      return;
    }
    errorMessage.value = '人机验证状态未更新，请重试';
    window.turnstile?.reset?.(widgetId ?? undefined);
  } catch (error: unknown) {
    const runtimeError = error as { message?: string } | null;
    errorMessage.value = toUserMessage(runtimeError?.message, '人机验证未通过，请重试');
    window.turnstile?.reset?.(widgetId ?? undefined);
  } finally {
    verifying.value = false;
  }
}

async function renderWidget() {
  const seq = ++renderSeq;
  cleanupWidget();
  errorMessage.value = '';
  loading.value = true;

  if (!turnstileGateState.siteKey) {
    try {
      const statusRes = await clientAuthApi.turnstileGateStatus();
      if (unmounted || seq !== renderSeq) return;
      syncTurnstileGateState(statusRes.data);
    } catch {
      // 交由下方空 siteKey 提示处理
    }
  }

  if (unmounted || seq !== renderSeq) return;
  if (!turnstileGateState.required) {
    loading.value = false;
    emit('verified');
    return;
  }

  if (!turnstileGateState.siteKey || !widgetContainer.value) {
    loading.value = false;
    errorMessage.value = 'Turnstile 站点密钥未配置，请联系管理员';
    return;
  }

  try {
    const turnstile = await loadTurnstileSdk(turnstileGateState.sdkTimeoutMs);
    if (unmounted || seq !== renderSeq || !widgetContainer.value) return;

    cleanupWidget();
    widgetId = turnstile.render(widgetContainer.value, {
      sitekey: turnstileGateState.siteKey,
      theme: turnstileGateState.theme,
      size: turnstileGateState.size,
      language: turnstileGateState.language,
      appearance: turnstileGateState.appearance,
      action: 'client_console',
      callback: (token: string) => {
        void submitToken(String(token || ''));
      },
      'error-callback': (code: unknown) => {
        errorMessage.value = code ? `人机验证失败（${String(code)}），请重试` : '人机验证失败，请重试';
        return true;
      },
      'expired-callback': () => {
        errorMessage.value = '验证已过期，请重新完成验证';
      },
      'timeout-callback': () => {
        errorMessage.value = '人机验证超时，请重试';
      },
    });
  } catch (error: unknown) {
    if (seq === renderSeq) {
      errorMessage.value = error instanceof Error ? error.message : '人机验证加载失败，请重试';
    }
  } finally {
    if (seq === renderSeq) {
      loading.value = false;
    }
  }
}

function reloadWidget() {
  void renderWidget();
}

async function handleLogout() {
  try {
    await userStore.logout();
  } catch {
    userStore.clearLocalSession();
  }
  resetTurnstileGateState();
  await router.replace('/client/login');
}

watch(
  () => turnstileGateState.siteKey,
  (nextKey, prevKey) => {
    if (nextKey && nextKey !== prevKey && turnstileGateState.required) {
      void renderWidget();
    }
  },
);

onMounted(() => {
  void renderWidget();
});

onBeforeUnmount(() => {
  unmounted = true;
  cleanupWidget();
});
</script>
<style scoped lang="less">
.turnstile-auth-gate {
  flex: 1;
  width: 100%;
  display: flex;
  align-items: center;
  justify-content: center;
  min-height: calc(100vh - 140px);
  padding: 24px 16px;
}

.turnstile-auth-gate__card {
  width: 100%;
  max-width: 460px;
  padding: 32px 28px;
  border-radius: var(--td-radius-extraLarge, 12px);
  background: var(--td-bg-color-container, #fff);
  border: 1px solid var(--td-component-stroke, #e7e7e7);
  box-shadow: var(--td-shadow-2, 0 8px 24px rgb(0 0 0 / 8%));
  text-align: center;
}

.turnstile-auth-gate__badge {
  display: inline-flex;
  align-items: center;
  padding: 4px 10px;
  margin-bottom: 14px;
  border-radius: 999px;
  background: var(--td-brand-color-light, rgb(0 82 217 / 10%));
  color: var(--td-brand-color, #0052d9);
  font-size: 12px;
  font-weight: 600;
}

.turnstile-auth-gate__title {
  margin: 0 0 8px;
  font-size: 18px;
  font-weight: 600;
  color: var(--td-text-color-primary);
}

.turnstile-auth-gate__desc {
  margin: 0 0 24px;
  font-size: 13px;
  line-height: 1.6;
  color: var(--td-text-color-secondary);
}

.turnstile-auth-gate__widget-wrap {
  min-height: 72px;
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  margin-bottom: 18px;
}

.turnstile-auth-gate__placeholder {
  min-height: 65px;
  display: flex;
  align-items: center;
  justify-content: center;
}

.turnstile-auth-gate__widget {
  display: flex;
  justify-content: center;
  width: 100%;
}

.turnstile-auth-gate__alert {
  margin-bottom: 16px;
  text-align: left;
}

.turnstile-auth-gate__actions {
  display: flex;
  justify-content: center;
  gap: 12px;
}
</style>

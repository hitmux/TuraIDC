<template>
  <t-card :bordered="false" :title="$t('user.security.title')" class="account-security-card">
    <div class="security-section">
      <div class="security-section__head">
        <div>
          <div class="security-section__name">{{ $t('twoFactor.entry') }}</div>
          <p class="security-section__desc">{{ $t('user.security.twoFactorDesc') }}</p>
        </div>
        <t-tag :theme="twoFactorEnabled ? 'success' : 'default'" variant="light">
          {{ twoFactorEnabled ? $t('user.security.enabled') : $t('user.security.disabled') }}
        </t-tag>
      </div>
      <div class="security-section__actions">
        <t-button variant="outline" :loading="twoFactorLoading" @click="twoFactorVisible = true">
          {{ twoFactorEnabled ? $t('user.security.manageTwoFactor') : $t('twoFactor.startSetup') }}
        </t-button>
      </div>
    </div>

    <t-divider dashed />

    <div class="security-section">
      <div class="security-section__head">
        <div>
          <div class="security-section__name">{{ $t('user.security.passkeyTitle') }}</div>
          <p class="security-section__desc">{{ $t('user.security.passkeyDesc') }}</p>
        </div>
        <t-button theme="primary" :loading="registering" :disabled="!supported" @click="openAddPasskeyDialog">
          {{ $t('user.security.addPasskey') }}
        </t-button>
      </div>

      <t-alert v-if="!supported" theme="warning" :message="$t('user.security.unsupported')" />
      <t-alert v-else-if="!platformAvailable" theme="info" :message="$t('user.security.securityKeyHint')" />

      <t-loading :loading="listLoading" size="small">
        <div v-if="passkeys.length" class="passkey-list">
          <div v-for="item in passkeys" :key="item.id" class="passkey-item">
            <div class="passkey-item__info">
              <div class="passkey-item__label">{{ item.label || $t('user.security.passkeyUnnamed') }}</div>
              <div class="passkey-item__meta">
                {{ $t('user.security.createdAt') }} {{ formatTime(item.created_at) }}
                <template v-if="item.last_used_at">
                  · {{ $t('user.security.lastUsedAt') }} {{ formatTime(item.last_used_at) }}
                </template>
              </div>
            </div>
            <t-button
              variant="text"
              theme="danger"
              size="small"
              :loading="deletingId === item.id"
              @click="openDeletePasskeyDialog(item)"
            >
              {{ $t('user.security.delete') }}
            </t-button>
          </div>
        </div>
        <div v-else class="passkey-empty">{{ $t('user.security.passkeyEmpty') }}</div>
      </t-loading>
    </div>

    <two-factor-dialog v-model:visible="twoFactorVisible" @closed="loadTwoFactorStatus" />

    <!-- Passkey 添加/删除二次验证弹窗：密码必填，已开 2FA 时同时校验验证码或恢复码 -->
    <t-dialog
      v-model:visible="stepUpVisible"
      :header="stepUpAction === 'delete' ? $t('user.security.stepUpDeleteTitle') : $t('user.security.stepUpAddTitle')"
      width="min(460px, calc(100vw - 2rem))"
      :confirm-btn="{
        content: $t('user.security.stepUpConfirm'),
        theme: stepUpAction === 'delete' ? 'danger' : 'primary',
        loading: stepUpSubmitting,
      }"
      :close-on-overlay-click="false"
      @confirm="submitPasskeyStepUp"
      @closed="resetStepUpDialog"
    >
      <p class="passkey-stepup-hint">
        {{ stepUpAction === 'delete' ? $t('user.security.deleteConfirm') : $t('user.security.stepUpAddHint') }}
      </p>
      <step-up-fields v-if="twoFactorEnabled" v-model="passkeyStepUp" :show-toggle="true" />
      <t-form-item v-else :label="t('twoFactor.passwordLabel')">
        <t-input
          v-model="passkeyStepUp.password"
          type="password"
          autocomplete="current-password"
          :placeholder="t('twoFactor.passwordPlaceholder')"
          @enter="submitPasskeyStepUp"
        />
      </t-form-item>
    </t-dialog>
  </t-card>
</template>
<script setup lang="ts">
import { MessagePlugin } from 'tdesign-vue-next';
import { onMounted, ref } from 'vue';

import type { AdminPasskeyCredential, AdminTwoFactorStepUpPayload, TwoFactorStepUpValue } from '@/api/auth';
import { adminPasskeyApi, adminTwoFactorApi } from '@/api/auth';
import TwoFactorDialog from '@/components/auth/TwoFactorDialog.vue';
import StepUpFields from '@/components/auth/TwoFactorStepUpFields.vue';
import { t } from '@/locales';
import { errorMessage } from '@/utils/userMessage';
import {
  bufferToBase64Url,
  hasPlatformAuthenticator,
  isWebAuthnCancelError,
  isWebAuthnSupported,
  prepareCreationOptions,
} from '@/utils/webauthn';

interface RegisterOptionsResponse {
  publicKey: Parameters<typeof prepareCreationOptions>[0];
  challenge_token: string;
}

interface ListResponse {
  items: AdminPasskeyCredential[];
}

const twoFactorVisible = ref(false);
const twoFactorEnabled = ref(false);
const twoFactorLoading = ref(false);
const passkeys = ref<AdminPasskeyCredential[]>([]);
const listLoading = ref(false);
const registering = ref(false);
const deletingId = ref<number | null>(null);
const supported = isWebAuthnSupported();
const platformAvailable = ref(false);

const stepUpVisible = ref(false);
const stepUpAction = ref<'add' | 'delete'>('add');
const stepUpSubmitting = ref(false);
const pendingDeleteItem = ref<AdminPasskeyCredential | null>(null);
const createEmptyStepUp = (): TwoFactorStepUpValue => ({
  password: '',
  code: '',
  recoveryCode: '',
  useRecoveryCode: false,
});
const passkeyStepUp = ref<TwoFactorStepUpValue>(createEmptyStepUp());

function formatTime(value: string | null): string {
  if (!value) return '-';
  const date = new Date(value);
  return Number.isNaN(date.getTime()) ? value : date.toLocaleString();
}

function resetStepUpDialog() {
  passkeyStepUp.value = createEmptyStepUp();
  pendingDeleteItem.value = null;
  stepUpSubmitting.value = false;
}

function openAddPasskeyDialog() {
  if (!supported) return;
  resetStepUpDialog();
  stepUpAction.value = 'add';
  stepUpVisible.value = true;
}

function openDeletePasskeyDialog(item: AdminPasskeyCredential) {
  resetStepUpDialog();
  stepUpAction.value = 'delete';
  pendingDeleteItem.value = item;
  stepUpVisible.value = true;
}

function buildStepUpPayload(): AdminTwoFactorStepUpPayload | null {
  const rawPassword = passkeyStepUp.value.password;
  if (!rawPassword) {
    MessagePlugin.warning(t('twoFactor.passwordRequired'));
    return null;
  }

  if (!twoFactorEnabled.value) {
    return { password: rawPassword };
  }

  if (passkeyStepUp.value.useRecoveryCode) {
    const recoveryCode = passkeyStepUp.value.recoveryCode.trim();
    if (!recoveryCode) {
      MessagePlugin.warning(t('twoFactor.recoveryRequired'));
      return null;
    }
    return { password: rawPassword, recovery_code: recoveryCode };
  }

  const code = passkeyStepUp.value.code.trim();
  if (!/^\d{6}$/.test(code)) {
    MessagePlugin.warning(t('twoFactor.codeRequired'));
    return null;
  }

  return { password: rawPassword, code };
}

async function submitPasskeyStepUp() {
  if (stepUpSubmitting.value) return;
  const payload = buildStepUpPayload();
  if (!payload) return;

  if (stepUpAction.value === 'delete') {
    const target = pendingDeleteItem.value;
    if (!target) return;
    await executeDeletePasskey(target, payload);
    return;
  }

  await executeAddPasskey(payload);
}

async function loadTwoFactorStatus() {
  twoFactorLoading.value = true;
  try {
    const status = (await adminTwoFactorApi.status()) as { enabled?: boolean };
    twoFactorEnabled.value = status.enabled === true;
  } catch {
    twoFactorEnabled.value = false;
  } finally {
    twoFactorLoading.value = false;
  }
}

async function loadPasskeys() {
  listLoading.value = true;
  try {
    const response = (await adminPasskeyApi.list()) as ListResponse;
    passkeys.value = Array.isArray(response?.items) ? response.items : [];
  } catch (error) {
    MessagePlugin.error(errorMessage(error, t('user.security.loadFailed')));
  } finally {
    listLoading.value = false;
  }
}

async function executeAddPasskey(stepUpPayload: AdminTwoFactorStepUpPayload) {
  if (!supported) return;

  stepUpSubmitting.value = true;
  registering.value = true;
  try {
    const options = (await adminPasskeyApi.registerOptions(stepUpPayload)) as RegisterOptionsResponse;
    stepUpVisible.value = false;
    resetStepUpDialog();

    const credential = (await navigator.credentials.create({
      publicKey: prepareCreationOptions(options.publicKey),
    })) as PublicKeyCredential | null;

    if (!credential) {
      MessagePlugin.warning(t('user.security.cancelled'));
      return;
    }

    const response = credential.response as AuthenticatorAttestationResponse;
    const transports = typeof response.getTransports === 'function' ? response.getTransports() : [];

    await adminPasskeyApi.register({
      challenge_token: options.challenge_token,
      client_data_json: bufferToBase64Url(response.clientDataJSON),
      attestation_object: bufferToBase64Url(response.attestationObject),
      transports,
    });

    MessagePlugin.success(t('user.security.addSuccess'));
    await loadPasskeys();
  } catch (error) {
    if (isWebAuthnCancelError(error)) {
      MessagePlugin.info(t('user.security.cancelled'));
      return;
    }
    MessagePlugin.error(errorMessage(error, t('user.security.addFailed')));
  } finally {
    stepUpSubmitting.value = false;
    registering.value = false;
  }
}

async function executeDeletePasskey(item: AdminPasskeyCredential, stepUpPayload: AdminTwoFactorStepUpPayload) {
  stepUpSubmitting.value = true;
  deletingId.value = item.id;
  try {
    await adminPasskeyApi.remove(item.id, stepUpPayload);
    stepUpVisible.value = false;
    resetStepUpDialog();
    MessagePlugin.success(t('user.security.deleteSuccess'));
    await loadPasskeys();
  } catch (error) {
    MessagePlugin.error(errorMessage(error, t('user.security.deleteFailed')));
  } finally {
    stepUpSubmitting.value = false;
    deletingId.value = null;
  }
}

onMounted(() => {
  void loadTwoFactorStatus();
  void loadPasskeys();
  if (supported) {
    void hasPlatformAuthenticator().then((available) => {
      platformAvailable.value = available;
    });
  }
});
</script>
<style scoped lang="less">
.account-security-card {
  margin-top: 16px;
}

.passkey-stepup-hint {
  margin: 0 0 16px;
  font-size: 13px;
  line-height: 1.6;
  color: var(--td-text-color-secondary);
}

.security-section__head {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: 16px;
}

.security-section__name {
  font-size: 15px;
  font-weight: 600;
  color: var(--td-text-color-primary);
}

.security-section__desc {
  margin: 6px 0 0;
  font-size: 13px;
  color: var(--td-text-color-secondary);
  line-height: 1.6;
}

.security-section__actions {
  margin-top: 12px;
}

.passkey-list {
  margin-top: 14px;
  border: 1px solid var(--td-component-border);
  border-radius: 8px;
  overflow: hidden;
}

.passkey-item {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  padding: 12px 16px;

  & + & {
    border-top: 1px solid var(--td-component-border);
  }
}

.passkey-item__label {
  font-size: 14px;
  color: var(--td-text-color-primary);
}

.passkey-item__meta {
  margin-top: 4px;
  font-size: 12px;
  color: var(--td-text-color-secondary);
}

.passkey-empty {
  margin-top: 14px;
  padding: 20px;
  text-align: center;
  font-size: 13px;
  color: var(--td-text-color-secondary);
  border: 1px dashed var(--td-component-border);
  border-radius: 8px;
}
</style>

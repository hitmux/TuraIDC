<template>
  <t-dialog
    v-model:visible="visible"
    :header="t('profile.passkeyName')"
    width="min(34rem, calc(100vw - 2rem))"
    :footer="false"
    @closed="resetState"
  >
    <p class="passkey-dialog__intro">{{ t('profile.passkeyDialogIntro') }}</p>

    <t-alert v-if="!supported" theme="warning" :message="t('profile.passkeyUnsupported')" />
    <t-alert v-else-if="!platformAvailable" theme="info" :message="t('profile.passkeySecurityKeyHint')" />

    <t-loading :loading="loading" size="small">
      <div v-if="items.length" class="passkey-dialog__list">
        <div v-for="item in items" :key="item.id" class="passkey-dialog__item">
          <div class="passkey-dialog__info">
            <div class="passkey-dialog__label">{{ item.label || t('profile.passkeyUnnamed') }}</div>
            <div class="passkey-dialog__meta">
              {{ t('profile.passkeyCreatedAt') }} {{ formatTime(item.created_at) }}
              <template v-if="item.last_used_at">
                · {{ t('profile.passkeyLastUsedAt') }} {{ formatTime(item.last_used_at) }}
              </template>
            </div>
          </div>
          <t-button
            variant="text"
            theme="danger"
            size="small"
            :loading="deletingId === item.id"
            @click="openDeleteStepUp(item)"
          >
            {{ t('profile.passkeyDelete') }}
          </t-button>
        </div>
      </div>
      <div v-else class="passkey-dialog__empty">{{ t('profile.passkeyEmpty') }}</div>
    </t-loading>

    <div class="passkey-dialog__actions">
      <t-button theme="primary" :loading="registering" :disabled="!supported" @click="openAddStepUp">
        {{ t('profile.passkeyAdd') }}
      </t-button>
      <t-button variant="outline" @click="visible = false">{{ t('common.cancel') }}</t-button>
    </div>
  </t-dialog>

  <!-- Step-Up 二次安全验证弹窗：作为独立顶层弹窗挂载，避免嵌套在列表弹窗内导致层级与语义冲突 -->
  <t-dialog
    v-model:visible="stepUpVisible"
    :header="stepUpAction === 'delete' ? t('profile.passkeyStepUpDeleteTitle') : t('profile.passkeyStepUpAddTitle')"
    width="min(30rem, calc(100vw - 2rem))"
    :confirm-btn="{
      content: t('profile.passkeyStepUpConfirm'),
      theme: stepUpAction === 'delete' ? 'danger' : 'primary',
      loading: stepUpSubmitting,
    }"
    :close-on-overlay-click="false"
    @confirm="submitStepUp"
    @closed="resetStepUpState"
  >
    <p class="passkey-stepup__hint">
      {{ stepUpAction === 'delete' ? t('profile.passkeyDeleteConfirm') : t('profile.passkeyStepUpAddHint') }}
    </p>

    <div v-if="availableMethods.length > 1" class="passkey-stepup__methods">
      <t-radio-group v-model="stepUpMethod" variant="default-filled" size="small">
        <t-radio-button v-for="option in availableMethods" :key="option.value" :value="option.value">
          {{ option.label }}
        </t-radio-button>
      </t-radio-group>
    </div>

    <t-form label-align="top">
      <template v-if="stepUpMethod === 'password'">
        <t-form-item :label="t('twoFactor.passwordLabel')">
          <t-input
            v-model="stepUpForm.password"
            type="password"
            autocomplete="current-password"
            :placeholder="t('twoFactor.passwordPlaceholder')"
            @enter="submitStepUp"
          />
        </t-form-item>
      </template>

      <template v-else-if="stepUpMethod === 'passkey'">
        <t-alert theme="info" :message="t('profile.passkeyStepUpExistingHint')" />
      </template>

      <template v-else-if="stepUpMethod === 'email'">
        <t-form-item :label="t('profile.passkeyStepUpEmailCodeLabel')">
          <div class="passkey-stepup__code-row">
            <t-input
              v-model="stepUpForm.emailCode"
              maxlength="6"
              :placeholder="t('profile.codeRequired')"
              @enter="submitStepUp"
            />
            <t-button variant="outline" :disabled="emailCountdown > 0 || sendingCode" @click="sendEmailStepUpCode">
              {{ emailCountdown > 0 ? `${emailCountdown}s` : t('clientAuth.register.sendCode') }}
            </t-button>
          </div>
        </t-form-item>
      </template>

      <template v-else-if="stepUpMethod === 'phone'">
        <t-form-item :label="t('profile.passkeyStepUpPhoneCodeLabel')">
          <div class="passkey-stepup__code-row">
            <t-input
              v-model="stepUpForm.phoneCode"
              maxlength="6"
              :placeholder="t('profile.codeRequired')"
              @enter="submitStepUp"
            />
            <t-button variant="outline" :disabled="phoneCountdown > 0 || sendingCode" @click="sendPhoneStepUpCode">
              {{ phoneCountdown > 0 ? `${phoneCountdown}s` : t('clientAuth.register.sendCode') }}
            </t-button>
          </div>
        </t-form-item>
      </template>

      <template v-if="needsTwoFactorInput">
        <t-form-item v-if="!stepUpForm.useRecoveryCode" :label="t('profile.twoFactorCodeLabel')">
          <t-input
            v-model="stepUpForm.code"
            maxlength="6"
            :placeholder="t('twoFactor.codePlaceholder')"
            @enter="submitStepUp"
          />
        </t-form-item>
        <t-form-item v-else :label="t('twoFactor.recoveryLabel')">
          <t-input
            v-model="stepUpForm.recoveryCode"
            :placeholder="t('twoFactor.recoveryPlaceholder')"
            @enter="submitStepUp"
          />
        </t-form-item>
        <t-button variant="text" theme="primary" size="small" @click="toggleRecoveryMode">
          {{ stepUpForm.useRecoveryCode ? t('twoFactor.useCode') : t('twoFactor.useRecovery') }}
        </t-button>
      </template>
    </t-form>
  </t-dialog>
</template>
<script setup lang="ts">
import { MessagePlugin } from 'tdesign-vue-next';
import { computed, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue';

import type { ClientPasskeyCredential, ClientPasskeyStepUpPayload } from '@/api/auth';
import { clientAuthApi, clientPasskeyApi, clientTwoFactorApi } from '@/api/auth';
import { useGeeTestCaptcha } from '@/composables/useGeeTestCaptcha';
import { profileForm } from '@/domains/account/profileState';
import { t } from '@/locales';
import { useUserStore } from '@/store';
import type { ClientUserInfo } from '@/types/client';
import { isHandledRequestError, reportRequestError } from '@/utils/error';
import {
  bufferToBase64Url,
  classifyWebAuthnFailure,
  hasPlatformAuthenticator,
  isWebAuthnSupported,
  prepareCreationOptions,
  prepareRequestOptions,
} from '@/utils/webauthn';

type StepUpMethod = 'password' | 'passkey' | 'email' | 'phone' | 'totp';

const props = defineProps<{ visible: boolean }>();
const emit = defineEmits<{ (event: 'update:visible', value: boolean): void; (event: 'changed'): void }>();

const userStore = useUserStore();
const { runWithCaptcha } = useGeeTestCaptcha({
  onPrompt: () => MessagePlugin.warning(t('profile.captchaRequired')),
});

const visible = computed({
  get: () => props.visible,
  set: (value: boolean) => emit('update:visible', value),
});

const items = ref<ClientPasskeyCredential[]>([]);
const loading = ref(false);
const registering = ref(false);
const deletingId = ref<number | null>(null);
const supported = isWebAuthnSupported();
const platformAvailable = ref(false);
const twoFactorEnabled = ref(false);

const stepUpVisible = ref(false);
const stepUpAction = ref<'add' | 'delete'>('add');
const stepUpSubmitting = ref(false);
const sendingCode = ref(false);
const pendingDeleteItem = ref<ClientPasskeyCredential | null>(null);
const stepUpMethod = ref<StepUpMethod>('password');
const stepUpForm = reactive({
  password: '',
  emailCode: '',
  phoneCode: '',
  code: '',
  recoveryCode: '',
  useRecoveryCode: false,
});

const emailCountdown = ref(0);
const phoneCountdown = ref(0);
let emailTimer: ReturnType<typeof setInterval> | null = null;
let phoneTimer: ReturnType<typeof setInterval> | null = null;

const userInfo = computed(() => (userStore.info as ClientUserInfo | null) ?? null);
const hasAvailablePassword = computed(() => userInfo.value?.has_password !== false);
const boundEmail = computed(() => String(profileForm.email || userInfo.value?.email || '').trim());
const boundPhone = computed(() => String(profileForm.phone || userInfo.value?.phone || '').trim());

const availableMethods = computed<Array<{ value: StepUpMethod; label: string }>>(() => {
  const methods: Array<{ value: StepUpMethod; label: string }> = [];
  if (hasAvailablePassword.value) {
    methods.push({ value: 'password', label: t('profile.passkeyStepUpMethodPassword') });
  }
  if (items.value.length > 0 && supported) {
    methods.push({ value: 'passkey', label: t('profile.passkeyStepUpMethodPasskey') });
  }
  if (boundEmail.value) {
    methods.push({ value: 'email', label: t('profile.passkeyStepUpMethodEmail') });
  }
  if (boundPhone.value) {
    methods.push({ value: 'phone', label: t('profile.passkeyStepUpMethodPhone') });
  }
  if (twoFactorEnabled.value && !hasAvailablePassword.value) {
    methods.push({ value: 'totp', label: t('profile.passkeyStepUpMethodTotp') });
  }
  if (methods.length === 0) {
    methods.push({ value: 'password', label: t('profile.passkeyStepUpMethodPassword') });
  }
  return methods;
});

const needsTwoFactorInput = computed(() => {
  if (stepUpMethod.value === 'totp') return true;
  if (stepUpMethod.value === 'passkey') return false;
  return twoFactorEnabled.value;
});

function formatTime(value: string | null): string {
  if (!value) return '-';
  const date = new Date(value);
  return Number.isNaN(date.getTime()) ? value : date.toLocaleString();
}

function clearTimers() {
  if (emailTimer) {
    clearInterval(emailTimer);
    emailTimer = null;
  }
  if (phoneTimer) {
    clearInterval(phoneTimer);
    phoneTimer = null;
  }
}

function resetStepUpState() {
  stepUpForm.password = '';
  stepUpForm.emailCode = '';
  stepUpForm.phoneCode = '';
  stepUpForm.code = '';
  stepUpForm.recoveryCode = '';
  stepUpForm.useRecoveryCode = false;
  pendingDeleteItem.value = null;
  stepUpSubmitting.value = false;
}

function resolveDefaultStepUpMethod(): StepUpMethod {
  return availableMethods.value[0]?.value ?? 'password';
}

function openAddStepUp() {
  if (!supported) return;
  resetStepUpState();
  stepUpAction.value = 'add';
  stepUpMethod.value = resolveDefaultStepUpMethod();
  stepUpVisible.value = true;
}

function openDeleteStepUp(item: ClientPasskeyCredential) {
  resetStepUpState();
  stepUpAction.value = 'delete';
  pendingDeleteItem.value = item;
  stepUpMethod.value = resolveDefaultStepUpMethod();
  stepUpVisible.value = true;
}

function toggleRecoveryMode() {
  stepUpForm.useRecoveryCode = !stepUpForm.useRecoveryCode;
  stepUpForm.code = '';
  stepUpForm.recoveryCode = '';
}

async function sendEmailStepUpCode() {
  if (!boundEmail.value || emailCountdown.value > 0 || sendingCode.value) return;
  sendingCode.value = true;
  try {
    await runWithCaptcha(async (captcha: unknown) => {
      await clientAuthApi.sendEmailCode({ email: boundEmail.value, purpose: 'passkey_step_up', captcha });
    });
    MessagePlugin.success(t('profile.codeSent'));
    emailCountdown.value = 60;
    if (emailTimer) clearInterval(emailTimer);
    emailTimer = setInterval(() => {
      emailCountdown.value -= 1;
      if (emailCountdown.value <= 0 && emailTimer) {
        clearInterval(emailTimer);
        emailTimer = null;
        emailCountdown.value = 0;
      }
    }, 1000);
  } catch (error) {
    reportRequestError(error, t('profile.codeSendFailed'));
  } finally {
    sendingCode.value = false;
  }
}

async function sendPhoneStepUpCode() {
  if (!boundPhone.value || phoneCountdown.value > 0 || sendingCode.value) return;
  sendingCode.value = true;
  try {
    await runWithCaptcha(async (captcha: unknown) => {
      await clientAuthApi.sendPhoneCode({ phone: boundPhone.value, purpose: 'passkey_step_up', captcha });
    });
    MessagePlugin.success(t('profile.codeSent'));
    phoneCountdown.value = 60;
    if (phoneTimer) clearInterval(phoneTimer);
    phoneTimer = setInterval(() => {
      phoneCountdown.value -= 1;
      if (phoneCountdown.value <= 0 && phoneTimer) {
        clearInterval(phoneTimer);
        phoneTimer = null;
        phoneCountdown.value = 0;
      }
    }, 1000);
  } catch (error) {
    reportRequestError(error, t('profile.codeSendFailed'));
  } finally {
    sendingCode.value = false;
  }
}

function appendTwoFactorFields(payload: ClientPasskeyStepUpPayload): boolean {
  if (!needsTwoFactorInput.value) return true;
  if (stepUpForm.useRecoveryCode) {
    const recoveryCode = stepUpForm.recoveryCode.trim();
    if (!recoveryCode) {
      MessagePlugin.warning(t('twoFactor.recoveryRequired'));
      return false;
    }
    payload.recovery_code = recoveryCode;
    return true;
  }
  const code = stepUpForm.code.trim();
  if (!/^\d{6}$/.test(code)) {
    MessagePlugin.warning(t('twoFactor.codeRequired'));
    return false;
  }
  payload.code = code;
  return true;
}

async function collectStepUpPayload(): Promise<ClientPasskeyStepUpPayload | null> {
  if (stepUpMethod.value === 'passkey') {
    const response = await clientPasskeyApi.stepUpOptions();
    const challenge = response?.data;
    if (!challenge?.publicKey) {
      MessagePlugin.error(t('profile.passkeyStepUpFailed'));
      return null;
    }

    const assertion = (await navigator.credentials.get({
      publicKey: prepareRequestOptions(challenge.publicKey as never),
    })) as PublicKeyCredential | null;

    if (!assertion) {
      MessagePlugin.warning(t('profile.passkeyError.cancelled'));
      return null;
    }

    const authResponse = assertion.response as AuthenticatorAssertionResponse;
    return {
      passkey_assertion: {
        challenge_token: challenge.challenge_token,
        credential_id: assertion.id || bufferToBase64Url(assertion.rawId),
        client_data_json: bufferToBase64Url(authResponse.clientDataJSON),
        authenticator_data: bufferToBase64Url(authResponse.authenticatorData),
        signature: bufferToBase64Url(authResponse.signature),
      },
    };
  }

  const payload: ClientPasskeyStepUpPayload = {};

  if (stepUpMethod.value === 'password') {
    if (!stepUpForm.password) {
      MessagePlugin.warning(t('twoFactor.passwordRequired'));
      return null;
    }
    payload.password = stepUpForm.password;
  } else if (stepUpMethod.value === 'email') {
    const emailCode = stepUpForm.emailCode.trim();
    if (!/^\d{6}$/.test(emailCode)) {
      MessagePlugin.warning(t('profile.codeRequired'));
      return null;
    }
    payload.email_code = emailCode;
  } else if (stepUpMethod.value === 'phone') {
    const phoneCode = stepUpForm.phoneCode.trim();
    if (!/^\d{6}$/.test(phoneCode)) {
      MessagePlugin.warning(t('profile.codeRequired'));
      return null;
    }
    payload.phone_code = phoneCode;
  }

  if (!appendTwoFactorFields(payload)) {
    return null;
  }

  return payload;
}

async function submitStepUp() {
  if (stepUpSubmitting.value) return;

  stepUpSubmitting.value = true;
  try {
    const stepUpPayload = await collectStepUpPayload();
    if (!stepUpPayload) return;

    if (stepUpAction.value === 'delete') {
      const target = pendingDeleteItem.value;
      if (!target) return;
      await executeRemove(target.id, stepUpPayload);
      return;
    }

    await executeAdd(stepUpPayload);
  } catch (error: unknown) {
    handlePasskeyError(
      error,
      stepUpAction.value === 'delete' ? t('profile.passkeyDeleteFailed') : t('profile.passkeyAddFailed'),
    );
  } finally {
    stepUpSubmitting.value = false;
  }
}

function handlePasskeyError(error: unknown, fallbackMessage: string) {
  const isServerError =
    isHandledRequestError(error) || (typeof error === 'object' && error !== null && 'response' in error);
  if (isServerError) {
    reportRequestError(error, fallbackMessage);
    return;
  }

  const failure = classifyWebAuthnFailure(error);
  if (failure === 'unknown') {
    reportRequestError(error, fallbackMessage);
  } else {
    MessagePlugin.error(t(`profile.passkeyError.${failure}`));
  }
}

async function loadTwoFactorStatus() {
  try {
    const response = await clientTwoFactorApi.status();
    twoFactorEnabled.value = response?.data?.enabled === true;
  } catch {
    twoFactorEnabled.value = Boolean(userInfo.value?.two_factor_enabled);
  }
}

async function load() {
  loading.value = true;
  try {
    const response = await clientPasskeyApi.list();
    items.value = Array.isArray(response?.data?.items) ? response.data.items : [];
  } catch (error) {
    reportRequestError(error, t('profile.passkeyLoadFailed'));
  } finally {
    loading.value = false;
  }
}

async function executeAdd(stepUpPayload: ClientPasskeyStepUpPayload) {
  if (!supported) return;

  registering.value = true;
  try {
    const response = await clientPasskeyApi.registerOptions(stepUpPayload);
    const challenge = response?.data;
    if (!challenge?.publicKey) {
      MessagePlugin.error(t('profile.passkeyAddFailed'));
      return;
    }

    stepUpVisible.value = false;
    resetStepUpState();

    const credential = (await navigator.credentials.create({
      publicKey: prepareCreationOptions(challenge.publicKey as never),
    })) as PublicKeyCredential | null;

    if (!credential) {
      MessagePlugin.warning(t('profile.passkeyCancelled'));
      return;
    }

    const attestation = credential.response as AuthenticatorAttestationResponse;
    const transports = typeof attestation.getTransports === 'function' ? attestation.getTransports() : [];

    await clientPasskeyApi.register({
      challenge_token: challenge.challenge_token,
      client_data_json: bufferToBase64Url(attestation.clientDataJSON),
      attestation_object: bufferToBase64Url(attestation.attestationObject),
      transports,
    });

    MessagePlugin.success(t('profile.passkeyAddSuccess'));
    await load();
    emit('changed');
  } finally {
    registering.value = false;
  }
}

async function executeRemove(id: number, stepUpPayload: ClientPasskeyStepUpPayload) {
  deletingId.value = id;
  try {
    await clientPasskeyApi.remove(id, stepUpPayload);
    stepUpVisible.value = false;
    resetStepUpState();
    MessagePlugin.success(t('profile.passkeyDeleteSuccess'));
    await load();
    emit('changed');
  } finally {
    deletingId.value = null;
  }
}

function resetState() {
  items.value = [];
  stepUpVisible.value = false;
  resetStepUpState();
  clearTimers();
  emailCountdown.value = 0;
  phoneCountdown.value = 0;
}

watch(
  visible,
  (open) => {
    if (open) {
      void load();
      void loadTwoFactorStatus();
    }
  },
  { immediate: true },
);

onMounted(() => {
  if (supported) {
    void hasPlatformAuthenticator().then((available) => {
      platformAvailable.value = available;
    });
  }
});

onBeforeUnmount(() => {
  clearTimers();
});
</script>
<style scoped lang="less">
.passkey-dialog__intro {
  margin: 0 0 0.75rem;
  font-size: 0.8125rem;
  line-height: 1.7;
  color: var(--td-text-color-secondary);
}

.passkey-dialog__list {
  margin-top: 0.75rem;
  border: 1px solid var(--td-component-stroke);
  border-radius: 0.5rem;
  overflow: hidden;
}

.passkey-dialog__item {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 0.75rem;
  padding: 0.75rem 1rem;

  & + & {
    border-top: 1px solid var(--td-component-stroke);
  }
}

.passkey-dialog__label {
  font-size: 0.875rem;
  color: var(--td-text-color-primary);
}

.passkey-dialog__meta {
  margin-top: 0.25rem;
  font-size: 0.75rem;
  color: var(--td-text-color-secondary);
}

.passkey-dialog__empty {
  margin-top: 0.75rem;
  padding: 1.25rem;
  border: 1px dashed var(--td-component-stroke);
  border-radius: 0.5rem;
  text-align: center;
  font-size: 0.8125rem;
  color: var(--td-text-color-secondary);
}

.passkey-dialog__actions {
  display: flex;
  justify-content: flex-end;
  gap: 0.5rem;
  margin-top: 1rem;
}

.passkey-stepup__hint {
  margin: 0 0 0.75rem;
  font-size: 0.8125rem;
  line-height: 1.6;
  color: var(--td-text-color-secondary);
}

.passkey-stepup__methods {
  margin-bottom: 0.875rem;
}

.passkey-stepup__code-row {
  display: flex;
  align-items: center;
  gap: 0.5rem;
  width: 100%;
}
</style>

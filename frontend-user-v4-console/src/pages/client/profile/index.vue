<template>
  <section class="profile-page">
    <header class="client-page-heading">
      <h1>{{ pageTitle }}</h1>
    </header>

    <main class="profile-main">
      <t-card v-if="activeTab === 'profile'" class="profile-card" :bordered="false">
        <template #actions
          ><t-tag variant="light">{{ $t('profile.basicInfo') }}</t-tag></template
        >
        <t-form label-align="left" label-width="6rem" class="profile-form">
          <t-form-item :label="$t('profile.accountId')">
            <div class="profile-id-row">
              <t-input :value="profileForm.id" readonly />
              <button
                type="button"
                class="profile-copy-btn"
                :title="$t('profile.copyAccountId')"
                :aria-label="$t('profile.copyAccountId')"
                @click="copyText(profileForm.id)"
              >
                <copy-icon />
              </button>
            </div>
          </t-form-item>
          <t-form-item :label="$t('profile.registeredAt')"
            ><t-input :value="profileForm.createdAt || '--'" readonly
          /></t-form-item>
          <t-form-item :label="$t('profile.usernameLabel')"
            ><t-input v-model="profileForm.nickname" maxlength="50" :placeholder="$t('profile.usernamePlaceholder')"
          /></t-form-item>
          <t-form-item :label="$t('profile.qqLabel')">
            <t-input v-model="profileForm.qq" maxlength="20" :placeholder="$t('profile.qqPlaceholder')" />
          </t-form-item>
          <t-form-item :label="$t('profile.balanceLabel')"><t-input :value="balanceText" readonly /></t-form-item>
          <t-form-item :label="$t('profile.loginEmailLabel')"
            ><t-input :value="profileForm.email || '--'" readonly
          /></t-form-item>
          <t-form-item :label="$t('profile.accountStatus')">
            <t-tag :theme="profileForm.is_verified ? 'success' : 'default'" variant="light">
              {{ profileForm.is_verified ? $t('profile.verified') : $t('profile.unverified') }}
            </t-tag>
          </t-form-item>
          <t-form-item :label="$t('profile.agentGroup')">
            <t-tag v-if="agentGroup?.name" theme="primary" variant="light">{{ agentGroup.name }}</t-tag>
            <span v-else class="profile-muted-text">{{ $t('profile.none') }}</span>
          </t-form-item>
        </t-form>
        <div class="profile-footer">
          <span>{{ $t('profile.saveHint') }}</span>
          <t-button theme="primary" :loading="profileLoading" @click="updateProfile">{{
            $t('profile.saveProfile')
          }}</t-button>
        </div>
      </t-card>

      <t-card v-else-if="activeTab === 'security'" class="profile-card" :bordered="false">
        <div class="security-list">
          <article v-for="item in securityItems" :key="item.key" class="security-item">
            <div>
              <div class="security-item__head">
                <strong>{{ item.name }}</strong>
                <t-tag :theme="item.theme" variant="light">{{ item.tag }}</t-tag>
              </div>
              <p>{{ item.desc }}</p>
            </div>
            <t-button theme="primary" variant="text" @click="item.action">{{ item.actionLabel }}</t-button>
          </article>
        </div>
      </t-card>

      <!-- 社交账号绑定：合并配置驱动 OAuth、彩虹聚合登录以及历史停用渠道的既有绑定。
           绑定走整页授权跳转，回来后由本页 onMounted 消费回调参数并清理地址栏。 -->
      <t-card
        v-if="activeTab === 'security'"
        class="profile-card"
        :bordered="false"
        :title="t('profile.socialBindings')"
      >
        <div class="social-binding-list">
          <div v-for="row in socialBindingRows" :key="row.key" class="security-item">
            <div>
              <div class="security-item__head">
                <social-channel-icon :channel="row.icon" :label="row.label" :size="20" />
                <strong>{{ row.label }}</strong>
                <t-tag :theme="row.bound ? 'success' : 'default'" variant="light">
                  {{ row.bound ? t('profile.socialBound') : t('profile.socialNotBound') }}
                </t-tag>
              </div>
              <p>{{ row.bound ? t('profile.socialBoundDesc') : t('profile.socialBindDesc') }}</p>
            </div>
            <t-popconfirm v-if="row.bound" :content="t('profile.socialUnbindConfirm')" @confirm="unbindSocial(row)">
              <t-button variant="outline" theme="danger" :loading="socialBindingLoading === row.key">{{
                t('profile.socialUnbind')
              }}</t-button>
            </t-popconfirm>
            <t-button
              v-else-if="row.source !== 'orphaned'"
              theme="primary"
              variant="outline"
              :loading="socialBindingLoading === row.key"
              @click="bindSocial(row)"
            >
              {{ t('profile.socialBind') }}
            </t-button>
          </div>
          <p v-if="socialBindingRows.length === 0" class="social-binding-empty">
            {{ t('profile.socialEmpty') }}
          </p>
        </div>
      </t-card>

      <t-card v-else-if="activeTab === 'notification'" class="profile-card" :bordered="false">
        <template #actions
          ><t-tag variant="light">{{ $t('profile.enabledTag') }} {{ enabledNotificationCount }}</t-tag></template
        >
        <div class="notification-list">
          <article v-for="item in notificationList" :key="item.key" class="notification-item">
            <div>
              <strong>{{ item.name }}</strong>
              <p>{{ item.desc }}</p>
            </div>
            <t-switch v-model="item.enabled" />
          </article>
        </div>
        <div class="profile-footer">
          <span>{{ t('profile.notificationDisableTip') }}</span>
          <t-button theme="primary" :loading="notificationLoading" @click="saveNotificationPreferences">{{
            t('profile.saveSettings')
          }}</t-button>
        </div>
      </t-card>
    </main>

    <t-dialog
      v-model:visible="passwordDialogVisible"
      :header="passwordMode === 'old' ? $t('profile.changeLoginPassword') : $t('profile.resetPasswordByCode')"
      width="min(30rem, calc(100vw - 2rem))"
    >
      <t-form v-if="passwordMode === 'old'" label-align="top">
        <t-form-item :label="t('profile.oldPasswordLabel')"
          ><t-input v-model="passwordForm.oldPassword" type="password"
        /></t-form-item>
        <t-form-item :label="t('serviceConsole.passwordReset.newPassword')"
          ><t-input
            v-model="passwordForm.newPassword"
            type="password"
            :placeholder="t('serviceConsole.passwordReset.passwordPlaceholder')"
        /></t-form-item>
        <t-form-item :label="t('clientAuth.register.confirmPasswordLabel')"
          ><t-input v-model="passwordForm.confirmPassword" type="password"
        /></t-form-item>
        <t-button variant="text" theme="primary" class="password-forgot" @click="togglePasswordMode">{{
          t('profile.forgotOldPassword')
        }}</t-button>
      </t-form>
      <t-form v-else label-align="top">
        <t-tabs v-if="profileForm.phone && profileForm.email" v-model="resetForm.type" theme="normal">
          <t-tab-panel value="phone" :label="t('profile.phoneVerifyLabel')" />
          <t-tab-panel value="email" :label="t('profile.emailVerifyLabel')" />
        </t-tabs>
        <div v-else-if="profileForm.phone" class="reset-single-tip">{{ t('profile.verifyByPhone') }}</div>
        <div v-else class="reset-single-tip">{{ t('profile.verifyByEmail') }}</div>
        <t-form-item :label="t('profile.verifyTargetLabel')"
          ><t-input :value="resetForm.type === 'phone' ? profileForm.phone : profileForm.email" readonly
        /></t-form-item>
        <t-form-item :label="t('clientAuth.register.codeLabel')">
          <div class="bind-code-row">
            <t-input v-model="resetForm.code" :placeholder="t('profile.codeRequired')" maxlength="6" />
            <t-button variant="outline" :disabled="resetCountdown > 0" @click="sendResetCode">
              {{ resetCountdown > 0 ? `${resetCountdown}s` : $t('clientAuth.register.sendCode') }}
            </t-button>
          </div>
        </t-form-item>
        <t-form-item :label="t('serviceConsole.passwordReset.newPassword')"
          ><t-input
            v-model="resetForm.password"
            type="password"
            :placeholder="t('serviceConsole.passwordReset.passwordPlaceholder')"
        /></t-form-item>
        <t-form-item :label="t('clientAuth.register.confirmPasswordLabel')"
          ><t-input v-model="resetForm.confirmPassword" type="password"
        /></t-form-item>
        <t-button variant="text" theme="primary" class="password-forgot" @click="togglePasswordMode">{{
          t('profile.useOldPassword')
        }}</t-button>
      </t-form>
      <template #footer>
        <t-button variant="outline" @click="passwordDialogVisible = false">{{ t('common.cancel') }}</t-button>
        <t-button v-if="passwordMode === 'old'" theme="primary" :loading="profileLoading" @click="changePassword">{{
          t('pages.listCard.dialogForm.confirm')
        }}</t-button>
        <t-button v-else theme="primary" :loading="profileLoading" @click="submitResetPassword">{{
          t('pages.listCard.dialogForm.confirm')
        }}</t-button>
      </template>
    </t-dialog>

    <t-dialog
      v-model:visible="phoneDialogVisible"
      :header="profileForm.phone ? $t('profile.changePhoneTitle') : $t('profile.bindPhoneTitle')"
      width="min(30rem, calc(100vw - 2rem))"
    >
      <t-form label-align="top">
        <!-- 换绑原手机号，或纯 OAuth 无密码且未开 2FA 首次绑定时复用已绑邮箱验证码 -->
        <template v-if="phoneNeedsOldCode">
          <t-form-item :label="isPhoneRebind ? t('profile.oldPhoneLabel') : t('profile.oldEmailLabel')">
            <t-input :value="isPhoneRebind ? profileForm.phone : profileForm.email" readonly />
          </t-form-item>
          <t-form-item :label="isPhoneRebind ? t('profile.oldPhoneCodeLabel') : t('profile.oldEmailCodeLabel')">
            <div class="bind-code-row">
              <t-input
                v-model="phoneForm.oldCode"
                :placeholder="
                  isPhoneRebind ? t('profile.oldPhoneCodePlaceholder') : t('profile.oldEmailCodePlaceholder')
                "
                maxlength="6"
              />
              <t-button variant="outline" :disabled="phoneOldCountdown > 0" @click="sendPhoneOldVerificationCode">
                {{ phoneOldCountdown > 0 ? `${phoneOldCountdown}s` : $t('clientAuth.register.sendCode') }}
              </t-button>
            </div>
          </t-form-item>
        </template>
        <t-form-item :label="t('profile.newPhoneLabel')"
          ><t-input v-model="phoneForm.phone" :placeholder="t('profile.newPhoneRequired')"
        /></t-form-item>
        <t-form-item :label="t('clientAuth.register.codeLabel')">
          <div class="bind-code-row">
            <t-input v-model="phoneForm.code" :placeholder="t('profile.codeRequired')" maxlength="6" />
            <t-button variant="outline" :disabled="phoneCountdown > 0" @click="sendPhoneVerificationCode">
              {{ phoneCountdown > 0 ? `${phoneCountdown}s` : $t('clientAuth.register.sendCode') }}
            </t-button>
          </div>
        </t-form-item>
        <t-form-item v-if="phoneNeedsPassword" :label="t('twoFactor.passwordLabel')">
          <t-input v-model="phoneForm.password" type="password" :placeholder="t('twoFactor.passwordPlaceholder')" />
        </t-form-item>
        <template v-if="phoneNeedsTwoFactor">
          <t-form-item v-if="!phoneForm.useRecoveryCode" :label="t('profile.twoFactorCodeLabel')">
            <t-input v-model="phoneForm.twoFactorCode" maxlength="6" :placeholder="t('twoFactor.codePlaceholder')" />
          </t-form-item>
          <t-form-item v-else :label="t('twoFactor.recoveryLabel')">
            <t-input v-model="phoneForm.recoveryCode" :placeholder="t('twoFactor.recoveryPlaceholder')" />
          </t-form-item>
          <t-button variant="text" theme="primary" class="password-forgot" @click="togglePhoneRecoveryMode">
            {{ phoneForm.useRecoveryCode ? t('twoFactor.useCode') : t('twoFactor.useRecovery') }}
          </t-button>
        </template>
      </t-form>
      <template #footer>
        <t-button variant="outline" @click="phoneDialogVisible = false">{{ t('common.cancel') }}</t-button>
        <t-button theme="primary" :loading="profileLoading" @click="submitPhoneChange">{{
          t('pages.listCard.dialogForm.confirm')
        }}</t-button>
      </template>
    </t-dialog>

    <t-dialog
      v-model:visible="emailDialogVisible"
      :header="profileForm.email ? $t('profile.changeEmailTitle') : $t('profile.bindEmailTitle')"
      width="min(30rem, calc(100vw - 2rem))"
    >
      <t-form label-align="top">
        <!-- 换绑原邮箱，或纯 OAuth 无密码且未开 2FA 首次绑定时复用已绑手机验证码 -->
        <template v-if="emailNeedsOldCode">
          <t-form-item :label="isEmailRebind ? t('profile.oldEmailLabel') : t('profile.oldPhoneLabel')">
            <t-input :value="isEmailRebind ? profileForm.email : profileForm.phone" readonly />
          </t-form-item>
          <t-form-item :label="isEmailRebind ? t('profile.oldEmailCodeLabel') : t('profile.oldPhoneCodeLabel')">
            <div class="bind-code-row">
              <t-input
                v-model="emailForm.oldCode"
                :placeholder="
                  isEmailRebind ? t('profile.oldEmailCodePlaceholder') : t('profile.oldPhoneCodePlaceholder')
                "
                maxlength="6"
              />
              <t-button variant="outline" :disabled="emailOldCountdown > 0" @click="sendEmailOldVerificationCode">
                {{ emailOldCountdown > 0 ? `${emailOldCountdown}s` : $t('clientAuth.register.sendCode') }}
              </t-button>
            </div>
          </t-form-item>
        </template>
        <t-form-item :label="t('profile.newEmailLabel')"
          ><t-input v-model="emailForm.email" :placeholder="t('profile.newEmailRequired')"
        /></t-form-item>
        <t-form-item :label="t('clientAuth.register.codeLabel')">
          <div class="bind-code-row">
            <t-input v-model="emailForm.code" :placeholder="t('profile.codeRequired')" maxlength="6" />
            <t-button variant="outline" :disabled="emailCountdown > 0" @click="sendEmailVerificationCode">
              {{ emailCountdown > 0 ? `${emailCountdown}s` : $t('clientAuth.register.sendCode') }}
            </t-button>
          </div>
        </t-form-item>
        <t-form-item v-if="emailNeedsPassword" :label="t('twoFactor.passwordLabel')">
          <t-input v-model="emailForm.password" type="password" :placeholder="t('twoFactor.passwordPlaceholder')" />
        </t-form-item>
        <template v-if="emailNeedsTwoFactor">
          <t-form-item v-if="!emailForm.useRecoveryCode" :label="t('profile.twoFactorCodeLabel')">
            <t-input v-model="emailForm.twoFactorCode" maxlength="6" :placeholder="t('twoFactor.codePlaceholder')" />
          </t-form-item>
          <t-form-item v-else :label="t('twoFactor.recoveryLabel')">
            <t-input v-model="emailForm.recoveryCode" :placeholder="t('twoFactor.recoveryPlaceholder')" />
          </t-form-item>
          <t-button variant="text" theme="primary" class="password-forgot" @click="toggleEmailRecoveryMode">
            {{ emailForm.useRecoveryCode ? t('twoFactor.useCode') : t('twoFactor.useRecovery') }}
          </t-button>
        </template>
      </t-form>
      <template #footer>
        <t-button variant="outline" @click="emailDialogVisible = false">{{ t('common.cancel') }}</t-button>
        <t-button theme="primary" :loading="profileLoading" @click="submitEmailChange">{{
          t('pages.listCard.dialogForm.confirm')
        }}</t-button>
      </template>
    </t-dialog>

    <!-- 两步验证管理：安全页的「管理」入口与登录页共用同一套 2FA 接口 -->
    <two-factor-setup-dialog v-model:visible="twoFactorDialogVisible" @changed="loadTwoFactorStatus" />
  </section>
</template>
<script setup lang="ts">
import { sanitizeHttpUrl } from '@turaidc/shared/runtime';
import { CopyIcon } from 'tdesign-icons-vue-next';
import { MessagePlugin } from 'tdesign-vue-next';
import { computed, onMounted, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';

import type { OAuthProviderSummary, SocialBinding, SocialProvider } from '@/api/auth';
import { clientAuthApi } from '@/api/auth';
import SocialChannelIcon from '@/components/auth/SocialChannelIcon.vue';
import TwoFactorSetupDialog from '@/components/auth/TwoFactorSetupDialog.vue';
import { useProfile } from '@/domains/account/useProfile';
import { t } from '@/locales';
import { toUserMessage } from '@/utils/userMessage';

// 三个路由共用本组件，按路由决定展示哪个分区
const SECTION_BY_ROUTE: Record<string, 'profile' | 'security' | 'notification'> = {
  ClientProfile: 'profile',
  ClientSecurity: 'security',
  ClientNotification: 'notification',
};

// 只存 i18n key，翻译在 pageTitle 里做，切换语言时才会重新求值
const SECTION_TITLE_KEYS: Record<string, string> = {
  profile: 'profile.tabs.personal',
  security: 'profile.tabs.security',
  notification: 'profile.tabs.notification',
};

const {
  activeTab,
  profileLoading,
  notificationLoading,
  passwordDialogVisible,
  phoneDialogVisible,
  emailDialogVisible,
  twoFactorDialogVisible,
  loadTwoFactorStatus,
  passwordMode,
  profileForm,
  agentGroup,
  passwordForm,
  resetForm,
  resetCountdown,
  phoneForm,
  emailForm,
  phoneCountdown,
  emailCountdown,
  phoneOldCountdown,
  emailOldCountdown,
  isPhoneRebind,
  phoneNeedsOldCode,
  phoneNeedsPassword,
  phoneNeedsTwoFactor,
  isEmailRebind,
  emailNeedsOldCode,
  emailNeedsPassword,
  emailNeedsTwoFactor,
  togglePhoneRecoveryMode,
  toggleEmailRecoveryMode,
  notificationList,
  balanceText,
  enabledNotificationCount,
  securityItems,
  copyText,
  updateProfile,
  changePassword,
  togglePasswordMode,
  sendResetCode,
  submitResetPassword,
  sendPhoneVerificationCode,
  sendEmailVerificationCode,
  sendPhoneOldVerificationCode,
  sendEmailOldVerificationCode,
  submitPhoneChange,
  submitEmailChange,
  saveNotificationPreferences,
  handleProfileTabChange,
} = useProfile();

const route = useRoute();
const router = useRouter();

// 三个路由复用同一组件实例，路由变化时同步当前分区
watch(
  () => route.name,
  (name) => {
    const section = SECTION_BY_ROUTE[String(name)];
    if (section) {
      handleProfileTabChange(section);
    }
  },
  { immediate: true },
);

const pageTitle = computed(() =>
  SECTION_TITLE_KEYS[activeTab.value] ? t(SECTION_TITLE_KEYS[activeTab.value]) : t('profile.tabs.settings'),
);

// ── 社交账号绑定（配置驱动 OAuth + 彩虹聚合登录 + 已停用渠道既有绑定）──
type SocialBindingSource = 'oauth' | 'rainbow' | 'orphaned';

interface SocialBindingRow {
  key: string;
  provider: string;
  channel: string;
  label: string;
  icon: string;
  source: SocialBindingSource;
  bound: boolean;
}

const socialBindingRows = ref<SocialBindingRow[]>([]);
const socialBindingLoading = ref('');

function showUnhandledError(error: unknown, fallback: string) {
  const runtimeError = error as { __handled?: boolean; message?: unknown } | null;
  if (!runtimeError?.__handled) {
    MessagePlugin.error(toUserMessage(runtimeError?.message, fallback));
  }
}

const SAFE_SOCIAL_CHANNEL_RE = /^[a-z0-9][\w-]{0,31}$/i;
let socialRowsLoadSeq = 0;

function isSafeSocialChannel(channel: string): boolean {
  return SAFE_SOCIAL_CHANNEL_RE.test(channel);
}

function buildSocialBindingKey(provider: unknown, channel: unknown): string {
  return `${String(provider ?? '').trim()}:${String(channel ?? '').trim()}`;
}

async function loadSocialBindingRows() {
  const seq = ++socialRowsLoadSeq;
  let bindings: SocialBinding[] = [];
  try {
    const bindingsResponse = await clientAuthApi.socialBindings();
    bindings = bindingsResponse.data?.bindings ?? [];
  } catch {
    // 绑定接口失败按「全部未绑」处理，已启用的渠道仍可发起绑定
  }

  let oauthProviders: OAuthProviderSummary[] = [];
  try {
    const providersResponse = await clientAuthApi.oauthProviders();
    oauthProviders = providersResponse.data?.list ?? [];
  } catch {
    // 静默降级，不阻断其它来源
  }

  let rainbowProviders: SocialProvider[] = [];
  try {
    const rainbowResponse = await clientAuthApi.socialProviders();
    rainbowProviders = rainbowResponse.data?.providers ?? [];
  } catch {
    // 静默降级，不阻断其它来源
  }

  const bindingsByKey = new Map<string, SocialBinding>();
  for (const binding of bindings) {
    bindingsByKey.set(buildSocialBindingKey(binding.provider, binding.channel), binding);
  }

  const rows: SocialBindingRow[] = [];
  const seenKeys = new Set<string>();

  for (const provider of oauthProviders) {
    const key = buildSocialBindingKey(provider.code, provider.code);
    if (seenKeys.has(key)) continue;
    seenKeys.add(key);
    rows.push({
      key,
      provider: provider.code,
      channel: provider.code,
      label: provider.name,
      icon: provider.icon || provider.code,
      source: 'oauth',
      bound: bindingsByKey.has(key),
    });
  }

  for (const provider of rainbowProviders) {
    const key = buildSocialBindingKey(provider.provider, provider.channel);
    if (seenKeys.has(key)) continue;
    seenKeys.add(key);
    rows.push({
      key,
      provider: provider.provider,
      channel: provider.channel,
      label: provider.label || provider.channel,
      icon: provider.icon || provider.channel,
      source: 'rainbow',
      bound: bindingsByKey.has(key),
    });
  }

  // 已停用或下线渠道的历史绑定：仍展示为「已绑定」并允许解绑，但不展示失效的绑定入口
  for (const binding of bindings) {
    const key = buildSocialBindingKey(binding.provider, binding.channel);
    if (seenKeys.has(key)) continue;
    seenKeys.add(key);
    const channelLabel = String(binding.channel || binding.provider || '').trim();
    const nickname = String(binding.nickname || '').trim();
    rows.push({
      key,
      provider: String(binding.provider),
      channel: String(binding.channel),
      label: nickname ? `${channelLabel} (${nickname})` : channelLabel,
      icon: channelLabel,
      source: 'orphaned',
      bound: true,
    });
  }

  if (seq !== socialRowsLoadSeq) return;
  socialBindingRows.value = rows;
}

/**
 * 发起绑定：
 * - oauth 渠道走 /social/oauth/{provider}/start(intent=bind, redirect_to=当前路径)，回调带 social_exchange；
 * - rainbow 渠道走 /social/{channel}/bind-redirect，回调带 code + state + type。
 */
async function bindSocial(row: SocialBindingRow) {
  if (row.source === 'orphaned') return;

  socialBindingLoading.value = row.key;
  try {
    let rawUrl = '';
    if (row.source === 'rainbow') {
      const redirectUri = `${window.location.origin}${window.location.pathname}`;
      const response = await clientAuthApi.socialBindRedirect(row.channel, redirectUri);
      rawUrl = response.data?.redirect_url ?? '';
    } else {
      const response = await clientAuthApi.oauthStart(row.provider, 'bind', route.path);
      rawUrl = response.data?.url ?? '';
    }

    const safeUrl = sanitizeHttpUrl(rawUrl);
    if (!safeUrl) {
      MessagePlugin.error(t('clientAuth.social.startFailed'));
      return;
    }
    window.location.href = safeUrl;
  } catch (error) {
    showUnhandledError(error, t('clientAuth.social.startFailed'));
  } finally {
    socialBindingLoading.value = '';
  }
}

async function handleOAuthBindExchange(exchangeCode: string) {
  try {
    const response = await clientAuthApi.oauthExchange(exchangeCode);
    if (response.data?.action === 'bound') {
      MessagePlugin.success(t('clientAuth.social.bindSuccess'));
      return;
    }
    MessagePlugin.error(t('clientAuth.social.callbackFailed'));
  } catch (error) {
    showUnhandledError(error, t('clientAuth.social.callbackFailed'));
  } finally {
    const query = { ...route.query };
    delete query.social_exchange;
    delete query.social_error;
    void router.replace({ path: route.path, query });
    await loadSocialBindingRows();
  }
}

async function handleRainbowBindCallback(channel: string, code: string, state: string) {
  try {
    if (!isSafeSocialChannel(channel)) {
      MessagePlugin.error(t('clientAuth.social.callbackFailed'));
      return;
    }
    await clientAuthApi.socialBind(channel, { code, state });
    MessagePlugin.success(t('clientAuth.social.bindSuccess'));
  } catch (error) {
    showUnhandledError(error, t('clientAuth.social.callbackFailed'));
  } finally {
    const query = { ...route.query };
    delete query.code;
    delete query.state;
    delete query.type;
    void router.replace({ path: route.path, query });
    await loadSocialBindingRows();
  }
}

async function unbindSocial(row: SocialBindingRow) {
  socialBindingLoading.value = row.key;
  try {
    await clientAuthApi.socialUnbind(row.channel, row.provider);
    MessagePlugin.success(t('clientAuth.social.unbindSuccess'));
    await loadSocialBindingRows();
  } catch (error) {
    showUnhandledError(error, t('clientAuth.social.unbindFailed'));
  } finally {
    socialBindingLoading.value = '';
  }
}

onMounted(() => {
  const exchangeCode = typeof route.query.social_exchange === 'string' ? route.query.social_exchange : '';
  const socialError = typeof route.query.social_error === 'string' ? route.query.social_error : '';
  const callbackCode = typeof route.query.code === 'string' ? route.query.code : '';
  const callbackState = typeof route.query.state === 'string' ? route.query.state : '';
  const callbackType = typeof route.query.type === 'string' ? route.query.type : '';

  if (exchangeCode) {
    void handleOAuthBindExchange(exchangeCode);
    return;
  }

  if (callbackCode && callbackState && callbackType) {
    void handleRainbowBindCallback(callbackType, callbackCode, callbackState);
    return;
  }

  void loadSocialBindingRows();

  if (socialError) {
    MessagePlugin.error(t('clientAuth.social.callbackFailed'));
    const query = { ...route.query };
    delete query.social_error;
    void router.replace({ path: route.path, query });
  }
});
</script>
<style scoped lang="less">
.profile-page {
  display: grid;
  // 分区已拆分为左侧「账户设置」菜单项，页内不再需要二级导航
  grid-template-columns: minmax(0, 1fr);
  gap: var(--td-comp-margin-m);
  // padding 由 Starter 布局层统一提供
}

.client-page-heading {
  grid-column: 1 / -1;

  h1 {
    margin: 0;
    color: var(--td-text-color-primary);
    font: var(--td-font-title-large);
  }
}

.profile-card {
  background: var(--td-bg-color-container);
  border: thin solid var(--td-border-color);
  border-radius: var(--td-radius-medium);
  box-shadow: var(--td-shadow-1);
}

.profile-main {
  min-width: 0;
}

.profile-form {
  max-width: 46rem;
}

.profile-muted-text {
  color: var(--td-text-color-placeholder);
  font-size: 0.875rem;
}

.profile-id-row {
  display: flex;
  gap: var(--td-comp-margin-s);
  align-items: center;
  width: 100%;

  :deep(.t-input) {
    flex: 1;
    min-width: 0;
  }
}

// 复制账户ID：原生button，尺寸完全由本样式控制。
// 六个尺寸属性全部锁成 32px（= 左侧输入框 .t-input 的高度），结构上就是正方形；
// 必须写全 min-/max-，因为 style/reset.less 在移动端(width<768px)会给所有
// button 强制 min-height/min-width:40px 的触控区，这里要压住它。
.profile-copy-btn {
  flex: 0 0 auto;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  box-sizing: border-box;
  width: 32px;
  min-width: 32px;
  max-width: 32px;
  height: 32px;
  min-height: 32px;
  max-height: 32px;
  padding: 0;
  color: var(--td-text-color-primary);
  cursor: pointer;
  background: var(--td-bg-color-specialcomponent);
  border: thin solid var(--td-border-level-2-color);
  border-radius: var(--td-radius-default);
  transition:
    color 0.2s,
    border-color 0.2s,
    background-color 0.2s;

  &:hover {
    color: var(--td-brand-color);
    border-color: var(--td-brand-color);
  }

  &:active {
    color: var(--td-brand-color);
    background: var(--td-brand-color-light);
  }
}

.bind-code-row {
  display: grid;
  grid-template-columns: minmax(0, 1fr) auto;
  gap: 0.5rem;
  width: 100%;

  .t-button {
    min-width: 8.5rem;
    white-space: nowrap;
  }
}

.password-forgot {
  margin-top: -0.25rem;
  font-size: 0.8125rem;
  color: var(--td-brand-color);
  cursor: pointer;
  user-select: none;

  &:hover {
    text-decoration: underline;
  }
}

.reset-single-tip {
  margin-bottom: var(--td-comp-margin-s);
  font-size: 0.8125rem;
  color: var(--td-text-color-secondary);
}

.profile-footer {
  display: flex;
  gap: var(--td-comp-margin-m);
  align-items: center;
  justify-content: space-between;
  margin-top: var(--td-comp-margin-l);
  padding-top: var(--td-comp-margin-m);
  color: var(--td-text-color-secondary);
  border-top: thin dashed var(--td-border-color);
  font: var(--td-font-body-small);
}

.security-list,
.notification-list {
  display: flex;
  flex-direction: column;
  gap: var(--td-comp-margin-s);
}

.security-item,
.notification-item {
  display: flex;
  gap: var(--td-comp-margin-m);
  align-items: center;
  justify-content: space-between;
  padding: var(--td-comp-paddingTB-m) var(--td-comp-paddingLR-m);
  background: var(--td-bg-color-container);
  border: thin solid var(--td-border-color);
  border-radius: var(--td-radius-medium);

  p {
    margin: var(--td-comp-margin-xs) 0 0;
    color: var(--td-text-color-secondary);
    font: var(--td-font-body-small);
  }
}

.security-item__head {
  display: flex;
  flex-wrap: wrap;
  gap: var(--td-comp-margin-s);
  align-items: center;
}

.agent-list {
  display: grid;
  gap: var(--td-comp-margin-s);
  max-width: 32rem;
  margin: var(--td-comp-margin-m) auto 0;

  span {
    padding: var(--td-comp-paddingTB-s) var(--td-comp-paddingLR-m);
    color: var(--td-text-color-primary);
    background: var(--td-bg-color-component);
    border-radius: var(--td-radius-medium);
  }
}

@media (max-width: @screen-sm-max) {
  .profile-page {
    grid-template-columns: 1fr;
    gap: var(--td-comp-margin-s);
  }

  .client-page-heading {
    h1 {
      font: var(--td-font-title-medium);
    }
  }

  // 表单标签顶部对齐，输入框占满整行
  .profile-form {
    :deep(.t-form__label) {
      width: auto !important;
      min-width: 0 !important;
      padding-right: 0;
      padding-bottom: var(--td-comp-margin-xxs);
    }

    :deep(.t-form__controls) {
      width: 100% !important;
      margin-left: 0 !important;
    }
  }

  // 账户安全 / 消息提醒在手机端保持左右分栏，操作按钮不再掉到下一行
  .security-item,
  .notification-item {
    flex-direction: row;
    align-items: center;
    gap: var(--td-comp-margin-s);

    > :first-child {
      flex: 1;
      min-width: 0;
    }

    :deep(.t-button),
    :deep(.t-switch) {
      flex-shrink: 0;
    }
  }

  // 底部操作区：说明文字在上，按钮整行铺满，并留出手机安全区避免被Home 条裁切
  .profile-footer {
    flex-direction: column;
    align-items: stretch;
    gap: var(--td-comp-margin-s);
    padding-bottom: calc(env(safe-area-inset-bottom) + var(--td-comp-margin-xs));

    :deep(.t-button) {
      width: 100%;
      min-width: 0;
    }
  }

  .profile-footer {
    .t-button {
      align-self: stretch;
    }
  }
}
</style>

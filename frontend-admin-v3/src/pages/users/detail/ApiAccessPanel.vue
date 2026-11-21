<template>
  <section class="user-detail-section" :aria-label="t('apiAccess.reviewTitle')">
    <t-space direction="vertical">
      <div>
        {{ t('apiAccess.statusLabel')
        }}<t-tag :theme="status === 'approved' ? 'success' : 'warning'">{{
          labels[status] || t('apiAccess.status.none')
        }}</t-tag>
      </div>
      <div>{{ t('apiAccess.reasonLabel') }}{{ reason || t('apiAccess.emptyReason') }}</div>
      <t-space>
        <t-button
          v-if="canManage && status === 'pending'"
          key="approve"
          theme="primary"
          :disabled="loading"
          :loading="saving"
          @click="review('approved')"
          >{{ t('apiAccess.approve') }}</t-button
        >
        <t-button
          v-if="canManage && status === 'pending'"
          key="reject"
          theme="danger"
          :disabled="loading"
          :loading="saving"
          @click="review('rejected')"
          >{{ t('apiAccess.reject') }}</t-button
        >
        <t-button
          v-if="canManage && status === 'approved'"
          key="revoke"
          theme="danger"
          :disabled="loading"
          :loading="saving"
          @click="review('revoked')"
          >{{ t('apiAccess.revoke') }}</t-button
        >
        <t-button key="refresh" theme="default" :disabled="saving" :loading="loading" @click="load">{{
          t('apiAccess.refresh')
        }}</t-button>
      </t-space>
    </t-space>
  </section>
</template>
<script setup lang="ts">
import { isAxiosError } from 'axios';
import { MessagePlugin } from 'tdesign-vue-next';
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';

import type { ApiAccessStatus } from '@/api/user';
import { userApi } from '@/api/user';

const props = defineProps<{ userId: string; canManage: boolean }>();
const { t } = useI18n();
const snapshot = ref<(ApiAccessStatus & { userId: string }) | null>(null);
const current = computed(() => (snapshot.value?.userId === props.userId ? snapshot.value : null));
const status = computed(() => current.value?.status ?? 'none');
const reason = computed(() => current.value?.reason ?? '');
const loading = ref(false);
const saving = ref(false);
const labels = computed<Record<string, string>>(() => ({
  none: t('apiAccess.status.none'),
  pending: t('apiAccess.status.pending'),
  approved: t('apiAccess.status.approved'),
  rejected: t('apiAccess.status.rejected'),
  revoked: t('apiAccess.status.revoked'),
}));
let requestSequence = 0;

function isCurrentRequest(sequence: number, userId: string) {
  return sequence === requestSequence && userId === props.userId;
}

async function load() {
  const sequence = ++requestSequence;
  const userId = props.userId;
  snapshot.value = null;
  loading.value = true;
  try {
    const result = await userApi.apiAccess(userId);
    if (isCurrentRequest(sequence, userId)) snapshot.value = { ...result, userId };
  } catch {
    if (isCurrentRequest(sequence, userId)) MessagePlugin.error(t('apiAccess.loadFailed'));
  } finally {
    if (isCurrentRequest(sequence, userId)) loading.value = false;
  }
}

async function review(decision: 'approved' | 'rejected' | 'revoked') {
  const application = current.value;
  if (!props.canManage || !application || loading.value || saving.value) return;

  const { userId, version } = application;
  saving.value = true;
  const sequence = ++requestSequence;
  try {
    const result = await userApi.reviewApiAccess(userId, decision, version);
    if (!isCurrentRequest(sequence, userId)) return;
    snapshot.value = { ...result, userId };
    MessagePlugin.success(t('apiAccess.reviewSuccess'));
  } catch (error) {
    if (!isCurrentRequest(sequence, userId)) return;
    if (isAxiosError(error) && error.response?.status === 409) {
      MessagePlugin.warning(t('apiAccess.reviewConflict'));
      saving.value = false;
      await load();
    } else {
      MessagePlugin.error(t('apiAccess.reviewFailed'));
    }
  } finally {
    if (isCurrentRequest(sequence, userId)) saving.value = false;
  }
}

watch(
  () => props.userId,
  () => {
    saving.value = false;
    void load();
  },
  { immediate: true },
);
onBeforeUnmount(() => {
  requestSequence++;
});
</script>

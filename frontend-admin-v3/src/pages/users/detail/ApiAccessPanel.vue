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
import { MessagePlugin } from 'tdesign-vue-next';
import { computed, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';

import { userApi } from '@/api/user';

const props = defineProps<{ userId: string; canManage: boolean }>();
const { t } = useI18n();
const status = ref('none');
const reason = ref('');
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
async function load() {
  const sequence = ++requestSequence;
  const userId = props.userId;
  loading.value = true;
  try {
    const result = await userApi.apiAccess(props.userId);
    if (sequence !== requestSequence || userId !== props.userId) return;
    status.value = result.status;
    reason.value = result.reason;
  } catch {
    MessagePlugin.error(t('apiAccess.loadFailed'));
  } finally {
    loading.value = false;
  }
}
async function review(decision: 'approved' | 'rejected' | 'revoked') {
  if (loading.value || saving.value) return;
  saving.value = true;
  const sequence = ++requestSequence;
  const userId = props.userId;
  try {
    const result = await userApi.reviewApiAccess(userId, decision);
    if (sequence !== requestSequence || userId !== props.userId) return;
    status.value = result.status;
    reason.value = result.reason;
    MessagePlugin.success(t('apiAccess.reviewSuccess'));
  } catch {
    MessagePlugin.error(t('apiAccess.reviewFailed'));
  } finally {
    saving.value = false;
  }
}
watch(() => props.userId, load, { immediate: true });
</script>

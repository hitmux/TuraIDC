<template>
  <section class="record-list-card" :aria-label="t('apiAccess.applyTitle')">
    <t-space direction="vertical" style="width: 100%">
      <t-space align="center">
        <strong>{{ t('apiAccess.applyTitle') }}</strong>
        <t-tag :theme="status === 'approved' ? 'success' : 'warning'">{{ statusLabel }}</t-tag>
        <t-button variant="text" :loading="loading" @click="load">{{ t('apiAccess.refresh') }}</t-button>
      </t-space>
      <p>{{ t('apiAccess.description') }}</p>
      <template v-if="!['pending', 'approved'].includes(status)">
        <label
          >{{ t('apiAccess.purpose')
          }}<t-textarea v-model="reason" :placeholder="t('apiAccess.purposePlaceholder')" :maxlength="1000"
        /></label>
        <t-button :disabled="!reason.trim() || loading" :loading="submitting" @click="apply">{{
          t('apiAccess.submit')
        }}</t-button>
      </template>
    </t-space>
  </section>
</template>
<script setup lang="ts">
import { MessagePlugin } from 'tdesign-vue-next';
import { computed, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';

import clientApi from '@/api/client';

const emit = defineEmits<{ approval: [approved: boolean] }>();
const { t } = useI18n();
const status = ref('none');
const reason = ref('');
const loading = ref(false);
const submitting = ref(false);
const labels = computed<Record<string, string>>(() => ({
  none: t('apiAccess.status.none'),
  pending: t('apiAccess.status.pending'),
  approved: t('apiAccess.status.approved'),
  rejected: t('apiAccess.status.rejected'),
  revoked: t('apiAccess.status.revoked'),
}));
const statusLabel = computed(() => labels.value[status.value] || t('apiAccess.status.none'));
async function load() {
  loading.value = true;
  try {
    const response = await clientApi.apiAccessStatus();
    status.value = response.data?.status || 'none';
    emit('approval', status.value === 'approved');
  } catch {
    emit('approval', false);
    MessagePlugin.error(t('apiAccess.loadFailed'));
  } finally {
    loading.value = false;
  }
}
async function apply() {
  submitting.value = true;
  try {
    await clientApi.applyApiAccess(reason.value.trim());
    await load();
    MessagePlugin.success(t('apiAccess.applySuccess'));
  } catch {
    MessagePlugin.error(t('apiAccess.applyFailed'));
  } finally {
    submitting.value = false;
  }
}
onMounted(load);
</script>

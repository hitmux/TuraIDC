<template>
  <result :title="$t('result.notFound.title')" :tip="t('pages.result.404.subtitle')" type="404">
    <t-button v-if="!isHiddenUnmatched" @click="handleBack">{{ t('pages.result.404.back') }}</t-button>
  </result>
</template>
<script setup lang="ts">
import { computed } from 'vue';
import { useRoute, useRouter } from 'vue-router';

import Result from '@/components/result/index.vue';
import { t } from '@/locales';
import { UNMATCHED_HIDDEN_PATH } from '@/router/adminHistory';

defineOptions({
  name: 'Result404',
});

const route = useRoute();
const router = useRouter();
const isHiddenUnmatched = computed(() => route.path === UNMATCHED_HIDDEN_PATH);

function handleBack() {
  if (isHiddenUnmatched.value) return;
  void router.push('/admin/dashboard');
}
</script>

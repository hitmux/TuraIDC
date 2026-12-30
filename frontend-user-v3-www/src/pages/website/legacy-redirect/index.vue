<template>
  <div class="legacy-redirect-page">
    <p class="legacy-redirect-page__text">
      {{ $t("common.loading") }}
    </p>
  </div>
</template>

<script setup lang="ts">
import { onMounted } from "vue";
import { useRoute } from "vue-router";
import { navigateToConsole } from "@/utils/consoleUrl";

const route = useRoute();

onMounted(() => {
  const consolePath = String(route.meta?.consoleTarget || "/client/dashboard");
  navigateToConsole(consolePath, {}, { replace: true });
});
</script>

<style scoped lang="scss">
.legacy-redirect-page {
  display: flex;
  align-items: center;
  justify-content: center;
  min-height: 40vh;
  padding: 48px 16px;
}

.legacy-redirect-page__text {
  margin: 0;
  color: #64748b;
  font-size: 14px;
}
</style>

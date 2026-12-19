<template>
  <t-tag
    :theme="theme"
    :variant="variant"
    :color="isPurple ? '#722ed1' : undefined"
    :class="{ 'status-tag--purple': isPurple }"
    >{{ label }}</t-tag
  >
</template>

<script setup lang="ts">
import { computed } from "vue";
import { getStatusConfig } from "@shared/statusConfig";

interface StatusConfig {
  label?: string;
  tagType?: string;
  color?: string;
}

const props = withDefaults(
  defineProps<{
    statusMap: Record<string, unknown>;
    status: unknown;
    variant?: "light" | "dark" | "outline" | "light-outline";
  }>(),
  {
    variant: "light",
  },
);

const config = computed<StatusConfig>(
  () =>
    (getStatusConfig(props.statusMap, props.status as string | number) ||
      {}) as StatusConfig,
);
const label = computed(() => config.value.label || String(props.status ?? "-"));
const rawTagType = computed(() => {
  if (config.value.tagType !== undefined && config.value.tagType !== null) {
    return String(config.value.tagType);
  }
  if (config.value.color !== undefined && config.value.color !== null) {
    return String(config.value.color);
  }
  return "default";
});
const isPurple = computed(() => rawTagType.value === "purple");
const theme = computed(() => {
  const tagType = rawTagType.value;
  if (tagType === "" || tagType === "purple") return "primary";
  if (
    ["success", "warning", "danger", "primary", "default"].includes(tagType)
  ) {
    return tagType as "success" | "warning" | "danger" | "primary" | "default";
  }
  return "default";
});
</script>

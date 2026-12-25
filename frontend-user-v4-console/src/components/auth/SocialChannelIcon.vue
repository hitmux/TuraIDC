<template>
  <!-- Microsoft 用 TDesign 图标库，其余已知品牌用官方 SVG，外链仅放行 https://，未知渠道给可见首字/图标兜底 -->
  <logo-windows-icon v-if="normalizedChannel === 'microsoft'" :size="`${size}px`" :style="{ color: fillColor }" />
  <svg
    v-else-if="icon && icon.path"
    :width="size"
    :height="size"
    viewBox="0 0 24 24"
    role="img"
    :aria-label="accessibleLabel"
    focusable="false"
  >
    <path :d="icon.path" :fill="fillColor" />
  </svg>
  <img
    v-else-if="safeImageUrl && !imageLoadFailed"
    class="social-channel-icon__image"
    :src="safeImageUrl"
    :width="size"
    :height="size"
    :alt="accessibleLabel"
    @error="imageLoadFailed = true"
  />
  <span
    v-else-if="fallbackText"
    class="social-channel-icon__fallback"
    :style="{
      width: `${size}px`,
      height: `${size}px`,
      fontSize: `${Math.max(12, Math.round(size * 0.56))}px`,
    }"
    role="img"
    :aria-label="accessibleLabel"
  >
    {{ fallbackText }}
  </span>
  <link-icon v-else :size="`${size}px`" :style="{ color: fillColor }" />
</template>
<script setup lang="ts">
/**
 * 第三方登录渠道图标。
 *
 * 一律使用图标库或官方品牌 SVG，不手绘：
 *  - QQ / 微信 / 支付宝 / 微博 / 抖音 / 华为 / Google / Gitee / GitHub 走 simple-icons
 *    （CC0-1.0，官方品牌图形，按渠道取 path 与品牌色）；
 *  - Microsoft 与钉钉 simple-icons 已移除对应商标，Microsoft 用 TDesign 的 logo-windows，
 *    钉钉用官方 SVG path 内联（见 DINGTALK_PATH，来源为钉钉官方品牌资源）；
 *  - 配置驱动的 OAuth / 自定义 OIDC 渠道支持合法 https:// 外链图标，缺失或加载失败时回退为
 *    基于展示名称的首字徽标或通用链接图标，避免出现空白按钮。
 */
import { sanitizeHttpUrl } from '@turaidc/shared/runtime';
import { siAlipay, siGitee, siGithub, siGoogle, siHuawei, siQq, siSinaweibo, siTiktok, siWechat } from 'simple-icons';
import { LinkIcon, LogoWindowsIcon } from 'tdesign-icons-vue-next';
import { computed, ref, watch } from 'vue';

const props = withDefaults(
  defineProps<{
    channel: string;
    /** 渠道展示名称：用于无障碍标签与自定义 OIDC 渠道的兜底首字 */
    label?: string;
    /** 图标边长，单位 px */
    size?: number;
    /** 是否使用品牌色；关闭时统一用当前文字色 */
    colored?: boolean;
  }>(),
  { label: '', size: 22, colored: true },
);

/** 钉钉官方品牌 SVG path（simple-icons 已下架该商标，故内联官方图形） */
const DINGTALK_PATH =
  'M12.0003 0C5.3727 0 0 5.3727 0 12.0003s5.3727 12.0003 12.0003 12.0003S24.0006 18.673 24.0006 12.0003 18.673 0 12.0003 0zM17.7596 6.4818h3.3227l-2.7839 3.7776s3.4036-.4025 3.0075 1.0245c0 0-1.7166 5.7338-8.7831 6.9336 0 0-.7057.1155-1.2244-.1155 0 0-3.699-.8655-5.0106-2.0615 0 0 2.8474.8592 3.7518.7525 0 0-2.8474-.4025-4.3172-2.3914 0 0 .9575.6329 2.1811.6329 0 0-1.4275-.5595-2.0244-2.7174 0 0 1.0715.6695 1.8694.6695 0 0-4.4739-.9575-3.8397-5.0899 0 0 3.0085 1.8845 8.6952 1.4544 0 0-4.0281-4.4944 7.2761-4.4944 0 0 2.7167 0 3.9062 2.6257 0 0-1.1973-.0094-2.208.1385z';

interface BrandIcon {
  /** simple-icons 的 path，或内联的官方 path */
  path: string;
  /** 品牌色，十六进制不带 # */
  hex: string;
}

/** 渠道 -> 图标来源。渠道值与后端 RainbowClient::CHANNEL_LABELS 及常见 OAuth 图标名对齐。 */
const CHANNEL_ICONS: Record<string, BrandIcon> = {
  qq: { path: siQq.path, hex: siQq.hex },
  wx: { path: siWechat.path, hex: siWechat.hex },
  wechat: { path: siWechat.path, hex: siWechat.hex },
  alipay: { path: siAlipay.path, hex: siAlipay.hex },
  sina: { path: siSinaweibo.path, hex: siSinaweibo.hex },
  weibo: { path: siSinaweibo.path, hex: siSinaweibo.hex },
  douyin: { path: siTiktok.path, hex: siTiktok.hex },
  tiktok: { path: siTiktok.path, hex: siTiktok.hex },
  huawei: { path: siHuawei.path, hex: siHuawei.hex },
  google: { path: siGoogle.path, hex: siGoogle.hex },
  microsoft: { path: '', hex: '5E5E5E' },
  dingtalk: { path: DINGTALK_PATH, hex: '0089FF' },
  gitee: { path: siGitee.path, hex: siGitee.hex },
  github: { path: siGithub.path, hex: '181717' },
};

const rawChannel = computed(() => {
  const value = String(props.channel || '').trim();
  return value.startsWith('oauth:') ? value.slice('oauth:'.length).trim() : value;
});

const normalizedChannel = computed(() => rawChannel.value.toLowerCase());

const icon = computed<BrandIcon | null>(() => CHANNEL_ICONS[normalizedChannel.value] ?? null);

/** 仅放行 https:// 外链图标，匹配 CSP img-src https: 并阻断 http:// 与危险协议 */
const safeImageUrl = computed(() => {
  if (icon.value || normalizedChannel.value === 'microsoft') return '';
  const sanitized = sanitizeHttpUrl(rawChannel.value);
  return sanitized.startsWith('https://') ? sanitized : '';
});

const imageLoadFailed = ref(false);

watch(safeImageUrl, () => {
  imageLoadFailed.value = false;
});

const accessibleLabel = computed(() => String(props.label || '').trim() || rawChannel.value || 'OAuth');

const fallbackText = computed(() => {
  const source = String(props.label || '').trim() || rawChannel.value;
  if (!source) return '';
  return Array.from(source)[0].toUpperCase();
});

const fillColor = computed(() => {
  if (!props.colored) return 'currentColor';
  const hex = icon.value?.hex ?? '666666';
  return `#${hex}`;
});
</script>
<style scoped lang="less">
.social-channel-icon__image {
  display: inline-block;
  object-fit: contain;
  border-radius: var(--td-radius-small, 3px);
}

.social-channel-icon__fallback {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  border-radius: 50%;
  background: var(--td-brand-color-light);
  color: var(--td-brand-color);
  font-weight: 600;
  line-height: 1;
  user-select: none;
}
</style>

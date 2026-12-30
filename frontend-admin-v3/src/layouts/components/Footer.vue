<template>
  <div :class="`${prefix}-footer`">
    <span class="footer-copyright">Copyright (c) 2026 Hitmux LLC<br />All rights reserved.</span>
  </div>
</template>
<script setup lang="ts">
import { prefix } from '@/config/global';
</script>
<style lang="less" scoped>
.@{starter-prefix}-footer {
  color: var(--td-text-color-secondary);
  line-height: 20px;
  text-align: center;
}
</style>

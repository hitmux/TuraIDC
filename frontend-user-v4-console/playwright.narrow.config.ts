import { defineConfig, devices } from '@playwright/test';

import base from './playwright.config';

/**
 * 窄视门口径：整套 e2e 放到 390×844（手机）下重跑一遍。
 *
 * 用途：桌面口径全绿不代表窄屏形态正确——控制台曾出现「窄屏用下拉而不是 tab」
 * 这类仅窄屏触发的分支。显式覆盖 projects 为 mobile，避免被基配置 desktop project
 * 的 1440×900 视口覆盖。先跑 `pnpm run build:test` 保证产物是测试口径，
 * 再 `PW_E2E_PREVIEW=1 PW_E2E_CHANNEL=chrome pnpm run test:e2e:narrow`。
 * 注意：跑过 demo 构建（backend/scripts/build_demo.mjs）后 dist 会被演示模式覆盖，
 * 必须重建，否则 mock 不生效、结果不可信。
 */
export default defineConfig({
  ...(base as Record<string, unknown>),
  // 既有 8 个 specs 依赖桌面端固定表格（.record-table tr）、桌面按钮或未折叠侧栏 .t-menu__item；
  // 窄视口（390×844）聚焦真实响应式页面，桌面端用例由 --project=desktop 覆盖。
  testIgnore: [
    '**/demo/**',
    '**/epay-callback-polling.spec.ts',
    '**/error-state-retry.spec.ts',
    '**/payment-method-icons.spec.ts',
    '**/print-detail.spec.ts',
    '**/profile-change-binding.spec.ts',
    '**/profile-change-password.spec.ts',
    '**/refunds.spec.ts',
    '**/services-group-tabs.spec.ts',
  ],
  use: {
    ...((base as Record<string, unknown>).use as Record<string, unknown>),
    viewport: { width: 390, height: 844 },
  },
  expect: { timeout: 10_000 },
  projects: [
    {
      name: 'mobile',
      use: {
        ...devices['Pixel 7'],
        viewport: { width: 390, height: 844 },
      },
    },
  ],
});

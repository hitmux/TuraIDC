import path from 'node:path';
import { fileURLToPath } from 'node:url';

import vue from '@vitejs/plugin-vue';
import vueJsx from '@vitejs/plugin-vue-jsx';
import { TDesignResolver } from 'unplugin-vue-components/resolvers';
import Components from 'unplugin-vue-components/vite';
import type { ConfigEnv, Plugin, PluginOption, UserConfig } from 'vite';
import { loadEnv, minifySync } from 'vite';
import svgLoader from 'vite-svg-loader';

import { createApiConnectSrcPlugin } from '../shared/vite/apiConnectSrcPlugin.mjs';
import { resolveAppVersion } from '../shared/vite/appVersion.mjs';
import { createPrecompressedAssetsPlugin, resolveAssetFileName } from '../shared/vite/buildAssets.mjs';

function createIndexNetworkHintsPlugin(assetBase: string) {
  return {
    name: 'admin-index-network-hints',
    apply: 'build' as const,
    transformIndexHtml(html: string) {
      const hintOrigin = resolveHintOrigin(assetBase);

      if (!hintOrigin) {
        return html;
      }

      const hintHost = new URL(hintOrigin).host;
      const dnsPrefetchTag = `    <link rel="dns-prefetch" href="//${hintHost}" />`;
      const preconnectTag = `    <link rel="preconnect" href="${hintOrigin}" crossorigin="anonymous" />`;

      return html.replace('</head>', `${dnsPrefetchTag}\n${preconnectTag}\n  </head>`);
    },
  };
}

function isAsciiAlpha(code: number): boolean {
  return (code >= 65 && code <= 90) || (code >= 97 && code <= 122);
}

function isTagNameTerminator(ch: string | undefined): boolean {
  return ch === undefined || ch === '>' || ch === '/' || /\s/.test(ch);
}

function findTagEnd(html: string, start: number): number {
  let quote = '';
  for (let i = start; i < html.length; i += 1) {
    const ch = html[i];
    if (quote) {
      if (ch === quote) quote = '';
      continue;
    }
    if (ch === '"' || ch === "'") {
      quote = ch;
    } else if (ch === '>') {
      return i;
    }
  }
  return -1;
}

function findClosingRawTag(html: string, from: number, tagName: string): { start: number; end: number } | null {
  const lower = html.toLowerCase();
  const needle = `</${tagName}`;
  let pos = from;
  while (pos < lower.length) {
    const idx = lower.indexOf(needle, pos);
    if (idx === -1) return null;
    let cursor = idx + needle.length;
    while (cursor < html.length && /\s/.test(html[cursor])) cursor += 1;
    if (html[cursor] === '>') {
      return { start: idx, end: cursor };
    }
    pos = idx + needle.length;
  }
  return null;
}

function stripAndMinifyHtml(html: string): string {
  const parts: string[] = [];
  let i = 0;

  while (i < html.length) {
    const lt = html.indexOf('<', i);
    if (lt === -1) {
      parts.push(html.slice(i));
      break;
    }
    if (lt > i) {
      parts.push(html.slice(i, lt));
    }

    if (html.startsWith('<!--', lt)) {
      if (html.startsWith('<!-->', lt)) {
        i = lt + 5;
        continue;
      }
      if (html.startsWith('<!--->', lt)) {
        i = lt + 6;
        continue;
      }
      const searchFrom = lt + 4;
      const endStd = html.indexOf('-->', searchFrom);
      const endBang = html.indexOf('--!>', searchFrom);
      let next = -1;
      if (endStd !== -1 && (endBang === -1 || endStd < endBang)) {
        next = endStd + 3;
      } else if (endBang !== -1) {
        next = endBang + 4;
      }
      if (next === -1) break;
      i = next;
      continue;
    }

    const nextCh = html[lt + 1];
    if (!isAsciiAlpha(html.charCodeAt(lt + 1))) {
      if (nextCh === '!' || nextCh === '?' || nextCh === '/') {
        const tagEnd = findTagEnd(html, lt + 1);
        if (tagEnd === -1) {
          parts.push(html.slice(lt));
          break;
        }
        parts.push(html.slice(lt, tagEnd + 1));
        i = tagEnd + 1;
      } else {
        parts.push('<');
        i = lt + 1;
      }
      continue;
    }

    let nameEnd = lt + 1;
    while (nameEnd < html.length && !isTagNameTerminator(html[nameEnd])) {
      nameEnd += 1;
    }
    const tagName = html.slice(lt + 1, nameEnd).toLowerCase();
    const tagEnd = findTagEnd(html, nameEnd);
    if (tagEnd === -1) {
      parts.push(html.slice(lt));
      break;
    }

    const openTag = html.slice(lt, tagEnd + 1);
    if (tagName === 'style' || tagName === 'script') {
      const closing = findClosingRawTag(html, tagEnd + 1, tagName);
      if (!closing) {
        parts.push(html.slice(lt));
        break;
      }
      const attrs = html.slice(nameEnd, tagEnd);
      const body = html.slice(tagEnd + 1, closing.start);
      const closeTag = html.slice(closing.start, closing.end + 1);

      if (tagName === 'style') {
        parts.push(openTag, body, closeTag);
      } else {
        const hasSrc = /(?:^|\s)src\s*=/i.test(attrs);
        const typeMatch = /(?:^|\s)type\s*=\s*(?:"([^"]*)"|'([^']*)'|([^\s>]+))/i.exec(attrs);
        const scriptType = (typeMatch?.[1] ?? typeMatch?.[2] ?? typeMatch?.[3] ?? '').trim().toLowerCase();
        const isClassicJs = !scriptType || scriptType === 'text/javascript' || scriptType === 'application/javascript';
        const trimmed = body.trim();
        if (hasSrc || !isClassicJs || !trimmed) {
          parts.push(openTag, body, closeTag);
        } else {
          const minified = minifySync('inline.js', trimmed, {
            compress: { target: 'es2018' },
            mangle: true,
          });
          if (minified.errors.length > 0) {
            throw new Error(`内联脚本压缩失败：${minified.errors.map((e) => e.message).join('; ')}`);
          }
          parts.push(openTag, minified.code.trim(), closeTag);
        }
      }
      i = closing.end + 1;
      continue;
    }

    parts.push(openTag);
    i = tagEnd + 1;
  }

  return parts.join('').replace(/\r?\n(?:[ \t]*\r?\n)+/g, '\n');
}

function createHtmlHardeningPlugin(): Plugin {
  return {
    name: 'admin-production-html-hardening',
    apply: 'build',
    transformIndexHtml: {
      order: 'post',
      handler(html: string) {
        return stripAndMinifyHtml(html);
      },
    },
  };
}

const CWD = process.cwd();
const __dirname = path.dirname(fileURLToPath(import.meta.url));

function resolveAssetBase(rawValue = '') {
  const normalized = String(rawValue || '').trim();

  if (!normalized) {
    return '/';
  }

  if (/^https?:\/\//i.test(normalized)) {
    return normalized.endsWith('/') ? normalized : `${normalized}/`;
  }

  if (normalized.startsWith('/')) {
    return normalized.endsWith('/') ? normalized : `${normalized}/`;
  }

  return `/${normalized.replace(/^\/+/, '').replace(/\/+$/, '')}/`;
}

function resolveHintOrigin(assetBase: string) {
  if (!/^https?:\/\//i.test(assetBase)) {
    return '';
  }

  try {
    return new URL(assetBase).origin;
  } catch {
    return '';
  }
}

function resolveManualChunk(id: string) {
  const normalized = id.split(path.sep).join('/');

  if (!normalized.includes('/node_modules/')) {
    return undefined;
  }

  if (normalized.includes('/axios/')) {
    return 'vendor-axios';
  }

  if (
    normalized.includes('/vue/') ||
    normalized.includes('/vue-router/') ||
    normalized.includes('/pinia/') ||
    normalized.includes('/@vue/')
  ) {
    return 'vendor-vue';
  }

  if (normalized.includes('/tdesign-icons-vue-next/')) {
    return 'vendor-tdesign-icons';
  }

  if (normalized.includes('/tdesign-vue-next/')) {
    return 'vendor-tdesign';
  }

  if (
    normalized.includes('/echarts/charts/') ||
    normalized.includes('/echarts/components/') ||
    normalized.includes('/echarts/renderers/')
  ) {
    return 'vendor-echarts-modules';
  }

  if (normalized.includes('/echarts/') || normalized.includes('/zrender/')) {
    return 'vendor-echarts-core';
  }

  if (normalized.includes('/vue-i18n/')) {
    return 'vendor-i18n';
  }

  if (normalized.includes('/lodash-es/')) {
    return 'vendor-lodash';
  }

  return undefined;
}

export default ({ mode }: ConfigEnv): UserConfig => {
  const env = loadEnv(mode, CWD, '');
  const assetBase = resolveAssetBase(
    env.VITE_ADMIN_ASSET_BASE_URL || env.VITE_CDN_ASSET_HOST || env.VITE_ASSET_BASE_URL || env.VITE_BASE_URL || '',
  );
  // 系统版本号取自 docs/internal/changelog.md 的最新版本小节（真源只有这一处），
  // 不再依赖各端 package.json —— 后者发布时没人改，侧栏长期停在 v0.5.0。
  const appVersion = resolveAppVersion(path.resolve(__dirname, '..'));
  if (!appVersion) {
    // 解析不到就显式提醒：宁可构建日志里有告警，也不要静默显示一个过期版本号
    console.warn('[admin] 未能从 docs/internal/changelog.md 解析系统版本号，侧栏版本回退为 package.json');
  }

  return {
    base: assetBase,
    define: {
      __APP_VERSION__: JSON.stringify(appVersion),
      __VUE_PROD_DEVTOOLS__: 'false',
      __VUE_PROD_HYDRATION_MISMATCH_DETAILS__: 'false',
    },
    resolve: {
      alias: {
        '@': path.resolve(__dirname, './src'),
        '@shared': path.resolve(__dirname, '../shared'),
        '@turaidc/shared': path.resolve(__dirname, '../shared'),
        // 演示站示例数据（demo/fixtures）：只在 VITE_DEMO_MODE 下被动态 import
        '@demo-fixtures': path.resolve(__dirname, '../demo/fixtures'),
      },
      dedupe: ['vue'],
    },

    css: {
      preprocessorOptions: {
        less: {
          modifyVars: {
            hack: `true; @import (reference) "${path.resolve('src/style/variables.less')}";`,
          },
          math: 'strict',
          javascriptEnabled: true,
        },
      },
    },

    plugins: [
      vue(),
      vueJsx(),
      // TDesign 组件按需引入（与 frontend-user-v4-console 同一范式）：模板里的
      // t-xxx 组件从 esm 主入口按名导入（支持 tree-shaking），替代 main.ts 的全量
      // app.use(TDesign)。注意：TDesignResolver（unplugin-vue-components 32.x）只返回
      // from、不注入样式；组件样式实际由 esm 组件 JS 自行 import less 携带，全局
      // token/reset 基座见 main.ts 的 es/style/index.css（不可删）。
      // 图标仍由各页面显式 import（tdesign-icons-vue-next），故关闭 resolveIcons。
      // unplugin-vue-components 未声明 vite peer，类型解析可能命中 vite@5，
      // 运行时实际解析为本端 vite@6（API 兼容），仅做类型对齐。
      Components({
        dts: false,
        resolvers: [
          TDesignResolver({
            library: 'vue-next',
            resolveIcons: false,
            // esm: false → from 用 es 主入口（tdesign-vue-next），与各文件
            // MessagePlugin/DialogPlugin 的主入口 import 同一模块图，避免 es/esm
            // 两套公共 chunk 重复进包（esm: true 实测 index chunk 反增 200KB raw）。
          }),
        ],
      }) as unknown as PluginOption,
      // vite-svg-loader 未声明 vite peer，其类型 import 在 pnpm .pnpm 层级可能解析到
      // docs-web(vitepress) 引入的 vite@5，而运行时实际解析为本端 vite@6（API 兼容），
      // 仅做类型对齐，避免双 vite 版本造成的类型伪冲突。
      svgLoader() as unknown as PluginOption,
      createIndexNetworkHintsPlugin(assetBase),
      // CSP 是静态书写（index.html），开发态的 http API 源站与登录验证码代理脚本来不及写死：
      // 前者补进 connect/img/media/frame-src，后者（跨源脚本、无 https: 兜底）补进 script-src
      createApiConnectSrcPlugin(env, { scriptDirective: 'script-src' }),
      createHtmlHardeningPlugin(),
      createPrecompressedAssetsPlugin(),
    ],

    server: {
      headers: {
        'X-Content-Type-Options': 'nosniff',
      },
      fs: {
        allow: [path.resolve(__dirname, '..')],
      },
      port: 5174,
      host: '127.0.0.1',
    },

    build: {
      target: 'es2018',
      sourcemap: false,
      minify: 'esbuild',
      cssMinify: 'esbuild',
      cssCodeSplit: true,
      reportCompressedSize: false,
      chunkSizeWarningLimit: 1500,
      assetsInlineLimit: 4096,
      rollupOptions: {
        output: {
          entryFileNames: 'assets/js/[name]-[hash].js',
          chunkFileNames: 'assets/js/[name]-[hash].js',
          assetFileNames: resolveAssetFileName,
          manualChunks: resolveManualChunk,
        },
      },
    },

    optimizeDeps: {
      noDiscovery: true,
      include: [
        'vue',
        'vue-router',
        'pinia',
        'axios',
        'tdesign-vue-next',
        'tdesign-vue-next/esm',
        'tdesign-icons-vue-next',
        'echarts',
        'vue-i18n',
        'dayjs',
        'lodash-es',
        'nprogress',
        'qs',
        // tvision-color 依赖旧版 @babel/runtime-corejs3@7.18.9，其内部混用 ESM/CJS
        // （arrayWithoutHoles.js 以 default 方式 import 仅有 CommonJS 导出的 is-array.js），
        // 浏览器原生 ESM 加载会报 "does not provide an export named 'default'"。
        // 显式纳入预构建，交由 esbuild 处理 CJS→ESM 互操作。
        'tvision-color',
      ],
    },
  };
};

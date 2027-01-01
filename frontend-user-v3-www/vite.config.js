import path from 'node:path'
import { fileURLToPath } from 'node:url'
import { defineConfig, loadEnv, minifySync } from 'vite'

import { createApiConnectSrcPlugin } from '../shared/vite/apiConnectSrcPlugin.mjs'
import {
  createPrecompressedAssetsPlugin,
  resolveAssetFileName,
} from '../shared/vite/buildAssets.mjs'
import vue from '@vitejs/plugin-vue'
import AutoImport from 'unplugin-auto-import/vite'
import Components from 'unplugin-vue-components/vite'
import { ElementPlusResolver } from 'unplugin-vue-components/resolvers'

function isAsciiAlpha(code) {
  return (code >= 65 && code <= 90) || (code >= 97 && code <= 122)
}

function isTagNameTerminator(ch) {
  return ch === undefined || ch === '>' || ch === '/' || /\s/.test(ch)
}

function findTagEnd(html, start) {
  let quote = ''
  for (let i = start; i < html.length; i += 1) {
    const ch = html[i]
    if (quote) {
      if (ch === quote) quote = ''
      continue
    }
    if (ch === '"' || ch === "'") {
      quote = ch
    } else if (ch === '>') {
      return i
    }
  }
  return -1
}

function findClosingRawTag(html, from, tagName) {
  const lower = html.toLowerCase()
  const needle = `</${tagName}`
  let pos = from
  while (pos < lower.length) {
    const idx = lower.indexOf(needle, pos)
    if (idx === -1) return null
    let cursor = idx + needle.length
    while (cursor < html.length && /\s/.test(html[cursor])) cursor += 1
    if (html[cursor] === '>') {
      return { start: idx, end: cursor }
    }
    pos = idx + needle.length
  }
  return null
}

function stripAndMinifyHtml(html) {
  const parts = []
  let i = 0

  while (i < html.length) {
    const lt = html.indexOf('<', i)
    if (lt === -1) {
      parts.push(html.slice(i))
      break
    }
    if (lt > i) {
      parts.push(html.slice(i, lt))
    }

    if (html.startsWith('<!--', lt)) {
      if (html.startsWith('<!-->', lt)) {
        i = lt + 5
        continue
      }
      if (html.startsWith('<!--->', lt)) {
        i = lt + 6
        continue
      }
      const searchFrom = lt + 4
      const endStd = html.indexOf('-->', searchFrom)
      const endBang = html.indexOf('--!>', searchFrom)
      let next = -1
      if (endStd !== -1 && (endBang === -1 || endStd < endBang)) {
        next = endStd + 3
      } else if (endBang !== -1) {
        next = endBang + 4
      }
      if (next === -1) break
      i = next
      continue
    }

    const nextCh = html[lt + 1]
    if (!isAsciiAlpha(html.charCodeAt(lt + 1))) {
      if (nextCh === '!' || nextCh === '?' || nextCh === '/') {
        const tagEnd = findTagEnd(html, lt + 1)
        if (tagEnd === -1) {
          parts.push(html.slice(lt))
          break
        }
        parts.push(html.slice(lt, tagEnd + 1))
        i = tagEnd + 1
      } else {
        parts.push('<')
        i = lt + 1
      }
      continue
    }

    let nameEnd = lt + 1
    while (nameEnd < html.length && !isTagNameTerminator(html[nameEnd])) {
      nameEnd += 1
    }
    const tagName = html.slice(lt + 1, nameEnd).toLowerCase()
    const tagEnd = findTagEnd(html, nameEnd)
    if (tagEnd === -1) {
      parts.push(html.slice(lt))
      break
    }

    const openTag = html.slice(lt, tagEnd + 1)
    if (tagName === 'style' || tagName === 'script') {
      const closing = findClosingRawTag(html, tagEnd + 1, tagName)
      if (!closing) {
        parts.push(html.slice(lt))
        break
      }
      const attrs = html.slice(nameEnd, tagEnd)
      const body = html.slice(tagEnd + 1, closing.start)
      const closeTag = html.slice(closing.start, closing.end + 1)

      if (tagName === 'style') {
        parts.push(openTag, body, closeTag)
      } else {
        const hasSrc = /(?:^|\s)src\s*=/i.test(attrs)
        const typeMatch = /(?:^|\s)type\s*=\s*(?:"([^"]*)"|'([^']*)'|([^\s>]+))/i.exec(attrs)
        const scriptType = (typeMatch?.[1] ?? typeMatch?.[2] ?? typeMatch?.[3] ?? '').trim().toLowerCase()
        const isClassicJs = !scriptType || scriptType === 'text/javascript' || scriptType === 'application/javascript'
        const trimmed = body.trim()
        if (hasSrc || !isClassicJs || !trimmed) {
          parts.push(openTag, body, closeTag)
        } else {
          const minified = minifySync('inline.js', trimmed, {
            compress: { target: 'es2018' },
            mangle: true,
          })
          if (minified.errors.length > 0) {
            throw new Error(`内联脚本压缩失败：${minified.errors.map((e) => e.message).join('; ')}`)
          }
          parts.push(openTag, minified.code.trim(), closeTag)
        }
      }
      i = closing.end + 1
      continue
    }

    parts.push(openTag)
    i = tagEnd + 1
  }

  return parts.join('').replace(/\r?\n(?:[ \t]*\r?\n)+/g, '\n')
}

function createHtmlHardeningPlugin() {
  return {
    name: 'www-production-html-hardening',
    apply: 'build',
    transformIndexHtml: {
      order: 'post',
      handler(html) {
        return stripAndMinifyHtml(html)
      },
    },
  }
}

const __dirname = path.dirname(fileURLToPath(import.meta.url))

// 静态资源与站点同源，不再使用外部 CDN，统一以根路径发布。
// 如未来需要部署到子路径，可在 .env 中设置 VITE_WWW_ASSET_BASE_URL=/子路径/。
function resolveAssetBase(rawValue = '') {
  const normalized = String(rawValue || '').trim()

  if (!normalized) {
    return '/'
  }

  if (normalized.startsWith('/')) {
    return normalized.endsWith('/') ? normalized : `${normalized}/`
  }

  return `/${normalized.replace(/^\/+/, '').replace(/\/+$/, '')}/`
}

function resolveManualChunk(id) {
  const normalized = id.split(path.sep).join('/')

  if (normalized.includes('/node_modules/')) {
    if (normalized.includes('/axios/')) {
      return 'vendor-axios'
    }

    if (
      normalized.includes('/vue/')
      || normalized.includes('/vue-router/')
      || normalized.includes('/pinia/')
      || normalized.includes('/@vue/')
    ) {
      return 'vendor-vue'
    }

    if (
      normalized.includes('/markdown-it/')
      || normalized.includes('/entities/')
      || normalized.includes('/linkify-it/')
      || normalized.includes('/mdurl/')
      || normalized.includes('/uc.micro/')
    ) {
      return 'vendor-content'
    }
  }

  return undefined
}

// 构建期校验控制台地址。多域名部署（console.example.com 与 www.example.com 不同源）
// 不受此限制；只有单域名子路径部署把两者放成同源时，才要求控制台地址必须带子路径，
// 否则 /client/login 会落进官网 SPA。多域名用户不会因为这个守卫被卡住。
function assertConsoleUrlResolves(env) {
  const publicSiteUrl = String(env.VITE_PUBLIC_SITE_URL || '').trim().replace(/\/+$/, '')
  const consoleSiteUrl = String(env.VITE_CONSOLE_SITE_URL || '').trim().replace(/\/+$/, '')
  const consoleBasePath = String(env.VITE_CONSOLE_BASE_PATH || '/console').trim()

  if (!consoleSiteUrl) {
    throw new Error(
      '缺少 VITE_CONSOLE_SITE_URL。官网跳登录/注册全靠这个地址，留空会退化成同源 /client/*，落到官网页面上。' +
        '多域名部署填 https://console.你的域名；单域名子路径部署填到子路径，例如 https://你的域名/console。'
    )
  }

  let publicUrl
  try {
    publicUrl = publicSiteUrl ? new URL(publicSiteUrl) : null
  } catch {
    throw new Error(`VITE_PUBLIC_SITE_URL 不是合法地址：${publicSiteUrl}`)
  }

  let consoleUrl
  try {
    consoleUrl = new URL(consoleSiteUrl)
  } catch {
    throw new Error(`VITE_CONSOLE_SITE_URL 不是合法地址：${consoleSiteUrl}`)
  }

  // 禁止带 query 或 hash：构建产物的 SPA 路由由框架处理，外部链接不应带参数
  if (publicUrl && (publicUrl.search || publicUrl.hash)) {
    throw new Error(`VITE_PUBLIC_SITE_URL 不应包含 query 或 hash：${publicSiteUrl}`)
  }
  if (consoleUrl.search || consoleUrl.hash) {
    throw new Error(`VITE_CONSOLE_SITE_URL 不应包含 query 或 hash：${consoleSiteUrl}`)
  }

  if (!publicUrl || publicUrl.origin !== consoleUrl.origin) {
    return
  }

  // 官网与控制台同源时，控制台只能靠子路径区分；
  // 少了子路径，/client/login 会落进官网 SPA，登录和注册都点不进去。
  if (consoleUrl.pathname === '' || consoleUrl.pathname === '/') {
    throw new Error(
      `VITE_CONSOLE_SITE_URL 与官网同源（${consoleUrl.origin}）但没有子路径。` +
        `请写成 ${consoleUrl.origin}${consoleBasePath || '/console'}。`
    )
  }
}

export default defineConfig(({ mode, command }) => {
  const env = loadEnv(mode, process.cwd(), '')
  // 资源与页面同源，去掉外部 CDN 相关变量（VITE_CDN_ASSET_HOST / VITE_ASSET_BASE_URL）。
  const assetBase = resolveAssetBase(env.VITE_WWW_ASSET_BASE_URL || '')

  if (command === 'build') {
    assertConsoleUrlResolves(env)
  }

  return {
    base: assetBase,
    plugins: [
      vue(),
      AutoImport({
        imports: ['vue', 'vue-router', 'pinia'],
      }),
      Components({
        resolvers: [ElementPlusResolver({ importStyle: 'sass', directives: true })],
      }),
      createPrecompressedAssetsPlugin(),
      // 官网不加载第三方脚本，只把开发态 http API 源站补进连接/媒体/图片/iframe 指令
      createApiConnectSrcPlugin(env),
      createHtmlHardeningPlugin(),
      {
        name: 'client-fetch-priority',
        apply: 'build',
        transformIndexHtml(html) {
          // 为主入口 script 标签添加 fetchpriority="high"，优化首屏 LCP
          return html.replace(
            /(<script type="module" crossorigin) src="((?:\.\/|\/)assets\/js\/index-[^"]+\.js)"><\/script>/g,
            '$1 fetchpriority="high" src="$2"></script>'
          )
        },
      },
    ],
    resolve: {
      dedupe: ['vue', 'element-plus'],
      alias: {
        '@': path.resolve(__dirname, 'src'),
        '@shared': path.resolve(__dirname, '../shared'),
        '@turaidc/shared': path.resolve(__dirname, '../shared'),
        // 演示站示例数据（demo/fixtures）：只在 VITE_DEMO_MODE 下被动态 import
        '@demo-fixtures': path.resolve(__dirname, '../demo/fixtures'),
        // 指向本包自己的 node_modules（pnpm 严格隔离下仓库根无 hoist）
        'element-plus': path.resolve(__dirname, 'node_modules/element-plus'),
      },
    },
    // Vue 编译期特性开关：全站 SFC 均为 <script setup> 组合式写法，shared/ 无
    // data()/methods 等 Options API 用法（Element Plus 组件内部走 setup + props，
    // 不依赖运行时 applyOptions），关掉后 vendor-vue 里整段 Options API 支持代码被摇除。
    // __VUE_PROD_DEVTOOLS__ 生产默认 false，显式声明防止依赖兜底。
    define: {
      __VUE_OPTIONS_API__: 'false',
      __VUE_PROD_DEVTOOLS__: 'false',
      __VUE_PROD_HYDRATION_MISMATCH_DETAILS__: 'false',
    },
    server: {
      headers: {
        'X-Content-Type-Options': 'nosniff',
      },
      fs: {
        allow: [path.resolve(__dirname, '..')],
      },
      host: '127.0.0.1',
      port: 5175,
    },
    optimizeDeps: {
      include: [
        'vue',
        'vue-router',
        'pinia',
        'axios',
        'dayjs',
        'dayjs/plugin/advancedFormat.js',
        'dayjs/plugin/customParseFormat.js',
        'dayjs/plugin/dayOfYear.js',
        'dayjs/plugin/isSameOrAfter.js',
        'dayjs/plugin/isSameOrBefore.js',
        'dayjs/plugin/localeData.js',
        'dayjs/plugin/weekOfYear.js',
        'dayjs/plugin/weekYear.js',
        '@element-plus/icons-vue',
        'markdown-it',
      ],
    },
    build: {
      target: 'es2018',
      sourcemap: false,
      minify: 'esbuild',
      cssMinify: 'esbuild',
      cssCodeSplit: true,
      reportCompressedSize: false,
      chunkSizeWarningLimit: 1200,
      rollupOptions: {
        output: {
          entryFileNames: 'assets/js/[name]-[hash].js',
          chunkFileNames: 'assets/js/[name]-[hash].js',
          assetFileNames: resolveAssetFileName,
          manualChunks: resolveManualChunk,
        },
      },
    },
    css: {
      preprocessorOptions: {
        scss: {
          additionalData: `@use "@/assets/styles/element/index.scss"; @use "@/assets/styles/variables.scss" as *;`,
        },
      },
    },
  }
})

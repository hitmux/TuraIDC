/**
 * 校验前端 dist 的构建环境：把「用错地址构建出的产物」在上传前拦住。
 *
 * 实盘事故：本地 `pnpm run build` 直接构建，产物里 API 指向 127.0.0.1、
 * cookieDomain 为空，上传后表现为「登录成功却提示过期」「dash 首页没有登录态」。
 * 根因是构建脚本的真源是 backend/.env，而单独跑 vite build 会绕过它。
 *
 * 用法：
 *   node backend/scripts/check_frontend_dist.mjs                         # 校验三端产物
 *   node backend/scripts/check_frontend_dist.mjs --expect api.domain.com # 等号或空格均可
 *   node backend/scripts/check_frontend_dist.mjs --expect=api.domain.com
 */
import { existsSync, readFileSync, readdirSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const scriptDir = path.dirname(fileURLToPath(import.meta.url));
const root = path.resolve(scriptDir, '..', '..');

function parseExpectHost(argv) {
  let expectHost = '';
  for (let i = 0; i < argv.length; i += 1) {
    const arg = argv[i];
    if (arg === '--expect') {
      const next = argv[i + 1];
      if (!next || next.startsWith('-')) {
        console.error('参数错误：--expect 必须提供期望的域名或主机名。');
        process.exit(2);
      }
      expectHost = next.trim();
      i += 1;
      continue;
    }
    if (arg.startsWith('--expect=')) {
      const val = arg.slice('--expect='.length).trim();
      if (!val) {
        console.error('参数错误：--expect= 不能为空。');
        process.exit(2);
      }
      expectHost = val;
      continue;
    }
    console.error(`不支持的参数：${arg}`);
    process.exit(2);
  }
  return expectHost.toLowerCase();
}

function isDisallowedBuildDomain(urlString, expectedHost) {
  let hostname = '';
  try {
    hostname = new URL(urlString).hostname.toLowerCase();
  } catch {
    return true;
  }

  if (expectedHost && hostname === expectedHost) {
    return false;
  }

  return (
    hostname === '127.0.0.1' ||
    hostname === 'localhost' ||
    hostname === '0.0.0.0' ||
    hostname.endsWith('.localhost') ||
    hostname.endsWith('.local') ||
    hostname.endsWith('.test') ||
    hostname.endsWith('.invalid') ||
    hostname === 'coyjs.cn' ||
    hostname.endsWith('.coyjs.cn') ||
    hostname === '25y.cn' ||
    hostname.endsWith('.25y.cn') ||
    hostname === 'demo.turaidc.com' ||
    hostname === 'example.com' ||
    hostname.endsWith('.example.com')
  );
}

const expectedHost = parseExpectHost(process.argv.slice(2));

const APPS = [
  { dir: 'frontend-user-v4-console', needsCookieDomain: true },
  { dir: 'frontend-user-v3-www', needsCookieDomain: true },
  { dir: 'frontend-admin-v3', needsCookieDomain: false },
];

const problems = [];

for (const app of APPS) {
  const distDir = path.join(root, app.dir, 'dist');
  const jsDir = path.join(distDir, 'assets', 'js');
  if (!existsSync(jsDir)) {
    problems.push(`${app.dir}: 没有 dist/assets/js，先构建`);
    continue;
  }

  const files = readdirSync(distDir, { recursive: true, withFileTypes: true })
    .filter((entry) => entry.isFile())
    .map((entry) => path.join(entry.parentPath, entry.name));
  for (const file of files.filter((file) => /\.(?:map|map\.gz|map\.br)$/i.test(file))) {
    problems.push(`${app.dir}: 发布产物包含 source map ${path.relative(distDir, file)}`);
  }

  const apiHosts = new Set();
  let cookieDomain = '';
  let localhostLeak = false;
  let coyjsLeak = false;

  const indexHtmlPath = path.join(distDir, 'index.html');
  if (existsSync(indexHtmlPath)) {
    const html = readFileSync(indexHtmlPath, 'utf8');
    if (/%VITE_[A-Z0-9_]+%/.test(html)) {
      problems.push(`${app.dir}: dist/index.html 含未替换的 %VITE_*% 占位符`);
    }
    if (/<!--/.test(html)) {
      problems.push(`${app.dir}: dist/index.html 含未清理的 HTML 注释`);
    }
    if (/coyjs\.cn/i.test(html)) {
      coyjsLeak = true;
    }
    if (/https?:\/\/(127\.0\.0\.1|localhost|0\.0\.0\.0)[:/]/.test(html)) {
      localhostLeak = true;
    }
  }

  for (const file of files.filter((file) => file.endsWith('.js'))) {
    const code = readFileSync(file, 'utf8');

    if (/[/*]#\s*sourceMappingURL=/i.test(code)) {
      problems.push(`${app.dir}: 产物包含 sourceMappingURL 引用 ${path.relative(distDir, file)}`);
    }
    if (/(?:^|[;{},()\n])debugger\s*(?:;|$)/.test(code)) {
      problems.push(`${app.dir}: 产物包含 debugger 断点语句 ${path.relative(distDir, file)}`);
    }

    // 1. 优先提取显式编译进运行时的 apiBaseURL / apiBaseUrl 配置
    for (const m of code.matchAll(/apiBaseURL?\s*:\s*["'](https?:\/\/[^"']+)["']/gi)) {
      try {
        apiHosts.add(new URL(m[1]).origin);
      } catch {
        // 忽略无效占位
      }
    }

    // 2. 通用提取带 /api 后缀的自有 API 源站（不局限于 api.* 子域名）
    for (const m of code.matchAll(/https?:\/\/[a-z0-9.-]+(?::\d+)?\/api(?=["'/?#]|$)/gi)) {
      if (!/geetest|google|github|aliyun|tencent|cloudflare|alipay/i.test(m[0])) {
        try {
          apiHosts.add(new URL(m[0]).origin);
        } catch {
          // 忽略无效占位
        }
      }
    }

    const domainMatch = code.match(/cookieDomain\s*:\s*["']([^"']*)["']/);
    if (domainMatch && !cookieDomain) cookieDomain = domainMatch[1];

    if (/https?:\/\/(127\.0\.0\.1|localhost|0\.0\.0\.0)[:/]/.test(code)) localhostLeak = true;
    if (/coyjs\.cn/i.test(code)) coyjsLeak = true;
  }

  for (const file of files.filter((file) => file.endsWith('.css'))) {
    const css = readFileSync(file, 'utf8');
    if (/\/\*#\s*sourceMappingURL=/i.test(css)) {
      problems.push(`${app.dir}: 样式产物包含 sourceMappingURL 引用 ${path.relative(distDir, file)}`);
    }
  }

  const apiHostList = [...apiHosts];
  const apiHost = apiHostList[0] ?? '';
  if (!apiHost) {
    problems.push(`${app.dir}: 产物里找不到 API 源站，构建可能不完整`);
  }

  if (localhostLeak) {
    problems.push(`${app.dir}: 产物里含 127.0.0.1 / localhost / 0.0.0.0，不能用本地环境构建后上传（走 pnpm run build:frontends）`);
  }

  if (coyjsLeak) {
    problems.push(`${app.dir}: 产物里含历史模板域名 coyjs.cn，不能用于生产发布`);
  }

  for (const detectedOrigin of apiHostList) {
    if (isDisallowedBuildDomain(detectedOrigin, expectedHost)) {
      problems.push(`${app.dir}: API 源站 ${detectedOrigin} 为默认/测试/本地占位域名，请通过真实环境配置构建或传入 --expect 显式确认`);
    }
  }

  if (expectedHost && apiHostList.length > 0 && apiHostList.some((origin) => new URL(origin).hostname !== expectedHost)) {
    problems.push(`${app.dir}: API 域名为 ${apiHostList.join(', ')}，期望 ${expectedHost}`);
  }

  if (app.needsCookieDomain && !cookieDomain) {
    problems.push(`${app.dir}: cookieDomain 为空，跨子域登录态会失效（需 CLIENT_SESSION_COOKIE_DOMAIN）`);
  }

  console.log(`${app.dir.padEnd(28)} api=${apiHost || '(none)'}  cookieDomain=${cookieDomain || '(none)'}`);
}

if (problems.length > 0) {
  console.log('\n前端产物校验失败：');
  for (const p of problems) console.log(`  - ${p}`);
  process.exit(1);
}

console.log('\n前端产物校验通过。');

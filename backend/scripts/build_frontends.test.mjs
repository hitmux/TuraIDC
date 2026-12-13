import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const scriptDirectory = path.dirname(fileURLToPath(import.meta.url));
const repositoryRoot = path.resolve(scriptDirectory, '..', '..');
const buildScript = path.join(scriptDirectory, 'build_frontends.mjs');

const defaultSiteEnv = {
  APP_URL: 'https://api.example.com',
  FRONTEND_URL: 'https://www.example.com',
  CLIENT_CONSOLE_URL: 'https://console.example.com',
  ADMIN_URL: 'https://admin.example.com',
  CLIENT_SESSION_COOKIE_DOMAIN: '.example.com',
};

function run(args, extraEnv = defaultSiteEnv) {
  return spawnSync(process.execPath, [buildScript, ...args], {
    cwd: repositoryRoot,
    encoding: 'utf8',
    env: {
      ...process.env,
      ...extraEnv,
    },
  });
}

// 默认 dry-run：构建目标为全部三个前端，且统一从单一真源（环境变量 / backend/.env）读取
{
  const result = run(['--dry-run']);
  assert.equal(result.status, 0, result.stderr);
  assert.match(result.stdout, /API base: https:\/\/api\.example\.com\/api/);
  assert.match(result.stdout, /WWW: https:\/\/www\.example\.com \(base \/\)/);
  assert.match(result.stdout, /Console: https:\/\/console\.example\.com \(base \/\)/);
  assert.match(result.stdout, /Admin: https:\/\/admin\.example\.com \(base \/\)/);
  assert.match(result.stdout, /构建目标: admin, www, console/);
}

// --print-env 导出统一的 VITE_* 变量供外部部署入口复用
{
  const result = run(['--print-env']);
  assert.equal(result.status, 0, result.stderr);
  assert.equal(
    result.stdout.trim(),
    [
      'VITE_API_BASE_URL=https://api.example.com/api',
      'VITE_PUBLIC_SITE_URL=https://www.example.com',
      'VITE_CONSOLE_SITE_URL=https://console.example.com',
      'VITE_SESSION_COOKIE_DOMAIN=.example.com',
    ].join('\n'),
  );
}

// 单域名子路径部署：API 与官网同源，控制台与管理端使用独立子路径
{
  const result = run(['--dry-run'], {
    APP_URL: 'https://single.example.com',
    FRONTEND_URL: 'https://single.example.com',
    CLIENT_CONSOLE_URL: 'https://single.example.com/console',
    ADMIN_URL: 'https://single.example.com/admin',
    CLIENT_SESSION_COOKIE_DOMAIN: '',
  });
  assert.equal(result.status, 0, result.stderr);
  assert.match(result.stdout, /API base: https:\/\/single\.example\.com\/api/);
  assert.match(result.stdout, /Console: https:\/\/single\.example\.com\/console \(base \/console\/\)/);
  assert.match(result.stdout, /Admin: https:\/\/single\.example\.com\/admin \(base \/admin\/\)/);
  assert.match(result.stdout, /API 与官网同源/);
}

// --target 逐个
for (const target of ['admin', 'www', 'console']) {
  const result = run(['--dry-run', '--target', target]);
  assert.equal(result.status, 0, result.stderr);
  assert.match(result.stdout, new RegExp(`构建目标: ${target}`));
}

// 显式传入空串覆盖 CLIENT_SESSION_COOKIE_DOMAIN 时不回退读 backend/.env
{
  const result = run(['--print-env'], {
    ...defaultSiteEnv,
    CLIENT_SESSION_COOKIE_DOMAIN: '',
  });
  assert.equal(result.status, 0, result.stderr);
  assert.match(result.stdout, /^VITE_SESSION_COOKIE_DOMAIN=$/m);
}

// APP_URL 携带子路径（如 /api）时拒绝构建，避免拼出 /api/api
{
  const result = run(['--dry-run'], {
    ...defaultSiteEnv,
    APP_URL: 'https://api.example.com/api',
  });
  assert.notEqual(result.status, 0);
  assert.match(result.stderr, /APP_URL 必须是无路径根地址/);
}

// 官网与控制台同源但控制台无子路径时拒绝构建（对齐 www vite.config.js 守卫）
{
  const result = run(['--dry-run'], {
    APP_URL: 'https://single.example.com',
    FRONTEND_URL: 'https://single.example.com/www',
    CLIENT_CONSOLE_URL: 'https://single.example.com',
    ADMIN_URL: 'https://single.example.com/admin',
    CLIENT_SESSION_COOKIE_DOMAIN: '',
  });
  assert.notEqual(result.status, 0);
  assert.match(result.stderr, /同源.*没有子路径/);
}

// 三个前端地址重复时拒绝构建
{
  const result = run(['--dry-run'], {
    ...defaultSiteEnv,
    CLIENT_CONSOLE_URL: 'https://www.example.com',
  });
  assert.notEqual(result.status, 0);
  assert.match(result.stderr, /必须为互不相同的地址/);
}

// 四个公开地址协议不一致（含 APP_URL 与前端不一致）时拒绝构建
{
  const result = run(['--dry-run'], {
    ...defaultSiteEnv,
    APP_URL: 'http://api.example.com',
  });
  assert.notEqual(result.status, 0);
  assert.match(result.stderr, /必须使用同一协议/);
}

// 路径含非法字符或查询串时拒绝构建
{
  const result = run(['--dry-run'], {
    ...defaultSiteEnv,
    CLIENT_CONSOLE_URL: 'https://example.com/console?a=1',
  });
  assert.notEqual(result.status, 0);
  assert.match(result.stderr, /无账号信息、无查询串/);
}

// 非法 --target 报错
{
  const result = run(['--dry-run', '--target', 'unknown']);
  assert.notEqual(result.status, 0);
  assert.match(result.stderr, /--target 只能是 all、admin、www 或 console/);
}

// 不支持的参数报错（如已废弃的 --env / --docker）
for (const flag of ['--env', '--docker']) {
  const result = run(['--dry-run', flag]);
  assert.notEqual(result.status, 0);
  assert.match(result.stderr, /不支持的参数/);
}

console.log('frontend build configuration tests passed');

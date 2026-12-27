#!/usr/bin/env node
/**
 * 架构约束检查：把「写在 AGENTS.md 里靠人记」的硬规则变成程序判定。
 *
 * 设计原则：
 *   - 只检**客观可判**的项，不猜意图；误报会让人关掉检查，比没有检查更糟。
 *   - 每条规则独立、报错信息带文件与行号，能直接定位。
 *   - 全部是静态扫描，不连数据库、不启动框架，秒级完成。
 *
 * 用法：
 *   node backend/scripts/check_architecture.mjs
 *   node backend/scripts/check_architecture.mjs --changed              # 额外检查工作区「前端改动要带 e2e」
 *   node backend/scripts/check_architecture.mjs --changed-base=<sha>   # 基于 git diff <sha> HEAD 检查
 *   node backend/scripts/check_architecture.mjs --json
 */

import { execFileSync } from 'node:child_process';
import { existsSync, readFileSync, readdirSync, statSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const scriptDir = path.dirname(fileURLToPath(import.meta.url));
const defaultRoot = path.resolve(scriptDir, '../..');

// ARCH_CHECK_SCAN_ROOT 供自测使用：扫一个临时沙箱而不是整个仓库。
// 设了它就不再依赖 git（沙箱里没有索引），改用目录遍历。
const scanRootEnv = (process.env.ARCH_CHECK_SCAN_ROOT ?? '').trim();
const sandboxMode = scanRootEnv !== '';
const root = sandboxMode ? path.resolve(scanRootEnv) : defaultRoot;
process.chdir(root);

/** 沙箱模式下的递归文件列表（相对 root，正斜杠） */
function walkFiles(dir = '.', out = []) {
  for (const entry of readdirSync(path.join(root, dir), { withFileTypes: true })) {
    if (['node_modules', 'vendor', 'dist', '.git'].includes(entry.name)) continue;
    const relative = dir === '.' ? entry.name : `${dir}/${entry.name}`;
    if (entry.isDirectory()) {
      walkFiles(relative, out);
    } else {
      out.push(relative);
    }
  }

  return out;
}

const sandboxFiles = sandboxMode ? walkFiles() : null;

const jsonOutput = process.argv.includes('--json');
const violations = [];

function report(rule, file, line, message) {
  violations.push({ rule, file, line, message });
}

function normalizeRepoPath(file) {
  const normalized = file.replaceAll('\\', '/');
  if (sandboxMode && !normalized.startsWith('backend/')) {
    if (/^(?:app|database|plugins|config|routes|tests)\//.test(normalized)) {
      return `backend/${normalized}`;
    }
  }
  return normalized;
}

function trackedFiles(pathspec = []) {
  if (sandboxMode) {
    // 沙箱根就是 backend/，规则里的 pathspec 却写的是 `backend/app/...`：
    // 去掉这个前缀才能对上，否则沙箱里所有路径都匹配不到（自测会全绿但检查无效）。
    const prefixes = pathspec.map((prefix) => prefix.replace(/^backend\//, '').replace(/\/$/, ''));

    return sandboxFiles.filter((file) =>
      prefixes.length === 0 ? true : prefixes.some((prefix) => file === prefix || file.startsWith(`${prefix}/`)),
    );
  }

  try {
    return execFileSync(
      'git',
      ['-c', 'core.quotePath=false', 'ls-files', '--cached', '--others', '--exclude-standard', '--', ...pathspec],
      {
        cwd: root,
        encoding: 'utf8',
        stdio: ['ignore', 'pipe', 'pipe'],
      },
    )
      .split(/\r?\n/)
      .filter((file) => file !== '' && existsSync(path.join(root, file)));
  } catch {
    return [];
  }
}

function read(file) {
  return readFileSync(path.join(root, file), 'utf8');
}

function lines(file) {
  return read(file).split(/\r?\n/);
}

function lineNumberAt(text, index) {
  let line = 1;
  for (let cursor = 0; cursor < index; cursor += 1) {
    if (text.charCodeAt(cursor) === 10) {
      line += 1;
    }
  }
  return line;
}

function phpHeredocLabel(text) {
  return /<<<[ \t]*(['"]?)([A-Za-z_][A-Za-z0-9_]*)\1[ \t]*$/.exec(text)?.[2] ?? null;
}

function phpHeredocEnds(text, label) {
  return new RegExp(`^[ \t]*${label}(?![A-Za-z0-9_])`).test(text);
}

/**
 * 剥离 PHP 注释（//、# 非注解、/* ... *\/）但保留换行符以维持精确行号，
 * 同时跳过单双引号字符串字面量内的伪注释符号（如 https://...）。
 */
function stripPhpCommentsPreservingLines(source) {
  let out = '';
  let quote = null;
  let escaped = false;
  let inLineComment = false;
  let inBlockComment = false;

  for (let i = 0; i < source.length; i += 1) {
    const ch = source[i];
    const next = source[i + 1] ?? '';

    if (inLineComment) {
      if (ch === '\n' || ch === '\r') {
        inLineComment = false;
        out += ch;
      } else {
        out += ' ';
      }
      continue;
    }

    if (inBlockComment) {
      if (ch === '*' && next === '/') {
        inBlockComment = false;
        out += '  ';
        i += 1;
      } else if (ch === '\n' || ch === '\r') {
        out += ch;
      } else {
        out += ' ';
      }
      continue;
    }

    if (quote !== null) {
      out += ch;
      if (escaped) {
        escaped = false;
      } else if (ch === '\\') {
        escaped = true;
      } else if (ch === quote) {
        quote = null;
      }
      continue;
    }

    if (ch === '<' && source.startsWith('<<<', i)) {
      const remaining = source.slice(i);
      const openingLine = /^[^\r\n]*/.exec(remaining)[0];
      const label = phpHeredocLabel(openingLine);
      if (label !== null) {
        const end = new RegExp(`^[ \t]*${label}(?![A-Za-z0-9_])`, 'm').exec(remaining);
        const length = end === null ? remaining.length : end.index + end[0].length;
        out += remaining.slice(0, length);
        i += length - 1;
        continue;
      }
    }

    if (ch === "'" || ch === '"') {
      quote = ch;
      out += ch;
      continue;
    }

    if (ch === '/' && next === '/') {
      inLineComment = true;
      out += '  ';
      i += 1;
      continue;
    }

    if (ch === '#' && next !== '[') {
      inLineComment = true;
      out += ' ';
      continue;
    }

    if (ch === '/' && next === '*') {
      inBlockComment = true;
      out += '  ';
      i += 1;
      continue;
    }

    out += ch;
  }

  return out;
}

/**
 * 剥离 SQL 注释（-- 、#、/* ... *\/ 非 MySQL 条件注释），保留换行。
 */
function stripSqlCommentsPreservingLines(source) {
  return source
    .replace(/\/\*![\s\S]*?\*\//g, (m) => m)
    .replace(/\/\*[\s\S]*?\*\//g, (m) => m.replace(/[^\r\n]/g, ' '))
    .split(/\r?\n/)
    .map((line) => {
      const trimmed = line.trim();
      if (trimmed.startsWith('--') || trimmed.startsWith('#')) {
        return '';
      }
      return line;
    })
    .join('\n');
}

function isTestOrFixtureFile(file) {
  const normalized = file.replaceAll('\\', '/').toLowerCase();
  return (
    normalized.startsWith('backend/tests/') ||
    normalized.startsWith('tests/') ||
    normalized.includes('/tests/') ||
    normalized.includes('/fixtures/') ||
    /\.(?:spec|test)\.[cm]?[jt]sx?$/.test(path.posix.basename(normalized))
  );
}

/**
 * 只取某个方法体内的行（用于区分 up() 与 down()）。
 * 返回 [{ line, text }]，line 是 1 基行号。
 */
function methodBody(file, methodName, commentStrippedText = null) {
  const all = (commentStrippedText ?? read(file)).split(/\r?\n/);
  const startIndex = all.findIndex((text) => new RegExp(`function\\s+${methodName}\\s*\\(`).test(text));
  if (startIndex === -1) return [];

  const body = [];
  let depth = 0;
  let started = false;
  let heredoc = null;
  let quote = null;

  for (let i = startIndex; i < all.length; i += 1) {
    const text = all[i];

    // 遇到下一个方法声明且已闭合，说明当前方法体结束（防止单行写法把后一个方法吞进来）
    if (i > startIndex && started && depth <= 0 && /function\s+\w+\s*\(/.test(text)) break;

    body.push({ line: i + 1, text });

    let syntax = text;
    if (heredoc !== null) {
      if (!phpHeredocEnds(text, heredoc)) continue;
      syntax = text.trimStart().slice(heredoc.length);
      heredoc = null;
    }

    for (let cursor = 0; cursor < syntax.length; cursor += 1) {
      const char = syntax[cursor];
      if (quote !== null) {
        if (char === '\\') cursor += 1;
        else if (char === quote) quote = null;
        continue;
      }
      if (char === "'" || char === '"') {
        quote = char;
      } else if (char === '<' && syntax.startsWith('<<<', cursor)) {
        heredoc = phpHeredocLabel(syntax.slice(cursor));
        if (heredoc !== null) break;
      } else if (char === '{') {
        depth += 1;
        started = true;
      } else if (char === '}') {
        depth -= 1;
      }
    }

    // 单行方法（`function up(): void { ... }`）在同一行就闭合了：
    // 直接把这一行作为完整方法体返回，不要继续吃后面的 down()。
    if (started && depth <= 0) break;
  }

  return body;
}

// ---------------------------------------------------------------------------
// 规则 1：控制器保持薄层，禁止直接 Http::* / GuzzleHttp / cURL 调上游
// ---------------------------------------------------------------------------
for (const file of trackedFiles(['backend/app/Http/Controllers'])) {
  if (!file.endsWith('.php')) continue;
  const cleaned = stripPhpCommentsPreservingLines(read(file));
  cleaned.split(/\r?\n/).forEach((text, index) => {
    if (
      /^\s*use\s+(?:Illuminate\\Support\\Facades\\Http|GuzzleHttp\\)\b/.test(text) ||
      /\bHttp::(get|post|put|patch|delete|head|send|pool|withHeaders|withToken|withOptions|asForm|asJson|baseUrl|timeout|acceptJson|retry)\b/.test(
        text,
      ) ||
      /\bnew\s+(?:\\)?GuzzleHttp\\Client\b/.test(text) ||
      /(?<!->)(?<!::)(?<!function\s)(?<!new\s)\bcurl_(?:init|exec|multi_init)\s*\(/.test(text)
    ) {
      report(
        'controller-thin-layer',
        file,
        index + 1,
        '控制器不得直接调用 Http::* / GuzzleHttp / cURL，上游调用应进入 Service/Driver/插件',
      );
    }
  });
}

// ---------------------------------------------------------------------------
// 规则 2：Payment 记录不物理删除（覆盖跨行链式调用）
// ---------------------------------------------------------------------------
const PAYMENT_DELETE_PATTERNS = [
  /\bPayment::[^;{}]*?->\s*(?:delete|forceDelete)\s*\(/g,
  /->\s*payments?\s*\(\s*\)\s*->\s*(?:delete|forceDelete)\s*\(/g,
  /\bDB::table\s*\(\s*['"]payments['"]\s*\)\s*->(?:[^;{}]*?->)?\s*delete\s*\(/g,
];

for (const file of trackedFiles(['backend/app', 'backend/plugins'])) {
  if (!file.endsWith('.php') || isTestOrFixtureFile(file)) continue;
  const cleaned = stripPhpCommentsPreservingLines(read(file));
  for (const pattern of PAYMENT_DELETE_PATTERNS) {
    pattern.lastIndex = 0;
    let match;
    while ((match = pattern.exec(cleaned)) !== null) {
      report('payment-no-hard-delete', file, lineNumberAt(cleaned, match.index), 'Payment 记录不得物理删除，只能改状态');
    }
  }
}

// ---------------------------------------------------------------------------
// 规则 3：迁移只新增，不删表/列/索引/重命名，且插件目录禁止新迁移
//
// 只看 up()：down() 里回滚 drop 是 Laravel 迁移的合法写法，不是违规。
// 仅精确白名单登记历史既定存量文件，取消按文件名关键词的通配豁免。
// ---------------------------------------------------------------------------
const MIGRATION_GRANDFATHERED_FILES = new Set([
  'backend/database/migrations/2026_08_12_000001_change_schedule_task_runs_tick_foreign_to_null_on_delete.php',
  'backend/database/migrations/2026_08_13_234137_cleanup_redundant_database_indexes.php',
  'backend/database/migrations/2026_08_14_000001_drop_product_groups_compatibility_table.php',
  'backend/database/migrations/2026_08_20_150000_add_ticket_delivery_rule_uniqueness.php',
  'backend/database/migrations/2026_10_10_000001_rename_user_coupons_uid_to_coupon_code.php',
]);

const PLUGIN_MIGRATION_GRANDFATHERED_FILES = new Set([
  'backend/plugins/addons/zjmf_bridge/database/migrations/2026_07_11_000001_create_agent_applications_table.php',
  'backend/plugins/addons/zjmf_bridge/database/migrations/2026_07_11_000002_add_api_key_to_agent_applications.php',
]);

const pluginMigrationFiles = trackedFiles(['backend/plugins']).filter(
  (file) => file.endsWith('.php') && /(?:^|\/)database\/migrations\//.test(file),
);

for (const file of pluginMigrationFiles) {
  const normalized = normalizeRepoPath(file);
  if (!PLUGIN_MIGRATION_GRANDFATHERED_FILES.has(normalized)) {
    report(
      'migration-additive-only',
      file,
      1,
      '插件目录禁止新增或保留非白名单迁移文件，数据库变更必须收敛到 backend/database/migrations/',
    );
  }
}

const migrationCandidates = [
  ...trackedFiles(['backend/database/migrations']).filter((file) => file.endsWith('.php')),
  ...pluginMigrationFiles,
];

for (const file of migrationCandidates) {
  const normalized = normalizeRepoPath(file);
  if (MIGRATION_GRANDFATHERED_FILES.has(normalized)) continue;

  const cleaned = stripPhpCommentsPreservingLines(read(file));
  const upBody = methodBody(file, 'up', cleaned);
  if (upBody.length === 0) continue;

  for (const { line, text } of upBody) {
    if (
      /\$table->drop(Column|Columns|Table|Index|Unique|Foreign|Primary|Morphs|Timestamps|SoftDeletes)\s*\(|Schema::drop(IfExists)?\s*\(|->drop(Column|Columns|Index|Unique|Foreign|Primary|Morphs|Timestamps|SoftDeletes)\s*\(/.test(
        text,
      )
    ) {
      report('migration-additive-only', file, line, '迁移的 up() 只允许新增，禁止删表/删列/删索引');
    }

    if (/->\s*rename(?:Column|Index)\s*\(|Schema::rename\s*\(/.test(text)) {
      report('migration-additive-only', file, line, '迁移的 up() 禁止 renameColumn/renameIndex/Schema::rename');
    }
  }

  const upJoined = upBody.map((entry) => entry.text).join('\n');
  const rawSqlCall = /\bDB::(?:statement|unprepared)\s*\(/gi;
  const destructiveDdl = /\b(?:DROP\s+(?:TABLE|COLUMN|INDEX|KEY|FOREIGN\s+KEY)|ALTER\s+TABLE\b[\s\S]*?\b(?:DROP|CHANGE|RENAME))\b/i;
  for (const call of upJoined.matchAll(rawSqlCall)) {
    const offsetLines = upJoined.slice(0, call.index).split(/\r?\n/).length - 1;
    const hitLine = upBody[offsetLines]?.line ?? upBody[0].line;
    const input = upJoined.slice(call.index + call[0].length).trimStart();
    const label = phpHeredocLabel(input.split(/\r?\n/, 1)[0]);
    const body = label === null ? null : new RegExp(`^[ \t]*${label}(?![A-Za-z0-9_])`, 'm').exec(input);
    const literal = body === null
      ? /^(?:"(?:[^"\\]|\\[\s\S])*"|'(?:[^'\\]|\\[\s\S])*')(?=\s*[,\)])/.exec(input)?.[0]
      : input.slice(0, body.index);
    if (literal === undefined) {
      report('migration-additive-only', file, hitLine, '迁移的 up() 必须使用迁移构造器或可静态检查的 SQL 字面量');
    } else if (destructiveDdl.test(stripSqlCommentsPreservingLines(literal))) {
      report('migration-additive-only', file, hitLine, '迁移的 up() 禁止通过 DB::statement/unprepared 执行 DROP/CHANGE/RENAME');
    }
  }

}

// ---------------------------------------------------------------------------
// 规则 4：SQL 兼容 MySQL 5.7，禁用 8.0 专属语法与裸 timestamp 列
// ---------------------------------------------------------------------------
const TIMESTAMP_BARE_GRANDFATHERED_FILES = new Set([
  'backend/database/migrations/2026_08_20_160000_create_ticket_upstream_delivery_logs.php',
  'backend/database/migrations/2026_08_24_000002_create_api_key_usage_logs_table.php',
]);

const sqlFiles = trackedFiles(['backend/database', 'backend/app', 'backend/plugins']).filter(
  (file) => (file.endsWith('.sql') || file.endsWith('.php')) && !isTestOrFixtureFile(file),
);

for (const file of sqlFiles) {
  const raw = read(file);
  const cleaned = file.endsWith('.php')
    ? stripPhpCommentsPreservingLines(raw)
    : stripSqlCommentsPreservingLines(raw);
  const all = cleaned.split(/\r?\n/);

  all.forEach((text, index) => {
    const trimmed = text.trim();
    if (trimmed === '') return;

    // 窗口函数：直接检查非注释代码行中的 SQL OVER (PARTITION BY / ORDER BY)
    if (/\bover\s*\(\s*(?:partition\s+by|order\s+by)\b/i.test(text)) {
      report('mysql57-compatible', file, index + 1, '使用了窗口函数 OVER (...)，MySQL 5.7 不支持');
    }

    // CTE：语句以 WITH 开头且形如 WITH name AS ( ... SELECT ...
    if (/^\s*(?:with|,)\s+[a-z_][a-z0-9_]*\s+as\s*\(/i.test(text) && /\bselect\b/i.test(all.slice(index, index + 6).join(' '))) {
      report('mysql57-compatible', file, index + 1, '使用了 CTE (WITH ... AS)，MySQL 5.7 不支持');
    }

    if (/\b(?:JSON_TABLE|JSON_OVERLAPS|REGEXP_LIKE)\s*\(/i.test(text)) {
      report('mysql57-compatible', file, index + 1, '使用了 MySQL 8.0 专属函数（JSON_TABLE/JSON_OVERLAPS/REGEXP_LIKE），MySQL 5.7 不支持');
    }

    if (/\bFOR\s+SHARE\b/i.test(text)) {
      report('mysql57-compatible', file, index + 1, '使用了 MySQL 8.0 语法 FOR SHARE（5.7 请改用 LOCK IN SHARE MODE）');
    }

    if (/\b(?:SKIP\s+LOCKED|NOWAIT)\b/i.test(text)) {
      report('mysql57-compatible', file, index + 1, '使用了 MySQL 8.0 锁子句 SKIP LOCKED/NOWAIT，MySQL 5.7 不支持');
    }

    if (/\butf8mb4_0900_/i.test(text)) {
      report('mysql57-compatible', file, index + 1, '使用了 MySQL 8.0 专属排序规则 utf8mb4_0900_*（5.7 请用 utf8mb4_unicode_ci）');
    }
  });

  // 迁移文件裸 ->timestamp(...) 检查（不含 nullable / useCurrent / default）
  if (
    file.endsWith('.php') &&
    /(?:^|\/)database\/migrations\//.test(file) &&
    !TIMESTAMP_BARE_GRANDFATHERED_FILES.has(normalizeRepoPath(file))
  ) {
    const stmtPattern = /->timestamp\s*\([^;]*;/g;
    let stmtMatch;
    while ((stmtMatch = stmtPattern.exec(cleaned)) !== null) {
      if (!/->\s*(?:nullable|useCurrent|default)\s*\(/.test(stmtMatch[0])) {
        report(
          'mysql57-compatible',
          file,
          lineNumberAt(cleaned, stmtMatch.index),
          '迁移中的 ->timestamp() 必须显式指定 ->nullable()、->useCurrent() 或 ->default(...)，以兼容 MySQL 5.7',
        );
      }
    }
  }
}

// ---------------------------------------------------------------------------
// 规则 5：插件边界——插件目录外不得出现以插件名命名的实现类
// ---------------------------------------------------------------------------
const pluginsDir = path.join(root, sandboxMode ? 'plugins' : 'backend/plugins');
const pluginNames = existsSync(pluginsDir)
  ? readdirSync(pluginsDir, { withFileTypes: true })
      .filter((entry) => entry.isDirectory())
      .flatMap((domain) => {
        const domainPath = path.join(pluginsDir, domain.name);
        return readdirSync(domainPath, { withFileTypes: true })
          .filter((entry) => entry.isDirectory())
          .map((entry) => entry.name);
      })
  : [];

for (const file of trackedFiles(['backend/app'])) {
  if (!file.endsWith('.php')) continue;
  // 类名与 slug 都归一化掉 - 和 _，否则 zjmf_finance 永远匹配不上 ZjmfFinance
  const base = path.basename(file, '.php').replaceAll('-', '').replaceAll('_', '').toLowerCase();
  for (const slug of pluginNames) {
    const normalized = slug.replaceAll('-', '').replaceAll('_', '').toLowerCase();
    // 只报完全同名：`XxxService`/`XxxDriver` 在 app 层常是合法适配层，误报率高
    if (base === normalized) {
      report('plugin-logic-boundary', file, 1, `插件 ${slug} 的专属逻辑应放在 backend/plugins/ 内`);
    }
  }
}

// ---------------------------------------------------------------------------
// 规则 6：前端不得混用 UI 框架
// ---------------------------------------------------------------------------
const UI_FRAMEWORK = {
  'frontend-admin-v3': { allowed: ['tdesign-vue-next'], forbidden: ['element-plus', 'ant-design-vue', 'naive-ui'] },
  'frontend-user-v4-console': { allowed: ['tdesign-vue-next'], forbidden: ['element-plus', 'ant-design-vue', 'naive-ui'] },
  'frontend-user-v3-www': { allowed: ['element-plus'], forbidden: ['tdesign-vue-next', 'ant-design-vue', 'naive-ui'] },
};

for (const [app, rule] of Object.entries(UI_FRAMEWORK)) {
  const manifestPath = path.join(root, app, 'package.json');
  if (!existsSync(manifestPath)) continue;
  const manifest = JSON.parse(readFileSync(manifestPath, 'utf8'));
  const deps = { ...(manifest.dependencies ?? {}), ...(manifest.devDependencies ?? {}) };
  for (const forbidden of rule.forbidden) {
    if (deps[forbidden]) {
      report('ui-framework-consistency', `${app}/package.json`, 1, `${app} 不应依赖 ${forbidden}（应使用 ${rule.allowed.join('/')}）`);
    }
  }
}

// ---------------------------------------------------------------------------
// 规则 7：自动生成物不得手工编辑（必须带「自动生成」标记）
// ---------------------------------------------------------------------------
for (const [file, marker] of [
  ['docs/develop/database.md', '自动生成'],
  ['docs/develop/api/backend-api-catalog.md', '自动生成'],
]) {
  if (!existsSync(path.join(root, file))) continue;
  const head = read(file).slice(0, 2000);
  if (!head.includes(marker)) {
    report('generated-doc-marker', file, 1, '自动生成文档缺少「自动生成」标记，可能被手工改写');
  }
}

// ---------------------------------------------------------------------------
// 规则 8：大文档必须带「不要通读」提示
// ---------------------------------------------------------------------------
const LARGE_DOC_THRESHOLD = 64 * 1024;
const largeDocCandidates = sandboxMode
  ? sandboxFiles.filter((file) => file.startsWith('docs/') && file.endsWith('.md'))
  : trackedFiles(['docs']).filter((file) => file.endsWith('.md'));

for (const file of largeDocCandidates) {
  if (/^docs\/(en|zh-tw|zh-hk)\//.test(file)) continue;

  let size = 0;
  try {
    size = statSync(path.join(root, file)).size;
  } catch {
    continue;
  }
  if (size < LARGE_DOC_THRESHOLD) continue;

  const head = read(file).slice(0, 3000);
  if (!head.includes('不要通读')) {
    report(
      'large-doc-needs-ai-notice',
      file,
      1,
      `文档 ${Math.round(size / 1024)}KB 但开头没有「不要通读」提示，AI 通读会吃掉大量上下文`,
    );
  }
}

// ---------------------------------------------------------------------------
// 规则 10：AGENTS.md 里的文档引用必须真实存在
// ---------------------------------------------------------------------------
if (existsSync(path.join(root, 'AGENTS.md'))) {
  const agents = read('AGENTS.md');
  const linkMatches = [...agents.matchAll(/\]\((docs\/[^)#\s]+)(?:#[^)]*)?\)/g)];

  for (const match of linkMatches) {
    const target = match[1];
    if (!existsSync(path.join(root, target))) {
      const line = agents.slice(0, match.index).split(/\r?\n/).length;
      report('agents-doc-link-valid', 'AGENTS.md', line, `引用的文档不存在：${target}`);
    }
  }
}

// ---------------------------------------------------------------------------
// 规则 11：静态安全门禁（把 docs/develop/security.md 第 8 节可机判的项固化为硬规则）
// ---------------------------------------------------------------------------
function stripPhpInlineComments(line) {
  const trimmed = line.trim();
  if (
    trimmed === '' ||
    trimmed.startsWith('//') ||
    trimmed.startsWith('*') ||
    (trimmed.startsWith('#') && !trimmed.startsWith('#['))
  ) {
    return '';
  }

  const withoutInlineBlock = trimmed.replace(/\/\*[\s\S]*?\*\//g, '').trim();
  if (withoutInlineBlock === '' || withoutInlineBlock.startsWith('/*')) {
    return '';
  }

  return withoutInlineBlock;
}

/**
 * 从给定位置（指向左括号 `(`）提取逗号分隔的顶层调用参数列表。
 */
function extractCallArgs(source, openParenIndex) {
  const args = [];
  let depth = 0;
  let quote = null;
  let escaped = false;
  let current = '';

  for (let i = openParenIndex; i < source.length; i += 1) {
    const ch = source[i];

    if (quote !== null) {
      current += ch;
      if (escaped) {
        escaped = false;
      } else if (ch === '\\') {
        escaped = true;
      } else if (ch === quote) {
        quote = null;
      }
      continue;
    }

    if (ch === "'" || ch === '"') {
      quote = ch;
      if (depth > 0) current += ch;
      continue;
    }

    if (ch === '(' || ch === '[' || ch === '{') {
      if (depth > 0) current += ch;
      depth += 1;
      continue;
    }

    if (ch === ')' || ch === ']' || ch === '}') {
      depth -= 1;
      if (depth === 0) {
        args.push(current.trim());
        return args;
      }
      current += ch;
      continue;
    }

    if (ch === ',' && depth === 1) {
      args.push(current.trim());
      current = '';
      continue;
    }

    if (depth > 0) {
      current += ch;
    }
  }

  return null;
}

function isUnsafeHmacKeyExpr(keyArg) {
  if (!keyArg) return true;
  let expr = keyArg.trim();
  while (expr.startsWith('(') && expr.endsWith(')')) {
    const inner = expr.slice(1, -1).trim();
    if (inner === '') break;
    expr = inner;
  }

  if (/^['"]\s*['"]$/.test(expr)) {
    return true;
  }

  if (/^(?:\(\s*string\s*\)\s*)?(?:trim\s*\(\s*)?(?:\(\s*string\s*\)\s*)?\(?\s*(?:config|env)\s*\(/i.test(expr)) {
    return true;
  }

  return false;
}

function isStrictSignatureVar(varName) {
  const raw = varName.replace(/^\$/, '');
  if (/(?:Type|Version|Name|Method|Algo|Alg|Mode|Header|Key|Secret|Field|Source|Payload|Url|Path|Prefix|Format|Status|Error|Message|Reason|Id|No)$/i.test(raw)) {
    return false;
  }
  return (
    /^(?:(?:expected|actual|provided|computed|calculated|received|request|raw|valid|local|remote)_?)?(?:sign|signature|hmac|digest|mac)$/i.test(
      raw,
    ) || /(?:Sign|Signature|Hmac|Digest|Mac)$/.test(raw)
  );
}

function isCompareCounterpartVar(varName) {
  const raw = varName.replace(/^\$/, '');
  return isStrictSignatureVar(varName) || /^(?:expected|actual|provided|computed|calculated)(?:_?hash)?$/i.test(raw);
}

// docs/develop/security.md 第 6 节登记的唯一 CLI 守护进程命令（参数均经过 escapeshellarg/%d 严格转义）
const EXEC_POPEN_GRANDFATHERED_FILES = new Set([
  'backend/app/Console/Commands/VncRelayEnsureCommand.php',
]);

for (const file of trackedFiles(['backend/app', 'backend/plugins'])) {
  if (!file.endsWith('.php') || isTestOrFixtureFile(file)) continue;

  const cleaned = stripPhpCommentsPreservingLines(read(file));
  const all = cleaned.split(/\r?\n/);
  const normalized = normalizeRepoPath(file);

  all.forEach((text, index) => {
    const trimmed = stripPhpInlineComments(text);
    if (trimmed === '') return;

    const dangerousMatch = trimmed.match(
      /(?<!->)(?<!::)(?<!function\s)(?<!new\s)\b(eval|assert|create_function|system|passthru|shell_exec|proc_open|exec|popen|pcntl_exec)\s*\(/i,
    );
    if (dangerousMatch) {
      const fnName = dangerousMatch[1].toLowerCase();
      const grandfathered =
        (fnName === 'exec' || fnName === 'popen') && EXEC_POPEN_GRANDFATHERED_FILES.has(normalized);
      if (!grandfathered) {
        report(
          'security-no-dangerous-functions',
          file,
          index + 1,
          `禁止调用危险函数 ${dangerousMatch[1]}()（见 docs/develop/security.md 第 6 节）`,
        );
      }
    }

    const unserializeMatch = /(?<!->)(?<!::)(?<!function\s)(?<!new\s)\bunserialize\s*\(/i.exec(trimmed);
    if (unserializeMatch) {
      const unserializeWindow = [trimmed, ...all.slice(index + 1, index + 6).map((l) => stripPhpInlineComments(l))].join(' ');
      const openIdx = unserializeWindow.indexOf('(', unserializeMatch.index);
      const args = openIdx >= 0 ? extractCallArgs(unserializeWindow, openIdx) : null;
      const optionsArg = args && args.length >= 2 ? args[1] : '';
      const hasStrictAllowedClasses = /['"]allowed_classes['"]\s*=>\s*(?:false|\[[^\]]*\])/i.test(optionsArg);
      if (!hasStrictAllowedClasses) {
        report(
          'security-no-dangerous-functions',
          file,
          index + 1,
          "unserialize() 必须显式传入 ['allowed_classes' => false] 或明确类白名单数组",
        );
      }
    }

    for (const cmpMatch of trimmed.matchAll(/(\$[A-Za-z_][A-Za-z0-9_]*)\s*(?:===?|!==?)\s*(\$[A-Za-z_][A-Za-z0-9_]*)/g)) {
      const left = cmpMatch[1];
      const right = cmpMatch[2];
      const hit =
        (isStrictSignatureVar(left) && isCompareCounterpartVar(right)) ||
        (isStrictSignatureVar(right) && isCompareCounterpartVar(left));
      if (hit) {
        report(
          'security-no-non-constant-time-signature-compare',
          file,
          index + 1,
          `签名/HMAC 比对（${left} vs ${right}）必须使用 hash_equals()，禁止 == / ===`,
        );
      }
    }

    const directHmacComparison = trimmed.match(/(?:===?|!==?)\s*\bhash_hmac\s*\(/i);
    if (directHmacComparison) {
      report(
        'security-no-non-constant-time-signature-compare',
        file,
        index + 1,
        'HMAC 比对必须使用 hash_equals()，禁止直接与 hash_hmac() 的返回值比较',
      );
    }

    const hmacMatch = /\bhash_hmac\s*\(/i.exec(trimmed);
    if (hmacMatch) {
      const hmacWindow = [trimmed, ...all.slice(index + 1, index + 8).map((l) => stripPhpInlineComments(l))].join(' ');
      const openIdx = hmacWindow.indexOf('(', hmacMatch.index);
      const args = openIdx >= 0 ? extractCallArgs(hmacWindow, openIdx) : null;
      if (args && args.length >= 3 && isUnsafeHmacKeyExpr(args[2])) {
        report(
          'security-no-empty-hmac-secret',
          file,
          index + 1,
          'hash_hmac() 禁止使用空密钥或未经空值守卫的 config()/env() 直传密钥',
        );
      }
    }
  });
}

// 插件目录禁止原始 SQL（docs/develop/security.md 第 5 节：全仓基线为 0）
// 以及插件出站 HTTP/cURL 请求必须经过 OutboundEndpointPolicy（固定官方端点与委托传输层除外）
const PLUGIN_OUTBOUND_ALLOWLIST = new Set([
  'backend/plugins/servers/zjmf_finance/lib/ZjmfFinanceTransport.php',
  'backend/plugins/gateways/ali_pay/lib/AlipayClient.php',
  'backend/plugins/captcha/geetest/lib/GeetestCaptchaService.php',
  'backend/plugins/captcha/turnstile/lib/TurnstileCaptchaService.php',
  'backend/plugins/sms/aliyun/lib/AliyunSmsClient.php',
]);

for (const file of trackedFiles(['backend/plugins'])) {
  if (!file.endsWith('.php') || isTestOrFixtureFile(file)) continue;
  const raw = read(file);
  const cleaned = stripPhpCommentsPreservingLines(raw);
  const normalized = normalizeRepoPath(file);

  let usesDirectHttp = false;
  let firstHttpLine = 0;

  cleaned.split(/\r?\n/).forEach((text, index) => {
    const trimmed = stripPhpInlineComments(text);
    if (trimmed === '') return;

    if (/\bDB::(raw|statement|unprepared)\s*\(|->(whereRaw|orWhereRaw|selectRaw|havingRaw|orHavingRaw|orderByRaw|groupByRaw|fromRaw)\s*\(/i.test(trimmed)) {
      report(
        'security-no-plugin-raw-sql',
        file,
        index + 1,
        'backend/plugins/ 下禁止原始 SQL（DB::raw/statement/unprepared 与 *Raw），请使用参数化查询构造器',
      );
    }

    if (
      /\bHttp::(get|post|put|patch|delete|head|send|pool|withHeaders|withToken|withOptions|asForm|asJson|baseUrl|timeout|acceptJson|retry)\b/.test(
        trimmed,
      ) ||
      /(?<!->)(?<!::)(?<!function\s)(?<!new\s)\bcurl_init\s*\(/.test(trimmed) ||
      /\bnew\s+(?:\\)?GuzzleHttp\\Client\b/.test(trimmed)
    ) {
      if (!usesDirectHttp) {
        usesDirectHttp = true;
        firstHttpLine = index + 1;
      }
    }
  });

  if (usesDirectHttp && !PLUGIN_OUTBOUND_ALLOWLIST.has(normalized) && !/\bOutboundEndpointPolicy::/.test(cleaned)) {
    report(
      'security-plugin-outbound-policy',
      file,
      firstHttpLine,
      '插件直接发起 HTTP/cURL 出站请求必须接入 OutboundEndpointPolicy（SSRF 与出站协议约束）',
    );
  }
}

// 高置信度凭据与私钥块泄露检查
const SECRET_SCAN_EXTENSIONS = new Set([
  '.php', '.js', '.mjs', '.cjs', '.ts', '.tsx', '.vue', '.json', '.yml', '.yaml',
  '.env', '.ini', '.conf', '.sh', '.bash', '.sql', '.md', '.txt', '.pem', '.key',
]);
const HIGH_CONFIDENCE_SECRET_PATTERNS = [
  ['AWS Access Key', /\b(?:AKIA|ASIA)[A-Z0-9]{16}\b/],
  ['GitHub Token', /\bgh[pousr]_[A-Za-z0-9]{30,255}\b/],
  ['GitLab Token', /\bglpat-[A-Za-z0-9_-]{20,255}\b/],
  ['Slack Token', /\bxox[baprs]-[A-Za-z0-9-]{20,255}\b/],
  ['Stripe Live Key', /\bsk_live_[A-Za-z0-9]{20,255}\b/],
  ['Google API Key', /\bAIza[0-9A-Za-z_-]{30,255}\b/],
];
const REAL_PEM_PRIVATE_KEY_PATTERN =
  /-----BEGIN (?:RSA |EC |DSA |OPENSSH |PGP )?PRIVATE KEY-----\r?\n[A-Za-z0-9+/=]{24,}[\s\S]{0,8192}?-----END (?:RSA |EC |DSA |OPENSSH |PGP )?PRIVATE KEY-----/;

for (const file of trackedFiles([])) {
  if (isTestOrFixtureFile(file)) continue;
  const normalized = file.replaceAll('\\', '/');
  const base = path.posix.basename(normalized).toLowerCase();
  if (base === 'pnpm-lock.yaml' || base === 'composer.lock' || base === 'package-lock.json') continue;
  if (normalized === 'backend/scripts/sensitive_file_scan.mjs' || normalized === 'scripts/sensitive_file_scan.mjs') continue;

  const ext = path.posix.extname(base);
  if (!SECRET_SCAN_EXTENSIONS.has(ext) && !base.startsWith('.env')) continue;

  let content;
  try {
    const stat = statSync(path.join(root, file));
    if (!stat.isFile() || stat.size > 2 * 1024 * 1024) continue;
    content = read(file);
  } catch {
    continue;
  }

  const pemMatch = REAL_PEM_PRIVATE_KEY_PATTERN.exec(content);
  if (pemMatch) {
    const line = content.slice(0, pemMatch.index).split(/\r?\n/).length;
    report('security-no-high-confidence-secrets', file, line, '检测到疑似真实 PEM 私钥内容，禁止将私钥提交到仓库');
  }

  content.split(/\r?\n/).forEach((text, index) => {
    for (const [label, pattern] of HIGH_CONFIDENCE_SECRET_PATTERNS) {
      if (pattern.test(text)) {
        report('security-no-high-confidence-secrets', file, index + 1, `检测到疑似硬编码凭据（${label}），禁止提交到仓库`);
      }
    }
  });
}

// ---------------------------------------------------------------------------
// 规则 12：后端 app/ 与 plugins/ 所有 PHP 文件必须声明 declare(strict_types=1)
// ---------------------------------------------------------------------------
for (const file of trackedFiles(['backend/app', 'backend/plugins'])) {
  if (!file.endsWith('.php') || isTestOrFixtureFile(file)) continue;
  const content = read(file);
  if (!/\bdeclare\s*\(\s*strict_types\s*=\s*1\s*\)\s*;/.test(content)) {
    report(
      'php-strict-types',
      file,
      1,
      '后端 PHP 文件必须显式声明 declare(strict_types=1);',
    );
  }
}

// ---------------------------------------------------------------------------
// 规则 13：禁止新增对旧浮点 App\Support\Money 的引用（新代码必须使用 App\ValueObjects\Money）
// ---------------------------------------------------------------------------
const LEGACY_SUPPORT_MONEY_ALLOWLIST = new Set([
  'backend/app/Support/Money.php',
  'backend/app/Http/Resources/Site/V2/Concerns/ResolvesSiteAgentDiscount.php',
  'backend/app/Http/Resources/Site/V2/SiteProductCardResource.php',
  'backend/app/Http/Resources/Site/V2/SiteProductDetailResource.php',
  'backend/app/Models/Invoice.php',
  'backend/app/Services/Finance/AgentDiscountService.php',
  'backend/app/Services/Finance/CheckoutService.php',
  'backend/app/Services/Finance/ClientFinanceQueryService.php',
  'backend/app/Services/Order/Concerns/HandlesOrderCalculation.php',
  'backend/app/Services/ProductCatalog/ProductPricingSyncService.php',
  'backend/app/Services/Provisioning/ProvisionService.php',
  'backend/app/Services/Site/SiteProductQuoteService.php',
  'backend/app/Services/System/DashboardService.php',
  'backend/plugins/gateways/epay/lib/EpayClient.php',
]);

for (const file of trackedFiles(['backend/app', 'backend/plugins'])) {
  if (!file.endsWith('.php') || isTestOrFixtureFile(file)) continue;
  const normalized = normalizeRepoPath(file);
  if (LEGACY_SUPPORT_MONEY_ALLOWLIST.has(normalized)) continue;
  const content = read(file);
  const match = /\b(?:use\s+App\\Support\\Money\b|\\?App\\Support\\Money::)/.exec(content);
  if (match) {
    report(
      'no-new-legacy-support-money',
      file,
      lineNumberAt(content, match.index),
      '禁止新增对旧浮点 App\\Support\\Money 的引用，请改用不可变整数分值对象 App\\ValueObjects\\Money',
    );
  }
}

// ---------------------------------------------------------------------------
// 规则 9：前端改动必须带 e2e 改动（--changed 或 --changed-base=<sha> 模式）
// ---------------------------------------------------------------------------
function resolveChangedBaseArg(argv) {
  for (let i = 0; i < argv.length; i += 1) {
    const arg = argv[i];
    if (arg.startsWith('--changed-base=')) {
      return arg.slice('--changed-base='.length).trim();
    }
    if (arg === '--changed-base') {
      return (argv[i + 1] ?? '').trim();
    }
  }
  return '';
}

const changedMode = process.argv.includes('--changed');
const changedBase = resolveChangedBaseArg(process.argv.slice(2));

if (changedMode || changedBase !== '') {
  const changedSet = new Set();

  if (changedBase !== '') {
    const baseFiles = execFileSync('git', ['diff', '--name-only', changedBase, 'HEAD', '--'], {
      cwd: root,
      encoding: 'utf8',
    }).split(/\r?\n/).filter(Boolean);
    for (const file of baseFiles) changedSet.add(file.replaceAll('\\', '/'));
  }

  if (changedMode) {
    try {
      const trackedDiff = execFileSync('git', ['diff', '--name-only', 'HEAD'], { cwd: root, encoding: 'utf8' })
        .split(/\r?\n/)
        .filter(Boolean);
      for (const file of trackedDiff) changedSet.add(file.replaceAll('\\', '/'));

      const untracked = execFileSync('git', ['ls-files', '--others', '--exclude-standard'], {
        cwd: root,
        encoding: 'utf8',
      })
        .split(/\r?\n/)
        .filter(Boolean);
      for (const file of untracked) changedSet.add(file.replaceAll('\\', '/'));
    } catch {
      // ignore
    }
  }

  const changed = [...changedSet];
  const FRONTEND_APPS = [
    { name: 'frontend-admin-v3', label: '管理端' },
    { name: 'frontend-user-v3-www', label: '官网' },
    { name: 'frontend-user-v4-console', label: '控制台' },
  ];

  const sharedSource = changed.filter(
    (file) => /^shared\/(?!tests\/).*\.(vue|tsx?|jsx?|mjs|cjs)$/.test(file),
  );

  for (const app of FRONTEND_APPS) {
    const appSource = changed.filter(
      (file) => file.startsWith(`${app.name}/src/`) && /\.(vue|tsx?|jsx?|mjs|cjs)$/.test(file),
    );
    const affected = appSource.length > 0 || sharedSource.length > 0;
    if (!affected) continue;

    const e2eRegex = new RegExp(`^${app.name}/tests/e2e/.*\\.(?:spec|test)\\.(?:ts|js)$`);
    const appE2eTouched = changed.some((file) => e2eRegex.test(file));
    if (!appE2eTouched) {
      const triggerFile = appSource[0] ?? sharedSource[0];
      const reason =
        appSource.length > 0
          ? `改动了 ${app.name} 源码（${appSource.length} 个文件）`
          : `改动了共享源码 ${sharedSource[0]}（影响 ${app.name}）`;
      report(
        'frontend-change-needs-e2e',
        triggerFile,
        1,
        `${reason}，但缺少 ${app.name}/tests/e2e/ 下的 E2E 用例改动`,
      );
    }
  }
}

// ---------------------------------------------------------------------------

if (jsonOutput) {
  console.log(JSON.stringify({ violations }, null, 2));
} else if (violations.length === 0) {
  console.log('架构约束检查通过。');
} else {
  console.log(`架构约束检查失败（${violations.length} 项）：`);
  for (const item of violations) {
    console.log(`  - [${item.rule}] ${item.file}:${item.line} ${item.message}`);
  }
}

process.exit(violations.length === 0 ? 0 : 1);

#!/usr/bin/env node
/**
 * 架构约束检查的自测：给每条规则造一个「必定违规」的临时样本，跑检查、断言它报错。
 *
 * 为什么必须做：一条永远通过的检查等于没有检查。这里用变异测试证明「规则真的会抓」，
 * 同时也证明「规则不会抓正常代码」（正向样本必须通过）。
 *
 * 用法：node backend/scripts/check_architecture.test.mjs
 */

import { execFileSync } from 'node:child_process';
import { existsSync, mkdirSync, mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const scriptDir = path.dirname(fileURLToPath(import.meta.url));
const root = path.resolve(scriptDir, '../..');
const backend = path.join(root, 'backend');
const sandbox = path.join(backend, 'tests', '__arch_check_fixture__');

let failures = 0;
function assert(condition, message) {
  if (condition) {
    console.log(`  ✓ ${message}`);
  } else {
    console.log(`  ✗ ${message}`);
    failures += 1;
  }
}

/** 直接对传入目录跑规则函数：复用 CLI + 环境变量指定扫描根目录 */
function runCheck(scanRoot) {
  try {
    const output = execFileSync('node', [path.join(scriptDir, 'check_architecture.mjs'), '--json'], {
      cwd: root,
      encoding: 'utf8',
      env: { ...process.env, ARCH_CHECK_SCAN_ROOT: scanRoot },
    });

    return JSON.parse(output);
  } catch (error) {
    const stdout = error.stdout?.toString() ?? '';
    try {
      return JSON.parse(stdout);
    } catch {
      return { violations: [], parseError: stdout.slice(0, 400) };
    }
  }
}

function writeFixture(relativePath, content) {
  const full = path.join(sandbox, relativePath);
  mkdirSync(path.dirname(full), { recursive: true });
  writeFileSync(full, content, 'utf8');
}

rmSync(sandbox, { recursive: true, force: true });
mkdirSync(sandbox, { recursive: true });

try {
  // -------------------------------------------------------------------------
  console.log('[1] 控制器薄层：Http::* / GuzzleHttp / curl_init 必须被抓，注释里的提及必须放过');

  writeFixture(
    'app/Http/Controllers/BadController.php',
    `<?php
use Illuminate\\Support\\Facades\\Http;
class BadController { public function index() { return Http::get('https://x'); } }
`,
  );
  writeFixture(
    'app/Http/Controllers/BadGuzzleCurlController.php',
    `<?php
use GuzzleHttp\\Client;
class BadGuzzleCurlController {
    public function a() { return new Client(); }
    public function b() { return curl_init('https://x'); }
}
`,
  );
  writeFixture(
    'app/Http/Controllers/OkCommentController.php',
    `<?php
// 注释里提到 Http::get() 与 curl_init() 只是文档说明
class OkCommentController { public function index(): string { return 'ok'; } }
`,
  );

  const r1 = runCheck(sandbox);
  const ctrlHits = r1.violations?.filter((v) => v.rule === 'controller-thin-layer') ?? [];
  assert(ctrlHits.some((v) => v.file.includes('BadController')), '控制器里直接用 Http::* 被判定为违规');
  assert(ctrlHits.filter((v) => v.file.includes('BadGuzzleCurlController')).length >= 2, '控制器里直接用 GuzzleHttp / curl_init 被判定为违规');
  assert(!ctrlHits.some((v) => v.file.includes('OkCommentController')), '控制器注释中提及关键字被放过');

  // -------------------------------------------------------------------------
  console.log('[2] 迁移只新增：up() 删表列/rename/raw DROP 与非白名单插件迁移必须被抓，down() 与精确白名单放过');

  // 即使文件名含 drop_，只要不在精确白名单中，up() 里 drop 仍必须被抓！
  writeFixture(
    'database/migrations/2026_01_01_000000_drop_evil_bypass_attempt.php',
    `<?php
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('t', function ($table) {
            $table->dropColumn('x');
        });
    }

    public function down(): void
    {
    }
};
`,
  );
  writeFixture(
    'database/migrations/2026_01_01_000001_bad_rename_and_raw_drop.php',
    `<?php
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('t', function ($table) {
            $table->renameColumn('old_col', 'new_col');
        });
        DB::statement('ALTER TABLE t DROP COLUMN legacy');
    }

    public function down(): void
    {
    }
};
`,
  );
  writeFixture(
    'database/migrations/2026_01_01_000002_ok_down_only.php',
    `<?php
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('t', function ($table) {
            $table->string('x');
            $table->timestamp('occurred_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('t', function ($table) {
            $table->dropColumn('x');
        });
    }
};
`,
  );
  writeFixture(
    'plugins/addons/bad_plugin/database/migrations/2026_12_01_000001_plugin_migration.php',
    `<?php
return new class extends Migration {
    public function up(): void {}
};
`,
  );

  writeFixture(
    'database/migrations/2026_01_01_000004_dynamic_sql.php',
    `<?php
return new class extends Migration
{
    public function up(): void
    {
        $sql = 'SELECT 1';
        DB::statement($sql);
    }
};
`,
  );
  writeFixture(
    'database/migrations/2026_01_01_000005_static_multiline_sql.php',
    `<?php
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            ALTER TABLE t ADD COLUMN added INT
            SQL);
    }
};
`,
  );
  const r2 = runCheck(sandbox);
  assert(r2.violations.some((v) => v.file.includes('dynamic_sql') && v.rule === 'migration-additive-only'), '迁移 SQL 参数必须可静态检查');
  assert(!r2.violations.some((v) => v.file.includes('static_multiline_sql')), '可静态检查的新增列 nowdoc 可通过');
  const migrationHits = r2.violations?.filter((v) => v.rule === 'migration-additive-only') ?? [];
  assert(
    migrationHits.some((v) => v.file.includes('drop_evil_bypass_attempt')),
    '文件名含 drop_ 的新迁移不再通配豁免，up() 里 dropColumn 被判定为违规',
  );
  assert(
    migrationHits.filter((v) => v.file.includes('bad_rename_and_raw_drop')).length >= 2,
    'up() 里 renameColumn 与 DB::statement ALTER DROP 被判定为违规',
  );
  assert(!migrationHits.some((v) => v.file.includes('ok_down_only')), 'down() 里 dropColumn 被放过（合法回滚）');
  assert(
    migrationHits.some((v) => v.file.includes('bad_plugin/database/migrations')),
    '插件目录非白名单迁移文件被判定为违规',
  );

  // -------------------------------------------------------------------------
  console.log('[3] MySQL 5.7 兼容：PHP/SQL 中的窗口函数、CTE、8.0 函数/锁语法、utf8mb4_0900_ 与裸 timestamp 必须被抓');

  writeFixture(
    'database/sql/bad_window.sql',
    `SELECT id, ROW_NUMBER() OVER (PARTITION BY user_id ORDER BY id) AS rn FROM orders;\n`,
  );
  writeFixture(
    'database/sql/bad_cte.sql',
    `WITH recent AS (\n  SELECT id FROM orders\n)\nSELECT * FROM recent;\n`,
  );
  writeFixture(
    'app/Services/BadMysql8QueryService.php',
    `<?php
class BadMysql8QueryService
{
    public function a() { return DB::select('SELECT ROW_NUMBER() OVER (PARTITION BY user_id ORDER BY id) FROM orders'); }
    public function b() { return DB::select("SELECT * FROM JSON_TABLE('[]', '$[*]' COLUMNS (id INT PATH '$.id')) jt"); }
    public function c() { return DB::select('SELECT * FROM orders FOR SHARE SKIP LOCKED'); }
    public function d() { return DB::select('SELECT * FROM orders WHERE JSON_OVERLAPS(tags, ?)', ['[]']); }
    public function e() { return DB::select("SELECT REGEXP_LIKE('abc', '^a')"); }
}
`,
  );
  writeFixture(
    'plugins/servers/bad_mysql8/BadSql.php',
    `<?php
class BadSql {
    public function ddl(): string { return 'COLLATE utf8mb4_0900_ai_ci'; }
    public function lock(): string { return 'SELECT * FROM t FOR UPDATE NOWAIT'; }
}
`,
  );
  writeFixture(
    'database/migrations/2026_01_01_000003_bad_bare_timestamp.php',
    `<?php
return new class extends Migration {
    public function up(): void {
        Schema::create('t', function ($table) {
            $table->id();
            $table->timestamp('happened_at');
        });
    }
};
`,
  );
  writeFixture(
    'app/Services/OkMysql57QueryService.php',
    `<?php
// 语义与原 ROW_NUMBER() OVER (PARTITION BY ticket_id ORDER BY id DESC) 一致（注释放过）
class OkMysql57QueryService {
    public function ok() { return DB::table('orders')->lock('LOCK IN SHARE MODE')->get(); }
}
`,
  );

  const r3 = runCheck(sandbox);
  const sqlHits = r3.violations?.filter((v) => v.rule === 'mysql57-compatible') ?? [];
  assert(sqlHits.some((v) => v.file.includes('bad_window')), 'SQL 文件窗口函数被判定为违规');
  assert(sqlHits.some((v) => v.file.includes('bad_cte')), 'SQL 文件 CTE 被判定为违规');
  assert(
    sqlHits.filter((v) => v.file.includes('BadMysql8QueryService')).length >= 5,
    'PHP 代码含 :: / $ 行的窗口函数与 JSON_TABLE/FOR SHARE/SKIP LOCKED/JSON_OVERLAPS/REGEXP_LIKE 均被判定为违规',
  );
  assert(
    sqlHits.filter((v) => v.file.includes('BadSql')).length >= 2,
    '插件内 utf8mb4_0900_ 与 NOWAIT 被判定为违规',
  );
  assert(sqlHits.some((v) => v.file.includes('bad_bare_timestamp')), '迁移中裸 ->timestamp() 无 nullable/default 被判定为违规');
  assert(!sqlHits.some((v) => v.file.includes('OkMysql57QueryService')), '注释里的窗口函数说明与 5.7 LOCK IN SHARE MODE 被放过');

  // -------------------------------------------------------------------------
  console.log('[4] Payment 不得物理删除：单行与跨行链式 delete() 必须被抓');

  writeFixture(
    'app/Services/BadPaymentService.php',
    `<?php
class BadPaymentService
{
    public function purge(): void
    {
        Payment::query()->find(1)->delete();
    }
    public function purgeMultiline(): void
    {
        Payment::query()
            ->where('status', 0)
            ->forceDelete();
    }
}
`,
  );
  writeFixture(
    'app/Services/OkPaymentService.php',
    `<?php
class OkPaymentService
{
    public function close(): void
    {
        Payment::query()->where('id', 1)->update(['status' => 'closed']);
    }
}
`,
  );

  const rPay = runCheck(sandbox);
  const payHits = rPay.violations?.filter((v) => v.rule === 'payment-no-hard-delete') ?? [];
  assert(payHits.filter((v) => v.file.includes('BadPaymentService')).length === 2, 'Payment 单行与跨行 delete/forceDelete 被判定为违规');
  assert(!payHits.some((v) => v.file.includes('OkPaymentService')), 'Payment 改状态被放过');

  // -------------------------------------------------------------------------
  console.log('[5] 插件边界：app/ 下出现与插件同名的类必须被抓');

  writeFixture('plugins/servers/zjmf_finance/manifest.json', '{}');
  writeFixture('app/Services/ZjmfFinance.php', `<?php\nclass ZjmfFinance {}\n`);

  const rPlugin = runCheck(sandbox);
  assert(
    rPlugin.violations?.some((v) => v.rule === 'plugin-logic-boundary'),
    '插件同名类出现在 app/ 被判定为违规',
  );

  // -------------------------------------------------------------------------
  console.log('[6] UI 框架一致性：admin 依赖 Element Plus 必须被抓');

  writeFixture(
    'frontend-admin-v3/package.json',
    JSON.stringify({ name: 'x', dependencies: { 'tdesign-vue-next': '^1', 'element-plus': '^2' } }),
  );

  const r4 = runCheck(sandbox);
  assert(
    r4.violations?.some((v) => v.rule === 'ui-framework-consistency'),
    'admin 混用 Element Plus 被判定为违规',
  );

  // -------------------------------------------------------------------------
  console.log('[7] 自动生成文档标记：去掉标记必须被抓');

  writeFixture('docs/develop/database.md', '# 数据库结构说明\n\n手写内容，没有标记。\n');

  const r5 = runCheck(sandbox);
  assert(
    r5.violations?.some((v) => v.rule === 'generated-doc-marker'),
    '自动生成文档缺少标记被判定为违规',
  );

  // -------------------------------------------------------------------------
  console.log('[8] 大文档提示：≥64KB 且无「不要通读」必须被抓');

  writeFixture('docs/develop/huge.md', `# 巨型台账\n\n${'x'.repeat(65 * 1024)}\n`);
  writeFixture('docs/develop/huge-with-notice.md', `# 巨型台账\n\n> **AI 不要通读本文件**：用 grep 定位。\n\n${'x'.repeat(65 * 1024)}\n`);

  const r6 = runCheck(sandbox);
  const bigHits = r6.violations?.filter((v) => v.rule === 'large-doc-needs-ai-notice') ?? [];
  assert(bigHits.some((v) => v.file.includes('huge.md')), '超大文档无提示被判定为违规');
  assert(!bigHits.some((v) => v.file.includes('huge-with-notice')), '超大文档有提示被放过');

  // -------------------------------------------------------------------------
  console.log('[9] AGENTS.md 文档引用：指向不存在的路径必须被抓');

  writeFixture(
    'AGENTS.md',
    `# 入口\n\n| 任务 | 先读 |\n| --- | --- |\n| 后端 | [backend.md](docs/develop/backend.md) |\n| 不存在 | [gone.md](docs/develop/does-not-exist.md) |\n`,
  );
  writeFixture('docs/develop/backend.md', '# 后端\n');

  const r7 = runCheck(sandbox);
  const linkHits = r7.violations?.filter((v) => v.rule === 'agents-doc-link-valid') ?? [];
  assert(linkHits.some((v) => v.message.includes('does-not-exist')), '指向不存在文档的引用被判定为违规');
  assert(!linkHits.some((v) => v.message.includes('backend.md')), '指向真实存在文档的引用被放过');

  // -------------------------------------------------------------------------
  console.log('[9b] 静态安全门禁：exec/popen/pcntl_exec / 精确 unserialize / 插件原始 SQL / OutboundEndpointPolicy / 验签 / HMAC / 凭据');

  writeFixture(
    'app/Services/BadSecurityService.php',
    `<?php
class BadSecurityService
{
    public function badEval(string $code): void { eval($code); }
    public function badInlineCommentEval(string $code): void { /* bypass */ EVAL($code); }
    public function badExec(string $c): void { exec($c); }
    public function badPopen(string $c): void { popen($c, 'r'); }
    public function badPcntl(string $c): void { pcntl_exec($c); }
    public function badUnserialize(string $raw): mixed { return unserialize($raw); }
    public function badUnserializeTrue(string $raw): mixed { return unserialize($raw, ['allowed_classes' => true]); }
    public function badSignCompare(string $signature, string $expected): bool { return $signature === $expected; }
    public function badSignCompareWithComment(string $signature, string $expected): bool { return $signature === $expected; // hash_equals }
    public function badSignCompareExpectedHash(string $signature, string $expectedHash): bool { return $signature === $expectedHash; }
    public function badDirectHmacCompare(string $signature, string $data, string $secret): bool { return $signature === hash_hmac('sha256', $data, $secret); }
    public function badEmptyHmac(string $data): string { return hash_hmac('sha256', $data, ''); }
    public function badCommaArgEmptyHmac(array $parts): string { return hash_hmac('sha256', implode('|', $parts), '   '); }
    public function badConfigHmac(string $data): string { return hash_hmac('sha256', json_encode($data, JSON_UNESCAPED_UNICODE), trim((string) config('x.secret', ''))); }
}
`,
  );
  writeFixture(
    'app/Services/OkSecurityService.php',
    `<?php
class OkSecurityService
{
    public function okUnserializeEmpty(string $raw): mixed { return unserialize($raw, ['allowed_classes' => []]); }
    public function okUnserializeFalse(string $raw): mixed { return unserialize($raw, ['allowed_classes' => false]); }
    public function okSignCompare(string $signature, string $expected, string $signType): bool
    {
        if ($signType !== 'HMAC') {
            return false;
        }
        return hash_equals($expected, $signature);
    }
    public function okHmac(string $data, string $secret): string
    {
        if ($secret === '') {
            throw new RuntimeException('empty secret');
        }
        return hash_hmac('sha256', json_encode([$data, config('app.url')], JSON_UNESCAPED_UNICODE), $secret);
    }
}
`,
  );
  writeFixture(
    'plugins/gateways/bad_pay/BadPayQuery.php',
    `<?php
class BadPayQuery
{
    public function find(string $id): void { DB::table('orders')->whereRaw('id = ' . $id)->get(); }
    public function callRawHttp(string $url): void { Http::get($url); }
}
`,
  );
  writeFixture(
    'plugins/gateways/ok_pay/OkPayQuery.php',
    `<?php
use App\\Support\\OutboundEndpointPolicy;
class OkPayQuery
{
    public function find(string $id): void { DB::table('orders')->where('id', $id)->get(); }
    public function callSafeHttp(string $url): void { Http::withOptions(OutboundEndpointPolicy::httpOptions($url))->get($url); }
}
`,
  );
  const syntheticToken = ['ghp', '_', 'A1b2C3d4E5f6G7h8I9j0K1l2M3n4O5p6Q7r8'].join('');
  const syntheticPem = [
    ['-----BEGIN ', 'PRIVATE KEY-----'].join(''),
    'MIIEvQIBADANBgkqhkiG9w0BAQEFAASCBKcwggSjAgEAAoIBAQC',
    ['-----END ', 'PRIVATE KEY-----'].join(''),
  ].join('\n');
  writeFixture('config/leaked_secret.env', `GITHUB_TOKEN=${syntheticToken}\n`);
  writeFixture('config/leaked_key.pem', `${syntheticPem}\n`);
  writeFixture('config/safe.env', 'GITHUB_TOKEN=\nAPP_SECRET=your_secret_here\n');

  const rSec = runCheck(sandbox);
  const dangerHits = rSec.violations?.filter((v) => v.rule === 'security-no-dangerous-functions') ?? [];
  assert(
    dangerHits.filter((v) => v.file.includes('BadSecurityService') && /eval/i.test(v.message)).length === 2,
    'eval() 及带同行注释的大写 EVAL() 均被判定为违规',
  );
  assert(
    dangerHits.some((v) => v.file.includes('BadSecurityService') && /\bexec\(/.test(v.message)) &&
      dangerHits.some((v) => v.file.includes('BadSecurityService') && /\bpopen\(/.test(v.message)) &&
      dangerHits.some((v) => v.file.includes('BadSecurityService') && /\bpcntl_exec\(/.test(v.message)),
    'exec() / popen() / pcntl_exec() 均被判定为违规',
  );
  assert(
    dangerHits.filter((v) => v.file.includes('BadSecurityService') && v.message.includes('unserialize')).length === 2,
    '无参数及 allowed_classes => true 的 unserialize() 均被判定为违规',
  );
  assert(
    !dangerHits.some((v) => v.file.includes('OkSecurityService')),
    '带 allowed_classes => [] 或 false 的 unserialize() 被放过',
  );

  const cmpHits = rSec.violations?.filter((v) => v.rule === 'security-no-non-constant-time-signature-compare') ?? [];
  assert(
    cmpHits.filter((v) => v.file.includes('BadSecurityService')).length === 4,
    '签名使用 === 裸比对（含同行注释写 hash_equals）均被判定为违规',
  );
  assert(
    !cmpHits.some((v) => v.file.includes('OkSecurityService')),
    'hash_equals() 与 signType 枚举比对被放过',
  );

  const hmacHits = rSec.violations?.filter((v) => v.rule === 'security-no-empty-hmac-secret') ?? [];
  assert(
    hmacHits.filter((v) => v.file.includes('BadSecurityService')).length === 3,
    'hash_hmac 空密钥、含逗号第 2 参数后的空白密钥与未守卫 config() 直传均被判定为违规',
  );
  assert(
    !hmacHits.some((v) => v.file.includes('OkSecurityService')),
    '第 2 参数含 config() 但第 3 参数已守卫的 hash_hmac 被放过',
  );

  const rawSqlHits = rSec.violations?.filter((v) => v.rule === 'security-no-plugin-raw-sql') ?? [];
  assert(rawSqlHits.some((v) => v.file.includes('BadPayQuery')), '插件目录原始 SQL 被判定为违规');
  assert(!rawSqlHits.some((v) => v.file.includes('OkPayQuery')), '插件目录参数化查询被放过');

  const outboundHits = rSec.violations?.filter((v) => v.rule === 'security-plugin-outbound-policy') ?? [];
  assert(outboundHits.some((v) => v.file.includes('BadPayQuery')), '插件脱离 OutboundEndpointPolicy 直发 Http::* 被判定为违规');
  assert(!outboundHits.some((v) => v.file.includes('OkPayQuery')), '插件接入 OutboundEndpointPolicy 被放过');

  const secretHits = rSec.violations?.filter((v) => v.rule === 'security-no-high-confidence-secrets') ?? [];
  assert(secretHits.some((v) => v.file.includes('leaked_secret.env')), '高置信度平台 Token 字面量被判定为违规');
  assert(secretHits.some((v) => v.file.includes('leaked_key.pem')), '多行 PEM 私钥块被判定为违规');
  assert(!secretHits.some((v) => v.file.includes('safe.env')), '空值与占位符配置被放过');

  // -------------------------------------------------------------------------
  console.log('[12] 后端 PHP 必须声明 declare(strict_types=1)');

  writeFixture(
    'app/Services/BadNoStrictTypesService.php',
    `<?php
namespace App\\Services;
final class BadNoStrictTypesService {}
`,
  );
  writeFixture(
    'app/Services/OkStrictTypesService.php',
    `<?php

declare(strict_types=1);

namespace App\\Services;
final class OkStrictTypesService {}
`,
  );

  const rStrict = runCheck(sandbox);
  const strictHits = rStrict.violations?.filter((v) => v.rule === 'php-strict-types') ?? [];
  assert(strictHits.some((v) => v.file.includes('BadNoStrictTypesService')), '缺少 declare(strict_types=1) 的 PHP 文件被判定为违规');
  assert(!strictHits.some((v) => v.file.includes('OkStrictTypesService')), '带 declare(strict_types=1) 的 PHP 文件被放过');

  // -------------------------------------------------------------------------
  console.log('[13] 禁止新增对旧浮点 App\\Support\\Money 的引用');

  writeFixture(
    'app/Services/BadLegacyMoneyService.php',
    `<?php

declare(strict_types=1);

namespace App\\Services;

use App\\Support\\Money;

final class BadLegacyMoneyService {
    public function calc(): float { return Money::add(1, 2); }
}
`,
  );
  writeFixture(
    'app/Services/OkValueObjectMoneyService.php',
    `<?php

declare(strict_types=1);

namespace App\\Services;

use App\\ValueObjects\\Money;

final class OkValueObjectMoneyService {
    public function calc(): Money { return Money::zero(); }
}
`,
  );

  const rMoney = runCheck(sandbox);
  const moneyHits = rMoney.violations?.filter((v) => v.rule === 'no-new-legacy-support-money') ?? [];
  assert(moneyHits.some((v) => v.file.includes('BadLegacyMoneyService')), '新增引用 App\\Support\\Money 的文件被判定为违规');
  assert(!moneyHits.some((v) => v.file.includes('OkValueObjectMoneyService')), '使用 App\\ValueObjects\\Money 的文件被放过');
} finally {
  rmSync(sandbox, { recursive: true, force: true });
}

// -------------------------------------------------------------------------
// [10] 前端改动必须带 e2e：在独立临时 Git 仓库中验证 --changed 与 --changed-base
// -------------------------------------------------------------------------
console.log('[10] 前端改动必须带 e2e：按端精确匹配、shared/ 影响全三端与 --changed-base');

const gitSandbox = mkdtempSync(path.join(os.tmpdir(), 'turaidc-arch-e2e-'));

function gitInSandbox(argsList) {
  return execFileSync('git', argsList, {
    cwd: gitSandbox,
    encoding: 'utf8',
    stdio: ['ignore', 'pipe', 'pipe'],
  }).trim();
}

function writeGitSandboxFile(relPath, content) {
  const full = path.join(gitSandbox, relPath);
  mkdirSync(path.dirname(full), { recursive: true });
  writeFileSync(full, content, 'utf8');
}

function runGitSandboxCheck(extraArgs) {
  try {
    return JSON.parse(
      execFileSync('node', [path.join(scriptDir, 'check_architecture.mjs'), ...extraArgs, '--json'], {
        cwd: root,
        encoding: 'utf8',
        env: { ...process.env, ARCH_CHECK_SCAN_ROOT: gitSandbox },
        stdio: ['ignore', 'pipe', 'pipe'],
      }),
    );
  } catch (error) {
    try {
      return JSON.parse(error.stdout?.toString() ?? '{}');
    } catch {
      return { violations: [] };
    }
  }
}

try {
  gitInSandbox(['init']);
  gitInSandbox(['config', 'user.email', 'test@example.com']);
  gitInSandbox(['config', 'user.name', 'Test User']);
  writeGitSandboxFile('README.md', '# sandbox\n');
  gitInSandbox(['add', '.']);
  gitInSandbox(['commit', '-m', 'init']);
  const baseSha = gitInSandbox(['rev-parse', 'HEAD']);

  // 1) 只改 admin 源码，不加 admin e2e → 必须报错
  writeGitSandboxFile('frontend-admin-v3/src/__e2e_probe__.ts', 'export const probe = 1;\n');
  const rOnlyAdmin = runGitSandboxCheck(['--changed']);
  assert(
    rOnlyAdmin.violations?.some((v) => v.rule === 'frontend-change-needs-e2e' && v.file.includes('frontend-admin-v3')),
    '只改 admin 前端源码、不带 admin e2e 时判定为违规',
  );

  // 2) 补上 admin e2e → admin 放过
  writeGitSandboxFile(
    'frontend-admin-v3/tests/e2e/__e2e_probe__.spec.ts',
    "import { test } from '@playwright/test';\ntest('probe', async () => {});\n",
  );
  const rWithAdminE2e = runGitSandboxCheck(['--changed']);
  assert(
    !rWithAdminE2e.violations?.some((v) => v.rule === 'frontend-change-needs-e2e'),
    '补上 admin e2e 后放过',
  );

  // 3) 再改 www 源码（只有 admin e2e）→ 必须报 www 缺 e2e
  writeGitSandboxFile('frontend-user-v3-www/src/__e2e_probe__.ts', 'export const wwwProbe = 1;\n');
  const rWwwMissing = runGitSandboxCheck(['--changed']);
  assert(
    rWwwMissing.violations?.some((v) => v.rule === 'frontend-change-needs-e2e' && v.file.includes('frontend-user-v3-www')),
    '只改 admin e2e 无法豁免 www 前端源码改动',
  );
  rmSync(path.join(gitSandbox, 'frontend-user-v3-www/src/__e2e_probe__.ts'), { force: true });

  // 4) 改 shared 源码 → 要求受影响的三端均带 e2e（缺 www 与 console）
  writeGitSandboxFile('shared/runtime/__e2e_probe__.ts', 'export const sharedProbe = 1;\n');
  const rShared = runGitSandboxCheck(['--changed']);
  const sharedHits = rShared.violations?.filter((v) => v.rule === 'frontend-change-needs-e2e') ?? [];
  assert(
    sharedHits.some((v) => v.message.includes('frontend-user-v3-www')) &&
      sharedHits.some((v) => v.message.includes('frontend-user-v4-console')),
    '改动 shared/ 共享源码时要求影响的所有前端均带 e2e',
  );

  // 5) 提交后用 --changed-base=<baseSha> 检查 PR diff 范围
  gitInSandbox(['add', '.']);
  gitInSandbox(['commit', '-m', 'feat: shared change without www/console e2e']);
  const rChangedBase = runGitSandboxCheck([`--changed-base=${baseSha}`]);
  const baseHits = rChangedBase.violations?.filter((v) => v.rule === 'frontend-change-needs-e2e') ?? [];
  assert(
    baseHits.some((v) => v.message.includes('frontend-user-v3-www')) &&
      baseHits.some((v) => v.message.includes('frontend-user-v4-console')),
    '--changed-base=<sha> 能基于基线 commit 检出缺失的 E2E 改动',
  );
} finally {
  rmSync(gitSandbox, { recursive: true, force: true });
}

console.log('');
if (failures > 0) {
  console.log(`自测失败：${failures} 条断言未通过`);
  process.exit(1);
}
console.log('架构约束检查自测全部通过（规则确实会抓违规，也确实放过合法代码）。');

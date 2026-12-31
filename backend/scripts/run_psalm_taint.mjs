#!/usr/bin/env node
/**
 * Psalm 跨函数安全污点分析门禁包装器。
 *
 * 作用：
 * 1. 调用独立的 Psalm 二进制在 `backend/psalm-taint.xml` 上执行 `--taint-analysis`；
 * 2. 仅提取 `Tainted*` 安全污点发现（常规类型检查已由 PHPStan Level 8 负责，不重复阻断）；
 * 3. 输出 SARIF（供 GitHub Security 上传），并与已审计基线 `backend/psalm-taint-baseline.json` 比对：
 *    任何新增未审计的 `Tainted*` 污点发现均返回退出码 1。
 */
import { spawnSync } from 'node:child_process';
import { existsSync, mkdirSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const backendDir = path.resolve(__dirname, '..');
const baselinePath = path.join(backendDir, 'psalm-taint-baseline.json');

const args = process.argv.slice(2);
const updateBaseline = args.includes('--update-baseline');
const sarifArg = args.find((a) => a.startsWith('--sarif='));
const sarifOut = sarifArg ? path.resolve(sarifArg.slice('--sarif='.length)) : null;

const phpBin = process.env.PHP_BIN || 'php';
const psalmBin = process.env.PSALM_BIN || 'psalm';

const tmpDir = path.join(os.tmpdir(), `turaidc-psalm-taint-${process.pid}`);
mkdirSync(tmpDir, { recursive: true });
const jsonReport = path.join(tmpDir, 'psalm-report.json');

try {
  const psalmArgs = [
    '-d',
    'memory_limit=1536M',
    psalmBin,
    '-c',
    'psalm-taint.xml',
    '--taint-analysis',
    '--show-info=false',
    '--no-progress',
    `--report=${jsonReport}`,
  ];

  // 若 PSALM_BIN 是脚本/二进制名称且非 .php/.phar 绝对路径，直接运行；若存在路径则交给 php 执行
  const isPathLike = psalmBin.includes(path.sep) || psalmBin.endsWith('.php') || psalmBin.endsWith('.phar');
  const cmd = isPathLike ? phpBin : psalmBin;
  const cmdArgs = isPathLike ? psalmArgs : psalmArgs.slice(3);

  const res = spawnSync(cmd, cmdArgs, {
    cwd: backendDir,
    stdio: ['ignore', 'pipe', 'inherit'],
    env: {
      ...process.env,
      APP_ENV: process.env.APP_ENV || 'testing',
      APP_KEY: process.env.APP_KEY || 'base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=',
      DB_CONNECTION: process.env.DB_CONNECTION || 'sqlite',
      DB_DATABASE: process.env.DB_DATABASE || ':memory:',
    },
  });

  if (res.error) {
    console.error(`[psalm-taint] 无法启动 Psalm：${res.error.message}`);
    process.exit(2);
  }

  if (!existsSync(jsonReport)) {
    console.error(`[psalm-taint] Psalm 未生成报告文件（exit=${res.status}）`);
    if (res.stdout?.length) {
      console.error(res.stdout.toString('utf8').slice(-2000));
    }
    process.exit(res.status || 2);
  }

  const rawIssues = JSON.parse(readFileSync(jsonReport, 'utf8'));
  const taintIssues = (Array.isArray(rawIssues) ? rawIssues : [])
    .filter((item) => typeof item?.type === 'string' && item.type.startsWith('Tainted'))
    .filter((item) => item.severity !== 'info')
    .filter((item) => !String(item.file_name || '').includes('/tests/'));

  const fingerprint = (item) => `${item.type}|${item.file_name}`;

  const countsByKey = new Map();
  for (const item of taintIssues) {
    const key = fingerprint(item);
    countsByKey.set(key, (countsByKey.get(key) || 0) + 1);
  }

  if (sarifOut) {
    const sarif = {
      $schema: 'https://json.schemastore.org/sarif-2.1.0.json',
      version: '2.1.0',
      runs: [
        {
          tool: {
            driver: {
              name: 'Psalm Taint Analysis',
              informationUri: 'https://psalm.dev/docs/security_analysis/',
              rules: Array.from(new Set(taintIssues.map((i) => i.type))).map((id) => ({
                id,
                shortDescription: { text: id },
              })),
            },
          },
          results: taintIssues.map((i) => ({
            ruleId: i.type,
            level: 'warning',
            message: { text: i.message || i.type },
            locations: [
              {
                physicalLocation: {
                  artifactLocation: { uri: `backend/${String(i.file_name || '').replace(/^\.\//, '')}` },
                  region: {
                    startLine: Number(i.line_from) || 1,
                    startColumn: Number(i.column_from) || 1,
                  },
                },
              },
            ],
          })),
        },
      ],
    };
    writeFileSync(sarifOut, `${JSON.stringify(sarif, null, 2)}\n`, 'utf8');
  }

  if (updateBaseline) {
    const sorted = Object.fromEntries(Array.from(countsByKey.entries()).sort(([a], [b]) => a.localeCompare(b)));
    writeFileSync(
      baselinePath,
      `${JSON.stringify({ generated_by: 'backend/scripts/run_psalm_taint.mjs', entries: sorted }, null, 2)}\n`,
      'utf8',
    );
    console.log(`[psalm-taint] 已更新基线：${taintIssues.length} 条记录（${countsByKey.size} 组） -> ${baselinePath}`);
    process.exit(0);
  }

  const baselineEntries = existsSync(baselinePath)
    ? JSON.parse(readFileSync(baselinePath, 'utf8')).entries || {}
    : {};

  const newFindings = [];
  const seenPerKey = new Map();
  for (const item of taintIssues) {
    const key = fingerprint(item);
    const seen = (seenPerKey.get(key) || 0) + 1;
    seenPerKey.set(key, seen);
    const allowed = Number(baselineEntries[key] || 0);
    if (seen > allowed) {
      newFindings.push(item);
    }
  }

  console.log(
    `[psalm-taint] 扫描完成：总计 ${taintIssues.length} 条安全污点告警，基线外新增 ${newFindings.length} 条。`,
  );

  if (newFindings.length > 0) {
    for (const item of newFindings) {
      console.error(`  [NEW] ${item.type} ${item.file_name}:${item.line_from} - ${item.message}`);
    }
    process.exit(1);
  }
} finally {
  rmSync(tmpDir, { recursive: true, force: true });
}

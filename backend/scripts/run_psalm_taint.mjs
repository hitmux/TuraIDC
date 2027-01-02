#!/usr/bin/env node
/**
 * Psalm 跨函数安全污点分析门禁包装器。
 *
 * 作用：
 * 1. 调用独立的 Psalm 二进制在 `backend/psalm-taint.xml` 上执行 `--taint-analysis`；
 * 2. 仅提取 `Tainted*` 安全污点发现（常规类型检查已由 PHPStan Level 8 负责，不重复阻断）；
 * 3. 输出 SARIF（供 GitHub Security 上传），并与已审计基线 `backend/psalm-taint-baseline.json` 比对：
 *    任何新增未审计的 `Tainted*` 污点发现均返回退出码 1。
 * 4. 细粒度指纹同时纳入 `type`、`file_name`、`shortcode` 与归一化 `selected_text`/污点汇符号，
 *    避免同文件内替换/新增不同污点汇被纯文件计数掩盖，同时向后兼容历史 `type|file_name` 基线项。
 */
import { spawnSync } from 'node:child_process';
import { existsSync, mkdirSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const backendDir = path.resolve(__dirname, '..');
const defaultBaselinePath = path.join(backendDir, 'psalm-taint-baseline.json');

function normalizeToken(value, maxLength = 120) {
  return String(value ?? '')
    .replace(/\s+/g, ' ')
    .replace(/\|/g, ' ')
    .trim()
    .slice(0, maxLength);
}

function extractTraceSymbol(item) {
  const trace = Array.isArray(item?.taint_trace) ? item.taint_trace : [];
  if (trace.length === 0) {
    return '';
  }

  // 取污点链末端（sink 位置）的符号标签并去除动态行号，保证重构行号移动时指纹稳定
  const last = trace[trace.length - 1];
  const rawLabel = typeof last?.label === 'string' ? last.label : '';
  return normalizeToken(rawLabel.replace(/:\d+(?::\d+)?/g, ''), 80);
}

export function buildCoarseFingerprint(item) {
  return `${item.type}|${item.file_name}`;
}

export function buildGranularFingerprint(item) {
  const shortcode = item?.shortcode !== undefined && item?.shortcode !== null && item?.shortcode !== ''
    ? String(item.shortcode).trim()
    : '-';
  const selected = normalizeToken(item?.selected_text);
  const symbol = extractTraceSymbol(item);
  const context = selected || symbol || '-';

  return `${item.type}|${item.file_name}|${shortcode}|${context}`;
}

export function evaluateFindings(taintIssues, baselineEntries = {}) {
  const newFindings = [];
  const seenPerKey = new Map();
  const hasEntry = (key) => Object.prototype.hasOwnProperty.call(baselineEntries, key);

  for (const item of taintIssues) {
    const granularKey = buildGranularFingerprint(item);
    const coarseKey = buildCoarseFingerprint(item);
    const matchedKey = hasEntry(granularKey)
      ? granularKey
      : hasEntry(coarseKey)
        ? coarseKey
        : granularKey;
    const seen = (seenPerKey.get(matchedKey) || 0) + 1;
    seenPerKey.set(matchedKey, seen);
    const allowed = Number(baselineEntries[matchedKey] || 0);
    if (seen > allowed) {
      newFindings.push(item);
    }
  }

  return newFindings;
}

export function buildBaselineMap(taintIssues) {
  const countsByKey = new Map();
  for (const item of taintIssues) {
    const key = buildGranularFingerprint(item);
    countsByKey.set(key, (countsByKey.get(key) || 0) + 1);
  }
  return Object.fromEntries(Array.from(countsByKey.entries()).sort(([a], [b]) => a.localeCompare(b)));
}

export function runPsalmTaintGate(argv = process.argv.slice(2), options = {}) {
  const updateBaseline = argv.includes('--update-baseline');
  const sarifArg = argv.find((a) => a.startsWith('--sarif='));
  const sarifOut = sarifArg ? path.resolve(sarifArg.slice('--sarif='.length)) : null;
  const baselineArg = argv.find((a) => a.startsWith('--baseline='));
  const baselinePath = baselineArg
    ? path.resolve(baselineArg.slice('--baseline='.length))
    : (options.baselinePath || defaultBaselinePath);

  const phpBin = process.env.PHP_BIN || 'php';
  const psalmBin = process.env.PSALM_BIN || 'psalm';

  const tmpDir = path.join(os.tmpdir(), `turaidc-psalm-taint-${process.pid}-${Date.now()}`);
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
      return 2;
    }

    if (!existsSync(jsonReport)) {
      console.error(`[psalm-taint] Psalm 未生成报告文件（exit=${res.status}）`);
      if (res.stdout?.length) {
        console.error(res.stdout.toString('utf8').slice(-2000));
      }
      return res.status || 2;
    }

    const rawIssues = JSON.parse(readFileSync(jsonReport, 'utf8'));
    const taintIssues = (Array.isArray(rawIssues) ? rawIssues : [])
      .filter((item) => typeof item?.type === 'string' && item.type.startsWith('Tainted'))
      .filter((item) => item.severity !== 'info')
      .filter((item) => !String(item.file_name || '').includes('/tests/'));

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
      const sorted = buildBaselineMap(taintIssues);
      writeFileSync(
        baselinePath,
        `${JSON.stringify(
          {
            generated_by: 'backend/scripts/run_psalm_taint.mjs',
            format_version: 2,
            entries: sorted,
          },
          null,
          2,
        )}\n`,
        'utf8',
      );
      console.log(
        `[psalm-taint] 已更新基线：${taintIssues.length} 条记录（${Object.keys(sorted).length} 组） -> ${baselinePath}`,
      );
      return 0;
    }

    const baselineEntries = existsSync(baselinePath)
      ? JSON.parse(readFileSync(baselinePath, 'utf8')).entries || {}
      : {};

    const newFindings = evaluateFindings(taintIssues, baselineEntries);

    console.log(
      `[psalm-taint] 扫描完成：总计 ${taintIssues.length} 条安全污点告警，基线外新增 ${newFindings.length} 条。`,
    );

    if (newFindings.length > 0) {
      for (const item of newFindings) {
        console.error(
          `  [NEW] ${item.type} ${item.file_name}:${item.line_from} [${buildGranularFingerprint(item)}] - ${item.message}`,
        );
      }
      return 1;
    }

    return 0;
  } finally {
    rmSync(tmpDir, { recursive: true, force: true });
  }
}

const isMain = process.argv[1] && path.resolve(process.argv[1]) === fileURLToPath(import.meta.url);
if (isMain) {
  process.exit(runPsalmTaintGate());
}

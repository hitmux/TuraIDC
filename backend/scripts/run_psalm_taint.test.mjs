import assert from 'node:assert/strict';
import { mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import test from 'node:test';

import {
  buildBaselineMap,
  buildCoarseFingerprint,
  buildGranularFingerprint,
  evaluateFindings,
  runPsalmTaintGate,
} from './run_psalm_taint.mjs';

test('run_psalm_taint: granular fingerprint catches different sink in same file and tolerates line shifts', () => {
  const existingIssue = {
    type: 'TaintedSSRF',
    file_name: 'app/Services/ExampleService.php',
    line_from: 42,
    shortcode: 255,
    selected_text: '$safeEndpoint',
    taint_trace: [{ label: 'Http::get#1 at app/Services/ExampleService.php:42:10' }],
  };
  const shiftedSameIssue = {
    ...existingIssue,
    line_from: 88,
    taint_trace: [{ label: 'Http::get#1 at app/Services/ExampleService.php:88:10' }],
  };
  const differentSinkSameFile = {
    type: 'TaintedSSRF',
    file_name: 'app/Services/ExampleService.php',
    line_from: 95,
    shortcode: 255,
    selected_text: '$attackerUrl',
    taint_trace: [{ label: 'Http::post#1 at app/Services/ExampleService.php:95:10' }],
  };

  assert.equal(buildGranularFingerprint(existingIssue), buildGranularFingerprint(shiftedSameIssue));
  assert.notEqual(buildGranularFingerprint(existingIssue), buildGranularFingerprint(differentSinkSameFile));

  const baseline = buildBaselineMap([existingIssue]);
  assert.equal(evaluateFindings([shiftedSameIssue], baseline).length, 0);
  // Even though total count in the file is 1, a new sink expression MUST be flagged as new
  assert.equal(evaluateFindings([differentSinkSameFile], baseline).length, 1);
});

test('run_psalm_taint: backward-compatible with legacy coarse baseline keys', () => {
  const issue = {
    type: 'TaintedRedirect',
    file_name: 'app/Http/Controllers/WebEntryController.php',
    line_from: 50,
    shortcode: 256,
    selected_text: '$target',
  };
  const legacyBaseline = {
    [buildCoarseFingerprint(issue)]: 1,
  };

  assert.equal(evaluateFindings([issue], legacyBaseline).length, 0);
  assert.equal(evaluateFindings([issue, { ...issue, line_from: 60 }], legacyBaseline).length, 1);
});

test('run_psalm_taint: CLI updates v2 granular baseline, emits SARIF, and fails on new taint', () => {
  const tmpDir = mkdtempSync(path.join(os.tmpdir(), 'turaidc-psalm-test-'));
  const mockPsalm = path.join(tmpDir, 'mock-psalm.php');
  const fixtureJson = path.join(tmpDir, 'issues.json');
  const baselineFile = path.join(tmpDir, 'baseline.json');
  const sarifFile = path.join(tmpDir, 'out.sarif');

  writeFileSync(
    mockPsalm,
    `<?php
foreach ($argv as $arg) {
    if (str_starts_with($arg, '--report=')) {
        copy(getenv('MOCK_PSALM_FIXTURE'), substr($arg, 9));
    }
}
exit(0);
`,
    'utf8',
  );

  const initialIssues = [
    {
      type: 'TaintedRedirect',
      severity: 'error',
      file_name: 'app/Http/Controllers/DemoController.php',
      line_from: 20,
      column_from: 5,
      shortcode: 256,
      selected_text: '$redirectTarget',
      message: 'Detected tainted redirect',
    },
  ];
  writeFileSync(fixtureJson, JSON.stringify(initialIssues), 'utf8');

  const prevPsalmBin = process.env.PSALM_BIN;
  const prevPhpBin = process.env.PHP_BIN;
  const prevFixture = process.env.MOCK_PSALM_FIXTURE;

  try {
    process.env.PSALM_BIN = mockPsalm;
    process.env.PHP_BIN = '/usr/bin/php';
    process.env.MOCK_PSALM_FIXTURE = fixtureJson;

    const updateExit = runPsalmTaintGate(['--update-baseline', `--baseline=${baselineFile}`]);
    assert.equal(updateExit, 0);
    const saved = JSON.parse(readFileSync(baselineFile, 'utf8'));
    assert.equal(saved.format_version, 2);
    assert.equal(saved.entries['TaintedRedirect|app/Http/Controllers/DemoController.php|256|$redirectTarget'], 1);

    const passExit = runPsalmTaintGate([`--baseline=${baselineFile}`, `--sarif=${sarifFile}`]);
    assert.equal(passExit, 0);
    const sarif = JSON.parse(readFileSync(sarifFile, 'utf8'));
    assert.equal(sarif.version, '2.1.0');
    assert.equal(sarif.runs[0].results.length, 1);

    // Replace with a DIFFERENT sink in the same file -> MUST fail (exit 1)
    writeFileSync(
      fixtureJson,
      JSON.stringify([
        {
          ...initialIssues[0],
          selected_text: '$newUnsanitizedUrl',
        },
      ]),
      'utf8',
    );
    const failExit = runPsalmTaintGate([`--baseline=${baselineFile}`]);
    assert.equal(failExit, 1);
  } finally {
    if (prevPsalmBin === undefined) delete process.env.PSALM_BIN;
    else process.env.PSALM_BIN = prevPsalmBin;
    if (prevPhpBin === undefined) delete process.env.PHP_BIN;
    else process.env.PHP_BIN = prevPhpBin;
    if (prevFixture === undefined) delete process.env.MOCK_PSALM_FIXTURE;
    else process.env.MOCK_PSALM_FIXTURE = prevFixture;
    rmSync(tmpDir, { recursive: true, force: true });
  }
});

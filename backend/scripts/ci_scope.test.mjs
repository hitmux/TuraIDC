import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import path from 'node:path';
import test from 'node:test';

const workflow = readFileSync(new URL('../../.github/workflows/ci.yml', import.meta.url), 'utf8');
const scopeScript = workflow.match(/id: decide\n[\s\S]*?        run: \|\n([\s\S]*?)\n  backend:/)[1]
  .replace(/^ {10}/gm, '');

for (const files of [['code.php', 'guide.md'], ['guide.md', 'code.php']]) {
  test(`PR scope includes all changes when ${files[1]} is last`, (t) => {
    const cwd = mkdtempSync(path.join(tmpdir(), 'turaidc-ci-scope-'));
    t.after(() => rmSync(cwd, { recursive: true, force: true }));
    const git = (...args) => execFileSync(
      'git', ['-c', 'user.name=CI Fixture', '-c', 'user.email=ci@example.test', ...args],
      { cwd, encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'] },
    ).trim();
    git('init', '-q');
    git('commit', '-qm', 'base', '--allow-empty');
    const base = git('rev-parse', 'HEAD');
    const commits = files.map((file) => {
      writeFileSync(path.join(cwd, file), 'fixture\n');
      git('add', file);
      git('commit', '-qm', file);
      return git('rev-parse', 'HEAD');
    });
    const output = path.join(cwd, 'outputs');
    const decide = (event, prBase = base) => {
      writeFileSync(output, '');
      execFileSync('bash', ['-e', '-o', 'pipefail', '-c', scopeScript], {
        cwd,
        env: { ...process.env, EVENT_NAME: event, BEFORE: commits[0], PR_BASE: prBase, AFTER: commits[1], GITHUB_OUTPUT: output },
      });
      return Object.fromEntries(readFileSync(output, 'utf8').trim().split('\n').map((line) => line.split('=')));
    };

    assert.deepEqual(decide('pull_request'), { base, code: 'true', docs: 'true', docs_web: 'false' });
    assert.deepEqual(decide('push'), {
      base: commits[0],
      code: files[1] === 'code.php' ? 'true' : 'false',
      docs: files[1] === 'guide.md' ? 'true' : 'false',
      docs_web: 'false',
    });
    assert.deepEqual(decide('pull_request', '0'.repeat(40)), { code: 'true', docs: 'true', docs_web: 'true' });
  });
}

import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import { copyFileSync, mkdirSync, mkdtempSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import path from 'node:path';
import test from 'node:test';

test('dist guard checks nested bundles, exact API hosts and source maps', (t) => {
  const root = mkdtempSync(path.join(tmpdir(), 'turaidc-dist-'));
  t.after(() => rmSync(root, { recursive: true, force: true }));

  const script = path.join(root, 'backend', 'scripts', 'check_frontend_dist.mjs');
  mkdirSync(path.dirname(script), { recursive: true });
  copyFileSync(new URL('./check_frontend_dist.mjs', import.meta.url), script);

  const apps = ['frontend-user-v4-console', 'frontend-user-v3-www', 'frontend-admin-v3'];
  const bundles = apps.map((app) => {
    const dir = path.join(root, app, 'dist', 'assets', 'js', 'nested');
    mkdirSync(dir, { recursive: true });
    const bundle = path.join(dir, 'app.js');
    writeFileSync(bundle, 'const config = { apiBaseUrl: "https://api.fixture.dev", cookieDomain: ".fixture.dev" };');
    return bundle;
  });
  const check = () => spawnSync(process.execPath, [script, '--expect', 'api.fixture.dev'], { encoding: 'utf8' });

  assert.equal(check().status, 0);

  writeFileSync(bundles[0], 'const config = { apiBaseUrl: "https://api.fixture.dev.invalid", cookieDomain: ".fixture.dev" };');
  writeFileSync(bundles[1] + '.map', '{}');
  const failed = check();
  assert.equal(failed.status, 1);
  assert.match(failed.stdout, /期望 api\.fixture\.dev/);
  assert.match(failed.stdout, /source map .*app\.js\.map/);
});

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

test('dist guard rejects compressed source maps, HTML comments, sourceMappingURL, and debugger statements without false positives', (t) => {
  const root = mkdtempSync(path.join(tmpdir(), 'turaidc-dist-hardening-'));
  t.after(() => rmSync(root, { recursive: true, force: true }));

  const script = path.join(root, 'backend', 'scripts', 'check_frontend_dist.mjs');
  mkdirSync(path.dirname(script), { recursive: true });
  copyFileSync(new URL('./check_frontend_dist.mjs', import.meta.url), script);

  const apps = ['frontend-user-v4-console', 'frontend-user-v3-www', 'frontend-admin-v3'];
  const resetBaseline = () => {
    for (const app of apps) {
      const distDir = path.join(root, app, 'dist');
      rmSync(distDir, { recursive: true, force: true });
      const jsDir = path.join(distDir, 'assets', 'js');
      const cssDir = path.join(distDir, 'assets', 'css');
      mkdirSync(jsDir, { recursive: true });
      mkdirSync(cssDir, { recursive: true });
      writeFileSync(path.join(distDir, 'index.html'), '<!doctype html><html><head><title>App</title></head><body></body></html>');
      writeFileSync(
        path.join(jsDir, 'app.js'),
        [
          '// required for Chrome debugger',
          'const msg = "open debugger; /#sourceMappingURL=fake";',
          'const re = /[\'"]/;',
          'const fn1 = s => /\'/.test(s); const msg2 = \'open debugger now\';',
          'const fn2 = s => /debugger/i.test(s);',
          'const tpl = `${x.replace(/}/g, "")} debugger text`;',
          'const o = { debugger: 1, apiBaseUrl: "https://api.fixture.dev", cookieDomain: ".fixture.dev" };',
          'o.debugger = 2;',
        ].join('\n'),
      );
      writeFileSync(path.join(cssDir, 'app.css'), 'body{color:#000}');
    }
  };
  const check = () => spawnSync(process.execPath, [script, '--expect', 'api.fixture.dev'], { encoding: 'utf8' });

  // 1. 合法基线（含注释/字符串/属性名里的 debugger 与 URL 中的 /#sourceMappingURL=）不应误报
  resetBaseline();
  assert.equal(check().status, 0);

  // 2. 预压缩 .map.gz / .map.br、index.html 注释、.mjs/.css sourceMappingURL 必须被拦截
  writeFileSync(path.join(root, apps[0], 'dist', 'assets', 'js', 'app.js.map.gz'), 'gz');
  writeFileSync(path.join(root, apps[1], 'dist', 'assets', 'js', 'app.js.map.br'), 'br');
  writeFileSync(path.join(root, apps[0], 'dist', 'index.html'), '<!doctype html><!-- internal note --><html></html>');
  writeFileSync(path.join(root, apps[1], 'dist', 'assets', 'js', 'chunk.mjs'), 'export const x = 1;\n//@ sourceMappingURL=chunk.mjs.map');
  writeFileSync(path.join(root, apps[2], 'dist', 'assets', 'css', 'app.css'), 'body{color:#000}\n/*# sourceMappingURL=app.css.map */');
  const failedArtifacts = check();
  assert.equal(failedArtifacts.status, 1);
  assert.match(failedArtifacts.stdout, /app\.js\.map\.gz/);
  assert.match(failedArtifacts.stdout, /app\.js\.map\.br/);
  assert.match(failedArtifacts.stdout, /dist\/index\.html 含未清理的 HTML 注释/);
  assert.match(failedArtifacts.stdout, /sourceMappingURL 引用 .*chunk\.mjs/);
  assert.match(failedArtifacts.stdout, /样式产物包含 sourceMappingURL 引用 .*app\.css/);

  // 3. 覆盖各类压缩与未压缩 debugger 形态，防止漏报
  const debuggerSamples = [
    'function a(){debugger}',
    'if(a)b();else debugger;',
    'switch(x){case 1:debugger;break}',
    'function a() {\n  debugger;\n}',
    'debugger\nfoo()',
    "const f = s => /'/.test(s); debugger;",
    "if (x) /'/.test(y); debugger;",
    'var a = x++/2; debugger; var b = y/3;',
    '`${(() => { debugger; return 1 })()}`',
  ];
  for (const sample of debuggerSamples) {
    resetBaseline();
    writeFileSync(path.join(root, apps[2], 'dist', 'assets', 'js', 'dbg.js'), sample);
    const failedDebugger = check();
    assert.equal(failedDebugger.status, 1, `should detect debugger in: ${sample}`);
    assert.match(failedDebugger.stdout, /debugger 断点语句 .*dbg\.js/);
  }
});

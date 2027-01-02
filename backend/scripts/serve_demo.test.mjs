import assert from 'node:assert/strict';
import { mkdirSync, mkdtempSync, rmSync, symlinkSync, writeFileSync } from 'node:fs';
import http from 'node:http';
import os from 'node:os';
import path from 'node:path';
import test from 'node:test';

import { createDemoServer, resolveFile } from './serve_demo.mjs';

function makeFixture() {
  const base = mkdtempSync(path.join(os.tmpdir(), 'turaidc-serve-demo-'));
  const root = path.join(base, 'dist');
  const sibling = path.join(base, 'dist-secret');
  mkdirSync(path.join(root, 'console'), { recursive: true });
  mkdirSync(sibling, { recursive: true });

  writeFileSync(path.join(root, 'index.html'), '<h1>Home</h1>', 'utf8');
  writeFileSync(path.join(root, 'app.js'), 'export const ok = 1;', 'utf8');
  writeFileSync(path.join(root, 'console', 'index.html'), '<h1>Console</h1>', 'utf8');
  writeFileSync(path.join(root, 'about.html'), '<h1>About</h1>', 'utf8');
  writeFileSync(path.join(sibling, 'secret.txt'), 'TOP_SECRET', 'utf8');

  symlinkSync(path.join(sibling, 'secret.txt'), path.join(root, 'escape-link.txt'));
  symlinkSync(path.join(root, 'index.html'), path.join(root, 'internal-link.html'));

  return { base, root, sibling };
}

function httpGet(port, rawPath) {
  return new Promise((resolve, reject) => {
    const req = http.request({ host: '127.0.0.1', port, path: rawPath, method: 'GET' }, (res) => {
      let body = '';
      res.setEncoding('utf8');
      res.on('data', (chunk) => {
        body += chunk;
      });
      res.on('end', () => resolve({ status: res.statusCode, headers: res.headers, body }));
    });
    req.on('error', reject);
    req.end();
  });
}

test('serve_demo: positive static routes and internal symlink resolve safely', () => {
  const { base, root } = makeFixture();
  try {
    assert.equal(resolveFile('/', root).status, 200);
    assert.equal(resolveFile('/console/', root).file?.endsWith(path.join('console', 'index.html')), true);
    assert.equal(resolveFile('/about', root).file?.endsWith('about.html'), true);
    assert.equal(resolveFile('/app.js?v=1', root).file?.endsWith('app.js'), true);
    assert.equal(resolveFile('/internal-link.html', root).status, 200);
  } finally {
    rmSync(base, { recursive: true, force: true });
  }
});

test('serve_demo: blocks malformed URI (400), NUL byte (400), sibling-dir prefix and symlink escape (404)', async () => {
  const { base, root } = makeFixture();
  const server = createDemoServer(root);

  try {
    await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
    const { port } = server.address();

    const malformed = await httpGet(port, '/%E0%A4%A');
    assert.equal(malformed.status, 400);

    const danglingPct = await httpGet(port, '/%');
    assert.equal(danglingPct.status, 400);

    const nulByte = await httpGet(port, '/%00index.html');
    assert.equal(nulByte.status, 400);

    const siblingTraversal = await httpGet(port, '/../dist-secret/secret.txt');
    assert.equal(siblingTraversal.status, 404);
    assert.equal(siblingTraversal.body.includes('TOP_SECRET'), false);

    const encodedTraversal = await httpGet(port, '/%2e%2e/dist-secret/secret.txt');
    assert.equal(encodedTraversal.status, 404);
    assert.equal(encodedTraversal.body.includes('TOP_SECRET'), false);

    const symlinkEscape = await httpGet(port, '/escape-link.txt');
    assert.equal(symlinkEscape.status, 404);
    assert.equal(symlinkEscape.body.includes('TOP_SECRET'), false);

    // Server remains healthy after malformed requests
    const ok = await httpGet(port, '/app.js');
    assert.equal(ok.status, 200);
    assert.equal(ok.headers['content-type'], 'text/javascript; charset=utf-8');
    assert.equal(ok.body, 'export const ok = 1;');
  } finally {
    await new Promise((resolve) => server.close(resolve));
    rmSync(base, { recursive: true, force: true });
  }
});

import assert from 'node:assert/strict';
import { existsSync, readFileSync } from 'node:fs';

const htmlPath = new URL('../../public/vnc/vnc.html', import.meta.url);
const scriptPath = new URL('../../public/vnc/vnc.js', import.meta.url);
const htmlSource = readFileSync(htmlPath, 'utf8');
const source = readFileSync(scriptPath, 'utf8');
const pakoLibPath = new URL('../../public/vnc/vendor/pako/lib/', import.meta.url);
const pakoRuntimeModules = [
  'utils/common.js',
  'zlib/adler32.js',
  'zlib/constants.js',
  'zlib/crc32.js',
  'zlib/deflate.js',
  'zlib/gzheader.js',
  'zlib/inffast.js',
  'zlib/inflate.js',
  'zlib/inftrees.js',
  'zlib/messages.js',
  'zlib/trees.js',
  'zlib/zstream.js',
];

// SEC-039: vnc.html 必须声明严格 CSP 且无内联脚本
assert.match(htmlSource, /http-equiv="Content-Security-Policy"/);
assert.match(htmlSource, /script-src 'self'/);
assert.match(htmlSource, /object-src 'none'/);
assert.match(htmlSource, /base-uri 'none'/);
assert.doesNotMatch(htmlSource, /'unsafe-eval'/);
assert.match(htmlSource, /<script type="module" src="\.\/vnc\.js"><\/script>/);
const scriptTags = htmlSource.match(/<script\b[^>]*>/gi) ?? [];
assert.equal(scriptTags.length, 1, 'vnc.html 只能有一个外部模块脚本标签');
assert.match(scriptTags[0], /\bsrc="\.\/vnc\.js"/);

assert.doesNotMatch(source, /\/api\/(?:admin|client)\//);
assert.doesNotMatch(source, /admin_user_id/);
assert.match(source, /\/v2\/client\/services\/\$\{id\}\/vnc/);
assert.match(source, /\/v2\/client\/vnc-tokens\/\$\{encodeURIComponent\(token\)\}/);
assert.match(source, /new URL\('\.\/deployment-config\.json', location\.href\)/);
assert.match(source, /new URL\(relayPath, apiBase\.origin\)/);
assert.doesNotMatch(source, /q\('relay_path'|searchParams\.get\('relay_path'/);
assert.match(source, /redirect: 'error'/);

pakoRuntimeModules.forEach((modulePath) => {
  assert.ok(existsSync(new URL(modulePath, pakoLibPath)), `Missing noVNC pako runtime module: ${modulePath}`);
});

console.log('vnc API path tests passed');

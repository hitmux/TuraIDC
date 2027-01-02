#!/usr/bin/env node
/**
 * 演示站本地预览服务器（零依赖）。
 *
 * 只做两件静态托管需要的事：
 * 1. 按目录返回文件，缺扩展名的路径回落到自身目录的 index.html（`/console/` → `/console/index.html`）；
 * 2. 顺手补齐 MIME，避免浏览器把 ES module 当成 text/plain。
 *
 * 演示站用的是 hash 路由，所以**不需要**任何 SPA 回退：任何 `#/...` 都在 `/console/index.html` 里解析。
 *
 * 用法：node backend/scripts/serve_demo.mjs [--port=4190] [--root=demo/dist]
 */
import { createReadStream, realpathSync, statSync } from 'node:fs';
import { createServer } from 'node:http';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const scriptDirectory = path.dirname(fileURLToPath(import.meta.url));
const repositoryRoot = path.resolve(scriptDirectory, '..', '..');

const args = process.argv.slice(2);
const port = Number((args.find((item) => item.startsWith('--port=')) ?? '--port=4190').slice('--port='.length));
const rootArgument = (args.find((item) => item.startsWith('--root=')) ?? '').slice('--root='.length);
const defaultRoot = path.resolve(repositoryRoot, rootArgument || path.join('demo', 'dist'));

const mimeTypes = {
  '.html': 'text/html; charset=utf-8',
  '.js': 'text/javascript; charset=utf-8',
  '.mjs': 'text/javascript; charset=utf-8',
  '.css': 'text/css; charset=utf-8',
  '.json': 'application/json; charset=utf-8',
  '.svg': 'image/svg+xml',
  '.png': 'image/png',
  '.jpg': 'image/jpeg',
  '.jpeg': 'image/jpeg',
  '.webp': 'image/webp',
  '.avif': 'image/avif',
  '.ico': 'image/x-icon',
  '.woff': 'font/woff',
  '.woff2': 'font/woff2',
  '.ttf': 'font/ttf',
  '.txt': 'text/plain; charset=utf-8',
  '.xml': 'application/xml; charset=utf-8',
  '.map': 'application/json; charset=utf-8',
};

function isWithinRoot(targetPath, rootReal) {
  const rootPrefix = rootReal.endsWith(path.sep) ? rootReal : `${rootReal}${path.sep}`;
  return targetPath === rootReal || targetPath.startsWith(rootPrefix);
}

export function resolveFile(urlPath, rootDir = defaultRoot) {
  const rawPath = String(urlPath ?? '/').split('?')[0].split('#')[0];

  let decoded;
  try {
    decoded = decodeURIComponent(rawPath);
  } catch {
    return { status: 400, file: null };
  }

  if (decoded.includes('\0')) {
    return { status: 400, file: null };
  }

  let rootReal;
  try {
    rootReal = realpathSync(rootDir);
  } catch {
    return { status: 404, file: null };
  }

  const normalizedRel = decoded.replace(/\\/g, '/').replace(/^\/+/, '');
  const absolute = path.resolve(rootReal, normalizedRel);

  if (!isWithinRoot(absolute, rootReal)) {
    return { status: 404, file: null };
  }

  const candidates = [absolute, path.join(absolute, 'index.html'), `${absolute}.html`];

  for (const candidate of candidates) {
    if (!isWithinRoot(candidate, rootReal)) {
      continue;
    }

    try {
      const realCandidate = realpathSync(candidate);
      if (!isWithinRoot(realCandidate, rootReal)) {
        continue;
      }

      const stats = statSync(realCandidate);
      if (stats.isFile()) {
        return { status: 200, file: realCandidate };
      }
    } catch {
      continue;
    }
  }

  return { status: 404, file: null };
}

export function createDemoServer(rootDir = defaultRoot) {
  return createServer((request, response) => {
    const resolved = resolveFile(request.url ?? '/', rootDir);

    if (resolved.status === 400) {
      response.writeHead(400, { 'content-type': 'text/plain; charset=utf-8' });
      response.end('400 Bad Request');
      return;
    }

    if (!resolved.file) {
      response.writeHead(404, { 'content-type': 'text/plain; charset=utf-8' });
      response.end(`404 ${request.url}\n提示：先跑 node backend/scripts/build_demo.mjs`);
      return;
    }

    response.writeHead(200, {
      'content-type': mimeTypes[path.extname(resolved.file).toLowerCase()] ?? 'application/octet-stream',
      'cache-control': 'no-store',
    });
    createReadStream(resolved.file).pipe(response);
  });
}

const isMain = process.argv[1] && path.resolve(process.argv[1]) === fileURLToPath(import.meta.url);
if (isMain) {
  const server = createDemoServer(defaultRoot);
  server.listen(port, '127.0.0.1', () => {
    console.log(`演示站预览：http://127.0.0.1:${port}/`);
    console.log(`  首页   http://127.0.0.1:${port}/`);
    console.log(`  用户端 http://127.0.0.1:${port}/user/`);
    console.log(`  控制台 http://127.0.0.1:${port}/console/`);
    console.log(`  管理端 http://127.0.0.1:${port}/admin/`);
    console.log(`根目录：${defaultRoot}`);
  });
}

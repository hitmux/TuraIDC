import { existsSync, statSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';

// 官网端 node 单测的模块解析钩子：把 Vite 的 @/ 与 @turaidc/shared/ 别名映射
// 以及源码内省略扩展名的相对路径映射到真实文件，让单测可以直接 import 源码模块。
const appRoot = path.resolve(import.meta.dirname, '..');
const repoRoot = path.resolve(appRoot, '..');
const sharedRoot = path.join(repoRoot, 'shared');

const CANDIDATE_EXTENSIONS = ['', '.ts', '.js', '.mjs'];

function resolveFile(base) {
  for (const ext of CANDIDATE_EXTENSIONS) {
    const file = base + ext;
    if (existsSync(file) && statSync(file).isFile()) return file;
  }
  for (const ext of CANDIDATE_EXTENSIONS.slice(1)) {
    const file = path.join(base, 'index' + ext);
    if (existsSync(file) && statSync(file).isFile()) return file;
  }
  return null;
}

export async function resolve(specifier, context, nextResolve) {
  if (specifier.startsWith('@/')) {
    const file = resolveFile(path.join(appRoot, 'src', specifier.slice(2)));
    if (file) return { url: pathToFileURL(file).href, shortCircuit: true };
  }

  if (specifier.startsWith('@turaidc/shared/') || specifier.startsWith('@shared/')) {
    const relative = specifier.replace(/^@turaidc\/shared\//, '').replace(/^@shared\//, '');
    const file = resolveFile(path.join(sharedRoot, relative));
    if (file) return { url: pathToFileURL(file).href, shortCircuit: true };
  }

  if (
    (specifier.startsWith('./') || specifier.startsWith('../')) &&
    context.parentURL?.startsWith('file://')
  ) {
    const parentPath = fileURLToPath(context.parentURL);
    if (parentPath.startsWith(appRoot) || parentPath.startsWith(sharedRoot)) {
      const file = resolveFile(path.resolve(path.dirname(parentPath), specifier));
      if (file) return { url: pathToFileURL(file).href, shortCircuit: true };
    }
  }

  return nextResolve(specifier, context);
}

const appSrcPrefix = path.join(appRoot, 'src') + path.sep;

export async function load(url, context, nextLoad) {
  const result = await nextLoad(url, context);
  if (!url.startsWith('file://') || !result.source) {
    return result;
  }

  const filePath = fileURLToPath(url);
  if (!filePath.startsWith(appSrcPrefix)) {
    return result;
  }

  const source =
    typeof result.source === 'string'
      ? result.source
      : Buffer.from(
          result.source.buffer ?? result.source,
          result.source.byteOffset ?? 0,
          result.source.byteLength ?? result.source.length,
        ).toString('utf8');

  if (!source.includes('import.meta.env')) {
    return result;
  }

  return {
    ...result,
    source: source.replaceAll(
      'import.meta.env',
      '({ VITE_API_BASE_URL: "", VITE_SESSION_COOKIE_DOMAIN: "", VITE_DEMO_MODE: "false" })',
    ),
  };
}
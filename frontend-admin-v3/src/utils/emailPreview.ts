/**
 * 管理端邮件预览文档构造器（邮件日志预览 + 邮件模板实时预览共用）。
 *
 * 与前端配合 `<iframe sandbox="" :srcdoc="...">` 构成双层隔离：
 *   1. `sandbox=""` 强制不透明源且禁用脚本/表单/弹窗/同源访问；
 *   2. 本模块使用 DOMParser 逐节点剥离危险标签、注释、事件属性与危险协议，
 *      并在重建的干净 `<head>` 首位注入严格 CSP，避免黑名单正则绕过或
 *      `<!-- <head> -->` 注释绕过 CSP 注入。
 */

const DROP_TAGS = new Set([
  'applet',
  'audio',
  'base',
  'canvas',
  'embed',
  'form',
  'frame',
  'frameset',
  'iframe',
  'link',
  'math',
  'meta',
  'noembed',
  'noframes',
  'noscript',
  'object',
  'plaintext',
  'portal',
  'script',
  'source',
  'svg',
  'template',
  'textarea',
  'title',
  'track',
  'video',
  'xmp',
]);

const DROP_ATTRS = new Set([
  'archive',
  'cite',
  'codebase',
  'data',
  'dynsrc',
  'formaction',
  'http-equiv',
  'imagesrcset',
  'longdesc',
  'lowsrc',
  'manifest',
  'ping',
  'profile',
  'srcdoc',
  'srcset',
  'xlink:href',
]);
const LINK_URI_ATTRS = new Set(['action', 'href']);
const IMAGE_URI_ATTRS = new Set(['background', 'poster', 'src']);
const SAFE_DATA_IMAGE_PATTERN = /^data:image\/(?:png|jpe?g|gif|webp);base64,[a-z0-9+/=]+$/i;
const PROTOCOL_RELATIVE_PREFIX = /^[/\\]{2}/;
const ELEMENT_NODE = 1;
const TEXT_NODE = 3;

interface PreviewDomOps {
  getNodeType: (this: Node) => number;
  getParentNode: (this: Node) => Node | null;
  getChildNodes: (this: Node) => NodeListOf<ChildNode>;
  removeChild: (this: Node, child: Node) => Node;
  getTextContent: (this: Node) => string | null;
  setTextContent: (this: Node, value: string | null) => void;
  getTagName: (this: Element) => string;
  getAttributes: (this: Element) => NamedNodeMap;
  setAttribute: (this: Element, name: string, value: string) => void;
  removeAttribute: (this: Element, name: string) => void;
  removeElement?: (this: Element) => void;
  getInnerHTML: (this: Element) => string;
  querySelectorAll: (this: ParentNode, selectors: string) => NodeListOf<Element>;
  FormCtor: (new (...args: never[]) => HTMLFormElement) | null;
}

/** 按 DOM realm 原型缓存未受 DOM Clobbering 污染的原生 getter/method */
const previewDomOpsCache = new WeakMap<object, PreviewDomOps>();

function getDescriptorFromChain(target: object | null, prop: string): PropertyDescriptor | null {
  let proto = target ? Object.getPrototypeOf(target) : null;
  while (proto) {
    const desc = Object.getOwnPropertyDescriptor(proto, prop);
    if (desc) return desc;
    proto = Object.getPrototypeOf(proto);
  }
  return null;
}

function resolvePreviewDomOps(doc: Document): PreviewDomOps {
  const probeEl = doc.createElement('div');
  const cacheKey = Object.getPrototypeOf(probeEl) as object | null;
  if (cacheKey && previewDomOpsCache.has(cacheKey)) {
    return previewDomOpsCache.get(cacheKey)!;
  }

  const probeForm = doc.createElement('form');
  const formProto = Object.getPrototypeOf(probeForm) as { constructor?: unknown } | null;
  const textContentDesc = getDescriptorFromChain(probeEl, 'textContent');

  const ops: Partial<PreviewDomOps> = {
    getNodeType: getDescriptorFromChain(probeEl, 'nodeType')?.get as PreviewDomOps['getNodeType'],
    getParentNode: getDescriptorFromChain(probeEl, 'parentNode')?.get as PreviewDomOps['getParentNode'],
    getChildNodes: getDescriptorFromChain(probeEl, 'childNodes')?.get as PreviewDomOps['getChildNodes'],
    removeChild: getDescriptorFromChain(probeEl, 'removeChild')?.value as PreviewDomOps['removeChild'],
    getTextContent: textContentDesc?.get as PreviewDomOps['getTextContent'],
    setTextContent: textContentDesc?.set as PreviewDomOps['setTextContent'],
    getTagName: getDescriptorFromChain(probeEl, 'tagName')?.get as PreviewDomOps['getTagName'],
    getAttributes: getDescriptorFromChain(probeEl, 'attributes')?.get as PreviewDomOps['getAttributes'],
    setAttribute: getDescriptorFromChain(probeEl, 'setAttribute')?.value as PreviewDomOps['setAttribute'],
    removeAttribute: getDescriptorFromChain(probeEl, 'removeAttribute')?.value as PreviewDomOps['removeAttribute'],
    removeElement: getDescriptorFromChain(probeEl, 'remove')?.value as PreviewDomOps['removeElement'],
    getInnerHTML: getDescriptorFromChain(probeEl, 'innerHTML')?.get as PreviewDomOps['getInnerHTML'],
    querySelectorAll: getDescriptorFromChain(probeEl, 'querySelectorAll')?.value as PreviewDomOps['querySelectorAll'],
    FormCtor:
      (typeof HTMLFormElement !== 'undefined' ? HTMLFormElement : null) ||
      (formProto && typeof formProto.constructor === 'function'
        ? (formProto.constructor as PreviewDomOps['FormCtor'])
        : null),
  };

  if (
    !ops.getNodeType ||
    !ops.getParentNode ||
    !ops.getChildNodes ||
    !ops.removeChild ||
    !ops.getTextContent ||
    !ops.setTextContent ||
    !ops.getTagName ||
    !ops.getAttributes ||
    !ops.setAttribute ||
    !ops.removeAttribute ||
    !ops.getInnerHTML ||
    !ops.querySelectorAll
  ) {
    throw new Error('DOM prototype descriptors unavailable');
  }

  const resolved = ops as PreviewDomOps;
  if (cacheKey) {
    previewDomOpsCache.set(cacheKey, resolved);
  }
  return resolved;
}

function removeNodeSafely(node: Node, ops: PreviewDomOps): void {
  const parent = ops.getParentNode.call(node);
  if (parent) {
    ops.removeChild.call(parent, node);
  } else if (ops.removeElement) {
    ops.removeElement.call(node as Element);
  }
}

function isFormElement(node: Element, ops: PreviewDomOps): boolean {
  if (ops.FormCtor && node instanceof ops.FormCtor) {
    return true;
  }
  return String(ops.getTagName.call(node) || '').toLowerCase() === 'form';
}

export interface EmailPreviewOptions {
  emptyText?: string;
  title?: string;
  allowRemoteImages?: boolean;
  wrapFragment?: boolean;
}

export function escapePreviewHtml(value: unknown): string {
  return String(value ?? '')
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;')
    .replace(/'/g, '&#39;');
}

function normalizeUrl(value: string): string {
  return Array.from(String(value || '').trim())
    .filter((ch) => {
      const code = ch.charCodeAt(0);
      return code > 0x1f && code !== 0x7f && !/\s/.test(ch);
    })
    .join('');
}

function isSafeLinkUrl(value: string): boolean {
  const url = normalizeUrl(value);
  if (!url) return false;
  if (/^(?:javascript|vbscript|file|data):/i.test(url)) return false;
  if (PROTOCOL_RELATIVE_PREFIX.test(url)) return false;
  if (url.startsWith('#') || url.startsWith('/') || url.startsWith('./') || url.startsWith('../')) return true;

  try {
    const parsed = new URL(url, 'https://example.invalid');
    return ['http:', 'https:', 'mailto:', 'tel:'].includes(parsed.protocol);
  } catch {
    return false;
  }
}

function isSafeImageUrl(value: string, allowRemoteImages: boolean): boolean {
  const url = normalizeUrl(value);
  if (!url) return false;
  if (SAFE_DATA_IMAGE_PATTERN.test(url)) return true;
  if (!allowRemoteImages) return false;
  if (/^(?:javascript|vbscript|file|data):/i.test(url)) return false;
  if (PROTOCOL_RELATIVE_PREFIX.test(url)) return false;

  try {
    const parsed = new URL(url, 'https://example.invalid');
    return ['http:', 'https:'].includes(parsed.protocol);
  } catch {
    return false;
  }
}

function decodeCssEscapes(css: string): string {
  return css
    .replace(/\\([0-9a-f]{1,6})[\t\n\f\r ]?/gi, (_match, hex: string) => {
      const codePoint = Number.parseInt(hex, 16);
      if (!Number.isFinite(codePoint) || codePoint <= 0 || codePoint > 0x10ffff) {
        return '\uFFFD';
      }
      return String.fromCodePoint(codePoint);
    })
    .replace(/\\([^\n\r\f0-9a-f])/gi, '$1');
}

function stripDangerousCssRules(rawCss: string): string {
  return rawCss
    .replace(/@import\b[^;{}]*;?/gi, '')
    .replace(/url\s*\(([^)]*)(?:\)|$)/gi, (match, inner: string) => {
      if (!match.endsWith(')')) {
        return 'none';
      }
      const unquoted = String(inner || '')
        .trim()
        .replace(/^["']+|["']+$/g, '');
      const candidate = normalizeUrl(unquoted);
      return SAFE_DATA_IMAGE_PATTERN.test(candidate) ? match : 'none';
    })
    .replace(/(?:-webkit-)?image-set\s*\([^)]*(?:\)|$)/gi, 'none')
    .replace(/\bexpression\s*\([^)]*(?:\)|$)|-moz-binding\s*:[^;}]*;?/gi, '')
    .replace(/\bbehavior\s*:[^;}]*;?/gi, '');
}

function sanitizeStyleText(rawCss: string): string {
  // 先将注释替换为空格（含未闭合注释），保持 CSS 词法边界并消除 /*comment*/ 拆分关键字与协议的绕过
  let css = String(rawCss || '')
    .replace(/\/\*[\s\S]*?\*\//g, ' ')
    .replace(/\/\*[\s\S]*$/g, '');

  css = stripDangerousCssRules(css);

  // 若残留 CSS 反斜杠转义且解码后暴露危险规则或 `<`，直接丢弃整段样式
  if (css.includes('\\')) {
    const decoded = decodeCssEscapes(css);
    if (decoded.includes('<') || stripDangerousCssRules(decoded) !== decoded) {
      return '';
    }
  }

  // 防止样式文本包含 '<' 触发 `</style>` 逃逸
  if (!css.trim() || css.includes('<')) {
    return '';
  }

  return css;
}

function sanitizeInlineStyleValue(rawStyle: string): string {
  const sanitized = sanitizeStyleText(rawStyle);
  return sanitized.trim();
}

function cleanElementAttributes(element: Element, allowRemoteImages: boolean, ops: PreviewDomOps): void {
  const tagName = String(ops.getTagName.call(element) || '').toLowerCase();

  for (const attr of Array.from(ops.getAttributes.call(element))) {
    const attrName = String(attr.name || '').toLowerCase();

    if (attrName.startsWith('on') || DROP_ATTRS.has(attrName)) {
      ops.removeAttribute.call(element, attr.name);
      continue;
    }

    if (attrName === 'style') {
      const safeStyle = sanitizeInlineStyleValue(attr.value);
      if (safeStyle) {
        ops.setAttribute.call(element, attr.name, safeStyle);
      } else {
        ops.removeAttribute.call(element, attr.name);
      }
      continue;
    }

    if (LINK_URI_ATTRS.has(attrName)) {
      if (!isSafeLinkUrl(attr.value)) {
        ops.removeAttribute.call(element, attr.name);
      }
      continue;
    }

    if (IMAGE_URI_ATTRS.has(attrName)) {
      if (!isSafeImageUrl(attr.value, allowRemoteImages)) {
        ops.removeAttribute.call(element, attr.name);
      }
      continue;
    }

    if (attrName === 'target') {
      if (tagName === 'a') {
        ops.setAttribute.call(element, 'target', '_blank');
      } else {
        ops.removeAttribute.call(element, attr.name);
      }
    }
  }

  if (tagName === 'a') {
    ops.setAttribute.call(element, 'rel', 'noopener noreferrer nofollow');
  }
}

function walkAndSanitize(node: Node, allowRemoteImages: boolean, ops: PreviewDomOps): void {
  for (const child of Array.from(ops.getChildNodes.call(node))) {
    const nodeType = ops.getNodeType.call(child);
    if (nodeType === ELEMENT_NODE) {
      const element = child as Element;
      if (isFormElement(element, ops)) {
        removeNodeSafely(element, ops);
        continue;
      }

      const tagName = String(ops.getTagName.call(element) || '').toLowerCase();

      if (DROP_TAGS.has(tagName)) {
        removeNodeSafely(element, ops);
        continue;
      }

      if (tagName === 'style') {
        const safeCss = sanitizeStyleText(ops.getTextContent.call(element) || '');
        if (!safeCss) {
          removeNodeSafely(element, ops);
        } else {
          ops.setTextContent.call(element, safeCss);
          for (const attr of Array.from(ops.getAttributes.call(element))) {
            ops.removeAttribute.call(element, attr.name);
          }
        }
        continue;
      }

      cleanElementAttributes(element, allowRemoteImages, ops);
      walkAndSanitize(element, allowRemoteImages, ops);
    } else if (nodeType !== TEXT_NODE) {
      // 删除注释、处理指令等非元素/文本节点，彻底消除 `<!-- <head> -->` 类解析差异绕过
      removeNodeSafely(child, ops);
    }
  }
}

function buildCspContent(allowRemoteImages: boolean): string {
  const imgSrc = allowRemoteImages ? 'data: http: https:' : 'data:';
  return `default-src 'none'; script-src 'none'; object-src 'none'; base-uri 'none'; form-action 'none'; style-src 'unsafe-inline'; img-src ${imgSrc};`;
}

function looksLikeHtmlContent(value: string): boolean {
  return /<!doctype\s+html|<html\b|<body\b|<[a-z][a-z0-9]*(?:\s|\/?>)/i.test(value);
}

function looksLikeFullHtmlDocument(value: string): boolean {
  return /<!doctype\s+html|<html\b|<body\b/i.test(value);
}

function buildPlainTextPreviewDoc(normalized: string, cspMeta: string, titleTag: string): string {
  return `<!doctype html><html lang="zh-CN"><head><meta charset="UTF-8">${cspMeta}${titleTag}</head><body style="margin:0;padding:24px;font-family:Arial,sans-serif;background:#f8fafc;color:#1f2329;"><pre style="margin:0;white-space:pre-wrap;line-height:1.75;">${escapePreviewHtml(normalized)}</pre></body></html>`;
}

export function buildEmailPreviewDoc(value: unknown, options: EmailPreviewOptions = {}): string {
  const normalized = String(value ?? '').trim();
  const allowRemoteImages = Boolean(options.allowRemoteImages);
  const cspMeta = `<meta http-equiv="Content-Security-Policy" content="${buildCspContent(allowRemoteImages)}">`;
  const titleTag = options.title ? `<title>${escapePreviewHtml(options.title)}</title>` : '';

  if (!normalized) {
    const emptyText = escapePreviewHtml(options.emptyText || '');
    return `<!doctype html><html lang="zh-CN"><head><meta charset="UTF-8">${cspMeta}${titleTag}</head><body style="margin:0;padding:24px;color:#86909c;font-family:Arial,sans-serif;">${emptyText}</body></html>`;
  }

  if (!looksLikeHtmlContent(normalized) || typeof DOMParser === 'undefined' || typeof Node === 'undefined') {
    return buildPlainTextPreviewDoc(normalized, cspMeta, titleTag);
  }

  try {
    const parsed = new DOMParser().parseFromString(normalized, 'text/html');
    const ops = resolvePreviewDomOps(parsed);
    const headStyles: string[] = [];

    if (parsed.head) {
      walkAndSanitize(parsed.head, allowRemoteImages, ops);
      for (const styleEl of Array.from(ops.querySelectorAll.call(parsed.head, 'style'))) {
        const safeCss = ops.getTextContent.call(styleEl) || '';
        if (safeCss.trim()) {
          headStyles.push(`<style>${safeCss}</style>`);
        }
      }
    }

    if (parsed.body) {
      walkAndSanitize(parsed.body, allowRemoteImages, ops);
    }

    const sanitizedBody = parsed.body ? String(ops.getInnerHTML.call(parsed.body) ?? '') : '';
    const shouldWrapFragment = Boolean(options.wrapFragment) && !looksLikeFullHtmlDocument(normalized);

    if (shouldWrapFragment) {
      return `<!doctype html><html lang="zh-CN"><head><meta charset="UTF-8">${cspMeta}<meta name="viewport" content="width=device-width, initial-scale=1.0">${titleTag}<style>body{margin:0;padding:24px;background:#f5f7fa;font-family:Arial,sans-serif;color:#1f2329}.mail-preview{max-width:680px;margin:0 auto;padding:24px;border:1px solid #dce7ff;border-radius:12px;background:#fff}</style>${headStyles.join('')}</head><body><div class="mail-preview">${sanitizedBody}</div></body></html>`;
    }

    return `<!doctype html><html lang="zh-CN"><head><meta charset="UTF-8">${cspMeta}<meta name="viewport" content="width=device-width, initial-scale=1.0">${titleTag}${headStyles.join('')}</head><body>${sanitizedBody}</body></html>`;
  } catch {
    return buildPlainTextPreviewDoc(normalized, cspMeta, titleTag);
  }
}

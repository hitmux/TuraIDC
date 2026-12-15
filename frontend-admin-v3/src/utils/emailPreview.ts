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
  'base',
  'embed',
  'form',
  'iframe',
  'link',
  'math',
  'meta',
  'noscript',
  'object',
  'script',
  'svg',
  'template',
  'textarea',
  'title',
  'xmp',
]);

const DROP_ATTRS = new Set(['formaction', 'http-equiv', 'srcdoc', 'srcset', 'xlink:href']);
const LINK_URI_ATTRS = new Set(['action', 'href']);
const IMAGE_URI_ATTRS = new Set(['background', 'poster', 'src']);
const SAFE_DATA_IMAGE_PATTERN = /^data:image\/(?:png|jpe?g|gif|webp);base64,[a-z0-9+/=]+$/i;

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
  if (url.startsWith('//') || url.startsWith('/\\') || url.startsWith('\\\\')) return false;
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
  if (url.startsWith('//') || url.startsWith('/\\') || url.startsWith('\\\\')) return false;

  try {
    const parsed = new URL(url, 'https://example.invalid');
    return ['http:', 'https:'].includes(parsed.protocol);
  } catch {
    return false;
  }
}

function sanitizeStyleText(rawCss: string): string {
  const css = String(rawCss || '')
    .replace(/@import\s[^;]+;?/gi, '')
    .replace(/url\(([^)]*)\)/gi, (match, inner: string) => {
      const candidate = normalizeUrl(String(inner || '').replace(/^["']|["']$/g, ''));
      return /^(?:https?:|\/\/|data:|file:|javascript:|vbscript:)/i.test(candidate) ? 'none' : match;
    })
    .replace(/expression\s*\([^)]*\)|-moz-binding\s*:[^;}]*/gi, '')
    .replace(/\bbehavior\s*:[^;}]*(?:;|\})/gi, '');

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

function cleanElementAttributes(element: Element, allowRemoteImages: boolean): void {
  const tagName = element.tagName.toLowerCase();

  for (const attr of Array.from(element.attributes)) {
    const attrName = attr.name.toLowerCase();

    if (attrName.startsWith('on') || DROP_ATTRS.has(attrName)) {
      element.removeAttribute(attr.name);
      continue;
    }

    if (attrName === 'style') {
      const safeStyle = sanitizeInlineStyleValue(attr.value);
      if (safeStyle) {
        element.setAttribute(attr.name, safeStyle);
      } else {
        element.removeAttribute(attr.name);
      }
      continue;
    }

    if (LINK_URI_ATTRS.has(attrName)) {
      if (!isSafeLinkUrl(attr.value)) {
        element.removeAttribute(attr.name);
      }
      continue;
    }

    if (IMAGE_URI_ATTRS.has(attrName)) {
      if (!isSafeImageUrl(attr.value, allowRemoteImages)) {
        element.removeAttribute(attr.name);
      }
      continue;
    }

    if (tagName === 'a' && attrName === 'target') {
      element.setAttribute('target', '_blank');
    }
  }

  if (tagName === 'a') {
    element.setAttribute('rel', 'noopener noreferrer nofollow');
  }
}

function walkAndSanitize(node: Node, allowRemoteImages: boolean): void {
  for (const child of Array.from(node.childNodes)) {
    if (child.nodeType === Node.ELEMENT_NODE) {
      const element = child as Element;
      const tagName = element.tagName.toLowerCase();

      if (DROP_TAGS.has(tagName)) {
        element.remove();
        continue;
      }

      if (tagName === 'style') {
        const safeCss = sanitizeStyleText(element.textContent || '');
        if (!safeCss) {
          element.remove();
        } else {
          element.textContent = safeCss;
          for (const attr of Array.from(element.attributes)) {
            element.removeAttribute(attr.name);
          }
        }
        continue;
      }

      cleanElementAttributes(element, allowRemoteImages);
      walkAndSanitize(element, allowRemoteImages);
    } else if (child.nodeType !== Node.TEXT_NODE) {
      // 删除注释、处理指令等非元素/文本节点，彻底消除 `<!-- <head> -->` 类解析差异绕过
      child.remove();
    }
  }
}

function buildCspContent(allowRemoteImages: boolean): string {
  const imgSrc = allowRemoteImages ? 'data: http: https:' : 'data:';
  return `default-src 'none'; script-src 'none'; object-src 'none'; base-uri 'none'; form-action 'none'; style-src 'unsafe-inline'; img-src ${imgSrc};`;
}

function looksLikeHtmlContent(value: string): boolean {
  return /<!doctype\s+html|<html\b|<body\b|<[a-z][a-z0-9]*(?:\s|>)/i.test(value);
}

function looksLikeFullHtmlDocument(value: string): boolean {
  return /<!doctype\s+html|<html\b|<body\b/i.test(value);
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
    return `<!doctype html><html lang="zh-CN"><head><meta charset="UTF-8">${cspMeta}${titleTag}</head><body style="margin:0;padding:24px;font-family:Arial,sans-serif;background:#f8fafc;color:#1f2329;"><pre style="margin:0;white-space:pre-wrap;line-height:1.75;">${escapePreviewHtml(normalized)}</pre></body></html>`;
  }

  const parsed = new DOMParser().parseFromString(normalized, 'text/html');
  const headStyles: string[] = [];

  if (parsed.head) {
    walkAndSanitize(parsed.head, allowRemoteImages);
    for (const styleEl of Array.from(parsed.head.querySelectorAll('style'))) {
      const safeCss = sanitizeStyleText(styleEl.textContent || '');
      if (safeCss) {
        headStyles.push(`<style>${safeCss}</style>`);
      }
    }
  }

  if (parsed.body) {
    walkAndSanitize(parsed.body, allowRemoteImages);
  }

  const sanitizedBody = parsed.body?.innerHTML ?? '';
  const shouldWrapFragment = Boolean(options.wrapFragment) && !looksLikeFullHtmlDocument(normalized);

  if (shouldWrapFragment) {
    return `<!doctype html><html lang="zh-CN"><head><meta charset="UTF-8">${cspMeta}<meta name="viewport" content="width=device-width, initial-scale=1.0">${titleTag}<style>body{margin:0;padding:24px;background:#f5f7fa;font-family:Arial,sans-serif;color:#1f2329}.mail-preview{max-width:680px;margin:0 auto;padding:24px;border:1px solid #dce7ff;border-radius:12px;background:#fff}</style>${headStyles.join('')}</head><body><div class="mail-preview">${sanitizedBody}</div></body></html>`;
  }

  return `<!doctype html><html lang="zh-CN"><head><meta charset="UTF-8">${cspMeta}<meta name="viewport" content="width=device-width, initial-scale=1.0">${titleTag}${headStyles.join('')}</head><body>${sanitizedBody}</body></html>`;
}

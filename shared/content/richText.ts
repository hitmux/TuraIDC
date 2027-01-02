import { sanitizeRenderedHtml } from "../htmlSanitizer.js";

/**
 * 展示层的「转义 HTML」兜底解析。
 *
 * 背景：工单消息、上游回填的描述等历史数据里，有一部分正文是被整段 HTML 转义过的
 * （库里存成 `&lt;!DOCTYPE html&gt;…`）。直接插值展示，管理员看到的就是满屏实体字符，
 * 一条工单要人肉在脑子里解码才能读。这里在**展示层**兜底：识别出「被转义/未转义的
 * HTML」就解码 + 净化后按富文本渲染；纯文本与普通 markdown 原样返回，不改变既有观感。
 *
 * 只在展示层统一处理，不改库、不回写：历史数据一旦回写就会和上游同步、审核留痕
 * 这些链路纠缠在一起，风险远大于收益。
 */

/** 出现转义标签（`&lt;p&gt;` 这类）说明内容被 HTML 转义过；`&amp;lt;` 是转义了两遍 */
const ESCAPED_TAG_PATTERN = /&(?:amp;)*lt;\s*\/?[a-z!]/i;

/**
 * 解码后仍要匹配到这些标签之一才算 HTML。
 *
 * 不能用「任意 `<xxx>`」判断：正文里写「填写 &lt;tag&gt; 即可」这类说明很常见，
 * 宽泛匹配会把这段说明当成标签吞掉，变成一条空消息。
 */
const HTML_TAG_PATTERN =
  /<\/?(?:!doctype\s+html|html|head|body|div|p|span|br|hr|table|thead|tbody|tr|td|th|ul|ol|li|h[1-6]|section|article|strong|em|b|i|u|a|img|pre|code|blockquote|font|center)\b[^>]*>/i;

export interface RichTextContent {
  /** 是否按富文本渲染；true 时用 html，false 时用 text */
  isHtml: boolean;
  /** 已过白名单净化的 HTML 片段（isHtml 为 false 时为空串） */
  html: string;
  /** 纯文本展示内容（isHtml 为 true 时为空串） */
  text: string;
}

export interface LegacyHtmlRecordMeta {
  is_legacy_html?: unknown;
  content_format?: unknown;
}

const EMPTY: RichTextContent = { isHtml: false, html: "", text: "" };

/**
 * 仅当记录携带显式历史只读迁移标记时，才允许进入富文本解析链路。
 * 普通客户工单正文与回复按领域设计为纯文本，不得隐式解码 HTML 实体或升级为 v-html。
 */
export function isLegacyHtmlRecord(
  meta: LegacyHtmlRecordMeta | null | undefined,
): boolean {
  if (!meta || typeof meta !== "object") {
    return false;
  }

  return meta.is_legacy_html === true || meta.content_format === "legacy_html";
}

function decodeHtmlEntities(source: string): string {
  if (!source.includes("&") || typeof DOMParser === "undefined") return source;

  // 用 DOMParser 解码：内容按文本处理，不会执行截图里的任何脚本
  const parsed = new DOMParser().parseFromString(source, "text/html");
  const decoded = parsed.body?.textContent;

  return typeof decoded === "string" ? decoded : source;
}

/** 逐层拆掉被转义的 HTML（历史上存在转义两遍的数据） */
function decodeEscapedHtml(source: string): string {
  let current = source;

  for (let pass = 0; pass < 2; pass += 1) {
    if (!ESCAPED_TAG_PATTERN.test(current)) break;

    const next = decodeHtmlEntities(current);
    if (next === current) break;
    current = next;
  }

  return current;
}

function hasVisibleContent(html: string): boolean {
  if (typeof DOMParser === "undefined") return html.trim().length > 0;

  const parsed = new DOMParser().parseFromString(html, "text/html");
  if ((parsed.body?.textContent || "").trim().length > 0) return true;

  // 仅包含 <img> 等视觉媒体元素的合法富文本无纯文本内容，不能被当成空文本回退成源码字符串
  return Boolean(
    parsed.body?.querySelector("img, hr, video, audio, picture, svg, source"),
  );
}

function toPlainText(html: string, fallback: string): string {
  if (typeof DOMParser === "undefined") return fallback;

  const parsed = new DOMParser().parseFromString(html, "text/html");
  const text = parsed.body?.textContent?.trim() || fallback;

  return text;
}

/**
 * 解析一段可能被 HTML 转义过的正文。
 *
 * @param raw 后端返回的原始正文字段
 */
export function resolveRichTextContent(raw: unknown): RichTextContent {
  const source = String(raw ?? "").trim();
  if (!source) return EMPTY;

  // 没有 DOM 就不猜测：按纯文本原样展示，避免净化失败后把标签当文本漏出去
  if (typeof DOMParser === "undefined")
    return { isHtml: false, html: "", text: source };

  try {
    const decoded = source.includes("&") ? decodeEscapedHtml(source) : source;
    const candidate = decoded.trim();

    if (!HTML_TAG_PATTERN.test(candidate)) {
      return { isHtml: false, html: "", text: candidate };
    }

    const html = sanitizeRenderedHtml(candidate).trim();
    if (!html)
      return {
        isHtml: false,
        html: "",
        text: toPlainText(candidate, candidate),
      };

    // 净化后只剩空壳且无可见媒体标签（例如整条内容就是一句被剥掉的 script）时不渲染空气泡
    if (!hasVisibleContent(html)) {
      return {
        isHtml: false,
        html: "",
        text: toPlainText(candidate, candidate),
      };
    }

    return { isHtml: true, html, text: "" };
  } catch {
    return { isHtml: false, html: "", text: source };
  }
}

/**
 * 解析工单正文与回复展示内容。
 * 默认按纯文本返回；仅对显式标记为历史 HTML 的只读迁移记录执行解码与白名单净化。
 */
export function resolveTicketContent(
  raw: unknown,
  meta?: LegacyHtmlRecordMeta | null,
): RichTextContent {
  const source = String(raw ?? "").trim();
  if (!source) return EMPTY;

  if (!isLegacyHtmlRecord(meta)) {
    return { isHtml: false, html: "", text: source };
  }

  return resolveRichTextContent(source);
}

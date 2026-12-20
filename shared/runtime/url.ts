function stripControlChars(value: string): string {
  let result = "";
  for (let index = 0; index < value.length; index += 1) {
    const code = value.charCodeAt(index);
    if (code > 0x1f && code !== 0x7f) {
      result += value[index];
    }
  }
  return result;
}

function hasControlChars(value: string): boolean {
  for (let index = 0; index < value.length; index += 1) {
    const code = value.charCodeAt(index);
    if (code <= 0x1f || code === 0x7f) {
      return true;
    }
  }
  return false;
}

export interface SanitizeHttpUrlOptions {
  /** 是否允许站内相对路径（以单斜杠 `/` 开头，拒绝 `//` 与 `/\`） */
  allowRelative?: boolean;
}

/**
 * 消毒外部或可配置 HTTP(S) 链接。
 * 仅放行 http: / https: 协议（可选允许单斜杠站内相对路径），拒绝 javascript:、data:、vbscript: 与协议相对 // 链接。
 */
export function sanitizeHttpUrl(
  raw: unknown,
  options: SanitizeHttpUrlOptions = {},
): string {
  const value = String(raw ?? "").trim();
  if (!value) {
    return "";
  }

  // 剔除控制字符后再做协议与前缀判定，避免通过制表符/换行混淆协议头
  const compact = stripControlChars(value);
  if (!compact) {
    return "";
  }

  if (options.allowRelative && /^\/(?![/\\])/.test(compact)) {
    return compact;
  }

  // 拒绝协议相对地址（//evil.com）或反斜杠变体（/\evil.com、\\evil.com）
  if (/^[/\\]{2}/.test(compact)) {
    return "";
  }

  try {
    const parsed = new URL(compact);
    if (parsed.protocol !== "http:" && parsed.protocol !== "https:") {
      return "";
    }
    if (parsed.username || parsed.password) {
      return "";
    }
    return parsed.href;
  } catch {
    return "";
  }
}

/**
 * 校验并返回安全的站内跳转路径。
 * 对 URI 解码做异常保护，仅放行单斜杠 `/` 开头且非 `//` 或 `/\` 的路径，否则回退到 fallback。
 */
export function resolveSafeInternalPath(raw: unknown, fallback = "/"): string {
  if (typeof raw !== "string") {
    return fallback;
  }

  const trimmed = raw.trim();
  if (!trimmed) {
    return fallback;
  }

  let decoded: string;
  try {
    decoded = decodeURIComponent(trimmed);
  } catch {
    return fallback;
  }

  const candidate = decoded.trim();
  if (!candidate || hasControlChars(candidate)) {
    return fallback;
  }

  return /^\/(?![/\\])/.test(candidate) ? candidate : fallback;
}

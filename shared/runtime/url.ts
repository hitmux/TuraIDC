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
  // 先剔除控制字符再 trim，防止前置控制字符夹带空格绕过前缀判定
  const compact = stripControlChars(String(raw ?? "")).trim();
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
 * 保留查询串与哈希中的合法转义符，避免对已解码路由参数做二次 decodeURIComponent；
 * 仅对 `%2F` 开头的历史双编码入参做一次兼容解码，校验路径不含跨源、反斜杠与控制字符，否则回退到 fallback。
 */
export function resolveSafeInternalPath(raw: unknown, fallback = "/"): string {
  if (typeof raw !== "string") {
    return fallback;
  }

  const trimmed = raw.trim();
  if (!trimmed || hasControlChars(trimmed)) {
    return fallback;
  }

  let candidate = trimmed;
  if (/^%2f/i.test(trimmed)) {
    try {
      candidate = decodeURIComponent(trimmed).trim();
    } catch {
      return fallback;
    }
  }

  if (
    !candidate ||
    hasControlChars(candidate) ||
    !/^\/(?![/\\])/.test(candidate)
  ) {
    return fallback;
  }

  try {
    const parsed = new URL(candidate, "https://internal.invalid");
    if (
      parsed.origin !== "https://internal.invalid" ||
      parsed.username ||
      parsed.password
    ) {
      return fallback;
    }

    const decodedPathname = decodeURIComponent(parsed.pathname);
    if (
      hasControlChars(decodedPathname) ||
      /^\/[/\\]/.test(decodedPathname) ||
      decodedPathname.includes("\\")
    ) {
      return fallback;
    }

    return candidate;
  } catch {
    return fallback;
  }
}

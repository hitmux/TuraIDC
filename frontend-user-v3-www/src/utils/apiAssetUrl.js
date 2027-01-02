const SAFE_DATA_IMAGE_PATTERN =
  /^data:image\/(?:png|jpeg|gif|webp|x-icon);base64,[a-z0-9+/=]+$/i;
const PROTOCOL_RELATIVE_OR_BACKSLASH = /^[/\\]{2}/;
const URL_SCHEME_PREFIX = /^[a-z][a-z\d+\-.]*:/i;

function stripControlChars(value) {
  let result = "";
  for (let index = 0; index < value.length; index += 1) {
    const code = value.charCodeAt(index);
    if (code > 0x1f && code !== 0x7f) {
      result += value[index];
    }
  }
  return result;
}

function normalizeApiBaseUrl(value) {
  return String(value || "")
    .trim()
    .replace(/\/+$/, "");
}

export function resolveApiOrigin(apiBaseUrl) {
  const normalized = normalizeApiBaseUrl(apiBaseUrl);
  if (!normalized || PROTOCOL_RELATIVE_OR_BACKSLASH.test(normalized)) return "";

  try {
    const url = new URL(normalized);
    if (url.username || url.password) return "";
    return /^https?:$/.test(url.protocol) ? url.origin : "";
  } catch {
    return "";
  }
}

/**
 * API-managed uploads must retain the API origin when the WWW app is deployed
 * separately. Other relative values are static WWW assets and stay untouched.
 */
export function resolveApiAssetUrl(value, apiBaseUrl) {
  const cleaned = stripControlChars(String(value || ""))
    .trim()
    .replace(/^`\s*|\s*`$/g, "")
    .trim();
  if (!cleaned || PROTOCOL_RELATIVE_OR_BACKSLASH.test(cleaned)) {
    return "";
  }

  if (/^data:/i.test(cleaned)) {
    return SAFE_DATA_IMAGE_PATTERN.test(cleaned) ? cleaned : "";
  }

  if (/^https?:\/\//i.test(cleaned)) {
    try {
      const parsed = new URL(cleaned);
      if (
        (parsed.protocol !== "http:" && parsed.protocol !== "https:") ||
        parsed.username ||
        parsed.password
      ) {
        return "";
      }
      return parsed.href;
    } catch {
      return "";
    }
  }

  if (URL_SCHEME_PREFIX.test(cleaned)) {
    return "";
  }

  const normalized = cleaned.replace(/\\/g, "/");
  if (PROTOCOL_RELATIVE_OR_BACKSLASH.test(normalized)) {
    return "";
  }

  const managedPath = normalized.match(
    /^(?:\.\/|\/+)?((?:uploads|media)\/.+)$/i,
  )?.[1];
  if (!managedPath) {
    return normalized;
  }

  const apiOrigin = resolveApiOrigin(apiBaseUrl);
  const absolutePath = `/${managedPath}`;
  return apiOrigin ? `${apiOrigin}${absolutePath}` : absolutePath;
}

export function rewriteApiAssetUrlsInHtml(html, apiBaseUrl) {
  return String(html || "").replace(
    /(\b(?:src|poster|href)\s*=\s*)(["'])((?:\.\/|\/+)?(?:uploads|media)\/[^"']+)\2/gi,
    (_match, prefix, quote, path) =>
      `${prefix}${quote}${resolveApiAssetUrl(path, apiBaseUrl)}${quote}`,
  );
}

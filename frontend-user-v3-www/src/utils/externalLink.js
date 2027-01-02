import { sanitizeHttpUrl } from "@turaidc/shared/runtime";

export function normalizeExternalLink(value) {
  const normalized = String(value || "")
    .trim()
    .replace(/^`\s*|\s*`$/g, "")
    .trim();
  if (!normalized) return "";

  return sanitizeHttpUrl(normalized);
}

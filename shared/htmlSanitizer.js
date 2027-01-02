const ALLOWED_TAGS = new Set([
  "a",
  "b",
  "blockquote",
  "br",
  "code",
  "del",
  "div",
  "em",
  "h1",
  "h2",
  "h3",
  "h4",
  "h5",
  "h6",
  "hr",
  "i",
  "img",
  "li",
  "ol",
  "p",
  "pre",
  "s",
  "span",
  "strong",
  "sub",
  "sup",
  "table",
  "tbody",
  "td",
  "th",
  "thead",
  "tr",
  "u",
  "ul",
]);

const DROP_TAGS = new Set([
  "base",
  "embed",
  "form",
  "iframe",
  "link",
  "math",
  "meta",
  "noembed",
  "noframes",
  "noscript",
  "object",
  "plaintext",
  "script",
  "style",
  "svg",
  "template",
  "textarea",
  "title",
  "xmp",
]);

// 默认禁止 id / class / name，避免 DOM Clobbering 与 CSS 类名注入
const ALLOWED_ATTRS = new Set([
  "alt",
  "colspan",
  "decoding",
  "height",
  "href",
  "loading",
  "rel",
  "referrerpolicy",
  "rowspan",
  "src",
  "target",
  "title",
  "width",
]);

const CODE_CLASS_TAGS = new Set(["code", "pre", "span"]);
const CODE_CLASS_TOKEN_PATTERN =
  /^(?:hljs(?:-[a-z0-9_-]+)?|language-[a-z0-9_-]+)$/;

const URI_ATTRS = new Set(["href", "src"]);
const URL_PROTOCOLS = new Set(["http:", "https:", "mailto:", "tel:"]);
const IMAGE_PROTOCOLS = new Set(["http:", "https:"]);
const ELEMENT_NODE = 1;
const TEXT_NODE = 3;

/** 按 DOM realm 原型缓存未受 DOM Clobbering 污染的原生 getter/method */
const domOpsCache = new WeakMap();

function escapeHtml(value) {
  return String(value ?? "")
    .replace(/&/g, "&amp;")
    .replace(/</g, "&lt;")
    .replace(/>/g, "&gt;")
    .replace(/"/g, "&quot;")
    .replace(/'/g, "&#39;");
}

function getDescriptorFromChain(target, prop) {
  let proto = target ? Object.getPrototypeOf(target) : null;
  while (proto) {
    const desc = Object.getOwnPropertyDescriptor(proto, prop);
    if (desc) return desc;
    proto = Object.getPrototypeOf(proto);
  }
  return null;
}

function resolveDomOps(doc) {
  const probeEl = doc.createElement("div");
  const cacheKey = Object.getPrototypeOf(probeEl);
  if (cacheKey && domOpsCache.has(cacheKey)) {
    return domOpsCache.get(cacheKey);
  }

  const probeForm = doc.createElement("form");
  const formProto = Object.getPrototypeOf(probeForm);

  const ops = {
    getNodeType: getDescriptorFromChain(probeEl, "nodeType")?.get,
    getParentNode: getDescriptorFromChain(probeEl, "parentNode")?.get,
    getChildNodes: getDescriptorFromChain(probeEl, "childNodes")?.get,
    removeChild: getDescriptorFromChain(probeEl, "removeChild")?.value,
    insertBefore: getDescriptorFromChain(probeEl, "insertBefore")?.value,
    getTagName: getDescriptorFromChain(probeEl, "tagName")?.get,
    getAttributes: getDescriptorFromChain(probeEl, "attributes")?.get,
    hasAttribute: getDescriptorFromChain(probeEl, "hasAttribute")?.value,
    getAttribute: getDescriptorFromChain(probeEl, "getAttribute")?.value,
    setAttribute: getDescriptorFromChain(probeEl, "setAttribute")?.value,
    removeAttribute: getDescriptorFromChain(probeEl, "removeAttribute")?.value,
    removeElement: getDescriptorFromChain(probeEl, "remove")?.value,
    getInnerHTML: getDescriptorFromChain(probeEl, "innerHTML")?.get,
    FormCtor:
      (typeof HTMLFormElement !== "undefined" ? HTMLFormElement : null) ||
      (formProto && typeof formProto.constructor === "function"
        ? formProto.constructor
        : null),
  };

  if (
    !ops.getNodeType ||
    !ops.getParentNode ||
    !ops.getChildNodes ||
    !ops.removeChild ||
    !ops.insertBefore ||
    !ops.getTagName ||
    !ops.getAttributes ||
    !ops.getAttribute ||
    !ops.setAttribute ||
    !ops.removeAttribute ||
    !ops.getInnerHTML
  ) {
    throw new Error("DOM prototype descriptors unavailable");
  }

  if (cacheKey) {
    domOpsCache.set(cacheKey, ops);
  }
  return ops;
}

function removeNodeSafely(node, ops) {
  const parent = ops.getParentNode.call(node);
  if (parent) {
    ops.removeChild.call(parent, node);
  } else if (ops.removeElement) {
    ops.removeElement.call(node);
  }
}

function isFormElement(node, ops) {
  if (ops.FormCtor && node instanceof ops.FormCtor) {
    return true;
  }
  return String(ops.getTagName.call(node) || "").toLowerCase() === "form";
}

function normalizedUrl(value) {
  return String(value || "")
    .trim()
    .replace(/[\u0000-\u001F\u007F\s]+/g, "");
}

function isSafeUrl(value, tagName, attrName) {
  const url = normalizedUrl(value);

  if (!url) return false;
  if (/^(javascript|vbscript|file|data):/i.test(url)) return false;
  // 拒绝协议相对地址（//evil.com）以及反斜杠变体（/\、\/、\\）
  if (/^[/\\]{2}/.test(url)) return false;
  if (
    url.startsWith("#") ||
    url.startsWith("/") ||
    url.startsWith("./") ||
    url.startsWith("../")
  )
    return true;

  try {
    const parsed = new URL(
      url,
      typeof window !== "undefined"
        ? window.location.origin
        : "https://example.invalid",
    );
    const allowedProtocols =
      tagName === "img" || attrName === "src" ? IMAGE_PROTOCOLS : URL_PROTOCOLS;

    return allowedProtocols.has(parsed.protocol);
  } catch {
    return false;
  }
}

function cleanAttribute(element, attr, tagName, config, ops) {
  const attrName = String(attr.name || "").toLowerCase();

  if (attrName === "class") {
    if (config.allowCodeClasses && CODE_CLASS_TAGS.has(tagName)) {
      const safeClasses = String(attr.value || "")
        .trim()
        .split(/\s+/)
        .filter((token) => CODE_CLASS_TOKEN_PATTERN.test(token));
      if (safeClasses.length > 0) {
        ops.setAttribute.call(element, "class", safeClasses.join(" "));
        return;
      }
    }
    ops.removeAttribute.call(element, attr.name);
    return;
  }

  if (attrName.startsWith("on") || !ALLOWED_ATTRS.has(attrName)) {
    ops.removeAttribute.call(element, attr.name);
    return;
  }

  if (URI_ATTRS.has(attrName) && !isSafeUrl(attr.value, tagName, attrName)) {
    ops.removeAttribute.call(element, attr.name);
    return;
  }

  if (
    (attrName === "width" ||
      attrName === "height" ||
      attrName === "colspan" ||
      attrName === "rowspan") &&
    !/^\d{1,4}$/.test(String(attr.value))
  ) {
    ops.removeAttribute.call(element, attr.name);
    return;
  }

  if (
    attrName === "loading" &&
    !["lazy", "eager"].includes(String(attr.value).toLowerCase())
  ) {
    ops.removeAttribute.call(element, attr.name);
    return;
  }

  if (
    attrName === "decoding" &&
    !["async", "sync", "auto"].includes(String(attr.value).toLowerCase())
  ) {
    ops.removeAttribute.call(element, attr.name);
    return;
  }

  if (
    attrName === "referrerpolicy" &&
    ![
      "no-referrer",
      "same-origin",
      "strict-origin",
      "strict-origin-when-cross-origin",
    ].includes(String(attr.value).toLowerCase())
  ) {
    ops.removeAttribute.call(element, attr.name);
  }
}

function sanitizeElement(element, config, ops) {
  if (isFormElement(element, ops)) {
    removeNodeSafely(element, ops);
    return;
  }

  const tagName = String(ops.getTagName.call(element) || "").toLowerCase();

  if (DROP_TAGS.has(tagName)) {
    removeNodeSafely(element, ops);
    return;
  }

  if (!ALLOWED_TAGS.has(tagName)) {
    walk(element, config, ops);
    const parent = ops.getParentNode.call(element);
    if (parent) {
      for (const child of Array.from(ops.getChildNodes.call(element))) {
        ops.insertBefore.call(parent, child, element);
      }
      ops.removeChild.call(parent, element);
    }
    return;
  }

  for (const attr of Array.from(ops.getAttributes.call(element))) {
    cleanAttribute(element, attr, tagName, config, ops);
  }

  if (tagName === "a") {
    ops.setAttribute.call(element, "target", "_blank");
    ops.setAttribute.call(element, "rel", "noopener noreferrer nofollow");
  }

  if (tagName === "img" && !ops.getAttribute.call(element, "alt")) {
    ops.setAttribute.call(element, "alt", config.imageAltFallback);
  }

  if (tagName === "img") {
    ops.setAttribute.call(element, "loading", "lazy");
    ops.setAttribute.call(element, "decoding", "async");
    ops.setAttribute.call(element, "referrerpolicy", "no-referrer");
  }
}

function walk(node, config, ops) {
  for (const child of Array.from(ops.getChildNodes.call(node))) {
    const nodeType = ops.getNodeType.call(child);
    if (nodeType === ELEMENT_NODE) {
      if (isFormElement(child, ops)) {
        removeNodeSafely(child, ops);
        continue;
      }
      sanitizeElement(child, config, ops);
      if (ops.getParentNode.call(child)) {
        walk(child, config, ops);
      }
    } else if (nodeType !== TEXT_NODE) {
      removeNodeSafely(child, ops);
    }
  }
}

export function sanitizeRenderedHtml(html, options = {}) {
  const source = String(html || "");

  if (!source) {
    return "";
  }

  if (typeof DOMParser === "undefined" || typeof Node === "undefined") {
    return escapeHtml(source);
  }

  try {
    const config = {
      imageAltFallback:
        String(options?.imageAltFallback || "image").trim() || "image",
      allowCodeClasses: Boolean(options?.allowCodeClasses),
    };
    const parsedDoc = new DOMParser().parseFromString(source, "text/html");
    if (!parsedDoc?.body) {
      return escapeHtml(source);
    }

    const ops = resolveDomOps(parsedDoc);
    walk(parsedDoc.body, config, ops);

    return String(ops.getInnerHTML.call(parsedDoc.body) ?? "");
  } catch {
    return escapeHtml(source);
  }
}

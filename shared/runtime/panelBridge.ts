export function panelFrameUrl(contentUrl: string): string {
  const url = new URL(contentUrl, window.location.href);
  url.hash = new URLSearchParams({ parent: window.location.origin }).toString();
  return url.href;
}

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

function isLocalDevHost(hostname: string): boolean {
  return (
    hostname === "localhost" ||
    hostname === "127.0.0.1" ||
    hostname === "::1" ||
    hostname === "[::1]"
  );
}

export function handlePanelBridgeMessage(
  event: MessageEvent,
  frame: HTMLIFrameElement | null,
  contentUrl: string,
  extraAllowedOrigins: readonly string[] = [],
): void {
  if (
    !contentUrl ||
    !frame ||
    event.source !== frame.contentWindow ||
    event.origin !== "null"
  )
    return;
  const trustedFrameHref = panelFrameUrl(contentUrl);
  if (frame.src !== trustedFrameHref) return;

  const port = event.ports[0];
  const data = event.data as {
    type?: string;
    url?: unknown;
    fields?: unknown;
  } | null;
  if (!data) {
    port?.close();
    return;
  }

  if (data.type === "tura:open-url" && typeof data.url === "string") {
    // 先剔除控制字符再 trim，防止前置控制字符夹带空格绕过前缀判定
    const raw = stripControlChars(data.url).trim();
    if (raw && !/^[/\\]{2}/.test(raw)) {
      try {
        const panelUrl = new URL(trustedFrameHref);
        const parsed = new URL(raw, panelUrl);
        const protocolAllowed =
          parsed.protocol === "https:" ||
          (parsed.protocol === "http:" &&
            (parsed.origin === window.location.origin ||
              isLocalDevHost(window.location.hostname)));
        const allowedOrigins = [
          window.location.origin,
          panelUrl.origin,
          ...extraAllowedOrigins,
        ];
        const matchedOrigin = allowedOrigins.find(
          (origin) => origin && origin === parsed.origin,
        );
        if (
          protocolAllowed &&
          !parsed.username &&
          !parsed.password &&
          matchedOrigin
        ) {
          const safePath = `${parsed.pathname}${parsed.search}${parsed.hash}`;
          if (safePath.startsWith("/") && !safePath.startsWith("//")) {
            window.open(
              `${matchedOrigin}${safePath}`,
              "_blank",
              "noopener,noreferrer",
            );
          }
        }
      } catch {
        // 忽略非法 URL
      }
    }
    port?.close();
    return;
  }

  if (
    !port ||
    data.type !== "tura:panel-action" ||
    !Array.isArray(data.fields)
  ) {
    port?.close();
    return;
  }

  const body = new FormData();
  for (const field of data.fields) {
    if (
      !Array.isArray(field) ||
      field.length !== 2 ||
      typeof field[0] !== "string"
    )
      continue;
    if (typeof field[1] === "string" || field[1] instanceof File)
      body.append(field[0], field[1]);
  }

  // 目标地址由当前 iframe 的可信配置决定，面板消息只能提供表单字段。
  const url = new URL("actions", trustedFrameHref);
  void fetch(url, {
    method: "POST",
    body,
    credentials: "include",
    headers: { Accept: "application/json" },
    redirect: "error",
  })
    .then(async (response) => {
      const payload: unknown = await response.json();
      port.postMessage({ ok: response.ok, payload });
    })
    .catch(() => port.postMessage({ ok: false }))
    .finally(() => port.close());
}

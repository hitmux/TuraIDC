import { sanitizeHttpUrl } from "./url";

export function panelFrameUrl(contentUrl: string): string {
  const url = new URL(contentUrl, window.location.href);
  url.hash = new URLSearchParams({ parent: window.location.origin }).toString();
  return url.href;
}

export function handlePanelBridgeMessage(
  event: MessageEvent,
  frame: HTMLIFrameElement | null,
  contentUrl: string,
): void {
  if (
    !contentUrl ||
    !frame ||
    event.source !== frame.contentWindow ||
    event.origin !== "null"
  )
    return;
  if (frame.src !== panelFrameUrl(contentUrl)) return;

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
    const url = sanitizeHttpUrl(data.url);
    if (url) {
      window.open(url, "_blank", "noopener,noreferrer");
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
  const url = new URL("actions", panelFrameUrl(contentUrl));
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

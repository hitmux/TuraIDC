import assert from "node:assert/strict";

import {
  handlePanelBridgeMessage,
  panelFrameUrl,
} from "../runtime/panelBridge.ts";
import { resolveSafeInternalPath, sanitizeHttpUrl } from "../runtime/url.ts";

// sanitizeHttpUrl: 放行合法 http/https
assert.equal(
  sanitizeHttpUrl("https://example.com/path?a=1#top"),
  "https://example.com/path?a=1#top",
);
assert.equal(
  sanitizeHttpUrl("http://127.0.0.1:8080/panel"),
  "http://127.0.0.1:8080/panel",
);
assert.equal(
  sanitizeHttpUrl("  https://example.com/login  "),
  "https://example.com/login",
);

// sanitizeHttpUrl: 默认拒绝相对路径，开启 allowRelative 时仅放行单斜杠站内路径
assert.equal(sanitizeHttpUrl("/client/dashboard"), "");
assert.equal(
  sanitizeHttpUrl("/client/dashboard?tab=1", { allowRelative: true }),
  "/client/dashboard?tab=1",
);
assert.equal(
  sanitizeHttpUrl("//evil.example/path", { allowRelative: true }),
  "",
);
assert.equal(
  sanitizeHttpUrl("/\\evil.example/path", { allowRelative: true }),
  "",
);
assert.equal(
  sanitizeHttpUrl("\\\\evil.example/path", { allowRelative: true }),
  "",
);
assert.equal(
  sanitizeHttpUrl("\x01 //evil.example/path", { allowRelative: true }),
  "",
);
assert.equal(
  sanitizeHttpUrl("\x01 /client/orders", { allowRelative: true }),
  "/client/orders",
);

// sanitizeHttpUrl: 拒绝 userinfo 混淆链接、危险协议与控制字符绕过
assert.equal(
  sanitizeHttpUrl("https://cloud.hitmux.com@evil.example/login"),
  "",
);
assert.equal(sanitizeHttpUrl("https://user:password@example.com/panel"), "");
assert.equal(sanitizeHttpUrl("javascript:alert(1)"), "");
assert.equal(sanitizeHttpUrl("  JaVa\tScRiPt:alert(1)"), "");
assert.equal(sanitizeHttpUrl("data:text/html,<script>alert(1)</script>"), "");
assert.equal(sanitizeHttpUrl("vbscript:msgbox(1)"), "");
assert.equal(sanitizeHttpUrl("file:///etc/passwd"), "");
assert.equal(sanitizeHttpUrl("//evil.example"), "");
assert.equal(sanitizeHttpUrl(""), "");
assert.equal(sanitizeHttpUrl(null), "");

// resolveSafeInternalPath: 放行合法站内路径
assert.equal(
  resolveSafeInternalPath("/client/dashboard", "/"),
  "/client/dashboard",
);
assert.equal(
  resolveSafeInternalPath("/admin/users?page=2#top", "/admin"),
  "/admin/users?page=2#top",
);
assert.equal(
  resolveSafeInternalPath("%2Fadmin%2Forders%3Fid%3D9", "/admin"),
  "/admin/orders?id=9",
);
// 保留查询串里的编码分隔符、中文编码与裸百分号，不做二次解码
assert.equal(
  resolveSafeInternalPath(
    "/client/tickets?subject=100%25&tag=a%26b&anchor=x%23y",
    "/client/dashboard",
  ),
  "/client/tickets?subject=100%25&tag=a%26b&anchor=x%23y",
);
assert.equal(
  resolveSafeInternalPath("/client/tickets?subject=100%", "/client/dashboard"),
  "/client/tickets?subject=100%",
);
assert.equal(
  resolveSafeInternalPath(
    "/client/tickets?q=%E4%B8%AD%E6%96%87",
    "/client/dashboard",
  ),
  "/client/tickets?q=%E4%B8%AD%E6%96%87",
);

// resolveSafeInternalPath: 拒绝协议相对、反斜杠、外站、控制字符与非法编码
assert.equal(
  resolveSafeInternalPath("//evil.example/login", "/client/dashboard"),
  "/client/dashboard",
);
assert.equal(
  resolveSafeInternalPath("/\\evil.example/login", "/client/dashboard"),
  "/client/dashboard",
);
assert.equal(
  resolveSafeInternalPath("%2F%2Fevil.example", "/client/dashboard"),
  "/client/dashboard",
);
assert.equal(
  resolveSafeInternalPath("%2F%5Cevil.example", "/client/dashboard"),
  "/client/dashboard",
);
assert.equal(
  resolveSafeInternalPath("/%2Fevil.example", "/client/dashboard"),
  "/client/dashboard",
);
assert.equal(
  resolveSafeInternalPath("/%5Cevil.example", "/client/dashboard"),
  "/client/dashboard",
);
assert.equal(
  resolveSafeInternalPath("\x01 //evil.example", "/client/dashboard"),
  "/client/dashboard",
);
assert.equal(
  resolveSafeInternalPath("https://evil.example", "/client/dashboard"),
  "/client/dashboard",
);
assert.equal(
  resolveSafeInternalPath("javascript:alert(1)", "/client/dashboard"),
  "/client/dashboard",
);
assert.equal(
  resolveSafeInternalPath("/%E0%A4%A", "/client/dashboard"),
  "/client/dashboard",
);
assert.equal(
  resolveSafeInternalPath("/client/a\nb", "/client/dashboard"),
  "/client/dashboard",
);
assert.equal(
  resolveSafeInternalPath("", "/client/dashboard"),
  "/client/dashboard",
);
assert.equal(
  resolveSafeInternalPath(["/client/orders"], "/client/dashboard"),
  "/client/dashboard",
);

// panelBridge: tura:open-url 仅放行同源/当前面板 origin 的 https 链接，拒绝外部域名、userinfo 与明文降级
const openedUrls = [];
const prevWindow = globalThis.window;
globalThis.window = {
  location: {
    href: "https://console.example.com/services/1",
    origin: "https://console.example.com",
    hostname: "console.example.com",
  },
  open(url, target, features) {
    openedUrls.push({ url, target, features });
    return null;
  },
};
try {
  const contentUrl =
    "https://api.example.com/api/v2/client/services/1/panel/content";
  const frameWindow = {};
  const frame = {
    contentWindow: frameWindow,
    src: panelFrameUrl(contentUrl),
  };
  const dispatch = (url) => {
    handlePanelBridgeMessage(
      {
        source: frameWindow,
        origin: "null",
        ports: [],
        data: { type: "tura:open-url", url },
      },
      frame,
      contentUrl,
    );
  };

  dispatch(
    "https://api.example.com/api/v2/client/services/1/panel/download?id=9",
  );
  dispatch("https://console.example.com/services/1/vnc#ready");
  dispatch("https://evil.example/phish");
  dispatch("https://console.example.com@evil.example/phish");
  dispatch("http://api.example.com/api/v2/client/services/1/panel/download");
  dispatch("//evil.example/phish");
  dispatch("\x01 //api.example.com/api/v2/client/services/1/panel/download");
  dispatch("javascript:alert(1)");

  assert.deepEqual(openedUrls, [
    {
      url: "https://api.example.com/api/v2/client/services/1/panel/download?id=9",
      target: "_blank",
      features: "noopener,noreferrer",
    },
    {
      url: "https://console.example.com/services/1/vnc#ready",
      target: "_blank",
      features: "noopener,noreferrer",
    },
  ]);

  // 内网 HTTP 环境下允许同源 http: 链接，同时仍拒绝跨源或控制字符夹带空格的协议相对链接
  openedUrls.length = 0;
  globalThis.window.location = {
    href: "http://192.168.10.20/services/1",
    origin: "http://192.168.10.20",
    hostname: "192.168.10.20",
  };
  const lanContentUrl =
    "http://192.168.10.20/api/v2/client/services/1/panel/content";
  const lanFrame = {
    contentWindow: frameWindow,
    src: panelFrameUrl(lanContentUrl),
  };
  handlePanelBridgeMessage(
    {
      source: frameWindow,
      origin: "null",
      ports: [],
      data: {
        type: "tura:open-url",
        url: "http://192.168.10.20/services/1/vnc",
      },
    },
    lanFrame,
    lanContentUrl,
  );
  handlePanelBridgeMessage(
    {
      source: frameWindow,
      origin: "null",
      ports: [],
      data: {
        type: "tura:open-url",
        url: "\x01 //192.168.10.20/services/1/vnc",
      },
    },
    lanFrame,
    lanContentUrl,
  );
  assert.deepEqual(openedUrls, [
    {
      url: "http://192.168.10.20/services/1/vnc",
      target: "_blank",
      features: "noopener,noreferrer",
    },
  ]);
} finally {
  if (prevWindow === undefined) {
    delete globalThis.window;
  } else {
    globalThis.window = prevWindow;
  }
}

console.log("url helper tests passed");

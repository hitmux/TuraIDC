---
source: guide/deploy/generic-more.md
sourceHash: 80fac7b6275aba03aa2bc690ba39707106c84e2d0a725015706f475b757344d4
generated: zh-tw
---

<!-- 本檔案由 docs-i18n.mjs trad zh-tw 從 docs/guide/deploy/generic-more.md 產生，請勿手動編輯。 -->
# 進階操作

## 前端站點 CSP 與點選劫持

由於前端為靜態 HTML，CSP應由 Nginx 執行中間操作。

在站點的 `server {}` 中引入對應片段。官網使用 `deploy/nginx/frontend-csp-www.conf`，使用者控制台使用 `frontend-csp-console.conf`，管理端使用 `frontend-csp-admin.conf`。

| 策略                             | 說明                                                                                                     |
| -------------------------------- | -------------------------------------------------------------------------------------------------------- |
| `script-src 'unsafe-inline'`     | 官網、控制台和管理端內聯；靜態託管無 nonce 可用。指令碼外移至 `/assets` 後可去掉。                         |
| `script-src 'unsafe-eval'`       | 三端使用 vue-i18n 編譯語言包。若接入預編譯可去掉。                                                       |
| 極驗域名                         | 登入驗證碼；`gt4.js` 使用標籤載入驗證庫，僅放行 `static` 會在初始化階段被攔截。                          |
| 跨源驗證碼指令碼                   | 如驗證碼外掛從跨源 API、Cloudflare Turnstile 等來源載入指令碼，將實際指令碼源站加入對應站點的 `script-src`。 |
| `connect-src 'self' https: wss:` | 對接 API 源站及控制台 VNC `/ws/vnc` WebSocket 連線（官網僅保留 `https:`）。                              |
| 本地打包圖示與字型               | TDesign `t-icon` 與字型已隨 `/assets` 本地打包，無需放行 `tdesign.gtimg.com`。                           |
| `style-src 'unsafe-inline'`      | TDesign / Element Plus 執行時注入樣式，首屏 splash 與驗證碼樣式也是內聯。                                |
| `frame-src ... alipays:`         | 控制台充值頁用隱藏 iframe 拉起支付寶 App。                                                               |
| `frame-ancestors 'self'`         | 只允許同源頁面嵌入（`dash.example.com` 等同域面板）。                                                    |

> [!WARNING] 警告：有關Nginx
> 在Nginx下，`add_header` 不會繼承。
>
> 任一 `location` 裡的 `add_header`（例如靜態資源的 `Cache-Control`），都會導致該路徑的`index.html` 無法使用策略，必須在該 `location` 內再貼一遍 CSP
>
> 建議 CentOS Stream 10 存放在 `/etc/nginx/turaidc/frontend-csp-<端>.conf`（Debian 13 / Ubuntu 存放在 `/etc/nginx/snippets/frontend-csp-<端>.conf`），然後再使用 `include`，避免出現錯誤。

> [!TIP] 自檢
> 執行 `curl -sI https://console.example.com/ | grep -i content-security-policy` 以確認響應頭存在；
>
> 若控制台出現 `Refused to load ...` 就是漏了來源，請按照上面的表格修補域名。

## SEO 部署

完整偽靜態規則見 [四端 Nginx 偽靜態配置](../maintain/nginx-rules.md)，本節只列出各部署方式的部分與自檢方法。

### 1 兩種原生部署形態

| 部署形態 | 轉發規則                                                 | 前端 shell 地址                                               | 備註                           |
| -------- | -------------------------------------------------------- | ------------------------------------------------------------- | ------------------------------ |
| 寶塔     | [寶塔部署](bt-panel.md#_3-1-站點偽靜態)                  | `file://TuraIDC工作目录/frontend-user-v3-www/dist/index.html` | 面板託管站點                   |
| 裸機部署 | [裸機部署](bare-metal.md#_6-nginx-配置-etc-nginx-conf-d) | 同寶塔                                                        | 注意 API 站點強制 HTTPS 的跳轉 |

### 2 環境變數

```bash
# 不填会退回为 API 域名，全站被规范化为非 HTML 端点。
SEO_SITE_URL=https://www.你的域名.com

# 前端 shell 模板地址。默认直接读取同机 frontend-user-v3-www/dist/index.html
# （file:// 方式，零网络依赖）。只有自定义路径或分机部署时才需要显式填写。
# SEO_FRONTEND_SHELL_URL=file:///www/wwwroot/你的项目/frontend-user-v3-www/dist/index.html

# shell 模板 / 渲染结果缓存秒数。站点内容发布后靠内容版本号自动失效，
# 这两个值只决定静态兜底的最长延迟。
SEO_SHELL_CACHE_TTL=600
SEO_CACHE_TTL=300
```

### 3 自檢

```bash
# 1) robots 与 sitemap
curl -s https://www.你的域名.com/robots.txt | head -3
curl -s https://www.你的域名.com/sitemap.xml | head -c 200

# 2) 爬虫 UA ：应存在 canonical 与 JSON-LD，无 noindex
curl -s -A 'Mozilla/5.0 (compatible; Googlebot/2.1)' https://www.你的域名.com/ \
  | grep -E 'rel="canonical"|ld\+json|name="robots"'

# 3) 商品详情页应带 Product 结构化数据
curl -s -A 'Mozilla/5.0 (compatible; Googlebot/2.1)' https://www.你的域名.com/products/1 \
  | grep -o '"@type":"Product"'
```

> [!TIP] 注意
> CDN 回源規則同樣生效，但 CDN 可能快取舊殼，必要時在 CDN 側重新整理快取。

## VNC Relay 程序駐守（控制台遠端桌面）

若要啟用 VNC 遠端桌面功能，推薦使用同倉 Go 子系統 `/usr/local/bin/turaidc-edge vnc-relay`（由 `go-subsystems/` 編譯，支援高併發 goroutine 雙向中轉與 `Dialer.Control` 防 SSRF/DNS Rebinding），並將對外 WebSocket 路徑（預設 `/ws/vnc`）反代到 `127.0.0.1:8100`。`turaidc-edge` 通過獨立最小許可權環境檔案 `/etc/turaidc/edge.env`（複製自 `deploy/systemd/edge.env.example`，許可權 `0640`）讀取 `INTERNAL_SUBSYSTEM_SECRET`（與 `backend/.env` 一致，至少 32 位元組隨機值，留空 fail-closed）與 `VNC_RELAY_INTERNAL_API_BASE`（裸機內部 Nginx 迴環拓撲下設為 `http://127.0.0.1:8080`）。舊 PHP 命令 `php artisan vnc:relay` 已標記 `@deprecated`，僅保留用於緊急回退或本地相容。下面兩種守護方式按實際環境二選一。

### 1. supervisor 常駐

```ini
[program:turaidc-vnc-relay]
directory=/opt/turaidc
command=/usr/local/bin/turaidc-edge vnc-relay
environment=INTERNAL_SUBSYSTEM_SECRET="<your-32-plus-byte-secret>",VNC_RELAY_HOST="127.0.0.1",VNC_RELAY_PORT="8100",VNC_RELAY_INTERNAL_API_BASE="http://127.0.0.1:8080"
autostart=true
autorestart=true
user=www-data
```

生產環境建議拆分獨立程序並優先採用下方 `systemd` 強沙箱單元（載入 `/etc/turaidc/edge.env`，避免金鑰寫入 Supervisor 公共配置）。

### 2. systemd 常駐（裸機）

以下內容與倉庫 `deploy/systemd/turaidc-vnc-relay.service` 保持一致（預設使用者 `nginx:nginx` 對齊 CentOS Stream 10 / RHEL；如在 Debian 13 / Ubuntu 部署，請改為 `www-data`，`/etc/turaidc/edge.env` 同步設為 `root:www-data` `0640`）。啟動前先完成 `/usr/local/bin/turaidc-edge` 編譯安裝與 `/etc/turaidc/edge.env` 初始化（完整命令見 [裸機原始碼部署](bare-metal.md)）。

`/etc/systemd/system/turaidc-vnc-relay.service`：

```ini
[Unit]
Description=TuraIDC Go VNC Relay (turaidc-edge vnc-relay)
After=network-online.target nginx.service php-fpm.service
Wants=network-online.target
StartLimitIntervalSec=60
StartLimitBurst=5

[Service]
Type=simple
# 默认对齐 CentOS Stream 10 / RHEL；如在 Debian 13 / Ubuntu 部署，请改为 www-data。
User=nginx
Group=nginx
WorkingDirectory=/opt/turaidc
# 仅加载最小权限 Go 边车环境文件（见 deploy/systemd/edge.env.example，0640 root:nginx），
# 严禁挂载完整 backend/.env 避免暴露 APP_KEY / DB_PASSWORD 等核心业务密钥。
EnvironmentFile=/etc/turaidc/edge.env
# 由同仓 go-subsystems 构建：
#   cd /opt/turaidc/go-subsystems && go build -trimpath -o /usr/local/bin/turaidc-edge ./cmd/turaidc-edge
# 若需紧急回退至已废弃的旧 PHP 单进程中转，可临时改为：
#   /usr/bin/php /opt/turaidc/backend/artisan vnc:relay --host=127.0.0.1
ExecStart=/usr/local/bin/turaidc-edge vnc-relay
Restart=always
RestartSec=3
LimitNOFILE=65535
UMask=0027
NoNewPrivileges=yes
PrivateTmp=yes
ProtectSystem=strict
ProtectHome=yes
PrivateDevices=yes
ProtectKernelTunables=yes
ProtectKernelModules=yes
ProtectKernelLogs=yes
ProtectControlGroups=yes
ProtectClock=yes
ProtectHostname=yes
MemoryDenyWriteExecute=yes
RestrictAddressFamilies=AF_INET AF_INET6
RestrictNamespaces=yes
SystemCallArchitectures=native
CapabilityBoundingSet=
RestrictSUIDSGID=yes
LockPersonality=yes

[Install]
WantedBy=multi-user.target
```

```bash
systemctl daemon-reload
systemctl enable --now turaidc-vnc-relay
ss -tlnp | grep 8100   # 确认 127.0.0.1:8100 已监听
```

如需啟用同倉其他 Go 邊車模組，可按相同方式複用 `/etc/turaidc/edge.env` 安裝倉庫中的 `deploy/systemd/turaidc-egress-gateway.service` 與 `deploy/systemd/turaidc-ops-agent.service`。

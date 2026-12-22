---
source: guide/deploy/generic-more.md
sourceHash: 255d2129c47578fbedf893d3ae49a0d8ce31a82950d6b1f2424718f542d2e415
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

若要啟用 VNC 遠端桌面功能，需執行 `vnc:relay` 程序，並將對外 WebSocket 路徑（預設 `/ws/vnc`）反代到 `127.0.0.1:8100`。下面兩種守護方式按實際環境二選一。

### 1. supervisor 常駐

```ini
[program:finance-vnc-relay]
directory=/path/to/TuraIDC/backend
command=php artisan vnc:relay --host=127.0.0.1 --port=8100
autostart=true
autorestart=true
user=www-data
```

也可使用 `php artisan app:serve --with-schedule` 同時託管多個服務，但生產環境建議拆分程序。

### 2. systemd 常駐（裸機）

以下內容與倉庫 `deploy/systemd/turaidc-vnc-relay.service` 保持一致（預設使用者 `nginx:nginx` 對齊 CentOS Stream 10 / RHEL；如在 Debian 13 / Ubuntu 部署，請改為 `www-data`）。

`/etc/systemd/system/turaidc-vnc-relay.service`：

```ini
[Unit]
Description=TuraIDC VNC Relay (php artisan vnc:relay)
After=network.target mysqld.service mariadb.service mysql.service valkey.service redis.service redis-server.service
StartLimitIntervalSec=60
StartLimitBurst=5

[Service]
Type=simple
# 默认对齐 CentOS Stream 10 / RHEL；如在 Debian 13 / Ubuntu 部署，请改为 www-data。
User=nginx
Group=nginx
WorkingDirectory=/opt/turaidc/backend
# 如使用 Remi SCL 多版本并行安装（非 php:remi-8.4 模块流），请改为 /usr/bin/php84。
ExecStart=/usr/bin/php artisan vnc:relay --host=127.0.0.1
Restart=always
RestartSec=3
LimitNOFILE=8192
NoNewPrivileges=yes
PrivateTmp=yes
ProtectSystem=strict
ReadWritePaths=/opt/turaidc/backend/storage
ProtectHome=yes
PrivateDevices=yes
ProtectKernelTunables=yes
ProtectKernelModules=yes
ProtectControlGroups=yes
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

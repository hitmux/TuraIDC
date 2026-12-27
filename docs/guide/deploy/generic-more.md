# 进阶操作

## 前端站点 CSP 与点击劫持

由于前端为静态 HTML，CSP应由 Nginx 执行中间操作。

在站点的 `server {}` 中引入对应片段。官网使用 `deploy/nginx/frontend-csp-www.conf`，用户控制台使用 `frontend-csp-console.conf`，管理端使用 `frontend-csp-admin.conf`。

| 策略                             | 说明                                                                                                     |
| -------------------------------- | -------------------------------------------------------------------------------------------------------- |
| `script-src 'unsafe-inline'`     | 官网、控制台和管理端内联；静态托管无 nonce 可用。脚本外移至 `/assets` 后可去掉。                         |
| `script-src 'unsafe-eval'`       | 三端使用 vue-i18n 编译语言包。若接入预编译可去掉。                                                       |
| 极验域名                         | 登录验证码；`gt4.js` 使用标签加载验证库，仅放行 `static` 会在初始化阶段被拦截。                          |
| 跨源验证码脚本                   | 如验证码插件从跨源 API、Cloudflare Turnstile 等来源加载脚本，将实际脚本源站加入对应站点的 `script-src`。 |
| `connect-src 'self' https: wss:` | 对接 API 源站及控制台 VNC `/ws/vnc` WebSocket 连接（官网仅保留 `https:`）。                              |
| 本地打包图标与字体               | TDesign `t-icon` 与字体已随 `/assets` 本地打包，无需放行 `tdesign.gtimg.com`。                           |
| `style-src 'unsafe-inline'`      | TDesign / Element Plus 运行时注入样式，首屏 splash 与验证码样式也是内联。                                |
| `frame-src ... alipays:`         | 控制台充值页用隐藏 iframe 拉起支付宝 App。                                                               |
| `frame-ancestors 'self'`         | 只允许同源页面嵌入（`dash.example.com` 等同域面板）。                                                    |

> [!WARNING] 警告：有关Nginx
> 在Nginx下，`add_header` 不会继承。
>
> 任一 `location` 里的 `add_header`（例如静态资源的 `Cache-Control`），都会导致该路径的`index.html` 无法使用策略，必须在该 `location` 内再贴一遍 CSP
>
> 建议 CentOS Stream 10 存放在 `/etc/nginx/turaidc/frontend-csp-<端>.conf`（Debian 13 / Ubuntu 存放在 `/etc/nginx/snippets/frontend-csp-<端>.conf`），然后再使用 `include`，避免出现错误。

> [!TIP] 自检
> 运行 `curl -sI https://console.example.com/ | grep -i content-security-policy` 以确认响应头存在；
>
> 若控制台出现 `Refused to load ...` 就是漏了来源，请按照上面的表格修补域名。

## SEO 部署

完整伪静态规则见 [四端 Nginx 伪静态配置](../maintain/nginx-rules.md)，本节只列出各部署方式的部分与自检方法。

### 1 两种原生部署形态

| 部署形态 | 转发规则                                                 | 前端 shell 地址                                               | 备注                           |
| -------- | -------------------------------------------------------- | ------------------------------------------------------------- | ------------------------------ |
| 宝塔     | [宝塔部署](bt-panel.md#_3-1-站点伪静态)                  | `file://TuraIDC工作目录/frontend-user-v3-www/dist/index.html` | 面板托管站点                   |
| 裸机部署 | [裸机部署](bare-metal.md#_6-nginx-配置-etc-nginx-conf-d) | 同宝塔                                                        | 注意 API 站点强制 HTTPS 的跳转 |

### 2 环境变量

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

### 3 自检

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
> CDN 回源规则同样生效，但 CDN 可能缓存旧壳，必要时在 CDN 侧刷新缓存。

## VNC Relay 进程驻守（控制台远程桌面）

若要启用 VNC 远程桌面功能，推荐使用同仓 Go 子系统 `/usr/local/bin/turaidc-edge vnc-relay`（由 `go-subsystems/` 编译，支持高并发 goroutine 双向中转与 `Dialer.Control` 防 SSRF/DNS Rebinding），并将对外 WebSocket 路径（默认 `/ws/vnc`）反代到 `127.0.0.1:8100`。`turaidc-edge` 通过独立最小权限环境文件 `/etc/turaidc/edge.env`（复制自 `deploy/systemd/edge.env.example`，权限 `0640`）读取 `INTERNAL_SUBSYSTEM_SECRET`（与 `backend/.env` 一致，至少 32 字节随机值，留空 fail-closed）与 `VNC_RELAY_INTERNAL_API_BASE`（裸机内部 Nginx 回环拓扑下设为 `http://127.0.0.1:8080`）。旧 PHP 命令 `php artisan vnc:relay` 已标记 `@deprecated`，仅保留用于紧急回退或本地兼容。下面两种守护方式按实际环境二选一。

### 1. supervisor 常驻

```ini
[program:turaidc-vnc-relay]
directory=/opt/turaidc
command=/usr/local/bin/turaidc-edge vnc-relay
environment=INTERNAL_SUBSYSTEM_SECRET="<your-32-plus-byte-secret>",VNC_RELAY_HOST="127.0.0.1",VNC_RELAY_PORT="8100",VNC_RELAY_INTERNAL_API_BASE="http://127.0.0.1:8080"
autostart=true
autorestart=true
user=www-data
```

生产环境建议拆分独立进程并优先采用下方 `systemd` 强沙箱单元（加载 `/etc/turaidc/edge.env`，避免密钥写入 Supervisor 公共配置）。

### 2. systemd 常驻（裸机）

以下内容与仓库 `deploy/systemd/turaidc-vnc-relay.service` 保持一致（默认用户 `nginx:nginx` 对齐 CentOS Stream 10 / RHEL；如在 Debian 13 / Ubuntu 部署，请改为 `www-data`，`/etc/turaidc/edge.env` 同步设为 `root:www-data` `0640`）。启动前先完成 `/usr/local/bin/turaidc-edge` 编译安装与 `/etc/turaidc/edge.env` 初始化（完整命令见 [裸机源码部署](bare-metal.md)）。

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

如需启用同仓其他 Go 边车模块，可按相同方式复用 `/etc/turaidc/edge.env` 安装仓库中的 `deploy/systemd/turaidc-egress-gateway.service` 与 `deploy/systemd/turaidc-ops-agent.service`。

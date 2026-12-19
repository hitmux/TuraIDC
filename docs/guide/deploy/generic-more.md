# 进阶操作

## 前端站点 CSP 与点击劫持

由于前端为静态 HTML，CSP应由 Nginx 执行中间操作。

默认文件位于 `deploy/nginx/frontend-csp.conf`，复制进对应 `server {}` 即可，策略含义是：

| 策略                             | 说明                                                                                                                                                                    |
| -------------------------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `script-src 'unsafe-inline'`     | 官网、控制台和管理端内联；静态托管无 nonce 可用。脚本外移至 `/assets` 后可去掉。                                                                                        |
| `script-src 'unsafe-eval'`       | 三端使用 vue-i18n 编译语言包。若接入预编译可去掉。                                                                                                                      |
| 极验域名                         | 登录验证码；`gt4.js` 使用标签加载验证库，仅放行 `static` 会在初始化阶段被拦截。                                                                                         |
| 跨源 API 源站占位符              | `deploy/nginx/frontend-csp.conf` 使用 `https://api.example.com` 占位，部署时替换为实际 `APP_URL` 源站；如启用 Cloudflare Turnstile 等外部验证脚本需按注释追加对应域名。 |
| `connect-src 'self' https: wss:` | 对接 API 源站及控制台 VNC `/ws/vnc` WebSocket 连接（官网仅保留 `https:`）。                                                                                             |
| 本地打包图标与字体               | TDesign `t-icon` 与字体已随 `/assets` 本地打包，无需放行 `tdesign.gtimg.com`。                                                                                          |
| `style-src 'unsafe-inline'`      | TDesign / Element Plus 运行时注入样式，首屏 splash 与验证码样式也是内联。                                                                                               |
| `frame-src ... alipays:`         | 控制台充值页用隐藏 iframe 拉起支付宝 App。                                                                                                                              |
| `frame-ancestors 'self'`         | 只允许同源页面嵌入（`dash.example.com` 等同域面板）。                                                                                                                   |

> [!WARNING] 警告：有关Nginx
> 在Nginx下，`add_header` 不会继承。
>
> 任一 `location` 里的 `add_header`（例如静态资源的 `Cache-Control`），都会导致该路径的`index.html` 无法使用策略，必须在该 `location` 内再贴一遍 CSP
>
> 建议存为 `snippets/frontend-csp-<端>.conf` ，然后再使用 `include`，避免出现错误。

> [!TIP] 自检
> 运行 `curl -sI https://console.example.com/ | grep -i content-security-policy` 以确认响应头存在；
>
> 若控制台出现 `Refused to load ...` 就是漏了来源，请按照上面的表格修补域名。

## SEO 部署

完整伪静态规则见 [四端 Nginx 伪静态配置](../maintain/nginx-rules.md)，本节只列出各部署方式的部分与自检方法。

### 1 两种原生部署形态

| 部署形态 | 转发规则                                                                     | 前端 shell 地址                                               | 备注                           |
| -------- | ---------------------------------------------------------------------------- | ------------------------------------------------------------- | ------------------------------ |
| 宝塔     | [宝塔部署](bt-panel.md#_3-1-站点伪静态)                                      | `file://TuraIDC工作目录/frontend-user-v3-www/dist/index.html` | 面板托管站点                   |
| 裸机部署 | [裸机部署](bare-metal.md#_7-2-www-tura-cloud-官网-静态回退-seo-动态渲染转发) | 同宝塔                                                        | 注意 API 站点强制 HTTPS 的跳转 |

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

若要启用 VNC 远程桌面功能，需运行 `vnc:relay` 进程，并将对外 WebSocket 路径（默认 `/ws/vnc`）反代到 `127.0.0.1:8100`。下面两种守护方式按实际环境二选一。

### 1. supervisor 常驻

```ini
[program:finance-vnc-relay]
directory=/path/to/TuraIDC/backend
command=php artisan vnc:relay --host=127.0.0.1 --port=8100
autostart=true
autorestart=true
user=www-data
```

也可使用 `php artisan app:serve --with-schedule` 同时托管多个服务，但生产环境建议拆分进程。

### 2. systemd 常驻（裸机）

`/etc/systemd/system/turaidc-vnc-relay.service`：

```ini
[Unit]
Description=TuraIDC VNC Relay (php artisan vnc:relay)
After=network.target

[Service]
Type=simple
User=www-data
WorkingDirectory=/opt/turaidc/backend
ExecStart=/usr/bin/php artisan vnc:relay
Restart=always
RestartSec=3

[Install]
WantedBy=multi-user.target
```

```bash
systemctl daemon-reload
systemctl enable --now turaidc-vnc-relay
ss -tlnp | grep 8100   # 确认 127.0.0.1:8100 已监听
```

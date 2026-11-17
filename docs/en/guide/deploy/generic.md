---
source: guide/deploy/generic.md
sourceHash: 74d49601b9b17904a44825fb18deb86660abf107a79c4a3ac68126a11cbf09f0
translatedAt: 2026-11-15
---

# Deployment Guide

This document explains how to deploy the TuraIDC business and finance system in production.

## 1. Environment Requirements

- Linux (Ubuntu 22.04+ / Debian 12 recommended) or Windows Server
- PHP 8.3+
- MySQL 8.0+
- Redis 6.0+
- Composer 2.x
- Node.js 20+ (for building the frontends)
- Nginx (or any static server with a reverse proxy)

> [!WARNING] Warning for PHP 8.3 users
> Use a version patched for [CVE-2026-109618](https://nvd.nist.gov/vuln/detail/cve-2026-109618) / [CVE-2026-109619](https://nvd.nist.gov/vuln/detail/cve-2026-109619).
>
> If you cannot apply the patch immediately, set `session.upload_progress.enabled=0` in php.ini / the FPM pool, restart all workers, and schedule the upgrade.

> [!TIP] Note
> The minimum compatible MySQL version is 5.7.8. MySQL 5.7 is EOL and receives compatibility support only.
>
> When backing up a 5.7 server with an 8.0 mysqldump client, add `--column-statistics=0`.
>
> **A 5.7 deployment must set `explicit_defaults_for_timestamp=ON` in the `mysqld` section of my.cnf.**

### Extensions and Disabled Functions

The PHP version, extension, and disabled-function requirements are defined in `backend/app/Support/EnvironmentRequirements.php`.

This document does not duplicate that list. Check the environment after installing dependencies:

```bash
cd backend
php artisan app:doctor          # 必选项：版本、必需扩展、禁用函数
php artisan app:doctor --all    # 附带列出建议安装但不阻断的扩展
```

> [!IMPORTANT] Note
> BaoTa Panel disables `putenv`, `proc_open`, and `symlink` by default, which breaks `.env` loading and process invocation.
>
> In BaoTa, open Software Store → PHP → Disabled Functions, remove these three functions, restart PHP, and run `php artisan app:doctor` again.

## 2. Prepare the Code

```bash
git clone https://github.com/25Cloud/TuraIDC TuraIDC
cd TuraIDC
```

## 3. Backend Deployment

### 3.1 Install Dependencies and Configure

```bash
cd backend
composer install --no-dev --optimize-autoloader
cp .env.example .env
php artisan key:generate
```

Edit `.env` and confirm the following values:

```bash
APP_ENV=production
APP_DEBUG=false

# 地址分配
APP_URL=https://api.example.com
FRONTEND_URL=https://www.example.com
CLIENT_CONSOLE_URL=https://console.example.com
ADMIN_URL=https://admin.example.com

# 数据库配置
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_DATABASE=finance
DB_USERNAME=finance
DB_PASSWORD=你的强密码

# Redis配置
CACHE_STORE=redis
REDIS_HOST=127.0.0.1
REDIS_PORT=6379
REDIS_PASSWORD=
```

> [!IMPORTANT] Note
> Use separate domains for the four addresses. These values are used when building the frontends.

### 3.2 Initialize the Database

```bash
# 创建数据库
mysql -u root -p -e "CREATE DATABASE finance CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
# 导入结构
mysql -u root -p finance < database/schema/mysql-schema.sql
# 增量迁移
php artisan migrate --force
# 写入默认配置
php artisan db:seed --class=Database\\Seeders\\SettingsSeeder
```

### 3.3 Create the Super Administrator

```bash
php artisan tinker
App\Models\AdminUser::create([
    'username' => 'admin',
    'password' => '你的强密码',
    'role_id'  => 1,
    'nickname' => '管理员',
    'status'   => 1,
]);
```

> [!TIP]
> After creating the super administrator, create other roles and staff accounts in the admin panel.

### 3.4 Configure Scheduled Tasks

Add the following `cron` entry to the system crontab:

```bash
* * * * * cd /TuraIDC根目录/backend && php artisan schedule:run >> /dev/null 2>&1
```

> [!CAUTION] Warning: do not configure multiple Cron jobs
> Do not configure multiple resident `queue:work` processes, or duplicate consumers may be created. To investigate a queue backlog, see the manual consumption command in the [Deployment and Scheduling Guide](scheduling.md).

### 3.5 Clear Caches

```bash
php artisan config:cache
php artisan route:cache
php artisan event:cache
```

## 4. Frontend Build

Run from the repository root:

```bash
pnpm install --frozen-lockfile --shamefully-hoist
pnpm run build:frontends
```

| Frontend       | Output directory                    | Port (development) |
| -------------- | ----------------------------------- | ------------------ |
| Official site   | `frontend-user-v3-www/dist/`        | 5175               |
| User console    | `frontend-user-v4-console/dist/`    | 5173               |
| Admin panel     | `frontend-admin-v3/dist/`           | 5174               |

Deploy each `dist/` directory to its corresponding Nginx site.

## 5. Nginx Configuration Example

### Backend

```nginx
server {
    listen 443 ssl http2;
    server_name api.example.com;

    root /path/to/TuraIDC/backend/public;
    index index.php;

    location / {
        try_files $uri $uri/ /index.php?$query_string;
    }

    location ~ \.php$ {
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
        fastcgi_pass unix:/run/php/php8.3-fpm.sock;
        fastcgi_read_timeout 120s;
    }

    location ~ /\.(?!well-known).* { deny all; }
}
```

### Frontend

Use the same template for all three frontends, replacing `server_name` and `root`:

```nginx
server {
    listen 443 ssl http2;
    server_name www.example.com;

    root /path/to/TuraIDC/frontend-user-v3-www/dist;
    index index.html;

    location / {
        try_files $uri $uri/ /index.html;
    }
}
```

### Frontend CSP and Clickjacking

Because the frontends are static HTML, enforce CSP in Nginx.

The default file is `deploy/nginx/frontend-csp.conf`; copy the matching block into each `server {}`. The directives mean:

| Directive                    | Meaning                                                                                                    |
| ---------------------------- | ---------------------------------------------------------------------------------------------------------- |
| `script-src 'unsafe-inline'` | The first-paint, branding, and admin bootstrap scripts are inline; remove this after moving them to `/assets`. |
| `script-src 'unsafe-eval'`   | The three frontends compile vue-i18n messages at runtime; remove this after enabling precompilation.       |
| Geetest origins              | Login CAPTCHA scripts and monitoring endpoints for the admin and console.                                   |
| `https://res.25y.cn`         | External CAPTCHA adapter SDK selected by the plugin's `script_url`.                                        |
| `https://tdesign.gtimg.com`  | The SVG sprite loaded by TDesign `t-icon` through `loadDefaultIcons`.                                      |
| `style-src 'unsafe-inline'`  | Runtime styles from TDesign and Element Plus, including first-paint and CAPTCHA styles.                   |
| `frame-src ... alipays:`     | The console recharge page launches the Alipay app through a hidden iframe.                                 |
| `frame-ancestors 'self'`     | Only same-origin pages may embed the site.                                                                |

> [!WARNING] Nginx warning
> `add_header` is not inherited in Nginx.
>
> When a `location` block declares `add_header` (for example, `Cache-Control`), repeat the CSP in that block or the `index.html` response will lose the policy.
>
> Store the policy in `snippets/frontend-csp-<app>.conf` and include it to avoid drift.

> [!TIP] Self-check
> Run `curl -sI https://console.example.com/ | grep -i content-security-policy` to confirm the response header.
>
> If the console reports `Refused to load ...`, add the missing origin from the table above.

## 6. Process Supervision (supervisor)

The scheduler drives the queue, so a resident worker is **not** required. VNC Relay (optional) is the process that needs supervision.

### VNC Relay (Optional, Console Remote Desktop)

If VNC remote desktop is enabled, run `vnc:relay` and reverse proxy the public WebSocket path (default `/ws/vnc`) to `127.0.0.1:8100`:

```ini
[program:finance-vnc-relay]
directory=/path/to/TuraIDC/backend
command=php artisan vnc:relay --host=127.0.0.1 --port=8100
autostart=true
autorestart=true
user=www-data
```

You can also use `php artisan app:serve --with-schedule` to host several services, but production should split PHP-FPM, cron, and supervisor processes.

## 7. Backup

See `backend/scripts/backup_mysql.sh` (nightly MySQL backup with 14-day retention):

```bash
bash backend/scripts/backup_mysql.sh
```

Also back up:

- The database (`mysqldump --single-transaction --routines --triggers`)
- `backend/storage/app/private/` (uploads, ticket attachments, and archived logs)
- `backend/.env` (application keys and configuration)

## 8. SEO Deployment

The official website is a Vue single-page application whose content is rendered dynamically by `SeoRenderService`.

See [Nginx rewrite rules for all four sites](../maintain/nginx-rules.md) for the complete rules. This section lists the required placement and self-checks for each deployment form.

### 8.1 Three Deployment Forms

| Deployment form        | Forwarding rules                                                                                 | Frontend shell address                                                                                                                     |
| ---------------------- | ------------------------------------------------------------------------------------------------ | ------------------------------------------------------------------------------------------------------------------------------------------ |
| BaoTa / Nginx           | [Nginx rewrite rules for all four sites](../maintain/nginx-rules.md), section 2 / [BaoTa deployment](bt-panel.md), section 4.2 | Leave empty to detect `file://TuraIDC工作目录/frontend-user-v3-www/dist/index.html`, or set `SEO_FRONTEND_SHELL_URL=file:///绝对路径/frontend-user-v3-www/dist/index.html` |
| Docker / 1Panel         | Built in; no additional configuration                                                            | Defaults to `http://frontends:8081/index.html`                                                                                            |
| Bare-metal deployment   | [Nginx rewrite rules for all four sites](../maintain/nginx-rules.md), section 2 / [Bare-metal deployment](bare-metal.md), section 7.2 | Same as BaoTa; note the API site's forced HTTPS redirect                               |

### 8.2 Environment Variables

```bash
# 官网公开地址：canonical / sitemap / JSON-LD 都以它为准。
# 不填会退化成 API 域名，全站被规范化到非 HTML 端点。
SEO_SITE_URL=https://www.你的域名.com

# 前端 shell 模板地址。源码部署留空即自动判定为 file:// 直读同机构建产物；
# 容器部署留空即用 compose 内部网络地址。只有自定义路径时才需要显式填写。
# SEO_FRONTEND_SHELL_URL=file:///www/wwwroot/你的项目/frontend-user-v3-www/dist/index.html

# shell 模板 / 渲染结果缓存秒数。站点内容发布后靠内容版本号自动失效，
# 这两个值只决定静态兜底的最长延迟。
SEO_SHELL_CACHE_TTL=600
SEO_CACHE_TTL=300
```

### 8.3 Self-check

```bash
# 1) robots 与 sitemap 必须是真实内容，不是 SPA 壳
curl -s https://www.你的域名.com/robots.txt | head -3
curl -s https://www.你的域名.com/sitemap.xml | head -c 200

# 2) 爬虫 UA 取首页：应有 canonical 与 JSON-LD，且没有 noindex
curl -s -A 'Mozilla/5.0 (compatible; Googlebot/2.1)' https://www.你的域名.com/ \
  | grep -E 'rel="canonical"|ld\+json|name="robots"'

# 3) 商品详情页应带 Product 结构化数据
curl -s -A 'Mozilla/5.0 (compatible; Googlebot/2.1)' https://www.你的域名.com/products/1 \
  | grep -o '"@type":"Product"'
```

> [!TIP] Note
> CDN origin rules apply as well, but the CDN may cache an old shell. Refresh the CDN cache when necessary.

## Related Documentation

- [BaoTa deployment project guide](bt-panel.md): panel-based deployment.
- [Docker / 1Panel deployment guide](docker-1panel.md): container deployment.
- [Bare-metal source deployment guide](bare-metal.md): deployment without a panel or containers.
- [Deployment and Scheduling Guide](scheduling.md): scheduling, queues, and operations.

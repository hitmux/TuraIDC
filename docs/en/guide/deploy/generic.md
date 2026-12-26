---
source: guide/deploy/generic.md
sourceHash: bd22448ebfe0155d5a530b868bce848286af1a37ac8b33266141477992bd74eb
translatedAt: 2026-12-26
---

# General Deployment Guide

This document describes how to deploy the TuraIDC business/finance system to a production environment.

## 1. Environment Requirements

- Linux (CentOS Stream 10 / Debian 13 / Ubuntu 24.04+ recommended) or Windows Server
- PHP 8.6+
- MySQL 8.0+
- Redis 6.0+ (or Valkey)
- Composer 2.x
- Node.js 20.19+ (for building the frontends)
- Go 1.24+ (optional; only required when compiling the `turaidc-edge` subsystems from `go-subsystems/`)
- Nginx (or any static server and reverse proxy)

> [!WARNING] Warning: Upgrading from legacy PHP 8.3/8.4 environments
> The current release (Laravel 13) requires **PHP 8.6+**. If an existing deployment is still transitioning off PHP 8.3, make sure it runs **a version patched for [CVE-2026-109618](https://nvd.nist.gov/vuln/detail/cve-2026-109618) / [CVE-2026-109619](https://nvd.nist.gov/vuln/detail/cve-2026-109619)** (or temporarily set `session.upload_progress.enabled=0` and restart all workers), and upgrade to PHP 8.6+ promptly.

> [!TIP] Note
> The minimum compatible version is MySQL 5.7.8. MySQL 5.7 is EOL and is supported for compatibility only.
>
> When backing up a 5.7 server with an 8.0 mysqldump client, add `--column-statistics=0`.
>
> **A 5.7 deployment must set `explicit_defaults_for_timestamp=ON` in the `mysqld` section of my.cnf.**

### Extensions and Disabled Functions

The PHP version, required extensions and disabled-function list live in `backend/app/Support/EnvironmentRequirements.php`.

This document does not duplicate that list. After installing the dependencies you can check at any time:

```bash
cd backend
php artisan app:doctor          # Required: version, required extensions, disabled functions
php artisan app:doctor --all    # Also list recommended but non-blocking extensions
```

> [!IMPORTANT] Note
> BaoTa Panel disables `putenv`, `proc_open` and `symlink` by default, which breaks `.env` reading and process invocation.
>
> To fix it: BaoTa → App Store → PHP → Disabled Functions, remove those three functions, restart PHP, then re-check with `php artisan app:doctor`.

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

Edit the contents of `.env`:
::: code-group

```bash [App settings]
APP_ENV=production
APP_DEBUG=false
```

```bash [URL settings]
APP_URL=https://api.example.com
FRONTEND_URL=https://www.example.com
CLIENT_CONSOLE_URL=https://console.example.com
ADMIN_URL=https://admin.example.com
```

```bash [Database settings]
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_DATABASE=finance
DB_USERNAME=finance
DB_PASSWORD=你的强密码
```

```bash [Redis settings]
CACHE_STORE=redis
REDIS_HOST=127.0.0.1
REDIS_PORT=6379
REDIS_PASSWORD=
```

> [!IMPORTANT] Multi-node deployments must use a shared cache
> Concurrency protection on the money paths (order creation, payment, refunds, upstream
> provisioning, withdrawals) relies on `Cache::lock`. `CACHE_STORE` must be **Redis**
> (or another cache shared by all nodes); with `file` or `array` those locks only hold
> on a single machine, so two or more PHP nodes would each hold their own lock — the
> protection silently disappears (duplicate orders, duplicate provisioning, duplicate refunds).
> `file` is fine for a single-node install, but switch to Redis before scaling out.

:::

> [!IMPORTANT] Note
> Give each URL a distinct domain; these addresses are used when building the frontends.

### 3.2 Initialize the Database

```bash
mysql -u root -p -e "CREATE DATABASE finance CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
mysql -u root -p finance < database/schema/mysql-schema.sql
php artisan migrate --force
php artisan db:seed --class=Database\\Seeders\\SettingsSeeder
```

### 3.3 Create the Super Administrator Account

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
> After the super administrator is created, you can create additional roles and staff accounts in the admin panel.

### 3.4 Configure Scheduled Tasks

Add the following `cron` entry to the system crontab:

```bash
* * * * * cd /TuraIDC根目录/backend && php artisan schedule:run >> /dev/null 2>&1
```

> [!CAUTION] Warning: do not run conflicting workers on the same queue
> In production, use `QUEUE_CONNECTION=redis` + `TURAIDC_EXTERNAL_QUEUE_WORKER=true` + resident `systemd` workers (`deploy/systemd/turaidc-queue-worker@.service`). Never mix legacy `queue:drain` (`@deprecated`) with resident `queue:work` processes on the same queue without `TURAIDC_EXTERNAL_QUEUE_WORKER=true`, or duplicate invoices and other issues may occur. See the [Deployment and Scheduling Guide](scheduling.md) for queue operations and manual consumption commands.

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

| Frontend         | Output directory                 | Port (development) |
| ---------------- | -------------------------------- | ------------------ |
| Official website | `frontend-user-v3-www/dist/`     | 5175               |
| User console     | `frontend-user-v4-console/dist/` | 5173               |
| Admin panel      | `frontend-admin-v3/dist/`        | 5174               |

When publishing, deploy the contents of each `dist/` to its corresponding Nginx site.

## 5. Nginx Configuration

::: code-group

```nginx [Backend settings]
server {
    listen 443 ssl http2;
    server_name api.example.com;

    root /path/to/TuraIDC/backend/public;
    index index.php;

    location / {
        try_files $uri $uri/ /index.php?$query_string;
    }

    location ^~ /media/ {
        location ~ /\. { deny all; }
        location ~* \.(?:php|phtml|phar)(?:/|$) { return 403; }
        add_header X-Content-Type-Options "nosniff" always;
        add_header X-Frame-Options "SAMEORIGIN" always;
        add_header Referrer-Policy "strict-origin-when-cross-origin" always;
        try_files $uri =404;
    }

    location ^~ /uploads/ {
        location ~ /\. { deny all; }
        location ~* \.(?:php|phtml|phar)(?:/|$) { return 403; }
        add_header X-Content-Type-Options "nosniff" always;
        add_header X-Frame-Options "SAMEORIGIN" always;
        add_header Referrer-Policy "strict-origin-when-cross-origin" always;
        try_files $uri =404;
    }

    location ~ \.php$ {
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
        fastcgi_param HTTP_PROXY "";
        fastcgi_pass unix:/run/php/php8.6-fpm.sock;  # Defaults to unix:/run/php-fpm/www.sock on CentOS Stream 10
        fastcgi_read_timeout 120s;
    }

    location ~ /\.(?!well-known).* { deny all; }
}
```

```nginx [Frontend settings]
<!-- All three frontends share this template; replace `server_name` and `root`, and include the corresponding `deploy/nginx/frontend-csp-{www,console,admin}.conf` in production -->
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

:::

See `deploy/nginx/backend-api.conf.example` for the complete hardened backend Nginx template and `deploy/nginx/frontend-csp-{www,console,admin}.conf` for the three frontend CSP header snippets.

## 6. Cron Scheduling, Liveness Probe, and Process Supervision

1. **Per-minute schedule (required) and resident queue workers (recommended)**: configure system cron to run `php artisan schedule:run` to drive `scheduler:heartbeat` and scheduled tasks; for queues, use **Redis + resident `systemd` workers** (`QUEUE_CONNECTION=redis`, `TURAIDC_EXTERNAL_QUEUE_WORKER=true`, see `deploy/systemd/turaidc-queue-worker@.service`). Legacy `QUEUE_CONNECTION=database` + `queue:drain` is marked `@deprecated` and retained only for legacy single-node compatibility:

```txt
* * * * * www-data cd /path/to/TuraIDC/backend && /usr/bin/php artisan schedule:run >> /dev/null 2>&1
```

2. **Independent liveness probe (recommended)**: to detect whole-cron or `schedule:run` outages, configure an independent systemd timer (see [Bare-metal Source Deployment](bare-metal.md)) or poll `/api/ready` from external monitoring, and set `TURAIDC_EXTERNAL_LIVENESS_LOOP=true` in `backend/.env`:

```bash
# Run standalone probe: exits with code 1 and logs [调度] 心跳停滞告警 if heartbeat is older than 180s
/usr/bin/php /path/to/TuraIDC/backend/artisan scheduler:liveness --max-age=180
```

3. **VNC Relay supervision (optional)**: when remote console access is enabled, configure the in-repo Go subsystem `turaidc-edge vnc-relay` (see [VNC Relay](generic-more.md#vnc-relay-process-console-remote-desktop) supervision setup).

## 7. Backup

See `backend/scripts/backup_mysql.sh` (backs up MySQL every night and keeps 14 days):

```bash
bash backend/scripts/backup_mysql.sh
```

Also back up:

- The database (`mysqldump --single-transaction --routines --triggers`)
- `backend/storage/app/private/` (uploaded files, invoice attachments, log archives)
- `backend/.env` (application keys and configuration)

## Related Documentation

- [BaoTa Panel Deployment Guide](bt-panel.md): panel-based deployment workflow.
- [Bare-metal Source Deployment Guide](bare-metal.md): native service deployment without a panel.
- [Deployment and Scheduling Guide](scheduling.md): scheduling, queues and operations rules.
- [Advanced Operations](generic-more.md): SEO, anti-site-hijacking and more.

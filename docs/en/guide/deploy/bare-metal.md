---
source: guide/deploy/bare-metal.md
sourceHash: a6486183609c17e41734ab5b0817f4c86688c8e89bb2a43ba9e3afe044dc3e2d
translatedAt: 2027-01-02
---

# Bare-Metal Source Deployment

For servers that do not use a control panel: a complete walkthrough of deploying TuraIDC from source with native system services. The primary baseline is **CentOS Stream 10 + SELinux (Enforcing)**, with a **Debian 13 comparison table** at the end.

## 1. Prerequisites and Ingress Topology

| Software              | CentOS Stream 10 (Primary) | Notes                                                                                                                                                                    |
| --------------------- | -------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------ |
| nginx                 | AppStream / distro repo    | 1.26+                                                                                                                                                                    |
| PHP 8.6-FPM + CLI     | Remi 10 (`php:remi-8.6`)   | Requires EPEL 10 and Remi 10 (PHP 8.6 bundles OPcache natively; no separate `php-opcache` package); Remi SCL (`php86`) is available for side-by-side runs                |
| Go 1.24+              | AppStream / official build | Build machine only: compiles `/usr/local/bin/turaidc-edge` from `go-subsystems/` (powers `vnc-relay` / `egress-gateway` / `ops-agent`)                                   |
| MySQL 8.4 LTS         | AppStream (`mysql-server`) | Ships MySQL 8.4 LTS; compatible with both MySQL 5.7.44 and 8.x                                                                                                           |
| Valkey (Redis compat) | AppStream / EPEL           | Bind `127.0.0.1:6379` only and set a strong password; service name is `valkey`                                                                                           |
| Composer              | EPEL / official installer  | 2.8+                                                                                                                                                                     |
| python3               | System built-in            | Required by `install_db.py`                                                                                                                                              |
| policycoreutils       | System / repo              | SELinux tools (`semanage`, `restorecon`, `setsebool`, `ausearch`)                                                                                                        |
| Node.js 20.19+ / pnpm | AppStream (`nodejs`)       | Server needs `nodejs` to run `production_preflight.mjs`; `pnpm` and frontend builds are **build machine only** (see section 5; small servers should not build frontends) |

Memory: 2G minimum recommended.

> [!WARNING] Note
> If you build the frontends on the server, add swap space.
>
> LXC/VE containers usually forbid `swap`; build locally and upload `dist` instead.

### Recommended Production Ingress Topology

```text
Cloudflare (CF)
  -> Edge Caddy / Nginx (+ Coraza OWASP CRS v4) :443
  -> SafeLine WAF (127.0.0.1:10080~10083)
  -> Internal Nginx (127.0.0.1:8080~8083)
  -> PHP-FPM (/run/php-fpm/www.sock) / dist / VNC Relay (127.0.0.1:8100)
```

Recommended production L2/L3 protection templates live in `deploy/security/`:

- **L2 Coraza WAF (recommended: Caddy + `coraza-caddy`)**: complete deployment and verification assets live in `deploy/security/coraza-waf/`, including `Dockerfile`, `docker-compose.yaml.example`, `conf/Caddyfile.example`, `conf/Caddyfile.staging.example`, layered rules `rules/{00,10,20,25,90}-*.conf`, the systemd unit `turaidc-coraza-waf.service.example`, audit log rotation `turaidc-coraza-audit-rotate.{py,service.example,timer.example}`, and the staging verifier `verify-staging.py`.
- **L3 SafeLine adaptation templates**: same-host loopback integration snippets live in `deploy/security/safeline-l3/IF_backend_api_l2.conf.example` and `deploy/security/safeline-l3/IF_backend_frontends_l2.conf.example`, paired with the control-plane policy template `deploy/security/safeline-turaidc-policy.example.yaml`.
- **Alternative Edge Nginx + Coraza option**: the repository retains `deploy/security/nginx-turaidc-edge.conf.example`, `deploy/security/nginx-turaidc-edge-real-ip.conf.example`, and the monolithic rules file `deploy/security/coraza-crs-v4-turaidc-exclusions.conf`. Even when using Nginx + Coraza with layered includes, make sure `deploy/security/coraza-waf/rules/90-turaidc-after-crs.conf` is loaded **after** `@owasp_crs/*.conf` so session-cookie and post-CRS exclusions take effect.

The edge layer faces Cloudflare directly and extracts the real client IP from the single-value `CF-Connecting-IP` header; SafeLine binds to loopback only and trusts `X-Real-IP` from `127.0.0.1`; internal Nginx listens on loopback only and is never exposed directly to the public internet.

> [!IMPORTANT] SafeLine Container Network Mode Prerequisite
> Using `listen: 127.0.0.1:10080~10083`, `upstreams: http://127.0.0.1:8080~8083`, and `trusted_proxies: ["127.0.0.1"]` requires `safeline-tengine` to run with `network_mode: host`. If SafeLine uses the default Docker `bridge` network, keep the two hop source IPs strictly separate (never swap them):
>
> - **Hop 1 (Edge Nginx -> SafeLine)**: source IP is the **bridge gateway IP** — put it in SafeLine's `trusted_proxies`;
> - **Hop 2 (SafeLine -> Internal Nginx)**: source IP is the **SafeLine container fixed IP / bridge subnet CIDR** — put it in internal Nginx `set_real_ip_from` **and sync it into** Laravel `.env` `TRUSTED_PROXIES` and `SECURITY_IP_ALLOWLIST`; point `upstreams` to the host bridge IP and restrict `firewalld` so only that bridge interface can reach ports `8080~8083`.

### DNS Resolution

**Private network / no public IP**: add four records to the hosts file on each client machine (for example `192.168.1.170 api.example.com`); add/remove records the same way when the server IP changes or a domain is retired.

**With a dedicated public IP**: configure resolution at your DNS provider to point at the server's public IP:

| Record type | Host    | Value                |
| ----------- | ------- | -------------------- |
| A           | api     | `<server public IP>` |
| A           | www     | `<server public IP>` |
| A           | console | `<server public IP>` |
| A           | admin   | `<server public IP>` |

- HTTPS is recommended in production: once DNS resolves, request certificates (Cloudflare Origin Certificate recommended), change the public addresses to `https://`, and set `SESSION_SECURE_COOKIE=true`.
- Wait for the TTL, then use `dig` / `ping` to confirm the domains point at the server.

## 2. Install System Dependencies (CentOS Stream 10)

```bash
dnf -y install --allowerasing dnf-plugins-core \
  ca-certificates curl jq openssl python3 nodejs tar gzip policycoreutils-python-utils \
  setools-console firewalld nginx valkey

# Enable CRB and install EPEL 10 (required by Remi on CentOS Stream 10)
dnf -y config-manager --set-enabled crb
dnf -y install epel-release || \
  dnf -y install "https://dl.fedoraproject.org/pub/epel/epel-release-latest-10.noarch.rpm"

# Install Remi 10 and enable the PHP 8.6 module stream (OPcache is built into PHP 8.6; no separate php-opcache package)
dnf -y install https://rpms.remirepo.net/enterprise/remi-release-10.rpm
dnf -y module reset php
dnf -y module enable php:remi-8.6
dnf -y install php-fpm php-cli php-mysqlnd php-gd php-zip php-intl \
  php-bcmath php-mbstring php-curl php-xml php-sodium php-pecl-redis6

# MySQL 8.4 LTS (shipped natively in CentOS Stream 10 AppStream)
dnf -y install mysql-server

# Composer (fall back to the official installer with SHA-384 verification if unavailable in repos)
if ! command -v composer >/dev/null 2>&1; then
  EXPECTED_SIG="$(curl -fsSL https://composer.github.io/installer.sig | tr -d '[:space:]')"
  curl -fsSL https://getcomposer.org/installer -o /tmp/composer-setup.php
  ACTUAL_SIG="$(/usr/bin/php -r 'echo hash_file("sha384", $argv[1]);' /tmp/composer-setup.php)"
  if [ -n "$EXPECTED_SIG" ] && [ "$EXPECTED_SIG" = "$ACTUAL_SIG" ]; then
    /usr/bin/php /tmp/composer-setup.php --install-dir=/usr/local/bin --filename=composer
  else
    echo "Composer installer SHA-384 verification failed" >&2
    rm -f /tmp/composer-setup.php
    exit 1
  fi
  rm -f /tmp/composer-setup.php
fi

systemctl enable --now mysqld valkey php-fpm nginx firewalld
```

Notes:

- Confirm the PHP extensions exist: `php -m | grep -iE "pdo_mysql|redis|gd|zip|intl|bcmath|mbstring|opcache|fileinfo|sodium"`. `putenv`/`proc_open`/`symlink` are available by default.
- If using **Remi SCL side-by-side packages** (without module streams), PHP is at `/usr/bin/php86` and the PHP-FPM socket is `/var/opt/remi/php86/run/php-fpm/www.sock`; update Nginx `fastcgi_pass`, cron, and systemd `ExecStart=` accordingly.
- To enable OPcache + Preloading (JIT disabled by default for stability and SELinux least privilege), see `deploy/php/turaidc-opcache-jit.ini` and `backend/preload.php`.
- Edit `/etc/php-fpm.d/www.conf` to set the runtime user and socket below, and comment out `listen.acl_users` so it does not override socket ownership:

```ini
user = nginx
group = nginx
listen = /run/php-fpm/www.sock
listen.owner = nginx
listen.group = nginx
listen.mode = 0660
;listen.acl_users =
```

```bash
mkdir -p /var/log/php-fpm /var/lib/php/session /var/lib/php/wsdlcache /var/lib/php/opcache
chown -R nginx:nginx /var/log/php-fpm /var/lib/php/session /var/lib/php/wsdlcache /var/lib/php/opcache
systemctl restart php-fpm
```

### Time Zone Alignment

The project uses PHP `Asia/Shanghai` and database connection `+08:00` (`config/app.php`, `config/database.php`); align them explicitly on bare metal:

```bash
timedatectl set-timezone Asia/Shanghai
cat > /etc/my.cnf.d/99-turaidc-timezone.cnf <<'CNF'
[mysqld]
default-time-zone=+08:00
CNF
systemctl restart mysqld
```

## 3. Upload the Code

```bash
# On the build machine (with Node/pnpm): create the archive
git archive --format=tar -o code.tar HEAD
tar -rf code.tar frontend-admin-v3/dist frontend-user-v3-www/dist frontend-user-v4-console/dist
# Upload. scp can silently fail in some environments; an ssh pipe with an md5 check is more reliable:
cat code.tar | ssh root@<server> 'cat > /tmp/turaidc-code.tar && md5sum /tmp/turaidc-code.tar'

# On the server: extract into the unified deployment directory
mkdir -p /opt/turaidc
tar -xf /tmp/turaidc-code.tar -C /opt/turaidc
```

## 4. Backend Deployment

### 4.1 Create the Database and Grant Privileges

Find the initial temporary root password (`grep 'temporary password' /var/log/mysqld.log`), change it, then create the database and user:

```sql
CREATE DATABASE IF NOT EXISTS turaidc CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS 'turaidc'@'127.0.0.1' IDENTIFIED BY '<strong-password>';
GRANT ALL PRIVILEGES ON turaidc.* TO 'turaidc'@'127.0.0.1';
FLUSH PRIVILEGES;
```

### 4.2 Configure Valkey Password and .env

Before putting `REDIS_PASSWORD` into `.env`, configure local Valkey (or Redis on Debian) to bind loopback only and enforce a strong password; otherwise connections fail with `ERR AUTH called without any password configured`:

```bash
# CentOS Stream 10: /etc/valkey/valkey.conf (Debian 13: /etc/redis/redis.conf)
# Update bind and requirepass safely with python3 (require non-empty single line and escape quotes/backslashes) so special characters never corrupt the config.
# Replace <your-valkey-strong-password> with a strong random password:
VALKEY_PASS='<your-valkey-strong-password>' python3 - <<'PY'
import os, pathlib, re
p = pathlib.Path("/etc/valkey/valkey.conf")
text = p.read_text(encoding="utf-8")
def set_directive(src, key, value):
    line = f"{key} {value}"
    pat = re.compile(rf"^{re.escape(key)}\s+.*$", re.M)
    if pat.search(src):
        return pat.sub(lambda _: line, src, count=1)
    return src.rstrip() + f"\n{line}\n"
text = set_directive(text, "bind", "127.0.0.1 -::1")
pw = os.environ["VALKEY_PASS"]
if not pw or "\n" in pw or "\r" in pw:
    raise SystemExit("VALKEY_PASS must be a non-empty single-line string")
quoted_pw = '"' + pw.replace("\\", "\\\\").replace('"', '\\"') + '"'
text = set_directive(text, "requirepass", quoted_pw)
p.write_text(text, encoding="utf-8")
PY
systemctl restart valkey
```

**Rename** `backend/.env.example` to `.env`, then edit its contents:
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
DB_DATABASE=turaidc
DB_USERNAME=turaidc
DB_PASSWORD=<your-strong-password>
```

```bash [Redis settings]
CACHE_STORE=redis
REDIS_HOST=127.0.0.1
REDIS_PORT=6379
REDIS_PASSWORD=<your-valkey-strong-password>
REDIS_DB=0
REDIS_CACHE_DB=1
REDIS_VOLATILE_DB=2
REDIS_CACHE_CONNECTION=cache
```

```bash [Session & Queue (enforced by preflight)]
CLIENT_SESSION_COOKIE_DOMAIN=.example.com
SESSION_DOMAIN=.example.com
SESSION_DRIVER=file
QUEUE_CONNECTION=redis
TURAIDC_EXTERNAL_QUEUE_WORKER=true
SESSION_SECURE_COOKIE=true
SESSION_HTTP_ONLY=true
SESSION_SAME_SITE=lax
```

:::
Then fix the permissions:

```bash
chown nginx:nginx .env && chmod 600 .env
```

> [!IMPORTANT] Note
> Use a distinct domain for each URL; these values are used when building the frontends. For multi-subdomain deployments, `production_preflight.mjs` strictly validates `CLIENT_SESSION_COOKIE_DOMAIN` (e.g., `.example.com`), `SESSION_DOMAIN` (must match exactly), `SESSION_DRIVER=file`, `QUEUE_CONNECTION=redis` (recommended with `TURAIDC_EXTERNAL_QUEUE_WORKER=true` and resident `systemd` workers; the `@deprecated` legacy `database` driver is also accepted for compatibility), `SESSION_SECURE_COOKIE=true`, `SESSION_HTTP_ONLY=true`, and `SESSION_SAME_SITE=lax`.
>
> When running the in-repo Go subsystems (`turaidc-edge`), also set a random `INTERNAL_SUBSYSTEM_SECRET` (at least 32 bytes) in `backend/.env` matching `/etc/turaidc/edge.env` in section 8.2 (empty values fail closed and reject startup/verification).
>
> Leave `APP_KEY` empty; `install_db.py` generates and writes it back when it detects an empty value.
>
> `INSTALL_ADMIN_PASSWORD` is a temporary password for the initial administrator `cerbo` and only applies on first initialization.
>
> Set `LOG_CHANNEL=daily` and `LOG_DAILY_DAYS=14` in `.env` (do not install `/etc/logrotate.d/turaidc` by default under CentOS Stream 10 SELinux Enforcing; see section 8.2).
>
> Isolate Redis/Valkey by workload: run security state, rate-limiting, and lock keys on a `noeviction` instance and business cache on a `volatile-lfu` instance (on single-instance deployments, separate logical DBs with `REDIS_DB=0`, `REDIS_CACHE_DB=1`, and `REDIS_VOLATILE_DB=2`).

### 4.3 Install Dependencies and Initialize

```bash
cd /opt/turaidc/backend
COMPOSER_ALLOW_SUPERUSER=1 composer install --no-dev --optimize-autoloader --no-interaction --prefer-dist
# Important: create the Laravel runtime directories before initialization (otherwise optimize:clear reports View path not found)
mkdir -p storage/framework/cache/data storage/framework/sessions storage/framework/views \
         storage/logs storage/app/public bootstrap/cache public/uploads public/media

INSTALL_ADMIN_PASSWORD='<12-plus-char-strong-password>' python3 scripts/install_db.py
```

### 4.4 Permissions

```bash
cd /opt/turaidc/backend
chown -R nginx:nginx storage bootstrap/cache public/uploads public/media
chmod -R 775 storage bootstrap/cache public/uploads public/media
```

### 4.5 Production Caches

```bash
# Complete step 4.4 chown first (and run restorecon after section 7.1 when SELinux rules are applied), then invoke artisan as nginx
su -s /bin/bash nginx -c "cd /opt/turaidc/backend && /usr/bin/php artisan optimize:clear && /usr/bin/php artisan config:cache && /usr/bin/php artisan route:cache"
```

## 5. Frontend Build and Artifacts

Run on the build machine (Node.js 20.19+, pnpm):

```bash
CI=true \
APP_URL=https://api.example.com \
FRONTEND_URL=https://www.example.com \
CLIENT_CONSOLE_URL=https://console.example.com \
ADMIN_URL=https://admin.example.com \
CLIENT_SESSION_COOKIE_DOMAIN=.example.com \
pnpm run build:frontends
```

- The build script reads public addresses from **environment variables** first, then `backend/.env`, so there is no need to change `backend/.env` on the build machine.
- Build artifacts land in each frontend directory's own `dist/`.

After the build, append the three `dist` directories to the upload archive from section 3 (`tar -rf`), or package them separately; after extraction they land in `/opt/turaidc/<frontend directory>/dist`.

## 6. Nginx Configuration (`/etc/nginx/conf.d/`)

CentOS Stream 10 / RHEL loads virtual hosts from `/etc/nginx/conf.d/*.conf`. The default `/etc/nginx/nginx.conf` ships with a built-in `server { listen 80; ... }` block; comment out or remove that default `server` block and remove `/etc/nginx/conf.d/php-fpm.conf` before deploying site configs:

```bash
rm -f /etc/nginx/conf.d/default.conf /etc/nginx/conf.d/php-fpm.conf
mkdir -p /etc/nginx/turaidc
cp /opt/turaidc/deploy/security/nginx-turaidc-edge-real-ip.conf.example /etc/nginx/turaidc/edge-real-ip.conf
cp /opt/turaidc/deploy/nginx/frontend-csp-www.conf /etc/nginx/turaidc/frontend-csp-www.conf
cp /opt/turaidc/deploy/nginx/frontend-csp-console.conf /etc/nginx/turaidc/frontend-csp-console.conf
cp /opt/turaidc/deploy/nginx/frontend-csp-admin.conf /etc/nginx/turaidc/frontend-csp-admin.conf
nginx -t && systemctl reload nginx
```

Internal sites listen on loopback `127.0.0.1:8080~8083` behind `edge Nginx + Coraza CRS v4 (:443) -> SafeLine (127.0.0.1:10080~10083)`:

::: code-group

```nginx [Internal API site]
# The four maps below belong in the global http {} block: declare them once across all site configs.
# For the complete production template, use deploy/nginx/backend-api.conf.example.
map "$upstream_http_content_security_policy|$upstream_http_x_frame_options" $turaidc_backend_api_fallback_xfo {
    default $upstream_http_x_frame_options;
    "|" "SAMEORIGIN";
}

map $upstream_http_x_content_type_options $turaidc_backend_api_xcto {
    default $upstream_http_x_content_type_options;
    "" "nosniff";
}

map $upstream_http_referrer_policy $turaidc_backend_api_referrer_policy {
    default $upstream_http_referrer_policy;
    "" "strict-origin-when-cross-origin";
}

map $upstream_http_permissions_policy $turaidc_backend_api_permissions_policy {
    default $upstream_http_permissions_policy;
    "" "camera=(), microphone=(), geolocation=()";
}

server {
    listen 127.0.0.1:8080;
    server_name api.example.com;
    root /opt/turaidc/backend/public;
    index index.php;
    client_max_body_size 100m;

    # Use 127.0.0.1 when SafeLine runs with network_mode: host.
    # For Docker bridge mode, keep the two hop source IPs strictly separate:
    #   - bridge gateway IP -> SafeLine trusted_proxies;
    #   - SafeLine container fixed IP / bridge subnet CIDR -> set_real_ip_from here + Laravel TRUSTED_PROXIES + SECURITY_IP_ALLOWLIST.
    set_real_ip_from 127.0.0.1;
    real_ip_header X-Real-IP;
    real_ip_recursive off;

    add_header Strict-Transport-Security "max-age=31536000; includeSubDomains" always;
    add_header X-Content-Type-Options $turaidc_backend_api_xcto always;
    add_header X-Frame-Options $turaidc_backend_api_fallback_xfo always;
    add_header Referrer-Policy $turaidc_backend_api_referrer_policy always;
    add_header Permissions-Policy $turaidc_backend_api_permissions_policy always;

    # Explicitly block the internal subsystem control plane from L2/L3 ingress (127.0.0.1:10080 -> 127.0.0.1:8080);
    # local Go sidecars (turaidc-edge) connect directly to the dedicated 127.0.0.1:8089 internal control-plane block below
    location = /api/internal {
        return 404;
    }
    location ^~ /api/internal/ {
        return 404;
    }
    location ~* ^/index\.php/api/internal(?:/|$) {
        return 404;
    }

    # VNC WebSocket is forwarded only by the API site to the internal Relay
    location ^~ /ws/vnc {
        proxy_http_version 1.1;
        proxy_set_header Host              $host;
        proxy_set_header X-Real-IP         $remote_addr;
        proxy_set_header X-Forwarded-For   $remote_addr;
        proxy_set_header X-Forwarded-Proto https;
        proxy_set_header Upgrade           $http_upgrade;
        proxy_set_header Connection        "upgrade";
        proxy_buffering off;
        proxy_read_timeout 3600s;
        proxy_send_timeout 3600s;
        proxy_pass http://127.0.0.1:8100;
    }

    # Static media and uploads: block dotfiles and script execution, sandbox against same-origin HTML/SVG XSS
    location ^~ /media/ {
        location ~ /\. { deny all; }
        location ~* \.(?:php|phtml|phar)(?:/|$) { return 403; }
        add_header Strict-Transport-Security "max-age=31536000; includeSubDomains" always;
        add_header Content-Security-Policy "default-src 'none'; sandbox" always;
        add_header X-Content-Type-Options "nosniff" always;
        add_header X-Frame-Options "SAMEORIGIN" always;
        add_header Referrer-Policy "strict-origin-when-cross-origin" always;
        add_header Permissions-Policy "camera=(), microphone=(), geolocation=()" always;
        try_files $uri =404;
    }

    location ^~ /uploads/ {
        location ~ /\. { deny all; }
        location ~* \.(?:php|phtml|phar)(?:/|$) { return 403; }
        add_header Strict-Transport-Security "max-age=31536000; includeSubDomains" always;
        add_header Content-Security-Policy "default-src 'none'; sandbox" always;
        add_header X-Content-Type-Options "nosniff" always;
        add_header X-Frame-Options "SAMEORIGIN" always;
        add_header Referrer-Policy "strict-origin-when-cross-origin" always;
        add_header Permissions-Policy "camera=(), microphone=(), geolocation=()" always;
        try_files $uri =404;
    }

    location / {
        try_files $uri $uri/ /index.php?$query_string;
    }

    location ~ ^/index\.php(/|$) {
        fastcgi_pass unix:/run/php-fpm/www.sock;
        fastcgi_split_path_info ^(.+\.php)(/.*)$;
        include fastcgi_params;
        # After realip runs, $remote_addr holds the client IP and $realip_remote_addr is the loopback/bridge proxy.
        # In inverted WAF loopback mode, edge Nginx and SafeLine already terminate TLS, so pin HTTPS and proto explicitly.
        fastcgi_param REMOTE_ADDR $realip_remote_addr;
        fastcgi_param HTTP_X_FORWARDED_FOR $remote_addr;
        fastcgi_param HTTP_X_FORWARDED_PROTO https;
        fastcgi_param HTTP_X_FORWARDED_PORT 443;
        fastcgi_param HTTPS on;
        fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
        fastcgi_param HTTP_PROXY "";
        # Hide PHP security headers so the server-level upstream-priority maps emit them once (preserving no-referrer overrides)
        fastcgi_hide_header X-Frame-Options;
        fastcgi_hide_header X-Content-Type-Options;
        fastcgi_hide_header Referrer-Policy;
        fastcgi_hide_header Permissions-Policy;
    }

    # Block direct execution of any .php file outside the front controller
    location ~ \.php$ {
        return 404;
    }

    location ~ /\.(?!well-known) {
        deny all;
    }
}

# Dedicated loopback-only internal control-plane server block (for local Go sidecar turaidc-edge calls to /api/internal/v1/*;
# in inverted WAF loopback mode, 127.0.0.1:8080 serves public origin traffic from SafeLine :10080, so use 127.0.0.1:8089
# for physical isolation; in standalone TLS mode this matches the bottom 127.0.0.1:8080 block in deploy/nginx/backend-api.conf.example)
server {
    listen 127.0.0.1:8089;
    server_name 127.0.0.1 localhost api.example.com;
    server_tokens off;
    root /opt/turaidc/backend/public;
    index index.php;

    allow 127.0.0.1;
    deny all;

    location = /api/health {
        try_files $uri /index.php?$query_string;
    }

    location = /api/ready {
        try_files $uri /index.php?$query_string;
    }

    location ^~ /api/internal/v1/ {
        try_files $uri /index.php?$query_string;
    }

    location ~ ^/index\.php(/|$) {
        fastcgi_pass unix:/run/php-fpm/www.sock;
        fastcgi_split_path_info ^(.+\.php)(/.*)$;
        include fastcgi_params;
        fastcgi_param REMOTE_ADDR 127.0.0.1;
        fastcgi_param HTTP_X_FORWARDED_FOR 127.0.0.1;
        fastcgi_param HTTP_X_FORWARDED_PROTO https;
        fastcgi_param HTTP_X_FORWARDED_PORT 443;
        fastcgi_param HTTPS on;
        fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
        fastcgi_param PATH_INFO $fastcgi_path_info;
        fastcgi_param HTTP_PROXY "";
        fastcgi_index index.php;
    }

    location / {
        return 404;
    }
}
```

```nginx [Internal WWW site]
server {
    listen 127.0.0.1:8081;
    server_name www.example.com;
    root /opt/turaidc/frontend-user-v3-www/dist;
    index index.html;

    # Use 127.0.0.1 for SafeLine network_mode: host; use the SafeLine container fixed IP / bridge subnet CIDR for bridge mode
    set_real_ip_from 127.0.0.1;
    real_ip_header X-Real-IP;
    real_ip_recursive off;

    include /etc/nginx/turaidc/frontend-csp-www.conf;

    location = / {
        limit_except GET HEAD { deny all; }
        proxy_pass http://127.0.0.1:8080/seo/www;
        proxy_set_header Host              api.example.com;
        proxy_set_header X-Real-IP         $remote_addr;
        proxy_set_header X-Forwarded-For   $remote_addr;
        proxy_set_header X-Forwarded-Proto https;
        proxy_hide_header Strict-Transport-Security;
        proxy_hide_header Content-Security-Policy;
        proxy_hide_header X-Frame-Options;
        proxy_hide_header X-Content-Type-Options;
        proxy_hide_header Referrer-Policy;
        proxy_hide_header Permissions-Policy;
    }

    location ~ ^/(robots\.txt|sitemap\.xml)$ {
        limit_except GET HEAD { deny all; }
        proxy_pass http://127.0.0.1:8080;
        proxy_set_header Host              api.example.com;
        proxy_set_header X-Real-IP         $remote_addr;
        proxy_set_header X-Forwarded-For   $remote_addr;
        proxy_set_header X-Forwarded-Proto https;
        proxy_hide_header Strict-Transport-Security;
        proxy_hide_header Content-Security-Policy;
        proxy_hide_header X-Frame-Options;
        proxy_hide_header X-Content-Type-Options;
        proxy_hide_header Referrer-Policy;
        proxy_hide_header Permissions-Policy;
    }

    # Two-segment /products/{id}, three-segment, and four-segment /products/{typeSlug}/{level2}/{level3}/{product} SEO prerender
    # Full reference rules live in deploy/nginx/idc.25y.cn.rewrite.conf
    location ~ ^/products/([0-9]+|[^/]+/[0-9]+/[0-9]+(/[0-9]+)?)/?$ {
        limit_except GET HEAD { deny all; }
        rewrite ^/(.*)$ /seo/www/$1 break;
        proxy_pass http://127.0.0.1:8080;
        proxy_set_header Host              api.example.com;
        proxy_set_header X-Real-IP         $remote_addr;
        proxy_set_header X-Forwarded-For   $remote_addr;
        proxy_set_header X-Forwarded-Proto https;
        proxy_hide_header Strict-Transport-Security;
        proxy_hide_header Content-Security-Policy;
        proxy_hide_header X-Frame-Options;
        proxy_hide_header X-Content-Type-Options;
        proxy_hide_header Referrer-Policy;
        proxy_hide_header Permissions-Policy;
    }

    # Solution detail pages (/solutions/{key})
    location ~ ^/solutions/[a-z0-9-]+/?$ {
        limit_except GET HEAD { deny all; }
        rewrite ^/(.*)$ /seo/www/$1 break;
        proxy_pass http://127.0.0.1:8080;
        proxy_set_header Host              api.example.com;
        proxy_set_header X-Real-IP         $remote_addr;
        proxy_set_header X-Forwarded-For   $remote_addr;
        proxy_set_header X-Forwarded-Proto https;
        proxy_hide_header Strict-Transport-Security;
        proxy_hide_header Content-Security-Policy;
        proxy_hide_header X-Frame-Options;
        proxy_hide_header X-Content-Type-Options;
        proxy_hide_header Referrer-Policy;
        proxy_hide_header Permissions-Policy;
    }

    location ~ ^/(notices|help)(/[0-9]+)?/?$ {
        limit_except GET HEAD { deny all; }
        rewrite ^/(.*)$ /seo/www/$1 break;
        proxy_pass http://127.0.0.1:8080;
        proxy_set_header Host              api.example.com;
        proxy_set_header X-Real-IP         $remote_addr;
        proxy_set_header X-Forwarded-For   $remote_addr;
        proxy_set_header X-Forwarded-Proto https;
        proxy_hide_header Strict-Transport-Security;
        proxy_hide_header Content-Security-Policy;
        proxy_hide_header X-Frame-Options;
        proxy_hide_header X-Content-Type-Options;
        proxy_hide_header Referrer-Policy;
        proxy_hide_header Permissions-Policy;
    }

    location ~ ^/[^./]+/?$ {
        limit_except GET HEAD { deny all; }
        rewrite ^/(.*)$ /seo/www/$1 break;
        proxy_pass http://127.0.0.1:8080;
        proxy_set_header Host              api.example.com;
        proxy_set_header X-Real-IP         $remote_addr;
        proxy_set_header X-Forwarded-For   $remote_addr;
        proxy_set_header X-Forwarded-Proto https;
        proxy_hide_header Strict-Transport-Security;
        proxy_hide_header Content-Security-Policy;
        proxy_hide_header X-Frame-Options;
        proxy_hide_header X-Content-Type-Options;
        proxy_hide_header Referrer-Policy;
        proxy_hide_header Permissions-Policy;
    }

    location / {
        try_files $uri $uri/ /index.html;
        # Re-include CSP snippet because add_header inside location overrides server-level add_header inheritance
        include /etc/nginx/turaidc/frontend-csp-www.conf;
        add_header X-Robots-Tag "noindex, follow" always;
    }
}
```

```nginx [Internal Console/Admin]
server {
    listen 127.0.0.1:8082;
    server_name console.example.com;   # Same for admin: listen 127.0.0.1:8083 with its root and CSP snippet
    root /opt/turaidc/frontend-user-v4-console/dist;
    index index.html;

    # Use 127.0.0.1 for SafeLine network_mode: host; use the SafeLine container fixed IP / bridge subnet CIDR for bridge mode
    set_real_ip_from 127.0.0.1;
    real_ip_header X-Real-IP;
    real_ip_recursive off;

    include /etc/nginx/turaidc/frontend-csp-console.conf;

    location / {
        try_files $uri $uri/ /index.html;
    }
}
```

:::

> [!WARNING] Note
> Apply `deploy/nginx/backend-api.conf.example` (defaulting to `/run/php-fpm/www.sock`, setting `X-Content-Type-Options: nosniff`, and blocking PHP execution under `/media/` and `/uploads/`) together with `deploy/nginx/frontend-csp-{www,console,admin}.conf`. On the edge layer, prefer `deploy/security/coraza-waf/` (Caddy + `coraza-caddy`) or the alternative `deploy/security/nginx-turaidc-edge.conf.example` to forward traffic to local SafeLine (`127.0.0.1:10080~10083`, see `deploy/security/safeline-l3/IF_backend_{api,frontends}_l2.conf.example`). See `deploy/nginx/idc.25y.cn.rewrite.conf` for the four-segment product URL SEO rewrite reference.

## 7. SELinux (Enforcing) and firewalld Configuration

Production CentOS Stream 10 hosts **must keep SELinux Enforcing** (never run `setenforce 0` or set it to `disabled` as a workaround).

### 7.1 File Contexts and Booleans

```bash
# Confirm Enforcing mode
getenforce

# Allow Nginx / PHP-FPM outbound network connections (reverse proxy, upstreams, Turnstile, SMTP) and DB/Valkey connections
setsebool -P httpd_can_network_connect 1
setsebool -P httpd_can_network_connect_db 1

# Apply broad-to-narrow fcontext rules idempotently: label the application root read-only first (-m updates existing rules)
semanage fcontext -m -t httpd_sys_content_t "/opt/turaidc(/.*)?" 2>/dev/null || \
  semanage fcontext -a -t httpd_sys_content_t "/opt/turaidc(/.*)?"

# Then override writable Laravel runtime and upload directories
for dir in \
  /opt/turaidc/backend/storage \
  /opt/turaidc/backend/bootstrap/cache \
  /opt/turaidc/backend/public/uploads \
  /opt/turaidc/backend/public/media; do
  semanage fcontext -m -t httpd_sys_rw_content_t "${dir}(/.*)?" 2>/dev/null || \
    semanage fcontext -a -t httpd_sys_rw_content_t "${dir}(/.*)?"
done

# Restore contexts once at the end so broad rules never overwrite writable labels
restorecon -Rv /opt/turaidc
```

> [!NOTE] Deploying Plugins under EL10 SELinux Enforcing
> Keep `backend/plugins/` read-only with the `httpd_sys_content_t` context. Deploy plugins offline or via CI in production (run `restorecon -Rv /opt/turaidc/backend/plugins` after upload) rather than relaxing write permissions or disabling SELinux.

### 7.2 Register Port Labels (`http_port_t`)

Register internal Nginx ports (`8080`, `8081`, `8082`, `8083`), the dedicated internal control-plane port (`8089`), VNC Relay (`8100`), and local SafeLine loopback ports (`10080~10083`) as `http_port_t`. On CentOS Stream 10, port `8080` defaults to `http_cache_port_t`, so try `-m` (modify) before `-a` (add):

```bash
for port in 8080 8081 8082 8083 8089 8100 10080 10081 10082 10083; do
  semanage port -m -t http_port_t -p tcp "$port" 2>/dev/null || \
    semanage port -a -t http_port_t -p tcp "$port"
done
semanage port -l | grep http_port_t
```

### 7.3 Restrict firewalld to Cloudflare Origin Ranges

Because edge Nginx reads `CF-Connecting-IP` directly from Cloudflare, only Cloudflare's official IP ranges should reach port `443/tcp` (or enable CF Authenticated Origin Pulls mTLS):

```bash
# Download Cloudflare official ranges into temp files and verify non-empty line counts before updating firewalld
CF_V4_FILE="$(mktemp)"
CF_V6_FILE="$(mktemp)"
trap 'rm -f "$CF_V4_FILE" "$CF_V6_FILE"' EXIT

curl -fsSL https://www.cloudflare.com/ips-v4 -o "$CF_V4_FILE"
curl -fsSL https://www.cloudflare.com/ips-v6 -o "$CF_V6_FILE"

[ -s "$CF_V4_FILE" ] && [ "$(grep -cE '^[0-9./]+$' "$CF_V4_FILE")" -ge 10 ] || { echo "Failed to fetch valid Cloudflare IPv4 CIDRs" >&2; exit 1; }
[ -s "$CF_V6_FILE" ] && [ "$(grep -cE '^[0-9a-fA-F:./]+$' "$CF_V6_FILE")" -ge 5 ] || { echo "Failed to fetch valid Cloudflare IPv6 CIDRs" >&2; exit 1; }

firewall-cmd --permanent --new-ipset=cloudflare_v4 --type=hash:net --option=family=inet 2>/dev/null || true
firewall-cmd --permanent --new-ipset=cloudflare_v6 --type=hash:net --option=family=inet6 2>/dev/null || true

# Use || [ -n "$cidr" ] so the last CIDR line is never dropped if no trailing newline is present;
# use if/fi so blank lines never abort scripts running under set -e.
while IFS= read -r cidr || [ -n "$cidr" ]; do
  cidr="${cidr%$'\r'}"
  if [ -n "$cidr" ]; then
    firewall-cmd --permanent --ipset=cloudflare_v4 --add-entry="$cidr"
  fi
done < "$CF_V4_FILE"
while IFS= read -r cidr || [ -n "$cidr" ]; do
  cidr="${cidr%$'\r'}"
  if [ -n "$cidr" ]; then
    firewall-cmd --permanent --ipset=cloudflare_v6 --add-entry="$cidr"
  fi
done < "$CF_V6_FILE"

# Specify family="ipv4" / family="ipv6" explicitly and chain with && so default open http/https
# services are removed and firewalld reloads only after both Cloudflare allowlist rules succeed.
firewall-cmd --permanent --add-rich-rule='rule family="ipv4" source ipset=cloudflare_v4 port port=443 protocol=tcp accept' && \
  firewall-cmd --permanent --add-rich-rule='rule family="ipv6" source ipset=cloudflare_v6 port port=443 protocol=tcp accept' && \
  { firewall-cmd --permanent --remove-service=http 2>/dev/null || true; } && \
  { firewall-cmd --permanent --remove-service=https 2>/dev/null || true; } && \
  firewall-cmd --reload
```

> [!WARNING] SafeLine Management Port and Docker `firewalld` Bypass
>
> - SafeLine's official default management console port is `9443`, while this repository's same-host isolated L2+L3 example (`deploy/security/safeline-turaidc-policy.example.yaml`) uses `19443`. Whichever port you configure, **never expose it publicly**; bind it to loopback or restrict it to a private LAN / SSH tunnel.
> - Docker's default `-p host:container` publishing writes `iptables`/`nftables` PREROUTING rules that bypass `firewalld`. Always run `safeline-tengine` with `network_mode: host` bound strictly to `127.0.0.1:10080~10083`.

### 7.4 Troubleshooting AVC Denials

When hitting 502 / Permission denied / socket connect errors, check SELinux audit logs first:

```bash
ausearch -m avc -ts recent
# Show human-readable explanations and minimal fix suggestions (avoid broad custom modules)
ausearch -m avc -ts recent | audit2why
```

## 8. Scheduling and Daemons

### 8.1 Per-Minute Scheduling (cron)

`/etc/cron.d/turaidc` (the filename must not contain a dot, owned by root, mode 644):

```txt
* * * * * nginx cd /opt/turaidc/backend && /usr/bin/php artisan schedule:run >> /dev/null 2>&1
```

### 8.2 Independent Scheduler Liveness Probe, Queue Workers, and Go Subsystems (`turaidc-edge`)

`scheduler:liveness` runs inside `schedule:run` by default; if cron stops or a broken `PATH` prevents `schedule:run` from executing, the in-schedule probe stops with it. In production, trigger the probe from a **separate path independent of `schedule:run`**, and set `TURAIDC_EXTERNAL_LIVENESS_LOOP=true` in `backend/.env` to disable the duplicate in-schedule run.

Meanwhile, VNC Relay is powered by the in-repo Go subsystem `/usr/local/bin/turaidc-edge vnc-relay` (legacy PHP `php artisan vnc:relay` is marked `@deprecated`) and loads a **minimal-privilege environment file `/etc/turaidc/edge.env`** (never pass the full `backend/.env` containing `APP_KEY` or `DB_PASSWORD` into Go sidecar processes):

```bash
# 1) Build and install the Go multi-subcommand binary /usr/local/bin/turaidc-edge (can be compiled on a build machine)
cd /opt/turaidc/go-subsystems
go build -trimpath -o /usr/local/bin/turaidc-edge ./cmd/turaidc-edge
chmod 0755 /usr/local/bin/turaidc-edge

# 2) Initialize the minimal-privilege Go sidecar env file (group nginx on CentOS Stream 10; www-data on Debian 13)
install -d -m 0750 /etc/turaidc
install -m 0640 -o root -g nginx /opt/turaidc/deploy/systemd/edge.env.example /etc/turaidc/edge.env
# Edit /etc/turaidc/edge.env and verify at least these two values:
#   INTERNAL_SUBSYSTEM_SECRET (set to the same 32+ byte random value as backend/.env)
#   VNC_RELAY_INTERNAL_API_BASE=http://127.0.0.1:8089
# (In inverted WAF loopback mode, 127.0.0.1:8080 serves SafeLine :10080 traffic and returns 404 for /api/internal,
#  so local Go sidecars connect to the dedicated internal control-plane port http://127.0.0.1:8089; in standalone TLS
#  mode this corresponds to http://127.0.0.1:8080 in deploy/nginx/backend-api.conf.example. If ops-agent is enabled,
#  also point OPS_AGENT_HEALTH_URL / OPS_AGENT_READY_URL / OPS_AGENT_FLUSH_IP_BAN_URL to the same internal endpoint)

# 3) Install and start systemd units (default user/group is nginx:nginx for CentOS Stream 10)
install -m 644 /opt/turaidc/deploy/systemd/turaidc-scheduler-liveness.service /etc/systemd/system/
install -m 644 /opt/turaidc/deploy/systemd/turaidc-scheduler-liveness.timer /etc/systemd/system/
install -m 644 /opt/turaidc/deploy/systemd/turaidc-vnc-relay.service /etc/systemd/system/
install -m 644 /opt/turaidc/deploy/systemd/turaidc-queue-worker@.service /etc/systemd/system/
# Optionally install additional Go sidecar units (egress gateway / ops agent):
# install -m 644 /opt/turaidc/deploy/systemd/turaidc-egress-gateway.service /etc/systemd/system/
# install -m 644 /opt/turaidc/deploy/systemd/turaidc-ops-agent.service /etc/systemd/system/

systemctl daemon-reload
systemctl enable --now \
  turaidc-scheduler-liveness.timer \
  turaidc-vnc-relay.service
systemctl status turaidc-scheduler-liveness.timer turaidc-vnc-relay.service

# 4) [Recommended production mode] Enable resident Redis queue systemd workers (set QUEUE_CONNECTION=redis
#    and TURAIDC_EXTERNAL_QUEUE_WORKER=true in backend/.env first; enable all required queues, and for
#    long-running queues like automation-heavy use systemctl edit to raise --timeout=3600 and TimeoutStopSec=3660):
systemctl enable --now \
  turaidc-queue-worker@default.service \
  turaidc-queue-worker@provision.service \
  turaidc-queue-worker@referral.service \
  turaidc-queue-worker@notification.service \
  turaidc-queue-worker@coupon.service \
  turaidc-queue-worker@automation.service \
  turaidc-queue-worker@automation-fast.service \
  turaidc-queue-worker@automation-heavy.service

# [Optional Go sidecars] Enable after verifying matching settings in /etc/turaidc/edge.env and backend/.env:
# systemctl enable --now turaidc-egress-gateway.service turaidc-ops-agent.service
```

> [!IMPORTANT] Log Rotation and Queue Mutual Exclusion
>
> - **Log rotation**: under SELinux Enforcing, `logrotate_t` accessing `httpd_sys_rw_content_t` triggers AVC denials, so **do not** install `/etc/logrotate.d/turaidc` by default. Set `LOG_CHANNEL=daily` and `LOG_DAILY_DAYS=14` in `backend/.env` instead (`deploy/logrotate/turaidc` is only a fallback for non-SELinux hosts).
> - **Queue mutual exclusion**: the recommended setup is `QUEUE_CONNECTION=redis` + `TURAIDC_EXTERNAL_QUEUE_WORKER=true` + the resident `turaidc-queue-worker@.service` units above; after upgrades, run `su -s /bin/bash nginx -c "cd /opt/turaidc/backend && /usr/bin/php artisan queue:restart"` to reload workers gracefully. If you still run the `@deprecated` legacy `QUEUE_CONNECTION=database` + per-minute `queue:drain` compatibility mode, keep `TURAIDC_EXTERNAL_QUEUE_WORKER=false` and **never** start `turaidc-queue-worker@.service` concurrently.

Alerting criteria:

- A non-zero exit code (`1`) indicates a stale heartbeat and marks the systemd unit as failed (hook into `OnFailure=` or your monitoring agent);
- A structured error log `[调度] 心跳停滞告警` (with `source: scheduler:liveness`, `latest_heartbeat`, `max_age_seconds`) is written to `backend/storage/logs/laravel-YYYY-MM-DD.log` (or `laravel.log` under the `single` channel);
- Pair this with external HTTP monitoring against `/api/ready` to verify HTTP `200`, `data.status === "ready"`, and `data.checks.scheduler === true` (plus `data.checks.scheduler_liveness === true`).

### 8.3 Resident VNC Relay

`deploy/systemd/turaidc-vnc-relay.service` runs `/usr/local/bin/turaidc-edge vnc-relay` with `/etc/turaidc/edge.env` (defaulting to `nginx:nginx` for CentOS Stream 10; on Debian 13, replace it with `www-data`). See [Advanced Operations - systemd](generic-more.md#_2-systemd-bare-metal) for the complete unit example.

## 9. Deployment Verification

```bash
# Read-only preflight for runtime env, Nginx PHP-FPM socket, and SELinux Enforcing readiness
node /opt/turaidc/backend/scripts/production_preflight.mjs \
  --env /opt/turaidc/backend/.env \
  --nginx-conf /etc/nginx/conf.d/turaidc-api.conf

curl -s -H "Host: api.example.com" http://127.0.0.1:8080/api/health   # {"status":"alive"}
curl -s -H "Host: api.example.com" http://127.0.0.1:8080/api/ready    # status: ready
```

## 10. Upgrading

```bash
# On the build machine: repackage the new commit (with rebuilt dist), upload and extract over /opt/turaidc
# On the server:
cd /opt/turaidc/backend
COMPOSER_ALLOW_SUPERUSER=1 composer install --no-dev --optimize-autoloader
chown -R nginx:nginx storage bootstrap/cache public/uploads public/media
restorecon -Rv storage bootstrap/cache public/uploads public/media
su -s /bin/bash nginx -c "cd /opt/turaidc/backend && /usr/bin/php artisan migrate --force"
su -s /bin/bash nginx -c "cd /opt/turaidc/backend && /usr/bin/php artisan optimize:clear && /usr/bin/php artisan config:cache && /usr/bin/php artisan route:cache"
# If external systemd queue workers are enabled (TURAIDC_EXTERNAL_QUEUE_WORKER=true), restart them gracefully:
su -s /bin/bash nginx -c "cd /opt/turaidc/backend && /usr/bin/php artisan queue:restart"
systemctl restart php-fpm
systemctl status turaidc-vnc-relay   # relay is supervised by systemd; usually no action needed
```

Back up the database before upgrading; rollback guidance is in the [Deployment and Scheduling Guide](scheduling.md).

## 11. Debian 13 Comparison Table

CI runs `deploy/ci/verify-native-deploy.sh` on both **CentOS Stream 10** and **Debian 13 (trixie)**. When deploying on Debian 13, apply these equivalents:

| Item                | CentOS Stream 10 (Primary)                                                     | Debian 13 (trixie)                                                                                                                                                                                 |
| ------------------- | ------------------------------------------------------------------------------ | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Packages / PHP      | `dnf` + EPEL 10 + Remi 10 (`php:remi-8.6`, OPcache built in)                   | `apt-get` + Sury PHP repo (`packages.sury.org/php`, install `php8.6-*`)                                                                                                                            |
| Redis-compatible    | `valkey` (`valkey-server` / `valkey-cli`)                                      | `redis-server` (`redis-cli`)                                                                                                                                                                       |
| MySQL service       | `mysqld` (AppStream `mysql-server`, ships MySQL 8.4 LTS)                       | `mysql` (MySQL 8.4 LTS official APT repo)                                                                                                                                                          |
| Runtime user/group  | `nginx:nginx`                                                                  | `www-data:www-data`                                                                                                                                                                                |
| PHP-FPM socket      | `/run/php-fpm/www.sock` (Remi SCL: `/var/opt/remi/php86/run/php-fpm/www.sock`) | `/run/php/php8.6-fpm.sock`                                                                                                                                                                         |
| PHP-FPM service     | `php-fpm`                                                                      | `php8.6-fpm`                                                                                                                                                                                       |
| Nginx site dir      | `/etc/nginx/conf.d/*.conf` (remove default server in `nginx.conf`)             | `/etc/nginx/sites-available/` symlinked to `sites-enabled/`                                                                                                                                        |
| Nginx snippet dir   | `/etc/nginx/turaidc/`                                                          | `/etc/nginx/snippets/`                                                                                                                                                                             |
| systemd / logrotate | Use repository defaults `User=nginx` / `/etc/turaidc/edge.env` as `root:nginx` | Use a systemd drop-in (`turaidc-*.service.d/debian.conf`) overriding `User=www-data` / `Group=www-data`; `/etc/turaidc/edge.env` as `root:www-data`; replace logrotate with `su www-data www-data` |
| MAC                 | SELinux (Enforcing, `semanage` / `setsebool` / `restorecon`)                   | AppArmor by default (SELinux commands not applicable)                                                                                                                                              |
| Firewall            | `firewalld` (ipset allowing only Cloudflare origin ranges)                     | `nftables` / `ufw` (allow only Cloudflare origin ranges)                                                                                                                                           |

## Related Documentation

- [Deployment Guide](generic.md): general deployment steps.
- [Nginx Rewrite Rules for the Four Sites](../maintain/nginx-rules.md): site rewrite rules.

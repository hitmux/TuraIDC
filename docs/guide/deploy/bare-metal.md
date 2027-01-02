# 裸机源码部署

面向不使用面板的服务器：以系统原生服务从源码部署 TuraIDC 的完整流程。默认基线为 **CentOS Stream 10 + SELinux（Enforcing）**，末尾附 **Debian 13 对照差异表**。

## 1. 前置环境与入口拓扑

| 软件                  | CentOS Stream 10（主基线） | 说明                                                                                                                            |
| --------------------- | -------------------------- | ------------------------------------------------------------------------------------------------------------------------------- |
| nginx                 | AppStream / 发行版仓库     | 1.26+                                                                                                                           |
| PHP 8.6-FPM + CLI     | Remi 10（`php:remi-8.6`）  | 需安装 EPEL 10 与 Remi 10（PHP 8.6 已内置 OPcache，无需单独安装 `php-opcache`）；多版本并行可选 Remi SCL（`php86`）             |
| Go 1.24+              | AppStream / 官方二进制     | 仅构建机需要：从 `go-subsystems/` 编译 `/usr/local/bin/turaidc-edge`（承载 `vnc-relay` / `egress-gateway` / `ops-agent`）       |
| MySQL 8.4 LTS         | AppStream (`mysql-server`) | 自带 MySQL 8.4 LTS，兼容 MySQL 5.7.44 与 8.x                                                                                    |
| Valkey（Redis 兼容）  | AppStream / EPEL           | 仅监听 `127.0.0.1:6379`，生产务必设置强密码；服务名 `valkey`                                                                    |
| Composer              | EPEL / 官方安装器          | 2.8+                                                                                                                            |
| python3               | 系统自带                   | `install_db.py` 依赖                                                                                                            |
| policycoreutils       | 系统自带 / 仓库            | SELinux 工具（`semanage`、`restorecon`、`setsebool`、`ausearch`）                                                               |
| Node.js 20.19+ / pnpm | AppStream（`nodejs`）      | 服务器运行 `production_preflight.mjs` 需要 `nodejs`；`pnpm` 与前端构建**仅构建机需要**（见第 5 节，小内存服务器不建议构建前端） |

内存：最低建议 2G；

> [!WARNING] 注意
> 若要在服务器上构建前端，须另加 swap
>
> LXC/VE 类容器通常被禁止使用 `swap`，建议改为本机构建并上传 dist。

### 推荐生产入口拓扑

```text
Cloudflare (CF)
  -> Edge Caddy / Nginx (+ Coraza OWASP CRS v4) :443
  -> SafeLine WAF (127.0.0.1:10080~10083)
  -> Internal Nginx (127.0.0.1:8080~8083)
  -> PHP-FPM (/run/php-fpm/www.sock) / dist / VNC Relay (127.0.0.1:8100)
```

推荐生产 L2 / L3 防护栈模板位于 `deploy/security/`：

- **L2 Coraza WAF（推荐 Caddy + `coraza-caddy`）**：完整部署与校验资产位于 `deploy/security/coraza-waf/`，包含 `Dockerfile`、`docker-compose.yaml.example`、`conf/Caddyfile.example`、`conf/Caddyfile.staging.example`、分层规则 `rules/{00,10,20,25,90}-*.conf`、systemd 服务单元 `turaidc-coraza-waf.service.example`、审计日志轮转 `turaidc-coraza-audit-rotate.{py,service.example,timer.example}` 以及预发布验收脚本 `verify-staging.py`。
- **L3 SafeLine 适配模板**：同机回环接入片段位于 `deploy/security/safeline-l3/IF_backend_api_l2.conf.example` 与 `deploy/security/safeline-l3/IF_backend_frontends_l2.conf.example`，配套控制面策略模板为 `deploy/security/safeline-turaidc-policy.example.yaml`。
- **备选边缘 Nginx + Coraza 方案**：仓库仍保留 `deploy/security/nginx-turaidc-edge.conf.example`、`deploy/security/nginx-turaidc-edge-real-ip.conf.example` 与单文件规则 `deploy/security/coraza-crs-v4-turaidc-exclusions.conf`；若采用 Nginx + Coraza 分层加载，也务必在 `@owasp_crs/*.conf` **之后**加载 `deploy/security/coraza-waf/rules/90-turaidc-after-crs.conf`，以确保会话 Cookie 与定向后置规则生效。

边缘层直面 Cloudflare 并通过单值头 `CF-Connecting-IP` 清洗真实访客 IP；SafeLine 仅监听本机回环并信任 `127.0.0.1` 的 `X-Real-IP`；内部 Nginx 仅监听本机回环且不直接暴露公网。

> [!IMPORTANT] SafeLine 容器网络模式前提
> 仅当 `safeline-tengine` 使用 `network_mode: host` 时，才可直接使用 `listen: 127.0.0.1:10080~10083`、`upstreams: http://127.0.0.1:8080~8083` 与 `trusted_proxies: ["127.0.0.1"]`。若使用默认 Docker `bridge` 网络，必须严格区分两跳源 IP（切勿填反）：
>
> - **第一跳（边缘 Nginx -> SafeLine）**：源 IP 为「网桥网关 IP」，填入 SafeLine 自身 `trusted_proxies`；
> - **第二跳（SafeLine -> 内部 Nginx）**：源 IP 为「SafeLine 容器固定 IP / 网桥子网 CIDR」，填入内部 Nginx `set_real_ip_from` **并同步填入** Laravel `.env` 的 `TRUSTED_PROXIES` 与 `SECURITY_IP_ALLOWLIST`；同时 `upstreams` 指向宿主机网桥 IP，在 `firewalld` 中仅放行该网桥接口访问 `8080~8083`。

### 域名解析

**内网 / 无公网部署**：在访问端机器的 hosts 中添加四条记录（如 `192.168.1.170 api.example.com` 等）；更换服务器 IP /域名下线时同理增删。

**有独立公网 IP**：到域名所在 DNS 服务商控制台配置解析并指向服务器公网 IP：

| 记录类型 | 主机记录 | 记录值            |
| -------- | -------- | ----------------- |
| A        | api      | `<服务器公网 IP>` |
| A        | www      | `<服务器公网 IP>` |
| A        | console  | `<服务器公网 IP>` |
| A        | admin    | `<服务器公网 IP>` |

- 生产环境建议 HTTPS：解析生效后申请证书（建议 Cloudflare Origin Certificate），公开地址改为 `https://` 并设 `SESSION_SECURE_COOKIE=true`。
- 配置完成后等待 TTL 生效，使用 `dig` / `ping` 确认域已指向服务器。

## 2. 安装系统依赖（CentOS Stream 10）

```bash
dnf -y install --allowerasing dnf-plugins-core \
  ca-certificates curl jq openssl python3 nodejs tar gzip policycoreutils-python-utils \
  setools-console firewalld nginx valkey

# 启用 CRB 并安装 EPEL 10（CentOS Stream 10 下 Remi 依赖 CRB 与 EPEL）
dnf -y config-manager --set-enabled crb
dnf -y install epel-release || \
  dnf -y install "https://dl.fedoraproject.org/pub/epel/epel-release-latest-10.noarch.rpm"

# 安装 Remi 10 仓库并启用 PHP 8.6 模块流（PHP 8.6 已内置 OPcache，不再有独立 php-opcache 包）
dnf -y install https://rpms.remirepo.net/enterprise/remi-release-10.rpm
dnf -y module reset php
dnf -y module enable php:remi-8.6
dnf -y install php-fpm php-cli php-mysqlnd php-gd php-zip php-intl \
  php-bcmath php-mbstring php-curl php-xml php-sodium php-pecl-redis6

# MySQL 8.4 LTS（CentOS Stream 10 原生 AppStream 自带 MySQL 8.4 LTS）
dnf -y install mysql-server

# Composer（若仓库未提供最新版，先做 SHA-384 校验再用官方安装器安装）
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

说明：

- 确认存在 PHP 扩展：`php -m | grep -iE "pdo_mysql|redis|gd|zip|intl|bcmath|mbstring|opcache|fileinfo|sodium"`。`putenv`/`proc_open`/`symlink` 默认可用。
- 若使用 **Remi SCL 多版本并行安装**（未启用模块流），PHP 位于 `/usr/bin/php86`，PHP-FPM socket 位于 `/var/opt/remi/php86/run/php-fpm/www.sock`，请同步调整 Nginx `fastcgi_pass`、cron 与 systemd `ExecStart=`。
- 如需进一步开启 OPcache + Preloading（默认关闭 JIT 以兼顾稳定性与 SELinux 最小权限），可参考仓库模板 `deploy/php/turaidc-opcache-jit.ini` 与 `backend/preload.php`。
- 编辑 `/etc/php-fpm.d/www.conf`，确认运行用户与 socket 如下，并注释掉 `listen.acl_users` 避免覆盖属主：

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

### 时区对齐

项目为 PHP `Asia/Shanghai`、数据库连接 `+08:00`（`config/app.php`、`config/database.php`），裸机需自行对齐：

```bash
timedatectl set-timezone Asia/Shanghai
cat > /etc/my.cnf.d/99-turaidc-timezone.cnf <<'CNF'
[mysqld]
default-time-zone=+08:00
CNF
systemctl restart mysqld
```

## 3. 上传代码

```bash
# 构建机（有 Node/pnpm 环境）打包：
git archive --format=tar -o code.tar HEAD
tar -rf code.tar frontend-admin-v3/dist frontend-user-v3-www/dist frontend-user-v4-console/dist
# 上传。scp 在部分环境下会静默失败，用 ssh 管道传输并 md5 校验更可靠：
cat code.tar | ssh root@<server> 'cat > /tmp/turaidc-code.tar && md5sum /tmp/turaidc-code.tar'

# 服务器：解压到统一部署目录
mkdir -p /opt/turaidc
tar -xf /tmp/turaidc-code.tar -C /opt/turaidc
```

## 4. 后端部署

### 4.1 建库授权

查看 MySQL 首次启动生成的临时 root 密码（`grep 'temporary password' /var/log/mysqld.log`），修改 root 密码后建库授权：

```sql
CREATE DATABASE IF NOT EXISTS turaidc CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS 'turaidc'@'127.0.0.1' IDENTIFIED BY '<strong-password>';
GRANT ALL PRIVILEGES ON turaidc.* TO 'turaidc'@'127.0.0.1';
FLUSH PRIVILEGES;
```

### 4.2 配置 Valkey 密码与 .env

在 `.env` 填入 `REDIS_PASSWORD` 之前，必须先为本机 Valkey（或 Debian 下的 Redis）配置监听回环与强密码，否则连接会报 `ERR AUTH called without any password configured`：

```bash
# CentOS Stream 10：/etc/valkey/valkey.conf（Debian 13 为 /etc/redis/redis.conf）
# 使用 python3 安全更新 bind 与 requirepass（校验非空单行并转义引号/反斜杠），避免特殊字符破坏配置。
# 请将 <your-valkey-strong-password> 替换为随机强密码：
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

将 `backend/.env.example` **修改为 `.env`**，并编辑 `.env` 内容：
::: code-group

```bash [应用配置]
APP_ENV=production
APP_DEBUG=false
```

```bash [地址配置]
APP_URL=https://api.example.com
FRONTEND_URL=https://www.example.com
CLIENT_CONSOLE_URL=https://console.example.com
ADMIN_URL=https://admin.example.com
```

```bash [数据库配置]
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_DATABASE=turaidc
DB_USERNAME=turaidc
DB_PASSWORD=<your-strong-password>
```

```bash [Redis配置]
CACHE_STORE=redis
REDIS_HOST=127.0.0.1
REDIS_PORT=6379
REDIS_PASSWORD=<your-valkey-strong-password>
REDIS_DB=0
REDIS_CACHE_DB=1
REDIS_VOLATILE_DB=2
REDIS_CACHE_CONNECTION=cache
```

```bash [会话与队列（预检强校验）]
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
然后修改权限：

```bash
chown nginx:nginx .env && chmod 600 .env
```

> [!IMPORTANT] 注意
> `地址分配` 建议填入不同的域名，该内容将用于构建前端；跨子域部署下 `production_preflight.mjs` 强校验 `CLIENT_SESSION_COOKIE_DOMAIN`（格式如 `.example.com`）、`SESSION_DOMAIN`（必须与之完全一致）、`SESSION_DRIVER=file`、`QUEUE_CONNECTION=redis`（推荐，配合 `TURAIDC_EXTERNAL_QUEUE_WORKER=true` 与常驻 `systemd` Worker；亦兼容已标记 `@deprecated` 的 `database` 驱动）、`SESSION_SECURE_COOKIE=true`、`SESSION_HTTP_ONLY=true` 与 `SESSION_SAME_SITE=lax`。
>
> 启用同仓 Go 子系统（`turaidc-edge`）时，还须在 `backend/.env` 中设置至少 32 字节的随机 `INTERNAL_SUBSYSTEM_SECRET`，并与第 8.2 节的 `/etc/turaidc/edge.env` 保持一致（留空时按 fail-closed 拒绝启动与签验）。
>
> `APP_KEY` 留空，`install_db.py` 检测为空时自动生成并写回。
>
> `INSTALL_ADMIN_PASSWORD` 是首次初始化管理员 `cerbo` 的临时密码，仅首次生效。
>
> 建议在 `.env` 中设置 `LOG_CHANNEL=daily` 与 `LOG_DAILY_DAYS=14`（CentOS Stream 10 SELinux Enforcing 下不建议默认安装 `/etc/logrotate.d/turaidc`，详见第 8.2 节）。
>
> Redis/Valkey 建议按用途隔离：安全状态、限流与会话/锁等关键键使用 `noeviction` 策略实例，业务缓存使用 `volatile-lfu` 策略实例（单实例部署时至少通过 `REDIS_DB=0`、`REDIS_CACHE_DB=1`、`REDIS_VOLATILE_DB=2` 逻辑隔离 DB）。

### 4.3 安装依赖并初始化

```bash
cd /opt/turaidc/backend
COMPOSER_ALLOW_SUPERUSER=1 composer install --no-dev --optimize-autoloader --no-interaction --prefer-dist
# 关键：先预建 Laravel 运行目录，再初始化（否则 optimize:clear 报 View path not found）
mkdir -p storage/framework/cache/data storage/framework/sessions storage/framework/views \
         storage/logs storage/app/public bootstrap/cache public/uploads public/media

INSTALL_ADMIN_PASSWORD='<12-plus-char-strong-password>' python3 scripts/install_db.py
```

### 4.4 权限

```bash
cd /opt/turaidc/backend
chown -R nginx:nginx storage bootstrap/cache public/uploads public/media
chmod -R 775 storage bootstrap/cache public/uploads public/media
```

### 4.5 生产缓存

```bash
# 生产环境先完成 4.4 chown（若已开启 SELinux 规则并完成 7.1，需先执行 restorecon），再以 nginx 身份运行 artisan
su -s /bin/bash nginx -c "cd /opt/turaidc/backend && /usr/bin/php artisan optimize:clear && /usr/bin/php artisan config:cache && /usr/bin/php artisan route:cache"
```

## 5. 前端构建与产物

在构建机（Node.js 20.19+、pnpm）上执行：

```bash
CI=true \
APP_URL=https://api.example.com \
FRONTEND_URL=https://www.example.com \
CLIENT_CONSOLE_URL=https://console.example.com \
ADMIN_URL=https://admin.example.com \
CLIENT_SESSION_COOKIE_DOMAIN=.example.com \
pnpm run build:frontends
```

- 构建脚本从 **环境变量** 读取公开地址，其次才是 `backend/.env`，因此无需改动构建机上的 `backend/.env`。
- 构建产物在三个前端目录各自的 `dist/`。

构建完成后把三个 `dist` 追加进第 3 节的上传包（`tar -rf`），或单独打包上传，解压后落在 `/opt/turaidc/<前端目录>/dist`。

## 6. Nginx 配置（`/etc/nginx/conf.d/`）

CentOS Stream 10 / RHEL 默认从 `/etc/nginx/conf.d/*.conf` 加载站点，且主配置 `/etc/nginx/nginx.conf` 自带一个默认 `server { listen 80; ... }` 块，必须先注释或移除该默认 `server` 块并移走 `/etc/nginx/conf.d/php-fpm.conf`（防止与自定义规则冲突）：

```bash
rm -f /etc/nginx/conf.d/default.conf /etc/nginx/conf.d/php-fpm.conf
mkdir -p /etc/nginx/turaidc
cp /opt/turaidc/deploy/security/nginx-turaidc-edge-real-ip.conf.example /etc/nginx/turaidc/edge-real-ip.conf
cp /opt/turaidc/deploy/nginx/frontend-csp-www.conf /etc/nginx/turaidc/frontend-csp-www.conf
cp /opt/turaidc/deploy/nginx/frontend-csp-console.conf /etc/nginx/turaidc/frontend-csp-console.conf
cp /opt/turaidc/deploy/nginx/frontend-csp-admin.conf /etc/nginx/turaidc/frontend-csp-admin.conf
nginx -t && systemctl reload nginx
```

内部站点监听本机回环 `127.0.0.1:8080~8083`（前置为 `边缘 Nginx + Coraza CRS v4 (:443) -> SafeLine (127.0.0.1:10080~10083)`）：

::: code-group

```nginx [内部 API 站点]
# 以下四个 map 位于 http {} 顶层作用域：多站点共用时全局仅声明一次，切勿在多个 .conf 中重复声明。
# 完整生产配置请直接参考仓库 deploy/nginx/backend-api.conf.example。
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

    # SafeLine 使用 network_mode: host 时直接填 127.0.0.1；
    # 若使用 Docker bridge 模式，必须严格区分两跳源 IP：
    #   - 网桥网关 IP -> 填 SafeLine trusted_proxies；
    #   - SafeLine 容器固定 IP / 网桥子网 CIDR -> 填此处 set_real_ip_from + Laravel TRUSTED_PROXIES + SECURITY_IP_ALLOWLIST。
    set_real_ip_from 127.0.0.1;
    real_ip_header X-Real-IP;
    real_ip_recursive off;

    add_header Strict-Transport-Security "max-age=31536000; includeSubDomains" always;
    add_header X-Content-Type-Options $turaidc_backend_api_xcto always;
    add_header X-Frame-Options $turaidc_backend_api_fallback_xfo always;
    add_header Referrer-Policy $turaidc_backend_api_referrer_policy always;
    add_header Permissions-Policy $turaidc_backend_api_permissions_policy always;

    # 显式封堵内部子系统控制面，防止经 L2/L3（127.0.0.1:10080 -> 127.0.0.1:8080）链路穿透；
    # 本机 Go 边车（turaidc-edge）通过下方独立 127.0.0.1:8089 内部控制面端口直连
    location = /api/internal {
        return 404;
    }
    location ^~ /api/internal/ {
        return 404;
    }
    location ~* ^/index\.php/api/internal(?:/|$) {
        return 404;
    }

    # VNC WebSocket 仅由 API 站点转发到内部 Relay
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

    # 静态媒体与上传目录：禁止隐藏文件与脚本执行，沙箱防同源 HTML/SVG XSS 且不回退 PHP-FPM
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
        # realip 生效后 $remote_addr 为公网客户端 IP，$realip_remote_addr 才是回环/网桥代理地址；
        # 倒置 WAF 回环模式下边缘 Nginx 与 SafeLine 已终结 TLS，直接固定 HTTPS 与协议参数。
        fastcgi_param REMOTE_ADDR $realip_remote_addr;
        fastcgi_param HTTP_X_FORWARDED_FOR $remote_addr;
        fastcgi_param HTTP_X_FORWARDED_PROTO https;
        fastcgi_param HTTP_X_FORWARDED_PORT 443;
        fastcgi_param HTTPS on;
        fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
        fastcgi_param HTTP_PROXY "";
        # 隐藏 PHP 侧安全头，由 server 级上游值优先 map 单次输出（保留 /install 与 VNC 等 no-referrer 定制头）
        fastcgi_hide_header X-Frame-Options;
        fastcgi_hide_header X-Content-Type-Options;
        fastcgi_hide_header Referrer-Policy;
        fastcgi_hide_header Permissions-Policy;
    }

    # 拒绝直接执行入口之外的任意 .php 文件
    location ~ \.php$ {
        return 404;
    }

    location ~ /\.(?!well-known) {
        deny all;
    }
}

# 本机回环专用内部控制面监听块（供同机 Go 边车 turaidc-edge 调用 /api/internal/v1/*；
# 倒置 WAF 回环模式下因 127.0.0.1:8080 承接来自 SafeLine :10080 的公网回源流量，故使用独立端口 127.0.0.1:8089
# 与公网链路物理隔离；独立 TLS 模式下对应 deploy/nginx/backend-api.conf.example 底部的 127.0.0.1:8080 监听块）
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

```nginx [内部官网站点]
server {
    listen 127.0.0.1:8081;
    server_name www.example.com;
    root /opt/turaidc/frontend-user-v3-www/dist;
    index index.html;

    # SafeLine 使用 network_mode: host 时填 127.0.0.1；bridge 模式填 SafeLine 容器固定 IP / 网桥子网 CIDR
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

    # 两段 /products/{id}、三段与四段 /products/{typeSlug}/{二级}/{三级}/{商品} SEO 预渲染
    # 完整规则参考仓库 deploy/nginx/idc.25y.cn.rewrite.conf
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

    # 解决方案详情（/solutions/{key}）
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
        # location 内存在 add_header 会阻断 server 级 add_header 继承，必须在此重新引入 CSP 片段
        include /etc/nginx/turaidc/frontend-csp-www.conf;
        add_header X-Robots-Tag "noindex, follow" always;
    }
}
```

```nginx [内部控制台/管理端]
server {
    listen 127.0.0.1:8082;
    server_name console.example.com;   # admin 站点同理：listen 127.0.0.1:8083 与对应 root/CSP
    root /opt/turaidc/frontend-user-v4-console/dist;
    index index.html;

    # SafeLine 使用 network_mode: host 时填 127.0.0.1；bridge 模式填 SafeLine 容器固定 IP / 网桥子网 CIDR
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

> [!WARNING] 注意
> 生产站点请按仓库模板 `deploy/nginx/backend-api.conf.example`（默认使用 `/run/php-fpm/www.sock`，为 `/media/`、`/uploads/` 启用 `X-Content-Type-Options: nosniff` 并禁止上传目录执行 PHP）与 `deploy/nginx/frontend-csp-{www,console,admin}.conf` 补齐安全响应头；边缘层推荐使用 `deploy/security/coraza-waf/`（Caddy + `coraza-caddy`）或备选 `deploy/security/nginx-turaidc-edge.conf.example`，将流量转发至本机 SafeLine（`127.0.0.1:10080~10083`，参考 `deploy/security/safeline-l3/IF_backend_{api,frontends}_l2.conf.example`）。四段商品地址 SEO 重写规则参考 `deploy/nginx/idc.25y.cn.rewrite.conf`。

## 7. SELinux（Enforcing）与 firewalld 配置

CentOS Stream 10 生产环境**必须保持 SELinux Enforcing**（严禁 `setenforce 0` 或修改为 `disabled` 规避权限问题）。

### 7.1 文件上下文与布尔值

```bash
# 确认当前处于 Enforcing 模式
getenforce

# 允许 Nginx / PHP-FPM 发起出站网络连接（反代、上游 API、Turnstile、SMTP）与连接 MySQL / Valkey
setsebool -P httpd_can_network_connect 1
setsebool -P httpd_can_network_connect_db 1

# 按「先宽后窄」幂等注册规则：先将整个应用根目录标为只读上下文（已存在则 -m 更新）
semanage fcontext -m -t httpd_sys_content_t "/opt/turaidc(/.*)?" 2>/dev/null || \
  semanage fcontext -a -t httpd_sys_content_t "/opt/turaidc(/.*)?"

# 再为 Laravel 运行期与上传目录覆盖为可写上下文
for dir in \
  /opt/turaidc/backend/storage \
  /opt/turaidc/backend/bootstrap/cache \
  /opt/turaidc/backend/public/uploads \
  /opt/turaidc/backend/public/media; do
  semanage fcontext -m -t httpd_sys_rw_content_t "${dir}(/.*)?" 2>/dev/null || \
    semanage fcontext -a -t httpd_sys_rw_content_t "${dir}(/.*)?"
done

# 统一恢复一次，避免后置宽规则覆盖可写目录标签
restorecon -Rv /opt/turaidc
```

> [!NOTE] EL10 SELinux Enforcing 下的插件部署
> `backend/plugins/` 默认保持只读 `httpd_sys_content_t` 上下文，生产环境推荐通过离线打包或 CI 发布插件（上传后执行 `restorecon -Rv /opt/turaidc/backend/plugins`），不要为了在线上传插件放宽目录写权限或关闭 SELinux。

### 7.2 端口标签注册（http_port_t）

将内部 Nginx 端口（`8080`、`8081`、`8082`、`8083`）、内部控制面端口（`8089`）、VNC Relay（`8100`）与本机 SafeLine 回环端口（`10080~10083`）注册为 `http_port_t`。注意 CentOS Stream 10 默认将 `8080` 归类为 `http_cache_port_t`，必须先尝试 `-m` 修改、失败后再 `-a` 新增：

```bash
for port in 8080 8081 8082 8083 8089 8100 10080 10081 10082 10083; do
  semanage port -m -t http_port_t -p tcp "$port" 2>/dev/null || \
    semanage port -a -t http_port_t -p tcp "$port"
done
semanage port -l | grep http_port_t
```

### 7.3 firewalld 仅放行 Cloudflare 回源网段

边缘 Nginx 直面 Cloudflare 并读取 `CF-Connecting-IP`，必须限制公网仅 Cloudflare 官方网段可访问 `443/tcp`（或同时启用 CF Authenticated Origin Pulls mTLS）：

```bash
# 先下载 Cloudflare 官方网段到临时文件并校验非空，避免拉取失败或丢弃无末尾换行的最后一行导致断网
CF_V4_FILE="$(mktemp)"
CF_V6_FILE="$(mktemp)"
trap 'rm -f "$CF_V4_FILE" "$CF_V6_FILE"' EXIT

curl -fsSL https://www.cloudflare.com/ips-v4 -o "$CF_V4_FILE"
curl -fsSL https://www.cloudflare.com/ips-v6 -o "$CF_V6_FILE"

[ -s "$CF_V4_FILE" ] && [ "$(grep -cE '^[0-9./]+$' "$CF_V4_FILE")" -ge 10 ] || { echo "Failed to fetch valid Cloudflare IPv4 CIDRs" >&2; exit 1; }
[ -s "$CF_V6_FILE" ] && [ "$(grep -cE '^[0-9a-fA-F:./]+$' "$CF_V6_FILE")" -ge 5 ] || { echo "Failed to fetch valid Cloudflare IPv6 CIDRs" >&2; exit 1; }

firewall-cmd --permanent --new-ipset=cloudflare_v4 --type=hash:net --option=family=inet 2>/dev/null || true
firewall-cmd --permanent --new-ipset=cloudflare_v6 --type=hash:net --option=family=inet6 2>/dev/null || true

# 使用 || [ -n "$cidr" ] 防止文件末尾缺少换行符时丢弃最后一行 CIDR；
# 使用 if/fi 防止 set -e 下遇空行时 `[ -n "$cidr" ] && ...` 返回非零导致脚本中止。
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

# 必须显式指定 family="ipv4" / family="ipv6"，并用 && 链式保护：
# 确认两条 Cloudflare 白名单富规则写入成功后，再移除默认开放的 http/https 并重载。
firewall-cmd --permanent --add-rich-rule='rule family="ipv4" source ipset=cloudflare_v4 port port=443 protocol=tcp accept' && \
  firewall-cmd --permanent --add-rich-rule='rule family="ipv6" source ipset=cloudflare_v6 port port=443 protocol=tcp accept' && \
  { firewall-cmd --permanent --remove-service=http 2>/dev/null || true; } && \
  { firewall-cmd --permanent --remove-service=https 2>/dev/null || true; } && \
  firewall-cmd --reload
```

> [!WARNING] SafeLine 管理端口与 Docker 绕过 `firewalld` 风险
>
> - SafeLine 官方默认管理控制台端口为 `9443`，本仓库同机隔离 L2+L3 示例（`deploy/security/safeline-turaidc-policy.example.yaml`）使用 `19443`；无论使用哪个端口都**严禁对公网放行**，请仅监听本机回环或限制在内网管理网段并通过 SSH 隧道访问。
> - Docker 默认的 `-p host:container` 端口映射会直接写入 `iptables`/`nftables` PREROUTING 规则并绕过 `firewalld`；因此务必让 SafeLine `safeline-tengine` 使用 `network_mode: host` 且仅监听 `127.0.0.1:10080~10083`。

### 7.4 AVC 拒绝排障

遇到 502 / Permission denied / Socket connect 失败时，先查 SELinux 审计日志：

```bash
ausearch -m avc -ts recent
# 如需查看人类可读原因与最小策略建议（不要盲目生成宽泛模块）
ausearch -m avc -ts recent | audit2why
```

## 8. 调度与守护进程

### 8.1 每分钟调度（cron）

`/etc/cron.d/turaidc`（文件名不能含点号，属主 root，权限 644）：

```txt
* * * * * nginx cd /opt/turaidc/backend && /usr/bin/php artisan schedule:run >> /dev/null 2>&1
```

### 8.2 独立调度存活探针、队列 Worker 与 Go 子系统（`turaidc-edge`）

`scheduler:liveness` 默认挂在 `schedule:run` 内部；一旦 cron 配置损坏、PATH 缺失或调度主进程整体停跑，内置探针也会一并失效。生产环境必须通过**独立于 `schedule:run` 的触发路径**运行存活探针，并在 `backend/.env` 设置 `TURAIDC_EXTERNAL_LIVENESS_LOOP=true` 跳过内置重复执行。

同时，VNC Relay 由同仓 Go 子系统 `/usr/local/bin/turaidc-edge vnc-relay` 承载（旧 PHP `php artisan vnc:relay` 已标记 `@deprecated`），并通过**最小权限环境文件 `/etc/turaidc/edge.env`** 启动（严禁把包含 `APP_KEY` / `DB_PASSWORD` 的完整 `backend/.env` 注入 Go 边车进程）：

```bash
# 1) 构建并安装 Go 多子命令二进制 /usr/local/bin/turaidc-edge（可在构建机编译后上传）
cd /opt/turaidc/go-subsystems
go build -trimpath -o /usr/local/bin/turaidc-edge ./cmd/turaidc-edge
chmod 0755 /usr/local/bin/turaidc-edge

# 2) 初始化最小权限 Go 边车环境文件（CentOS Stream 10 属组为 nginx；Debian 13 为 www-data）
install -d -m 0750 /etc/turaidc
install -m 0640 -o root -g nginx /opt/turaidc/deploy/systemd/edge.env.example /etc/turaidc/edge.env
# 编辑 /etc/turaidc/edge.env，至少确认以下两项：
#   INTERNAL_SUBSYSTEM_SECRET（填入与 backend/.env 一致的 >=32 字节随机密钥）
#   VNC_RELAY_INTERNAL_API_BASE=http://127.0.0.1:8089
# （倒置 WAF 回环模式下，127.0.0.1:8080 承接 SafeLine :10080 回源并显式对 /api/internal 返回 404，
#   本机 Go 边车统一连接独立内部控制面端口 http://127.0.0.1:8089；独立 TLS 模式下对应
#   deploy/nginx/backend-api.conf.example 的 http://127.0.0.1:8080。若启用 ops-agent，
#   同步将 OPS_AGENT_HEALTH_URL / OPS_AGENT_READY_URL / OPS_AGENT_FLUSH_IP_BAN_URL 指向同一内部控制面地址）

# 3) 安装并启动 systemd 单元（默认用户已对齐 CentOS Stream 10 的 nginx:nginx）
install -m 644 /opt/turaidc/deploy/systemd/turaidc-scheduler-liveness.service /etc/systemd/system/
install -m 644 /opt/turaidc/deploy/systemd/turaidc-scheduler-liveness.timer /etc/systemd/system/
install -m 644 /opt/turaidc/deploy/systemd/turaidc-vnc-relay.service /etc/systemd/system/
install -m 644 /opt/turaidc/deploy/systemd/turaidc-queue-worker@.service /etc/systemd/system/
# 按需安装可选 Go 边车单元（安全出站代理 / 运维守护）：
# install -m 644 /opt/turaidc/deploy/systemd/turaidc-egress-gateway.service /etc/systemd/system/
# install -m 644 /opt/turaidc/deploy/systemd/turaidc-ops-agent.service /etc/systemd/system/

systemctl daemon-reload
systemctl enable --now \
  turaidc-scheduler-liveness.timer \
  turaidc-vnc-relay.service
systemctl status turaidc-scheduler-liveness.timer turaidc-vnc-relay.service

# 4) 【推荐生产模式】启用 Redis 队列常驻 systemd Worker（需先在 backend/.env 设置
#    QUEUE_CONNECTION=redis 与 TURAIDC_EXTERNAL_QUEUE_WORKER=true；缺一不可，长任务队列
#    如 automation-heavy 可用 systemctl edit 调大 --timeout=3600 与 TimeoutStopSec=3660）：
systemctl enable --now \
  turaidc-queue-worker@default.service \
  turaidc-queue-worker@provision.service \
  turaidc-queue-worker@referral.service \
  turaidc-queue-worker@notification.service \
  turaidc-queue-worker@coupon.service \
  turaidc-queue-worker@automation.service \
  turaidc-queue-worker@automation-fast.service \
  turaidc-queue-worker@automation-heavy.service

# 【可选 Go 扩展边车】确认 /etc/turaidc/edge.env 与 backend/.env 对应项后按需启用：
# systemctl enable --now turaidc-egress-gateway.service turaidc-ops-agent.service
```

> [!IMPORTANT] 日志轮转与队列互斥提示
>
> - **日志轮转**：SELinux Enforcing 下 `logrotate_t` 访问 `httpd_sys_rw_content_t` 会触发 AVC 拒绝，因此**不要**默认安装 `/etc/logrotate.d/turaidc`。生产环境推荐直接在 `backend/.env` 配置 `LOG_CHANNEL=daily` 与 `LOG_DAILY_DAYS=14`（仓库 `deploy/logrotate/turaidc` 仅限非 SELinux 环境兜底）。
> - **队列互斥**：推荐使用 `QUEUE_CONNECTION=redis` + `TURAIDC_EXTERNAL_QUEUE_WORKER=true` + 上述常驻 `turaidc-queue-worker@.service`，升级后执行 `su -s /bin/bash nginx -c "cd /opt/turaidc/backend && /usr/bin/php artisan queue:restart"` 平滑重载 worker。若仍沿用已标记 `@deprecated` 的 `QUEUE_CONNECTION=database` + 每分钟 `queue:drain` 兼容模式，请保持 `TURAIDC_EXTERNAL_QUEUE_WORKER=false` 且**切勿**同时启动外部 `turaidc-queue-worker@.service`。

告警判定标准：

- 命令返回非零退出码（`1`）即判定心跳停滞，systemd 单元进入 failed 状态（可接 `OnFailure=` 告警单元或监控采集）；
- 同时向日志目录写入结构化错误日志 `[调度] 心跳停滞告警`（默认按日轮转位于 `backend/storage/logs/laravel-YYYY-MM-DD.log`，单文件通道为 `laravel.log`，含 `source: scheduler:liveness`、`latest_heartbeat`、`max_age_seconds`）；
- 建议叠加外部 HTTP 监控轮询 `/api/ready`，确认 HTTP 返回 `200`、`data.status === "ready"` 且 `data.checks.scheduler === true`（及 `data.checks.scheduler_liveness === true`）。

### 8.3 VNC Relay 常驻

`deploy/systemd/turaidc-vnc-relay.service` 默认运行 `/usr/local/bin/turaidc-edge vnc-relay` 并加载 `/etc/turaidc/edge.env`（默认用户 `nginx:nginx` 对齐 CentOS Stream 10；Debian 13 请替换为 `www-data`），完整单元示例见 [进阶操作 - systemd 常驻](generic-more.md#_2-systemd-常驻-裸机)。

## 9. 部署验证

```bash
# 运行环境、.env、Nginx PHP-FPM socket 与 SELinux Enforcing 自动只读预检
node /opt/turaidc/backend/scripts/production_preflight.mjs \
  --env /opt/turaidc/backend/.env \
  --nginx-conf /etc/nginx/conf.d/turaidc-api.conf

curl -s -H "Host: api.example.com" http://127.0.0.1:8080/api/health   # {"status":"alive"}
curl -s -H "Host: api.example.com" http://127.0.0.1:8080/api/ready    # status: ready
```

## 10. 升级

```bash
# 构建机：新提交重新打包（含重新构建的 dist），上传并解压覆盖 /opt/turaidc
# 服务器：
cd /opt/turaidc/backend
COMPOSER_ALLOW_SUPERUSER=1 composer install --no-dev --optimize-autoloader
chown -R nginx:nginx storage bootstrap/cache public/uploads public/media
restorecon -Rv storage bootstrap/cache public/uploads public/media
su -s /bin/bash nginx -c "cd /opt/turaidc/backend && /usr/bin/php artisan migrate --force"
su -s /bin/bash nginx -c "cd /opt/turaidc/backend && /usr/bin/php artisan optimize:clear && /usr/bin/php artisan config:cache && /usr/bin/php artisan route:cache"
# 若启用了外部 systemd 队列 worker（TURAIDC_EXTERNAL_QUEUE_WORKER=true），升级后平滑重启：
su -s /bin/bash nginx -c "cd /opt/turaidc/backend && /usr/bin/php artisan queue:restart"
systemctl restart php-fpm
systemctl status turaidc-vnc-relay   # relay 由 systemd 自动守护，一般无需处理
```

升级前先备份数据库；回滚见[部署与调度指南](scheduling.md)。

## 11. Debian 13 对照差异

CI 同时在 **CentOS Stream 10** 与 **Debian 13（trixie）** 执行 `deploy/ci/verify-native-deploy.sh` 原生部署集成验收。如使用 Debian 13，按以下对照调整即可：

| 项目                | CentOS Stream 10（主基线）                                                        | Debian 13（trixie）                                                                                                                                                               |
| ------------------- | --------------------------------------------------------------------------------- | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| 包管理器 / PHP      | `dnf` + EPEL 10 + Remi 10（`php:remi-8.6`，OPcache 已内置）                       | `apt-get` + Sury PHP 仓库（`packages.sury.org/php`，安装 `php8.6-*`）                                                                                                             |
| Redis 兼容服务      | `valkey`（`valkey-server` / `valkey-cli`）                                        | `redis-server`（`redis-cli`）                                                                                                                                                     |
| MySQL 服务名        | `mysqld`（AppStream `mysql-server`，自带 MySQL 8.4 LTS）                          | `mysql`（MySQL 8.4 LTS 官方 APT 源）                                                                                                                                              |
| 运行用户/属组       | `nginx:nginx`                                                                     | `www-data:www-data`                                                                                                                                                               |
| PHP-FPM socket      | `/run/php-fpm/www.sock`（Remi SCL 为 `/var/opt/remi/php86/run/php-fpm/www.sock`） | `/run/php/php8.6-fpm.sock`                                                                                                                                                        |
| PHP-FPM 服务名      | `php-fpm`                                                                         | `php8.6-fpm`                                                                                                                                                                      |
| Nginx 站点目录      | `/etc/nginx/conf.d/*.conf`（清理 `nginx.conf` 默认块）                            | `/etc/nginx/sites-available/` 软链至 `sites-enabled/`                                                                                                                             |
| Nginx 片段目录      | `/etc/nginx/turaidc/`                                                             | `/etc/nginx/snippets/`                                                                                                                                                            |
| systemd / logrotate | 直接使用仓库默认 `User=nginx` / `/etc/turaidc/edge.env` 为 `root:nginx`           | 推荐通过 drop-in（`turaidc-*.service.d/debian.conf`）覆盖 `User=www-data` / `Group=www-data`；`/etc/turaidc/edge.env` 为 `root:www-data`；logrotate 替换为 `su www-data www-data` |
| 强制访问控制        | SELinux（Enforcing，`semanage`/`setsebool`/`restorecon`）                         | 默认 AppArmor（通常无需上述 SELinux 命令）                                                                                                                                        |
| 防火墙              | `firewalld`（ipset 仅放行 Cloudflare 回源段）                                     | `nftables` / `ufw`（仅放行 Cloudflare 回源段）                                                                                                                                    |

## 关联文档

- [通用部署](generic.md)：通用部署步骤。
- [四端 Nginx 伪静态配置](../maintain/nginx-rules.md)：站点伪静态规则。

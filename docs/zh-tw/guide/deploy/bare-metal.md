---
source: guide/deploy/bare-metal.md
sourceHash: a6486183609c17e41734ab5b0817f4c86688c8e89bb2a43ba9e3afe044dc3e2d
generated: zh-tw
---

<!-- 本檔案由 docs-i18n.mjs trad zh-tw 從 docs/guide/deploy/bare-metal.md 產生，請勿手動編輯。 -->
# 裸機原始碼部署

面向不使用面板的伺服器：以系統原生服務從原始碼部署 TuraIDC 的完整流程。預設基線為 **CentOS Stream 10 + SELinux（Enforcing）**，末尾附 **Debian 13 對照差異表**。

## 1. 前置環境與入口拓撲

| 軟體                  | CentOS Stream 10（主基線） | 說明                                                                                                                            |
| --------------------- | -------------------------- | ------------------------------------------------------------------------------------------------------------------------------- |
| nginx                 | AppStream / 發行版倉庫     | 1.26+                                                                                                                           |
| PHP 8.6-FPM + CLI     | Remi 10（`php:remi-8.6`）  | 需安裝 EPEL 10 與 Remi 10（PHP 8.6 已內建 OPcache，無需單獨安裝 `php-opcache`）；多版本並行可選 Remi SCL（`php86`）             |
| Go 1.24+              | AppStream / 官方二進位制     | 僅構建機需要：從 `go-subsystems/` 編譯 `/usr/local/bin/turaidc-edge`（承載 `vnc-relay` / `egress-gateway` / `ops-agent`）       |
| MySQL 8.4 LTS         | AppStream (`mysql-server`) | 自帶 MySQL 8.4 LTS，相容 MySQL 5.7.44 與 8.x                                                                                    |
| Valkey（Redis 相容）  | AppStream / EPEL           | 僅監聽 `127.0.0.1:6379`，生產務必設定強密碼；服務名 `valkey`                                                                    |
| Composer              | EPEL / 官方安裝器          | 2.8+                                                                                                                            |
| python3               | 系統自帶                   | `install_db.py` 依賴                                                                                                            |
| policycoreutils       | 系統自帶 / 倉庫            | SELinux 工具（`semanage`、`restorecon`、`setsebool`、`ausearch`）                                                               |
| Node.js 20.19+ / pnpm | AppStream（`nodejs`）      | 伺服器執行 `production_preflight.mjs` 需要 `nodejs`；`pnpm` 與前端構建**僅構建機需要**（見第 5 節，小記憶體伺服器不建議構建前端） |

記憶體：最低建議 2G；

> [!WARNING] 注意
> 若要在伺服器上構建前端，須另加 swap
>
> LXC/VE 類容器通常被禁止使用 `swap`，建議改為本機構建並上傳 dist。

### 推薦生產入口拓撲

```text
Cloudflare (CF)
  -> Edge Caddy / Nginx (+ Coraza OWASP CRS v4) :443
  -> SafeLine WAF (127.0.0.1:10080~10083)
  -> Internal Nginx (127.0.0.1:8080~8083)
  -> PHP-FPM (/run/php-fpm/www.sock) / dist / VNC Relay (127.0.0.1:8100)
```

推薦生產 L2 / L3 防護棧模板位於 `deploy/security/`：

- **L2 Coraza WAF（推薦 Caddy + `coraza-caddy`）**：完整部署與校驗資產位於 `deploy/security/coraza-waf/`，包含 `Dockerfile`、`docker-compose.yaml.example`、`conf/Caddyfile.example`、`conf/Caddyfile.staging.example`、分層規則 `rules/{00,10,20,25,90}-*.conf`、systemd 服務單元 `turaidc-coraza-waf.service.example`、審計日誌輪轉 `turaidc-coraza-audit-rotate.{py,service.example,timer.example}` 以及預釋出驗收指令碼 `verify-staging.py`。
- **L3 SafeLine 適配模板**：同機迴環接入片段位於 `deploy/security/safeline-l3/IF_backend_api_l2.conf.example` 與 `deploy/security/safeline-l3/IF_backend_frontends_l2.conf.example`，配套控制面策略模板為 `deploy/security/safeline-turaidc-policy.example.yaml`。
- **備選邊緣 Nginx + Coraza 方案**：倉庫仍保留 `deploy/security/nginx-turaidc-edge.conf.example`、`deploy/security/nginx-turaidc-edge-real-ip.conf.example` 與單檔案規則 `deploy/security/coraza-crs-v4-turaidc-exclusions.conf`；若採用 Nginx + Coraza 分層載入，也務必在 `@owasp_crs/*.conf` **之後**載入 `deploy/security/coraza-waf/rules/90-turaidc-after-crs.conf`，以確保會話 Cookie 與定向後置規則生效。

邊緣層直面 Cloudflare 並通過單值頭 `CF-Connecting-IP` 清洗真實訪客 IP；SafeLine 僅監聽本機迴環並信任 `127.0.0.1` 的 `X-Real-IP`；內部 Nginx 僅監聽本機迴環且不直接暴露公網。

> [!IMPORTANT] SafeLine 容器網路模式前提
> 僅當 `safeline-tengine` 使用 `network_mode: host` 時，才可直接使用 `listen: 127.0.0.1:10080~10083`、`upstreams: http://127.0.0.1:8080~8083` 與 `trusted_proxies: ["127.0.0.1"]`。若使用預設 Docker `bridge` 網路，必須嚴格區分兩跳源 IP（切勿填反）：
>
> - **第一跳（邊緣 Nginx -> SafeLine）**：源 IP 為「網橋閘道器 IP」，填入 SafeLine 自身 `trusted_proxies`；
> - **第二跳（SafeLine -> 內部 Nginx）**：源 IP 為「SafeLine 容器固定 IP / 網橋子網 CIDR」，填入內部 Nginx `set_real_ip_from` **並同步填入** Laravel `.env` 的 `TRUSTED_PROXIES` 與 `SECURITY_IP_ALLOWLIST`；同時 `upstreams` 指向宿主機網橋 IP，在 `firewalld` 中僅放行該網橋介面訪問 `8080~8083`。

### 域名解析

**內網 / 無公網部署**：在訪問端機器的 hosts 中新增四條記錄（如 `192.168.1.170 api.example.com` 等）；更換伺服器 IP /域名下線時同理增刪。

**有獨立公網 IP**：到域名所在 DNS 服務商控制台配置解析並指向伺服器公網 IP：

| 記錄型別 | 主機記錄 | 記錄值            |
| -------- | -------- | ----------------- |
| A        | api      | `<服务器公网 IP>` |
| A        | www      | `<服务器公网 IP>` |
| A        | console  | `<服务器公网 IP>` |
| A        | admin    | `<服务器公网 IP>` |

- 生產環境建議 HTTPS：解析生效後申請證書（建議 Cloudflare Origin Certificate），公開地址改為 `https://` 並設 `SESSION_SECURE_COOKIE=true`。
- 配置完成後等待 TTL 生效，使用 `dig` / `ping` 確認域已指向伺服器。

## 2. 安裝系統依賴（CentOS Stream 10）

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

說明：

- 確認存在 PHP 擴充套件：`php -m | grep -iE "pdo_mysql|redis|gd|zip|intl|bcmath|mbstring|opcache|fileinfo|sodium"`。`putenv`/`proc_open`/`symlink` 預設可用。
- 若使用 **Remi SCL 多版本並行安裝**（未啟用模組流），PHP 位於 `/usr/bin/php86`，PHP-FPM socket 位於 `/var/opt/remi/php86/run/php-fpm/www.sock`，請同步調整 Nginx `fastcgi_pass`、cron 與 systemd `ExecStart=`。
- 如需進一步開啟 OPcache + Preloading（預設關閉 JIT 以兼顧穩定性與 SELinux 最小許可權），可參考倉庫模板 `deploy/php/turaidc-opcache-jit.ini` 與 `backend/preload.php`。
- 編輯 `/etc/php-fpm.d/www.conf`，確認執行使用者與 socket 如下，並註釋掉 `listen.acl_users` 避免覆蓋屬主：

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

### 時區對齊

專案為 PHP `Asia/Shanghai`、資料庫連線 `+08:00`（`config/app.php`、`config/database.php`），裸機需自行對齊：

```bash
timedatectl set-timezone Asia/Shanghai
cat > /etc/my.cnf.d/99-turaidc-timezone.cnf <<'CNF'
[mysqld]
default-time-zone=+08:00
CNF
systemctl restart mysqld
```

## 3. 上傳程式碼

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

## 4. 後端部署

### 4.1 建庫授權

檢視 MySQL 首次啟動生成的臨時 root 密碼（`grep 'temporary password' /var/log/mysqld.log`），修改 root 密碼後建庫授權：

```sql
CREATE DATABASE IF NOT EXISTS turaidc CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS 'turaidc'@'127.0.0.1' IDENTIFIED BY '<strong-password>';
GRANT ALL PRIVILEGES ON turaidc.* TO 'turaidc'@'127.0.0.1';
FLUSH PRIVILEGES;
```

### 4.2 配置 Valkey 密碼與 .env

在 `.env` 填入 `REDIS_PASSWORD` 之前，必須先為本機 Valkey（或 Debian 下的 Redis）配置監聽迴環與強密碼，否則連線會報 `ERR AUTH called without any password configured`：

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

將 `backend/.env.example` **修改為 `.env`**，並編輯 `.env` 內容：
::: code-group

```bash [應用配置]
APP_ENV=production
APP_DEBUG=false
```

```bash [地址配置]
APP_URL=https://api.example.com
FRONTEND_URL=https://www.example.com
CLIENT_CONSOLE_URL=https://console.example.com
ADMIN_URL=https://admin.example.com
```

```bash [資料庫配置]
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

```bash [會話與佇列（預檢強校驗）]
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
然後修改許可權：

```bash
chown nginx:nginx .env && chmod 600 .env
```

> [!IMPORTANT] 注意
> `地址分配` 建議填入不同的域名，該內容將用於構建前端；跨子域部署下 `production_preflight.mjs` 強校驗 `CLIENT_SESSION_COOKIE_DOMAIN`（格式如 `.example.com`）、`SESSION_DOMAIN`（必須與之完全一致）、`SESSION_DRIVER=file`、`QUEUE_CONNECTION=redis`（推薦，配合 `TURAIDC_EXTERNAL_QUEUE_WORKER=true` 與常駐 `systemd` Worker；亦相容已標記 `@deprecated` 的 `database` 驅動）、`SESSION_SECURE_COOKIE=true`、`SESSION_HTTP_ONLY=true` 與 `SESSION_SAME_SITE=lax`。
>
> 啟用同倉 Go 子系統（`turaidc-edge`）時，還須在 `backend/.env` 中設定至少 32 位元組的隨機 `INTERNAL_SUBSYSTEM_SECRET`，並與第 8.2 節的 `/etc/turaidc/edge.env` 保持一致（留空時按 fail-closed 拒絕啟動與籤驗）。
>
> `APP_KEY` 留空，`install_db.py` 檢測為空時自動生成並寫回。
>
> `INSTALL_ADMIN_PASSWORD` 是首次初始化管理員 `cerbo` 的臨時密碼，僅首次生效。
>
> 建議在 `.env` 中設定 `LOG_CHANNEL=daily` 與 `LOG_DAILY_DAYS=14`（CentOS Stream 10 SELinux Enforcing 下不建議預設安裝 `/etc/logrotate.d/turaidc`，詳見第 8.2 節）。
>
> Redis/Valkey 建議按用途隔離：安全狀態、限流與會話/鎖等關鍵鍵使用 `noeviction` 策略例項，業務快取使用 `volatile-lfu` 策略例項（單例項部署時至少通過 `REDIS_DB=0`、`REDIS_CACHE_DB=1`、`REDIS_VOLATILE_DB=2` 邏輯隔離 DB）。

### 4.3 安裝依賴並初始化

```bash
cd /opt/turaidc/backend
COMPOSER_ALLOW_SUPERUSER=1 composer install --no-dev --optimize-autoloader --no-interaction --prefer-dist
# 关键：先预建 Laravel 运行目录，再初始化（否则 optimize:clear 报 View path not found）
mkdir -p storage/framework/cache/data storage/framework/sessions storage/framework/views \
         storage/logs storage/app/public bootstrap/cache public/uploads public/media

INSTALL_ADMIN_PASSWORD='<12-plus-char-strong-password>' python3 scripts/install_db.py
```

### 4.4 許可權

```bash
cd /opt/turaidc/backend
chown -R nginx:nginx storage bootstrap/cache public/uploads public/media
chmod -R 775 storage bootstrap/cache public/uploads public/media
```

### 4.5 生產快取

```bash
# 生产环境先完成 4.4 chown（若已开启 SELinux 规则并完成 7.1，需先执行 restorecon），再以 nginx 身份运行 artisan
su -s /bin/bash nginx -c "cd /opt/turaidc/backend && /usr/bin/php artisan optimize:clear && /usr/bin/php artisan config:cache && /usr/bin/php artisan route:cache"
```

## 5. 前端構建與產物

在構建機（Node.js 20.19+、pnpm）上執行：

```bash
CI=true \
APP_URL=https://api.example.com \
FRONTEND_URL=https://www.example.com \
CLIENT_CONSOLE_URL=https://console.example.com \
ADMIN_URL=https://admin.example.com \
CLIENT_SESSION_COOKIE_DOMAIN=.example.com \
pnpm run build:frontends
```

- 構建指令碼從 **環境變數** 讀取公開地址，其次才是 `backend/.env`，因此無需改動構建機上的 `backend/.env`。
- 構建產物在三個前端目錄各自的 `dist/`。

構建完成後把三個 `dist` 追加進第 3 節的上傳包（`tar -rf`），或單獨打包上傳，解壓後落在 `/opt/turaidc/<前端目录>/dist`。

## 6. Nginx 配置（`/etc/nginx/conf.d/`）

CentOS Stream 10 / RHEL 預設從 `/etc/nginx/conf.d/*.conf` 載入站點，且主配置 `/etc/nginx/nginx.conf` 自帶一個預設 `server { listen 80; ... }` 塊，必須先註釋或移除該預設 `server` 塊並移走 `/etc/nginx/conf.d/php-fpm.conf`（防止與自定義規則衝突）：

```bash
rm -f /etc/nginx/conf.d/default.conf /etc/nginx/conf.d/php-fpm.conf
mkdir -p /etc/nginx/turaidc
cp /opt/turaidc/deploy/security/nginx-turaidc-edge-real-ip.conf.example /etc/nginx/turaidc/edge-real-ip.conf
cp /opt/turaidc/deploy/nginx/frontend-csp-www.conf /etc/nginx/turaidc/frontend-csp-www.conf
cp /opt/turaidc/deploy/nginx/frontend-csp-console.conf /etc/nginx/turaidc/frontend-csp-console.conf
cp /opt/turaidc/deploy/nginx/frontend-csp-admin.conf /etc/nginx/turaidc/frontend-csp-admin.conf
nginx -t && systemctl reload nginx
```

內部站點監聽本機迴環 `127.0.0.1:8080~8083`（前置為 `边缘 Nginx + Coraza CRS v4 (:443) -> SafeLine (127.0.0.1:10080~10083)`）：

::: code-group

```nginx [內部 API 站點]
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

# 本機迴環專用內部控制面監聽塊（供同機 Go 邊車 turaidc-edge 呼叫 /api/internal/v1/*；
# 倒置 WAF 迴環模式下因 127.0.0.1:8080 承接來自 SafeLine :10080 的公網回源流量，故使用獨立埠 127.0.0.1:8089
# 與公網鏈路物理隔離；獨立 TLS 模式下對應 deploy/nginx/backend-api.conf.example 底部的 127.0.0.1:8080 監聽塊）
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

```nginx [內部官網站點]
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

```nginx [內部控制台/管理端]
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
> 生產站點請按倉庫模板 `deploy/nginx/backend-api.conf.example`（預設使用 `/run/php-fpm/www.sock`，為 `/media/`、`/uploads/` 啟用 `X-Content-Type-Options: nosniff` 並禁止上傳目錄執行 PHP）與 `deploy/nginx/frontend-csp-{www,console,admin}.conf` 補齊安全響應頭；邊緣層推薦使用 `deploy/security/coraza-waf/`（Caddy + `coraza-caddy`）或備選 `deploy/security/nginx-turaidc-edge.conf.example`，將流量轉發至本機 SafeLine（`127.0.0.1:10080~10083`，參考 `deploy/security/safeline-l3/IF_backend_{api,frontends}_l2.conf.example`）。四段商品地址 SEO 重寫規則參考 `deploy/nginx/idc.25y.cn.rewrite.conf`。

## 7. SELinux（Enforcing）與 firewalld 配置

CentOS Stream 10 生產環境**必須保持 SELinux Enforcing**（嚴禁 `setenforce 0` 或修改為 `disabled` 規避許可權問題）。

### 7.1 檔案上下文與布林值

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

> [!NOTE] EL10 SELinux Enforcing 下的外掛部署
> `backend/plugins/` 預設保持只讀 `httpd_sys_content_t` 上下文，生產環境推薦通過離線打包或 CI 釋出外掛（上傳後執行 `restorecon -Rv /opt/turaidc/backend/plugins`），不要為了在線上傳外掛放寬目錄寫許可權或關閉 SELinux。

### 7.2 埠標籤註冊（http_port_t）

將內部 Nginx 埠（`8080`、`8081`、`8082`、`8083`）、內部控制面埠（`8089`）、VNC Relay（`8100`）與本機 SafeLine 迴環埠（`10080~10083`）註冊為 `http_port_t`。注意 CentOS Stream 10 預設將 `8080` 歸類為 `http_cache_port_t`，必須先嚐試 `-m` 修改、失敗後再 `-a` 新增：

```bash
for port in 8080 8081 8082 8083 8089 8100 10080 10081 10082 10083; do
  semanage port -m -t http_port_t -p tcp "$port" 2>/dev/null || \
    semanage port -a -t http_port_t -p tcp "$port"
done
semanage port -l | grep http_port_t
```

### 7.3 firewalld 僅放行 Cloudflare 回源網段

邊緣 Nginx 直面 Cloudflare 並讀取 `CF-Connecting-IP`，必須限制公網僅 Cloudflare 官方網段可訪問 `443/tcp`（或同時啟用 CF Authenticated Origin Pulls mTLS）：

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

> [!WARNING] SafeLine 管理埠與 Docker 繞過 `firewalld` 風險
>
> - SafeLine 官方預設管理控制台埠為 `9443`，本倉庫同機隔離 L2+L3 示例（`deploy/security/safeline-turaidc-policy.example.yaml`）使用 `19443`；無論使用哪個埠都**嚴禁對公網放行**，請僅監聽本機迴環或限制在內網管理網段並通過 SSH 隧道訪問。
> - Docker 預設的 `-p host:container` 埠對映會直接寫入 `iptables`/`nftables` PREROUTING 規則並繞過 `firewalld`；因此務必讓 SafeLine `safeline-tengine` 使用 `network_mode: host` 且僅監聽 `127.0.0.1:10080~10083`。

### 7.4 AVC 拒絕排障

遇到 502 / Permission denied / Socket connect 失敗時，先查 SELinux 審計日誌：

```bash
ausearch -m avc -ts recent
# 如需查看人类可读原因与最小策略建议（不要盲目生成宽泛模块）
ausearch -m avc -ts recent | audit2why
```

## 8. 排程與守護程序

### 8.1 每分鐘排程（cron）

`/etc/cron.d/turaidc`（檔名不能含點號，屬主 root，許可權 644）：

```txt
* * * * * nginx cd /opt/turaidc/backend && /usr/bin/php artisan schedule:run >> /dev/null 2>&1
```

### 8.2 獨立排程存活探針、佇列 Worker 與 Go 子系統（`turaidc-edge`）

`scheduler:liveness` 預設掛在 `schedule:run` 內部；一旦 cron 配置損壞、PATH 缺失或排程主程序整體停跑，內建探針也會一併失效。生產環境必須通過**獨立於 `schedule:run` 的觸發路徑**執行存活探針，並在 `backend/.env` 設定 `TURAIDC_EXTERNAL_LIVENESS_LOOP=true` 跳過內建重複執行。

同時，VNC Relay 由同倉 Go 子系統 `/usr/local/bin/turaidc-edge vnc-relay` 承載（舊 PHP `php artisan vnc:relay` 已標記 `@deprecated`），並通過**最小許可權環境檔案 `/etc/turaidc/edge.env`** 啟動（嚴禁把包含 `APP_KEY` / `DB_PASSWORD` 的完整 `backend/.env` 注入 Go 邊車程序）：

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

> [!IMPORTANT] 日誌輪轉與佇列互斥提示
>
> - **日誌輪轉**：SELinux Enforcing 下 `logrotate_t` 訪問 `httpd_sys_rw_content_t` 會觸發 AVC 拒絕，因此**不要**預設安裝 `/etc/logrotate.d/turaidc`。生產環境推薦直接在 `backend/.env` 配置 `LOG_CHANNEL=daily` 與 `LOG_DAILY_DAYS=14`（倉庫 `deploy/logrotate/turaidc` 僅限非 SELinux 環境兜底）。
> - **佇列互斥**：推薦使用 `QUEUE_CONNECTION=redis` + `TURAIDC_EXTERNAL_QUEUE_WORKER=true` + 上述常駐 `turaidc-queue-worker@.service`，升級後執行 `su -s /bin/bash nginx -c "cd /opt/turaidc/backend && /usr/bin/php artisan queue:restart"` 平滑過載 worker。若仍沿用已標記 `@deprecated` 的 `QUEUE_CONNECTION=database` + 每分鐘 `queue:drain` 相容模式，請保持 `TURAIDC_EXTERNAL_QUEUE_WORKER=false` 且**切勿**同時啟動外部 `turaidc-queue-worker@.service`。

告警判定標準：

- 命令返回非零退出碼（`1`）即判定心跳停滯，systemd 單元進入 failed 狀態（可接 `OnFailure=` 告警單元或監控採集）；
- 同時向日志目錄寫入結構化錯誤日誌 `[调度] 心跳停滞告警`（預設按日輪轉位於 `backend/storage/logs/laravel-YYYY-MM-DD.log`，單檔案通道為 `laravel.log`，含 `source: scheduler:liveness`、`latest_heartbeat`、`max_age_seconds`）；
- 建議疊加外部 HTTP 監控輪詢 `/api/ready`，確認 HTTP 返回 `200`、`data.status === "ready"` 且 `data.checks.scheduler === true`（及 `data.checks.scheduler_liveness === true`）。

### 8.3 VNC Relay 常駐

`deploy/systemd/turaidc-vnc-relay.service` 預設執行 `/usr/local/bin/turaidc-edge vnc-relay` 並載入 `/etc/turaidc/edge.env`（預設使用者 `nginx:nginx` 對齊 CentOS Stream 10；Debian 13 請替換為 `www-data`），完整單元示例見 [進階操作 - systemd 常駐](generic-more.md#_2-systemd-常駐-裸機)。

## 9. 部署驗證

```bash
# 运行环境、.env、Nginx PHP-FPM socket 与 SELinux Enforcing 自动只读预检
node /opt/turaidc/backend/scripts/production_preflight.mjs \
  --env /opt/turaidc/backend/.env \
  --nginx-conf /etc/nginx/conf.d/turaidc-api.conf

curl -s -H "Host: api.example.com" http://127.0.0.1:8080/api/health   # {"status":"alive"}
curl -s -H "Host: api.example.com" http://127.0.0.1:8080/api/ready    # status: ready
```

## 10. 升級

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

升級前先備份資料庫；回滾見[部署與排程指南](scheduling.md)。

## 11. Debian 13 對照差異

CI 同時在 **CentOS Stream 10** 與 **Debian 13（trixie）** 執行 `deploy/ci/verify-native-deploy.sh` 原生部署整合驗收。如使用 Debian 13，按以下對照調整即可：

| 專案                | CentOS Stream 10（主基線）                                                        | Debian 13（trixie）                                                                                                                                                               |
| ------------------- | --------------------------------------------------------------------------------- | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| 包管理器 / PHP      | `dnf` + EPEL 10 + Remi 10（`php:remi-8.6`，OPcache 已內建）                       | `apt-get` + Sury PHP 倉庫（`packages.sury.org/php`，安裝 `php8.6-*`）                                                                                                             |
| Redis 相容服務      | `valkey`（`valkey-server` / `valkey-cli`）                                        | `redis-server`（`redis-cli`）                                                                                                                                                     |
| MySQL 服務名        | `mysqld`（AppStream `mysql-server`，自帶 MySQL 8.4 LTS）                          | `mysql`（MySQL 8.4 LTS 官方 APT 源）                                                                                                                                              |
| 執行使用者/屬組       | `nginx:nginx`                                                                     | `www-data:www-data`                                                                                                                                                               |
| PHP-FPM socket      | `/run/php-fpm/www.sock`（Remi SCL 為 `/var/opt/remi/php86/run/php-fpm/www.sock`） | `/run/php/php8.6-fpm.sock`                                                                                                                                                        |
| PHP-FPM 服務名      | `php-fpm`                                                                         | `php8.6-fpm`                                                                                                                                                                      |
| Nginx 站點目錄      | `/etc/nginx/conf.d/*.conf`（清理 `nginx.conf` 預設塊）                            | `/etc/nginx/sites-available/` 軟鏈至 `sites-enabled/`                                                                                                                             |
| Nginx 片段目錄      | `/etc/nginx/turaidc/`                                                             | `/etc/nginx/snippets/`                                                                                                                                                            |
| systemd / logrotate | 直接使用倉庫預設 `User=nginx` / `/etc/turaidc/edge.env` 為 `root:nginx`           | 推薦通過 drop-in（`turaidc-*.service.d/debian.conf`）覆蓋 `User=www-data` / `Group=www-data`；`/etc/turaidc/edge.env` 為 `root:www-data`；logrotate 替換為 `su www-data www-data` |
| 強制訪問控制        | SELinux（Enforcing，`semanage`/`setsebool`/`restorecon`）                         | 預設 AppArmor（通常無需上述 SELinux 命令）                                                                                                                                        |
| 防火牆              | `firewalld`（ipset 僅放行 Cloudflare 回源段）                                     | `nftables` / `ufw`（僅放行 Cloudflare 回源段）                                                                                                                                    |

## 關聯文件

- [通用部署](generic.md)：通用部署步驟。
- [四端 Nginx 偽靜態配置](../maintain/nginx-rules.md)：站點偽靜態規則。

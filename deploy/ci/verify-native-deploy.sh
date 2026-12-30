#!/usr/bin/env bash
# ============================================================================
# TuraIDC 原生部署集成验收脚本（CentOS Stream 10 主兼容 + Debian 13 双发行版）
#
# 目标：按 /etc/os-release 自动适配发行版，在干净 CentOS Stream 10（主）与
# Debian 13（trixie）环境中实际安装并启动 Nginx、PHP 8.6-FPM、Valkey/Redis、
# 调度、独立存活探针与 VNC Relay，端到端验收：
#   1. PHP 8.6 运行环境自检（app:doctor）与权限隔离（nginx/www-data 非 root 运行、.env 0600）
#   2. 生产安全预检（production_preflight.mjs --env --nginx-conf）
#   3. systemd 单元静态与路径校验（systemd-analyze verify）
#   4. 真实 HTTPS 反代（backend-api.conf.example + frontend-csp-www.conf）、安全响应头、
#      上传目录禁执行 PHP、隐藏文件拒绝、httpoxy 拦截、CORS 预检与本地 file:// SEO 渲染
#   5. 独立调度存活探针（未运行前告警失败 -> schedule:run 后通过）
#   6. VNC WebSocket 中继经由 Nginx /ws/vnc 转发与鉴权拒绝
#   7. 含单双引号及特殊字符密码的真实 MySQL 备份（0700/0600 原子落盘）与隔离库恢复校验
# ============================================================================

set -euo pipefail

SOURCE_DIR="${SOURCE_DIR:-/src}"
DEPLOY_DIR="${DEPLOY_DIR:-/opt/turaidc}"
MYSQL_HOST="${MYSQL_HOST:-127.0.0.1}"
MYSQL_PORT="${MYSQL_PORT:-3306}"
MYSQL_ROOT_PASSWORD="${MYSQL_ROOT_PASSWORD:-root}"
SKIP_APT_INSTALL="${SKIP_APT_INSTALL:-0}"
SKIP_PKG_INSTALL="${SKIP_PKG_INSTALL:-$SKIP_APT_INSTALL}"
TURAIDC_EDGE_BIN="${TURAIDC_EDGE_BIN:-}"

API_DOMAIN="api.turaidc-verify.com"
WWW_DOMAIN="www.turaidc-verify.com"
CONSOLE_DOMAIN="console.turaidc-verify.com"
ADMIN_DOMAIN="admin.turaidc-verify.com"
COOKIE_DOMAIN=".turaidc-verify.com"

DB_NAME="turaidc_native"
RESTORE_DB_NAME="turaidc_restore_verify"
DB_USER="turaidc_app"
# 故意包含单引号、双引号、反斜杠、$、# 与感叹号，验证标准 dotenv 解析与 mysqldump 凭据传递
DB_PASS_RAW=$'Tura\'Acc"2026\\$#987!'
REDIS_PASS="RedisNativeVerify2026!#987"

# 识别发行版家族
DISTRO_ID=""
DISTRO_ID_LIKE=""
if [ -r /etc/os-release ]; then
    # shellcheck disable=SC1091
    . /etc/os-release
    DISTRO_ID="${ID:-}"
    DISTRO_ID_LIKE="${ID_LIKE:-}"
fi

case " ${DISTRO_ID} ${DISTRO_ID_LIKE} " in
    *" centos "*|*" rhel "*|*" almalinux "*|*" rocky "*|*" fedora "*)
        DISTRO_FAMILY="rhel"
        DISTRO_LABEL="CentOS Stream 10"
        WEB_USER="nginx"
        WEB_GROUP="nginx"
        PHP_FPM_RUN_DIR="/run/php-fpm"
        PHP_FPM_SOCK="/run/php-fpm/www.sock"
        PHP_FPM_LOG="/var/log/php-fpm/error.log"
        PHP_FPM_BIN="/usr/sbin/php-fpm"
        NGINX_SNIPPET_DIR="/etc/nginx/turaidc"
        NGINX_API_CONF="/etc/nginx/conf.d/turaidc-api.conf"
        NGINX_WWW_CONF="/etc/nginx/conf.d/turaidc-www.conf"
        NGINX_PREFLIGHT_CONF="/etc/nginx/conf.d/turaidc-api.conf"
        MYSQL_CNF_DIR="/etc/my.cnf.d"
        ;;
    *" debian "*|*" ubuntu "*)
        DISTRO_FAMILY="debian"
        DISTRO_LABEL="Debian 13"
        WEB_USER="www-data"
        WEB_GROUP="www-data"
        PHP_FPM_RUN_DIR="/run/php"
        PHP_FPM_SOCK="/run/php/php8.6-fpm.sock"
        PHP_FPM_LOG="/var/log/php8.6-fpm.log"
        PHP_FPM_BIN="/usr/sbin/php-fpm8.6"
        NGINX_SNIPPET_DIR="/etc/nginx/snippets"
        NGINX_API_CONF="/etc/nginx/sites-available/turaidc-api.conf"
        NGINX_WWW_CONF="/etc/nginx/sites-available/turaidc-www.conf"
        NGINX_PREFLIGHT_CONF="/etc/nginx/sites-enabled/turaidc-api.conf"
        MYSQL_CNF_DIR="/etc/mysql/conf.d"
        ;;
    *)
        echo "[FAIL] 不支持的发行版：ID=${DISTRO_ID}, ID_LIKE=${DISTRO_ID_LIKE}" >&2
        exit 1
        ;;
esac

VNC_PID=""
QUEUE_WORKER_PID=""
OPS_AGENT_PID=""
EGRESS_PID=""
TMP_ROOT="$(mktemp -d)"
BACKUP_VERIFY_DIR=""
PROXY_PROBE_DIR=""
NGINX_LOOPBACK_CONF=""
EDGE_STUB_CREATED=0
EDGE_REAL_BIN=0
EDGE_ENV_CREATED=0

cleanup() {
    local status=$?
    if [ "$status" -ne 0 ]; then
        echo "=== [FAIL] ${DISTRO_LABEL} 原生部署验收失败，输出诊断日志 ===" >&2
        tail -n 50 /var/log/nginx/error.log 2>/dev/null >&2 || true
        tail -n 50 "$PHP_FPM_LOG" 2>/dev/null >&2 || true
        tail -n 50 "$DEPLOY_DIR/backend/storage/logs/"*.log 2>/dev/null >&2 || true
    fi
    if [ -n "$VNC_PID" ] && kill -0 "$VNC_PID" 2>/dev/null; then
        kill "$VNC_PID" 2>/dev/null || true
    fi
    if [ -n "$QUEUE_WORKER_PID" ] && kill -0 "$QUEUE_WORKER_PID" 2>/dev/null; then
        kill "$QUEUE_WORKER_PID" 2>/dev/null || true
    fi
    if [ -n "$OPS_AGENT_PID" ] && kill -0 "$OPS_AGENT_PID" 2>/dev/null; then
        kill "$OPS_AGENT_PID" 2>/dev/null || true
    fi
    if [ -n "$EGRESS_PID" ] && kill -0 "$EGRESS_PID" 2>/dev/null; then
        kill "$EGRESS_PID" 2>/dev/null || true
    fi
    if [ -n "$NGINX_LOOPBACK_CONF" ] && [ -e "$NGINX_LOOPBACK_CONF" ]; then
        rm -f "$NGINX_LOOPBACK_CONF"
    fi
    if [ -n "$PROXY_PROBE_DIR" ] && [ -d "$PROXY_PROBE_DIR" ]; then
        rm -rf "$PROXY_PROBE_DIR"
    fi
    if [ "$EDGE_STUB_CREATED" = "1" ]; then
        rm -f /usr/local/bin/turaidc-edge
    fi
    if [ "$EDGE_ENV_CREATED" = "1" ]; then
        rm -f /etc/turaidc/edge.env
    fi
    rm -rf "$TMP_ROOT"
    if [ -n "$BACKUP_VERIFY_DIR" ] && [ -d "$BACKUP_VERIFY_DIR" ]; then
        rm -rf "$BACKUP_VERIFY_DIR"
    fi
}
trap cleanup EXIT

log() {
    echo "[ACCEPTANCE][${DISTRO_LABEL}] $*"
}

fail() {
    echo "[FAIL][${DISTRO_LABEL}] $*" >&2
    exit 1
}

if [ "$SKIP_PKG_INSTALL" != "1" ]; then
    if [ "$DISTRO_FAMILY" = "rhel" ]; then
        log "1. 安装 CentOS Stream 10 原生运行依赖（CRB + EPEL 10 + Remi PHP 8.6 + Nginx + Valkey + MySQL Client + Node.js）"
        DNF_OPTS=(--setopt=install_weak_deps=False --setopt=fastestmirror=True)
        dnf -y -q "${DNF_OPTS[@]}" install --allowerasing \
            dnf-plugins-core \
            ca-certificates curl jq openssl python3 procps-ng iproute findutils \
            tar gzip sed shadow-utils systemd nodejs nginx \
            https://dl.fedoraproject.org/pub/epel/epel-release-latest-10.noarch.rpm \
            https://rpms.remirepo.net/enterprise/remi-release-10.rpm
        dnf -y -q config-manager --set-enabled crb || dnf -y -q config-manager setopt crb.enabled=1
        dnf -y -q module reset php || true
        dnf -y -q module enable php:remi-8.6
        # PHP 8.6 已内置 OPcache（不再有独立 php-opcache 包）；合并 PHP 8.6 + 缓存 + MySQL 客户端为单次事务。
        if ! dnf -y -q "${DNF_OPTS[@]}" install \
            php-fpm php-cli php-mysqlnd php-gd php-zip php-intl \
            php-bcmath php-mbstring php-curl php-xml php-sodium \
            php-pecl-redis6 valkey mysql; then
            dnf -y -q "${DNF_OPTS[@]}" install \
                php-fpm php-cli php-mysqlnd php-gd php-zip php-intl \
                php-bcmath php-mbstring php-curl php-xml php-sodium
            dnf -y -q "${DNF_OPTS[@]}" install php-pecl-redis6 || dnf -y -q "${DNF_OPTS[@]}" install php-pecl-redis5 || dnf -y -q "${DNF_OPTS[@]}" install php-redis
            dnf -y -q "${DNF_OPTS[@]}" install valkey || dnf -y -q "${DNF_OPTS[@]}" install redis
            dnf -y -q "${DNF_OPTS[@]}" install mysql || dnf -y -q "${DNF_OPTS[@]}" install mariadb
        fi
        if ! command -v composer >/dev/null 2>&1; then
            if ! dnf -y -q "${DNF_OPTS[@]}" install composer; then
                EXPECTED_CHECKSUM="$(curl -fsSL --retry 3 --retry-delay 2 --connect-timeout 15 --max-time 60 https://composer.github.io/installer.sig | tr -d '[:space:]')"
                [[ "$EXPECTED_CHECKSUM" =~ ^[0-9a-fA-F]{96}$ ]] || fail "Composer 安装器 SHA-384 校验和格式无效"
                curl -fsSL --retry 3 --retry-delay 2 --connect-timeout 15 --max-time 60 https://getcomposer.org/installer -o "$TMP_ROOT/composer-setup.php"
                ACTUAL_CHECKSUM="$(/usr/bin/php -r 'echo hash_file("sha384", $argv[1]);' "$TMP_ROOT/composer-setup.php")"
                [ "${EXPECTED_CHECKSUM,,}" = "$ACTUAL_CHECKSUM" ] || fail "Composer 安装器 SHA-384 校验失败"
                /usr/bin/php "$TMP_ROOT/composer-setup.php" --install-dir=/usr/local/bin --filename=composer
                rm -f "$TMP_ROOT/composer-setup.php"
            fi
        fi
        # 确认 /usr/bin/php 为 8.6
        /usr/bin/php -v | head -n 1
        /usr/bin/php -r 'exit(version_compare(PHP_VERSION, "8.6.0", ">=") ? 0 : 1);' || fail "CentOS Stream 10 /usr/bin/php 版本低于 8.6"
    else
        log "1. 安装 Debian 13 原生运行依赖（Nginx + Sury PHP 8.6-FPM + Redis + MySQL Client + systemd + Node.js）"
        export DEBIAN_FRONTEND=noninteractive
        apt-get update -qq
        apt-get install -y -qq --no-install-recommends \
            ca-certificates curl jq openssl python3 procps iproute2 gnupg \
            nginx redis-server default-mysql-client systemd nodejs
        install -d -m 0755 /usr/share/keyrings
        curl -fsSL --retry 3 --retry-delay 2 --connect-timeout 15 --max-time 60 \
            https://packages.sury.org/php/apt.gpg \
            -o /usr/share/keyrings/deb.sury.org-php.gpg
        chmod 0644 /usr/share/keyrings/deb.sury.org-php.gpg
        echo "deb [signed-by=/usr/share/keyrings/deb.sury.org-php.gpg] https://packages.sury.org/php/ trixie main" \
            > /etc/apt/sources.list.d/php.list
        apt-get update -qq
        apt-get install -y -qq --no-install-recommends \
            php8.6-fpm php8.6-cli php8.6-mysql php8.6-gd php8.6-zip php8.6-intl \
            php8.6-bcmath php8.6-mbstring php8.6-curl php8.6-xml php8.6-redis composer
        if command -v update-alternatives >/dev/null 2>&1 && [ -x /usr/bin/php8.6 ]; then
            update-alternatives --set php /usr/bin/php8.6 || true
        fi
        /usr/bin/php -v | head -n 1
        /usr/bin/php -r 'exit(version_compare(PHP_VERSION, "8.6.0", ">=") ? 0 : 1);' || fail "Debian 13 /usr/bin/php 版本低于 8.6"
    fi
fi

# 校验必需 PHP 扩展（sodium 用于现代加密/签名能力）
/usr/bin/php -m | grep -iq '^sodium$' || fail "缺少必需 PHP 扩展：sodium"

# 兼容 valkey-server / redis-server 与 valkey-cli / redis-cli
CACHE_SERVER_BIN=""
for candidate in valkey-server redis-server; do
    if command -v "$candidate" >/dev/null 2>&1; then
        CACHE_SERVER_BIN="$candidate"
        break
    fi
done
[ -n "$CACHE_SERVER_BIN" ] || fail "未找到 valkey-server 或 redis-server"

CACHE_CLI_BIN=""
for candidate in valkey-cli redis-cli; do
    if command -v "$candidate" >/dev/null 2>&1; then
        CACHE_CLI_BIN="$candidate"
        break
    fi
done
[ -n "$CACHE_CLI_BIN" ] || fail "未找到 valkey-cli 或 redis-cli"

log "2. 复制源码到标准原生目录 $DEPLOY_DIR"
[[ -n "$DEPLOY_DIR" && "$DEPLOY_DIR" != "/" ]] || fail "DEPLOY_DIR 非法：${DEPLOY_DIR}"
rm -rf "$DEPLOY_DIR"
mkdir -p "$DEPLOY_DIR"
tar -C "$SOURCE_DIR" \
    --exclude='.git' \
    --exclude='node_modules' \
    --exclude='backend/vendor' \
    --exclude='backend/.env' \
    --exclude='backend/storage' \
    --exclude='backend/bootstrap/cache' \
    -cf - . | tar -C "$DEPLOY_DIR" -xf -

mkdir -p \
    "$DEPLOY_DIR/backend/storage/framework/cache/data" \
    "$DEPLOY_DIR/backend/storage/framework/sessions" \
    "$DEPLOY_DIR/backend/storage/framework/views" \
    "$DEPLOY_DIR/backend/storage/logs" \
    "$DEPLOY_DIR/backend/storage/app/public" \
    "$DEPLOY_DIR/backend/storage/app/private" \
    "$DEPLOY_DIR/backend/bootstrap/cache" \
    "$DEPLOY_DIR/backend/public/uploads" \
    "$DEPLOY_DIR/backend/public/media" \
    "$DEPLOY_DIR/frontend-user-v3-www/dist"

# 创建官网前端壳夹具，验证本地 file:// SEO 渲染链路
cat > "$DEPLOY_DIR/frontend-user-v3-www/dist/index.html" <<'HTML'
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="UTF-8">
<title>Default Shell</title>
<meta name="robots" content="noindex">
</head>
<body><div id="app"></div></body>
</html>
HTML

log "3. 安装后端生产依赖并准备客户端 TLS 兼容配置"
cd "$DEPLOY_DIR/backend"
COMPOSER_ALLOW_SUPERUSER=1 composer install --no-dev --optimize-autoloader --no-interaction --prefer-dist --no-progress --no-scripts

# MariaDB 客户端（如 Debian 13 default-mysql-client 或 RHEL mariadb）面对 CI MySQL 8.0 自签证书需关闭链校验但保留 TLS 通道。
if mysql --help 2>&1 | grep -q -- '--skip-ssl-verify-server-cert'; then
    mkdir -p "$MYSQL_CNF_DIR"
    cat > "${MYSQL_CNF_DIR}/99-ci-local.cnf" <<'CNF'
[client]
skip-ssl-verify-server-cert
CNF
fi

log "4. 启动本机 ${CACHE_SERVER_BIN}（带强密码）、初始化 MySQL 账号与 .env 并执行 app:doctor"
"$CACHE_SERVER_BIN" --daemonize yes --bind 127.0.0.1 --port 6379 --requirepass "$REDIS_PASS" --save ""
for _ in $(seq 1 20); do
    if VALKEYCLI_AUTH="$REDIS_PASS" REDISCLI_AUTH="$REDIS_PASS" "$CACHE_CLI_BIN" -h 127.0.0.1 -p 6379 ping | grep -q PONG; then
        break
    fi
    sleep 0.5
done
VALKEYCLI_AUTH="$REDIS_PASS" REDISCLI_AUTH="$REDIS_PASS" "$CACHE_CLI_BIN" -h 127.0.0.1 -p 6379 ping | grep -q PONG || fail "${CACHE_SERVER_BIN} 启动失败"

# 用 SQL 字符串与 dotenv 规则分别转义含特殊字符的数据库密码
DB_PASS_SQL="$(python3 -c 'import sys; s=sys.argv[1]; print(s.replace("\\", "\\\\").replace("\x27", "\\\x27"))' "$DB_PASS_RAW")"
DB_PASS_ENV_ESCAPED="$(python3 -c 'import sys; s=sys.argv[1]; print(s.replace("\\", "\\\\").replace("\"", "\\\"").replace("$", "\\$"))' "$DB_PASS_RAW")"
REDIS_PASS_ENV_ESCAPED="$(python3 -c 'import sys; s=sys.argv[1]; print(s.replace("\\", "\\\\").replace("\"", "\\\"").replace("$", "\\$"))' "$REDIS_PASS")"
MYSQL_PWD="$MYSQL_ROOT_PASSWORD" mysql -h"$MYSQL_HOST" -P"$MYSQL_PORT" -uroot <<SQL
DROP DATABASE IF EXISTS \`${DB_NAME}\`;
DROP DATABASE IF EXISTS \`${RESTORE_DB_NAME}\`;
CREATE DATABASE \`${DB_NAME}\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
DROP USER IF EXISTS '${DB_USER}'@'%';
DROP USER IF EXISTS '${DB_USER}'@'127.0.0.1';
CREATE USER '${DB_USER}'@'%' IDENTIFIED BY '${DB_PASS_SQL}';
GRANT ALL PRIVILEGES ON \`${DB_NAME}\`.* TO '${DB_USER}'@'%';
FLUSH PRIVILEGES;
SQL

APP_KEY_VAL="base64:$(openssl rand -base64 32 | tr -d '\n')"
INTERNAL_SUBSYSTEM_SECRET_VAL="$(openssl rand -hex 32)"
cat > "$DEPLOY_DIR/backend/.env" <<EOF
APP_NAME="TuraIDC Native Verify"
APP_ENV=production
APP_KEY=${APP_KEY_VAL}
APP_DEBUG=false
APP_TIMEZONE=Asia/Shanghai
APP_URL=https://${API_DOMAIN}
FRONTEND_URL=https://${WWW_DOMAIN}
CLIENT_CONSOLE_URL=https://${CONSOLE_DOMAIN}
ADMIN_URL=https://${ADMIN_DOMAIN}
CLIENT_SESSION_COOKIE_DOMAIN=${COOKIE_DOMAIN}
SESSION_DOMAIN=${COOKIE_DOMAIN}
SESSION_DRIVER=file
SESSION_SECURE_COOKIE=true
SESSION_HTTP_ONLY=true
SESSION_SAME_SITE=lax
DB_CONNECTION=mysql
DB_HOST=${MYSQL_HOST}
DB_PORT=${MYSQL_PORT}
DB_DATABASE=${DB_NAME}
DB_USERNAME=${DB_USER}
DB_PASSWORD="${DB_PASS_ENV_ESCAPED}"
# CI service MySQL uses an ephemeral self-signed certificate. Keep the test
# connection encrypted while disabling certificate verification for this fixture.
MYSQL_SSL_VERIFY_SERVER_CERT=false
CACHE_STORE=redis
QUEUE_CONNECTION=redis
TURAIDC_EXTERNAL_QUEUE_WORKER=true
REDIS_CLIENT=phpredis
REDIS_HOST=127.0.0.1
REDIS_PORT=6379
REDIS_PASSWORD="${REDIS_PASS_ENV_ESCAPED}"
TURAIDC_EXTERNAL_LIVENESS_LOOP=true
INTERNAL_SUBSYSTEM_SECRET=${INTERNAL_SUBSYSTEM_SECRET_VAL}
INTERNAL_SUBSYSTEM_MAX_SKEW_SECONDS=60
INTERNAL_SUBSYSTEM_ALLOWED_IPS=127.0.0.1,::1
EOF

chown "${WEB_USER}:${WEB_GROUP}" "$DEPLOY_DIR/backend/.env"
chmod 600 "$DEPLOY_DIR/backend/.env"
chown -R "${WEB_USER}:${WEB_GROUP}" \
    "$DEPLOY_DIR/backend/storage" \
    "$DEPLOY_DIR/backend/bootstrap/cache" \
    "$DEPLOY_DIR/backend/public/uploads" \
    "$DEPLOY_DIR/backend/public/media" \
    "$DEPLOY_DIR/frontend-user-v3-www/dist"
chmod -R 775 \
    "$DEPLOY_DIR/backend/storage" \
    "$DEPLOY_DIR/backend/bootstrap/cache" \
    "$DEPLOY_DIR/backend/public/uploads" \
    "$DEPLOY_DIR/backend/public/media"

MYSQL_PWD="$MYSQL_ROOT_PASSWORD" mysql -h"$MYSQL_HOST" -P"$MYSQL_PORT" -uroot "$DB_NAME" < "$DEPLOY_DIR/backend/database/schema/mysql-schema.sql"
su -s /bin/bash "$WEB_USER" -c "cd '$DEPLOY_DIR/backend' && /usr/bin/php artisan package:discover --ansi && /usr/bin/php artisan app:doctor"
su -s /bin/bash "$WEB_USER" -c "cd '$DEPLOY_DIR/backend' && /usr/bin/php artisan migrate --force"
su -s /bin/bash "$WEB_USER" -c "cd '$DEPLOY_DIR/backend' && /usr/bin/php artisan optimize:clear && /usr/bin/php artisan config:cache && /usr/bin/php artisan route:cache"

log "4.5. 校验 PHP 8.6 OPcache Preloading（preload.php 零 Warning）"
PRELOAD_OUT="$(su -s /bin/bash "$WEB_USER" -c "/usr/bin/php -d opcache.enable=1 -d opcache.enable_cli=1 -d opcache.preload='$DEPLOY_DIR/backend/preload.php' -r 'echo \"PRELOAD_OK\n\";'" 2>&1)"
printf '%s\n' "$PRELOAD_OUT"
grep -qx "PRELOAD_OK" <<< "$PRELOAD_OUT" || fail "OPcache preload 未输出 PRELOAD_OK"
! grep -iq 'warning' <<< "$PRELOAD_OUT" || fail "OPcache preload 存在 Warning 输出：${PRELOAD_OUT}"

log "5. 启动 PHP 8.6-FPM 并校验权限隔离与 Unix socket (${PHP_FPM_SOCK})"
mkdir -p "$PHP_FPM_RUN_DIR"
chown "${WEB_USER}:${WEB_GROUP}" "$PHP_FPM_RUN_DIR"

if [ "$DISTRO_FAMILY" = "rhel" ]; then
    mkdir -p /var/log/php-fpm /var/lib/php/session /var/lib/php/wsdlcache /var/lib/php/opcache
    chown -R "${WEB_USER}:${WEB_GROUP}" /var/log/php-fpm /var/lib/php/session /var/lib/php/wsdlcache /var/lib/php/opcache
    if [ -f /etc/php-fpm.d/www.conf ]; then
        python3 - <<'PY'
import pathlib, re
p = pathlib.Path("/etc/php-fpm.d/www.conf")
text = p.read_text(encoding="utf-8")
def set_kv(src, key, val):
    pat = re.compile(rf"^[;\s]*{re.escape(key)}\s*=.*$", re.M)
    if pat.search(src):
        return pat.sub(f"{key} = {val}", src, count=1)
    return src + f"\n{key} = {val}\n"
text = set_kv(text, "user", "nginx")
text = set_kv(text, "group", "nginx")
text = set_kv(text, "listen", "/run/php-fpm/www.sock")
text = set_kv(text, "listen.owner", "nginx")
text = set_kv(text, "listen.group", "nginx")
text = set_kv(text, "listen.mode", "0660")
# 禁用 listen.acl_users，确保 socket 属主严格遵循 listen.owner/listen.group
text = re.sub(r"^\s*listen\.acl_users\s*=.*$", ";listen.acl_users =", text, flags=re.M)
p.write_text(text, encoding="utf-8")
PY
    fi
fi

"$PHP_FPM_BIN" -t
"$PHP_FPM_BIN" -D
for _ in $(seq 1 20); do
    [ -S "$PHP_FPM_SOCK" ] && break
    sleep 0.25
done
[ -S "$PHP_FPM_SOCK" ] || fail "PHP 8.6-FPM socket 未就绪：${PHP_FPM_SOCK}"
test "$(stat -c '%U' "$PHP_FPM_SOCK")" = "$WEB_USER" || fail "PHP-FPM socket 属主非 ${WEB_USER}"
ps -eo user,comm | awk -v u="$WEB_USER" '$2 ~ /^php-fpm/ && $1 == u {found=1} END {exit !found}' || fail "未检测到 ${WEB_USER} 运行的 php-fpm worker"

log "6. 配置真实 Nginx 模板（backend-api.conf.example + frontend-csp-www.conf）与自签 TLS"
mkdir -p /etc/nginx/ssl "$NGINX_SNIPPET_DIR"
openssl req -x509 -nodes -days 30 -newkey rsa:2048 \
    -keyout "/etc/nginx/ssl/${API_DOMAIN}.key" \
    -out "/etc/nginx/ssl/${API_DOMAIN}.pem" \
    -subj "/CN=${API_DOMAIN}" >/dev/null 2>&1
openssl req -x509 -nodes -days 30 -newkey rsa:2048 \
    -keyout "/etc/nginx/ssl/${WWW_DOMAIN}.key" \
    -out "/etc/nginx/ssl/${WWW_DOMAIN}.pem" \
    -subj "/CN=${WWW_DOMAIN}" >/dev/null 2>&1

if [ "$DISTRO_FAMILY" = "rhel" ]; then
    # 隔离 CentOS 默认 nginx.conf 中的 server 块，保留干净的 http {} 并引入 conf.d/*.conf
    cat > /etc/nginx/nginx.conf <<'NGINX_MAIN'
user nginx;
worker_processes auto;
error_log /var/log/nginx/error.log notice;
pid /run/nginx.pid;

include /usr/share/nginx/modules/*.conf;

events {
    worker_connections 1024;
}

http {
    log_format  main  '$remote_addr - $remote_user [$time_local] "$request" '
                      '$status $body_bytes_sent "$http_referer" '
                      '"$http_user_agent" "$http_x_forwarded_for"';

    access_log  /var/log/nginx/access.log  main;

    sendfile            on;
    tcp_nopush          on;
    keepalive_timeout   65;
    types_hash_max_size 4096;

    include             /etc/nginx/mime.types;
    default_type        application/octet-stream;

    include /etc/nginx/conf.d/*.conf;
}
NGINX_MAIN
    rm -f /etc/nginx/conf.d/default.conf /etc/nginx/conf.d/php-fpm.conf
    sed \
        -e "s/api\.example\.com/${API_DOMAIN}/g" \
        "$DEPLOY_DIR/deploy/nginx/backend-api.conf.example" \
        > "$NGINX_API_CONF"
else
    # Debian 13：将默认 CentOS socket 路径适配为 /run/php/php8.6-fpm.sock
    sed \
        -e "s/api\.example\.com/${API_DOMAIN}/g" \
        -e "s|unix:/run/php-fpm/www\.sock|unix:${PHP_FPM_SOCK}|g" \
        "$DEPLOY_DIR/deploy/nginx/backend-api.conf.example" \
        > "$NGINX_API_CONF"
fi

cp "$DEPLOY_DIR/deploy/nginx/frontend-csp-www.conf" "${NGINX_SNIPPET_DIR}/turaidc-www-csp.conf"
[ -s "${NGINX_SNIPPET_DIR}/turaidc-www-csp.conf" ] || fail "官网 CSP 响应头片段为空"

cat > "$NGINX_WWW_CONF" <<EOF
server {
    listen 443 ssl;
    http2 on;
    server_name ${WWW_DOMAIN};

    ssl_certificate     /etc/nginx/ssl/${WWW_DOMAIN}.pem;
    ssl_certificate_key /etc/nginx/ssl/${WWW_DOMAIN}.key;

    root ${DEPLOY_DIR}/frontend-user-v3-www/dist;
    index index.html;

    include ${NGINX_SNIPPET_DIR}/turaidc-www-csp.conf;

    location = /about {
        limit_except GET HEAD { deny all; }
        proxy_pass https://127.0.0.1:443/seo/www/about;
        proxy_ssl_server_name on;
        proxy_ssl_name ${API_DOMAIN};
        proxy_ssl_verify off;
        proxy_set_header Host ${API_DOMAIN};
        proxy_set_header X-Real-IP \$remote_addr;
        proxy_set_header X-Forwarded-For \$remote_addr;
        proxy_set_header X-Forwarded-Proto https;
        proxy_hide_header Strict-Transport-Security;
        proxy_hide_header Content-Security-Policy;
        proxy_hide_header X-Frame-Options;
        proxy_hide_header X-Content-Type-Options;
        proxy_hide_header Referrer-Policy;
        proxy_hide_header Permissions-Policy;
        proxy_hide_header X-XSS-Protection;
    }

    location ~ ^/(robots\.txt|sitemap\.xml)$ {
        limit_except GET HEAD { deny all; }
        proxy_pass https://127.0.0.1:443;
        proxy_ssl_server_name on;
        proxy_ssl_name ${API_DOMAIN};
        proxy_ssl_verify off;
        proxy_set_header Host ${API_DOMAIN};
        proxy_set_header X-Real-IP \$remote_addr;
        proxy_set_header X-Forwarded-For \$remote_addr;
        proxy_set_header X-Forwarded-Proto https;
        proxy_hide_header Strict-Transport-Security;
        proxy_hide_header Content-Security-Policy;
        proxy_hide_header X-Frame-Options;
        proxy_hide_header X-Content-Type-Options;
        proxy_hide_header Referrer-Policy;
        proxy_hide_header Permissions-Policy;
        proxy_hide_header X-XSS-Protection;
    }

    location / {
        try_files \$uri \$uri/ /index.html;
    }
}
EOF

if [ "$DISTRO_FAMILY" = "debian" ]; then
    rm -f /etc/nginx/sites-enabled/default
    ln -sf "$NGINX_API_CONF" /etc/nginx/sites-enabled/turaidc-api.conf
    ln -sf "$NGINX_WWW_CONF" /etc/nginx/sites-enabled/turaidc-www.conf
fi

nginx -t
nginx
ps -eo user,comm | awk -v u="$WEB_USER" '$2 == "nginx" && $1 == u {found=1} END {exit !found}' || fail "未检测到 ${WEB_USER} 运行的 nginx worker"

log "7. 校验生产安全预检（.env + 真实 Nginx PHP-FPM socket）与 systemd 单元"
test "$(stat -c '%a' "$DEPLOY_DIR/backend/.env")" = "600" || fail ".env 权限非 600"
test "$(stat -c '%U' "$DEPLOY_DIR/backend/.env")" = "$WEB_USER" || fail ".env 属主非 ${WEB_USER}"

node "$DEPLOY_DIR/backend/scripts/production_preflight.mjs" \
    --env "$DEPLOY_DIR/backend/.env" \
    --nginx-conf "$NGINX_PREFLIGHT_CONF"

cp "$DEPLOY_DIR/deploy/systemd/"*.service "$DEPLOY_DIR/deploy/systemd/"*.timer /etc/systemd/system/
if [ "$DISTRO_FAMILY" = "debian" ]; then
    # Debian 13 验收机将默认 nginx 用户适配为 www-data
    sed -i -e 's/^User=nginx$/User=www-data/' -e 's/^Group=nginx$/Group=www-data/' \
        /etc/systemd/system/turaidc-*.service
fi
if [ -n "$TURAIDC_EDGE_BIN" ] && [ -x "$TURAIDC_EDGE_BIN" ]; then
    install -d -m 0755 /usr/local/bin
    install -m 0755 "$TURAIDC_EDGE_BIN" /usr/local/bin/turaidc-edge
    EDGE_STUB_CREATED=1
    EDGE_REAL_BIN=1
    /usr/local/bin/turaidc-edge --help >/dev/null 2>&1 || fail "真实 turaidc-edge --help 校验失败"
    /usr/local/bin/turaidc-edge version || fail "真实 turaidc-edge version 校验失败"
elif [ ! -x /usr/local/bin/turaidc-edge ]; then
    log "警告：未提供可执行的 TURAIDC_EDGE_BIN，回退创建占位 stub（仅用于本地无预构建 Go 二进制的静态验证）"
    install -d -m 0755 /usr/local/bin
    printf '#!/usr/bin/env sh\nexit 0\n' > /usr/local/bin/turaidc-edge
    chmod 0755 /usr/local/bin/turaidc-edge
    EDGE_STUB_CREATED=1
elif /usr/local/bin/turaidc-edge --help >/dev/null 2>&1 && /usr/local/bin/turaidc-edge version >/dev/null 2>&1; then
    EDGE_REAL_BIN=1
fi

if [ ! -f /etc/turaidc/edge.env ] && [ -f "$DEPLOY_DIR/deploy/systemd/edge.env.example" ]; then
    install -d -m 0750 /etc/turaidc
    chown "root:${WEB_GROUP}" /etc/turaidc
    cp "$DEPLOY_DIR/deploy/systemd/edge.env.example" /etc/turaidc/edge.env
    sed -i \
        -e "s|^INTERNAL_SUBSYSTEM_SECRET=.*|INTERNAL_SUBSYSTEM_SECRET=${INTERNAL_SUBSYSTEM_SECRET_VAL}|" \
        -e "s|^VNC_RELAY_INTERNAL_API_BASE=.*|VNC_RELAY_INTERNAL_API_BASE=http://127.0.0.1:8080|" \
        /etc/turaidc/edge.env
    chown "root:${WEB_GROUP}" /etc/turaidc/edge.env
    chmod 0640 /etc/turaidc/edge.env
    EDGE_ENV_CREATED=1
fi

if command -v systemd-analyze >/dev/null 2>&1; then
    systemd-analyze verify \
        /etc/systemd/system/turaidc-scheduler-liveness.service \
        /etc/systemd/system/turaidc-scheduler-liveness.timer \
        /etc/systemd/system/turaidc-vnc-relay.service \
        /etc/systemd/system/turaidc-egress-gateway.service \
        /etc/systemd/system/turaidc-ops-agent.service \
        /etc/systemd/system/turaidc-queue-worker@default.service
else
    log "容器内未提供 systemd-analyze，跳过单元 verify（仅保留静态文件复制检查）"
fi

if command -v getenforce >/dev/null 2>&1; then
    log "当前容器 SELinux 状态：$(getenforce || true)（生产主机需启用 Enforcing 并按 bare-metal.md 配置）"
else
    log "容器未安装 SELinux 工具（生产 CentOS Stream 10 主机需启用 Enforcing 并按 bare-metal.md 配置）"
fi

log "8. 校验独立调度存活探针（停滞告警 -> schedule:run -> 探针通过）"
if su -s /bin/bash "$WEB_USER" -c "cd '$DEPLOY_DIR/backend' && /usr/bin/php artisan scheduler:liveness --max-age=180"; then
    fail "无心跳记录时 scheduler:liveness 应当返回非零退出码"
fi
su -s /bin/bash "$WEB_USER" -c "cd '$DEPLOY_DIR/backend' && /usr/bin/php artisan schedule:run"
su -s /bin/bash "$WEB_USER" -c "cd '$DEPLOY_DIR/backend' && /usr/bin/php artisan scheduler:liveness --max-age=180"

log "9. 验收 HTTPS API、就绪契约、CORS 预检、安全响应头与上传隔离"
api_curl() {
    curl -sk --resolve "${API_DOMAIN}:443:127.0.0.1" "$@"
}
www_curl() {
    curl -sk --resolve "${WWW_DOMAIN}:443:127.0.0.1" "$@"
}

HEALTH_HEADERS="$TMP_ROOT/health.headers"
HEALTH_BODY="$TMP_ROOT/health.body"
HEALTH_CODE="$(api_curl -D "$HEALTH_HEADERS" -o "$HEALTH_BODY" -w '%{http_code}' "https://${API_DOMAIN}/api/health")"
[ "$HEALTH_CODE" = "200" ] || fail "/api/health 返回 HTTP ${HEALTH_CODE}"
jq -e '.code == 0 and .data.status == "alive"' "$HEALTH_BODY" >/dev/null || fail "/api/health 响应不符合契约"
grep -iq '^x-content-type-options:[[:space:]]*nosniff' "$HEALTH_HEADERS" || fail "API 缺少 X-Content-Type-Options: nosniff"
XFO_COUNT="$(grep -ic '^x-frame-options:' "$HEALTH_HEADERS" || true)"
[ "$XFO_COUNT" = "1" ] || fail "API X-Frame-Options 响应头数量异常（预期 1，实际 ${XFO_COUNT}）"
grep -iq '^x-frame-options:[[:space:]]*SAMEORIGIN' "$HEALTH_HEADERS" || fail "API 缺少 X-Frame-Options: SAMEORIGIN"
grep -iq '^referrer-policy:[[:space:]]*strict-origin-when-cross-origin' "$HEALTH_HEADERS" || fail "API 缺少 Referrer-Policy"

# 倒置 WAF 回环反代（realip + 纯 HTTP 127.0.0.1:8080）冒烟校验：
# 验证直接引用 backend-api.conf.example 的 fastcgi_param 覆写后，
# PHP/Laravel 观测到 REMOTE_ADDR=127.0.0.1、$request->ip()=198.51.100.10、$request->isSecure()=true。
PROXY_PROBE_DIR="$(mktemp -d)"
chmod 755 "$PROXY_PROBE_DIR"
cat > "$PROXY_PROBE_DIR/proxy_probe.php" <<'PHP'
<?php
$deployDir = (string) ($_SERVER['TURAID_DEPLOY_DIR'] ?? '/opt/turaidc');
require rtrim($deployDir, '/') . '/backend/vendor/autoload.php';
$request = \Illuminate\Http\Request::createFromGlobals();
$request::setTrustedProxies(
    ['127.0.0.1', '::1'],
    \Symfony\Component\HttpFoundation\Request::HEADER_X_FORWARDED_FOR
        | \Symfony\Component\HttpFoundation\Request::HEADER_X_FORWARDED_PORT
        | \Symfony\Component\HttpFoundation\Request::HEADER_X_FORWARDED_PROTO
);
header('Content-Type: application/json');
echo json_encode([
    'remote_addr' => $_SERVER['REMOTE_ADDR'] ?? null,
    'https' => $_SERVER['HTTPS'] ?? null,
    'forwarded_for' => $_SERVER['HTTP_X_FORWARDED_FOR'] ?? null,
    'forwarded_proto' => $_SERVER['HTTP_X_FORWARDED_PROTO'] ?? null,
    'forwarded_port' => $_SERVER['HTTP_X_FORWARDED_PORT'] ?? null,
    'client_ip' => $request->ip(),
    'is_secure' => $request->isSecure(),
]);
PHP
chmod 644 "$PROXY_PROBE_DIR/proxy_probe.php"

if [ "$DISTRO_FAMILY" = "rhel" ]; then
    NGINX_LOOPBACK_CONF="/etc/nginx/conf.d/turaidc-api-loopback-verify.conf"
else
    NGINX_LOOPBACK_CONF="/etc/nginx/sites-enabled/turaidc-api-loopback-verify.conf"
fi

# 复用模板主 :443 块中的通用 fastcgi_param（排除第二个 127.0.0.1:8080 内部块），
# 并按 backend-api.conf.example 倒置 WAF 回环模式注释段显式固定协议/端口/HTTPS。
BACKEND_FASTCGI_PARAMS="$(awk '/^# =+$/ && NR>20 {exit} /^[[:space:]]*fastcgi_param[[:space:]]+/ {print}' "$DEPLOY_DIR/deploy/nginx/backend-api.conf.example" | grep -vE 'SCRIPT_FILENAME|PATH_INFO|HTTP_X_FORWARDED_PROTO|HTTP_X_FORWARDED_PORT|HTTPS[[:space:]]')"
cat > "$NGINX_LOOPBACK_CONF" <<EOF
server {
    listen 127.0.0.1:18080;
    server_name ${API_DOMAIN};
    set_real_ip_from 127.0.0.1;
    real_ip_header X-Real-IP;
    real_ip_recursive off;

    location = /__turaidc_proxy_probe {
        fastcgi_pass unix:${PHP_FPM_SOCK};
        include fastcgi_params;
${BACKEND_FASTCGI_PARAMS}
        fastcgi_param HTTP_X_FORWARDED_PROTO https;
        fastcgi_param HTTP_X_FORWARDED_PORT 443;
        fastcgi_param HTTPS on;
        fastcgi_param TURAID_DEPLOY_DIR ${DEPLOY_DIR};
        fastcgi_param SCRIPT_FILENAME ${PROXY_PROBE_DIR}/proxy_probe.php;
    }
}
EOF

nginx -t
nginx -s reload
for _ in $(seq 1 20); do
    if ss -tln | grep -q '127\.0\.0\.1:18080'; then
        break
    fi
    sleep 0.25
done
ss -tln | grep -q '127\.0\.0\.1:18080' || fail "Nginx 回环验收端口 127.0.0.1:18080 未监听"
PROXY_PROBE_BODY="$TMP_ROOT/proxy_probe.body"
PROXY_PROBE_CODE="$(curl -s -o "$PROXY_PROBE_BODY" -w '%{http_code}' \
    -H "Host: ${API_DOMAIN}" \
    -H "X-Real-IP: 198.51.100.10" \
    -H "X-Forwarded-For: 203.0.113.99" \
    -H "X-Forwarded-Proto: https" \
    "http://127.0.0.1:18080/__turaidc_proxy_probe")"
[ "$PROXY_PROBE_CODE" = "200" ] || { cat "$PROXY_PROBE_BODY" >&2; fail "回环反代探针返回 HTTP ${PROXY_PROBE_CODE}"; }
jq -e '.remote_addr == "127.0.0.1" and .client_ip == "198.51.100.10" and .is_secure == true' "$PROXY_PROBE_BODY" >/dev/null || {
    cat "$PROXY_PROBE_BODY" >&2
    fail "倒置 WAF 回环反代 TrustProxies / isSecure() 校验失败"
}
rm -f "$NGINX_LOOPBACK_CONF"
NGINX_LOOPBACK_CONF=""
rm -rf "$PROXY_PROBE_DIR"
PROXY_PROBE_DIR=""
nginx -t
nginx -s reload
log "倒置 WAF 回环反代冒烟校验通过（REMOTE_ADDR=127.0.0.1, ip=198.51.100.10, isSecure=true）"

# 校验公网 :443 显式封堵内部子系统前缀（/api/internal/* 返回 404）
PUBLIC_INTERNAL_CODE="$(api_curl -X POST -o /dev/null -w '%{http_code}' "https://${API_DOMAIN}/api/internal/v1/vnc/consume")"
[ "$PUBLIC_INTERNAL_CODE" = "404" ] || fail "公网 :443 未封堵 /api/internal/ 前缀，实际 HTTP ${PUBLIC_INTERNAL_CODE}"

# 启动常驻 Redis 队列 Worker 验证新默认 QUEUE_CONNECTION=redis 运行链路
su -s /bin/bash "$WEB_USER" -c "cd '$DEPLOY_DIR/backend' && exec /usr/bin/php artisan queue:work redis --queue=default,provision --sleep=1 --tries=1 --max-time=120" >"$TMP_ROOT/queue-worker.log" 2>&1 &
QUEUE_WORKER_PID=$!
sleep 1
kill -0 "$QUEUE_WORKER_PID" 2>/dev/null || { cat "$TMP_ROOT/queue-worker.log" >&2; fail "常驻 Redis 队列 Worker 启动失败"; }

READY_BODY="$TMP_ROOT/ready.body"
READY_CODE="$(api_curl -o "$READY_BODY" -w '%{http_code}' "https://${API_DOMAIN}/api/ready")"
[ "$READY_CODE" = "200" ] || { cat "$READY_BODY" >&2; fail "/api/ready 返回 HTTP ${READY_CODE}"; }
jq -e '.code == 0 and .data.status == "ready" and .data.checks.database == true and .data.checks.cache == true and .data.checks.storage == true and .data.checks.scheduler == true and .data.checks.queue == true' "$READY_BODY" >/dev/null || {
    cat "$READY_BODY" >&2
    fail "/api/ready 检查项未全部为 true"
}

CORS_HEADERS="$TMP_ROOT/cors.headers"
CORS_CODE="$(api_curl -X OPTIONS \
    -H "Origin: https://${WWW_DOMAIN}" \
    -H "Access-Control-Request-Method: GET" \
    -H "Access-Control-Request-Headers: authorization,content-type,x-locale,x-request-id,x-idempotency-key" \
    -D "$CORS_HEADERS" -o /dev/null -w '%{http_code}' \
    "https://${API_DOMAIN}/api/ready")"
[ "$CORS_CODE" = "204" ] || [ "$CORS_CODE" = "200" ] || fail "CORS 预检返回 HTTP ${CORS_CODE}"
grep -iq "^access-control-allow-origin:[[:space:]]*https://${WWW_DOMAIN}" "$CORS_HEADERS" || fail "CORS 未精确返回 Origin"
grep -iq '^access-control-allow-credentials:[[:space:]]*true' "$CORS_HEADERS" || fail "CORS 未允许 credentials"
grep -iq '^access-control-allow-headers:.*x-locale' "$CORS_HEADERS" || fail "CORS 未允许 X-Locale"
grep -iq '^access-control-allow-headers:.*x-request-id' "$CORS_HEADERS" || fail "CORS 未允许 X-Request-Id"
grep -iq '^access-control-allow-headers:.*x-idempotency-key' "$CORS_HEADERS" || fail "CORS 未允许 X-Idempotency-Key"

# httpoxy 拦截、隐藏文件拦截、任意 PHP 禁止、上传目录禁止执行 PHP + nosniff
HTTPOXY_CODE="$(api_curl -H 'Proxy: http://evil.invalid' -o /dev/null -w '%{http_code}' "https://${API_DOMAIN}/api/health")"
[ "$HTTPOXY_CODE" = "400" ] || fail "Proxy 头（httpoxy）未被拦截，实际 HTTP ${HTTPOXY_CODE}"

ENV_CODE="$(api_curl -o /dev/null -w '%{http_code}' "https://${API_DOMAIN}/.env")"
[ "$ENV_CODE" = "403" ] || fail "/.env 未被拒绝，实际 HTTP ${ENV_CODE}"

printf '<?php echo "LEAKED_PHP_EXEC"; ?>\n' > "$DEPLOY_DIR/backend/public/probe.php"
printf '<?php echo "LEAKED_UPLOAD_EXEC"; ?>\n' > "$DEPLOY_DIR/backend/public/uploads/probe.php"
printf '<?php echo "LEAKED_MEDIA_EXEC"; ?>\n' > "$DEPLOY_DIR/backend/public/media/probe.php"
printf 'static-ok\n' > "$DEPLOY_DIR/backend/public/uploads/ok.txt"
printf 'media-ok\n' > "$DEPLOY_DIR/backend/public/media/ok.txt"

PROBE_ROOT_CODE="$(api_curl -o "$TMP_ROOT/probe_root.out" -w '%{http_code}' "https://${API_DOMAIN}/probe.php")"
[ "$PROBE_ROOT_CODE" = "404" ] || fail "任意 /probe.php 未返回 404，实际 HTTP ${PROBE_ROOT_CODE}"
! grep -q "LEAKED_PHP_EXEC" "$TMP_ROOT/probe_root.out" || fail "/probe.php 被意外执行"

PROBE_UP_CODE="$(api_curl -o "$TMP_ROOT/probe_up.out" -w '%{http_code}' "https://${API_DOMAIN}/uploads/probe.php")"
[ "$PROBE_UP_CODE" = "403" ] || fail "/uploads/probe.php 未返回 403，实际 HTTP ${PROBE_UP_CODE}"
! grep -q "LEAKED_UPLOAD_EXEC" "$TMP_ROOT/probe_up.out" || fail "/uploads/probe.php 被意外执行"

PROBE_MEDIA_CODE="$(api_curl -o "$TMP_ROOT/probe_media.out" -w '%{http_code}' "https://${API_DOMAIN}/media/probe.php")"
[ "$PROBE_MEDIA_CODE" = "403" ] || fail "/media/probe.php 未返回 403，实际 HTTP ${PROBE_MEDIA_CODE}"
! grep -q "LEAKED_MEDIA_EXEC" "$TMP_ROOT/probe_media.out" || fail "/media/probe.php 被意外执行"

UP_STATIC_HEADERS="$TMP_ROOT/up_static.headers"
UP_STATIC_CODE="$(api_curl -D "$UP_STATIC_HEADERS" -o /dev/null -w '%{http_code}' "https://${API_DOMAIN}/uploads/ok.txt")"
[ "$UP_STATIC_CODE" = "200" ] || fail "/uploads/ok.txt 返回 HTTP ${UP_STATIC_CODE}"
grep -iq '^x-content-type-options:[[:space:]]*nosniff' "$UP_STATIC_HEADERS" || fail "/uploads/ 静态文件缺少 nosniff"

rm -f \
    "$DEPLOY_DIR/backend/public/probe.php" \
    "$DEPLOY_DIR/backend/public/uploads/probe.php" \
    "$DEPLOY_DIR/backend/public/media/probe.php" \
    "$DEPLOY_DIR/backend/public/uploads/ok.txt" \
    "$DEPLOY_DIR/backend/public/media/ok.txt"

# 官网经由真实 HTTPS 反代 + frontend-csp-www.conf 的 SEO 动态渲染
WWW_HEADERS="$TMP_ROOT/www.headers"
WWW_BODY="$TMP_ROOT/www.body"
WWW_CODE="$(www_curl -D "$WWW_HEADERS" -o "$WWW_BODY" -w '%{http_code}' "https://${WWW_DOMAIN}/about")"
[ "$WWW_CODE" = "200" ] || fail "官网 SEO 反代 /about 返回 HTTP ${WWW_CODE}"
grep -q 'rel="canonical"' "$WWW_BODY" || fail "官网 SEO 渲染结果缺少 canonical"
CSP_COUNT="$(grep -ic '^content-security-policy:' "$WWW_HEADERS" || true)"
[ "$CSP_COUNT" = "1" ] || fail "官网 /about Content-Security-Policy 响应头数量异常（预期 1，实际 ${CSP_COUNT}）"
! grep -iq "^content-security-policy:.*script-src 'self';" "$WWW_HEADERS" || fail "官网 /about 混入了后端 API 严格 CSP（script-src 'self';）"
HSTS_COUNT="$(grep -ic '^strict-transport-security:' "$WWW_HEADERS" || true)"
[ "$HSTS_COUNT" = "1" ] || fail "官网 /about Strict-Transport-Security 响应头数量异常（预期 1，实际 ${HSTS_COUNT}）"
XFO_WWW_COUNT="$(grep -ic '^x-frame-options:' "$WWW_HEADERS" || true)"
[ "$XFO_WWW_COUNT" = "1" ] || fail "官网 /about X-Frame-Options 响应头数量异常（预期 1，实际 ${XFO_WWW_COUNT}）"
grep -iq '^x-frame-options:[[:space:]]*SAMEORIGIN' "$WWW_HEADERS" || fail "官网缺少 X-Frame-Options 响应头"
grep -iq '^x-content-type-options:[[:space:]]*nosniff' "$WWW_HEADERS" || fail "官网缺少 X-Content-Type-Options 响应头"

if [ "$EDGE_REAL_BIN" = "1" ]; then
    log "10. 验收模板默认 127.0.0.1:8080 内部回环块 + 真实 Go turaidc-edge（vnc-relay / egress-gateway / ops-agent）端到端链路"
    ss -tln | grep -q '127\.0\.0\.1:8080' || fail "backend-api.conf.example 默认内部回环端口 127.0.0.1:8080 未监听"

    su -s /bin/bash "$WEB_USER" -c "set -a && . /etc/turaidc/edge.env && set +a && exec /usr/local/bin/turaidc-edge vnc-relay" >"$TMP_ROOT/vnc-relay.log" 2>&1 &
    VNC_PID=$!
    su -s /bin/bash "$WEB_USER" -c "set -a && . /etc/turaidc/edge.env && set +a && exec /usr/local/bin/turaidc-edge egress-gateway" >"$TMP_ROOT/egress-gateway.log" 2>&1 &
    EGRESS_PID=$!
    su -s /bin/bash "$WEB_USER" -c "set -a && . /etc/turaidc/edge.env && set +a && exec /usr/local/bin/turaidc-edge ops-agent" >"$TMP_ROOT/ops-agent.log" 2>&1 &
    OPS_AGENT_PID=$!
    for _ in $(seq 1 30); do
        if ss -tln | grep -q '127\.0\.0\.1:8100' && ss -tln | grep -q '127\.0\.0\.1:8101' && ss -tln | grep -q '127\.0\.0\.1:8110' && ss -tln | grep -q '127\.0\.0\.1:8120'; then
            break
        fi
        sleep 0.25
    done
    ss -tln | grep -q '127\.0\.0\.1:8100' || { cat "$TMP_ROOT/vnc-relay.log" >&2; fail "Go VNC Relay 未监听 127.0.0.1:8100"; }
    ss -tln | grep -q '127\.0\.0\.1:8101' || { cat "$TMP_ROOT/vnc-relay.log" >&2; fail "Go VNC Relay 指标/探活端口 127.0.0.1:8101 未监听"; }
    ss -tln | grep -q '127\.0\.0\.1:8110' || { cat "$TMP_ROOT/egress-gateway.log" >&2; fail "Go Egress Gateway 未监听 127.0.0.1:8110"; }
    ss -tln | grep -q '127\.0\.0\.1:8120' || { cat "$TMP_ROOT/ops-agent.log" >&2; fail "Go Ops Agent 指标/探活端口 127.0.0.1:8120 未监听"; }

    EDGE_HEALTHZ_BODY="$TMP_ROOT/edge_healthz.body"
    EDGE_HEALTHZ_CODE="$(curl -s -o "$EDGE_HEALTHZ_BODY" -w '%{http_code}' "http://127.0.0.1:8101/healthz")"
    [ "$EDGE_HEALTHZ_CODE" = "200" ] || { cat "$EDGE_HEALTHZ_BODY" >&2; cat "$TMP_ROOT/vnc-relay.log" >&2; fail "Go VNC Relay /healthz 返回 HTTP ${EDGE_HEALTHZ_CODE}"; }
    EGRESS_HEALTHZ_CODE="$(curl -s -o /dev/null -w '%{http_code}' "http://127.0.0.1:8110/healthz")"
    [ "$EGRESS_HEALTHZ_CODE" = "200" ] || { cat "$TMP_ROOT/egress-gateway.log" >&2; fail "Go Egress Gateway /healthz 返回 HTTP ${EGRESS_HEALTHZ_CODE}"; }
    OPS_HEALTHZ_CODE="$(curl -s -o /dev/null -w '%{http_code}' "http://127.0.0.1:8120/healthz")"
    [ "$OPS_HEALTHZ_CODE" = "200" ] || { cat "$TMP_ROOT/ops-agent.log" >&2; fail "Go Ops Agent /healthz 返回 HTTP ${OPS_HEALTHZ_CODE}"; }

    WS_NO_TOKEN_BODY="$TMP_ROOT/ws_no_token.body"
    WS_NO_TOKEN_CODE="$(api_curl --http1.1 \
        -H "Connection: Upgrade" \
        -H "Upgrade: websocket" \
        -H "Sec-WebSocket-Version: 13" \
        -H "Sec-WebSocket-Key: dGhlIHNhbXBsZSBub25jZQ==" \
        -o "$WS_NO_TOKEN_BODY" -w '%{http_code}' \
        "https://${API_DOMAIN}/ws/vnc")"
    [ "$WS_NO_TOKEN_CODE" = "400" ] || { cat "$WS_NO_TOKEN_BODY" >&2; cat "$TMP_ROOT/vnc-relay.log" >&2; fail "/ws/vnc 缺少 token 时应由 Go 中继返回 400，实际 HTTP ${WS_NO_TOKEN_CODE}"; }
    grep -qi "missing token" "$WS_NO_TOKEN_BODY" || { cat "$WS_NO_TOKEN_BODY" >&2; fail "/ws/vnc 响应体未命中 Go VNC Relay missing token 处理器"; }

    WS_INVALID_TOKEN_BODY="$TMP_ROOT/ws_invalid_token.body"
    WS_INVALID_TOKEN_CODE="$(api_curl --http1.1 \
        -H "Connection: Upgrade" \
        -H "Upgrade: websocket" \
        -H "Sec-WebSocket-Version: 13" \
        -H "Sec-WebSocket-Key: dGhlIHNhbXBsZSBub25jZQ==" \
        -H "Origin: https://${CONSOLE_DOMAIN}" \
        -o "$WS_INVALID_TOKEN_BODY" -w '%{http_code}' \
        "https://${API_DOMAIN}/ws/vnc?token=invalid-acceptance-token")"
    # 有效 HMAC + 环回路由打通 Laravel /api/internal/v1/vnc/consume 后，未知 token 必返回 410（token expired or not found），
    # 若 HMAC 验签或回环路由异常会返回 502，若被 Go 前置格式拦截会返回 400。
    [ "$WS_INVALID_TOKEN_CODE" = "410" ] || {
        cat "$WS_INVALID_TOKEN_BODY" >&2
        cat "$TMP_ROOT/vnc-relay.log" >&2
        fail "/ws/vnc 未知合法格式 token 应经由 Laravel 内部控制面返回 410，实际 HTTP ${WS_INVALID_TOKEN_CODE}"
    }
    grep -iq 'token expired or not found' "$WS_INVALID_TOKEN_BODY" || {
        cat "$WS_INVALID_TOKEN_BODY" >&2
        fail "/ws/vnc 无效 token 响应体未命中 Laravel 内部控制面 410 返回"
    }
    log "Go turaidc-edge 全三子系统（vnc-relay / egress-gateway / ops-agent）与 Redis 队列验收通过"
else
    log "10. 警告：未安装真实 turaidc-edge 二进制，回退启动已废弃的 PHP vnc:relay 验证 /ws/vnc 代理"
    su -s /bin/bash "$WEB_USER" -c "cd '$DEPLOY_DIR/backend' && exec /usr/bin/php artisan vnc:relay --host=127.0.0.1 --port=8100" >"$TMP_ROOT/vnc-relay.log" 2>&1 &
    VNC_PID=$!
    for _ in $(seq 1 30); do
        if ss -tln | grep -q '127\.0\.0\.1:8100'; then
            break
        fi
        sleep 0.25
    done
    ss -tln | grep -q '127\.0\.0\.1:8100' || { cat "$TMP_ROOT/vnc-relay.log" >&2; fail "VNC Relay 未监听 127.0.0.1:8100"; }

    WS_NO_TOKEN_BODY="$TMP_ROOT/ws_no_token.body"
    WS_NO_TOKEN_CODE="$(api_curl --http1.1 \
        -H "Connection: Upgrade" \
        -H "Upgrade: websocket" \
        -H "Sec-WebSocket-Version: 13" \
        -H "Sec-WebSocket-Key: dGhlIHNhbXBsZSBub25jZQ==" \
        -o "$WS_NO_TOKEN_BODY" -w '%{http_code}' \
        "https://${API_DOMAIN}/ws/vnc")"
    [ "$WS_NO_TOKEN_CODE" = "400" ] || fail "/ws/vnc 缺少 token 时应由中继返回 400，实际 HTTP ${WS_NO_TOKEN_CODE}"
    grep -q "缺少 token 或 WebSocket 握手头" "$WS_NO_TOKEN_BODY" || fail "/ws/vnc 响应体未命中 VNC Relay 真实处理器"

    WS_INVALID_TOKEN_BODY="$TMP_ROOT/ws_invalid_token.body"
    WS_INVALID_TOKEN_CODE="$(api_curl --http1.1 \
        -H "Connection: Upgrade" \
        -H "Upgrade: websocket" \
        -H "Sec-WebSocket-Version: 13" \
        -H "Sec-WebSocket-Key: dGhlIHNhbXBsZSBub25jZQ==" \
        -H "Origin: https://${CONSOLE_DOMAIN}" \
        -o "$WS_INVALID_TOKEN_BODY" -w '%{http_code}' \
        "https://${API_DOMAIN}/ws/vnc?token=invalid-acceptance-token")"
    [ "$WS_INVALID_TOKEN_CODE" = "502" ] || fail "/ws/vnc 无效 token 时应由中继拒绝并返回 502，实际 HTTP ${WS_INVALID_TOKEN_CODE}"
    grep -q "VNC 中转连接上游失败" "$WS_INVALID_TOKEN_BODY" || fail "/ws/vnc 无效 token 响应体未命中 VNC Relay 处理器"
fi

log "11. 验收真实 MySQL 备份（含引号与特殊字符密码 + 0700/0600 权限）及隔离库恢复一致性"
BACKUP_VERIFY_DIR="$(mktemp -d /tmp/turaidc-backup-verify.XXXXXX)"
chown "${WEB_USER}:${WEB_GROUP}" "$BACKUP_VERIFY_DIR"

su -s /bin/bash "$WEB_USER" -c "BACKUP_DIR='$BACKUP_VERIFY_DIR' bash '$DEPLOY_DIR/backend/scripts/backup_mysql.sh'"

test "$(stat -c '%a' "$BACKUP_VERIFY_DIR")" = "700" || fail "备份目录权限非 700"
BACKUP_GZ="$(find "$BACKUP_VERIFY_DIR" -maxdepth 1 -name "${DB_NAME}_*.sql.gz" -type f)"
[ -n "$BACKUP_GZ" ] && [ "$(printf '%s\n' "$BACKUP_GZ" | wc -l)" -eq 1 ] || fail "未生成唯一 .sql.gz 备份文件"
test "$(stat -c '%a' "$BACKUP_GZ")" = "600" || fail "备份文件权限非 600"
[ -z "$(find "$BACKUP_VERIFY_DIR" -maxdepth 1 -name '*.tmp')" ] || fail "备份目录残留临时文件"
gzip -t "$BACKUP_GZ" || fail "备份文件 gzip -t 校验失败"

MYSQL_PWD="$MYSQL_ROOT_PASSWORD" mysql -h"$MYSQL_HOST" -P"$MYSQL_PORT" -uroot \
    -e "CREATE DATABASE \`${RESTORE_DB_NAME}\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
gunzip -c "$BACKUP_GZ" | MYSQL_PWD="$MYSQL_ROOT_PASSWORD" mysql -h"$MYSQL_HOST" -P"$MYSQL_PORT" -uroot "$RESTORE_DB_NAME"

SRC_TABLES="$(MYSQL_PWD="$MYSQL_ROOT_PASSWORD" mysql -h"$MYSQL_HOST" -P"$MYSQL_PORT" -uroot -N -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='${DB_NAME}';")"
DST_TABLES="$(MYSQL_PWD="$MYSQL_ROOT_PASSWORD" mysql -h"$MYSQL_HOST" -P"$MYSQL_PORT" -uroot -N -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='${RESTORE_DB_NAME}';")"
[ "$SRC_TABLES" -gt 50 ] && [ "$SRC_TABLES" = "$DST_TABLES" ] || fail "恢复库表数量不一致：源=${SRC_TABLES}，恢复=${DST_TABLES}"

SRC_MIGRATIONS="$(MYSQL_PWD="$MYSQL_ROOT_PASSWORD" mysql -h"$MYSQL_HOST" -P"$MYSQL_PORT" -uroot -N -e "SELECT COUNT(*) FROM \`${DB_NAME}\`.migrations;")"
DST_MIGRATIONS="$(MYSQL_PWD="$MYSQL_ROOT_PASSWORD" mysql -h"$MYSQL_HOST" -P"$MYSQL_PORT" -uroot -N -e "SELECT COUNT(*) FROM \`${RESTORE_DB_NAME}\`.migrations;")"
[ "$SRC_MIGRATIONS" -gt 0 ] && [ "$SRC_MIGRATIONS" = "$DST_MIGRATIONS" ] || fail "恢复库 migrations 行数不一致：源=${SRC_MIGRATIONS}，恢复=${DST_MIGRATIONS}"

SRC_TICKS="$(MYSQL_PWD="$MYSQL_ROOT_PASSWORD" mysql -h"$MYSQL_HOST" -P"$MYSQL_PORT" -uroot -N -e "SELECT COUNT(*) FROM \`${DB_NAME}\`.schedule_ticks;")"
DST_TICKS="$(MYSQL_PWD="$MYSQL_ROOT_PASSWORD" mysql -h"$MYSQL_HOST" -P"$MYSQL_PORT" -uroot -N -e "SELECT COUNT(*) FROM \`${RESTORE_DB_NAME}\`.schedule_ticks;")"
[ "$SRC_TICKS" -ge 1 ] && [ "$SRC_TICKS" = "$DST_TICKS" ] || fail "恢复库 schedule_ticks 行数不一致：源=${SRC_TICKS}，恢复=${DST_TICKS}"

log "全部 ${DISTRO_LABEL} 原生部署集成验收项通过（表数=${DST_TABLES}，迁移数=${DST_MIGRATIONS}，心跳记录=${DST_TICKS}）"

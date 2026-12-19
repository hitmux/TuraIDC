#!/usr/bin/env bash
# ============================================================================
# TuraIDC Debian 13 原生部署集成验收脚本
#
# 目标：替代已移除的 Docker 镜像验收门禁，在干净 Debian 13（trixie）环境中按
# 裸机部署指南实际安装并启动 Nginx、PHP 8.4-FPM、Redis、调度、独立存活探针与
# VNC Relay，端到端验收：
#   1. PHP 8.4 运行环境自检（app:doctor）与权限隔离（www-data 非 root 运行、.env 0600）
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

VNC_PID=""
TMP_ROOT="$(mktemp -d)"
BACKUP_VERIFY_DIR=""

cleanup() {
    local status=$?
    if [ "$status" -ne 0 ]; then
        echo "=== [FAIL] 原生部署验收失败，输出诊断日志 ===" >&2
        tail -n 50 /var/log/nginx/error.log 2>/dev/null >&2 || true
        tail -n 50 /var/log/php8.4-fpm.log 2>/dev/null >&2 || true
        tail -n 50 "$DEPLOY_DIR/backend/storage/logs/"*.log 2>/dev/null >&2 || true
    fi
    if [ -n "$VNC_PID" ] && kill -0 "$VNC_PID" 2>/dev/null; then
        kill "$VNC_PID" 2>/dev/null || true
    fi
    rm -rf "$TMP_ROOT"
    if [ -n "$BACKUP_VERIFY_DIR" ] && [ -d "$BACKUP_VERIFY_DIR" ]; then
        rm -rf "$BACKUP_VERIFY_DIR"
    fi
}
trap cleanup EXIT

log() {
    echo "[ACCEPTANCE] $*"
}

fail() {
    echo "[FAIL] $*" >&2
    exit 1
}

if [ "$SKIP_APT_INSTALL" != "1" ]; then
    log "1. 安装 Debian 13 原生运行依赖（Nginx + PHP 8.4-FPM + Redis + MySQL Client + systemd + Node.js）"
    export DEBIAN_FRONTEND=noninteractive
    apt-get update -qq
    apt-get install -y -qq --no-install-recommends \
        ca-certificates curl jq openssl python3 procps iproute2 \
        nginx redis-server composer default-mysql-client systemd nodejs \
        php8.4-fpm php8.4-cli php8.4-mysql php8.4-gd php8.4-zip php8.4-intl \
        php8.4-bcmath php8.4-mbstring php8.4-curl php8.4-xml php8.4-redis
fi

log "2. 复制源码到标准原生目录 $DEPLOY_DIR"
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

# Debian 13 的 default-mysql-client 为 MariaDB 客户端（默认严格校验证书链），
# 面对 CI MySQL 8.0 自动签发的自签 TLS 证书需关闭服务端证书链校验但保留 TLS 通道。
if mysql --help 2>&1 | grep -q -- '--skip-ssl-verify-server-cert'; then
    mkdir -p /etc/mysql/conf.d
    cat > /etc/mysql/conf.d/99-ci-local.cnf <<'CNF'
[client]
skip-ssl-verify-server-cert
CNF
fi

log "4. 启动本机 Redis（带强密码）、初始化 MySQL 账号与 .env 并执行 app:doctor"
redis-server --daemonize yes --bind 127.0.0.1 --port 6379 --requirepass "$REDIS_PASS" --save ""
for _ in $(seq 1 20); do
    if REDISCLI_AUTH="$REDIS_PASS" redis-cli -h 127.0.0.1 -p 6379 ping | grep -q PONG; then
        break
    fi
    sleep 0.5
done
REDISCLI_AUTH="$REDIS_PASS" redis-cli -h 127.0.0.1 -p 6379 ping | grep -q PONG || fail "Redis 启动失败"

# 用 SQL 字符串与 dotenv 规则分别转义含特殊字符的数据库密码
DB_PASS_SQL="$(python3 -c 'import sys; s=sys.argv[1]; print(s.replace("\\", "\\\\").replace("\x27", "\\\x27"))' "$DB_PASS_RAW")"
DB_PASS_ENV_ESCAPED="$(python3 -c 'import sys; s=sys.argv[1]; print(s.replace("\\", "\\\\").replace("\"", "\\\"").replace("$", "\\$"))' "$DB_PASS_RAW")"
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
QUEUE_CONNECTION=database
REDIS_CLIENT=phpredis
REDIS_HOST=127.0.0.1
REDIS_PORT=6379
REDIS_PASSWORD="${REDIS_PASS}"
TURAIDC_EXTERNAL_LIVENESS_LOOP=true
EOF

chown www-data:www-data "$DEPLOY_DIR/backend/.env"
chmod 600 "$DEPLOY_DIR/backend/.env"
chown -R www-data:www-data \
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
su -s /bin/bash www-data -c "cd '$DEPLOY_DIR/backend' && /usr/bin/php artisan package:discover --ansi && /usr/bin/php artisan app:doctor"
su -s /bin/bash www-data -c "cd '$DEPLOY_DIR/backend' && /usr/bin/php artisan migrate --force"
su -s /bin/bash www-data -c "cd '$DEPLOY_DIR/backend' && /usr/bin/php artisan optimize:clear && /usr/bin/php artisan config:cache && /usr/bin/php artisan route:cache"

log "5. 启动 PHP 8.4-FPM 并校验权限隔离与 Unix socket"
mkdir -p /run/php
chown www-data:www-data /run/php
/usr/sbin/php-fpm8.4 -t
/usr/sbin/php-fpm8.4
for _ in $(seq 1 20); do
    [ -S /run/php/php8.4-fpm.sock ] && break
    sleep 0.25
done
[ -S /run/php/php8.4-fpm.sock ] || fail "PHP 8.4-FPM socket 未就绪"
test "$(stat -c '%U' /run/php/php8.4-fpm.sock)" = "www-data" || fail "PHP-FPM socket 属主非 www-data"
ps -eo user,comm | awk '$2 ~ /^php-fpm/ && $1 == "www-data" {found=1} END {exit !found}' || fail "未检测到 www-data 运行的 php-fpm worker"

log "6. 配置真实 Nginx 模板（backend-api.conf.example + frontend-csp-www.conf）与自签 TLS"
mkdir -p /etc/nginx/ssl /etc/nginx/snippets
openssl req -x509 -nodes -days 30 -newkey rsa:2048 \
    -keyout "/etc/nginx/ssl/${API_DOMAIN}.key" \
    -out "/etc/nginx/ssl/${API_DOMAIN}.pem" \
    -subj "/CN=${API_DOMAIN}" >/dev/null 2>&1
openssl req -x509 -nodes -days 30 -newkey rsa:2048 \
    -keyout "/etc/nginx/ssl/${WWW_DOMAIN}.key" \
    -out "/etc/nginx/ssl/${WWW_DOMAIN}.pem" \
    -subj "/CN=${WWW_DOMAIN}" >/dev/null 2>&1

sed \
    -e "s/api\.example\.com/${API_DOMAIN}/g" \
    "$DEPLOY_DIR/deploy/nginx/backend-api.conf.example" \
    > /etc/nginx/sites-available/turaidc-api.conf

cp "$DEPLOY_DIR/deploy/nginx/frontend-csp-www.conf" /etc/nginx/snippets/turaidc-www-csp.conf
[ -s /etc/nginx/snippets/turaidc-www-csp.conf ] || fail "官网 CSP 响应头片段为空"

cat > /etc/nginx/sites-available/turaidc-www.conf <<EOF
server {
    listen 443 ssl;
    http2 on;
    server_name ${WWW_DOMAIN};

    ssl_certificate     /etc/nginx/ssl/${WWW_DOMAIN}.pem;
    ssl_certificate_key /etc/nginx/ssl/${WWW_DOMAIN}.key;

    root ${DEPLOY_DIR}/frontend-user-v3-www/dist;
    index index.html;

    include /etc/nginx/snippets/turaidc-www-csp.conf;

    location = /about {
        proxy_pass https://127.0.0.1:443/seo/www\$request_uri;
        proxy_ssl_server_name on;
        proxy_ssl_name ${API_DOMAIN};
        proxy_ssl_verify off;
        proxy_set_header Host ${API_DOMAIN};
        proxy_set_header X-Real-IP \$remote_addr;
        proxy_set_header X-Forwarded-For \$remote_addr;
        proxy_set_header X-Forwarded-Proto https;
        proxy_hide_header X-Frame-Options;
        proxy_hide_header X-Content-Type-Options;
    }

    location ~ ^/(robots\.txt|sitemap\.xml)$ {
        proxy_pass https://127.0.0.1:443;
        proxy_ssl_server_name on;
        proxy_ssl_name ${API_DOMAIN};
        proxy_ssl_verify off;
        proxy_set_header Host ${API_DOMAIN};
        proxy_set_header X-Real-IP \$remote_addr;
        proxy_set_header X-Forwarded-For \$remote_addr;
        proxy_set_header X-Forwarded-Proto https;
    }

    location / {
        try_files \$uri \$uri/ /index.html;
    }
}
EOF

rm -f /etc/nginx/sites-enabled/default
ln -sf /etc/nginx/sites-available/turaidc-api.conf /etc/nginx/sites-enabled/turaidc-api.conf
ln -sf /etc/nginx/sites-available/turaidc-www.conf /etc/nginx/sites-enabled/turaidc-www.conf

nginx -t
nginx
ps -eo user,comm | awk '$2 == "nginx" && $1 == "www-data" {found=1} END {exit !found}' || fail "未检测到 www-data 运行的 nginx worker"

log "7. 校验生产安全预检（.env + 真实 Nginx PHP-FPM socket）与 systemd 单元"
test "$(stat -c '%a' "$DEPLOY_DIR/backend/.env")" = "600" || fail ".env 权限非 600"
test "$(stat -c '%U' "$DEPLOY_DIR/backend/.env")" = "www-data" || fail ".env 属主非 www-data"

node "$DEPLOY_DIR/backend/scripts/production_preflight.mjs" \
    --env "$DEPLOY_DIR/backend/.env" \
    --nginx-conf /etc/nginx/sites-enabled/turaidc-api.conf

cp "$DEPLOY_DIR/deploy/systemd/"*.service "$DEPLOY_DIR/deploy/systemd/"*.timer /etc/systemd/system/
systemd-analyze verify \
    /etc/systemd/system/turaidc-scheduler-liveness.service \
    /etc/systemd/system/turaidc-scheduler-liveness.timer \
    /etc/systemd/system/turaidc-vnc-relay.service \
    /etc/systemd/system/turaidc-queue-worker@default.service

log "8. 校验独立调度存活探针（停滞告警 -> schedule:run -> 探针通过）"
if su -s /bin/bash www-data -c "cd '$DEPLOY_DIR/backend' && /usr/bin/php artisan scheduler:liveness --max-age=180"; then
    fail "无心跳记录时 scheduler:liveness 应当返回非零退出码"
fi
su -s /bin/bash www-data -c "cd '$DEPLOY_DIR/backend' && /usr/bin/php artisan schedule:run"
su -s /bin/bash www-data -c "cd '$DEPLOY_DIR/backend' && /usr/bin/php artisan scheduler:liveness --max-age=180"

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
grep -iq '^x-frame-options:[[:space:]]*SAMEORIGIN' "$HEALTH_HEADERS" || fail "API 缺少 X-Frame-Options: SAMEORIGIN"
grep -iq '^referrer-policy:[[:space:]]*strict-origin-when-cross-origin' "$HEALTH_HEADERS" || fail "API 缺少 Referrer-Policy"

READY_BODY="$TMP_ROOT/ready.body"
READY_CODE="$(api_curl -o "$READY_BODY" -w '%{http_code}' "https://${API_DOMAIN}/api/ready")"
[ "$READY_CODE" = "200" ] || { cat "$READY_BODY" >&2; fail "/api/ready 返回 HTTP ${READY_CODE}"; }
jq -e '.code == 0 and .data.status == "ready" and .data.checks.database == true and .data.checks.cache == true and .data.checks.storage == true and .data.checks.scheduler == true' "$READY_BODY" >/dev/null || {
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
grep -iq '^content-security-policy:' "$WWW_HEADERS" || fail "官网缺少 Content-Security-Policy 响应头"
grep -iq '^x-frame-options:[[:space:]]*SAMEORIGIN' "$WWW_HEADERS" || fail "官网缺少 X-Frame-Options 响应头"
grep -iq '^x-content-type-options:[[:space:]]*nosniff' "$WWW_HEADERS" || fail "官网缺少 X-Content-Type-Options 响应头"

log "10. 启动 VNC Relay（www-data）并验收经由 Nginx /ws/vnc 的 WebSocket 代理与 Origin 鉴权"
su -s /bin/bash www-data -c "cd '$DEPLOY_DIR/backend' && exec /usr/bin/php artisan vnc:relay --host=127.0.0.1 --port=8100" >"$TMP_ROOT/vnc-relay.log" 2>&1 &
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

log "11. 验收真实 MySQL 备份（含引号与特殊字符密码 + 0700/0600 权限）及隔离库恢复一致性"
BACKUP_VERIFY_DIR="$(mktemp -d /tmp/turaidc-backup-verify.XXXXXX)"
chown www-data:www-data "$BACKUP_VERIFY_DIR"

su -s /bin/bash www-data -c "BACKUP_DIR='$BACKUP_VERIFY_DIR' bash '$DEPLOY_DIR/backend/scripts/backup_mysql.sh'"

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

log "全部 Debian 13 原生部署集成验收项通过（表数=${DST_TABLES}，迁移数=${DST_MIGRATIONS}，心跳记录=${DST_TICKS}）"

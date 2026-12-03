#!/usr/bin/env bash
# ============================================================================
# TuraIDC 后端容器入口：
#   1. 由容器环境变量生成 backend/.env（单一配置源 = deploy/docker/.env）
#   2. 等待 MySQL 就绪；非生产空库首次安装生成的 APP_KEY 写入持久化卷
#   3. 空库 -> install_db.py 全量初始化（含默认管理员）；有数据 -> migrate --force
#   4. 建目录、修权限、生成生产缓存（optimize，失败回退 config:cache）
#   5. 交给非 root Supervisor 拉起 php-fpm / nginx / scheduler / vnc:relay / queue workers
# ============================================================================
set -euo pipefail
umask 077

log() { echo "[entrypoint] $*"; }

BACKEND_DIR=/var/www/backend

# APP_KEY 用于解密数据库中的敏感字段，生产容器绝不能在缺失时随机生成。
# APP_ENV 留空时 Laravel 默认按 production 运行，按生产规则拒绝启动。
APP_ENV_VAL="$(printenv APP_ENV || true)"
APP_ENV_VAL="${APP_ENV_VAL:-production}"
APP_KEY_VAL="$(printenv APP_KEY || true)"
if [ "$APP_ENV_VAL" = "production" ] && [ -z "$APP_KEY_VAL" ]; then
  log "错误：生产环境缺少 APP_KEY；请先从仍在运行的旧容器 backend/.env 恢复原 APP_KEY 到 deploy/docker/.env，再升级。已有数据严禁重生成密钥。"
  exit 1
fi

# 非生产空库允许首次生成，但必须写入 app-storage 卷；代码目录是 tmpfs，
# 不能把密钥只写进 /var/www/backend/.env，否则容器重建后会生成新钥匙。
APP_KEY_FILE="$BACKEND_DIR/storage/app/app.key"
mkdir -p "$(dirname "$APP_KEY_FILE")"
if [[ -L "$APP_KEY_FILE" ]] || [[ -e "$APP_KEY_FILE" && ! -f "$APP_KEY_FILE" ]] || [[ "$(realpath -e "$(dirname "$APP_KEY_FILE")")" != "$(dirname "$APP_KEY_FILE")" ]]; then
  log '错误：持久化密钥路径必须是可信真实目录中的普通文件。'
  exit 1
fi
if [[ -f "$APP_KEY_FILE" ]]; then
  chmod 600 "$APP_KEY_FILE"
fi
if [ "$APP_ENV_VAL" != "production" ] && [ -z "$APP_KEY_VAL" ] && [ -s "$APP_KEY_FILE" ]; then
  # 旧版持久化文件按 APP_KEY=base64:... 写入；读取时兼容该前缀。
  APP_KEY_VAL="$(head -n 1 "$APP_KEY_FILE")"
  APP_KEY_VAL="${APP_KEY_VAL#APP_KEY=}"
fi

if [ "$APP_ENV_VAL" = "production" ]; then
  case "$APP_KEY_VAL" in
    base64:*)
      if ! APP_KEY_BYTES="$(printf '%s' "${APP_KEY_VAL#base64:}" | base64 -d 2>/dev/null | wc -c | tr -d ' ')"; then
        log "错误：生产 APP_KEY 不是合法的 base64 数据，请检查 deploy/docker/.env。"
        exit 1
      fi
      ;;
    *)
      APP_KEY_BYTES="${#APP_KEY_VAL}"
      ;;
  esac
  if [ "${APP_KEY_BYTES:-0}" -lt 32 ]; then
    log "错误：生产 APP_KEY 解码后必须至少包含 32 字节随机密钥；拒绝启动。"
    exit 1
  fi
fi

# ---------------------------------------------------------------------------
# 0. 拷贝代码到可写层（Docker Desktop Windows overlayfs workaround）
#    镜像层文件在 /opt/backend-src，php-fpm 读镜像层会 EPERM，
#    拷贝到 /var/www/backend（可写层）后 fpm 正常读取。
#    仅首次启动拷贝；容器 restart 时可写层已有代码，跳过。
# ---------------------------------------------------------------------------
if [ ! -f "$BACKEND_DIR/artisan" ]; then
  log "拷贝代码到 /var/www/backend（tmpfs）..."
  mkdir -p "$BACKEND_DIR"
  cp -a /opt/backend-src/. "$BACKEND_DIR/"
  chown -R www-data:www-data "$BACKEND_DIR"
fi

# 清理宝塔残留的 public/.user.ini：容器统一使用 php.ini 中的应用路径边界，
# 避免发布目录中的旧配置覆盖全局安全边界。
rm -f "$BACKEND_DIR/public/.user.ini"

cd "$BACKEND_DIR"

# ---------------------------------------------------------------------------
# 1. 生成 backend/.env
# 只写入关键键；未列出的键走 Laravel 默认值，避免"写空覆盖默认"的陷阱。
# 值统一用双引号包裹；密码不要包含双引号/反斜杠。
# ---------------------------------------------------------------------------
log "生成 backend/.env"

# 安全检查：拒绝使用未修改的示例密码，防止生产环境裸奔
INSTALL_ADMIN_PASSWORD_VAL="$(printenv INSTALL_ADMIN_PASSWORD || true)"
DB_PASSWORD_VAL="$(printenv DB_PASSWORD || true)"
DB_ROOT_PASSWORD_VAL="$(printenv DB_ROOT_PASSWORD || true)"
for chk_var in "INSTALL_ADMIN_PASSWORD:$INSTALL_ADMIN_PASSWORD_VAL" \
               "DB_PASSWORD:$DB_PASSWORD_VAL" \
               "DB_ROOT_PASSWORD:$DB_ROOT_PASSWORD_VAL"; do
  chk_name="${chk_var%%:*}"
  chk_val="${chk_var#*:}"
  case "$chk_val" in
    ""|PLEASE_CHANGE*)
      log "错误：$chk_name 未设置或仍为示例值。请编辑 deploy/docker/.env 设置强密码后重试。"
      exit 1
      ;;
  esac
done
unset INSTALL_ADMIN_PASSWORD_VAL DB_PASSWORD_VAL DB_ROOT_PASSWORD_VAL

if [[ -L .env ]] || [[ -L "$APP_KEY_FILE" ]] || [[ "$(realpath -e "$(dirname "$APP_KEY_FILE")")" != "$(dirname "$APP_KEY_FILE")" ]]; then
  log '错误：配置路径不允许包含符号链接。'
  exit 1
fi
ENV_TMP_FILE="$(mktemp "$BACKEND_DIR/.env.XXXXXXXX")"
KEY_TMP_FILE=''
trap 'rm -f -- "$ENV_TMP_FILE"; if [[ -n "$KEY_TMP_FILE" ]]; then rm -f -- "$KEY_TMP_FILE"; fi' EXIT
# 空值兜底：这些键若容器环境未提供，显式给默认值，避免"写空覆盖 Laravel 默认"。
# 下面的 for 循环对未设置的键会写出 KEY=""，而 phpdotenv 把"存在但为空"视为有值，
# env('KEY', '默认值') 因此返回空串而非默认值——即写空会静默覆盖掉 Laravel 的默认。
# （REDIS_CLIENT 为空会导致 RedisManager 拿不到 phpredis connector，MAIL_MAILER 为空会破坏邮件默认驱动）
export REDIS_CLIENT="${REDIS_CLIENT:-phpredis}"
export MAIL_MAILER="${MAIL_MAILER:-log}"
# 默认采用 Redis 驱动队列与会话，配合 Supervisor 常驻 queue:work 消费。
export QUEUE_CONNECTION="${QUEUE_CONNECTION:-redis}"
export CACHE_STORE="${CACHE_STORE:-redis}"
export SESSION_DRIVER="${SESSION_DRIVER:-redis}"
export DB_QUEUE_RETRY_AFTER="${DB_QUEUE_RETRY_AFTER:-3900}"
export REDIS_QUEUE_RETRY_AFTER="${REDIS_QUEUE_RETRY_AFTER:-3900}"
export TURAIDC_EXTERNAL_QUEUE_WORKER="${TURAIDC_EXTERNAL_QUEUE_WORKER:-true}"
# 队列隔离配置：provision 独立于 business，automation 按轻重拆分为 fast/heavy。
export TURAIDC_PROVISION_QUEUES="${TURAIDC_PROVISION_QUEUES:-provision}"
export TURAIDC_BUSINESS_QUEUES="${TURAIDC_BUSINESS_QUEUES:-referral,notification,coupon,default}"
export TURAIDC_SCHEDULE_FAST_QUEUE="${TURAIDC_SCHEDULE_FAST_QUEUE:-automation-fast}"
export TURAIDC_SCHEDULE_HEAVY_QUEUE="${TURAIDC_SCHEDULE_HEAVY_QUEUE:-automation-heavy}"
export TURAIDC_SCHEDULE_QUEUE="${TURAIDC_SCHEDULE_QUEUE:-automation}"
# .env 双引号值转义：转义 \、"、$，避免密码或 URL 含特殊字符时截断配置或被 phpdotenv 误展开变量。
escape_env_value() {
  local raw="$1"
  raw="${raw//\\/\\\\}"
  raw="${raw//\"/\\\"}"
  raw="${raw//\$/\\\$}"
  printf '%s' "$raw"
}

# APP_KEY 不走引号模板：Laravel 读取 base64:... 时必须保留原值，单独写裸值。
for var in \
  APP_NAME APP_ENV APP_DEBUG LOG_FINGERPRINT_KEY LOG_FINGERPRINT_KEY_ID \
  APP_URL FRONTEND_URL CLIENT_CONSOLE_URL ADMIN_URL CLIENT_SESSION_COOKIE_DOMAIN \
  SESSION_SECURE_COOKIE INSTALL_ADMIN_PASSWORD \
  DB_DATABASE DB_USERNAME DB_PASSWORD \
  REDIS_PASSWORD \
  CACHE_STORE QUEUE_CONNECTION SESSION_DRIVER REDIS_CLIENT DB_QUEUE_RETRY_AFTER REDIS_QUEUE_RETRY_AFTER \
  TURAIDC_EXTERNAL_QUEUE_WORKER TURAIDC_PROVISION_QUEUES TURAIDC_BUSINESS_QUEUES \
  TURAIDC_SCHEDULE_FAST_QUEUE TURAIDC_SCHEDULE_HEAVY_QUEUE TURAIDC_SCHEDULE_QUEUE \
  SENTRY_LARAVEL_DSN MAIL_MAILER MAIL_FROM_ADDRESS; do
  val="$(printenv "$var" || true)"
  printf '%s="%s"\n' "$var" "$(escape_env_value "$val")" >> "$ENV_TMP_FILE"
done

# APP_KEY 裸值写入（不用引号）
printf 'APP_KEY=%s\n' "$APP_KEY_VAL" >> "$ENV_TMP_FILE"

# 数据库与 Redis 指向：优先保留编排注入的值（远程模式为远程地址与端口），
# 未提供时回落到 compose 网络服务名与默认端口（本地容器模式）。
# 注意：install_db.py 直接解析本文件生成的 .env，写死会导致远程模式失效。
export DB_HOST="${DB_HOST:-mysql}"
export DB_PORT="${DB_PORT:-3306}"
export REDIS_HOST="${REDIS_HOST:-redis}"
export REDIS_PORT="${REDIS_PORT:-6379}"

# 端口合法性校验：必须为 1..65535 的十进制数。
# 无效 DB_PORT 若放行，会让第 2 节的 mysqladmin 重试循环永远失败（无限重试）；
# 无效 REDIS_PORT 则要到运行期才报连接错误。此处写入 .env 前统一拦截。
validate_port() {
  local name="$1" value="$2"
  if ! [[ "$value" =~ ^[0-9]{1,5}$ ]] || ((10#$value < 1 || 10#$value > 65535)); then
    log "错误：$name 必须为 1..65535 的十进制端口，当前值：'$value'。请检查 deploy/docker/.env。"
    exit 1
  fi
}
validate_port DB_PORT "$DB_PORT"
validate_port REDIS_PORT "$REDIS_PORT"

printf '%s\n' \
  'DB_CONNECTION="mysql"' \
  "DB_HOST=\"$(escape_env_value "$DB_HOST")\"" \
  "DB_PORT=\"$(escape_env_value "$DB_PORT")\"" \
  "REDIS_HOST=\"$(escape_env_value "$REDIS_HOST")\"" \
  "REDIS_PORT=\"$(escape_env_value "$REDIS_PORT")\"" \
  'DB_TIMEZONE="+08:00"' \
  >> "$ENV_TMP_FILE"

chmod 600 "$ENV_TMP_FILE"
chown www-data:www-data "$ENV_TMP_FILE"
mv -T -- "$ENV_TMP_FILE" .env

# ---------------------------------------------------------------------------
# 2. 等待 MySQL 就绪
# ---------------------------------------------------------------------------
log "等待 MySQL 就绪..."
# 直接读取容器环境变量原文，避免对已转义的 .env 再做 cut 导致含引号/反斜杠/$ 的密码被截断。
DB_USERNAME="$(printenv DB_USERNAME || true)"
DB_PASSWORD="$(printenv DB_PASSWORD || true)"
DB_DATABASE="$(printenv DB_DATABASE || true)"

# 校验数据库名合法性，防止后续拼入 SQL 查询时发生注入。
if ! [[ "$DB_DATABASE" =~ ^[a-zA-Z0-9_]+$ ]]; then
  log "错误：DB_DATABASE 必须仅包含字母、数字和下划线（^[a-zA-Z0-9_]+$）。请检查 deploy/docker/.env。"
  exit 1
fi

# 密码为空时不要传 -p（否则 mysql 客户端会交互式等待输入导致卡死）
DB_AUTH=()
[ -n "$DB_PASSWORD" ] && DB_AUTH=(-p"$DB_PASSWORD")

until mysqladmin ping -h"$DB_HOST" -P"$DB_PORT" -u"$DB_USERNAME" "${DB_AUTH[@]}" --silent; do
  sleep 3
done
log "MySQL 已就绪"

# ---------------------------------------------------------------------------
# 3. APP_KEY
# ---------------------------------------------------------------------------
# 生产环境已在写入 .env 前拒绝缺失 APP_KEY。非生产环境只允许空库首次安装
# 生成一次并写入持久化卷；已有数据仍缺失密钥时直接退出，禁止重建容器随机换钥。
if ! TABLE_COUNT="$(mysql -h"$DB_HOST" -P"$DB_PORT" -u"$DB_USERNAME" "${DB_AUTH[@]}" -N -s \
  -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='$DB_DATABASE';" 2>/dev/null)"; then
  log "错误：无法确认数据库表数量，为避免误判安装态，拒绝启动。"
  exit 1
fi

if [ -z "$(grep '^APP_KEY=' .env | cut -d'=' -f2-)" ]; then
  if [ "${TABLE_COUNT:-0}" != "0" ]; then
    log "错误：已有数据但 APP_KEY 缺失，拒绝随机生成新密钥；请恢复与数据库同批次的 APP_KEY。"
    exit 1
  fi

  log "非生产空库安装态 APP_KEY 为空，生成并持久化一次..."
  APP_KEY_VAL="base64:$(openssl rand -base64 32 | tr -d '\n')"
  KEY_TMP_FILE="$(mktemp "$(dirname "$APP_KEY_FILE")/.app.key.XXXXXXXX")"
  printf 'APP_KEY=%s\n' "$APP_KEY_VAL" > "$KEY_TMP_FILE"
  chmod 600 "$KEY_TMP_FILE"
  chown www-data:www-data "$KEY_TMP_FILE"
  # 不覆盖任何并发创建的持久化密钥。
  ln -T -- "$KEY_TMP_FILE" "$APP_KEY_FILE"
  rm -f -- "$KEY_TMP_FILE"
  KEY_TMP_FILE=''
  sed -i "s|^APP_KEY=.*$|APP_KEY=$APP_KEY_VAL|" .env
  chmod 600 .env
fi

# 容器可能显式传入空 APP_KEY；子进程环境优先于 .env，必须同步已恢复/生成的实际值。
export APP_KEY="$APP_KEY_VAL"

# ---------------------------------------------------------------------------
# 4. 建目录、权限、storage 软链
# ---------------------------------------------------------------------------
mkdir -p \
  storage/logs \
  storage/framework/cache/data \
  storage/framework/sessions \
  storage/framework/views \
  storage/framework/testing \
  storage/app/public \
  storage/app/backups \
  public/uploads \
  bootstrap/cache

log "建立 public/storage 软链"
php artisan storage:link >/dev/null 2>&1 || true

chown -R www-data:www-data storage bootstrap/cache public/uploads

# ---------------------------------------------------------------------------
# 5. 数据库初始化
#   空库  -> install_db.py（导入 baseline + 增量迁移 + 默认管理员）
#   有数据 -> 只做增量迁移（与现网宝塔口径一致）
# ---------------------------------------------------------------------------
if [ "${TABLE_COUNT:-0}" = "0" ]; then
  log "空库，执行 install_db.py 全量初始化（首次运行会创建默认管理员 cerbo）..."
  INSTALL_ADMIN_PASSWORD="$(printenv INSTALL_ADMIN_PASSWORD || true)" \
    python3 scripts/install_db.py
else
  log "检测到已有数据（${TABLE_COUNT} 张表），执行增量迁移..."
  php artisan migrate --force
fi

chown -R www-data:www-data storage bootstrap/cache

# ---------------------------------------------------------------------------
# 6. 非 root 调度
#
# 容器不再启动需要 root 权限的系统 cron。调度循环由 Supervisor 以
# www-data 身份运行，和 PHP-FPM、Nginx、VNC relay 及队列 worker 保持同一运行用户。
# ---------------------------------------------------------------------------
# ---------------------------------------------------------------------------
# 7. 生产缓存（优先 optimize，失败时回退 config:cache 避免阻断启动）
# ---------------------------------------------------------------------------
log "生成生产缓存（optimize）"
if ! /usr/sbin/gosu www-data /usr/local/bin/php artisan optimize; then
  log "警告：artisan optimize 失败，回退为 config:cache"
  /usr/sbin/gosu www-data /usr/local/bin/php artisan config:cache
fi

# ---------------------------------------------------------------------------
# 8. 交给 Supervisor
# ---------------------------------------------------------------------------
# external_worker=false 时，queue:drain 是唯一消费者；移除常驻 queue:work
# 程序，避免 Supervisor 与 drain 同时消费同一队列。true 时保留四组常驻 worker。
external_worker_normalized="${TURAIDC_EXTERNAL_QUEUE_WORKER,,}"
case "$external_worker_normalized" in
  true|1|yes|on)
    ;;
  *)
    sed -i '/^\[program:queue-provision\]/,$d' /etc/supervisor/conf.d/turaidc.conf
    ;;
esac
# Docker 的匿名日志管道可能归 root 所有，Supervisor 降权后仍需要重新打开它们。
for fd in 1 2; do
  fd_path="/proc/$$/fd/$fd"
  if [[ "$(readlink -- "$fd_path")" == pipe:\[*\] ]] && ! /usr/sbin/gosu www-data test -w "/proc/self/fd/$fd"; then
    chown --dereference www-data:www-data "$fd_path"
  fi
done
log "启动非 root Supervisor（php-fpm / nginx / scheduler / vnc:relay / queue workers）"
exec /usr/sbin/gosu www-data /usr/bin/supervisord -n -c /etc/supervisor/supervisord-rootless.conf
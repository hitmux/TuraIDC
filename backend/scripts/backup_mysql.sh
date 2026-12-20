#!/usr/bin/env bash
# ============================================================
# MySQL 数据库定时备份脚本
# 建议配合宝塔计划任务或宿主机 cron 每日凌晨执行
# 用法：bash backup_mysql.sh
# ============================================================

set -euo pipefail
umask 077

# ---------- 配置区 ----------
# 从 .env 读取数据库配置
SCRIPT_DIR="$(cd "$(dirname "$0")" && pwd)"
PROJECT_ROOT="$(cd "$SCRIPT_DIR/.." && pwd)"
ENV_FILE="${ENV_FILE:-$PROJECT_ROOT/.env}"
MYSQLDUMP_BIN="${MYSQLDUMP_BIN:-mysqldump}"

# 备份保留天数
RETENTION_DAYS=${BACKUP_RETENTION_DAYS:-14}

# 备份目录
BACKUP_DIR="${BACKUP_DIR:-$PROJECT_ROOT/storage/backups/mysql}"

# 日期标记
DATE_TAG=$(date +%Y%m%d_%H%M%S)
# ---------- 配置区结束 ----------

DEFAULTS_FILE=""
TMP_BACKUP_FILE=""

cleanup() {
    if [ -n "$DEFAULTS_FILE" ] && [ -e "$DEFAULTS_FILE" ]; then
        rm -f "$DEFAULTS_FILE"
    fi
    if [ -n "$TMP_BACKUP_FILE" ] && [ -e "$TMP_BACKUP_FILE" ]; then
        rm -f "$TMP_BACKUP_FILE"
    fi
}
trap cleanup EXIT INT TERM

resolve_php_bin() {
    local candidate
    for candidate in "${PHP_BIN:-}" "$(command -v php 2>/dev/null || true)" /usr/bin/php /usr/local/bin/php; do
        if [ -n "$candidate" ] && [ -x "$candidate" ] && "$candidate" -r 'exit(0);' >/dev/null 2>&1; then
            printf '%s' "$candidate"
            return 0
        fi
    done
    return 1
}

escape_cnf_value() {
    local val="$1"
    if [[ "$val" == *$'\n'* || "$val" == *$'\r'* ]]; then
        echo "[ERROR] 数据库配置包含非法换行控制字符，拒绝写入临时凭据文件" >&2
        exit 1
    fi
    val="${val//\\/\\\\}"
    val="${val//\"/\\\"}"
    printf '%s' "$val"
}

validate_positive_int() {
    local name="$1"
    local val="$2"
    if [[ ! "$val" =~ ^[1-9][0-9]*$ ]]; then
        echo "[ERROR] ${name} 必须是正整数，当前为: ${val}" >&2
        exit 1
    fi
}

if [ ! -f "$ENV_FILE" ]; then
    echo "[ERROR] .env 文件不存在: $ENV_FILE" >&2
    exit 1
fi

PHP_CLI="$(resolve_php_bin || true)"
if [ -z "$PHP_CLI" ]; then
    echo "[ERROR] 未找到可用的 PHP CLI，无法按标准 dotenv 规则解析 $ENV_FILE" >&2
    exit 1
fi

# 使用标准 dotenv 解析（优先复用 Laravel 已安装的 vlucas/phpdotenv），
# 按 NUL 分隔传回 Bash，完整保留密码中的单引号、双引号、反斜杠、$、# 和空格。
ENV_FIELDS=()
while IFS= read -r -d '' field; do
    ENV_FIELDS+=("$field")
done < <(
    "$PHP_CLI" -r '
        $envFile = $argv[1];
        $autoload = $argv[2];
        $raw = @file_get_contents($envFile);
        if ($raw === false) {
            fwrite(STDERR, "[ERROR] 无法读取 .env 文件: {$envFile}\n");
            exit(1);
        }
        if (is_file($autoload)) {
            require_once $autoload;
            $values = Dotenv\Dotenv::parse($raw);
        } else {
            $values = [];
            foreach (preg_split("/\r\n|\n|\r/", $raw) ?: [] as $line) {
                $trimmed = trim($line);
                if ($trimmed === "" || str_starts_with($trimmed, "#")) {
                    continue;
                }
                if (str_starts_with($trimmed, "export ")) {
                    $trimmed = ltrim(substr($trimmed, 7));
                }
                $pos = strpos($trimmed, "=");
                if ($pos === false || $pos === 0) {
                    continue;
                }
                $key = trim(substr($trimmed, 0, $pos));
                if (! preg_match("/^[A-Za-z_][A-Za-z0-9_]*$/", $key)) {
                    continue;
                }
                $val = ltrim(substr($trimmed, $pos + 1));
                if ($val !== "" && $val[0] === "\"") {
                    $out = "";
                    $len = strlen($val);
                    for ($i = 1; $i < $len; $i++) {
                        if ($val[$i] === "\\" && $i + 1 < $len) {
                            $next = $val[++$i];
                            $out .= match ($next) {
                                "n" => "\n",
                                "r" => "\r",
                                "t" => "\t",
                                default => $next,
                            };
                        } elseif ($val[$i] === "\"") {
                            break;
                        } else {
                            $out .= $val[$i];
                        }
                    }
                    $values[$key] = $out;
                } elseif ($val !== "" && $val[0] === "\x27") {
                    $end = strpos($val, "\x27", 1);
                    $values[$key] = $end === false ? substr($val, 1) : substr($val, 1, $end - 1);
                } else {
                    $val = preg_replace("/\s+#.*$/", "", $val) ?? $val;
                    $values[$key] = rtrim($val);
                }
            }
        }
        foreach (["DB_HOST", "DB_PORT", "DB_DATABASE", "DB_USERNAME", "DB_PASSWORD", "DB_SOCKET", "MYSQL_ATTR_SSL_CA", "MYSQL_SSL_VERIFY_SERVER_CERT"] as $key) {
            echo (string) ($values[$key] ?? ""), "\0";
        }
    ' -- "$ENV_FILE" "$PROJECT_ROOT/vendor/autoload.php"
)

if [ "${#ENV_FIELDS[@]}" -ne 8 ]; then
    echo "[ERROR] 解析 .env 失败: $ENV_FILE" >&2
    exit 1
fi

DB_HOST="${ENV_FIELDS[0]}"
DB_PORT="${ENV_FIELDS[1]}"
DB_DATABASE="${ENV_FIELDS[2]}"
DB_USERNAME="${ENV_FIELDS[3]}"
DB_PASSWORD="${ENV_FIELDS[4]}"
DB_SOCKET="${ENV_FIELDS[5]}"
MYSQL_SSL_CA="${ENV_FIELDS[6]}"
MYSQL_SSL_VERIFY_SERVER_CERT="${ENV_FIELDS[7]:-true}"

# 校验必要参数
if [ -z "$DB_DATABASE" ] || [ -z "$DB_USERNAME" ]; then
    echo "[ERROR] DB_DATABASE 或 DB_USERNAME 为空，请检查 .env" >&2
    exit 1
fi
if [[ "$DB_DATABASE" == -* || "$DB_DATABASE" == *"/"* || "$DB_DATABASE" == *".."* || "$DB_DATABASE" =~ [*?\[\][:space:]] ]]; then
    echo "[ERROR] DB_DATABASE 包含非法路径或通配符字符: $DB_DATABASE" >&2
    exit 1
fi

if [ -z "$DB_SOCKET" ]; then
    DB_PORT="${DB_PORT:-3306}"
    validate_positive_int "DB_PORT" "$DB_PORT"
    if [ "${#DB_PORT}" -gt 5 ] || [ "$DB_PORT" -gt 65535 ]; then
        echo "[ERROR] DB_PORT 超出有效端口范围 (1-65535): $DB_PORT" >&2
        exit 1
    fi
fi
validate_positive_int "RETENTION_DAYS" "$RETENTION_DAYS"

# 创建备份目录并收紧权限（仅属主可访问）
mkdir -p "$BACKUP_DIR"
chmod 700 "$BACKUP_DIR"

# 目标备份文件与同目录临时文件（确保 mv 原子提交）
BACKUP_FILE="$BACKUP_DIR/${DB_DATABASE}_${DATE_TAG}.sql.gz"
TMP_BACKUP_FILE="$(mktemp "$BACKUP_DIR/.${DB_DATABASE}_${DATE_TAG}.XXXXXX.sql.gz.tmp")"
chmod 600 "$TMP_BACKUP_FILE"

echo "[INFO] 开始备份数据库: $DB_DATABASE"
echo "[INFO] 备份文件: $BACKUP_FILE"

# 使用临时 defaults 文件传递凭据，避免密码出现在进程列表中
DEFAULTS_FILE="$(mktemp)"
chmod 600 "$DEFAULTS_FILE"

ESCAPED_USER="$(escape_cnf_value "$DB_USERNAME")"
ESCAPED_PASSWORD="$(escape_cnf_value "$DB_PASSWORD")"

if [ -z "$DB_SOCKET" ] && [ -n "$MYSQL_SSL_CA" ] && [[ "${MYSQL_SSL_VERIFY_SERVER_CERT,,}" == "false" ]]; then
    echo "[ERROR] MYSQL_SSL_VERIFY_SERVER_CERT=false 与 MYSQL_ATTR_SSL_CA 冲突：已配置 CA 时禁止关闭服务端证书校验" >&2
    exit 1
fi

if [ -n "$DB_SOCKET" ]; then
    ESCAPED_SOCKET="$(escape_cnf_value "$DB_SOCKET")"
    CONNECTION_OPTIONS=("protocol=socket" "socket=\"${ESCAPED_SOCKET}\"")
else
    ESCAPED_HOST="$(escape_cnf_value "${DB_HOST:-127.0.0.1}")"
    CONNECTION_OPTIONS=("host=\"${ESCAPED_HOST}\"" "port=${DB_PORT}")
    if [ -n "$MYSQL_SSL_CA" ]; then
        ESCAPED_CA="$(escape_cnf_value "$MYSQL_SSL_CA")"
        CONNECTION_OPTIONS+=("ssl-ca=\"${ESCAPED_CA}\"")
    fi
fi
printf '%s\n' '[client]' "${CONNECTION_OPTIONS[@]}" "user=\"${ESCAPED_USER}\"" \
    "password=\"${ESCAPED_PASSWORD}\"" > "$DEFAULTS_FILE"

# 兼容 MySQL 官方客户端与 Debian 默认 MariaDB 客户端
# 先捕获 --help 再匹配，避免 set -o pipefail 下 grep -q 提前关闭管道触发 SIGPIPE(141)
DUMP_ARGS=(
    "--defaults-file=$DEFAULTS_FILE"
    "--single-transaction"
    "--routines"
    "--triggers"
)
MYSQLDUMP_HELP="$(MYSQL_TEST_LOGIN_FILE="${DEFAULTS_FILE}.no-login" "$MYSQLDUMP_BIN" --no-defaults --help 2>&1 || true)"
if [[ "$MYSQLDUMP_HELP" == *"--set-gtid-purged"* ]]; then
    DUMP_ARGS+=("--set-gtid-purged=OFF")
fi
if [[ "$MYSQLDUMP_HELP" == *"--column-statistics"* ]]; then
    DUMP_ARGS+=("--column-statistics=0")
fi
if [ -z "$DB_SOCKET" ] && [ -n "$MYSQL_SSL_CA" ] && [[ "${MYSQL_SSL_VERIFY_SERVER_CERT,,}" != "false" ]]; then
    if [[ "$MYSQLDUMP_HELP" == *"--ssl-mode"* ]]; then
        DUMP_ARGS+=("--ssl-mode=VERIFY_IDENTITY")
    else
        DUMP_ARGS+=("--ssl-verify-server-cert")
    fi
elif [ -z "$DB_SOCKET" ] && [[ "${MYSQL_SSL_VERIFY_SERVER_CERT,,}" == "false" ]]; then
    echo "[WARN] MYSQL_SSL_VERIFY_SERVER_CERT=false：已关闭服务端证书链校验（仅限隔离自签名验收环境使用）" >&2
    if [[ "$MYSQLDUMP_HELP" == *"--ssl-mode"* ]]; then
        DUMP_ARGS+=("--ssl-mode=REQUIRED")
    elif [[ "$MYSQLDUMP_HELP" == *"--skip-ssl-verify-server-cert"* ]]; then
        # Keep TLS enabled while allowing ephemeral self-signed certificates in isolated test environments.
        DUMP_ARGS+=("--skip-ssl-verify-server-cert")
    fi
fi

# 执行备份到临时文件；任一阶段失败由 pipefail + trap 自动清理，不留下半成品
# MySQL 即使用 --defaults-file 仍会读登录路径。为子进程指定一个不存在的私有路径。
MYSQL_TEST_LOGIN_FILE="${DEFAULTS_FILE}.no-login" "$MYSQLDUMP_BIN" "${DUMP_ARGS[@]}" "$DB_DATABASE" | gzip > "$TMP_BACKUP_FILE"

# 立即删除凭据文件
rm -f "$DEFAULTS_FILE"
DEFAULTS_FILE=""

# 校验临时备份文件非空且 gzip 完整，再原子提交为最终文件
FILE_SIZE="$(stat -c%s "$TMP_BACKUP_FILE" 2>/dev/null || stat -f%z "$TMP_BACKUP_FILE" 2>/dev/null || echo 0)"
if [ "$FILE_SIZE" -le 0 ]; then
    echo "[ERROR] 备份文件为空" >&2
    exit 1
fi

if ! gzip -t "$TMP_BACKUP_FILE" 2>/dev/null; then
    echo "[ERROR] 备份压缩包校验失败（gzip -t）" >&2
    exit 1
fi

chmod 600 "$TMP_BACKUP_FILE"
mv -f "$TMP_BACKUP_FILE" "$BACKUP_FILE"
TMP_BACKUP_FILE=""

BACKUP_SIZE="$(du -h "$BACKUP_FILE" | cut -f1)"
echo "[OK] 备份成功: $BACKUP_FILE ($BACKUP_SIZE)"

# 清理过期备份（收窄至当前库命名的备份文件，避免误删同目录其他文件）
echo "[INFO] 清理 ${RETENTION_DAYS} 天前的旧备份..."
find "$BACKUP_DIR" -maxdepth 1 -name "${DB_DATABASE}_*.sql.gz" -type f -mtime +"$RETENTION_DAYS" -delete -print 2>/dev/null || true

echo "[INFO] 备份完成"

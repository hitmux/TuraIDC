#!/usr/bin/env bash
# ============================================================================
# TuraIDC 数据库备份脚本（Docker 版）
#
# 用法（在 deploy/docker 目录下执行）：
#   ./backup.sh               # 默认保留 14 天
#   ./backup.sh 30            # 保留 30 天
#
# 定时备份（宿主机 crontab）：
#   0 3 * * * cd /path/to/deploy/docker && ./backup.sh >> /var/log/turaidc-backup.log 2>&1
#
# 安全措施：
#   - pipefail 确保 mysqldump 失败时整条管道失败（不会生成截断的 .sql.gz）
#   - 备份后用 gzip -t 校验文件完整性
#   - 校验通过才清理旧备份；校验失败保留文件并报警
# ============================================================================
set -euo pipefail
umask 077

cd "$(dirname "$0")"

RETENTION_DAYS="${1:-14}"
if [[ ! "$RETENTION_DAYS" =~ ^[1-9][0-9]{0,3}$ ]] || (( $# > 1 )); then
  echo '[backup] 保留天数必须为 1 至 9999 的整数' >&2
  exit 1
fi
BACKUP_DIR="backups"
STAMP="$(date +%Y%m%d_%H%M%S)"

if [[ -L "$BACKUP_DIR" ]] || [[ -e "$BACKUP_DIR" && ! -d "$BACKUP_DIR" ]]; then
  echo '[backup] 备份目录必须为真实目录' >&2
  exit 1
fi
mkdir -p "$BACKUP_DIR"
if [[ "$(stat -c %u "$BACKUP_DIR")" != "$(id -u)" ]]; then
  echo '[backup] 备份目录必须归当前操作用户所有' >&2
  exit 1
fi
chmod 700 "$BACKUP_DIR"
TMP_FILE="$(mktemp "${BACKUP_DIR}/.turaidc-${STAMP}.XXXXXXXX.sql.gz")"
OUT_FILE="${BACKUP_DIR}/turaidc-${STAMP}-${TMP_FILE##*.turaidc-${STAMP}.}"
trap 'rm -f -- "$TMP_FILE"' EXIT
trap 'exit 130' INT
trap 'exit 143' TERM

echo "[backup] 开始备份 -> ${OUT_FILE}"

# 凭据直接取自 mysql 容器环境，无需在宿主机存密码
# pipefail 保证 mysqldump 失败时管道整体失败，不会生成截断文件
if ! docker compose exec -T mysql sh -c \
  'export MYSQL_PWD="$MYSQL_ROOT_PASSWORD"; exec mysqldump -uroot --single-transaction --routines --triggers "$MYSQL_DATABASE"' \
  | gzip > "$TMP_FILE"; then
  echo "[backup] 错误：mysqldump 失败，清理本次临时文件" >&2
  exit 1
fi

# 校验 gzip 完整性
if ! gzip -t "$TMP_FILE" 2>/dev/null; then
  echo "[backup] 错误：备份文件校验失败（gzip 损坏）" >&2
  exit 1
fi

# 同目录硬链接是原子的无覆盖发布；失败只清理本进程的临时文件。
if ! ln -T -- "$TMP_FILE" "$OUT_FILE"; then
  echo '[backup] 错误：归档发布失败，已有备份保持不变' >&2
  exit 1
fi

echo "[backup] 完成：$(du -h "$OUT_FILE" | cut -f1)（已校验完整性）"

# 清理过期备份（仅在校验通过后执行）
find "$BACKUP_DIR" -maxdepth 1 -type f -name 'turaidc-*.sql.gz' -mtime +"${RETENTION_DAYS}" -delete
echo "[backup] 已清理 ${RETENTION_DAYS} 天前的备份"

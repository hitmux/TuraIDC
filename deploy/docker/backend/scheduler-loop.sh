#!/usr/bin/env bash
# 非 root 调度循环：Supervisor 与所有业务进程均由 www-data 运行，
# 取代系统 cron，按当前分钟槽运行；不补跑已错过的财务任务。
set -euo pipefail

cd "${TURAIDC_SCHEDULER_BACKEND_DIR:-/var/www/backend}"
mode="${1:-schedule}"
case "$mode" in
  schedule) command_name=schedule:run ;;
  liveness) command_name=scheduler:liveness ;;
  *) echo '[scheduler] 未知运行模式' >&2; exit 1 ;;
esac
exec 9>"storage/framework/scheduler-loop-${mode}.lock"
flock -n 9 || { echo "[scheduler] ${mode} 已有运行进程" >&2; exit 1; }
term=0
child=''
stop() {
  term=1
  if [[ -n "$child" ]]; then kill -TERM "$child" 2>/dev/null || true; fi
}
trap stop TERM INT
last_slot=-1

while (( term == 0 )); do
  slot=$(( $(date +%s) / 60 ))
  if (( slot > last_slot )); then
    last_slot=$slot
    # 文件锁仅由循环持有，Artisan 及其后台任务不继承锁描述符。
    timeout --signal=TERM --kill-after=5s 300s "${TURAIDC_SCHEDULER_PHP:-/usr/local/bin/php}" artisan "$command_name" 9>&- &
    child=$!
    if wait "$child"; then
      echo "[scheduler] mode=${mode} slot=${slot} exit=0"
    else
      status=$?
      echo "[scheduler] mode=${mode} slot=${slot} exit=${status}" >&2
    fi
    if (( term != 0 )); then wait "$child" 2>/dev/null || true; fi
    child=''
  fi
  (( term == 0 )) || break
  sleep 1
done

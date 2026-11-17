#!/usr/bin/env bash
# 非 root 调度循环：Supervisor 与所有业务进程均由 www-data 运行，
# 取代需要 root 权限的系统 cron。每次执行结束后等待下一分钟。
set -euo pipefail

cd /var/www/backend
term=0
trap 'term=1' TERM INT

while (( term == 0 )); do
  /usr/local/bin/php artisan schedule:run >>/dev/null 2>&1 || true
  /usr/local/bin/php artisan scheduler:liveness >>/dev/null 2>&1 || true
  for _ in $(seq 1 60); do
    (( term == 0 )) || break
    sleep 1
  done
done

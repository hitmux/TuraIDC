#!/usr/bin/env bash
# 薄封装：统一转发至 install_db.py（含版本闸门、SettingsSeeder 与凭据保护，消除双轨漂移）。

set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
PYTHON_SCRIPT="${SCRIPT_DIR}/install_db.py"

if [[ ! -f "${PYTHON_SCRIPT}" ]]; then
  printf '[install-db] 错误：未找到 %s\n' "${PYTHON_SCRIPT}" >&2
  exit 1
fi

if command -v python3 >/dev/null 2>&1; then
  exec python3 "${PYTHON_SCRIPT}" "$@"
fi

if command -v python >/dev/null 2>&1; then
  exec python "${PYTHON_SCRIPT}" "$@"
fi

printf '[install-db] 错误：未检测到 python3 或 python 命令，请先安装 Python 3\n' >&2
exit 1

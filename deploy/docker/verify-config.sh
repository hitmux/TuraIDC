#!/usr/bin/env bash
set -euo pipefail

# 只读取两个非秘密镜像摘要，不执行或打印 .env 中其他配置。
for name in BACKEND_IMAGE_DIGEST FRONTENDS_IMAGE_DIGEST; do
  value="${!name:-}"
  if [[ -z "$value" && -f .env ]]; then
    value="$(awk -F= -v key="$name" '$1 == key {gsub(/^[[:space:]]+|[[:space:]]+$/, "", $2); print $2; exit}' .env)"
  fi
  if [[ ! "$value" =~ ^sha256:[0-9a-f]{64}$ ]]; then
    echo "$name 必须是发布清单中的 sha256:<64 位十六进制> 摘要" >&2
    exit 1
  fi
done
echo '双镜像 digest 配置校验通过；仍须拉取并核验实际产物。'

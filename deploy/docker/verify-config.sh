#!/usr/bin/env bash
set -euo pipefail

# 只校验部署所需的不可变镜像标签，不读取或打印其它 .env 密钥。
image_tag="${IMAGE_TAG:-}"
if [[ -z "$image_tag" && -f .env ]]; then
  image_tag="$(awk -F= '$1 == "IMAGE_TAG" { sub(/^[[:space:]]+/, "", $2); sub(/[[:space:]]+$/, "", $2); print $2; exit }' .env)"
fi

if [[ ! "$image_tag" =~ ^sha-[0-9a-fA-F]{7,64}$ ]]; then
  echo 'IMAGE_TAG 必须是不可变 sha-<commit> 标签（7-64 位十六进制）' >&2
  exit 1
fi

echo 'Docker deployment image tag policy passed.'

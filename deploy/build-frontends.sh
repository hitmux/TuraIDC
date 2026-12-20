#!/usr/bin/env bash
#
# 生产前端构建薄封装 —— 统一转发至 backend/scripts/build_frontends.mjs。
#
# 用法：
#   bash deploy/build-frontends.sh                     # 构建三端
#   bash deploy/build-frontends.sh --dry-run           # 预演构建配置
#   bash deploy/build-frontends.sh --target=admin      # 只构建管理端
#   bash deploy/build-frontends.sh frontend-admin-v3   # 兼容旧位置参数写法
#
# 变量真源为 backend/.env（APP_URL / FRONTEND_URL / CLIENT_CONSOLE_URL / ADMIN_URL /
# CLIENT_SESSION_COOKIE_DOMAIN），构建后建议使用 `pnpm run check:dist` 校验产物。

set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
BUILD_SCRIPT="${ROOT}/backend/scripts/build_frontends.mjs"

fail() {
  echo "  ✗ $*" >&2
  exit 1
}

command -v node >/dev/null 2>&1 || fail "未检测到 node 命令，无法执行 ${BUILD_SCRIPT}"
[[ -f "${BUILD_SCRIPT}" ]] || fail "未找到构建脚本：${BUILD_SCRIPT}"

forwarded_args=()
target_count=0

map_app_arg() {
  case "$1" in
    frontend-admin-v3|admin) printf 'admin' ;;
    frontend-user-v3-www|www) printf 'www' ;;
    frontend-user-v4-console|console) printf 'console' ;;
    all) printf 'all' ;;
    *) return 1 ;;
  esac
}

for arg in "$@"; do
  case "$arg" in
    --dry-run|--print-env|--target=*)
      forwarded_args+=("$arg")
      ;;
    --target)
      forwarded_args+=("$arg")
      ;;
    admin|www|console|all)
      if [[ ${#forwarded_args[@]} -gt 0 && "${forwarded_args[${#forwarded_args[@]}-1]}" == "--target" ]]; then
        forwarded_args+=("$arg")
      else
        target_count=$((target_count + 1))
        forwarded_args+=("--target=$arg")
      fi
      ;;
    frontend-admin-v3|frontend-user-v3-www|frontend-user-v4-console)
      mapped="$(map_app_arg "$arg")"
      target_count=$((target_count + 1))
      forwarded_args+=("--target=${mapped}")
      ;;
    -h|--help)
      cat <<'EOF'
用法：
  bash deploy/build-frontends.sh [--dry-run] [--print-env] [--target=<all|admin|www|console>]
  bash deploy/build-frontends.sh [frontend-admin-v3|frontend-user-v3-www|frontend-user-v4-console]
EOF
      exit 0
      ;;
    *)
      fail "不支持的参数：${arg}"
      ;;
  esac
done

if [[ "$target_count" -gt 1 ]]; then
  fail "单次仅支持指定一个目标端；构建全部请不要传目标参数或使用 --target=all"
fi

exec node "${BUILD_SCRIPT}" "${forwarded_args[@]}"

#!/usr/bin/env bash
# 通过生产 Compose 的镜像引用验收待晋级产物；数据库和缓存仅存在于本次运行。
set -euo pipefail
umask 077

script_dir=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)
workspace=$(mktemp -d)
project="turaidc-release-$(basename "$workspace" | tr -cd 'a-z0-9' | cut -c1-20)"
compose=(docker compose --project-name "$project" --project-directory "$workspace"
  --env-file "$workspace/.env" -f "$workspace/docker-compose.yml" -f "$workspace/isolated.yml")

cleanup() {
  status=$?
  if (( status != 0 )); then "${compose[@]}" logs --no-color --tail 100 >&2 || true; fi
  "${compose[@]}" down --volumes --remove-orphans >&2 || true
  rm -rf -- "$workspace"
}
trap cleanup EXIT

backend="$REGISTRY/$IMAGE_NAMESPACE/turaidc-app@$BACKEND_DIGEST"
frontends="$REGISTRY/$IMAGE_NAMESPACE/turaidc-frontends@$FRONTENDS_DIGEST"
[[ "$SOURCE_SHA" =~ ^[0-9a-f]{40}$ ]]
[[ "$BACKEND_DIGEST" =~ ^sha256:[0-9a-f]{64}$ && "$FRONTENDS_DIGEST" =~ ^sha256:[0-9a-f]{64}$ ]]
unset DB_HOST DB_PORT DB_DATABASE DB_USERNAME DB_PASSWORD DB_ROOT_PASSWORD REDIS_HOST REDIS_PORT REDIS_PASSWORD
unset BACKEND_IMAGE_DIGEST FRONTENDS_IMAGE_DIGEST COMPOSE_PROFILES
unset APP_URL FRONTEND_URL CLIENT_CONSOLE_URL ADMIN_URL CLIENT_SESSION_COOKIE_DOMAIN
cp "$script_dir/../docker-compose.yml" "$workspace/docker-compose.yml"

cat > "$workspace/.env" <<EOF
REGISTRY=$REGISTRY
IMAGE_NAMESPACE=$IMAGE_NAMESPACE
BACKEND_IMAGE_DIGEST=$BACKEND_DIGEST
FRONTENDS_IMAGE_DIGEST=$FRONTENDS_DIGEST
APP_ENV=production
APP_KEY=base64:$(openssl rand -base64 32)
APP_URL=https://api.example.com
FRONTEND_URL=https://www.example.com
CLIENT_CONSOLE_URL=https://console.example.com
ADMIN_URL=https://admin.example.com
INSTALL_ADMIN_PASSWORD=$(openssl rand -hex 24)
DB_DATABASE=turaidc_release_test
DB_USERNAME=turaidc_release_test
DB_PASSWORD=$(openssl rand -hex 24)
DB_ROOT_PASSWORD=$(openssl rand -hex 24)
EOF

# 使用同一份 Compose 配置，仅隔离项目名称、网络和宿主机端口。
cat > "$workspace/isolated.yml" <<EOF
services:
  mysql:
    container_name: $project-mysql
  redis:
    container_name: $project-redis
  app:
    container_name: $project-app
    ports: !reset []
  frontends:
    container_name: $project-frontends
    ports: !reset []
networks:
  default:
    internal: true
EOF

images=$("${compose[@]}" config --images)
grep -Fxq "$backend" <<< "$images"
grep -Fxq "$frontends" <<< "$images"
"${compose[@]}" pull
for image in "$backend" "$frontends"; do
  [[ $(docker image inspect --format '{{index .Config.Labels "org.opencontainers.image.revision"}}' "$image") == "$SOURCE_SHA" ]]
  printf '已拉取 %s，源码 %s\n' "$image" "$SOURCE_SHA"
done
docker run --rm --pull=never --network=none --entrypoint sh "$backend" -ec 'test ! -e /tmp/nginx.pid'
docker run --rm --pull=never --network=none --entrypoint sh "$frontends" -ec '
  test "$(id -un)" = nginx
  test ! -e /tmp/nginx.pid
'

# 缺失或非法地址必须在 Nginx 启动前明确拒绝。
for invalid_api in '' 'https://api.example.com/?query=1'; do
  if invalid_output=$(docker run --rm --pull=never \
    -e "APP_URL=$invalid_api" "$frontends" nginx -t 2>&1); then
    echo '前端容器接受了非法 APP_URL' >&2
    exit 1
  fi
  grep -Fq 'APP_URL 必须配置为有效的 HTTP(S) 公开地址' <<< "$invalid_output"
done

"${compose[@]}" up -d --pull never --wait --wait-timeout 420
"${compose[@]}" run --rm --no-deps frontends nginx -t
"${compose[@]}" exec -T frontends sh -ec '
  test "$(id -un)" = nginx
  test "$(stat -c %U /tmp/nginx.pid)" = nginx
  kill -0 "$(cat /tmp/nginx.pid)"
'

app_curl=("${compose[@]}" exec -T app curl --max-time 5)
wait_backend() {
  local deadline=$((SECONDS + 120)) ready
  until ready=$("${app_curl[@]}" -fsS http://127.0.0.1:8080/api/ready 2>/dev/null) &&
    jq -e '.data.status == "ready"' <<< "$ready" >/dev/null; do
    if (( SECONDS >= deadline )); then
      "${app_curl[@]}" -sS http://127.0.0.1:8080/api/ready >&2 || true
      echo '等待后端就绪超时' >&2
      return 1
    fi
    sleep 3
  done
  "${app_curl[@]}" -fsS http://127.0.0.1:8080/api/health | jq -e '.data.status == "alive"'
  "${compose[@]}" exec -T -u www-data app sh -ec '
    uid=$(id -u www-data)
    test "$(awk "/^Uid:/ {print \$2}" /proc/1/status)" = "$uid"
    for pidfile in /tmp/supervisord.pid /tmp/nginx.pid; do
      test "$(stat -c %U "$pidfile")" = www-data
      test "$(awk "/^Uid:/ {print \$2}" "/proc/$(cat "$pidfile")/status")" = "$uid"
      test -w "$pidfile"
    done
  '
}
wait_backend

supervisor=("${compose[@]}" exec -T -u www-data app supervisorctl -c /etc/supervisor/supervisord-rootless.conf)
count_schedules() {
  awk '/mode=schedule .* exit=0/ {count++} END {print count+0}'
}
schedule_pid=$("${supervisor[@]}" pid scheduler)
liveness_pid=$("${supervisor[@]}" pid scheduler-liveness)
[[ "$schedule_pid" =~ ^[1-9][0-9]*$ && "$liveness_pid" =~ ^[1-9][0-9]*$ ]]
"${supervisor[@]}" stop scheduler
initial_schedules=$("${compose[@]}" logs --no-color app | count_schedules)
"${supervisor[@]}" start scheduler
replacement_pid=$("${supervisor[@]}" pid scheduler)
[[ "$replacement_pid" =~ ^[1-9][0-9]*$ && "$schedule_pid" != "$replacement_pid" ]]
[[ $("${supervisor[@]}" pid scheduler-liveness) == "$liveness_pid" ]]
"${supervisor[@]}" status scheduler scheduler-liveness
deadline=$((SECONDS + 90))
while true; do
  backend_logs=$("${compose[@]}" logs --no-color app)
  if (( $(count_schedules <<< "$backend_logs") > initial_schedules )) &&
    grep -Eq 'mode=liveness .* exit=0' <<< "$backend_logs"; then
    break
  fi
  if (( SECONDS >= deadline )); then
    echo '重启后未观察到主循环与独立看门狗均成功运行' >&2
    exit 1
  fi
  sleep 2
done

# 验证三端的实际入口、运行配置、静态资源和直接访问 SPA 路由时的回退。
check_frontends() {
  local api=$1 website=$2 console=$3 cookie=$4 console_base=$5 admin_base=$6
  local port base shell config assets asset content_type fallback
  for port in 8081 8082 8083; do
    case "$port" in
      8081) base=/ ;;
      8082) base=$console_base ;;
      8083) base=$admin_base ;;
    esac
    shell=$("${app_curl[@]}" -fsS "http://frontends:$port/index.html")
    grep -Fq "<base href=\"$base\"" <<< "$shell"
    config=$(sed -n 's/.*__TURAIDC_DOCKER_CONFIG__ = Object.freeze(\({.*}\));.*/\1/p' <<< "$shell")
    jq -e --arg api "$api/api" --arg www "$website" --arg console "$console" --arg cookie "$cookie" --arg base "$base" \
      '. == {apiBase:$api,websiteUrl:$www,consoleUrl:$console,cookieDomain:$cookie,base:$base}' <<< "$config"
    if [[ "$port" == 8081 ]]; then
      grep -Fq "rel=\"preconnect\" href=\"$api/api\"" <<< "$shell"
      grep -Fq "var base = '$api/api'" <<< "$shell"
    else
      grep -E "script-src[^;]+ $api([ ;]|$)" <<< "$shell" >/dev/null
    fi
    if ! assets=$(python3 "$script_dir/frontend-entry-assets.py" <<< "$shell"); then
      echo "前端端口 $port 的入口 HTML 缺少可验收的模块脚本" >&2
      exit 1
    fi
    while IFS= read -r asset; do
      content_type=$("${app_curl[@]}" -fsS -o /dev/null -w '%{content_type}' "http://frontends:$port$asset")
      [[ "$content_type" == *javascript* ]]
    done <<< "$assets"
    fallback=$("${app_curl[@]}" -fsS "http://frontends:$port/release-check/spa")
    [[ "$fallback" == "$shell" ]]
  done
  "${app_curl[@]}" -fsS http://frontends:8082/vnc/deployment-config.json | jq -e --arg api "$api/api" '. == {apiBase:$api}'
}

check_frontends https://api.example.com https://www.example.com https://console.example.com '' / /

check_seo_home() {
  "${app_curl[@]}" -fsS http://frontends:8081/ | grep -F 'rel="canonical"' >/dev/null
}
check_seo_home
notice_id=$("${compose[@]}" exec -T -u www-data -w /var/www/backend app php <<'PHP'
<?php
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$notice = App\Models\ContentArticle::query()->create([
    'content_type' => App\Models\ContentArticle::TYPE_NOTICE,
    'title' => '容器发布验收公告',
    'slug' => 'container-release-check',
    'content' => '隔离环境中的合成公告。',
    'status' => App\Models\ContentArticle::STATUS_PUBLISHED,
    'publish_at' => now(),
]);
echo $notice->getKey();
PHP
)
[[ "$notice_id" =~ ^[1-9][0-9]*$ ]]
"${app_curl[@]}" -fsS "http://frontends:8081/notices/$notice_id?release_check=seo" | grep -F '容器发布验收公告' >/dev/null
backend_logs=$("${compose[@]}" logs --no-color app)
grep -Fq "GET /seo/www/notices/$notice_id?release_check=seo HTTP/" <<< "$backend_logs"
"${app_curl[@]}" -fsS http://frontends:8081/robots.txt | grep -F 'Sitemap:' >/dev/null
"${app_curl[@]}" -fsS http://frontends:8081/sitemap.xml | grep -F '<urlset' >/dev/null
[[ $("${app_curl[@]}" -sS -o /dev/null -w '%{http_code}' http://frontends:8081/release-check-unknown) == 404 ]]

"${compose[@]}" restart app
wait_backend
deadline=$((SECONDS + 30))
until check_seo_home; do
  if (( SECONDS >= deadline )); then
    echo '后端重启后前端未恢复 SEO 转发' >&2
    exit 1
  fi
  sleep 2
done
# 以同一对摘要重建容器，复用缓存与数据库卷，验证地址变更后没有旧的 SEO 配置。
cat >> "$workspace/.env" <<'ENV'
APP_URL=http://api.second.example.net
FRONTEND_URL=http://www.second.example.net
CLIENT_CONSOLE_URL=http://www.second.example.net/console
ADMIN_URL=http://www.second.example.net/admin
CLIENT_SESSION_COOKIE_DOMAIN=.second.example.net
ENV
"${compose[@]}" up -d --pull never --force-recreate --wait --wait-timeout 420 app frontends
wait_backend
check_frontends http://api.second.example.net http://www.second.example.net http://www.second.example.net/console .second.example.net /console/ /admin/
seo_home=$("${app_curl[@]}" -fsS http://frontends:8081/)
grep -Fq '"apiBase":"http://api.second.example.net/api"' <<< "$seo_home"
if grep -Fq 'https://api.example.com' <<< "$seo_home"; then
  echo '官网 SEO 仍返回旧站点地址' >&2
  exit 1
fi
echo '双镜像通过冷启动、重启、非 root、调度、两套前端地址配置与 SEO 验收'

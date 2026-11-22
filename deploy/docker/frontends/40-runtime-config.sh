#!/bin/sh
# 只用经校验的公开地址生成入口页和 VNC 配置，哈希静态资源保持原样。
set -eu
export LC_ALL=C

fail() {
    printf 'TuraIDC 前端启动失败：%s\n' "$1" >&2
    exit 1
}

public_url() {
    key=$1
    value=$2
    case "$value" in
        ''|*[[:space:]]*) fail "$key 必须配置为有效的 HTTP(S) 公开地址" ;;
    esac

    # 限制地址字符以安全生成 HTML、JavaScript 和 JSON。路径允许反代剥离的子路径。
    if ! normalized=$(printf '%s\n' "$value" | awk '
        {
            url = $0
            if (url !~ /^https?:\/\//) exit 1
            scheme = substr(url, 1, index(url, ":") - 1)
            sub(/^https?:\/\//, "", url)
            host = url
            sub(/\/.*/, "", host)
            path = substr(url, length(host) + 1)
            sub(/\/+$/, "", path)
            if (path !~ /^(\/[A-Za-z0-9_-]+)*$/) exit 1
            if (host ~ /^\[/) {
                if (host !~ /^\[[0-9a-fA-F:.]*:[0-9a-fA-F:.]*:[0-9a-fA-F:.]*\](:[0-9]+)?$/) exit 1
                split(host, parts, "]")
                name = parts[1] "]"
                port = substr(parts[2], 2)
            } else {
                split(host, parts, ":")
                if (host !~ /^([a-zA-Z0-9]([a-zA-Z0-9-]*[a-zA-Z0-9])?\.)*[a-zA-Z0-9]([a-zA-Z0-9-]*[a-zA-Z0-9])?\.?(:[0-9]+)?$/) exit 1
                name = parts[1]
                port = parts[2]
            }
            number = port + 0
            if (port != "" && (number < 1 || number > 65535)) exit 1
            if ((scheme == "http" && number == 80) || (scheme == "https" && number == 443)) port = ""
            printf "%s://%s%s%s\n", scheme, tolower(name), (port == "" ? "" : ":" number), path
        }
    '); then
        fail "$key 必须配置为有效的 HTTP(S) 公开地址"
    fi
    printf '%s\n' "$normalized"
}

public_path() {
    address=${1#*://}
    case "$address" in
        */*) printf '/%s/\n' "${address#*/}" ;;
        *) printf '/\n' ;;
    esac
}

api=$(public_url APP_URL "${APP_URL:-}")
website=$(public_url FRONTEND_URL "${FRONTEND_URL:-}")
console=$(public_url CLIENT_CONSOLE_URL "${CLIENT_CONSOLE_URL:-}")
admin=$(public_url ADMIN_URL "${ADMIN_URL:-}")
api_base=$api/api
api_authority=${api#*://}
api_origin=${api%%:*}://${api_authority%%/*}

case "${website%%:*}:${console%%:*}:${admin%%:*}" in
    "${api%%:*}:${api%%:*}:${api%%:*}") ;;
    *) fail '四个公开地址必须使用同一协议' ;;
esac
if [ "$website" = "$console" ] || [ "$website" = "$admin" ] || [ "$console" = "$admin" ]; then
    fail '官网、控制台、管理端的公开地址必须互不相同'
fi

cookie_domain=${CLIENT_SESSION_COOKIE_DOMAIN:-}
case "$cookie_domain" in
    *[!a-zA-Z0-9.-]*) fail 'CLIENT_SESSION_COOKIE_DOMAIN 必须是域名' ;;
esac
if [ -n "$cookie_domain" ]; then
    printf '%s\n' "$cookie_domain" | grep -Eq '^\.?[A-Za-z0-9]([A-Za-z0-9-]*[A-Za-z0-9])?(\.[A-Za-z0-9]([A-Za-z0-9-]*[A-Za-z0-9])?)*$' \
        || fail 'CLIENT_SESSION_COOKIE_DOMAIN 必须是域名'
fi

write_index() {
    site=$1
    base=$(public_path "$2")
    json=$(printf '{"apiBase":"%s","websiteUrl":"%s","consoleUrl":"%s","cookieDomain":"%s","base":"%s"}' \
        "$api_base" "$website" "$console" "$cookie_domain" "$base")
    sed -e "s|http://turaidc-api\\.invalid/api|$api_base|g" \
        -e "s|http://turaidc-api\\.invalid|$api_origin|g" \
        -e "s|__TURAIDC_DOCKER_BASE__|$base|g" \
        -e "s|__TURAIDC_DOCKER_JSON__|$json|g" \
        "/etc/turaidc/frontends/$site.html" > "/usr/share/nginx/html/$site/index.html"
}

write_index www "$website"
write_index console "$console"
write_index admin "$admin"
printf '{"apiBase":"%s"}\n' "$api_base" > /usr/share/nginx/html/console/vnc/deployment-config.json

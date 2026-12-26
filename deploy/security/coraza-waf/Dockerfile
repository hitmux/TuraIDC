# Multi-stage reproducible build for TuraIDC L2 WAF:
# Caddy v2.11.9 + OWASP Coraza Caddy v2.7.0 (Coraza v3.8.1 + OWASP CRS v4.30.0)
FROM caddy:2.11.9-builder-alpine AS builder

RUN xcaddy build v2.11.9 \
    --with github.com/corazawaf/coraza-caddy/v2@v2.7.0 \
    --output /usr/bin/caddy

FROM alpine:3.21

RUN apk add --no-cache ca-certificates tzdata libcap curl setpriv \
    && addgroup -g 1010 -S coraza \
    && adduser -u 1010 -S -G coraza -H -s /sbin/nologin coraza \
    && mkdir -p /etc/coraza/rules /etc/coraza/certs /var/log/coraza /tmp \
    && chown -R 1010:1010 /etc/coraza /var/log/coraza

COPY --from=builder /usr/bin/caddy /usr/bin/caddy

# Strip file capability xattrs set by xcaddy so the binary executes cleanly under
# no-new-privileges:true + cap_drop:ALL (production uses setpriv ambient NET_BIND_SERVICE).
RUN setcap -r /usr/bin/caddy 2>/dev/null || true \
    && chmod 0755 /usr/bin/caddy

WORKDIR /etc/coraza

ENV XDG_CONFIG_HOME=/tmp/caddy-config \
    XDG_DATA_HOME=/tmp/caddy-data \
    TZ=Asia/Shanghai

HEALTHCHECK --interval=15s --timeout=3s --start-period=10s --retries=3 \
    CMD curl -fsS http://127.0.0.1:18449/healthz || exit 1

USER 1010:1010
ENTRYPOINT ["/usr/bin/caddy"]
CMD ["run", "--config", "/etc/coraza/conf/Caddyfile", "--adapter", "caddyfile"]

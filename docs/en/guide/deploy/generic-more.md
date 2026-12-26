---
source: guide/deploy/generic-more.md
sourceHash: 80fac7b6275aba03aa2bc690ba39707106c84e2d0a725015706f475b757344d4
translatedAt: 2026-12-26
---

# Advanced Operations

## Frontend Site CSP and Clickjacking

Because the frontends serve static HTML, the CSP has to be applied by Nginx as an intermediary.

Include one snippet in each site’s `server {}` block. Use `deploy/nginx/frontend-csp-www.conf` for the website, `frontend-csp-console.conf` for the console, and `frontend-csp-admin.conf` for the admin frontend.

| Directive                        | Description                                                                                                                                                     |
| -------------------------------- | --------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `script-src 'unsafe-inline'`     | Inline scripts on the official website, console, and admin panel; no nonce is available for static hosting. Can be dropped once scripts are moved to `/assets`. |
| `script-src 'unsafe-eval'`       | The three frontends use vue-i18n to compile language packs at runtime. Can be dropped with precompiled packs.                                                   |
| GeeTest domains                  | Login CAPTCHA; `gt4.js` loads the verification library through a script tag, so allowing only `static` blocks initialization.                                   |
| Cross-origin CAPTCHA scripts     | If a CAPTCHA plugin loads scripts from a cross-origin API or Cloudflare Turnstile, add the actual script origin to that site’s `script-src`.                    |
| `connect-src 'self' https: wss:` | Covers API requests and console VNC `/ws/vnc` WebSocket connections (the marketing website only keeps `https:`).                                                |
| Bundled icons and fonts          | TDesign `t-icon` sprites and fonts are bundled locally into `/assets`, so `tdesign.gtimg.com` does not need to be allowed.                                      |
| `style-src 'unsafe-inline'`      | TDesign / Element Plus inject styles at runtime; the first-paint splash and CAPTCHA styles are inline as well.                                                  |
| `frame-src ... alipays:`         | The console's top-up page uses a hidden iframe to open the Alipay app.                                                                                          |
| `frame-ancestors 'self'`         | Only same-origin embedding is allowed (panels on the same domain, such as `dash.example.com`).                                                                  |

> [!WARNING] Warning: about Nginx
> Under Nginx, `add_header` is not inherited.
>
> Any `add_header` inside a `location` block (for example `Cache-Control` for static assets) stops the `index.html` on that path from using the policy, so the CSP must be repeated inside that `location` block.
>
> On CentOS Stream 10, save it as `/etc/nginx/turaidc/frontend-csp-<app>.conf` (on Debian 13 / Ubuntu, `/etc/nginx/snippets/frontend-csp-<app>.conf`) and load it with `include` to avoid mistakes.

> [!TIP] Self-check
> Run `curl -sI https://console.example.com/ | grep -i content-security-policy` to confirm the response header is present;
>
> If the console shows `Refused to load ...`, a source is missing. Patch the domains according to the table above.

## SEO Deployment

For the complete rewrite rules see [Nginx rewrite rules for the four sites](../maintain/nginx-rules.md); this section only lists the pieces needed for each deployment form and how to verify them.

### 1 Two Native Deployment Forms

| Deployment form | Forwarding rules                                                               | Frontend shell address                                          |
| --------------- | ------------------------------------------------------------------------------ | --------------------------------------------------------------- |
| BaoTa           | [BaoTa deployment](bt-panel.md#_3-1-site-rewrite-rules)                        | `file://<TuraIDC-workdir>/frontend-user-v3-www/dist/index.html` |
| Bare metal      | [Bare-metal deployment](bare-metal.md#_6-nginx-configuration-etc-nginx-conf-d) | Same as BaoTa; note the forced HTTPS redirect on the API site   |

### 2 Environment Variables

```bash
# Leaving it empty falls back to the API domain, canonicalizing the whole site to a non-HTML endpoint.
SEO_SITE_URL=https://www.你的域名.com

# Frontend shell template address. Empty defaults to the local file:// build artifact
# (frontend-user-v3-www/dist/index.html); set it explicitly only for a custom path or remote host.
# SEO_FRONTEND_SHELL_URL=file:///www/wwwroot/your-project/frontend-user-v3-www/dist/index.html

# Shell template / rendered result cache TTL in seconds. Published content invalidates
# automatically via the content version number; these two values only cap the stale fallback.
SEO_SHELL_CACHE_TTL=600
SEO_CACHE_TTL=300
```

### 3 Self-check

```bash
# 1) robots and sitemap
curl -s https://www.你的域名.com/robots.txt | head -3
curl -s https://www.你的域名.com/sitemap.xml | head -c 200

# 2) Fetch with a crawler UA: expect canonical and JSON-LD, no noindex
curl -s -A 'Mozilla/5.0 (compatible; Googlebot/2.1)' https://www.你的域名.com/ \
  | grep -E 'rel="canonical"|ld\+json|name="robots"'

# 3) Product detail pages should carry Product structured data
curl -s -A 'Mozilla/5.0 (compatible; Googlebot/2.1)' https://www.你的域名.com/products/1 \
  | grep -o '"@type":"Product"'
```

> [!TIP] Note
> CDN origin-pull rules apply as well, but a CDN may cache an old shell; refresh the cache on the CDN side when necessary.

## VNC Relay Process (Console Remote Desktop)

To enable the VNC remote desktop feature, use the in-repo Go subsystem `/usr/local/bin/turaidc-edge vnc-relay` (compiled from `go-subsystems/`, providing high-concurrency goroutine bidirectional relaying and `Dialer.Control` SSRF/DNS-rebinding protection) and reverse proxy the public WebSocket path (default `/ws/vnc`) to `127.0.0.1:8100`. `turaidc-edge` reads `INTERNAL_SUBSYSTEM_SECRET` (matching `backend/.env`, at least 32 random bytes, fail-closed when empty) and `VNC_RELAY_INTERNAL_API_BASE` (`http://127.0.0.1:8080` under the bare-metal internal Nginx loopback topology) from a dedicated minimal-privilege environment file `/etc/turaidc/edge.env` (copied from `deploy/systemd/edge.env.example`, mode `0640`). The legacy PHP command `php artisan vnc:relay` is marked `@deprecated` and retained only for emergency rollback or local compatibility. Choose one of the two supervision methods below based on your environment.

### 1. Supervisor

```ini
[program:turaidc-vnc-relay]
directory=/opt/turaidc
command=/usr/local/bin/turaidc-edge vnc-relay
environment=INTERNAL_SUBSYSTEM_SECRET="<your-32-plus-byte-secret>",VNC_RELAY_HOST="127.0.0.1",VNC_RELAY_PORT="8100",VNC_RELAY_INTERNAL_API_BASE="http://127.0.0.1:8080"
autostart=true
autorestart=true
user=www-data
```

In production, run processes separately and prefer the hardened `systemd` unit below (loading `/etc/turaidc/edge.env` instead of placing secrets in shared Supervisor configs).

### 2. systemd (bare metal)

The unit below matches `deploy/systemd/turaidc-vnc-relay.service` (defaulting to `nginx:nginx` for CentOS Stream 10 / RHEL; on Debian 13 / Ubuntu, change to `www-data` and set `/etc/turaidc/edge.env` to `root:www-data` `0640`). Before starting the service, compile/install `/usr/local/bin/turaidc-edge` and initialize `/etc/turaidc/edge.env` (see [Bare-Metal Source Deployment](bare-metal.md) for the complete commands).

`/etc/systemd/system/turaidc-vnc-relay.service`:

```ini
[Unit]
Description=TuraIDC Go VNC Relay (turaidc-edge vnc-relay)
After=network-online.target nginx.service php-fpm.service
Wants=network-online.target
StartLimitIntervalSec=60
StartLimitBurst=5

[Service]
Type=simple
# Defaults to CentOS Stream 10 / RHEL; change to www-data on Debian 13 / Ubuntu.
User=nginx
Group=nginx
WorkingDirectory=/opt/turaidc
# Load only the minimal-privilege Go sidecar env file (see deploy/systemd/edge.env.example, 0640 root:nginx);
# never mount the full backend/.env so APP_KEY / DB_PASSWORD and other core secrets are not exposed.
EnvironmentFile=/etc/turaidc/edge.env
# Built from in-repo go-subsystems:
#   cd /opt/turaidc/go-subsystems && go build -trimpath -o /usr/local/bin/turaidc-edge ./cmd/turaidc-edge
# For emergency rollback to the deprecated legacy PHP single-process relay, temporarily switch to:
#   /usr/bin/php /opt/turaidc/backend/artisan vnc:relay --host=127.0.0.1
ExecStart=/usr/local/bin/turaidc-edge vnc-relay
Restart=always
RestartSec=3
LimitNOFILE=65535
UMask=0027
NoNewPrivileges=yes
PrivateTmp=yes
ProtectSystem=strict
ProtectHome=yes
PrivateDevices=yes
ProtectKernelTunables=yes
ProtectKernelModules=yes
ProtectKernelLogs=yes
ProtectControlGroups=yes
ProtectClock=yes
ProtectHostname=yes
MemoryDenyWriteExecute=yes
RestrictAddressFamilies=AF_INET AF_INET6
RestrictNamespaces=yes
SystemCallArchitectures=native
CapabilityBoundingSet=
RestrictSUIDSGID=yes
LockPersonality=yes

[Install]
WantedBy=multi-user.target
```

```bash
systemctl daemon-reload
systemctl enable --now turaidc-vnc-relay
ss -tlnp | grep 8100   # Confirm 127.0.0.1:8100 is listening
```

To enable the other optional in-repo Go sidecar modules, reuse `/etc/turaidc/edge.env` and install `deploy/systemd/turaidc-egress-gateway.service` and `deploy/systemd/turaidc-ops-agent.service` from the repository.

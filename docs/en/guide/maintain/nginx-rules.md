---
source: guide/maintain/nginx-rules.md
sourceHash: bc12f8ef6269bc7b19f1b9dd355765ebdbbccc6df509dce6d5b426222464cfb1
translatedAt: 2026-10-26
---

# Nginx Rewrite Rules for the Four Sites

The four sites are deployed independently, and browsers connect to the API directly. The three frontend sites do not configure proxying for the API, uploaded resources, or WebSocket. When BaoTa Panel already manages the site root directory, SSL, and PHP-FPM, edit only "Settings → Rewrite" and do not manually replace the site's complete Nginx `server {}` configuration.

| Site             | Example domain        | Running directory               |
| ---------------- | --------------------- | ------------------------------- |
| Official website | `www.example.com`     | `frontend-user-v3-www/dist`     |
| User console     | `console.example.com` | `frontend-user-v4-console/dist` |
| Admin            | `admin.example.com`   | `frontend-admin-v3/dist`        |
| API              | `api.example.com`     | `backend/public`                |

## 1. BaoTa Panel Settings

Create the four sites first and set the root directory of each as shown in the table above. Select PHP 8.4 for the API site; keep the three frontend sites as static sites. HTTPS certificates, the 80-to-443 redirect, and domains are configured on the BaoTa "SSL" page; `listen`, `server_name`, `root`, `ssl_certificate`, and PHP-FPM configuration must not be entered in the rewrite box.

In a plain HTTP environment, disable BaoTa forced HTTPS and set `SESSION_SECURE_COOKIE=false`; in an HTTPS environment, make all four sites use HTTPS. In either environment, the four public addresses must use the same protocol.

## 2. Official Website: www

The public paths of the official website (home page, products, landing pages, notices/help and their details) are rendered as complete HTML by the API site (Laravel) reading the database dynamically; all other paths keep the SPA static fallback. Complete rewrite rules:

```nginx
# SEO dynamic rendering: forward public paths to the API site (Laravel renders title/meta/body from DB,
# reading the site name and logo live). Replace api.example.com with the actual API domain.
# Restrict SEO locations to GET/HEAD and rewrite normalized `$uri` (`rewrite ... break`) instead of
# concatenating raw `$request_uri` or forwarding untrusted client X-Forwarded-For values.
#
# Security headers note (important):
# Backend SeoController outputs WWW-aligned CSP and baseline security headers by default; BaoTa
# sites do not include deploy/nginx/frontend-csp-www.conf by default, so do NOT uncomment
# proxy_hide_header unconditionally (doing so strips all security headers). ONLY if your server {}
# also includes frontend-csp-www.conf, uncomment the 6 proxy_hide_header lines below to avoid duplicates.
location = / {
    limit_except GET HEAD { deny all; }
    proxy_pass http://127.0.0.1/seo/www;
    proxy_set_header Host              api.example.com;
    proxy_set_header X-Real-IP         $remote_addr;
    proxy_set_header X-Forwarded-For   $remote_addr;
    proxy_set_header X-Forwarded-Proto $scheme;
    # Uncomment these 6 lines ONLY if server {} also includes frontend-csp-www.conf (avoids duplicate headers):
    # proxy_hide_header Strict-Transport-Security;
    # proxy_hide_header Content-Security-Policy;
    # proxy_hide_header X-Frame-Options;
    # proxy_hide_header X-Content-Type-Options;
    # proxy_hide_header Referrer-Policy;
    # proxy_hide_header Permissions-Policy;
}

location ~ ^/(robots\.txt|sitemap\.xml)$ {
    limit_except GET HEAD { deny all; }
    proxy_pass http://127.0.0.1;
    proxy_set_header Host              api.example.com;
    proxy_set_header X-Real-IP         $remote_addr;
    proxy_set_header X-Forwarded-For   $remote_addr;
    proxy_set_header X-Forwarded-Proto $scheme;
    # Uncomment these 6 lines ONLY if server {} also includes frontend-csp-www.conf (avoids duplicate headers):
    # proxy_hide_header Strict-Transport-Security;
    # proxy_hide_header Content-Security-Policy;
    # proxy_hide_header X-Frame-Options;
    # proxy_hide_header X-Content-Type-Options;
    # proxy_hide_header Referrer-Policy;
    # proxy_hide_header Permissions-Policy;
}

# Landing pages / about / terms / privacy / product list (single-segment paths, including trailing slashes)
location ~ ^/(cloud-server|hong-kong-server|us-server|high-defense-server|cloud-pc|about|terms|privacy|products)/?$ {
    limit_except GET HEAD { deny all; }
    rewrite ^/(.*)$ /seo/www/$1 break;
    proxy_pass http://127.0.0.1;
    proxy_set_header Host              api.example.com;
    proxy_set_header X-Real-IP         $remote_addr;
    proxy_set_header X-Forwarded-For   $remote_addr;
    proxy_set_header X-Forwarded-Proto $scheme;
    # Uncomment these 6 lines ONLY if server {} also includes frontend-csp-www.conf (avoids duplicate headers):
    # proxy_hide_header Strict-Transport-Security;
    # proxy_hide_header Content-Security-Policy;
    # proxy_hide_header X-Frame-Options;
    # proxy_hide_header X-Content-Type-Options;
    # proxy_hide_header Referrer-Policy;
    # proxy_hide_header Permissions-Policy;
}

# Solution detail pages (/solutions/{key})
location ~ ^/solutions/[a-z0-9-]+/?$ {
    limit_except GET HEAD { deny all; }
    rewrite ^/(.*)$ /seo/www/$1 break;
    proxy_pass http://127.0.0.1;
    proxy_set_header Host              api.example.com;
    proxy_set_header X-Real-IP         $remote_addr;
    proxy_set_header X-Forwarded-For   $remote_addr;
    proxy_set_header X-Forwarded-Proto $scheme;
    # Uncomment these 6 lines ONLY if server {} also includes frontend-csp-www.conf (avoids duplicate headers):
    # proxy_hide_header Strict-Transport-Security;
    # proxy_hide_header Content-Security-Policy;
    # proxy_hide_header X-Frame-Options;
    # proxy_hide_header X-Content-Type-Options;
    # proxy_hide_header Referrer-Policy;
    # proxy_hide_header Permissions-Policy;
}

# Notice/help lists and details (/notices, /notices/123, /help, /help/123, with optional trailing slash)
location ~ ^/(notices|help)(/[0-9]+)?/?$ {
    limit_except GET HEAD { deny all; }
    rewrite ^/(.*)$ /seo/www/$1 break;
    proxy_pass http://127.0.0.1;
    proxy_set_header Host              api.example.com;
    proxy_set_header X-Real-IP         $remote_addr;
    proxy_set_header X-Forwarded-For   $remote_addr;
    proxy_set_header X-Forwarded-Proto $scheme;
    # Uncomment these 6 lines ONLY if server {} also includes frontend-csp-www.conf (avoids duplicate headers):
    # proxy_hide_header Strict-Transport-Security;
    # proxy_hide_header Content-Security-Policy;
    # proxy_hide_header X-Frame-Options;
    # proxy_hide_header X-Content-Type-Options;
    # proxy_hide_header Referrer-Policy;
    # proxy_hide_header Permissions-Policy;
}

# Product details: two-segment /products/{id} (legacy), three-segment, and four-segment /products/{typeSlug}/{level2}/{level3}/{product}
location ~ ^/products/([0-9]+|[^/]+/[0-9]+/[0-9]+(/[0-9]+)?)/?$ {
    limit_except GET HEAD { deny all; }
    rewrite ^/(.*)$ /seo/www/$1 break;
    proxy_pass http://127.0.0.1;
    proxy_set_header Host              api.example.com;
    proxy_set_header X-Real-IP         $remote_addr;
    proxy_set_header X-Forwarded-For   $remote_addr;
    proxy_set_header X-Forwarded-Proto $scheme;
    # Uncomment these 6 lines ONLY if server {} also includes frontend-csp-www.conf (avoids duplicate headers):
    # proxy_hide_header Strict-Transport-Security;
    # proxy_hide_header Content-Security-Policy;
    # proxy_hide_header X-Frame-Options;
    # proxy_hide_header X-Content-Type-Options;
    # proxy_hide_header Referrer-Policy;
    # proxy_hide_header Permissions-Policy;
}

# Remaining single-segment paths (no extension): unregistered paths return a branded 404 shell +
# HTTP 404 so crawlers do not index the bare SPA shell as 200; static assets and multi-segment paths are unaffected.
location ~ ^/[^./]+/?$ {
    limit_except GET HEAD { deny all; }
    rewrite ^/(.*)$ /seo/www/$1 break;
    proxy_pass http://127.0.0.1;
    proxy_set_header Host              api.example.com;
    proxy_set_header X-Real-IP         $remote_addr;
    proxy_set_header X-Forwarded-For   $remote_addr;
    proxy_set_header X-Forwarded-Proto $scheme;
    # Uncomment these 6 lines ONLY if server {} also includes frontend-csp-www.conf (avoids duplicate headers):
    # proxy_hide_header Strict-Transport-Security;
    # proxy_hide_header Content-Security-Policy;
    # proxy_hide_header X-Frame-Options;
    # proxy_hide_header X-Content-Type-Options;
    # proxy_hide_header Referrer-Policy;
    # proxy_hide_header Permissions-Policy;
}

location / {
    try_files $uri $uri/ /index.html;
}
```

> Internal forwarding goes to `127.0.0.1:80` (HTTP). If forced HTTPS redirect is enabled on the API site, it intercepts this forwarding; allow requests originating from `127.0.0.1` or switch to the `https://api.example.com` form instead. By default the backend trusts only loopback proxies via `TRUSTED_PROXIES=127.0.0.1,::1` (`backend/config/trustedproxy.php`), not all private subnets, so `X-Forwarded-Proto` passes `https` through safely under that default.

## 3. User Console: console

```nginx
location / {
    try_files $uri $uri/ /index.html;
}
```

`/vnc/vnc.html` is part of the console build output and is matched directly by `$uri`.

## 4. Admin: admin

```nginx
location / {
    try_files $uri $uri/ /index.html;
}
```

## 5. API: api

Fill the following in full into the "Rewrite" box of the API site:

```nginx
location ^~ /ws/vnc {
    proxy_http_version 1.1;
    proxy_set_header Host              $host;
    proxy_set_header X-Real-IP         $remote_addr;
    proxy_set_header X-Forwarded-For   $remote_addr;
    proxy_set_header X-Forwarded-Proto $scheme;
    proxy_set_header Upgrade           $http_upgrade;
    proxy_set_header Connection        "upgrade";
    proxy_buffering off;
    proxy_read_timeout 3600s;
    proxy_send_timeout 3600s;
    proxy_pass http://127.0.0.1:8100;
}

location / {
    try_files $uri $uri/ /index.php?$query_string;
}
```

When VNC remote control is not enabled in the project, you can delete the entire `location` block for `/ws/vnc` and keep the Laravel fallback rule. The PHP-FPM configuration generated by BaoTa stays unchanged. `/api`, `/uploads`, and `/media` are all handled by Laravel/PHP-FPM on the API site, or the static files are served directly.

> Note: API request paths go directly through PHP-FPM, so Laravel relies on `REMOTE_ADDR`; the `X-Forwarded-*` headers above are used only by the VNC Relay. If you change to reverse proxying the API port, follow the [trusted proxy and source IP contract](../deploy/scheduling.md) (a single-layer trusted proxy resets `X-Forwarded-For` to `$remote_addr`; the application port listens on localhost only; public proxies must not be added to `trustProxies`).

## 6. HTTP and HTTPS

- In an HTTP environment, disable forced HTTPS in BaoTa and set `SESSION_SECURE_COOKIE=false`.
- In an HTTPS environment, enable the certificate and the 80-to-443 redirect on the BaoTa SSL page; set the frontend API base URL to `https://api.example.com/api`, and VNC automatically uses `wss`.
- Within the same environment, the four public domains must all use HTTP or all use HTTPS, to avoid browser mixed content.

## 7. Caching Recommendations

- Serve `index.html` with `Cache-Control: no-cache` (the HTML of the official SEO pages is generated dynamically by Laravel; caching of dynamic responses is controlled by the backend `SEO_CACHE_TTL`).
- Hashed JS, CSS, fonts, and images can be cached long term; compression is handled by BaoTa's global Nginx capability, so there is no need to add module directives to the rewrite rules.
- Do not add `proxy_pass` for `/api`, `/uploads`, `/media`, or `/ws/vnc` back into the user console or admin sites (the SEO forwarding of the official website targets only the public paths listed above).

## 8. SEO Troubleshooting

The official website is a SPA: the bare shell `index.html` carries `noindex, nofollow`, and the body is injected after dynamic rendering by the API site. The following situations therefore leave search engines completely unable to crawl the content:

| Symptom                                                                 | Cause                                                                                                                                                               | Action                                                                                                                                              |
| ----------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------- | --------------------------------------------------------------------------------------------------------------------------------------------------- |
| The crawler gets the empty shell HTML and the source contains `noindex` | The official website rewrite rules were not configured per section 2, so every request falls into `try_files ... /index.html`                                       | Complete the forwarding per section 2 and route `/robots.txt`, `/sitemap.xml`, and the public paths to the API site                                 |
| Requesting `/robots.txt` returns HTML instead of text                   | Same as above: the static fallback swallows that path as well                                                                                                       | Same as above                                                                                                                                       |
| `robots.txt` is fine but the page returns 500                           | The backend fails to fetch the frontend shell: `frontend-user-v3-www/dist/index.html` has not been built yet, or `SEO_FRONTEND_SHELL_URL` points to an invalid path | Build the frontends first, or set `SEO_FRONTEND_SHELL_URL=file:///absolute-path/frontend-user-v3-www/dist/index.html` in the `.env` of the API site |
| The page opens but has no canonical / JSON-LD                           | The path is not registered in `SeoRenderService::resolvePage`, so the backend returns the 404 shell                                                                 | Confirm that the path is a public path; long paths such as purchase pages are not rendered by design                                                |

Self-check commands:

```bash
# Fetch the home page with a crawler UA to check for server-rendered head tags
curl -s -A 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)' https://www.example.com/ | grep -E 'canonical|ld\+json|noindex'
# robots.txt and sitemap.xml must return real content, not the SPA shell
curl -s https://www.example.com/robots.txt | head -3
curl -s https://www.example.com/sitemap.xml | head -c 200
```

## Related Documentation

- [Deployment Guide](../deploy/generic.md): full context for the Nginx configuration.
- [Deployment and Scheduling Guide](../deploy/scheduling.md): scheduling, queue, and trusted proxy contract.

#!/usr/bin/env python3
"""Automated loopback-only staging verification suite for TuraIDC L2 WAF
(Caddy v2.11.9 + OWASP Coraza v3.8.1 + OWASP CRS v4.30.0).

Runs against the isolated loopback staging Caddyfile (127.0.0.1:18440 / 18448 / 18450)
backed by an ephemeral local mock L3 echo server (127.0.0.1:18445).
Verifies BOTH zero false positives on real TuraIDC workflows AND strict blocking of
illegal requests, protocol smuggling, SafeLine /.safeline/ bypasses, and log redaction.
"""

import http.client
import http.server
import json
import os
import secrets
import socket
import ssl
import sys
import threading
import time
import urllib.parse
from pathlib import Path

STAGING_HTTPS_PORT = int(os.environ.get("CORAZA_STAGING_HTTPS_PORT", "18440"))
STAGING_HTTP_PORT = int(os.environ.get("CORAZA_STAGING_HTTP_PORT", "18448"))
STAGING_HEALTH_PORT = int(os.environ.get("CORAZA_STAGING_HEALTH_PORT", "18450"))
MOCK_UPSTREAM_PORT = int(os.environ.get("CORAZA_MOCK_UPSTREAM_PORT", "18445"))
AUDIT_LOG_PATH = Path(os.environ.get("CORAZA_AUDIT_LOG", "/opt/coraza-waf/logs/staging-audit.log"))
PROD_AUDIT_LOG_PATH = Path(os.environ.get("CORAZA_PROD_AUDIT_LOG", "/opt/coraza-waf/logs/audit.log"))
ACCESS_LOG_PATH = Path(os.environ.get("CORAZA_ACCESS_LOG", "/opt/coraza-waf/logs/staging-access.log"))


class EchoHandler(http.server.BaseHTTPRequestHandler):
    def _echo(self):
        length = int(self.headers.get("Content-Length", "0") or "0")
        body = self.rfile.read(length).decode("utf-8", errors="replace") if length > 0 else ""
        payload = {
            "method": self.command,
            "path": self.path,
            "headers": {k.lower(): v for k, v in self.headers.items()},
            "body_len": len(body),
        }
        raw = json.dumps(payload).encode("utf-8")
        self.send_response(200)
        self.send_header("Content-Type", "application/json")
        self.send_header("Content-Length", str(len(raw)))
        self.end_headers()
        self.wfile.write(raw)

    do_GET = _echo
    do_POST = _echo
    do_PUT = _echo
    do_DELETE = _echo
    do_PATCH = _echo
    do_HEAD = _echo
    do_OPTIONS = _echo

    def log_message(self, fmt, *args):
        return


class BoundHTTPSConnection(http.client.HTTPSConnection):
    def __init__(self, host, port, sni_host, source_ip="127.0.0.1", timeout=5):
        ctx = ssl.SSLContext(ssl.PROTOCOL_TLS_CLIENT)
        ctx.check_hostname = False
        ctx.verify_mode = ssl.CERT_NONE
        super().__init__(host, port, timeout=timeout, context=ctx, source_address=(source_ip, 0))
        self._sni_host = sni_host

    def connect(self):
        sock = socket.create_connection((self.host, self.port), self.timeout, self.source_address)
        self.sock = self._context.wrap_socket(sock, server_hostname=self._sni_host)


def https_req(method, path, host="api.example.com", headers=None, body=None, source_ip="127.0.0.2", sni=None):
    hdrs = {"Host": host, "User-Agent": "Mozilla/5.0 TuraIDCStagingTest/1.0", "Accept": "application/json"}
    if headers:
        for k, v in headers.items():
            if v is None:
                hdrs.pop(k, None)
            else:
                hdrs[k] = v
    conn = BoundHTTPSConnection("127.0.0.1", STAGING_HTTPS_PORT, sni_host=(sni or host), source_ip=source_ip)
    try:
        conn.request(method, path, body=body, headers=hdrs)
        resp = conn.getresponse()
        data = resp.read().decode("utf-8", errors="replace")
        return resp.status, dict(resp.getheaders()), data
    finally:
        conn.close()


def http_req(method, path, port, host="api.example.com", headers=None):
    conn = http.client.HTTPConnection("127.0.0.1", port, timeout=5)
    hdrs = {"Host": host}
    if headers:
        hdrs.update(headers)
    try:
        conn.request(method, path, headers=hdrs)
        resp = conn.getresponse()
        data = resp.read().decode("utf-8", errors="replace")
        return resp.status, dict(resp.getheaders()), data
    finally:
        conn.close()


def main():
    server = http.server.ThreadingHTTPServer(("127.0.0.1", MOCK_UPSTREAM_PORT), EchoHandler)
    threading.Thread(target=server.serve_forever, daemon=True).start()

    failures = []
    passed = 0

    def check(name, cond, detail=""):
        nonlocal passed
        if cond:
            passed += 1
            print(f"[PASS] {name}")
        else:
            failures.append((name, detail))
            print(f"[FAIL] {name}: {detail}")

    prod_audit_size_before = PROD_AUDIT_LOG_PATH.stat().st_size if PROD_AUDIT_LOG_PATH.exists() else 0

    try:
        # 1. Health, HTTP->HTTPS redirect & unknown host 421
        st, _, body = http_req("GET", "/healthz", STAGING_HEALTH_PORT, host="127.0.0.1")
        check("healthz 200 ok", st == 200 and body == "ok", f"status={st} body={body!r}")

        st, hdrs, _ = http_req("GET", "/api/health", STAGING_HTTP_PORT, host="api.example.com")
        loc = {k.lower(): v for k, v in hdrs.items()}.get("location", "")
        check("http->https 308 redirect", st == 308 and loc == "https://api.example.com/api/health", f"status={st} loc={loc}")

        st, _, _ = http_req("GET", "/", STAGING_HTTP_PORT, host="evil.example.net")
        check("http unknown host rejected 421", st == 421, f"status={st}")

        st, _, _ = https_req("GET", "/", host="evil.example.net", sni="evil.example.net")
        check("https unknown host rejected 421", st == 421, f"status={st}")

        # 2. Trusted CF real-IP propagation, header scrubbing & anti-spoofing
        st, resp_hdrs, data = https_req(
            "GET",
            "/api/v2/site/home",
            source_ip="127.0.0.2",
            headers={
                "CF-Connecting-IP": "198.51.100.10",
                "X-Forwarded-For": "1.1.1.1, 2.2.2.2",
                "Forwarded": "for=1.1.1.1",
                "True-Client-IP": "1.1.1.1",
                "X-Real-Host": "evil.tld",
                "Client-IP": "1.1.1.1",
            },
        )
        eh = (json.loads(data) if st == 200 else {}).get("headers", {})
        resp_hdrs_lower = {k.lower(): v for k, v in resp_hdrs.items()}
        check(
            "trusted CF IP sets X-Real-IP/XFF and strips spoofable headers",
            st == 200
            and eh.get("host") == "api.example.com"
            and eh.get("x-real-ip") == "198.51.100.10"
            and eh.get("x-forwarded-for") == "198.51.100.10"
            and eh.get("x-forwarded-proto") == "https"
            and not any(k in eh for k in ("cf-connecting-ip", "true-client-ip", "forwarded", "x-real-host", "client-ip")),
            f"status={st} headers={eh}",
        )
        check(
            "HTTPS response includes conditional HSTS header",
            "max-age=31536000" in resp_hdrs_lower.get("strict-transport-security", ""),
            f"hsts={resp_hdrs_lower.get('strict-transport-security', '')!r}",
        )

        st, _, data = https_req(
            "GET",
            "/api/v2/site/home",
            source_ip="127.0.0.1",
            headers={"CF-Connecting-IP": "203.0.113.99", "X-Real-IP": "203.0.113.99"},
        )
        eh = (json.loads(data) if st == 200 else {}).get("headers", {})
        check(
            "untrusted direct peer forged CF-Connecting-IP overwritten with 127.0.0.1",
            st == 200 and eh.get("x-real-ip") == "127.0.0.1",
            f"status={st} headers={eh}",
        )

        # 3. Positive (zero-FP) TuraIDC workflows
        cookie_probe_nonce = f"ckprobe-{secrets.token_hex(6)}"
        for label, method, host, path, hdrs, body in [
            ("REST PUT client password with oldPassword/newPassword/confirmPassword special chars", "PUT", "api.example.com", "/api/v2/client/password", {"Content-Type": "application/json"}, json.dumps({"oldPassword": "Old'Pass<1>;|../--", "newPassword": "New'Pass<2>;|../--", "confirmPassword": "New'Pass<2>;|../--"})),
            ("REST PATCH admin product status", "PATCH", "api.example.com", "/api/v2/admin/products/42/status", {"Content-Type": "application/json"}, json.dumps({"status": 1})),
            ("REST DELETE client api key", "DELETE", "api.example.com", "/api/v2/client/api-keys/7", {}, None),
            ("Admin settings analytics_head_code script", "POST", "api.example.com", "/api/v2/admin/settings", {"Content-Type": "application/json"}, json.dumps({"group": "basic", "settings": {"analytics_head_code": "<script defer src=\"https://analytics.example.com/script.js\"></script>"}})),
            ("Admin settings external URLs & icons", "POST", "api.example.com", "/api/v2/admin/settings", {"Content-Type": "application/json"}, json.dumps({"group": "basic", "settings": {"icp_record_url": "https://beian.miit.gov.cn/", "support_group_link": "https://t.me/example", "client_console_icon": "https://cdn.example.net/console.svg"}})),
            ("Admin payment-methods external https icon", "PUT", "api.example.com", "/api/v2/admin/payment-methods/1", {"Content-Type": "application/json"}, json.dumps({"name": "Alipay", "icon": "https://cdn.example.net/pay/alipay.svg"})),
            ("Admin integration-plugins channels config.api_endpoint", "POST", "api.example.com", "/api/v2/admin/integration-plugins/epay/channels", {"Content-Type": "application/json"}, json.dumps({"name": "Default", "config": {"api_endpoint": "https://pay.example.net/api/v2", "ticket_hostname": "https://tickets.example.net"}})),
            ("Admin integration-plugins config server_address & api_base", "POST", "api.example.com", "/api/v2/admin/integration-plugins/zjmf_finance/config", {"Content-Type": "application/json"}, json.dumps({"config": {"server_address": "https://upstream.example.net", "api_base": "https://api.upstream.example.net"}})),
            ("Admin oauth-providers client_secret RCE chars & external icon", "POST", "api.example.com", "/api/v2/admin/oauth-providers", {"Content-Type": "application/json"}, json.dumps({"code": "oidc-demo", "client_secret": "sec;cat /etc/passwd|id", "icon": "https://cdn.example.net/oauth.svg", "auth_url": "https://idp.example.net/authorize"})),
            ("Admin suppliers upstream_binding.base_url & website", "POST", "api.example.com", "/api/v2/admin/suppliers", {"Content-Type": "application/json"}, json.dumps({"name": "Upstream", "website": "https://upstream.example.net", "upstream_binding": {"base_url": "https://api.upstream.example.net"}})),
            ("Dynamic OAuth slug horizon not blocked by anchored framework rules", "GET", "api.example.com", "/api/v2/client/auth/social/oauth/horizon/start", {}, None),
            ("Dynamic plugin slug phpunit-demo not blocked by anchored framework rules", "GET", "api.example.com", "/api/v2/admin/integration-plugins/phpunit-demo", {}, None),
            ("Admin ticket pre-reply rich HTML", "POST", "api.example.com", "/api/v2/admin/ticket-pre-reply-settings", {"Content-Type": "application/json"}, json.dumps({"enabled": True, "content": "<!DOCTYPE html><p><b>Hello</b></p>", "upstream_content": "<p>Sync reply</p>"})),
            ("Admin log summaries description_keyword SQL trace", "GET", "api.example.com", "/api/v2/admin/log-summaries/operation?description_keyword=" + urllib.parse.quote("' UNION SELECT 1--"), {}, None),
            ("Client ticket reply with SQL error snippet", "POST", "api.example.com", "/api/v2/client/tickets/10/replies", {"Content-Type": "application/json"}, json.dumps({"content": "Error: SELECT * FROM users WHERE id = '1' OR '1'='1'"})),
            ("Payment callback GET without Accept / empty UA", "GET", "api.example.com", "/api/v2/client/payment/notify/epay?pid=1001&trade_no=T1&out_trade_no=O1&money=9.90&trade_status=TRADE_SUCCESS&sign=abc+def/123==&sign_type=RSA", {"Accept": None, "User-Agent": ""}, None),
            ("ZJMF upstream login without Accept / empty UA", "POST", "api.example.com", "/api/v2/zjmf/zjmf_api_login", {"Accept": None, "User-Agent": "", "Content-Type": "application/x-www-form-urlencoded"}, "username=partner&password=" + urllib.parse.quote("Str0ng'Pass;--")),
            ("AI skill SKILL.md allowed", "GET", "api.example.com", "/api/v2/site/ai-skill/cloud/SKILL.md", {}, None),
            ("SafeLine sl-session cookie excluded", "GET", "api.example.com", "/api/v2/site/products", {"Cookie": "sl-session=eyJ0eXAiOiJKV1QiLCJhbGciOiJIUzI1NiJ9.select+1+union+select--"}, None),
            ("Client rainbow social bind-redirect cross-subdomain URL allowed", "POST", "api.example.com", "/api/v2/client/auth/social/qq/bind-redirect", {"Content-Type": "application/json"}, json.dumps({"redirect_uri": "https://console.example.com/client/profile"})),
            ("TuraIDC __Host-tura_client_session_v1 & XSRF-TOKEN cookies excluded", "GET", "api.example.com", f"/api/v2/site/products/{cookie_probe_nonce}", {"Cookie": "__Host-tura_client_session_v1=eyJpdiI6IjEyMzQ1Njc4OTAxMjM0NTYiLCJ2YWx1ZSI6ImFiYy0tZGVmJTJCJTJGJTNEIn0%3D--==; XSRF-TOKEN=eyJpdiI6Ijk4NzY1NDMyMTAxMjM0NTYiLCJtYWMiOiJhYmMtLWRlZiU3QiU3RCJ9--=="}, None),
            ("SafeLine challenge verify passes L2", "POST", "www.example.com", "/.safeline/challenge/v2/verify", {"Content-Type": "application/json"}, '{"token":"<challenge>"}'),
            ("Normal GET on www/console/admin allowed", "GET", "www.example.com", "/products/cloud-server/1/2/3", {}, None),
        ]:
            h = {"CF-Connecting-IP": "198.51.100.10"}
            h.update(hdrs)
            st, _, out = https_req(method, path, host=host, headers=h, body=body)
            check(label, st == 200, f"status={st} body={out[:120]}")

        # 4. Negative (high-confidence blocking) tests
        for label, method, host, path, hdrs, body, expected in [
            ("Read-only www rejects POST /", "POST", "www.example.com", "/", {"Content-Type": "application/json"}, '{"a":1}', (405,)),
            ("Read-only console rejects PUT /", "PUT", "console.example.com", "/", {"Content-Type": "application/json"}, '{"a":1}', (405,)),
            ("Read-only admin rejects DELETE /", "DELETE", "admin.example.com", "/", {}, None, (405,)),
            ("Alipay notify rejects GET (POST only)", "GET", "api.example.com", "/api/v2/client/payment/alipay/notify", {}, None, (405,)),
            ("Alipay notify rejects percent-encoded GET /not%69fy (405)", "GET", "api.example.com", "/api/v2/client/payment/alipay/not%69fy", {}, None, (405,)),
            ("Payment notify rejects DELETE", "DELETE", "api.example.com", "/api/v2/client/payment/notify/epay", {}, None, (405,)),
            ("Missing Content-Type >1MiB on media-files rejected 413", "POST", "api.example.com", "/api/v2/admin/media-files", {}, "x" * (1100 * 1024), (413,)),
            ("SafeLine challenge verify >64KB rejected 413 on www", "POST", "www.example.com", "/.safeline/challenge/v2/verify", {"Content-Type": "application/json"}, '{"token":"' + ("a" * 70000) + '"}', (413,)),
            ("SafeLine challenge verify >64KB rejected 413 on api", "POST", "api.example.com", "/.safeline/challenge/v2/verify", {"Content-Type": "application/json"}, '{"token":"' + ("a" * 70000) + '"}', (413,)),
            ("ZJMF upstream SQLi still blocked (no ruleEngine=Off)", "GET", "api.example.com", "/api/v2/zjmf/cart/all?id=1%20UNION%20SELECT%20user(),database()--", {}, None, (403,)),
            ("Client ticket RCE still blocked", "POST", "api.example.com", "/api/v2/client/tickets/10/replies", {"Content-Type": "application/json"}, json.dumps({"content": "; cat /etc/passwd"}), (403,)),
            ("HTTPoxy Proxy header rejected 400", "GET", "api.example.com", "/api/v2/site/home", {"Proxy": "http://evil.tld:8080"}, None, (400, 403)),
            ("Leading-space query param ?%20id=1 rejected 400", "GET", "api.example.com", "/api/v2/site/products?%20id=1", {}, None, (400,)),
            ("Double-encoded /%252eenv rejected 400", "GET", "api.example.com", "/%252eenv", {}, None, (400, 403)),
            ("Dotfile /.env blocked 403", "GET", "api.example.com", "/.env", {}, None, (403,)),
            ("Git /.git?a=1 blocked 403", "GET", "api.example.com", "/.git?a=1", {}, None, (403,)),
            ("Laravel /_ignition/execute-solution blocked 403", "POST", "api.example.com", "/_ignition/execute-solution", {"Content-Type": "application/json"}, '{}', (403,)),
            ("Direct PHP /uploads/shell.php blocked 404", "GET", "api.example.com", "/uploads/shell.php", {}, None, (404,)),
            ("Internal API /api/internal blocked 404", "GET", "api.example.com", "/api/internal", {}, None, (404,)),
            ("Internal API /api/internal/v1/vnc/tickets/resolve blocked 404", "POST", "api.example.com", "/api/internal/v1/vnc/tickets/resolve", {"Content-Type": "application/json"}, '{"ticket":"x"}', (404,)),
            ("Direct front controller /index.php blocked 404", "GET", "api.example.com", "/index.php", {}, None, (404,)),
            ("Direct front controller /index.php/api/internal/v1/ops/flush-ip-ban blocked 404", "POST", "api.example.com", "/index.php/api/internal/v1/ops/flush-ip-ban", {"Content-Type": "application/json"}, '{}', (404,)),
            ("Static www source map .map blocked 404", "GET", "www.example.com", "/assets/index.js.map", {}, None, (404,)),
            ("Static console source map .map.gz blocked 404", "GET", "console.example.com", "/assets/index.js.map.gz", {}, None, (404,)),
            ("Static admin source map .map.br blocked 404", "GET", "admin.example.com", "/assets/index.js.map.br", {}, None, (404,)),
            ("ThinkPHP ?s=invokefunction blocked 403", "GET", "api.example.com", "/index.php?s=/index/\\think\\app/invokefunction", {}, None, (400, 403)),
            ("SafeLine /.safeline/../api/v2/site/products bypass blocked", "GET", "api.example.com", "/.safeline/../api/v2/site/products?id=1%20UNION%20SELECT%201--", {}, None, (400, 403)),
            ("Non-multipart >1MiB JSON rejected 413", "POST", "api.example.com", "/api/v2/site/products/1/quote", {"Content-Type": "application/json"}, '{"a":"' + ("x" * 1100000) + '"}', (413,)),
            ("Spoofed multipart without boundary >1MiB rejected 413", "POST", "api.example.com", "/api/v2/client/tickets/upload-images", {"Content-Type": "multipart/form-data"}, "x" * 1100000, (413,)),
            ("Unknown cookie SQLi still blocked 403", "GET", "api.example.com", "/api/v2/site/products", {"Cookie": "evil=1' UNION SELECT 1,2,3--"}, None, (403,)),
        ]:
            h = {"CF-Connecting-IP": "198.51.100.10"}
            h.update(hdrs)
            st, _, out = https_req(method, path, host=host, headers=h, body=body)
            check(label, st in expected, f"status={st} expected={expected} body={out[:120]}")

        # Legacy /admin0419 plain 404 without WAF fingerprint
        st, _, body_404 = https_req("GET", "/admin0419/login", host="api.example.com", headers={"CF-Connecting-IP": "198.51.100.10"})
        check("legacy /admin0419 plain 404 without WAF fingerprint", st == 404 and "security policy" not in body_404, f"status={st} body={body_404!r}")

        # Positive multipart upload with parentheses in filename ("screenshot (1).png") and RFC charset param (>1MiB)
        boundary = "----TuraIDCBoundary7MA4YWxkTrZu0gW"
        mp_paren_body = (
            f"--{boundary}\r\n"
            'Content-Disposition: form-data; name="file"; filename="screenshot (1).png"\r\n'
            "Content-Type: image/png\r\n\r\n"
            "PNGDATA\r\n"
            f"--{boundary}--\r\n"
        )
        st, _, _ = https_req(
            "POST",
            "/api/v2/client/tickets/upload-images",
            host="api.example.com",
            headers={"CF-Connecting-IP": "198.51.100.10", "Content-Type": f"multipart/form-data; boundary={boundary}"},
            body=mp_paren_body,
        )
        check("positive multipart upload filename 'screenshot (1).png' allowed 200", st == 200, f"status={st}")

        mp_rfc_body = (
            f"--{boundary}\r\n"
            'Content-Disposition: form-data; name="file"; filename="reconcile.csv"\r\n'
            "Content-Type: text/csv\r\n\r\n"
            + ("a,b,c\n" * 200000)
            + f"\r\n--{boundary}--\r\n"
        )
        st, _, _ = https_req(
            "POST",
            "/api/v2/admin/finance/reconciliations",
            host="api.example.com",
            headers={
                "CF-Connecting-IP": "198.51.100.10",
                "Content-Type": f"multipart/form-data; charset=utf-8; boundary={boundary}",
            },
            body=mp_rfc_body,
        )
        check("RFC multipart with charset param before boundary (>1MiB) allowed 200", st == 200, f"status={st}")

        # Malicious multipart upload filename (.php double extension & $() command substitution)
        mp_body = (
            f"--{boundary}\r\n"
            'Content-Disposition: form-data; name="file"; filename="avatar.php.jpg"\r\n'
            "Content-Type: image/jpeg\r\n\r\n"
            "JFIF\r\n"
            f"--{boundary}--\r\n"
        )
        st, _, _ = https_req(
            "POST",
            "/api/v2/client/tickets/upload-images",
            host="api.example.com",
            headers={"CF-Connecting-IP": "198.51.100.10", "Content-Type": f"multipart/form-data; boundary={boundary}"},
            body=mp_body,
        )
        check("malicious multipart .php double-extension filename blocked 403", st == 403, f"status={st}")

        mp_cmdsub_body = (
            f"--{boundary}\r\n"
            'Content-Disposition: form-data; name="file"; filename="$(id).png"\r\n'
            "Content-Type: image/png\r\n\r\n"
            "PNGDATA\r\n"
            f"--{boundary}--\r\n"
        )
        st, _, _ = https_req(
            "POST",
            "/api/v2/client/tickets/upload-images",
            host="api.example.com",
            headers={"CF-Connecting-IP": "198.51.100.10", "Content-Type": f"multipart/form-data; boundary={boundary}"},
            body=mp_cmdsub_body,
        )
        check("malicious multipart $(id) command-substitution filename blocked 403", st == 403, f"status={st}")

        # Chunked >1MiB JSON without Content-Length rejected 413
        conn = BoundHTTPSConnection("127.0.0.1", STAGING_HTTPS_PORT, sni_host="api.example.com", source_ip="127.0.0.2")
        try:
            conn.putrequest("POST", "/api/v2/site/products/1/quote", skip_host=True, skip_accept_encoding=True)
            conn.putheader("Host", "api.example.com")
            conn.putheader("User-Agent", "Mozilla/5.0 TuraIDCStagingTest/1.0")
            conn.putheader("Accept", "application/json")
            conn.putheader("CF-Connecting-IP", "198.51.100.10")
            conn.putheader("Content-Type", "application/json")
            conn.putheader("Transfer-Encoding", "chunked")
            conn.endheaders()
            full_payload = b'{"a":"' + (b"x" * 1100000) + b'"}'
            try:
                for off in range(0, len(full_payload), 65536):
                    part = full_payload[off : off + 65536]
                    conn.send(f"{len(part):x}\r\n".encode() + part + b"\r\n")
                conn.send(b"0\r\n\r\n")
            except (BrokenPipeError, ConnectionResetError):
                pass
            resp = conn.getresponse()
            _ = resp.read()
            check("chunked >1MiB JSON rejected 413", resp.status == 413, f"status={resp.status}")
        finally:
            conn.close()

        # Duplicate Content-Type header rejected 400
        conn = BoundHTTPSConnection("127.0.0.1", STAGING_HTTPS_PORT, sni_host="api.example.com", source_ip="127.0.0.2")
        try:
            conn.putrequest("POST", "/api/v2/site/products/1/quote", skip_host=True, skip_accept_encoding=True)
            conn.putheader("Host", "api.example.com")
            conn.putheader("User-Agent", "Mozilla/5.0 TuraIDCStagingTest/1.0")
            conn.putheader("Accept", "application/json")
            conn.putheader("CF-Connecting-IP", "198.51.100.10")
            conn.putheader("Content-Type", "application/json")
            conn.putheader("Content-Type", "multipart/form-data; boundary=x")
            raw_dup = b'{"a":1}'
            conn.putheader("Content-Length", str(len(raw_dup)))
            conn.endheaders()
            conn.send(raw_dup)
            resp = conn.getresponse()
            _ = resp.read()
            check("duplicate Content-Type header rejected 400", resp.status == 400, f"status={resp.status}")
        finally:
            conn.close()

        # 5. Log redaction verification (runtime-generated canaries per run)
        canary_url_token = f"canary-tok-{secrets.token_hex(8)}"
        canary_url_code = f"canary-code-{secrets.token_hex(8)}"
        canary_bearer = f"canary-bearer-{secrets.token_hex(8)}"
        canary_csrf = f"canary-csrf-{secrets.token_hex(8)}"
        canary_cookie = f"canary-cookie-{secrets.token_hex(8)}"
        canary_login_secret = f"CanaryPass!{secrets.token_hex(8)}"
        login_payload = {
            "username": "attacker' UNION SELECT 1--",
            "password": canary_login_secret,
        }
        st, _, _ = https_req(
            "POST",
            f"/api/v2/client/login?token={canary_url_token}&code={canary_url_code}",
            host="api.example.com",
            headers={
                "CF-Connecting-IP": "198.51.100.10",
                "Content-Type": "application/json",
                "Authorization": f"Bearer {canary_bearer}",
                "X-Csrf-Token": canary_csrf,
                "Cookie": f"__Host-tura_client_session_v1={canary_cookie}",
            },
            body=json.dumps(login_payload),
        )
        check("SQLi in username on /api/v2/client/login still blocked 403", st == 403, f"status={st}")

        time.sleep(0.5)
        if AUDIT_LOG_PATH.exists():
            audit_text = AUDIT_LOG_PATH.read_text(encoding="utf-8", errors="replace")
            lines = [ln for ln in audit_text.splitlines() if ln.strip()]
            valid_json = bool(lines) and all(json.loads(ln).get("transaction") for ln in lines[-5:])
            no_secrets = (
                canary_bearer not in audit_text
                and canary_cookie not in audit_text
                and canary_login_secret not in audit_text
            )
            cookie_probe_fp = False
            for ln in lines:
                if cookie_probe_nonce not in ln:
                    continue
                entry = json.loads(ln)
                msgs = entry.get("messages") or (entry.get("transaction") or {}).get("messages") or []
                for msg in msgs:
                    rule_id = int(
                        (msg.get("data") or {}).get("id")
                        or (msg.get("details") or {}).get("ruleId")
                        or (msg.get("rule") or {}).get("id")
                        or 0
                    )
                    if rule_id in (942430, 942431, 942432, 942440):
                        cookie_probe_fp = True
            check("staging-audit.log has no 942430/942440 FP on __Host-tura_client_session_v1 & XSRF-TOKEN", not cookie_probe_fp)
            check("staging-audit.log contains valid JSON entries", valid_json, f"lines={len(lines)}")
            check("staging-audit.log redacts credentials on blocked login", no_secrets)
            prod_audit_size_after = PROD_AUDIT_LOG_PATH.stat().st_size if PROD_AUDIT_LOG_PATH.exists() else 0
            check("staging test did not touch production audit.log", prod_audit_size_after == prod_audit_size_before)
        else:
            check("staging-audit.log exists", False, f"missing {AUDIT_LOG_PATH}")

        if ACCESS_LOG_PATH.exists():
            acc_text = ACCESS_LOG_PATH.read_text(encoding="utf-8", errors="replace")
            no_acc_secrets = (
                canary_bearer not in acc_text
                and canary_csrf not in acc_text
                and canary_cookie not in acc_text
                and canary_url_token not in acc_text
                and canary_url_code not in acc_text
            )
            check("staging-access.log redacts auth/csrf/cookie and query secrets", no_acc_secrets)
        else:
            check("staging-access.log exists", False, f"missing {ACCESS_LOG_PATH}")
    finally:
        server.shutdown()

    print(f"\nSUMMARY: {passed} passed, {len(failures)} failed")
    if failures:
        for name, detail in failures:
            print(f"  - {name}: {detail}")
        sys.exit(1)


if __name__ == "__main__":
    main()

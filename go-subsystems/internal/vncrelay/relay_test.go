package vncrelay

import (
	"bytes"
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"log/slog"
	"net"
	"net/http"
	"net/http/httptest"
	"strconv"
	"strings"
	"sync"
	"sync/atomic"
	"testing"
	"time"

	"github.com/caokai674/TuraIDC/go-subsystems/pkg/internalauth"
	"github.com/caokai674/TuraIDC/go-subsystems/pkg/logx"
	"github.com/coder/websocket"
)

const testSharedSecret = "test-vnc-relay-shared-secret-32b"

func newTestLogger() *slog.Logger {
	return logx.NewLogger(io.Discard, slog.LevelDebug)
}

func hostPortOf(t *testing.T, rawURL string) (string, int) {
	t.Helper()
	trimmed := strings.TrimPrefix(strings.TrimPrefix(rawURL, "http://"), "https://")
	host, portStr, err := net.SplitHostPort(trimmed)
	if err != nil {
		t.Fatalf("SplitHostPort(%q): %v", rawURL, err)
	}
	port, err := strconv.Atoi(portStr)
	if err != nil {
		t.Fatalf("Atoi(%q): %v", portStr, err)
	}
	return host, port
}

func TestConfigAndServer_FailClosedOnEmptySecret(t *testing.T) {
	t.Parallel()

	_, err := LoadConfig(nil, func(string) (string, bool) { return "", false })
	if !errors.Is(err, ErrEmptyInternalSecret) {
		t.Fatalf("LoadConfig without secret = %v, want ErrEmptyInternalSecret", err)
	}

	_, err = LoadConfig(nil, func(key string) (string, bool) {
		if key == "VNC_RELAY_INTERNAL_SECRET" {
			return "   ", true
		}
		return "", false
	})
	if !errors.Is(err, ErrEmptyInternalSecret) {
		t.Fatalf("LoadConfig with whitespace secret = %v, want ErrEmptyInternalSecret", err)
	}

	cfg := DefaultConfig()
	cfg.InternalSecret = ""
	if _, err := NewServer(cfg, newTestLogger()); !errors.Is(err, ErrEmptyInternalSecret) {
		t.Fatalf("NewServer without secret = %v, want ErrEmptyInternalSecret", err)
	}

	// Verify explicit empty VNC_RELAY_METRICS_ADDR disables metrics while unset keeps default.
	cfgDisabled, err := LoadConfig(nil, func(key string) (string, bool) {
		switch key {
		case "VNC_RELAY_INTERNAL_SECRET":
			return testSharedSecret, true
		case "VNC_RELAY_METRICS_ADDR":
			return "", true
		default:
			return "", false
		}
	})
	if err != nil {
		t.Fatalf("LoadConfig with disabled metrics failed: %v", err)
	}
	if cfgDisabled.MetricsAddr != "" {
		t.Fatalf("expected empty MetricsAddr when VNC_RELAY_METRICS_ADDR='', got %q", cfgDisabled.MetricsAddr)
	}

	// Verify fallback to INTERNAL_SUBSYSTEM_SECRET when VNC_RELAY_INTERNAL_SECRET is unset or empty.
	cfgFallback, err := LoadConfig(nil, func(key string) (string, bool) {
		if key == "INTERNAL_SUBSYSTEM_SECRET" {
			return "fallback-shared-secret", true
		}
		return "", false
	})
	if err != nil {
		t.Fatalf("LoadConfig with INTERNAL_SUBSYSTEM_SECRET fallback failed: %v", err)
	}
	if cfgFallback.InternalSecret != "fallback-shared-secret" {
		t.Fatalf("InternalSecret = %q, want fallback-shared-secret", cfgFallback.InternalSecret)
	}

	// Verify fallback also triggers when VNC_RELAY_INTERNAL_SECRET is explicitly empty/whitespace.
	cfgFallbackEmpty, err := LoadConfig(nil, func(key string) (string, bool) {
		switch key {
		case "VNC_RELAY_INTERNAL_SECRET":
			return "   ", true
		case "INTERNAL_SUBSYSTEM_SECRET":
			return "fallback-from-empty", true
		default:
			return "", false
		}
	})
	if err != nil {
		t.Fatalf("LoadConfig fallback on empty VNC_RELAY_INTERNAL_SECRET failed: %v", err)
	}
	if cfgFallbackEmpty.InternalSecret != "fallback-from-empty" {
		t.Fatalf("InternalSecret = %q, want fallback-from-empty", cfgFallbackEmpty.InternalSecret)
	}

	// Verify VNC_RELAY_INTERNAL_SECRET takes precedence over INTERNAL_SUBSYSTEM_SECRET.
	cfgPrimary, err := LoadConfig(nil, func(key string) (string, bool) {
		switch key {
		case "VNC_RELAY_INTERNAL_SECRET":
			return "primary-vnc-secret", true
		case "INTERNAL_SUBSYSTEM_SECRET":
			return "fallback-shared-secret", true
		default:
			return "", false
		}
	})
	if err != nil {
		t.Fatalf("LoadConfig with both secrets failed: %v", err)
	}
	if cfgPrimary.InternalSecret != "primary-vnc-secret" {
		t.Fatalf("InternalSecret = %q, want primary-vnc-secret", cfgPrimary.InternalSecret)
	}

	// Verify fail-closed when both secrets are whitespace/empty.
	_, err = LoadConfig(nil, func(key string) (string, bool) {
		switch key {
		case "VNC_RELAY_INTERNAL_SECRET", "INTERNAL_SUBSYSTEM_SECRET":
			return "  ", true
		default:
			return "", false
		}
	})
	if !errors.Is(err, ErrEmptyInternalSecret) {
		t.Fatalf("LoadConfig with both whitespace secrets = %v, want ErrEmptyInternalSecret", err)
	}

	// Verify VNC_RELAY_CONNECT_TIMEOUT fallback when VNC_RELAY_HANDSHAKE_TIMEOUT is unset.
	cfgConnectFallback, err := LoadConfig(nil, func(key string) (string, bool) {
		switch key {
		case "VNC_RELAY_INTERNAL_SECRET":
			return testSharedSecret, true
		case "VNC_RELAY_CONNECT_TIMEOUT":
			return "22s", true
		default:
			return "", false
		}
	})
	if err != nil {
		t.Fatalf("LoadConfig with VNC_RELAY_CONNECT_TIMEOUT fallback failed: %v", err)
	}
	if cfgConnectFallback.HandshakeTimeout != 22*time.Second {
		t.Fatalf("HandshakeTimeout = %s, want 22s", cfgConnectFallback.HandshakeTimeout)
	}

	// Verify VNC_RELAY_HANDSHAKE_TIMEOUT takes precedence over VNC_RELAY_CONNECT_TIMEOUT.
	cfgHandshakePrimary, err := LoadConfig(nil, func(key string) (string, bool) {
		switch key {
		case "VNC_RELAY_INTERNAL_SECRET":
			return testSharedSecret, true
		case "VNC_RELAY_HANDSHAKE_TIMEOUT":
			return "12s", true
		case "VNC_RELAY_CONNECT_TIMEOUT":
			return "22s", true
		default:
			return "", false
		}
	})
	if err != nil {
		t.Fatalf("LoadConfig with both timeout env vars failed: %v", err)
	}
	if cfgHandshakePrimary.HandshakeTimeout != 12*time.Second {
		t.Fatalf("HandshakeTimeout = %s, want 12s", cfgHandshakePrimary.HandshakeTimeout)
	}
}

func TestOriginNormalization(t *testing.T) {
	t.Parallel()

	if got := NormalizeOrigin("HTTPS://Console.Example.COM:443/path"); got != "https://console.example.com" {
		t.Fatalf("NormalizeOrigin default https port = %q", got)
	}
	if got := NormalizeOrigin("http://Console.Example.COM:80"); got != "http://console.example.com" {
		t.Fatalf("NormalizeOrigin default http port = %q", got)
	}
	if got := NormalizeOrigin("https://console.example.com:8443"); got != "https://console.example.com:8443" {
		t.Fatalf("NormalizeOrigin non-default port = %q", got)
	}
	if !IsAllowedOrigin("https://CONSOLE.example.com:443", "https://console.example.com", "") {
		t.Fatalf("expected normalized matching origins to be allowed")
	}
	if IsAllowedOrigin("https://evil.example.com", "https://console.example.com", "") {
		t.Fatalf("expected mismatched origin to be rejected")
	}
	if IsAllowedOrigin("", "", "https://console.example.com") {
		t.Fatalf("expected missing client origin to be rejected when default origin is configured")
	}
	if IsAllowedOrigin("https://evil.example.com", "", "") {
		t.Fatalf("expected fail-closed rejection when both allowedOrigin and defaultOrigin are empty")
	}
	if IsAllowedOrigin("", "", "") {
		t.Fatalf("expected fail-closed rejection when all origins are empty")
	}
}

func TestRelay_EndToEndBidirectionalBinaryForwarding(t *testing.T) {
	t.Parallel()

	verifier, err := internalauth.NewSigner(testSharedSecret)
	if err != nil {
		t.Fatalf("NewSigner: %v", err)
	}

	var gotUpstreamOrigin atomic.Value
	var gotUpstreamSubproto atomic.Value

	// Mock upstream VNC websockify server: pushes RFB handshake, then echoes binary frames reversed.
	upstreamSrv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if r.URL.Path != "/websockify" || r.URL.Query().Get("token") != "upstream-ticket" {
			http.NotFound(w, r)
			return
		}
		gotUpstreamOrigin.Store(r.Header.Get("Origin"))
		gotUpstreamSubproto.Store(r.Header.Get("Sec-WebSocket-Protocol"))

		conn, err := websocket.Accept(w, r, &websocket.AcceptOptions{
			Subprotocols:       []string{"binary"},
			InsecureSkipVerify: true,
		})
		if err != nil {
			return
		}
		defer func() { _ = conn.CloseNow() }()

		ctx := r.Context()
		// Send initial RFB banner so first-frame watchdog disarms.
		if err := conn.Write(ctx, websocket.MessageBinary, []byte("RFB 003.008\n")); err != nil {
			return
		}
		// Read client binary message and echo back with prefix.
		msgType, payload, err := conn.Read(ctx)
		if err != nil {
			return
		}
		reply := append([]byte("ECHO:"), payload...)
		_ = conn.Write(ctx, msgType, reply)
		// Wait until client closes.
		_, _, _ = conn.Read(ctx)
	}))
	defer upstreamSrv.Close()

	upHost, upPort := hostPortOf(t, upstreamSrv.URL)

	// Mock Laravel internal control-plane API verifying HMAC-SHA256 headers.
	apiSrv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		body, _ := io.ReadAll(r.Body)
		if err := verifier.VerifyRequest(r, body); err != nil {
			http.Error(w, "invalid hmac: "+err.Error(), http.StatusUnauthorized)
			return
		}
		if r.URL.Path != consumeEndpoint {
			http.NotFound(w, r)
			return
		}
		var req struct {
			Token  string `json:"token"`
			Origin string `json:"origin"`
		}
		if err := json.Unmarshal(body, &req); err != nil {
			http.Error(w, "bad json", http.StatusBadRequest)
			return
		}
		if req.Token != "valid-relay-token-123456" {
			http.Error(w, "not found", http.StatusNotFound)
			return
		}
		w.Header().Set("Content-Type", "application/json")
		_ = json.NewEncoder(w).Encode(map[string]any{
			"code": 0,
			"data": map[string]any{
				"host":           upHost,
				"port":           upPort,
				"path":           "/websockify?token=upstream-ticket",
				"encrypt":        "0",
				"origin":         "https://upstream.example.com",
				"service_id":     12,
				"allowed_origin": "https://console.example.com",
			},
		})
	}))
	defer apiSrv.Close()

	cfg := DefaultConfig()
	cfg.InternalAPIBase = apiSrv.URL
	cfg.InternalSecret = testSharedSecret
	cfg.AllowPrivateUpstream = true
	cfg.AllowInsecureWS = true
	cfg.FirstFrameTimeout = 5 * time.Second
	cfg.IdleTimeout = 10 * time.Second

	relaySrv, err := NewServer(cfg, newTestLogger())
	if err != nil {
		t.Fatalf("NewServer: %v", err)
	}
	defer relaySrv.CloseSessions()

	edgeHTTP := httptest.NewServer(relaySrv.Handler())
	defer edgeHTTP.Close()

	wsURL := "ws" + strings.TrimPrefix(edgeHTTP.URL, "http") + "/ws/vnc?token=valid-relay-token-123456"
	ctx, cancel := context.WithTimeout(context.Background(), 5*time.Second)
	defer cancel()

	clientConn, resp, err := websocket.Dial(ctx, wsURL, &websocket.DialOptions{
		HTTPHeader: http.Header{
			"Origin": []string{"https://console.example.com:443"},
		},
		Subprotocols: []string{"binary"},
	})
	if err != nil {
		t.Fatalf("client websocket.Dial failed: %v (resp=%v)", err, resp)
	}
	defer func() { _ = clientConn.CloseNow() }()

	if clientConn.Subprotocol() != "binary" {
		t.Fatalf("negotiated subprotocol = %q, want binary", clientConn.Subprotocol())
	}

	// Receive RFB banner from upstream.
	msgType, banner, err := clientConn.Read(ctx)
	if err != nil {
		t.Fatalf("read banner failed: %v", err)
	}
	if msgType != websocket.MessageBinary || string(banner) != "RFB 003.008\n" {
		t.Fatalf("unexpected banner: type=%v data=%q", msgType, banner)
	}

	// Send binary frame client -> upstream -> echoed back.
	clientPayload := []byte{0x01, 0x02, 0x03, 0xff, 0xfe}
	if err := clientConn.Write(ctx, websocket.MessageBinary, clientPayload); err != nil {
		t.Fatalf("client write failed: %v", err)
	}

	msgType, echoed, err := clientConn.Read(ctx)
	if err != nil {
		t.Fatalf("read echo failed: %v", err)
	}
	wantEcho := append([]byte("ECHO:"), clientPayload...)
	if msgType != websocket.MessageBinary || !bytes.Equal(echoed, wantEcho) {
		t.Fatalf("unexpected echo: type=%v data=%x want=%x", msgType, echoed, wantEcho)
	}

	if err := clientConn.Close(websocket.StatusNormalClosure, "done"); err != nil {
		t.Fatalf("client close failed: %v", err)
	}

	if got := gotUpstreamOrigin.Load(); got != "https://upstream.example.com" {
		t.Fatalf("upstream Origin header = %v, want https://upstream.example.com", got)
	}
	if got := gotUpstreamSubproto.Load(); got != "binary" {
		t.Fatalf("upstream Sec-WebSocket-Protocol = %v, want binary", got)
	}

	// Wait briefly for relay session cleanup and verify metrics.
	deadline := time.Now().Add(2 * time.Second)
	for relaySrv.Metrics().ActiveConnections() != 0 && time.Now().Before(deadline) {
		time.Sleep(10 * time.Millisecond)
	}
	if active := relaySrv.Metrics().ActiveConnections(); active != 0 {
		t.Fatalf("ActiveConnections = %d, want 0", active)
	}
	if total := relaySrv.Metrics().TotalConnections(); total != 1 {
		t.Fatalf("TotalConnections = %d, want 1", total)
	}
	if got := relaySrv.Metrics().BytesClientToUpstream(); got != uint64(len(clientPayload)) {
		t.Fatalf("BytesClientToUpstream = %d, want %d", got, len(clientPayload))
	}
	if got := relaySrv.Metrics().BytesUpstreamToClient(); got != uint64(len(banner)+len(wantEcho)) {
		t.Fatalf("BytesUpstreamToClient = %d, want %d", got, len(banner)+len(wantEcho))
	}
}

func TestRelay_FirstFrameTimeoutReturns1011(t *testing.T) {
	t.Parallel()

	// Silent upstream: completes WebSocket 101 handshake, then sends zero bytes.
	silentUpstream := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		conn, err := websocket.Accept(w, r, &websocket.AcceptOptions{InsecureSkipVerify: true})
		if err != nil {
			return
		}
		defer func() { _ = conn.CloseNow() }()
		_, _, _ = conn.Read(r.Context())
	}))
	defer silentUpstream.Close()

	upHost, upPort := hostPortOf(t, silentUpstream.URL)

	apiSrv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		w.Header().Set("Content-Type", "application/json")
		_ = json.NewEncoder(w).Encode(map[string]any{
			"code": 0,
			"data": map[string]any{
				"host":           upHost,
				"port":           upPort,
				"path":           "/websockify",
				"encrypt":        "0",
				"allowed_origin": "https://console.example.com",
			},
		})
	}))
	defer apiSrv.Close()

	cfg := DefaultConfig()
	cfg.InternalAPIBase = apiSrv.URL
	cfg.InternalSecret = testSharedSecret
	cfg.AllowPrivateUpstream = true
	cfg.AllowInsecureWS = true
	cfg.FirstFrameTimeout = 200 * time.Millisecond
	cfg.IdleTimeout = 5 * time.Second

	relaySrv, err := NewServer(cfg, newTestLogger())
	if err != nil {
		t.Fatalf("NewServer: %v", err)
	}
	defer relaySrv.CloseSessions()

	edgeHTTP := httptest.NewServer(relaySrv.Handler())
	defer edgeHTTP.Close()

	ctx, cancel := context.WithTimeout(context.Background(), 3*time.Second)
	defer cancel()

	wsURL := "ws" + strings.TrimPrefix(edgeHTTP.URL, "http") + "/ws/vnc?token=silent-upstream-token"
	clientConn, _, err := websocket.Dial(ctx, wsURL, &websocket.DialOptions{
		HTTPHeader: http.Header{"Origin": []string{"https://console.example.com"}},
	})
	if err != nil {
		t.Fatalf("client dial failed: %v", err)
	}
	defer func() { _ = clientConn.CloseNow() }()

	_, _, err = clientConn.Read(ctx)
	if err == nil {
		t.Fatalf("expected close error on silent upstream")
	}
	if status := websocket.CloseStatus(err); status != websocket.StatusInternalError {
		t.Fatalf("close status = %v, want %v (1011); err=%v", status, websocket.StatusInternalError, err)
	}
	if got := relaySrv.Metrics().FirstFrameTimeouts(); got != 1 {
		t.Fatalf("FirstFrameTimeouts = %d, want 1", got)
	}
}

func TestRelay_UpstreamFailureTriggersSingleRefreshAndReconnect(t *testing.T) {
	t.Parallel()

	verifier, _ := internalauth.NewSigner(testSharedSecret)

	// Working upstream only accepts /websockify?ticket=fresh.
	upstreamSrv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if r.URL.Query().Get("ticket") != "fresh" {
			http.Error(w, "stale upstream ticket", http.StatusGone)
			return
		}
		conn, err := websocket.Accept(w, r, &websocket.AcceptOptions{InsecureSkipVerify: true})
		if err != nil {
			return
		}
		defer func() { _ = conn.CloseNow() }()
		_ = conn.Write(r.Context(), websocket.MessageBinary, []byte("RFB 003.008\n"))
		_, _, _ = conn.Read(r.Context())
	}))
	defer upstreamSrv.Close()

	upHost, upPort := hostPortOf(t, upstreamSrv.URL)

	var refreshCalls atomic.Int32
	var receivedRefreshParams atomic.Value

	apiSrv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		body, _ := io.ReadAll(r.Body)
		if err := verifier.VerifyRequest(r, body); err != nil {
			http.Error(w, "bad hmac", http.StatusUnauthorized)
			return
		}
		w.Header().Set("Content-Type", "application/json")
		switch r.URL.Path {
		case consumeEndpoint:
			_ = json.NewEncoder(w).Encode(map[string]any{
				"code": 0,
				"data": map[string]any{
					"host":           upHost,
					"port":           upPort,
					"path":           "/websockify?ticket=stale",
					"encrypt":        "0",
					"allowed_origin": "https://console.example.com",
					"service_id":     42,
					"vendor":         "proxmox",
				},
			})
		case refreshEndpoint:
			refreshCalls.Add(1)
			receivedRefreshParams.Store(string(body))
			_ = json.NewEncoder(w).Encode(map[string]any{
				"code": 0,
				"data": map[string]any{
					"host":           upHost,
					"port":           upPort,
					"path":           "/websockify?ticket=fresh",
					"encrypt":        "0",
					"allowed_origin": "https://console.example.com",
					"service_id":     42,
					"vendor":         "proxmox",
				},
			})
		default:
			http.NotFound(w, r)
		}
	}))
	defer apiSrv.Close()

	cfg := DefaultConfig()
	cfg.InternalAPIBase = apiSrv.URL
	cfg.InternalSecret = testSharedSecret
	cfg.AllowPrivateUpstream = true
	cfg.AllowInsecureWS = true

	relaySrv, err := NewServer(cfg, newTestLogger())
	if err != nil {
		t.Fatalf("NewServer: %v", err)
	}
	defer relaySrv.CloseSessions()

	edgeHTTP := httptest.NewServer(relaySrv.Handler())
	defer edgeHTTP.Close()

	ctx, cancel := context.WithTimeout(context.Background(), 5*time.Second)
	defer cancel()

	wsURL := "ws" + strings.TrimPrefix(edgeHTTP.URL, "http") + "/ws/vnc?token=refresh-test-token"
	clientConn, _, err := websocket.Dial(ctx, wsURL, &websocket.DialOptions{
		HTTPHeader: http.Header{"Origin": []string{"https://console.example.com"}},
	})
	if err != nil {
		t.Fatalf("expected reconnect after refresh to succeed, got: %v", err)
	}
	defer func() { _ = clientConn.CloseNow() }()

	_, data, err := clientConn.Read(ctx)
	if err != nil {
		t.Fatalf("read after refresh failed: %v", err)
	}
	if string(data) != "RFB 003.008\n" {
		t.Fatalf("unexpected banner: %q", data)
	}
	_ = clientConn.Close(websocket.StatusNormalClosure, "ok")

	if calls := refreshCalls.Load(); calls != 1 {
		t.Fatalf("refresh calls = %d, want 1", calls)
	}
	if payload, _ := receivedRefreshParams.Load().(string); !strings.Contains(payload, `"vendor":"proxmox"`) {
		t.Fatalf("expected refresh request to preserve original params including extra fields, got: %s", payload)
	}
	if got := relaySrv.Metrics().UpstreamRefreshes(); got != 1 {
		t.Fatalf("UpstreamRefreshes metric = %d, want 1", got)
	}
}

func TestRelay_OriginAndTokenRejections(t *testing.T) {
	t.Parallel()

	apiSrv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		var req struct {
			Token  string `json:"token"`
			Origin string `json:"origin"`
		}
		_ = json.NewDecoder(r.Body).Decode(&req)
		switch req.Token {
		case "forbidden-origin":
			http.Error(w, "forbidden", http.StatusForbidden)
		case "expired-token-1234":
			http.Error(w, "gone", http.StatusGone)
		case "invalid-token-1234":
			http.Error(w, "unprocessable", http.StatusUnprocessableEntity)
		case "defense-in-depth-origin":
			w.Header().Set("Content-Type", "application/json")
			_ = json.NewEncoder(w).Encode(map[string]any{
				"code": 0,
				"data": map[string]any{
					"host":           "8.8.8.8",
					"port":           5900,
					"path":           "/websockify",
					"encrypt":        "0",
					"allowed_origin": "https://console.turaidc.com",
				},
			})
		default:
			http.Error(w, "internal error", http.StatusInternalServerError)
		}
	}))
	defer apiSrv.Close()

	cfg := DefaultConfig()
	cfg.InternalAPIBase = apiSrv.URL
	cfg.InternalSecret = testSharedSecret

	relaySrv, err := NewServer(cfg, newTestLogger())
	if err != nil {
		t.Fatalf("NewServer: %v", err)
	}
	edgeHTTP := httptest.NewServer(relaySrv.Handler())
	defer edgeHTTP.Close()

	tests := []struct {
		name       string
		path       string
		origin     string
		wantStatus int
	}{
		{"missing token", "/ws/vnc", "https://console.turaidc.com", http.StatusBadRequest},
		{"laravel 403 origin", "/ws/vnc?token=forbidden-origin", "https://evil.example.com", http.StatusForbidden},
		{"laravel 410 expired", "/ws/vnc?token=expired-token-1234", "https://console.turaidc.com", http.StatusGone},
		{"laravel 422 invalid", "/ws/vnc?token=invalid-token-1234", "https://console.turaidc.com", http.StatusBadRequest},
		{"go defense-in-depth origin mismatch", "/ws/vnc?token=defense-in-depth-origin", "https://attacker.example.com", http.StatusForbidden},
		{"laravel 500 maps to 502", "/ws/vnc?token=server-err-123456", "https://console.turaidc.com", http.StatusBadGateway},
		{"wrong path returns 404", "/other", "", http.StatusNotFound},
	}

	for _, tc := range tests {
		tc := tc
		t.Run(tc.name, func(t *testing.T) {
			req, _ := http.NewRequest(http.MethodGet, edgeHTTP.URL+tc.path, nil)
			req.Header.Set("Upgrade", "websocket")
			req.Header.Set("Sec-WebSocket-Key", "dGhlIHNhbXBsZSBub25jZQ==")
			if tc.origin != "" {
				req.Header.Set("Origin", tc.origin)
			}
			resp, err := http.DefaultClient.Do(req)
			if err != nil {
				t.Fatalf("HTTP request failed: %v", err)
			}
			_ = resp.Body.Close()
			if resp.StatusCode != tc.wantStatus {
				t.Fatalf("status = %d, want %d", resp.StatusCode, tc.wantStatus)
			}
		})
	}
}

func TestRelay_RejectsNonWebSocketUpgradeBeforeConsumingToken(t *testing.T) {
	t.Parallel()

	var consumeCalls atomic.Int32
	apiSrv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		consumeCalls.Add(1)
		http.Error(w, "should not be called", http.StatusInternalServerError)
	}))
	defer apiSrv.Close()

	cfg := DefaultConfig()
	cfg.InternalAPIBase = apiSrv.URL
	cfg.InternalSecret = testSharedSecret

	relaySrv, err := NewServer(cfg, newTestLogger())
	if err != nil {
		t.Fatalf("NewServer: %v", err)
	}
	edgeHTTP := httptest.NewServer(relaySrv.Handler())
	defer edgeHTTP.Close()

	cases := []struct {
		name    string
		upgrade string
		wsKey   string
	}{
		{"plain http get without upgrade", "", ""},
		{"wrong upgrade protocol", "h2c", "dGhlIHNhbXBsZSBub25jZQ=="},
		{"missing Sec-WebSocket-Key", "websocket", ""},
		{"whitespace Sec-WebSocket-Key", "websocket", "   "},
	}

	for _, tc := range cases {
		req, _ := http.NewRequest(http.MethodGet, edgeHTTP.URL+"/ws/vnc?token=single-use-secret-token", nil)
		if tc.upgrade != "" {
			req.Header.Set("Upgrade", tc.upgrade)
		}
		if tc.wsKey != "" {
			req.Header.Set("Sec-WebSocket-Key", tc.wsKey)
		}
		resp, err := http.DefaultClient.Do(req)
		if err != nil {
			t.Fatalf("%s: request failed: %v", tc.name, err)
		}
		_ = resp.Body.Close()
		if resp.StatusCode != http.StatusBadRequest {
			t.Fatalf("%s: status = %d, want 400", tc.name, resp.StatusCode)
		}
	}
	if calls := consumeCalls.Load(); calls != 0 {
		t.Fatalf("Consume was called %d times for non-WebSocket requests, want 0", calls)
	}
}

func TestRelay_SSRFBlocksPrivateUpstreamByDefault(t *testing.T) {
	t.Parallel()

	var upstreamHit atomic.Bool
	upstreamSrv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		upstreamHit.Store(true)
		http.Error(w, "should never be reached", http.StatusTeapot)
	}))
	defer upstreamSrv.Close()

	upHost, upPort := hostPortOf(t, upstreamSrv.URL)

	apiSrv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		w.Header().Set("Content-Type", "application/json")
		_ = json.NewEncoder(w).Encode(map[string]any{
			"code": 0,
			"data": map[string]any{
				"host":           upHost, // 127.0.0.1
				"port":           upPort,
				"path":           "/websockify",
				"encrypt":        "0",
				"allowed_origin": "https://console.example.com",
			},
		})
	}))
	defer apiSrv.Close()

	cfg := DefaultConfig()
	cfg.InternalAPIBase = apiSrv.URL
	cfg.InternalSecret = testSharedSecret
	cfg.AllowPrivateUpstream = false // Strict SSRF protection enabled (default).
	cfg.AllowInsecureWS = true       // Isolate SSRF assertion from ws:// rejection.

	relaySrv, err := NewServer(cfg, newTestLogger())
	if err != nil {
		t.Fatalf("NewServer: %v", err)
	}
	edgeHTTP := httptest.NewServer(relaySrv.Handler())
	defer edgeHTTP.Close()

	req, _ := http.NewRequest(http.MethodGet, edgeHTTP.URL+"/ws/vnc?token=ssrf-probe-token", nil)
	req.Header.Set("Upgrade", "websocket")
	req.Header.Set("Sec-WebSocket-Key", "dGhlIHNhbXBsZSBub25jZQ==")
	req.Header.Set("Origin", "https://console.example.com")
	resp, err := http.DefaultClient.Do(req)
	if err != nil {
		t.Fatalf("HTTP request failed: %v", err)
	}
	_ = resp.Body.Close()

	if resp.StatusCode != http.StatusBadGateway {
		t.Fatalf("status = %d, want 502", resp.StatusCode)
	}
	if upstreamHit.Load() {
		t.Fatalf("SSRF guard failed: loopback upstream was contacted")
	}
}

func TestRelay_MaxConnectionsAndIdleTimeout(t *testing.T) {
	t.Parallel()

	upstreamSrv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		conn, err := websocket.Accept(w, r, &websocket.AcceptOptions{InsecureSkipVerify: true})
		if err != nil {
			return
		}
		defer func() { _ = conn.CloseNow() }()
		_ = conn.Write(r.Context(), websocket.MessageBinary, []byte("RFB 003.008\n"))
		_, _, _ = conn.Read(r.Context())
	}))
	defer upstreamSrv.Close()

	upHost, upPort := hostPortOf(t, upstreamSrv.URL)

	apiSrv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		w.Header().Set("Content-Type", "application/json")
		_ = json.NewEncoder(w).Encode(map[string]any{
			"code": 0,
			"data": map[string]any{
				"host":           upHost,
				"port":           upPort,
				"path":           "/websockify",
				"encrypt":        "0",
				"allowed_origin": "https://console.example.com",
			},
		})
	}))
	defer apiSrv.Close()

	cfg := DefaultConfig()
	cfg.InternalAPIBase = apiSrv.URL
	cfg.InternalSecret = testSharedSecret
	cfg.AllowPrivateUpstream = true
	cfg.AllowInsecureWS = true
	cfg.MaxConnections = 1
	cfg.FirstFrameTimeout = 2 * time.Second
	cfg.IdleTimeout = 250 * time.Millisecond

	relaySrv, err := NewServer(cfg, newTestLogger())
	if err != nil {
		t.Fatalf("NewServer: %v", err)
	}
	defer relaySrv.CloseSessions()

	edgeHTTP := httptest.NewServer(relaySrv.Handler())
	defer edgeHTTP.Close()

	ctx, cancel := context.WithTimeout(context.Background(), 3*time.Second)
	defer cancel()

	wsURL := "ws" + strings.TrimPrefix(edgeHTTP.URL, "http") + "/ws/vnc?token=conn-limit-token"
	conn1, _, err := websocket.Dial(ctx, wsURL, &websocket.DialOptions{
		HTTPHeader: http.Header{"Origin": []string{"https://console.example.com"}},
	})
	if err != nil {
		t.Fatalf("first dial failed: %v", err)
	}
	defer func() { _ = conn1.CloseNow() }()

	// Read first frame so session is fully active.
	if _, _, err := conn1.Read(ctx); err != nil {
		t.Fatalf("first frame read failed: %v", err)
	}

	// Second WebSocket upgrade connection must be rejected with 503 while first is active.
	req2, _ := http.NewRequest(http.MethodGet, edgeHTTP.URL+"/ws/vnc?token=conn-limit-token-2", nil)
	req2.Header.Set("Upgrade", "websocket")
	req2.Header.Set("Sec-WebSocket-Key", "dGhlIHNhbXBsZSBub25jZQ==")
	req2.Header.Set("Origin", "https://console.example.com")
	resp, err := http.DefaultClient.Do(req2)
	if err != nil {
		t.Fatalf("second request failed: %v", err)
	}
	_ = resp.Body.Close()
	if resp.StatusCode != http.StatusServiceUnavailable {
		t.Fatalf("second connection status = %d, want 503", resp.StatusCode)
	}

	// Wait for idle timeout to close conn1 gracefully with 1000.
	_, _, err = conn1.Read(ctx)
	if err == nil {
		t.Fatalf("expected idle timeout close error")
	}
	if status := websocket.CloseStatus(err); status != websocket.StatusNormalClosure {
		t.Fatalf("idle close status = %v, want 1000 (StatusNormalClosure); err=%v", status, err)
	}
}

type syncLogBuf struct {
	mu  sync.Mutex
	buf bytes.Buffer
}

func (b *syncLogBuf) Write(p []byte) (int, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	return b.buf.Write(p)
}

func (b *syncLogBuf) String() string {
	b.mu.Lock()
	defer b.mu.Unlock()
	return b.buf.String()
}

func TestRelay_SanitizesUpstreamCredentialsInErrorLogs(t *testing.T) {
	t.Parallel()

	// Closed listener so dialing fails with *url.Error containing the full upstream URL.
	ln, err := net.Listen("tcp", "127.0.0.1:0")
	if err != nil {
		t.Fatalf("net.Listen: %v", err)
	}
	closedAddr := ln.Addr().(*net.TCPAddr)
	_ = ln.Close()

	apiSrv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		w.Header().Set("Content-Type", "application/json")
		_ = json.NewEncoder(w).Encode(map[string]any{
			"code": 0,
			"data": map[string]any{
				"host":           "127.0.0.1",
				"port":           closedAddr.Port,
				"path":           "/websockify?password=TopSecretVncPass&ticket=Ticket999#fragSecret",
				"encrypt":        "0",
				"allowed_origin": "https://console.example.com",
				"service_id":     77,
			},
		})
	}))
	defer apiSrv.Close()

	var logs syncLogBuf
	cfg := DefaultConfig()
	cfg.InternalAPIBase = apiSrv.URL
	cfg.InternalSecret = testSharedSecret
	cfg.AllowPrivateUpstream = true
	cfg.AllowInsecureWS = true
	cfg.HandshakeTimeout = 2 * time.Second

	relaySrv, err := NewServer(cfg, logx.NewLogger(&logs, slog.LevelDebug))
	if err != nil {
		t.Fatalf("NewServer: %v", err)
	}
	edgeHTTP := httptest.NewServer(relaySrv.Handler())
	defer edgeHTTP.Close()

	req, _ := http.NewRequest(http.MethodGet, edgeHTTP.URL+"/ws/vnc?token=log-sanitize-token", nil)
	req.Header.Set("Upgrade", "websocket")
	req.Header.Set("Sec-WebSocket-Key", "dGhlIHNhbXBsZSBub25jZQ==")
	req.Header.Set("Origin", "https://console.example.com")
	resp, err := http.DefaultClient.Do(req)
	if err != nil {
		t.Fatalf("request failed: %v", err)
	}
	_ = resp.Body.Close()
	if resp.StatusCode != http.StatusBadGateway {
		t.Fatalf("status = %d, want 502", resp.StatusCode)
	}

	logged := logs.String()
	for _, secret := range []string{"TopSecretVncPass", "Ticket999", "fragSecret", "password=", "ticket="} {
		if strings.Contains(logged, secret) {
			t.Fatalf("sensitive string %q leaked into logs:\n%s", secret, logged)
		}
	}
	if !strings.Contains(logged, "/websockify") {
		t.Fatalf("expected sanitized path /websockify in logs:\n%s", logged)
	}
}

func TestRelay_DisablesHTTPRedirects(t *testing.T) {
	t.Parallel()

	// 1. InternalClient must never follow HTTP redirects.
	var internalRedirectTargetHit atomic.Bool
	internalSrv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if r.URL.Path == "/redirected" {
			internalRedirectTargetHit.Store(true)
			w.WriteHeader(http.StatusOK)
			return
		}
		http.Redirect(w, r, "/redirected", http.StatusFound)
	}))
	defer internalSrv.Close()

	client, err := NewInternalClient(internalSrv.URL, testSharedSecret, 2*time.Second)
	if err != nil {
		t.Fatalf("NewInternalClient: %v", err)
	}
	defer client.CloseIdleConnections()

	if _, err := client.Consume(context.Background(), "tok", "https://console.example.com"); err == nil {
		t.Fatalf("expected Consume to reject 302 redirect response")
	}
	if internalRedirectTargetHit.Load() {
		t.Fatalf("InternalClient followed HTTP redirect")
	}

	// 2. Upstream WebSocket dial must never follow HTTP redirects.
	var upstreamRedirectTargetHit atomic.Bool
	upstreamSrv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if r.URL.Path == "/redirected-ws" {
			upstreamRedirectTargetHit.Store(true)
			w.WriteHeader(http.StatusOK)
			return
		}
		http.Redirect(w, r, "/redirected-ws", http.StatusFound)
	}))
	defer upstreamSrv.Close()

	upHost, upPort := hostPortOf(t, upstreamSrv.URL)
	apiSrv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		w.Header().Set("Content-Type", "application/json")
		_ = json.NewEncoder(w).Encode(map[string]any{
			"code": 0,
			"data": map[string]any{
				"host":           upHost,
				"port":           upPort,
				"path":           "/websockify",
				"encrypt":        "0",
				"allowed_origin": "https://console.example.com",
			},
		})
	}))
	defer apiSrv.Close()

	cfg := DefaultConfig()
	cfg.InternalAPIBase = apiSrv.URL
	cfg.InternalSecret = testSharedSecret
	cfg.AllowPrivateUpstream = true
	cfg.AllowInsecureWS = true
	relaySrv, err := NewServer(cfg, newTestLogger())
	if err != nil {
		t.Fatalf("NewServer: %v", err)
	}
	edgeHTTP := httptest.NewServer(relaySrv.Handler())
	defer edgeHTTP.Close()

	req, _ := http.NewRequest(http.MethodGet, edgeHTTP.URL+"/ws/vnc?token=redirect-test-token", nil)
	req.Header.Set("Upgrade", "websocket")
	req.Header.Set("Sec-WebSocket-Key", "dGhlIHNhbXBsZSBub25jZQ==")
	req.Header.Set("Origin", "https://console.example.com")
	resp, err := http.DefaultClient.Do(req)
	if err != nil {
		t.Fatalf("request failed: %v", err)
	}
	_ = resp.Body.Close()
	if resp.StatusCode != http.StatusBadGateway {
		t.Fatalf("status = %d, want 502 on upstream redirect", resp.StatusCode)
	}
	if upstreamRedirectTargetHit.Load() {
		t.Fatalf("upstreamHTTPClient followed HTTP redirect")
	}
}

func TestRelay_WriteTimeoutBoundsAndGracefulShutdownNoRace(t *testing.T) {
	t.Parallel()

	// Verify writeTimeout() is independent of 300s IdleTimeout and clamped to [5s, 15s].
	cfg := DefaultConfig()
	cfg.InternalSecret = testSharedSecret
	cfg.IdleTimeout = 300 * time.Second
	cfg.HandshakeTimeout = 30 * time.Second
	srvHigh, err := NewServer(cfg, newTestLogger())
	if err != nil {
		t.Fatalf("NewServer: %v", err)
	}
	if got := srvHigh.writeTimeout(); got != 15*time.Second {
		t.Fatalf("writeTimeout() with 30s handshake = %s, want 15s", got)
	}
	cfg.HandshakeTimeout = 2 * time.Second
	srvLow, err := NewServer(cfg, newTestLogger())
	if err != nil {
		t.Fatalf("NewServer: %v", err)
	}
	if got := srvLow.writeTimeout(); got != 5*time.Second {
		t.Fatalf("writeTimeout() with 2s handshake = %s, want 5s", got)
	}

	// End-to-end concurrent handshakes + active sessions during Run() shutdown under -race.
	upstreamSrv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		conn, err := websocket.Accept(w, r, &websocket.AcceptOptions{InsecureSkipVerify: true})
		if err != nil {
			return
		}
		defer func() { _ = conn.CloseNow() }()
		_ = conn.Write(r.Context(), websocket.MessageBinary, []byte("RFB 003.008\n"))
		_, _, _ = conn.Read(r.Context())
	}))
	defer upstreamSrv.Close()

	upHost, upPort := hostPortOf(t, upstreamSrv.URL)
	apiSrv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		time.Sleep(15 * time.Millisecond)
		w.Header().Set("Content-Type", "application/json")
		_ = json.NewEncoder(w).Encode(map[string]any{
			"code": 0,
			"data": map[string]any{
				"host":           upHost,
				"port":           upPort,
				"path":           "/websockify",
				"encrypt":        "0",
				"allowed_origin": "https://console.example.com",
			},
		})
	}))
	defer apiSrv.Close()

	ln, err := net.Listen("tcp", "127.0.0.1:0")
	if err != nil {
		t.Fatalf("net.Listen: %v", err)
	}
	freePort := ln.Addr().(*net.TCPAddr).Port
	_ = ln.Close()

	runCfg := DefaultConfig()
	runCfg.Host = "127.0.0.1"
	runCfg.Port = freePort
	runCfg.MetricsAddr = ""
	runCfg.InternalAPIBase = apiSrv.URL
	runCfg.InternalSecret = testSharedSecret
	runCfg.AllowPrivateUpstream = true
	runCfg.AllowInsecureWS = true
	runCfg.ShutdownTimeout = 2 * time.Second

	relaySrv, err := NewServer(runCfg, newTestLogger())
	if err != nil {
		t.Fatalf("NewServer: %v", err)
	}
	relaySrv.writeTimeoutOverride = 200 * time.Millisecond
	relaySrv.closeTimeoutOverride = 200 * time.Millisecond

	runCtx, runCancel := context.WithCancel(context.Background())
	runErrCh := make(chan error, 1)
	go func() {
		runErrCh <- relaySrv.Run(runCtx)
	}()

	wsURL := fmt.Sprintf("ws://127.0.0.1:%d/ws/vnc?token=shutdown-race-token", freePort)

	// Wait for server to accept its first connection.
	var firstConn *websocket.Conn
	deadline := time.Now().Add(3 * time.Second)
	for time.Now().Before(deadline) {
		dCtx, dCancel := context.WithTimeout(context.Background(), 300*time.Millisecond)
		c, _, dialErr := websocket.Dial(dCtx, wsURL, &websocket.DialOptions{
			HTTPHeader: http.Header{"Origin": []string{"https://console.example.com"}},
		})
		dCancel()
		if dialErr == nil {
			firstConn = c
			break
		}
		time.Sleep(20 * time.Millisecond)
	}
	if firstConn == nil {
		runCancel()
		t.Fatalf("failed to connect to relay server on port %d", freePort)
	}
	defer func() { _ = firstConn.CloseNow() }()

	// Fire concurrent handshakes right as shutdown begins to stress WaitGroup Add/Wait gating.
	var dialWg sync.WaitGroup
	for i := 0; i < 8; i++ {
		dialWg.Add(1)
		go func() {
			defer dialWg.Done()
			dCtx, dCancel := context.WithTimeout(context.Background(), 500*time.Millisecond)
			defer dCancel()
			if c, _, err := websocket.Dial(dCtx, wsURL, &websocket.DialOptions{
				HTTPHeader: http.Header{"Origin": []string{"https://console.example.com"}},
			}); err == nil {
				_, _, _ = c.Read(dCtx)
				_ = c.CloseNow()
			}
		}()
	}

	time.Sleep(10 * time.Millisecond)
	runCancel()

	select {
	case err := <-runErrCh:
		if err != nil {
			t.Fatalf("Run returned unexpected error: %v", err)
		}
	case <-time.After(4 * time.Second):
		t.Fatalf("relay Run() hung on graceful shutdown")
	}
	dialWg.Wait()

	if active := relaySrv.Metrics().ActiveConnections(); active != 0 {
		t.Fatalf("ActiveConnections after shutdown = %d, want 0", active)
	}
}

func TestRelay_UnresponsiveClientBoundedCloseReleasesSlot(t *testing.T) {
	t.Parallel()

	// Upstream sends initial RFB frame then immediately closes, while client never reads or answers Close.
	upstreamSrv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		conn, err := websocket.Accept(w, r, &websocket.AcceptOptions{InsecureSkipVerify: true})
		if err != nil {
			return
		}
		defer func() { _ = conn.CloseNow() }()
		_ = conn.Write(r.Context(), websocket.MessageBinary, []byte("RFB 003.008\n"))
		time.Sleep(30 * time.Millisecond)
		_ = conn.Close(websocket.StatusNormalClosure, "upstream done")
	}))
	defer upstreamSrv.Close()

	upHost, upPort := hostPortOf(t, upstreamSrv.URL)
	apiSrv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		w.Header().Set("Content-Type", "application/json")
		_ = json.NewEncoder(w).Encode(map[string]any{
			"code": 0,
			"data": map[string]any{
				"host":           upHost,
				"port":           upPort,
				"path":           "/websockify",
				"encrypt":        "0",
				"allowed_origin": "https://console.example.com",
			},
		})
	}))
	defer apiSrv.Close()

	cfg := DefaultConfig()
	cfg.InternalAPIBase = apiSrv.URL
	cfg.InternalSecret = testSharedSecret
	cfg.AllowPrivateUpstream = true
	cfg.AllowInsecureWS = true
	cfg.MaxConnections = 1
	cfg.IdleTimeout = 300 * time.Second

	relaySrv, err := NewServer(cfg, newTestLogger())
	if err != nil {
		t.Fatalf("NewServer: %v", err)
	}
	relaySrv.writeTimeoutOverride = 150 * time.Millisecond
	relaySrv.closeTimeoutOverride = 150 * time.Millisecond
	defer relaySrv.CloseSessions()

	edgeHTTP := httptest.NewServer(relaySrv.Handler())
	defer edgeHTTP.Close()

	wsURL := "ws" + strings.TrimPrefix(edgeHTTP.URL, "http") + "/ws/vnc?token=stuck-client-token"
	dialCtx, dialCancel := context.WithTimeout(context.Background(), 2*time.Second)
	defer dialCancel()

	// Connect client and intentionally NEVER call Read() so it never replies to the Close frame.
	stuckClient, _, err := websocket.Dial(dialCtx, wsURL, &websocket.DialOptions{
		HTTPHeader: http.Header{"Origin": []string{"https://console.example.com"}},
	})
	if err != nil {
		t.Fatalf("dial failed: %v", err)
	}
	defer func() { _ = stuckClient.CloseNow() }()

	// Despite 300s IdleTimeout and an unresponsive client, relay must release ActiveConnections
	// and connSlots within bounded closeTimeout (<< 2s).
	start := time.Now()
	deadline := start.Add(2 * time.Second)
	for relaySrv.Metrics().ActiveConnections() != 0 && time.Now().Before(deadline) {
		time.Sleep(20 * time.Millisecond)
	}
	if active := relaySrv.Metrics().ActiveConnections(); active != 0 {
		t.Fatalf("ActiveConnections = %d after %s; unresponsive client leaked relay slot", active, time.Since(start))
	}
}

func TestRelay_FastRejectMalformedTokensAndPerIPRateLimit(t *testing.T) {
	t.Parallel()

	var consumeCalls atomic.Int32
	apiSrv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		consumeCalls.Add(1)
		http.Error(w, "not found", http.StatusGone)
	}))
	defer apiSrv.Close()

	cfg := DefaultConfig()
	cfg.InternalAPIBase = apiSrv.URL
	cfg.InternalSecret = testSharedSecret

	relaySrv, err := NewServer(cfg, newTestLogger())
	if err != nil {
		t.Fatalf("NewServer: %v", err)
	}
	// Deterministic small burst/map size limiter for fast unit testing.
	now := time.Date(2026, 12, 26, 12, 0, 0, 0, time.UTC)
	relaySrv.consumeLimiter = newConsumeRateLimiter(0.1, 2, 3, time.Minute, func() time.Time { return now })

	edgeHTTP := httptest.NewServer(relaySrv.Handler())
	defer edgeHTTP.Close()

	// 1. Malformed tokens must be fast-rejected (400) before calling /consume or burning rate-limit quota.
	malformedTokens := []string{
		"short",
		"15-chars-length",
		"contains space in token",
		"../etc/passwd-123456",
		"bad$char!token-123456",
		strings.Repeat("a", 129),
	}
	for _, tok := range malformedTokens {
		req, _ := http.NewRequest(http.MethodGet, edgeHTTP.URL+"/ws/vnc", nil)
		q := req.URL.Query()
		q.Set("token", tok)
		req.URL.RawQuery = q.Encode()
		req.Header.Set("Upgrade", "websocket")
		req.Header.Set("Sec-WebSocket-Key", "dGhlIHNhbXBsZSBub25jZQ==")
		req.Header.Set("X-Real-IP", "203.0.113.10")

		resp, err := http.DefaultClient.Do(req)
		if err != nil {
			t.Fatalf("malformed token %q request failed: %v", tok, err)
		}
		_ = resp.Body.Close()
		if resp.StatusCode != http.StatusBadRequest {
			t.Fatalf("malformed token %q status = %d, want 400", tok, resp.StatusCode)
		}
	}
	if calls := consumeCalls.Load(); calls != 0 {
		t.Fatalf("Consume called %d times for malformed tokens, want 0", calls)
	}

	// 2. Well-formed bogus tokens from same client IP hit burst limit=2, then get 429 before Consume.
	validShapeToken := strings.Repeat("a1", 24) // 48-char hex matching Laravel bin2hex(random_bytes(24))
	for i := 0; i < 3; i++ {
		req, _ := http.NewRequest(http.MethodGet, edgeHTTP.URL+"/ws/vnc?token="+validShapeToken, nil)
		req.Header.Set("Upgrade", "websocket")
		req.Header.Set("Sec-WebSocket-Key", "dGhlIHNhbXBsZSBub25jZQ==")
		req.Header.Set("X-Real-IP", "203.0.113.10")
		resp, err := http.DefaultClient.Do(req)
		if err != nil {
			t.Fatalf("attempt %d failed: %v", i, err)
		}
		_ = resp.Body.Close()
		if i < 2 && resp.StatusCode != http.StatusGone {
			t.Fatalf("attempt %d status = %d, want 410", i, resp.StatusCode)
		}
		if i == 2 && resp.StatusCode != http.StatusTooManyRequests {
			t.Fatalf("attempt %d status = %d, want 429", i, resp.StatusCode)
		}
	}
	if calls := consumeCalls.Load(); calls != 2 {
		t.Fatalf("Consume called %d times, want 2 (3rd request must be throttled before Consume)", calls)
	}

	// 3. Different client IP is unaffected and map stays bounded at maxEntries=3.
	for _, ip := range []string{"203.0.113.11", "203.0.113.12", "203.0.113.13"} {
		req, _ := http.NewRequest(http.MethodGet, edgeHTTP.URL+"/ws/vnc?token="+validShapeToken, nil)
		req.Header.Set("Upgrade", "websocket")
		req.Header.Set("Sec-WebSocket-Key", "dGhlIHNhbXBsZSBub25jZQ==")
		req.Header.Set("X-Real-IP", ip)
		resp, err := http.DefaultClient.Do(req)
		if err != nil {
			t.Fatalf("ip %s request failed: %v", ip, err)
		}
		_ = resp.Body.Close()
		if resp.StatusCode != http.StatusGone {
			t.Fatalf("ip %s status = %d, want 410", ip, resp.StatusCode)
		}
	}
	relaySrv.consumeLimiter.mu.Lock()
	mapLen := len(relaySrv.consumeLimiter.buckets)
	relaySrv.consumeLimiter.mu.Unlock()
	if mapLen > 3 {
		t.Fatalf("consumeLimiter bucket map grew to %d, exceeded maxEntries=3", mapLen)
	}
}

func TestRelay_UpstreamTCPDropBeforeFirstFrameDelivers1011(t *testing.T) {
	t.Parallel()

	// Upstream accepts WebSocket then abruptly drops the raw TCP connection before sending any frame.
	dropUpstream := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		conn, err := websocket.Accept(w, r, &websocket.AcceptOptions{InsecureSkipVerify: true})
		if err != nil {
			return
		}
		_ = conn.CloseNow()
	}))
	defer dropUpstream.Close()

	upHost, upPort := hostPortOf(t, dropUpstream.URL)
	apiSrv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		w.Header().Set("Content-Type", "application/json")
		_ = json.NewEncoder(w).Encode(map[string]any{
			"code": 0,
			"data": map[string]any{
				"host":           upHost,
				"port":           upPort,
				"path":           "/websockify",
				"encrypt":        "0",
				"allowed_origin": "https://console.example.com",
			},
		})
	}))
	defer apiSrv.Close()

	cfg := DefaultConfig()
	cfg.InternalAPIBase = apiSrv.URL
	cfg.InternalSecret = testSharedSecret
	cfg.AllowPrivateUpstream = true
	cfg.AllowInsecureWS = true
	cfg.FirstFrameTimeout = 5 * time.Second
	cfg.IdleTimeout = 5 * time.Second

	relaySrv, err := NewServer(cfg, newTestLogger())
	if err != nil {
		t.Fatalf("NewServer: %v", err)
	}
	defer relaySrv.CloseSessions()

	edgeHTTP := httptest.NewServer(relaySrv.Handler())
	defer edgeHTTP.Close()

	// Run multiple rounds to verify there is no readCtx cancellation race killing the client 1011 frame.
	for i := 0; i < 10; i++ {
		ctx, cancel := context.WithTimeout(context.Background(), 3*time.Second)
		wsURL := "ws" + strings.TrimPrefix(edgeHTTP.URL, "http") + fmt.Sprintf("/ws/vnc?token=drop-upstream-test-%02d", i)
		clientConn, _, err := websocket.Dial(ctx, wsURL, &websocket.DialOptions{
			HTTPHeader: http.Header{"Origin": []string{"https://console.example.com"}},
		})
		if err != nil {
			cancel()
			t.Fatalf("round %d dial failed: %v", i, err)
		}

		_, _, readErr := clientConn.Read(ctx)
		_ = clientConn.CloseNow()
		cancel()

		if readErr == nil {
			t.Fatalf("round %d: expected close error", i)
		}
		var ce websocket.CloseError
		if !errors.As(readErr, &ce) {
			t.Fatalf("round %d: expected CloseError with 1011, got %T: %v", i, readErr, readErr)
		}
		if ce.Code != websocket.StatusInternalError {
			t.Fatalf("round %d: close code = %v, want %v (1011)", i, ce.Code, websocket.StatusInternalError)
		}
		if ce.Reason != upstreamSilentReason {
			t.Fatalf("round %d: close reason = %q, want %q", i, ce.Reason, upstreamSilentReason)
		}
	}
}

func TestConfigAndClient_InternalAPIBaseValidationAndHostHeader(t *testing.T) {
	t.Parallel()

	// Reject invalid VNC_RELAY_INTERNAL_API_BASE values.
	for _, badBase := range []string{
		"http://" + "demo-user" + ":" + "demo-pass" + "@127.0.0.1:8000",
		"https://onlyuser@api.example.com",
		"http://127.0.0.1:8000/api",
		"http://127.0.0.1:8000?foo=bar",
		"http://127.0.0.1:8000#frag",
		"http://10.0.0.5:8000",
		"http://api.example.com",
		"ftp://127.0.0.1:8000",
	} {
		_, err := LoadConfig(nil, func(key string) (string, bool) {
			switch key {
			case "VNC_RELAY_INTERNAL_SECRET":
				return testSharedSecret, true
			case "VNC_RELAY_INTERNAL_API_BASE":
				return badBase, true
			default:
				return "", false
			}
		})
		if !errors.Is(err, ErrInvalidConfig) {
			t.Fatalf("LoadConfig(base=%q) = %v, want ErrInvalidConfig", badBase, err)
		}
	}

	// Accept loopback http:// and remote https://.
	for _, okBase := range []string{
		"http://127.0.0.1:8080",
		"http://127.0.0.1:8080/",
		"http://[::1]:8080",
		"http://localhost:8080",
		"https://api.example.com",
	} {
		if _, err := LoadConfig(nil, func(key string) (string, bool) {
			switch key {
			case "VNC_RELAY_INTERNAL_SECRET":
				return testSharedSecret, true
			case "VNC_RELAY_INTERNAL_API_BASE":
				return okBase, true
			default:
				return "", false
			}
		}); err != nil {
			t.Fatalf("LoadConfig(base=%q) unexpected error: %v", okBase, err)
		}
	}

	// Reject CR/LF/whitespace in VNC_RELAY_INTERNAL_API_HOST.
	for _, badHost := range []string{
		"api.example.com\r\nX-Injected: 1",
		"api.example.com\nfoo",
		"api example.com",
		"api\texample.com",
	} {
		_, err := LoadConfig(nil, func(key string) (string, bool) {
			switch key {
			case "VNC_RELAY_INTERNAL_SECRET":
				return testSharedSecret, true
			case "VNC_RELAY_INTERNAL_API_HOST":
				return badHost, true
			default:
				return "", false
			}
		})
		if !errors.Is(err, ErrInvalidConfig) {
			t.Fatalf("LoadConfig(host=%q) = %v, want ErrInvalidConfig", badHost, err)
		}
	}

	// Verify VNC_RELAY_INTERNAL_API_HOST sets req.Host on outbound internal API requests.
	var gotHost atomic.Value
	apiSrv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		gotHost.Store(r.Host)
		http.Error(w, "gone", http.StatusGone)
	}))
	defer apiSrv.Close()

	cfg, err := LoadConfig(nil, func(key string) (string, bool) {
		switch key {
		case "VNC_RELAY_INTERNAL_SECRET":
			return testSharedSecret, true
		case "VNC_RELAY_INTERNAL_API_BASE":
			return apiSrv.URL, true
		case "VNC_RELAY_INTERNAL_API_HOST":
			return "api.turaidc.internal:443", true
		default:
			return "", false
		}
	})
	if err != nil {
		t.Fatalf("LoadConfig with host header failed: %v", err)
	}
	relaySrv, err := NewServer(cfg, newTestLogger())
	if err != nil {
		t.Fatalf("NewServer: %v", err)
	}
	_, _ = relaySrv.apiClient.Consume(context.Background(), "valid-relay-token-123456", "https://console.example.com")
	if got, _ := gotHost.Load().(string); got != "api.turaidc.internal:443" {
		t.Fatalf("internal API request Host = %q, want api.turaidc.internal:443", got)
	}
}

func TestExtractClientIP_PrefersXFFOverSpoofedXRealIPOnLoopback(t *testing.T) {
	t.Parallel()

	// Multi-hop loopback proxy: spoofed X-Real-IP must NOT override trusted rightmost X-Forwarded-For.
	req := httptest.NewRequest(http.MethodGet, "/ws/vnc", nil)
	req.RemoteAddr = "127.0.0.1:45678"
	req.Header.Set("X-Real-IP", "198.51.100.99")
	req.Header.Set("X-Forwarded-For", "203.0.113.1, 198.51.100.10")
	if got := extractClientIP(req); got != "198.51.100.10" {
		t.Fatalf("extractClientIP() = %q, want 198.51.100.10", got)
	}

	// Falls back to X-Real-IP only when X-Forwarded-For is absent.
	reqFallback := httptest.NewRequest(http.MethodGet, "/ws/vnc", nil)
	reqFallback.RemoteAddr = "127.0.0.1:45678"
	reqFallback.Header.Set("X-Real-IP", "198.51.100.22")
	if got := extractClientIP(reqFallback); got != "198.51.100.22" {
		t.Fatalf("extractClientIP() fallback = %q, want 198.51.100.22", got)
	}

	// Non-loopback peer ignores both proxy headers.
	reqDirect := httptest.NewRequest(http.MethodGet, "/ws/vnc", nil)
	reqDirect.RemoteAddr = "203.0.113.55:45678"
	reqDirect.Header.Set("X-Forwarded-For", "198.51.100.10")
	reqDirect.Header.Set("X-Real-IP", "198.51.100.22")
	if got := extractClientIP(reqDirect); got != "203.0.113.55" {
		t.Fatalf("extractClientIP() direct = %q, want 203.0.113.55", got)
	}
}

func TestExtractClientIP_TrustedProxiesAndMultiHeaderXFF(t *testing.T) {
	t.Parallel()

	// Multiple X-Forwarded-For header lines must be parsed right-to-left across all header values,
	// preventing attacker-injected first X-Forwarded-For header from overriding proxy-appended header.
	reqMulti := httptest.NewRequest(http.MethodGet, "/ws/vnc", nil)
	reqMulti.RemoteAddr = "127.0.0.1:45678"
	reqMulti.Header.Add("X-Forwarded-For", "1.2.3.4")
	reqMulti.Header.Add("X-Forwarded-For", "198.51.100.77")
	if got := extractClientIP(reqMulti); got != "198.51.100.77" {
		t.Fatalf("multi-header XFF = %q, want 198.51.100.77", got)
	}

	// Custom VNC_RELAY_TRUSTED_PROXIES strips trusted internal hops right-to-left.
	trusted, err := parseTrustedProxies("127.0.0.1/32,10.0.0.0/8")
	if err != nil {
		t.Fatalf("parseTrustedProxies: %v", err)
	}
	reqChain := httptest.NewRequest(http.MethodGet, "/ws/vnc", nil)
	reqChain.RemoteAddr = "10.0.0.5:45678"
	reqChain.Header.Add("X-Forwarded-For", "1.2.3.4, 203.0.113.9")
	reqChain.Header.Add("X-Forwarded-For", "10.10.10.10")
	if got := extractClientIPWithTrustedProxies(reqChain, trusted); got != "203.0.113.9" {
		t.Fatalf("multi-hop trusted XFF = %q, want 203.0.113.9", got)
	}

	// Disabled trusted proxies (empty) never trust XFF or X-Real-IP even from loopback.
	reqDisabled := httptest.NewRequest(http.MethodGet, "/ws/vnc", nil)
	reqDisabled.RemoteAddr = "127.0.0.1:45678"
	reqDisabled.Header.Set("X-Forwarded-For", "198.51.100.10")
	reqDisabled.Header.Set("X-Real-IP", "198.51.100.22")
	if got := extractClientIPWithTrustedProxies(reqDisabled, nil); got != "127.0.0.1" {
		t.Fatalf("disabled trusted proxies = %q, want 127.0.0.1", got)
	}

	// Invalid CIDR in VNC_RELAY_TRUSTED_PROXIES fails closed.
	if _, err := LoadConfig(nil, func(key string) (string, bool) {
		switch key {
		case "VNC_RELAY_INTERNAL_SECRET":
			return testSharedSecret, true
		case "VNC_RELAY_TRUSTED_PROXIES":
			return "not-a-valid-cidr", true
		default:
			return "", false
		}
	}); !errors.Is(err, ErrInvalidConfig) {
		t.Fatalf("LoadConfig invalid trusted proxies = %v, want ErrInvalidConfig", err)
	}
}

func TestRelay_RejectsInsecureWSByDefaultAndAllowsWhenOptedIn(t *testing.T) {
	t.Parallel()

	if DefaultConfig().AllowInsecureWS {
		t.Fatalf("DefaultConfig().AllowInsecureWS must default to false")
	}

	// Verify wss:// URL succeeds even when AllowInsecureWS is false.
	u, _, err := buildUpstreamURLAndOrigin(&UpstreamParams{
		Host:    "127.0.0.1",
		Port:    5900,
		Path:    "/websockify",
		Encrypt: true,
	}, "https://console.example.com", true, false)
	if err != nil || !strings.HasPrefix(u, "wss://") {
		t.Fatalf("buildUpstreamURLAndOrigin(encrypt=true) = %q, %v; want wss://", u, err)
	}

	var upstreamHit atomic.Bool
	upstreamSrv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		upstreamHit.Store(true)
		http.Error(w, "should not be reached", http.StatusTeapot)
	}))
	defer upstreamSrv.Close()

	upHost, upPort := hostPortOf(t, upstreamSrv.URL)
	apiSrv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		w.Header().Set("Content-Type", "application/json")
		_ = json.NewEncoder(w).Encode(map[string]any{
			"code": 0,
			"data": map[string]any{
				"host":           upHost,
				"port":           upPort,
				"path":           "/websockify",
				"encrypt":        "0",
				"allowed_origin": "https://console.example.com",
			},
		})
	}))
	defer apiSrv.Close()

	cfg := DefaultConfig()
	cfg.InternalAPIBase = apiSrv.URL
	cfg.InternalSecret = testSharedSecret
	cfg.AllowPrivateUpstream = true
	// AllowInsecureWS intentionally left at default false.

	relaySrv, err := NewServer(cfg, newTestLogger())
	if err != nil {
		t.Fatalf("NewServer: %v", err)
	}
	edgeHTTP := httptest.NewServer(relaySrv.Handler())
	defer edgeHTTP.Close()

	req, _ := http.NewRequest(http.MethodGet, edgeHTTP.URL+"/ws/vnc?token=insecure-ws-blocked-tok", nil)
	req.Header.Set("Upgrade", "websocket")
	req.Header.Set("Sec-WebSocket-Key", "dGhlIHNhbXBsZSBub25jZQ==")
	req.Header.Set("Origin", "https://console.example.com")
	resp, err := http.DefaultClient.Do(req)
	if err != nil {
		t.Fatalf("request failed: %v", err)
	}
	_ = resp.Body.Close()
	if resp.StatusCode != http.StatusBadGateway {
		t.Fatalf("status = %d, want 502 when AllowInsecureWS=false", resp.StatusCode)
	}
	if upstreamHit.Load() {
		t.Fatalf("plaintext ws:// upstream was contacted despite AllowInsecureWS=false")
	}

	// Verify VNC_RELAY_ALLOW_INSECURE_WS=true env parsing.
	cfgOptIn, err := LoadConfig(nil, func(key string) (string, bool) {
		switch key {
		case "VNC_RELAY_INTERNAL_SECRET":
			return testSharedSecret, true
		case "VNC_RELAY_ALLOW_INSECURE_WS":
			return "true", true
		default:
			return "", false
		}
	})
	if err != nil || !cfgOptIn.AllowInsecureWS {
		t.Fatalf("LoadConfig(VNC_RELAY_ALLOW_INSECURE_WS=true) = %+v, %v", cfgOptIn, err)
	}
}

func TestRelay_SlotOrderingAndPerIPPerServiceQuotas(t *testing.T) {
	t.Parallel()

	upstreamSrv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		conn, err := websocket.Accept(w, r, &websocket.AcceptOptions{InsecureSkipVerify: true})
		if err != nil {
			return
		}
		defer func() { _ = conn.CloseNow() }()
		_ = conn.Write(r.Context(), websocket.MessageBinary, []byte("RFB 003.008\n"))
		_, _, _ = conn.Read(r.Context())
	}))
	defer upstreamSrv.Close()

	upHost, upPort := hostPortOf(t, upstreamSrv.URL)
	apiSrv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		var req struct {
			Token string `json:"token"`
		}
		_ = json.NewDecoder(r.Body).Decode(&req)
		svcID := 99
		if strings.Contains(req.Token, "svc100") {
			svcID = 100
		}
		w.Header().Set("Content-Type", "application/json")
		_ = json.NewEncoder(w).Encode(map[string]any{
			"code": 0,
			"data": map[string]any{
				"host":           upHost,
				"port":           upPort,
				"path":           "/websockify",
				"encrypt":        "0",
				"service_id":     svcID,
				"allowed_origin": "https://console.example.com",
			},
		})
	}))
	defer apiSrv.Close()

	cfg := DefaultConfig()
	cfg.InternalAPIBase = apiSrv.URL
	cfg.InternalSecret = testSharedSecret
	cfg.AllowPrivateUpstream = true
	cfg.AllowInsecureWS = true
	cfg.MaxConnections = 10
	cfg.MaxConnectionsPerIP = 2
	cfg.MaxConnectionsPerService = 2
	cfg.IdleTimeout = 10 * time.Second

	relaySrv, err := NewServer(cfg, newTestLogger())
	if err != nil {
		t.Fatalf("NewServer: %v", err)
	}
	defer relaySrv.CloseSessions()

	edgeHTTP := httptest.NewServer(relaySrv.Handler())
	defer edgeHTTP.Close()

	ctx, cancel := context.WithTimeout(context.Background(), 5*time.Second)
	defer cancel()

	dial := func(token, xff string) (*websocket.Conn, *http.Response, error) {
		wsURL := "ws" + strings.TrimPrefix(edgeHTTP.URL, "http") + "/ws/vnc?token=" + token
		return websocket.Dial(ctx, wsURL, &websocket.DialOptions{
			HTTPHeader: http.Header{
				"Origin":          []string{"https://console.example.com"},
				"X-Forwarded-For": []string{xff},
			},
		})
	}

	// 1. Per-IP quota = 2: two connections from IP A succeed, third from IP A fails with 429.
	c1, _, err := dial("quota-token-svc100-01", "203.0.113.50")
	if err != nil {
		t.Fatalf("c1 dial: %v", err)
	}
	defer func() { _ = c1.CloseNow() }()
	_, _, _ = c1.Read(ctx)

	c2, _, err := dial("quota-token-svc100-02", "203.0.113.50")
	if err != nil {
		t.Fatalf("c2 dial: %v", err)
	}
	defer func() { _ = c2.CloseNow() }()
	_, _, _ = c2.Read(ctx)

	_, respIP, err := dial("quota-token-svc99-03", "203.0.113.50")
	if err == nil || respIP == nil || respIP.StatusCode != http.StatusTooManyRequests {
		t.Fatalf("3rd connection from same IP: resp=%v err=%v, want 429", respIP, err)
	}

	// 2. Per-service quota = 2: even from a different IP, 3rd connection to service_id=100 fails with 429.
	_, respSvc, err := dial("quota-token-svc100-04", "203.0.113.51")
	if err == nil || respSvc == nil || respSvc.StatusCode != http.StatusTooManyRequests {
		t.Fatalf("3rd connection to service_id=100: resp=%v err=%v, want 429", respSvc, err)
	}

	// Different IP AND different service_id=99 succeeds.
	c3, _, err := dial("quota-token-svc99-05", "203.0.113.51")
	if err != nil {
		t.Fatalf("c3 dial for different IP+service: %v", err)
	}
	defer func() { _ = c3.CloseNow() }()
	_, _, _ = c3.Read(ctx)

	// 3. Slot ordering check: even when global connSlots is artificially full, non-WebSocket request gets 400 (not 503).
	filled := 0
	for {
		select {
		case relaySrv.connSlots <- struct{}{}:
			filled++
		default:
			goto full
		}
	}
full:
	defer func() {
		for i := 0; i < filled; i++ {
			<-relaySrv.connSlots
		}
	}()
	plainResp, err := http.Get(edgeHTTP.URL + "/ws/vnc?token=valid-shape-token-12345")
	if err != nil {
		t.Fatalf("plain GET while full: %v", err)
	}
	_ = plainResp.Body.Close()
	if plainResp.StatusCode != http.StatusBadRequest {
		t.Fatalf("non-WebSocket GET while connSlots full = %d, want 400 (checked before connSlots)", plainResp.StatusCode)
	}
	// Release artificially filled slots so c1/c2/c3 teardown and new dial work cleanly.
	for i := 0; i < filled; i++ {
		<-relaySrv.connSlots
	}
	filled = 0

	// 4. Closing c1 releases both IP and service_id slots cleanly.
	_ = c1.Close(websocket.StatusNormalClosure, "bye")
	deadline := time.Now().Add(2 * time.Second)
	for time.Now().Before(deadline) {
		relaySrv.quotaMu.Lock()
		ipCnt := relaySrv.activeByIP["203.0.113.50"]
		svcCnt := relaySrv.activeByService[100]
		relaySrv.quotaMu.Unlock()
		if ipCnt == 1 && svcCnt == 1 {
			break
		}
		time.Sleep(15 * time.Millisecond)
	}
	c4, _, err := dial("quota-token-svc100-06", "203.0.113.50")
	if err != nil {
		t.Fatalf("c4 dial after release failed: %v", err)
	}
	_ = c4.Close(websocket.StatusNormalClosure, "done")
}

func TestRelay_MaxResponseHeaderBytesAndServerTimeouts(t *testing.T) {
	t.Parallel()

	upstreamSrv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		val := strings.Repeat("H", 1024)
		for i := 0; i < 80; i++ {
			w.Header().Set(fmt.Sprintf("X-Huge-%02d", i), val)
		}
		w.WriteHeader(http.StatusSwitchingProtocols)
	}))
	defer upstreamSrv.Close()

	upHost, upPort := hostPortOf(t, upstreamSrv.URL)
	apiSrv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		w.Header().Set("Content-Type", "application/json")
		_ = json.NewEncoder(w).Encode(map[string]any{
			"code": 0,
			"data": map[string]any{
				"host":           upHost,
				"port":           upPort,
				"path":           "/websockify",
				"encrypt":        "0",
				"allowed_origin": "https://console.example.com",
			},
		})
	}))
	defer apiSrv.Close()

	cfg := DefaultConfig()
	cfg.InternalAPIBase = apiSrv.URL
	cfg.InternalSecret = testSharedSecret
	cfg.AllowPrivateUpstream = true
	cfg.AllowInsecureWS = true

	relaySrv, err := NewServer(cfg, newTestLogger())
	if err != nil {
		t.Fatalf("NewServer: %v", err)
	}

	if tr, ok := relaySrv.upstreamHTTPClient.Transport.(*http.Transport); !ok || tr.MaxResponseHeaderBytes != 64<<10 {
		t.Fatalf("upstream transport MaxResponseHeaderBytes not set to 64 KiB")
	}

	mainSrv := relaySrv.newHTTPServer()
	if mainSrv.IdleTimeout != 60*time.Second || mainSrv.MaxHeaderBytes != 16<<10 {
		t.Fatalf("main http.Server = idle:%s maxHdr:%d, want 60s/16KiB", mainSrv.IdleTimeout, mainSrv.MaxHeaderBytes)
	}

	metricsSrv := relaySrv.newMetricsServer()
	if metricsSrv.ReadTimeout != 10*time.Second ||
		metricsSrv.WriteTimeout != 10*time.Second ||
		metricsSrv.IdleTimeout != 60*time.Second ||
		metricsSrv.MaxHeaderBytes != 16<<10 {
		t.Fatalf("metrics http.Server = read:%s write:%s idle:%s maxHdr:%d, want 10s/10s/60s/16KiB",
			metricsSrv.ReadTimeout, metricsSrv.WriteTimeout, metricsSrv.IdleTimeout, metricsSrv.MaxHeaderBytes)
	}

	edgeHTTP := httptest.NewServer(relaySrv.Handler())
	defer edgeHTTP.Close()

	req, _ := http.NewRequest(http.MethodGet, edgeHTTP.URL+"/ws/vnc?token=huge-header-upstream-tok", nil)
	req.Header.Set("Upgrade", "websocket")
	req.Header.Set("Sec-WebSocket-Key", "dGhlIHNhbXBsZSBub25jZQ==")
	req.Header.Set("Origin", "https://console.example.com")
	resp, err := http.DefaultClient.Do(req)
	if err != nil {
		t.Fatalf("request failed: %v", err)
	}
	_ = resp.Body.Close()
	if resp.StatusCode != http.StatusBadGateway {
		t.Fatalf("status = %d, want 502 on >64 KiB upstream headers", resp.StatusCode)
	}
}

func TestRelay_PumpGoroutinePanicRecovery(t *testing.T) {
	t.Parallel()

	var logs syncLogBuf
	cfg := DefaultConfig()
	cfg.InternalSecret = testSharedSecret
	cfg.FirstFrameTimeout = 2 * time.Second
	cfg.IdleTimeout = 2 * time.Second

	relaySrv, err := NewServer(cfg, logx.NewLogger(&logs, slog.LevelDebug))
	if err != nil {
		t.Fatalf("NewServer: %v", err)
	}
	relaySrv.closeTimeoutOverride = 150 * time.Millisecond

	wsSrv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		c, err := websocket.Accept(w, r, &websocket.AcceptOptions{InsecureSkipVerify: true})
		if err != nil {
			return
		}
		// Intentionally pass nil upstreamConn to trigger a panic in the upstream->client pump goroutine.
		relaySrv.relaySession(c, nil, "tok-****-pani")
	}))
	defer wsSrv.Close()

	ctx, cancel := context.WithTimeout(context.Background(), 3*time.Second)
	defer cancel()

	wsURL := "ws" + strings.TrimPrefix(wsSrv.URL, "http")
	clientConn, _, err := websocket.Dial(ctx, wsURL, nil)
	if err != nil {
		t.Fatalf("dial failed: %v", err)
	}
	defer func() { _ = clientConn.CloseNow() }()

	_, _, readErr := clientConn.Read(ctx)
	if readErr == nil {
		t.Fatalf("expected client connection to be closed after pump panic recovery")
	}

	logged := logs.String()
	if !strings.Contains(logged, `"msg":"vnc_relay_pump_panic"`) {
		t.Fatalf("expected vnc_relay_pump_panic log, got:\n%s", logged)
	}
}

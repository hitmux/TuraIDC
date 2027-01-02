package egressgateway

import (
	"bufio"
	"bytes"
	"context"
	"encoding/base64"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"log/slog"
	"net"
	"net/http"
	"net/http/httptest"
	"strings"
	"sync"
	"sync/atomic"
	"testing"
	"time"

	"github.com/caokai674/TuraIDC/go-subsystems/pkg/internalauth"
	"github.com/caokai674/TuraIDC/go-subsystems/pkg/logx"
)

const testGatewaySecret = "test-egress-gateway-secret-32bytes"

func newTestLogger() *slog.Logger {
	return logx.NewLogger(io.Discard, slog.LevelDebug)
}

func signedPost(t *testing.T, signer *internalauth.Signer, baseURL, path string, payload any) (*http.Response, []byte) {
	t.Helper()
	rawBody, err := json.Marshal(payload)
	if err != nil {
		t.Fatalf("json.Marshal: %v", err)
	}
	req, err := http.NewRequest(http.MethodPost, baseURL+path, bytes.NewReader(rawBody))
	if err != nil {
		t.Fatalf("http.NewRequest: %v", err)
	}
	req.Header.Set("Content-Type", "application/json")
	if err := signer.SignRequest(req, rawBody); err != nil {
		t.Fatalf("SignRequest: %v", err)
	}
	resp, err := http.DefaultClient.Do(req)
	if err != nil {
		t.Fatalf("Do(%s): %v", path, err)
	}
	defer func() { _ = resp.Body.Close() }()
	respBody, err := io.ReadAll(resp.Body)
	if err != nil {
		t.Fatalf("ReadAll: %v", err)
	}
	return resp, respBody
}

func freeTCPAddr(t *testing.T) (string, int) {
	t.Helper()
	ln, err := net.Listen("tcp", "127.0.0.1:0")
	if err != nil {
		t.Fatalf("net.Listen: %v", err)
	}
	addr := ln.Addr().(*net.TCPAddr)
	_ = ln.Close()
	return addr.IP.String(), addr.Port
}

func TestConfig_DefaultsFallbackAndFailClosed(t *testing.T) {
	t.Parallel()

	// Fail closed when neither secret is set.
	if _, err := LoadConfig(nil, func(string) (string, bool) { return "", false }); !errors.Is(err, ErrEmptyInternalSecret) {
		t.Fatalf("LoadConfig without secret = %v, want ErrEmptyInternalSecret", err)
	}

	// Fallback to INTERNAL_SUBSYSTEM_SECRET.
	cfg, err := LoadConfig(nil, func(key string) (string, bool) {
		if key == "INTERNAL_SUBSYSTEM_SECRET" {
			return "shared-fallback-secret", true
		}
		return "", false
	})
	if err != nil {
		t.Fatalf("LoadConfig fallback failed: %v", err)
	}
	if cfg.InternalSecret != "shared-fallback-secret" {
		t.Fatalf("InternalSecret = %q, want shared-fallback-secret", cfg.InternalSecret)
	}
	if cfg.Host != DefaultHost || cfg.Port != DefaultPort || cfg.MetricsAddr != DefaultMetricsAddr {
		t.Fatalf("unexpected default bind config: %+v", cfg)
	}
	if cfg.MaxConcurrency != DefaultMaxConcurrency || cfg.MaxBodyBytes != DefaultMaxBodyBytes {
		t.Fatalf("unexpected default limits: %+v", cfg)
	}
	if cfg.AllowPrivate || cfg.AllowHTTP {
		t.Fatalf("production defaults must forbid private IPs and plain HTTP: allowPrivate=%v allowHTTP=%v", cfg.AllowPrivate, cfg.AllowHTTP)
	}

	// Specific EGRESS_GATEWAY_INTERNAL_SECRET takes precedence and empty metrics disables metrics.
	cfg2, err := LoadConfig(nil, func(key string) (string, bool) {
		switch key {
		case "EGRESS_GATEWAY_INTERNAL_SECRET":
			return "specific-secret", true
		case "INTERNAL_SUBSYSTEM_SECRET":
			return "fallback-secret", true
		case "EGRESS_GATEWAY_METRICS_ADDR":
			return "", true
		default:
			return "", false
		}
	})
	if err != nil {
		t.Fatalf("LoadConfig specific failed: %v", err)
	}
	if cfg2.InternalSecret != "specific-secret" {
		t.Fatalf("InternalSecret = %q, want specific-secret", cfg2.InternalSecret)
	}
	if cfg2.MetricsAddr != "" {
		t.Fatalf("MetricsAddr = %q, want empty when disabled", cfg2.MetricsAddr)
	}

	// NonceTTL below 2*DefaultMaxSkew+10s must be rejected by Validate().
	for _, badTTL := range []string{"0s", "30s", "120s", "129s"} {
		if _, err := LoadConfig(nil, func(key string) (string, bool) {
			switch key {
			case "EGRESS_GATEWAY_INTERNAL_SECRET":
				return testGatewaySecret, true
			case "EGRESS_GATEWAY_NONCE_TTL":
				return badTTL, true
			default:
				return "", false
			}
		}); !errors.Is(err, ErrInvalidConfig) {
			t.Fatalf("LoadConfig with EGRESS_GATEWAY_NONCE_TTL=%s = %v, want ErrInvalidConfig", badTTL, err)
		}
	}

	// EGRESS_GATEWAY_TIMEOUT fallback when EGRESS_GATEWAY_DEFAULT_TIMEOUT is unset.
	cfgFallbackTimeout, err := LoadConfig(nil, func(key string) (string, bool) {
		switch key {
		case "EGRESS_GATEWAY_INTERNAL_SECRET":
			return testGatewaySecret, true
		case "EGRESS_GATEWAY_TIMEOUT":
			return "25s", true
		default:
			return "", false
		}
	})
	if err != nil {
		t.Fatalf("LoadConfig with EGRESS_GATEWAY_TIMEOUT fallback failed: %v", err)
	}
	if cfgFallbackTimeout.DefaultTimeout != 25*time.Second {
		t.Fatalf("DefaultTimeout = %s, want 25s", cfgFallbackTimeout.DefaultTimeout)
	}
}

func TestGateway_HMACAndNonceReplayProtection(t *testing.T) {
	t.Parallel()

	var nowMu sync.Mutex
	curTime := time.Date(2026, 12, 26, 10, 0, 0, 0, time.UTC)
	clock := func() time.Time {
		nowMu.Lock()
		defer nowMu.Unlock()
		return curTime
	}
	advance := func(d time.Duration) {
		nowMu.Lock()
		curTime = curTime.Add(d)
		nowMu.Unlock()
	}

	upstream := httptest.NewTLSServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		w.Header().Set("X-Upstream", "ok")
		_, _ = w.Write([]byte("hello-tls"))
	}))
	defer upstream.Close()

	cfg := DefaultConfig()
	cfg.InternalSecret = testGatewaySecret
	cfg.AllowPrivate = true
	cfg.SSLVerify = false
	cfg.NonceTTL = MinNonceTTL

	srv, err := NewServer(cfg, newTestLogger(), WithClock(clock))
	if err != nil {
		t.Fatalf("NewServer: %v", err)
	}
	defer srv.Close()

	gw := httptest.NewServer(srv.Handler())
	defer gw.Close()

	payload := FetchRequest{Method: http.MethodGet, URL: upstream.URL}
	rawBody, _ := json.Marshal(payload)

	// 1. Unsigned request -> 401.
	resp, err := http.Post(gw.URL+EndpointFetch, "application/json", bytes.NewReader(rawBody))
	if err != nil {
		t.Fatalf("unsigned POST: %v", err)
	}
	_ = resp.Body.Close()
	if resp.StatusCode != http.StatusUnauthorized {
		t.Fatalf("unsigned status = %d, want 401", resp.StatusCode)
	}

	// 2. Wrong secret -> 401.
	wrongSigner, _ := internalauth.NewSigner("wrong-secret-value", internalauth.WithClock(clock))
	respWrong, _ := signedPost(t, wrongSigner, gw.URL, EndpointFetch, payload)
	if respWrong.StatusCode != http.StatusUnauthorized {
		t.Fatalf("wrong secret status = %d, want 401", respWrong.StatusCode)
	}

	// 3. Valid signed request with fixed nonce -> 200.
	fixedNonce := "deadbeef00112233445566778899aabb"
	signer, _ := internalauth.NewSigner(
		testGatewaySecret,
		internalauth.WithClock(clock),
		internalauth.WithNonceGenerator(func() (string, error) { return fixedNonce, nil }),
	)
	respOK, bodyOK := signedPost(t, signer, gw.URL, EndpointFetch, payload)
	if respOK.StatusCode != http.StatusOK {
		t.Fatalf("valid signed status = %d, want 200; body=%s", respOK.StatusCode, bodyOK)
	}
	var fetchRes FetchResponse
	if err := json.Unmarshal(bodyOK, &fetchRes); err != nil {
		t.Fatalf("unmarshal fetchRes: %v", err)
	}
	if fetchRes.StatusCode != http.StatusOK || fetchRes.Body != "hello-tls" || fetchRes.Error != "" {
		t.Fatalf("unexpected fetchRes: %+v", fetchRes)
	}

	// 4. Replay exact same nonce within TTL -> 401.
	respReplay, bodyReplay := signedPost(t, signer, gw.URL, EndpointFetch, payload)
	if respReplay.StatusCode != http.StatusUnauthorized {
		t.Fatalf("replayed nonce status = %d, want 401; body=%s", respReplay.StatusCode, bodyReplay)
	}
	if !strings.Contains(string(bodyReplay), "replayed nonce") {
		t.Fatalf("expected replayed nonce message, got %s", bodyReplay)
	}

	// 5. After TTL expires and purge runs, nonce store evicts entry and accepts fresh timestamp.
	advance(MinNonceTTL + time.Second)
	if purged := srv.nonces.Purge(); purged != 1 {
		t.Fatalf("Purge() = %d, want 1", purged)
	}
	respAfterTTL, _ := signedPost(t, signer, gw.URL, EndpointFetch, payload)
	if respAfterTTL.StatusCode != http.StatusOK {
		t.Fatalf("status after TTL expiry = %d, want 200", respAfterTTL.StatusCode)
	}

	if got := srv.Metrics().AuthRejectedTotal(); got != 3 {
		t.Fatalf("AuthRejectedTotal = %d, want 3", got)
	}
}

func TestGateway_DefaultDeniesHTTPAndAllowsHTTPS(t *testing.T) {
	t.Parallel()

	var httpHit atomic.Bool
	httpUpstream := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		httpHit.Store(true)
		_, _ = w.Write([]byte("plain-http"))
	}))
	defer httpUpstream.Close()

	httpsUpstream := httptest.NewTLSServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if r.Header.Get("X-Custom") != "yes" {
			http.Error(w, "missing header", http.StatusBadRequest)
			return
		}
		_, _ = w.Write([]byte("secure-https"))
	}))
	defer httpsUpstream.Close()

	cfg := DefaultConfig()
	cfg.InternalSecret = testGatewaySecret
	cfg.AllowPrivate = true
	cfg.AllowHTTP = false // Default: strictly HTTPS only.
	cfg.SSLVerify = false

	srv, err := NewServer(cfg, newTestLogger())
	if err != nil {
		t.Fatalf("NewServer: %v", err)
	}
	defer srv.Close()

	gw := httptest.NewServer(srv.Handler())
	defer gw.Close()
	signer, _ := internalauth.NewSigner(testGatewaySecret)

	// Plain HTTP must be rejected without touching upstream.
	resp, raw := signedPost(t, signer, gw.URL, EndpointFetch, FetchRequest{
		Method: http.MethodGet,
		URL:    httpUpstream.URL + "/test",
	})
	if resp.StatusCode != http.StatusOK {
		t.Fatalf("gateway HTTP status = %d, want 200", resp.StatusCode)
	}
	var httpRes FetchResponse
	_ = json.Unmarshal(raw, &httpRes)
	if httpRes.Error == "" || !strings.Contains(httpRes.Error, "only https is allowed") {
		t.Fatalf("expected https-only error, got %+v", httpRes)
	}
	if httpHit.Load() {
		t.Fatalf("plain HTTP upstream was contacted despite AllowHTTP=false")
	}
	if srv.Metrics().SchemeBlockedTotal() != 1 {
		t.Fatalf("SchemeBlockedTotal = %d, want 1", srv.Metrics().SchemeBlockedTotal())
	}

	// Non-HTTP scheme (file://) must also be rejected.
	_, rawFile := signedPost(t, signer, gw.URL, EndpointFetch, FetchRequest{
		Method: http.MethodGet,
		URL:    "file:///etc/passwd",
	})
	var fileRes FetchResponse
	_ = json.Unmarshal(rawFile, &fileRes)
	if fileRes.Error == "" {
		t.Fatalf("expected file:// scheme to be rejected, got %+v", fileRes)
	}

	// HTTPS succeeds.
	_, rawHTTPS := signedPost(t, signer, gw.URL, EndpointFetch, FetchRequest{
		Method:  http.MethodGet,
		URL:     httpsUpstream.URL + "/ok",
		Headers: map[string]string{"X-Custom": "yes"},
	})
	var httpsRes FetchResponse
	_ = json.Unmarshal(rawHTTPS, &httpsRes)
	if httpsRes.Error != "" || httpsRes.StatusCode != http.StatusOK || httpsRes.Body != "secure-https" {
		t.Fatalf("expected HTTPS fetch success, got %+v", httpsRes)
	}
}

func TestGateway_SSRFBlocksPrivateAndLoopbackByDefault(t *testing.T) {
	t.Parallel()

	var upstreamHit atomic.Bool
	localSrv := httptest.NewTLSServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		upstreamHit.Store(true)
		_, _ = w.Write([]byte("secret-internal-data"))
	}))
	defer localSrv.Close()

	cfg := DefaultConfig()
	cfg.InternalSecret = testGatewaySecret
	cfg.AllowPrivate = false // Strict SSRF protection (default).
	cfg.SSLVerify = false

	srv, err := NewServer(cfg, newTestLogger())
	if err != nil {
		t.Fatalf("NewServer: %v", err)
	}
	defer srv.Close()

	gw := httptest.NewServer(srv.Handler())
	defer gw.Close()
	signer, _ := internalauth.NewSigner(testGatewaySecret)

	blockedTargets := []string{
		localSrv.URL,
		"https://127.0.0.1:443/admin",
		"https://localhost/internal",
		"https://[::1]/secret",
		"https://169.254.169.254/latest/meta-data/",
		"https://10.0.0.5/api",
		"https://192.168.1.1/status",
	}

	for _, target := range blockedTargets {
		_, raw := signedPost(t, signer, gw.URL, EndpointFetch, FetchRequest{
			Method: http.MethodGet,
			URL:    target,
		})
		var res FetchResponse
		if err := json.Unmarshal(raw, &res); err != nil {
			t.Fatalf("unmarshal for %s: %v", target, err)
		}
		if res.Error == "" {
			t.Fatalf("expected SSRF block for %s, got success: %+v", target, res)
		}
	}

	if upstreamHit.Load() {
		t.Fatalf("SSRF guard failed: local TLS server was contacted")
	}
	if got := srv.Metrics().SSRFBlockedTotal(); got != uint64(len(blockedTargets)) {
		t.Fatalf("SSRFBlockedTotal = %d, want %d", got, len(blockedTargets))
	}
}

func TestGateway_FollowRedirectsAlwaysForcedFalse(t *testing.T) {
	t.Parallel()

	var targetHit atomic.Bool
	upstream := httptest.NewTLSServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if r.URL.Path == "/redirect" {
			http.Redirect(w, r, "/final-secret", http.StatusFound)
			return
		}
		targetHit.Store(true)
		_, _ = w.Write([]byte("should-never-be-followed"))
	}))
	defer upstream.Close()

	cfg := DefaultConfig()
	cfg.InternalSecret = testGatewaySecret
	cfg.AllowPrivate = true
	cfg.SSLVerify = false

	srv, err := NewServer(cfg, newTestLogger())
	if err != nil {
		t.Fatalf("NewServer: %v", err)
	}
	defer srv.Close()

	gw := httptest.NewServer(srv.Handler())
	defer gw.Close()
	signer, _ := internalauth.NewSigner(testGatewaySecret)

	// Explicitly attempt to enable follow_redirects=true; gateway must force false.
	_, raw := signedPost(t, signer, gw.URL, EndpointFetch, FetchRequest{
		Method:          http.MethodGet,
		URL:             upstream.URL + "/redirect",
		FollowRedirects: true,
	})
	var res FetchResponse
	_ = json.Unmarshal(raw, &res)

	if res.Error != "" {
		t.Fatalf("unexpected error on 302 response: %s", res.Error)
	}
	if res.StatusCode != http.StatusFound {
		t.Fatalf("StatusCode = %d, want 302", res.StatusCode)
	}
	if targetHit.Load() {
		t.Fatalf("redirect target was contacted; follow_redirects was not forced false")
	}
}

func TestGateway_MaxBodyBytesEnforced(t *testing.T) {
	t.Parallel()

	upstream := httptest.NewTLSServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		_, _ = w.Write(bytes.Repeat([]byte("A"), 2048))
	}))
	defer upstream.Close()

	cfg := DefaultConfig()
	cfg.InternalSecret = testGatewaySecret
	cfg.AllowPrivate = true
	cfg.SSLVerify = false
	cfg.MaxBodyBytes = 1024

	srv, err := NewServer(cfg, newTestLogger())
	if err != nil {
		t.Fatalf("NewServer: %v", err)
	}
	defer srv.Close()

	gw := httptest.NewServer(srv.Handler())
	defer gw.Close()
	signer, _ := internalauth.NewSigner(testGatewaySecret)

	_, raw := signedPost(t, signer, gw.URL, EndpointFetch, FetchRequest{
		Method: http.MethodGet,
		URL:    upstream.URL,
	})
	var res FetchResponse
	_ = json.Unmarshal(raw, &res)
	if !strings.Contains(res.Error, "max_body_bytes") {
		t.Fatalf("expected max_body_bytes error, got %+v", res)
	}
	if res.Body != "" {
		t.Fatalf("expected empty body on size overflow, got len=%d", len(res.Body))
	}
}

func TestGateway_BatchFetchOrderConcurrencyAndIsolation(t *testing.T) {
	t.Parallel()

	var inflight atomic.Int64
	var peakInflight atomic.Int64

	upstream := httptest.NewTLSServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		cur := inflight.Add(1)
		for {
			peak := peakInflight.Load()
			if cur <= peak || peakInflight.CompareAndSwap(peak, cur) {
				break
			}
		}
		defer inflight.Add(-1)

		switch r.URL.Path {
		case "/slow-timeout":
			select {
			case <-time.After(500 * time.Millisecond):
				_, _ = w.Write([]byte("too-late"))
			case <-r.Context().Done():
			}
			return
		case "/error-500":
			http.Error(w, "upstream failure", http.StatusInternalServerError)
			return
		default:
			// Vary latencies inversely to index so goroutines finish out-of-order.
			idxStr := r.URL.Query().Get("idx")
			if idxStr == "0" || idxStr == "1" {
				time.Sleep(60 * time.Millisecond)
			} else {
				time.Sleep(15 * time.Millisecond)
			}
			_, _ = w.Write([]byte("item-" + idxStr))
		}
	}))
	defer upstream.Close()

	cfg := DefaultConfig()
	cfg.InternalSecret = testGatewaySecret
	cfg.AllowPrivate = true
	cfg.SSLVerify = false
	cfg.MaxConcurrency = 3

	srv, err := NewServer(cfg, newTestLogger())
	if err != nil {
		t.Fatalf("NewServer: %v", err)
	}
	defer srv.Close()

	gw := httptest.NewServer(srv.Handler())
	defer gw.Close()
	signer, _ := internalauth.NewSigner(testGatewaySecret)

	// Reject empty batch and >100 batch.
	respEmpty, _ := signedPost(t, signer, gw.URL, EndpointBatchFetch, BatchFetchRequest{})
	if respEmpty.StatusCode != http.StatusBadRequest {
		t.Fatalf("empty batch status = %d, want 400", respEmpty.StatusCode)
	}
	tooMany := make([]FetchRequest, MaxBatchSize+1)
	for i := range tooMany {
		tooMany[i] = FetchRequest{URL: upstream.URL}
	}
	respTooMany, _ := signedPost(t, signer, gw.URL, EndpointBatchFetch, BatchFetchRequest{Requests: tooMany})
	if respTooMany.StatusCode != http.StatusBadRequest {
		t.Fatalf("oversized batch status = %d, want 400", respTooMany.StatusCode)
	}

	// Build mixed batch: ordered items, one isolated timeout, one 500, one plain-HTTP rejection.
	reqs := []FetchRequest{
		{Method: http.MethodGet, URL: upstream.URL + "/ok?idx=0"},
		{Method: http.MethodGet, URL: upstream.URL + "/ok?idx=1"},
		{Method: http.MethodGet, URL: upstream.URL + "/slow-timeout", TimeoutMS: 80},
		{Method: http.MethodGet, URL: upstream.URL + "/error-500"},
		{Method: http.MethodGet, URL: "http://example.com/disallowed"},
		{Method: http.MethodGet, URL: upstream.URL + "/ok?idx=5"},
		{Method: http.MethodGet, URL: upstream.URL + "/ok?idx=6"},
		{Method: http.MethodGet, URL: upstream.URL + "/ok?idx=7"},
		{Method: http.MethodGet, URL: upstream.URL + "/ok?idx=8"},
	}

	resp, raw := signedPost(t, signer, gw.URL, EndpointBatchFetch, BatchFetchRequest{Requests: reqs})
	if resp.StatusCode != http.StatusOK {
		t.Fatalf("batch status = %d, want 200; body=%s", resp.StatusCode, raw)
	}
	var batchRes BatchFetchResponse
	if err := json.Unmarshal(raw, &batchRes); err != nil {
		t.Fatalf("unmarshal batchRes: %v", err)
	}
	if len(batchRes.Results) != len(reqs) {
		t.Fatalf("len(Results) = %d, want %d", len(batchRes.Results), len(reqs))
	}

	// Verify exact ordering and isolation.
	for _, idx := range []int{0, 1, 5, 6, 7, 8} {
		want := fmt.Sprintf("item-%d", idx)
		r := batchRes.Results[idx]
		if r.Error != "" || r.StatusCode != http.StatusOK || r.Body != want {
			t.Fatalf("result[%d] = %+v, want body=%q status=200", idx, r, want)
		}
	}
	if batchRes.Results[2].Error == "" {
		t.Fatalf("expected isolated timeout error at index 2, got %+v", batchRes.Results[2])
	}
	if batchRes.Results[3].StatusCode != http.StatusInternalServerError {
		t.Fatalf("result[3] status = %d, want 500", batchRes.Results[3].StatusCode)
	}
	if !strings.Contains(batchRes.Results[4].Error, "only https is allowed") {
		t.Fatalf("result[4] expected scheme block error, got %+v", batchRes.Results[4])
	}

	// Concurrency semaphore must cap concurrent upstream requests at MaxConcurrency=3.
	if peak := peakInflight.Load(); peak > 3 {
		t.Fatalf("peak upstream concurrency = %d, exceeded MaxConcurrency=3", peak)
	}
	if srv.Metrics().TimeoutsTotal() < 1 {
		t.Fatalf("TimeoutsTotal = %d, want >= 1", srv.Metrics().TimeoutsTotal())
	}
	if srv.Metrics().FanoutConcurrency() != 0 {
		t.Fatalf("FanoutConcurrency after completion = %d, want 0", srv.Metrics().FanoutConcurrency())
	}
}

func TestGateway_RunHealthReadyMetricsAndGracefulShutdown(t *testing.T) {
	t.Parallel()

	host, port := freeTCPAddr(t)
	mHost, mPort := freeTCPAddr(t)

	cfg := DefaultConfig()
	cfg.Host = host
	cfg.Port = port
	cfg.MetricsAddr = fmt.Sprintf("%s:%d", mHost, mPort)
	cfg.InternalSecret = testGatewaySecret

	srv, err := NewServer(cfg, newTestLogger())
	if err != nil {
		t.Fatalf("NewServer: %v", err)
	}

	ctx, cancel := context.WithCancel(context.Background())
	errCh := make(chan error, 1)
	go func() {
		errCh <- srv.Run(ctx)
	}()

	metricsBase := fmt.Sprintf("http://%s:%d", mHost, mPort)
	deadline := time.Now().Add(3 * time.Second)
	for time.Now().Before(deadline) {
		resp, err := http.Get(metricsBase + "/readyz")
		if err == nil {
			_ = resp.Body.Close()
			if resp.StatusCode == http.StatusOK {
				break
			}
		}
		time.Sleep(15 * time.Millisecond)
	}

	respH, err := http.Get(metricsBase + "/healthz")
	if err != nil || respH.StatusCode != http.StatusOK {
		t.Fatalf("/healthz failed: resp=%v err=%v", respH, err)
	}
	_ = respH.Body.Close()

	respM, err := http.Get(metricsBase + "/metrics")
	if err != nil || respM.StatusCode != http.StatusOK {
		t.Fatalf("/metrics failed: resp=%v err=%v", respM, err)
	}
	metricsBody, _ := io.ReadAll(respM.Body)
	_ = respM.Body.Close()

	text := string(metricsBody)
	for _, want := range []string{
		"turaidc_egress_gateway_requests_total",
		"turaidc_egress_gateway_ssrf_blocked_total",
		"turaidc_egress_gateway_timeouts_total",
		"turaidc_egress_gateway_fanout_concurrency",
	} {
		if !strings.Contains(text, want) {
			t.Fatalf("/metrics missing %q:\n%s", want, text)
		}
	}

	cancel()
	select {
	case runErr := <-errCh:
		if runErr != nil {
			t.Fatalf("Run returned unexpected error: %v", runErr)
		}
	case <-time.After(3 * time.Second):
		t.Fatalf("egress-gateway did not shut down cleanly within timeout")
	}
}

func TestGateway_RejectsURLUserinfo(t *testing.T) {
	t.Parallel()

	var upstreamHit atomic.Bool
	upstream := httptest.NewTLSServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		upstreamHit.Store(true)
		_, _ = w.Write([]byte("should-not-reach"))
	}))
	defer upstream.Close()

	cfg := DefaultConfig()
	cfg.InternalSecret = testGatewaySecret
	cfg.AllowPrivate = true
	cfg.SSLVerify = false

	srv, err := NewServer(cfg, newTestLogger())
	if err != nil {
		t.Fatalf("NewServer: %v", err)
	}
	defer srv.Close()

	gw := httptest.NewServer(srv.Handler())
	defer gw.Close()
	signer, _ := internalauth.NewSigner(testGatewaySecret)

	hostPort := strings.TrimPrefix(upstream.URL, "https://")
	for _, target := range []string{
		"https://admin:secret@" + hostPort + "/api",
		"https://onlyuser@" + hostPort + "/api",
	} {
		_, raw := signedPost(t, signer, gw.URL, EndpointFetch, FetchRequest{
			Method: http.MethodGet,
			URL:    target,
		})
		var res FetchResponse
		if err := json.Unmarshal(raw, &res); err != nil {
			t.Fatalf("unmarshal: %v", err)
		}
		if res.Error == "" || !strings.Contains(res.Error, "userinfo") {
			t.Fatalf("expected userinfo rejection for %q, got %+v", target, res)
		}
	}
	if upstreamHit.Load() {
		t.Fatalf("upstream was contacted despite embedded URL userinfo")
	}
}

func TestGateway_BatchResponseMemoryBudget(t *testing.T) {
	t.Parallel()

	upstream := httptest.NewTLSServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		_, _ = w.Write(bytes.Repeat([]byte("X"), 1000))
	}))
	defer upstream.Close()

	cfg := DefaultConfig()
	cfg.InternalSecret = testGatewaySecret
	cfg.AllowPrivate = true
	cfg.SSLVerify = false
	cfg.MaxBodyBytes = 1024

	srv, err := NewServer(cfg, newTestLogger())
	if err != nil {
		t.Fatalf("NewServer: %v", err)
	}
	defer srv.Close()
	srv.maxBatchResponseBytes = 2500

	gw := httptest.NewServer(srv.Handler())
	defer gw.Close()
	signer, _ := internalauth.NewSigner(testGatewaySecret)

	reqs := make([]FetchRequest, 5)
	for i := range reqs {
		reqs[i] = FetchRequest{Method: http.MethodGet, URL: fmt.Sprintf("%s/item-%d", upstream.URL, i)}
	}

	resp, raw := signedPost(t, signer, gw.URL, EndpointBatchFetch, BatchFetchRequest{
		Requests:       reqs,
		MaxConcurrency: 2,
	})
	if resp.StatusCode != http.StatusOK {
		t.Fatalf("batch status = %d, want 200; body=%s", resp.StatusCode, raw)
	}
	var batchRes BatchFetchResponse
	if err := json.Unmarshal(raw, &batchRes); err != nil {
		t.Fatalf("unmarshal: %v", err)
	}

	var totalBytes int
	var okCount, budgetErrCount int
	for _, r := range batchRes.Results {
		totalBytes += len(r.Body)
		if r.Error == "" {
			okCount++
		} else if strings.Contains(r.Error, "memory budget") {
			budgetErrCount++
		} else {
			t.Fatalf("unexpected non-budget error: %+v", r)
		}
	}
	if totalBytes > 2500 {
		t.Fatalf("total retained batch response bytes = %d, exceeded budget 2500", totalBytes)
	}
	if okCount != 2 || budgetErrCount != 3 {
		t.Fatalf("okCount=%d budgetErrCount=%d, want 2 ok and 3 budget-exceeded", okCount, budgetErrCount)
	}
}

func TestGateway_RejectsQueryStringsOnInternalEndpoints(t *testing.T) {
	t.Parallel()

	var upstreamHit atomic.Bool
	upstream := httptest.NewTLSServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		upstreamHit.Store(true)
		_, _ = w.Write([]byte("should-not-reach"))
	}))
	defer upstream.Close()

	cfg := DefaultConfig()
	cfg.InternalSecret = testGatewaySecret
	cfg.AllowPrivate = true
	cfg.SSLVerify = false

	srv, err := NewServer(cfg, newTestLogger())
	if err != nil {
		t.Fatalf("NewServer: %v", err)
	}
	defer srv.Close()

	gw := httptest.NewServer(srv.Handler())
	defer gw.Close()
	signer, _ := internalauth.NewSigner(testGatewaySecret)

	for _, tc := range []struct {
		path    string
		payload any
	}{
		{EndpointFetch + "?unsigned=1", FetchRequest{Method: http.MethodGet, URL: upstream.URL}},
		{EndpointFetch + "?", FetchRequest{Method: http.MethodGet, URL: upstream.URL}},
		{EndpointBatchFetch + "?foo=bar", BatchFetchRequest{Requests: []FetchRequest{{Method: http.MethodGet, URL: upstream.URL}}}},
	} {
		resp, body := signedPost(t, signer, gw.URL, tc.path, tc.payload)
		if resp.StatusCode != http.StatusBadRequest {
			t.Fatalf("POST %s status = %d, want 400; body=%s", tc.path, resp.StatusCode, body)
		}
		if !strings.Contains(string(body), "query parameters") {
			t.Fatalf("POST %s body = %s, want query rejection error", tc.path, body)
		}
	}
	if upstreamHit.Load() {
		t.Fatalf("upstream was contacted despite query parameters on internal endpoint")
	}
}

func TestGateway_SanitizesURLErrorsInFetchResponse(t *testing.T) {
	t.Parallel()

	// Closed local port so httpClient.Do fails with *url.Error containing the full target URL.
	host, port := freeTCPAddr(t)

	cfg := DefaultConfig()
	cfg.InternalSecret = testGatewaySecret
	cfg.AllowPrivate = true
	cfg.SSLVerify = false

	srv, err := NewServer(cfg, newTestLogger())
	if err != nil {
		t.Fatalf("NewServer: %v", err)
	}
	defer srv.Close()

	gw := httptest.NewServer(srv.Handler())
	defer gw.Close()
	signer, _ := internalauth.NewSigner(testGatewaySecret)

	target := fmt.Sprintf("https://%s:%d/api/v1/resource?api_key=TopSecretApiKey999&token=HiddenBearerTok#fragSec", host, port)
	resp, raw := signedPost(t, signer, gw.URL, EndpointFetch, FetchRequest{
		Method: http.MethodGet,
		URL:    target,
	})
	if resp.StatusCode != http.StatusOK {
		t.Fatalf("gateway status = %d, want 200; body=%s", resp.StatusCode, raw)
	}
	var fetchRes FetchResponse
	if err := json.Unmarshal(raw, &fetchRes); err != nil {
		t.Fatalf("unmarshal: %v", err)
	}
	if fetchRes.Error == "" {
		t.Fatalf("expected transport error against closed port")
	}
	for _, leak := range []string{"TopSecretApiKey999", "HiddenBearerTok", "api_key=", "token=", "fragSec"} {
		if strings.Contains(fetchRes.Error, leak) {
			t.Fatalf("FetchResponse.Error leaked %q: %s", leak, fetchRes.Error)
		}
	}
	if !strings.Contains(fetchRes.Error, "/api/v1/resource") {
		t.Fatalf("expected sanitized URL path in error, got: %s", fetchRes.Error)
	}
}

func TestGateway_StreamingBatchBudgetAbortsMidStream(t *testing.T) {
	t.Parallel()

	// 1. Deterministic unit check on streamingBudgetReader: verify reads stop immediately
	// once the cumulative budget is exhausted without draining the underlying source.
	budget := &batchResponseBudget{limit: 96 * 1024}
	source := bytes.NewReader(bytes.Repeat([]byte("Z"), 2*1024*1024))
	br := &streamingBudgetReader{r: source, budget: budget}
	_, readErr := io.ReadAll(br)
	if !errors.Is(readErr, errBatchBudgetExceeded) {
		t.Fatalf("streamingBudgetReader err = %v, want errBatchBudgetExceeded", readErr)
	}
	bytesReadFromSource := int64(2*1024*1024 - source.Len())
	if bytesReadFromSource > budget.limit+budgetReadChunkSize {
		t.Fatalf("streamingBudgetReader read %d bytes from source, want <= %d", bytesReadFromSource, budget.limit+budgetReadChunkSize)
	}
	br.releaseAll()
	if rem := budget.remaining(); rem != budget.limit {
		t.Fatalf("budget remaining after releaseAll = %d, want %d", rem, budget.limit)
	}

	// 2. End-to-end batch-fetch check: 4 concurrent 2 MiB streams against a 96 KiB budget
	// all abort with memory budget errors and empty response bodies.
	chunk := bytes.Repeat([]byte("Z"), 32*1024)
	upstream := httptest.NewTLSServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		flusher, _ := w.(http.Flusher)
		for i := 0; i < 64; i++ { // 64 * 32 KiB = 2 MiB
			if r.Context().Err() != nil {
				return
			}
			if _, err := w.Write(chunk); err != nil {
				return
			}
			if flusher != nil {
				flusher.Flush()
			}
		}
	}))
	defer upstream.Close()

	cfg := DefaultConfig()
	cfg.InternalSecret = testGatewaySecret
	cfg.AllowPrivate = true
	cfg.SSLVerify = false
	cfg.MaxBodyBytes = 4 << 20 // 4 MiB per request
	cfg.MaxConcurrency = 8

	srv, err := NewServer(cfg, newTestLogger())
	if err != nil {
		t.Fatalf("NewServer: %v", err)
	}
	defer srv.Close()
	srv.maxBatchResponseBytes = 96 * 1024 // 96 KiB cumulative budget across 4 concurrent 2 MiB streams

	gw := httptest.NewServer(srv.Handler())
	defer gw.Close()
	signer, _ := internalauth.NewSigner(testGatewaySecret)

	reqs := make([]FetchRequest, 4)
	for i := range reqs {
		reqs[i] = FetchRequest{Method: http.MethodGet, URL: fmt.Sprintf("%s/stream-%d", upstream.URL, i)}
	}

	resp, raw := signedPost(t, signer, gw.URL, EndpointBatchFetch, BatchFetchRequest{
		Requests:       reqs,
		MaxConcurrency: 4,
	})
	if resp.StatusCode != http.StatusOK {
		t.Fatalf("batch status = %d, want 200; body=%s", resp.StatusCode, raw)
	}
	var batchRes BatchFetchResponse
	if err := json.Unmarshal(raw, &batchRes); err != nil {
		t.Fatalf("unmarshal: %v", err)
	}

	for i, r := range batchRes.Results {
		if !strings.Contains(r.Error, "memory budget") {
			t.Fatalf("result[%d] = %+v, want streaming memory budget error", i, r)
		}
		if r.Body != "" {
			t.Fatalf("result[%d] should have empty body on budget exceed, got len=%d", i, len(r.Body))
		}
	}
}

func TestEgressGateway_NonUTF8LosslessBase64AndBatchTimeout(t *testing.T) {
	t.Parallel()

	// GBK bytes for "中文测试" plus arbitrary non-UTF-8 binary tail.
	gbkPayload := []byte{0xD6, 0xD0, 0xCE, 0xC4, 0xB2, 0xE2, 0xCA, 0xD4, 0xFF, 0xFE, 0x00, 0x80}
	var gotReqBody []byte

	upstream := httptest.NewTLSServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if r.URL.Path == "/slow" {
			select {
			case <-r.Context().Done():
				return
			case <-time.After(2 * time.Second):
				w.WriteHeader(http.StatusOK)
				return
			}
		}
		body, _ := io.ReadAll(r.Body)
		gotReqBody = body
		w.Header().Set("Content-Type", "text/plain; charset=gbk")
		w.WriteHeader(http.StatusOK)
		_, _ = w.Write(gbkPayload)
	}))
	defer upstream.Close()

	cfg := DefaultConfig()
	cfg.InternalSecret = testGatewaySecret
	cfg.AllowPrivate = true
	cfg.SSLVerify = false

	srv, err := NewServer(cfg, newTestLogger())
	if err != nil {
		t.Fatalf("NewServer: %v", err)
	}
	defer srv.Close()

	gw := httptest.NewServer(srv.Handler())
	defer gw.Close()
	signer, _ := internalauth.NewSigner(testGatewaySecret)

	// 1. Non-UTF-8 request (base64) and non-UTF-8 response (auto base64) preserve exact bytes.
	reqBodyRaw := []byte{0xB0, 0xA1, 0x81, 0xFF}
	resp, raw := signedPost(t, signer, gw.URL, EndpointFetch, FetchRequest{
		Method:       http.MethodPost,
		URL:          upstream.URL + "/gbk",
		Body:         base64.StdEncoding.EncodeToString(reqBodyRaw),
		BodyEncoding: "base64",
	})
	if resp.StatusCode != http.StatusOK {
		t.Fatalf("status = %d, want 200; body=%s", resp.StatusCode, raw)
	}
	var res FetchResponse
	if err := json.Unmarshal(raw, &res); err != nil {
		t.Fatalf("unmarshal: %v", err)
	}
	if res.Error != "" {
		t.Fatalf("unexpected error: %s", res.Error)
	}
	if !bytes.Equal(gotReqBody, reqBodyRaw) {
		t.Fatalf("upstream received %x, want %x", gotReqBody, reqBodyRaw)
	}
	if res.BodyEncoding != "base64" {
		t.Fatalf("BodyEncoding = %q, want base64", res.BodyEncoding)
	}
	decodedResp, decErr := base64.StdEncoding.DecodeString(res.Body)
	if decErr != nil {
		t.Fatalf("base64 decode response: %v", decErr)
	}
	if !bytes.Equal(decodedResp, gbkPayload) {
		t.Fatalf("decoded response = %x, want %x", decodedResp, gbkPayload)
	}

	// 2. Server-side batch timeout cancels slow batch requests cleanly.
	srv.maxBatchTimeout = 150 * time.Millisecond
	batchResp, batchRaw := signedPost(t, signer, gw.URL, EndpointBatchFetch, BatchFetchRequest{
		Requests: []FetchRequest{
			{Method: http.MethodGet, URL: upstream.URL + "/slow", TimeoutMS: 5000},
		},
		MaxConcurrency: 1,
	})
	if batchResp.StatusCode != http.StatusOK {
		t.Fatalf("batch status = %d, want 200; body=%s", batchResp.StatusCode, batchRaw)
	}
	var batchRes BatchFetchResponse
	if err := json.Unmarshal(batchRaw, &batchRes); err != nil {
		t.Fatalf("unmarshal batch: %v", err)
	}
	if len(batchRes.Results) != 1 || batchRes.Results[0].Error == "" {
		t.Fatalf("expected timeout error from server batch deadline, got %+v", batchRes.Results)
	}
}

type trackingBody struct {
	reads atomic.Int32
}

func (tb *trackingBody) Read(p []byte) (int, error) {
	tb.reads.Add(1)
	return 0, io.EOF
}

func (tb *trackingBody) Close() error { return nil }

type roundTripperFunc func(*http.Request) (*http.Response, error)

func (f roundTripperFunc) RoundTrip(r *http.Request) (*http.Response, error) {
	return f(r)
}

type syncLogBuffer struct {
	mu  sync.Mutex
	buf bytes.Buffer
}

func (b *syncLogBuffer) Write(p []byte) (int, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	return b.buf.Write(p)
}

func (b *syncLogBuffer) String() string {
	b.mu.Lock()
	defer b.mu.Unlock()
	return b.buf.String()
}

func TestConfig_LoopbackHostHardConstraint(t *testing.T) {
	t.Parallel()

	// Non-loopback bind hosts must be rejected by default.
	for _, host := range []string{"0.0.0.0", "::", "10.0.0.5", "192.168.1.10", "gateway.example.com"} {
		_, err := LoadConfig(nil, func(key string) (string, bool) {
			switch key {
			case "EGRESS_GATEWAY_INTERNAL_SECRET":
				return testGatewaySecret, true
			case "EGRESS_GATEWAY_HOST":
				return host, true
			default:
				return "", false
			}
		})
		if !errors.Is(err, ErrInvalidConfig) {
			t.Fatalf("LoadConfig(host=%q) = %v, want ErrInvalidConfig", host, err)
		}
	}

	// Loopback bind hosts succeed by default.
	for _, host := range []string{"127.0.0.1", "::1", "localhost"} {
		if _, err := LoadConfig(nil, func(key string) (string, bool) {
			switch key {
			case "EGRESS_GATEWAY_INTERNAL_SECRET":
				return testGatewaySecret, true
			case "EGRESS_GATEWAY_HOST":
				return host, true
			default:
				return "", false
			}
		}); err != nil {
			t.Fatalf("LoadConfig(loopback host=%q) unexpected error: %v", host, err)
		}
	}

	// Explicit opt-in allows non-loopback host for controlled deployments.
	cfg, err := LoadConfig(nil, func(key string) (string, bool) {
		switch key {
		case "EGRESS_GATEWAY_INTERNAL_SECRET":
			return testGatewaySecret, true
		case "EGRESS_GATEWAY_HOST":
			return "0.0.0.0", true
		case "EGRESS_GATEWAY_ALLOW_NON_LOOPBACK":
			return "true", true
		default:
			return "", false
		}
	})
	if err != nil {
		t.Fatalf("LoadConfig with EGRESS_GATEWAY_ALLOW_NON_LOOPBACK=true failed: %v", err)
	}
	if !cfg.AllowNonLoopback || cfg.Host != "0.0.0.0" {
		t.Fatalf("unexpected config: %+v", cfg)
	}
}

func TestGateway_PrecheckRejectsStreamingUnsignedBodyWithConnectionClose(t *testing.T) {
	t.Parallel()

	cfg := DefaultConfig()
	cfg.InternalSecret = testGatewaySecret
	srv, err := NewServer(cfg, newTestLogger())
	if err != nil {
		t.Fatalf("NewServer: %v", err)
	}
	defer srv.Close()

	// 1. Direct handler check: unsigned request returns 401 + Connection: close with zero body reads.
	body := &trackingBody{}
	req := httptest.NewRequest(http.MethodPost, "http://127.0.0.1:8110"+EndpointFetch, body)
	req.RemoteAddr = "127.0.0.1:54321"
	rec := httptest.NewRecorder()
	srv.Handler().ServeHTTP(rec, req)

	if rec.Code != http.StatusUnauthorized {
		t.Fatalf("status = %d, want 401", rec.Code)
	}
	if got := strings.ToLower(rec.Header().Get("Connection")); got != "close" {
		t.Fatalf("Connection header = %q, want close", got)
	}
	if reads := body.reads.Load(); reads != 0 {
		t.Fatalf("request body was read %d times on failed precheck, want 0", reads)
	}

	// 1b. Forged 64-char hex signature with valid timestamp/nonce/body-hash MUST be rejected at 0 body reads.
	bodyForged := &trackingBody{}
	reqForged := httptest.NewRequest(http.MethodPost, "http://127.0.0.1:8110"+EndpointFetch, bodyForged)
	reqForged.RemoteAddr = "127.0.0.1:54322"
	reqForged.Header.Set(internalauth.HeaderTimestamp, fmt.Sprintf("%d", time.Now().UTC().Unix()))
	reqForged.Header.Set(internalauth.HeaderNonce, "0123456789abcdef")
	reqForged.Header.Set(internalauth.HeaderBodySHA256, strings.Repeat("0", 64))
	reqForged.Header.Set(internalauth.HeaderSignature, strings.Repeat("0", 64))
	recForged := httptest.NewRecorder()
	srv.Handler().ServeHTTP(recForged, reqForged)

	if recForged.Code != http.StatusUnauthorized {
		t.Fatalf("forged signature status = %d, want 401", recForged.Code)
	}
	if got := strings.ToLower(recForged.Header().Get("Connection")); got != "close" {
		t.Fatalf("forged signature Connection header = %q, want close", got)
	}
	if reads := bodyForged.reads.Load(); reads != 0 {
		t.Fatalf("request body was read %d times on forged signature precheck, want 0", reads)
	}

	// 2. Non-loopback RemoteAddr is rejected with 403 + Connection: close and zero body reads by default.
	bodyRemote := &trackingBody{}
	reqRemote := httptest.NewRequest(http.MethodPost, "http://127.0.0.1:8110"+EndpointFetch, bodyRemote)
	reqRemote.RemoteAddr = "203.0.113.10:54321"
	recRemote := httptest.NewRecorder()
	srv.Handler().ServeHTTP(recRemote, reqRemote)

	if recRemote.Code != http.StatusForbidden {
		t.Fatalf("non-loopback status = %d, want 403", recRemote.Code)
	}
	if got := strings.ToLower(recRemote.Header().Get("Connection")); got != "close" {
		t.Fatalf("non-loopback Connection header = %q, want close", got)
	}
	if reads := bodyRemote.reads.Load(); reads != 0 {
		t.Fatalf("non-loopback body was read %d times, want 0", reads)
	}

	// 3. Live HTTP/1.1 streaming chunked unsigned request: server immediately returns 401 + Connection: close
	// and closes TCP without hanging to drain the unfinished streaming body.
	gw := httptest.NewServer(srv.Handler())
	defer gw.Close()

	addr := strings.TrimPrefix(gw.URL, "http://")
	conn, err := net.DialTimeout("tcp", addr, 2*time.Second)
	if err != nil {
		t.Fatalf("DialTimeout: %v", err)
	}
	defer func() { _ = conn.Close() }()
	_ = conn.SetDeadline(time.Now().Add(3 * time.Second))

	rawReq := "POST " + EndpointFetch + " HTTP/1.1\r\n" +
		"Host: " + addr + "\r\n" +
		"Transfer-Encoding: chunked\r\n" +
		"Content-Type: application/json\r\n" +
		"\r\n" +
		"10\r\n" + "0123456789abcdef\r\n" // intentionally never send terminating 0\r\n\r\n chunk
	if _, err := conn.Write([]byte(rawReq)); err != nil {
		t.Fatalf("write streaming request: %v", err)
	}

	br := bufio.NewReader(conn)
	resp, err := http.ReadResponse(br, nil)
	if err != nil {
		t.Fatalf("ReadResponse failed (server may have blocked draining streaming body): %v", err)
	}
	defer func() { _ = resp.Body.Close() }()
	_, _ = io.ReadAll(resp.Body)

	if resp.StatusCode != http.StatusUnauthorized {
		t.Fatalf("streaming unsigned status = %d, want 401", resp.StatusCode)
	}
	// Go's http.ReadResponse consumes HTTP/1.1 "Connection: close" into resp.Close = true.
	if !resp.Close {
		t.Fatalf("expected Connection: close (resp.Close=true) on streaming 401 response")
	}
	// Verify server closed the TCP connection immediately rather than keeping it alive to drain the body.
	var probe [1]byte
	if n, eofErr := br.Read(probe[:]); n != 0 || !errors.Is(eofErr, io.EOF) {
		t.Fatalf("expected immediate EOF after Connection: close response, got n=%d err=%v", n, eofErr)
	}
}

func TestGateway_MaxResponseHeaderBytesAndHeaderBudgetAccounting(t *testing.T) {
	t.Parallel()

	upstream := httptest.NewTLSServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		switch r.URL.Path {
		case "/huge-headers":
			// > 64 KiB total response headers to trigger Transport.MaxResponseHeaderBytes.
			val := strings.Repeat("H", 1024)
			for i := 0; i < 80; i++ {
				w.Header().Set(fmt.Sprintf("X-Huge-%02d", i), val)
			}
			w.WriteHeader(http.StatusOK)
			_, _ = w.Write([]byte("ok"))
		case "/medium-headers":
			// ~20 KiB response headers (below 64 KiB transport cap, above batch budget 8 KiB).
			val := strings.Repeat("M", 1024)
			for i := 0; i < 20; i++ {
				w.Header().Set(fmt.Sprintf("X-Med-%02d", i), val)
			}
			w.WriteHeader(http.StatusOK)
			_, _ = w.Write([]byte("tiny"))
		default:
			w.WriteHeader(http.StatusOK)
			_, _ = w.Write([]byte("ok"))
		}
	}))
	defer upstream.Close()

	cfg := DefaultConfig()
	cfg.InternalSecret = testGatewaySecret
	cfg.AllowPrivate = true
	cfg.SSLVerify = false

	srv, err := NewServer(cfg, newTestLogger())
	if err != nil {
		t.Fatalf("NewServer: %v", err)
	}
	defer srv.Close()

	gw := httptest.NewServer(srv.Handler())
	defer gw.Close()
	signer, _ := internalauth.NewSigner(testGatewaySecret)

	// 1. >64 KiB upstream response headers rejected by Transport.MaxResponseHeaderBytes.
	_, rawHuge := signedPost(t, signer, gw.URL, EndpointFetch, FetchRequest{
		Method: http.MethodGet,
		URL:    upstream.URL + "/huge-headers",
	})
	var hugeRes FetchResponse
	if err := json.Unmarshal(rawHuge, &hugeRes); err != nil {
		t.Fatalf("unmarshal hugeRes: %v", err)
	}
	if hugeRes.Error == "" {
		t.Fatalf("expected >64 KiB response headers to be rejected, got success: %+v", hugeRes)
	}

	// 2. Batch response header bytes charged against batchResponseBudget without deep-cloning on overflow.
	srv.maxBatchResponseBytes = 8 * 1024
	_, rawBatch := signedPost(t, signer, gw.URL, EndpointBatchFetch, BatchFetchRequest{
		Requests: []FetchRequest{
			{Method: http.MethodGet, URL: upstream.URL + "/medium-headers"},
		},
	})
	var batchRes BatchFetchResponse
	if err := json.Unmarshal(rawBatch, &batchRes); err != nil {
		t.Fatalf("unmarshal batchRes: %v", err)
	}
	if len(batchRes.Results) != 1 {
		t.Fatalf("len(Results) = %d, want 1", len(batchRes.Results))
	}
	res := batchRes.Results[0]
	if !strings.Contains(res.Error, "memory budget") {
		t.Fatalf("expected memory budget error for oversized headers, got %+v", res)
	}
	if len(res.Headers) != 0 {
		t.Fatalf("expected Headers to be omitted when header budget exceeded, got %d headers", len(res.Headers))
	}
}

func TestGateway_ServerTimeoutsAndMaxHeaderBytes(t *testing.T) {
	t.Parallel()

	cfg := DefaultConfig()
	cfg.InternalSecret = testGatewaySecret
	srv, err := NewServer(cfg, newTestLogger())
	if err != nil {
		t.Fatalf("NewServer: %v", err)
	}
	defer srv.Close()

	if srv.transport.MaxResponseHeaderBytes != 64<<10 {
		t.Fatalf("transport.MaxResponseHeaderBytes = %d, want %d", srv.transport.MaxResponseHeaderBytes, 64<<10)
	}

	mainSrv := srv.newHTTPServer()
	if mainSrv.IdleTimeout != 60*time.Second || mainSrv.MaxHeaderBytes != 16<<10 {
		t.Fatalf("main http.Server timeouts/limits = idle:%s maxHdr:%d, want 60s / 16KiB", mainSrv.IdleTimeout, mainSrv.MaxHeaderBytes)
	}

	metricsSrv := srv.newMetricsServer()
	if metricsSrv.ReadTimeout != 10*time.Second ||
		metricsSrv.WriteTimeout != 10*time.Second ||
		metricsSrv.IdleTimeout != 60*time.Second ||
		metricsSrv.MaxHeaderBytes != 16<<10 {
		t.Fatalf("metrics http.Server = read:%s write:%s idle:%s maxHdr:%d, want 10s/10s/60s/16KiB",
			metricsSrv.ReadTimeout, metricsSrv.WriteTimeout, metricsSrv.IdleTimeout, metricsSrv.MaxHeaderBytes)
	}
}

func TestGateway_BatchWorkerPanicSanitizedResponseAndLogs(t *testing.T) {
	t.Parallel()

	var logs syncLogBuffer
	cfg := DefaultConfig()
	cfg.InternalSecret = testGatewaySecret
	cfg.AllowPrivate = true

	srv, err := NewServer(cfg, logx.NewLogger(&logs, slog.LevelDebug))
	if err != nil {
		t.Fatalf("NewServer: %v", err)
	}
	defer srv.Close()

	srv.httpClient.Transport = roundTripperFunc(func(r *http.Request) (*http.Response, error) {
		panic("boom https://" + "admin" + ":" + "SuperSecretPass99" + "@internal.local/db?token=HiddenTok88")
	})

	gw := httptest.NewServer(srv.Handler())
	defer gw.Close()
	signer, _ := internalauth.NewSigner(testGatewaySecret)

	resp, raw := signedPost(t, signer, gw.URL, EndpointBatchFetch, BatchFetchRequest{
		Requests: []FetchRequest{
			{Method: http.MethodGet, URL: "https://127.0.0.1:443/trigger-panic"},
		},
	})
	if resp.StatusCode != http.StatusOK {
		t.Fatalf("status = %d, want 200; body=%s", resp.StatusCode, raw)
	}

	var batchRes BatchFetchResponse
	if err := json.Unmarshal(raw, &batchRes); err != nil {
		t.Fatalf("unmarshal: %v", err)
	}
	if len(batchRes.Results) != 1 {
		t.Fatalf("len(Results) = %d, want 1", len(batchRes.Results))
	}
	if batchRes.Results[0].Error != "internal worker error" {
		t.Fatalf("Results[0].Error = %q, want neutral %q", batchRes.Results[0].Error, "internal worker error")
	}

	logged := logs.String()
	if !strings.Contains(logged, `"msg":"egress_gateway_batch_worker_panic"`) {
		t.Fatalf("expected structured panic log, got:\n%s", logged)
	}
	for _, leak := range []string{"SuperSecretPass99", "HiddenTok88", "token="} {
		if strings.Contains(logged, leak) || strings.Contains(string(raw), leak) {
			t.Fatalf("panic secret %q leaked into response or logs", leak)
		}
	}
}

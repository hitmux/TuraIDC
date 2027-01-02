package egressgateway

import (
	"bytes"
	"context"
	"crypto/tls"
	"crypto/x509"
	"encoding/base64"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"log/slog"
	"net"
	"net/http"
	"net/url"
	"os"
	"regexp"
	"strconv"
	"strings"
	"sync"
	"sync/atomic"
	"time"
	"unicode/utf8"

	"github.com/caokai674/TuraIDC/go-subsystems/pkg/internalauth"
	"github.com/caokai674/TuraIDC/go-subsystems/pkg/logx"
	"github.com/caokai674/TuraIDC/go-subsystems/pkg/netguard"
)

const (
	EndpointFetch      = "/v1/egress/fetch"
	EndpointBatchFetch = "/v1/egress/batch-fetch"

	maxInboundBatchBytes         = 32 << 20 // 32 MiB hard cap for batch envelope
	defaultMaxBatchResponseBytes = 32 << 20 // 32 MiB cumulative response body budget per batch
	defaultMaxBatchTimeout       = 310 * time.Second
	defaultServerWriteTimeout    = 320 * time.Second
	maxResponseHeaderBytes       = 64 << 10 // 64 KiB cap on upstream HTTP response headers
	maxServerHeaderBytes         = 16 << 10 // 16 KiB cap on inbound HTTP request headers
)

var validTargetURLPattern = regexp.MustCompile(`^https?://[A-Za-z0-9.\-:\[\]]+(?:[/?#][^\s\x00-\x1f\x7f]*)?$`)

var allowedHTTPMethods = map[string]struct{}{
	http.MethodGet:     {},
	http.MethodPost:    {},
	http.MethodPut:     {},
	http.MethodPatch:   {},
	http.MethodDelete:  {},
	http.MethodHead:    {},
	http.MethodOptions: {},
}

var blockedRequestHeaders = map[string]struct{}{
	"host":                {},
	"content-length":      {},
	"transfer-encoding":   {},
	"connection":          {},
	"proxy-connection":    {},
	"proxy-authorization": {},
	"keep-alive":          {},
	"te":                  {},
	"trailer":             {},
	"upgrade":             {},
}

// FetchRequest describes a single outbound HTTP fetch instruction.
type FetchRequest struct {
	Method          string            `json:"method"`
	URL             string            `json:"url"`
	Headers         map[string]string `json:"headers,omitempty"`
	Body            string            `json:"body,omitempty"`
	BodyEncoding    string            `json:"body_encoding,omitempty"`
	TimeoutMS       int               `json:"timeout_ms,omitempty"`
	FollowRedirects bool              `json:"follow_redirects,omitempty"`
}

// FetchResponse is the structured result returned for a single outbound fetch.
type FetchResponse struct {
	StatusCode   int                 `json:"status_code"`
	Headers      map[string][]string `json:"headers,omitempty"`
	Body         string              `json:"body"`
	BodyEncoding string              `json:"body_encoding,omitempty"`
	DurationMS   int64               `json:"duration_ms"`
	Error        string              `json:"error,omitempty"`
}

// BatchFetchRequest executes up to MaxBatchSize concurrent outbound fetches.
type BatchFetchRequest struct {
	Requests       []FetchRequest `json:"requests"`
	MaxConcurrency int            `json:"max_concurrency,omitempty"`
}

// BatchFetchResponse preserves the exact input order of BatchFetchRequest.Requests.
type BatchFetchResponse struct {
	Results    []FetchResponse `json:"results"`
	DurationMS int64           `json:"duration_ms"`
}

// Option customizes Server construction (primarily for deterministic testing).
type Option func(*serverOptions)

type serverOptions struct {
	now func() time.Time
}

// WithClock overrides the time source used by HMAC verification and nonce TTL.
func WithClock(now func() time.Time) Option {
	return func(o *serverOptions) {
		if now != nil {
			o.now = now
		}
	}
}

// Server implements the HMAC-authenticated, SSRF-hardened egress gateway.
type Server struct {
	cfg                   Config
	logger                *slog.Logger
	metrics               *Metrics
	signer                *internalauth.Signer
	nonces                *NonceStore
	httpClient            *http.Client
	transport             *http.Transport
	sem                   chan struct{}
	maxBatchResponseBytes int64
	maxBatchTimeout       time.Duration
}

// NewServer validates cfg and constructs a ready-to-run egress-gateway Server.
func NewServer(cfg Config, logger *slog.Logger, opts ...Option) (*Server, error) {
	if err := cfg.Validate(); err != nil {
		return nil, err
	}
	if logger == nil {
		logger = logx.NewLogger(os.Stderr, logx.ParseLevel(cfg.LogLevel))
	}

	var sOpts serverOptions
	for _, opt := range opts {
		if opt != nil {
			opt(&sOpts)
		}
	}

	var signerOpts []internalauth.Option
	if sOpts.now != nil {
		signerOpts = append(signerOpts, internalauth.WithClock(sOpts.now))
	}
	signer, err := internalauth.NewSigner(cfg.InternalSecret, signerOpts...)
	if err != nil {
		return nil, err
	}

	tlsCfg, err := buildTLSConfig(cfg.SSLVerify, cfg.CABundle)
	if err != nil {
		return nil, err
	}

	maxIdlePerHost := cfg.MaxConcurrency / 2
	if maxIdlePerHost < 8 {
		maxIdlePerHost = 8
	}

	transport := &http.Transport{
		Proxy:                  nil, // Never honor HTTP_PROXY/HTTPS_PROXY to prevent SSRF bypass.
		DialContext:            netguard.SafeDialContext(cfg.AllowPrivate, cfg.DefaultTimeout),
		TLSClientConfig:        tlsCfg,
		TLSHandshakeTimeout:    cfg.DefaultTimeout,
		MaxResponseHeaderBytes: maxResponseHeaderBytes,
		MaxIdleConns:           cfg.MaxConcurrency * 2,
		MaxIdleConnsPerHost:    maxIdlePerHost,
		IdleConnTimeout:        60 * time.Second,
		ExpectContinueTimeout:  time.Second,
		ForceAttemptHTTP2:      true,
	}

	httpClient := &http.Client{
		Transport: transport,
		// Always force follow_redirects = false to prevent redirect-based SSRF / scheme downgrade.
		CheckRedirect: func(_ *http.Request, _ []*http.Request) error {
			return http.ErrUseLastResponse
		},
	}

	return &Server{
		cfg:                   cfg,
		logger:                logger,
		metrics:               NewMetrics(),
		signer:                signer,
		nonces:                NewNonceStore(cfg.NonceTTL, sOpts.now),
		httpClient:            httpClient,
		transport:             transport,
		sem:                   make(chan struct{}, cfg.MaxConcurrency),
		maxBatchResponseBytes: defaultMaxBatchResponseBytes,
	}, nil
}

// Metrics returns the gateway's lock-free metrics registry.
func (s *Server) Metrics() *Metrics {
	return s.metrics
}

// Close releases background resources (nonce cleanup goroutine and idle connections).
func (s *Server) Close() {
	s.nonces.Close()
	s.transport.CloseIdleConnections()
}

// Handler returns the main HTTP handler serving the egress API plus health probes.
func (s *Server) Handler() http.Handler {
	mux := http.NewServeMux()
	mux.HandleFunc(EndpointFetch, s.handleFetch)
	mux.HandleFunc(EndpointBatchFetch, s.handleBatchFetch)
	mux.HandleFunc("/healthz", s.metrics.ServeHealthz)
	mux.HandleFunc("/readyz", s.metrics.ServeReadyz)
	return mux
}

func (s *Server) newHTTPServer() *http.Server {
	return &http.Server{
		Handler:           s.Handler(),
		ReadHeaderTimeout: 10 * time.Second,
		ReadTimeout:       30 * time.Second,
		WriteTimeout:      defaultServerWriteTimeout,
		IdleTimeout:       60 * time.Second,
		MaxHeaderBytes:    maxServerHeaderBytes,
	}
}

func (s *Server) newMetricsServer() *http.Server {
	return &http.Server{
		Handler:           s.metrics.Handler(),
		ReadHeaderTimeout: 5 * time.Second,
		ReadTimeout:       10 * time.Second,
		WriteTimeout:      10 * time.Second,
		IdleTimeout:       60 * time.Second,
		MaxHeaderBytes:    maxServerHeaderBytes,
	}
}

// Run starts the gateway HTTP server (and optional metrics server) and blocks
// until ctx is canceled or a fatal listen error occurs, shutting down gracefully.
func (s *Server) Run(ctx context.Context) error {
	defer s.Close()

	listenAddr := net.JoinHostPort(s.cfg.Host, strconv.Itoa(s.cfg.Port))
	ln, err := net.Listen("tcp", listenAddr)
	if err != nil {
		return fmt.Errorf("egressgateway: listen %s: %w", listenAddr, err)
	}

	httpServer := s.newHTTPServer()

	var metricsServer *http.Server
	var metricsLn net.Listener
	if s.cfg.MetricsAddr != "" {
		metricsLn, err = net.Listen("tcp", s.cfg.MetricsAddr)
		if err != nil {
			_ = ln.Close()
			return fmt.Errorf("egressgateway: listen metrics %s: %w", s.cfg.MetricsAddr, err)
		}
		metricsServer = s.newMetricsServer()
	}

	errCh := make(chan error, 2)
	go func() {
		if serveErr := httpServer.Serve(ln); serveErr != nil && !errors.Is(serveErr, http.ErrServerClosed) {
			errCh <- fmt.Errorf("egressgateway: http server: %w", serveErr)
		}
	}()

	if metricsServer != nil {
		go func() {
			if serveErr := metricsServer.Serve(metricsLn); serveErr != nil && !errors.Is(serveErr, http.ErrServerClosed) {
				errCh <- fmt.Errorf("egressgateway: metrics server: %w", serveErr)
			}
		}()
	}

	s.metrics.SetReady(true)
	s.logger.Info("egress_gateway_started",
		"listen_addr", ln.Addr().String(),
		"metrics_addr", s.cfg.MetricsAddr,
		"max_concurrency", s.cfg.MaxConcurrency,
		"max_body_bytes", s.cfg.MaxBodyBytes,
		"allow_private", s.cfg.AllowPrivate,
		"allow_http", s.cfg.AllowHTTP,
		"ssl_verify", s.cfg.SSLVerify,
	)

	var runErr error
	select {
	case <-ctx.Done():
	case runErr = <-errCh:
	}

	s.metrics.SetReady(false)
	s.logger.Info("egress_gateway_shutting_down")

	shutdownCtx, cancel := context.WithTimeout(context.Background(), s.cfg.ShutdownTimeout)
	defer cancel()

	if err := httpServer.Shutdown(shutdownCtx); err != nil {
		s.logger.Warn("egress_gateway_http_shutdown_forced_close", "error", err.Error())
		_ = httpServer.Close()
	}
	if metricsServer != nil {
		if err := metricsServer.Shutdown(shutdownCtx); err != nil {
			s.logger.Warn("egress_gateway_metrics_shutdown_forced_close", "error", err.Error())
			_ = metricsServer.Close()
		}
	}

	s.logger.Info("egress_gateway_stopped")
	return runErr
}

func (s *Server) authenticateRequest(w http.ResponseWriter, r *http.Request, maxInboundBytes int64) ([]byte, bool) {
	if r.Method != http.MethodPost {
		w.Header().Set("Allow", http.MethodPost)
		writeJSON(w, http.StatusMethodNotAllowed, map[string]string{"error": "method not allowed"})
		return nil, false
	}
	if !s.cfg.AllowNonLoopback && !isLoopbackRemoteAddr(r.RemoteAddr) {
		s.metrics.IncAuthRejected()
		s.logger.Warn("egress_gateway_remote_rejected", "path", r.URL.Path, "remote_addr", r.RemoteAddr)
		writeJSONAndClose(w, http.StatusForbidden, map[string]string{"error": "forbidden: loopback client required"})
		return nil, false
	}
	if r.URL.RawQuery != "" || r.URL.ForceQuery {
		s.metrics.IncAuthRejected()
		s.logger.Warn("egress_gateway_query_rejected", "path", r.URL.Path)
		writeJSONAndClose(w, http.StatusBadRequest, map[string]string{"error": "query parameters are not allowed"})
		return nil, false
	}

	// Verify shared-secret HMAC over headers + X-TuraIDC-Body-SHA256 before reading a single byte
	// of r.Body, and check nonce replay immediately after HMAC passes so neither unauthenticated
	// callers nor captured-header replays can force a 32 MiB body read.
	if err := s.signer.PrecheckRequest(r); err != nil {
		s.metrics.IncAuthRejected()
		s.logger.Warn("egress_gateway_auth_rejected", "path", r.URL.Path, "reason", err.Error())
		writeJSONAndClose(w, http.StatusUnauthorized, map[string]string{"error": "unauthorized: " + err.Error()})
		return nil, false
	}

	nonce := strings.TrimSpace(r.Header.Get(internalauth.HeaderNonce))
	if !s.nonces.CheckAndMark(nonce) {
		s.metrics.IncAuthRejected()
		s.logger.Warn("egress_gateway_nonce_replayed", "path", r.URL.Path)
		writeJSONAndClose(w, http.StatusUnauthorized, map[string]string{"error": "unauthorized: replayed nonce"})
		return nil, false
	}

	limited := http.MaxBytesReader(w, r.Body, maxInboundBytes)
	body, err := io.ReadAll(limited)
	if err != nil {
		var maxErr *http.MaxBytesError
		if errors.As(err, &maxErr) {
			writeJSONAndClose(w, http.StatusRequestEntityTooLarge, map[string]string{"error": "request body too large"})
			return nil, false
		}
		writeJSONAndClose(w, http.StatusBadRequest, map[string]string{"error": "failed to read request body"})
		return nil, false
	}

	if err := s.signer.VerifyRequest(r, body); err != nil {
		s.metrics.IncAuthRejected()
		s.logger.Warn("egress_gateway_auth_rejected", "path", r.URL.Path, "reason", err.Error())
		writeJSONAndClose(w, http.StatusUnauthorized, map[string]string{"error": "unauthorized: " + err.Error()})
		return nil, false
	}

	return body, true
}

func (s *Server) handleFetch(w http.ResponseWriter, r *http.Request) {
	maxIn := s.cfg.MaxBodyBytes + (64 << 10)
	if maxIn < 1<<20 {
		maxIn = 1 << 20
	}
	body, ok := s.authenticateRequest(w, r, maxIn)
	if !ok {
		return
	}

	var req FetchRequest
	if err := json.Unmarshal(body, &req); err != nil {
		writeJSON(w, http.StatusBadRequest, map[string]string{"error": "invalid json payload"})
		return
	}

	res := s.executeFetch(r.Context(), req)
	writeJSON(w, http.StatusOK, res)
}

func (s *Server) handleBatchFetch(w http.ResponseWriter, r *http.Request) {
	maxIn := s.cfg.MaxBodyBytes * 8
	if maxIn < 4<<20 {
		maxIn = 4 << 20
	}
	if maxIn > maxInboundBatchBytes {
		maxIn = maxInboundBatchBytes
	}
	body, ok := s.authenticateRequest(w, r, maxIn)
	if !ok {
		return
	}

	var req BatchFetchRequest
	if err := json.Unmarshal(body, &req); err != nil {
		writeJSON(w, http.StatusBadRequest, map[string]string{"error": "invalid json payload"})
		return
	}
	if len(req.Requests) == 0 {
		writeJSON(w, http.StatusBadRequest, map[string]string{"error": "requests must not be empty"})
		return
	}
	if len(req.Requests) > MaxBatchSize {
		writeJSON(w, http.StatusBadRequest, map[string]string{
			"error": fmt.Sprintf("batch size %d exceeds maximum allowed %d", len(req.Requests), MaxBatchSize),
		})
		return
	}

	s.metrics.IncBatchRequests()
	start := time.Now()
	batchTimeout := s.maxBatchTimeout
	if batchTimeout <= 0 {
		batchTimeout = defaultMaxBatchTimeout
	}
	batchCtx, batchCancel := context.WithTimeout(r.Context(), batchTimeout)
	defer batchCancel()

	results := make([]FetchResponse, len(req.Requests))
	budgetLimit := s.maxBatchResponseBytes
	if budgetLimit <= 0 {
		budgetLimit = defaultMaxBatchResponseBytes
	}
	budget := &batchResponseBudget{limit: budgetLimit}

	var batchSem chan struct{}
	if req.MaxConcurrency > 0 && req.MaxConcurrency < s.cfg.MaxConcurrency {
		batchSem = make(chan struct{}, req.MaxConcurrency)
	}

	var wg sync.WaitGroup
	wg.Add(len(req.Requests))
	for i, item := range req.Requests {
		idx := i
		fetchReq := item
		go func() {
			defer wg.Done()
			defer func() {
				if rec := recover(); rec != nil {
					s.metrics.IncErrors()
					s.logger.Error("egress_gateway_batch_worker_panic",
						"worker_index", idx,
						"panic", sanitizePanicValue(rec),
					)
					results[idx] = FetchResponse{
						Error: "internal worker error",
					}
				}
			}()

			if batchSem != nil {
				select {
				case batchSem <- struct{}{}:
					defer func() { <-batchSem }()
				case <-batchCtx.Done():
					s.metrics.IncRequests()
					s.metrics.IncErrors()
					results[idx] = FetchResponse{Error: batchCtx.Err().Error()}
					return
				}
			}

			results[idx] = s.executeFetchWithBudget(batchCtx, fetchReq, budget)
		}()
	}
	wg.Wait()

	writeJSON(w, http.StatusOK, BatchFetchResponse{
		Results:    results,
		DurationMS: time.Since(start).Milliseconds(),
	})
}

const budgetReadChunkSize = 32 * 1024

var errBatchBudgetExceeded = errors.New("batch response body memory budget exceeded")

type batchResponseBudget struct {
	limit int64
	used  atomic.Int64
}

func (b *batchResponseBudget) remaining() int64 {
	rem := b.limit - b.used.Load()
	if rem < 0 {
		return 0
	}
	return rem
}

func (b *batchResponseBudget) tryConsume(n int64) bool {
	if n <= 0 {
		return true
	}
	for {
		cur := b.used.Load()
		if cur+n > b.limit {
			return false
		}
		if b.used.CompareAndSwap(cur, cur+n) {
			return true
		}
	}
}

func (b *batchResponseBudget) release(n int64) {
	if n <= 0 {
		return
	}
	for {
		cur := b.used.Load()
		next := cur - n
		if next < 0 {
			next = 0
		}
		if b.used.CompareAndSwap(cur, next) {
			return
		}
	}
}

type streamingBudgetReader struct {
	r        io.Reader
	budget   *batchResponseBudget
	consumed int64
}

func (br *streamingBudgetReader) Read(p []byte) (int, error) {
	if len(p) > budgetReadChunkSize {
		p = p[:budgetReadChunkSize]
	}
	n, err := br.r.Read(p)
	if n > 0 && br.budget != nil {
		if !br.budget.tryConsume(int64(n)) {
			return 0, errBatchBudgetExceeded
		}
		br.consumed += int64(n)
	}
	return n, err
}

func (br *streamingBudgetReader) releaseAll() {
	if br != nil && br.budget != nil && br.consumed > 0 {
		br.budget.release(br.consumed)
		br.consumed = 0
	}
}

func (s *Server) executeFetch(parentCtx context.Context, req FetchRequest) FetchResponse {
	return s.executeFetchWithBudget(parentCtx, req, nil)
}

func (s *Server) executeFetchWithBudget(parentCtx context.Context, req FetchRequest, budget *batchResponseBudget) FetchResponse {
	start := time.Now()
	s.metrics.IncRequests()

	method := strings.ToUpper(strings.TrimSpace(req.Method))
	if method == "" {
		method = http.MethodGet
	}
	if _, ok := allowedHTTPMethods[method]; !ok {
		s.metrics.IncErrors()
		return FetchResponse{
			DurationMS: time.Since(start).Milliseconds(),
			Error:      fmt.Sprintf("unsupported HTTP method %q", req.Method),
		}
	}

	rawURL := strings.TrimSpace(req.URL)
	if rawURL == "" || strings.ContainsAny(rawURL, "\r\n\x00") {
		s.metrics.IncErrors()
		return FetchResponse{
			DurationMS: time.Since(start).Milliseconds(),
			Error:      "invalid target url",
		}
	}

	parsedURL, err := url.Parse(rawURL)
	if err != nil || parsedURL.Host == "" {
		s.metrics.IncErrors()
		return FetchResponse{
			DurationMS: time.Since(start).Milliseconds(),
			Error:      "invalid target url",
		}
	}
	if parsedURL.User != nil {
		s.metrics.IncErrors()
		return FetchResponse{
			DurationMS: time.Since(start).Milliseconds(),
			Error:      "target url must not contain embedded userinfo",
		}
	}

	scheme := strings.ToLower(parsedURL.Scheme)
	switch scheme {
	case "https":
		// Always permitted.
	case "http":
		if !s.cfg.AllowHTTP {
			s.metrics.IncSchemeBlocked()
			s.metrics.IncErrors()
			return FetchResponse{
				DurationMS: time.Since(start).Milliseconds(),
				Error:      "http scheme is disabled; only https is allowed",
			}
		}
	default:
		s.metrics.IncSchemeBlocked()
		s.metrics.IncErrors()
		return FetchResponse{
			DurationMS: time.Since(start).Milliseconds(),
			Error:      fmt.Sprintf("unsupported url scheme %q", parsedURL.Scheme),
		}
	}

	if err := netguard.ValidateHost(parsedURL.Hostname(), s.cfg.AllowPrivate); err != nil {
		if errors.Is(err, netguard.ErrBlockedAddress) {
			s.metrics.IncSSRFBlocked()
		}
		s.metrics.IncErrors()
		return FetchResponse{
			DurationMS: time.Since(start).Milliseconds(),
			Error:      err.Error(),
		}
	}

	timeout := s.cfg.DefaultTimeout
	if req.TimeoutMS > 0 {
		timeout = time.Duration(req.TimeoutMS) * time.Millisecond
		if timeout > s.cfg.MaxTimeout {
			timeout = s.cfg.MaxTimeout
		}
	}

	reqCtx, cancel := context.WithTimeout(parentCtx, timeout)
	defer cancel()

	// Acquire global concurrency slot, respecting item timeout / parent cancel.
	select {
	case s.sem <- struct{}{}:
		s.metrics.IncFanoutConcurrency()
		defer func() {
			s.metrics.DecFanoutConcurrency()
			<-s.sem
		}()
	case <-reqCtx.Done():
		if errors.Is(reqCtx.Err(), context.DeadlineExceeded) {
			s.metrics.IncTimeouts()
		}
		s.metrics.IncErrors()
		return FetchResponse{
			DurationMS: time.Since(start).Milliseconds(),
			Error:      reqCtx.Err().Error(),
		}
	}

	var bodyReader io.Reader
	if req.Body != "" {
		var bodyBytes []byte
		switch strings.ToLower(strings.TrimSpace(req.BodyEncoding)) {
		case "", "utf8":
			bodyBytes = []byte(req.Body)
		case "base64":
			decoded, decErr := base64.StdEncoding.DecodeString(req.Body)
			if decErr != nil {
				s.metrics.IncErrors()
				return FetchResponse{
					DurationMS: time.Since(start).Milliseconds(),
					Error:      "invalid base64 request body",
				}
			}
			bodyBytes = decoded
		default:
			s.metrics.IncErrors()
			return FetchResponse{
				DurationMS: time.Since(start).Milliseconds(),
				Error:      fmt.Sprintf("unsupported body_encoding %q", req.BodyEncoding),
			}
		}
		if int64(len(bodyBytes)) > s.cfg.MaxBodyBytes {
			s.metrics.IncErrors()
			return FetchResponse{
				DurationMS: time.Since(start).Milliseconds(),
				Error:      "request body exceeds max_body_bytes limit",
			}
		}
		bodyReader = bytes.NewReader(bodyBytes)
	}

	parsedURL.Scheme = scheme
	targetURL := parsedURL.String()
	if !validTargetURLPattern.MatchString(targetURL) {
		s.metrics.IncErrors()
		return FetchResponse{
			DurationMS: time.Since(start).Milliseconds(),
			Error:      "invalid target url",
		}
	}

	outReq, err := http.NewRequestWithContext(reqCtx, method, targetURL, bodyReader)
	if err != nil {
		s.metrics.IncErrors()
		return FetchResponse{
			DurationMS: time.Since(start).Milliseconds(),
			Error:      fmt.Sprintf("build request failed: %s", logx.SanitizeURLError(err)),
		}
	}

	for k, v := range req.Headers {
		key := strings.TrimSpace(k)
		if key == "" || strings.ContainsAny(key, "\r\n\x00") || strings.ContainsAny(v, "\r\n\x00") {
			s.metrics.IncErrors()
			return FetchResponse{
				DurationMS: time.Since(start).Milliseconds(),
				Error:      fmt.Sprintf("invalid header %q", k),
			}
		}
		if _, blocked := blockedRequestHeaders[strings.ToLower(key)]; blocked {
			continue
		}
		outReq.Header.Set(key, v)
	}

	resp, err := s.httpClient.Do(outReq)
	if err != nil {
		s.classifyTransportError(err)
		return FetchResponse{
			DurationMS: time.Since(start).Milliseconds(),
			Error:      logx.SanitizeURLError(err),
		}
	}
	defer func() { _ = resp.Body.Close() }()

	var headerBytes int64
	if budget != nil {
		headerBytes = estimateHeaderBytes(resp.Header)
		if headerBytes > 0 && !budget.tryConsume(headerBytes) {
			s.metrics.IncErrors()
			return FetchResponse{
				StatusCode: resp.StatusCode,
				DurationMS: time.Since(start).Milliseconds(),
				Error:      fmt.Sprintf("batch response memory budget exceeded (%d bytes)", budget.limit),
			}
		}
		if budget.remaining() <= 0 && resp.ContentLength != 0 {
			budget.release(headerBytes)
			s.metrics.IncErrors()
			return FetchResponse{
				StatusCode: resp.StatusCode,
				DurationMS: time.Since(start).Milliseconds(),
				Error:      fmt.Sprintf("batch response memory budget exceeded (%d bytes)", budget.limit),
			}
		}
	}

	reader := io.LimitReader(resp.Body, s.cfg.MaxBodyBytes+1)
	var bReader *streamingBudgetReader
	if budget != nil {
		bReader = &streamingBudgetReader{r: reader, budget: budget}
		reader = bReader
	}

	respBytes, readErr := io.ReadAll(reader)
	if readErr != nil {
		bReader.releaseAll()
		if errors.Is(readErr, errBatchBudgetExceeded) {
			if budget != nil {
				budget.release(headerBytes)
			}
			s.metrics.IncErrors()
			return FetchResponse{
				StatusCode: resp.StatusCode,
				DurationMS: time.Since(start).Milliseconds(),
				Error:      fmt.Sprintf("batch response body memory budget exceeded (%d bytes)", budget.limit),
			}
		}
		s.classifyTransportError(readErr)
		return FetchResponse{
			StatusCode: resp.StatusCode,
			Headers:    cloneHeaders(resp.Header),
			DurationMS: time.Since(start).Milliseconds(),
			Error:      logx.SanitizeURLError(readErr),
		}
	}
	if int64(len(respBytes)) > s.cfg.MaxBodyBytes {
		bReader.releaseAll()
		s.metrics.IncErrors()
		return FetchResponse{
			StatusCode: resp.StatusCode,
			Headers:    cloneHeaders(resp.Header),
			DurationMS: time.Since(start).Milliseconds(),
			Error:      fmt.Sprintf("response body exceeds max_body_bytes limit (%d)", s.cfg.MaxBodyBytes),
		}
	}

	respBody := string(respBytes)
	respEncoding := ""
	if !utf8.Valid(respBytes) {
		encoded := base64.StdEncoding.EncodeToString(respBytes)
		if budget != nil {
			extraBytes := int64(len(encoded)) - int64(len(respBytes))
			if extraBytes > 0 && !budget.tryConsume(extraBytes) {
				bReader.releaseAll()
				budget.release(headerBytes)
				s.metrics.IncErrors()
				return FetchResponse{
					StatusCode: resp.StatusCode,
					DurationMS: time.Since(start).Milliseconds(),
					Error:      fmt.Sprintf("batch response body memory budget exceeded (%d bytes)", budget.limit),
				}
			}
		}
		respBody = encoded
		respEncoding = "base64"
	}

	return FetchResponse{
		StatusCode:   resp.StatusCode,
		Headers:      cloneHeaders(resp.Header),
		Body:         respBody,
		BodyEncoding: respEncoding,
		DurationMS:   time.Since(start).Milliseconds(),
	}
}

func (s *Server) classifyTransportError(err error) {
	s.metrics.IncErrors()
	if errors.Is(err, netguard.ErrBlockedAddress) {
		s.metrics.IncSSRFBlocked()
		return
	}
	if errors.Is(err, context.DeadlineExceeded) {
		s.metrics.IncTimeouts()
		return
	}
	var netErr net.Error
	if errors.As(err, &netErr) && netErr.Timeout() {
		s.metrics.IncTimeouts()
	}
}

func cloneHeaders(h http.Header) map[string][]string {
	if len(h) == 0 {
		return nil
	}
	out := make(map[string][]string, len(h))
	for k, vals := range h {
		cp := make([]string, len(vals))
		copy(cp, vals)
		out[k] = cp
	}
	return out
}

func estimateHeaderBytes(h http.Header) int64 {
	var total int64
	for k, vals := range h {
		keyLen := int64(len(k))
		for _, v := range vals {
			total += keyLen + int64(len(v)) + 4
		}
	}
	return total
}

func isLoopbackRemoteAddr(remoteAddr string) bool {
	host := strings.TrimSpace(remoteAddr)
	if host == "" {
		return false
	}
	if h, _, err := net.SplitHostPort(host); err == nil {
		host = h
	}
	ip := net.ParseIP(strings.Trim(host, "[]"))
	return ip != nil && ip.IsLoopback()
}

func sanitizePanicValue(rec any) string {
	switch v := rec.(type) {
	case error:
		return logx.SanitizeURLError(v)
	case string:
		return logx.SanitizeURLError(errors.New(v))
	default:
		return logx.SanitizeURLError(fmt.Errorf("%v", v))
	}
}

func buildTLSConfig(sslVerify bool, caBundle string) (*tls.Config, error) {
	tlsCfg := &tls.Config{
		MinVersion:         tls.VersionTLS12,
		InsecureSkipVerify: !sslVerify, //nolint:gosec // G402: operator-controlled TLS verification flag, defaults to true
	}
	if caBundle == "" {
		return tlsCfg, nil
	}
	pemBytes, err := os.ReadFile(caBundle) //nolint:gosec // G304: caBundle path is supplied via trusted operator config
	if err != nil {
		return nil, fmt.Errorf("egressgateway: read ca-bundle %q: %w", caBundle, err)
	}
	pool := x509.NewCertPool()
	if !pool.AppendCertsFromPEM(pemBytes) {
		return nil, fmt.Errorf("egressgateway: no valid certificates in ca-bundle %q", caBundle)
	}
	tlsCfg.RootCAs = pool
	return tlsCfg, nil
}

func writeJSON(w http.ResponseWriter, status int, payload any) {
	w.Header().Set("Content-Type", "application/json; charset=utf-8")
	w.WriteHeader(status)
	_ = json.NewEncoder(w).Encode(payload)
}

func writeJSONAndClose(w http.ResponseWriter, status int, payload any) {
	w.Header().Set("Connection", "close")
	writeJSON(w, status, payload)
	// Expire the read deadline so net/http finishRequest()->reqBody.Close() cannot block
	// draining an unread streaming chunked request body after sending Connection: close.
	_ = http.NewResponseController(w).SetReadDeadline(time.Now())
}

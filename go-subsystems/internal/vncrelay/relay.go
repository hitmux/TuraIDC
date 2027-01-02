package vncrelay

import (
	"context"
	"crypto/tls"
	"crypto/x509"
	"errors"
	"fmt"
	"log/slog"
	"net"
	"net/http"
	"net/netip"
	"os"
	"strconv"
	"strings"
	"sync"
	"sync/atomic"
	"time"
	"unicode/utf8"

	"github.com/caokai674/TuraIDC/go-subsystems/pkg/logx"
	"github.com/caokai674/TuraIDC/go-subsystems/pkg/netguard"
	"github.com/caokai674/TuraIDC/go-subsystems/pkg/telemetry"
	"github.com/coder/websocket"
)

const (
	upstreamSilentReason         = "上游 VNC 无响应，请确认实例已开机且系统已完成引导"
	binarySubprotocol            = "binary"
	minRelayWriteTimeout         = 5 * time.Second
	maxRelayWriteTimeout         = 15 * time.Second
	defaultCloseTimeout          = 2 * time.Second
	minRelayTokenLen             = 16
	maxRelayTokenLen             = 128
	defaultConsumeRatePerSec     = 0.5 // 30 consume attempts per minute steady state per client IP
	defaultConsumeRateBurst      = 20
	defaultConsumeRateMaxEntries = 4096
	defaultConsumeRateIdleTTL    = 5 * time.Minute
	maxResponseHeaderBytes       = 64 << 10 // 64 KiB cap on upstream HTTP response headers
	maxServerHeaderBytes         = 16 << 10 // 16 KiB cap on inbound HTTP request headers
)

var defaultTrustedProxyPrefixes = mustParseDefaultTrustedProxies()

func mustParseDefaultTrustedProxies() []netip.Prefix {
	pfxs, err := parseTrustedProxies(DefaultTrustedProxies)
	if err != nil {
		panic(err)
	}
	return pfxs
}

// Server implements the transparent noVNC WebSocket relay.
type Server struct {
	cfg                Config
	logger             *slog.Logger
	metrics            *telemetry.Metrics
	apiClient          *InternalClient
	upstreamHTTPClient *http.Client
	consumeLimiter     *consumeRateLimiter
	trustedProxies     []netip.Prefix

	connSlots chan struct{}

	quotaMu         sync.Mutex
	activeByIP      map[string]int
	activeByService map[int64]int

	stateMu        sync.Mutex
	shuttingDown   bool
	shutdownCtx    context.Context
	shutdownCancel context.CancelFunc
	activeWg       sync.WaitGroup

	// Optional overrides for fast deterministic unit tests.
	writeTimeoutOverride time.Duration
	closeTimeoutOverride time.Duration
}

// NewServer validates cfg, initializes the HMAC client, TLS config, and SSRF-safe
// dialer, and returns a ready-to-run VNC relay Server.
func NewServer(cfg Config, logger *slog.Logger) (*Server, error) {
	if err := cfg.Validate(); err != nil {
		return nil, err
	}
	if logger == nil {
		logger = logx.NewLogger(os.Stderr, logx.ParseLevel(cfg.LogLevel))
	}

	apiClient, err := NewInternalClient(cfg.InternalAPIBase, cfg.InternalSecret, cfg.HandshakeTimeout)
	if err != nil {
		return nil, err
	}
	if cfg.InternalAPIHost != "" {
		apiClient.SetHostHeader(cfg.InternalAPIHost)
	}

	tlsCfg, err := buildUpstreamTLSConfig(cfg.SSLVerify, cfg.CABundle)
	if err != nil {
		return nil, err
	}

	trustedProxies, err := parseTrustedProxies(cfg.TrustedProxies)
	if err != nil {
		return nil, err
	}

	transport := &http.Transport{
		Proxy:                  nil, // Never bypass SSRF policy via environment HTTP proxies.
		DialContext:            netguard.SafeDialContext(cfg.AllowPrivateUpstream, cfg.HandshakeTimeout),
		TLSClientConfig:        tlsCfg,
		TLSHandshakeTimeout:    cfg.HandshakeTimeout,
		MaxResponseHeaderBytes: maxResponseHeaderBytes,
		ForceAttemptHTTP2:      false, // WebSocket Upgrade requires HTTP/1.1.
	}

	shutdownCtx, shutdownCancel := context.WithCancel(context.Background())

	return &Server{
		cfg:            cfg,
		logger:         logger,
		metrics:        telemetry.NewMetrics(),
		apiClient:      apiClient,
		trustedProxies: trustedProxies,
		consumeLimiter: newConsumeRateLimiter(
			defaultConsumeRatePerSec,
			defaultConsumeRateBurst,
			defaultConsumeRateMaxEntries,
			defaultConsumeRateIdleTTL,
			nil,
		),
		upstreamHTTPClient: &http.Client{
			Transport: transport,
			CheckRedirect: func(_ *http.Request, _ []*http.Request) error {
				return http.ErrUseLastResponse
			},
		},
		connSlots:       make(chan struct{}, cfg.MaxConnections),
		activeByIP:      make(map[string]int),
		activeByService: make(map[int64]int),
		shutdownCtx:     shutdownCtx,
		shutdownCancel:  shutdownCancel,
	}, nil
}

// Metrics exposes the server's telemetry registry.
func (s *Server) Metrics() *telemetry.Metrics {
	return s.metrics
}

// Handler returns the HTTP handler serving the VNC WebSocket endpoint.
func (s *Server) Handler() http.Handler {
	return http.HandlerFunc(s.serveHTTP)
}

func (s *Server) newHTTPServer() *http.Server {
	return &http.Server{
		Handler:           s.Handler(),
		ReadHeaderTimeout: s.cfg.HandshakeTimeout,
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

// Run starts the VNC relay server (and optional metrics server) and blocks until
// ctx is canceled or a fatal listen error occurs, performing graceful shutdown.
func (s *Server) Run(ctx context.Context) error {
	listenAddr := net.JoinHostPort(s.cfg.Host, strconv.Itoa(s.cfg.Port))
	ln, err := net.Listen("tcp", listenAddr)
	if err != nil {
		return fmt.Errorf("vncrelay: listen %s: %w", listenAddr, err)
	}

	httpServer := s.newHTTPServer()

	var metricsServer *http.Server
	var metricsLn net.Listener
	if s.cfg.MetricsAddr != "" {
		metricsLn, err = net.Listen("tcp", s.cfg.MetricsAddr)
		if err != nil {
			_ = ln.Close()
			return fmt.Errorf("vncrelay: listen metrics %s: %w", s.cfg.MetricsAddr, err)
		}
		metricsServer = s.newMetricsServer()
	}

	errCh := make(chan error, 2)
	go func() {
		if serveErr := httpServer.Serve(ln); serveErr != nil && !errors.Is(serveErr, http.ErrServerClosed) {
			errCh <- fmt.Errorf("vncrelay: http server: %w", serveErr)
		}
	}()

	if metricsServer != nil {
		go func() {
			if serveErr := metricsServer.Serve(metricsLn); serveErr != nil && !errors.Is(serveErr, http.ErrServerClosed) {
				errCh <- fmt.Errorf("vncrelay: metrics server: %w", serveErr)
			}
		}()
	}

	s.metrics.SetReady(true)
	s.logger.Info("vnc_relay_started",
		"listen_addr", ln.Addr().String(),
		"path", s.cfg.Path,
		"metrics_addr", s.cfg.MetricsAddr,
		"max_connections", s.cfg.MaxConnections,
		"max_connections_per_ip", s.cfg.MaxConnectionsPerIP,
		"max_connections_per_service", s.cfg.MaxConnectionsPerService,
		"ssl_verify", s.cfg.SSLVerify,
		"allow_private_upstream", s.cfg.AllowPrivateUpstream,
		"allow_insecure_ws", s.cfg.AllowInsecureWS,
	)

	var runErr error
	select {
	case <-ctx.Done():
	case runErr = <-errCh:
	}

	s.metrics.SetReady(false)
	s.logger.Info("vnc_relay_shutting_down")

	// Atomically stop admitting new active sessions and signal active relay loops to close gracefully.
	s.beginShutdown()

	shutdownCtx, cancel := context.WithTimeout(context.Background(), s.cfg.ShutdownTimeout)
	defer cancel()

	if err := httpServer.Shutdown(shutdownCtx); err != nil {
		s.logger.Warn("vnc_relay_http_shutdown_forced_close", "error", err.Error())
		_ = httpServer.Close()
	}
	if metricsServer != nil {
		if err := metricsServer.Shutdown(shutdownCtx); err != nil {
			s.logger.Warn("vnc_relay_metrics_shutdown_forced_close", "error", err.Error())
			_ = metricsServer.Close()
		}
	}

	done := make(chan struct{})
	go func() {
		s.activeWg.Wait()
		close(done)
	}()
	select {
	case <-done:
	case <-shutdownCtx.Done():
		s.logger.Warn("vnc_relay_shutdown_timeout", "active_connections", s.metrics.ActiveConnections())
	}

	s.upstreamHTTPClient.CloseIdleConnections()
	s.apiClient.CloseIdleConnections()

	s.logger.Info("vnc_relay_stopped")
	return runErr
}

// CloseSessions cancels all active relay sessions (useful in tests with httptest.Server).
func (s *Server) CloseSessions() {
	s.beginShutdown()
}

func (s *Server) isShuttingDown() bool {
	s.stateMu.Lock()
	defer s.stateMu.Unlock()
	return s.shuttingDown
}

func (s *Server) tryBeginSession() bool {
	s.stateMu.Lock()
	defer s.stateMu.Unlock()
	if s.shuttingDown {
		return false
	}
	s.activeWg.Add(1)
	return true
}

func (s *Server) beginShutdown() {
	s.stateMu.Lock()
	s.shuttingDown = true
	s.stateMu.Unlock()
	s.shutdownCancel()
}

func (s *Server) writeTimeout() time.Duration {
	if s.writeTimeoutOverride > 0 {
		return s.writeTimeoutOverride
	}
	d := s.cfg.HandshakeTimeout
	if d > maxRelayWriteTimeout {
		d = maxRelayWriteTimeout
	}
	if d < minRelayWriteTimeout {
		d = minRelayWriteTimeout
	}
	return d
}

func (s *Server) closeTimeout() time.Duration {
	if s.closeTimeoutOverride > 0 {
		return s.closeTimeoutOverride
	}
	return defaultCloseTimeout
}

func (s *Server) serveHTTP(w http.ResponseWriter, r *http.Request) {
	if r.URL.Path != s.cfg.Path {
		http.NotFound(w, r)
		return
	}
	if r.Method != http.MethodGet {
		s.metrics.IncRejected()
		w.Header().Set("Allow", http.MethodGet)
		http.Error(w, "method not allowed", http.StatusMethodNotAllowed)
		return
	}

	if s.isShuttingDown() {
		s.metrics.IncRejected()
		http.Error(w, "service unavailable: server shutting down", http.StatusServiceUnavailable)
		return
	}

	token := strings.TrimSpace(r.URL.Query().Get("token"))
	if token == "" {
		s.metrics.IncRejected()
		http.Error(w, "missing token", http.StatusBadRequest)
		return
	}
	if !isValidRelayToken(token) {
		s.metrics.IncRejected()
		http.Error(w, "invalid token", http.StatusBadRequest)
		return
	}

	// Validate WebSocket Upgrade headers BEFORE consuming single-use relay tokens or slots.
	if !strings.EqualFold(strings.TrimSpace(r.Header.Get("Upgrade")), "websocket") ||
		strings.TrimSpace(r.Header.Get("Sec-WebSocket-Key")) == "" {
		s.metrics.IncRejected()
		http.Error(w, "websocket upgrade required", http.StatusBadRequest)
		return
	}

	// Enforce per-IP consume rate limit before acquiring slots or touching Laravel's internal API.
	clientIP := s.extractClientIP(r)
	if s.consumeLimiter != nil {
		if !s.consumeLimiter.Allow(clientIP) {
			s.metrics.IncRejected()
			s.logger.Warn("vnc_relay_rate_limited", "client_ip", clientIP)
			w.Header().Set("Retry-After", "2")
			http.Error(w, "too many requests", http.StatusTooManyRequests)
			return
		}
	}

	// Enforce per-IP active session quota before acquiring global capacity.
	if !s.tryAcquireIPSlot(clientIP) {
		s.metrics.IncRejected()
		s.logger.Warn("vnc_relay_ip_quota_reached",
			"client_ip", clientIP,
			"max_connections_per_ip", s.cfg.MaxConnectionsPerIP,
		)
		http.Error(w, "too many active connections for client IP", http.StatusTooManyRequests)
		return
	}
	defer s.releaseIPSlot(clientIP)

	// Enforce global concurrency cap after lightweight input/upgrade/rate checks.
	select {
	case s.connSlots <- struct{}{}:
		defer func() { <-s.connSlots }()
	default:
		s.metrics.IncRejected()
		s.logger.Warn("vnc_relay_capacity_reached", "max_connections", s.cfg.MaxConnections)
		http.Error(w, "service unavailable: max connections reached", http.StatusServiceUnavailable)
		return
	}

	maskedToken := logx.MaskToken(token)
	clientOrigin := strings.TrimSpace(r.Header.Get("Origin"))

	handshakeBaseCtx, handshakeBaseCancel := context.WithCancel(r.Context())
	stopShutdownBind := context.AfterFunc(s.shutdownCtx, handshakeBaseCancel)
	defer func() {
		stopShutdownBind()
		handshakeBaseCancel()
	}()

	handshakeCtx, handshakeCancel := context.WithTimeout(handshakeBaseCtx, s.cfg.HandshakeTimeout)
	defer handshakeCancel()

	params, err := s.apiClient.Consume(handshakeCtx, token, clientOrigin)
	if err != nil {
		s.metrics.IncRejected()
		switch {
		case errors.Is(err, ErrOriginForbidden):
			s.logger.Warn("vnc_relay_origin_forbidden", "token", maskedToken, "origin", clientOrigin)
			http.Error(w, "origin forbidden", http.StatusForbidden)
		case errors.Is(err, ErrTokenGone):
			s.logger.Warn("vnc_relay_token_gone", "token", maskedToken)
			http.Error(w, "token expired or not found", http.StatusGone)
		case errors.Is(err, ErrTokenInvalid):
			s.logger.Warn("vnc_relay_token_invalid", "token", maskedToken)
			http.Error(w, "invalid token", http.StatusBadRequest)
		default:
			s.logger.Warn("vnc_relay_consume_failed", "token", maskedToken, "error", logx.SanitizeURLError(err))
			http.Error(w, "upstream control-plane error", http.StatusBadGateway)
		}
		return
	}

	// Defense-in-depth Origin normalization check on the Go edge.
	if !IsAllowedOrigin(clientOrigin, params.AllowedOrigin, s.cfg.DefaultOrigin) {
		s.metrics.IncRejected()
		s.logger.Warn("vnc_relay_origin_mismatch",
			"token", maskedToken,
			"origin", clientOrigin,
			"allowed_origin", NormalizeOrigin(params.AllowedOrigin),
		)
		http.Error(w, "origin forbidden", http.StatusForbidden)
		return
	}

	// Enforce per-service_id active session quota when service_id is present.
	if serviceID := int64(params.ServiceID); serviceID > 0 {
		if !s.tryAcquireServiceSlot(serviceID) {
			s.metrics.IncRejected()
			s.logger.Warn("vnc_relay_service_quota_reached",
				"token", maskedToken,
				"service_id", serviceID,
				"max_connections_per_service", s.cfg.MaxConnectionsPerService,
			)
			http.Error(w, "too many active connections for service", http.StatusTooManyRequests)
			return
		}
		defer s.releaseServiceSlot(serviceID)
	}

	clientWantsBinary := clientRequestsSubprotocol(r, binarySubprotocol)

	upstreamConn, activeParams, err := s.connectUpstreamWithRefresh(handshakeCtx, params, clientWantsBinary, maskedToken)
	if err != nil {
		s.metrics.IncRejected()
		s.logger.Warn("vnc_relay_upstream_connect_failed",
			"token", maskedToken,
			"host", activeParams.Host,
			"port", int(activeParams.Port),
			"path", logx.MaskUpstreamPath(activeParams.Path),
			"encrypt", bool(activeParams.Encrypt),
			"error", logx.SanitizeURLError(err),
		)
		http.Error(w, "failed to connect upstream VNC", http.StatusBadGateway)
		return
	}

	acceptOpts := &websocket.AcceptOptions{
		// Origin was strictly validated by Laravel /consume and IsAllowedOrigin above.
		InsecureSkipVerify: true,
	}
	if clientWantsBinary {
		acceptOpts.Subprotocols = []string{binarySubprotocol}
	}

	clientConn, err := websocket.Accept(w, r, acceptOpts)
	if err != nil {
		_ = upstreamConn.CloseNow()
		s.metrics.IncRejected()
		s.logger.Warn("vnc_relay_client_upgrade_failed", "token", maskedToken, "error", logx.SanitizeURLError(err))
		return
	}

	clientConn.SetReadLimit(s.cfg.MaxMessageBytes)
	upstreamConn.SetReadLimit(s.cfg.MaxMessageBytes)

	if !s.tryBeginSession() {
		_ = upstreamConn.CloseNow()
		_ = clientConn.Close(websocket.StatusGoingAway, "server shutting down")
		s.metrics.IncRejected()
		return
	}
	s.metrics.IncActiveConnections()
	defer func() {
		s.metrics.DecActiveConnections()
		s.activeWg.Done()
	}()

	s.relaySession(clientConn, upstreamConn, maskedToken)
}

func (s *Server) connectUpstreamWithRefresh(
	ctx context.Context,
	params *UpstreamParams,
	requestBinary bool,
	maskedToken string,
) (*websocket.Conn, *UpstreamParams, error) {
	conn, err := s.dialUpstream(ctx, params, requestBinary)
	if err == nil {
		return conn, params, nil
	}

	if int64(params.ServiceID) <= 0 || ctx.Err() != nil {
		return nil, params, err
	}

	s.metrics.IncUpstreamRefresh()
	s.logger.Info("vnc_relay_upstream_refresh_attempt",
		"token", maskedToken,
		"service_id", int64(params.ServiceID),
		"initial_error", logx.SanitizeURLError(err),
	)

	refreshed, refreshErr := s.apiClient.Refresh(ctx, params)
	if refreshErr != nil {
		return nil, params, fmt.Errorf("initial dial failed (%s); refresh failed (%s)", logx.SanitizeURLError(err), logx.SanitizeURLError(refreshErr))
	}
	if refreshed.SameTarget(params) {
		return nil, refreshed, fmt.Errorf("initial dial failed (%s); refreshed params unchanged", logx.SanitizeURLError(err))
	}

	conn, retryErr := s.dialUpstream(ctx, refreshed, requestBinary)
	if retryErr != nil {
		return nil, refreshed, fmt.Errorf("initial dial failed (%s); retry after refresh failed (%s)", logx.SanitizeURLError(err), logx.SanitizeURLError(retryErr))
	}

	s.metrics.IncUpstreamRefreshOK()
	s.logger.Info("vnc_relay_upstream_refresh_succeeded",
		"token", maskedToken,
		"service_id", int64(refreshed.ServiceID),
		"host", refreshed.Host,
		"port", int(refreshed.Port),
		"path", logx.MaskUpstreamPath(refreshed.Path),
	)
	return conn, refreshed, nil
}

func (s *Server) dialUpstream(ctx context.Context, params *UpstreamParams, requestBinary bool) (*websocket.Conn, error) {
	upstreamURL, upstreamOrigin, err := buildUpstreamURLAndOrigin(params, s.cfg.DefaultOrigin, s.cfg.AllowPrivateUpstream, s.cfg.AllowInsecureWS)
	if err != nil {
		return nil, err
	}

	headers := http.Header{}
	if upstreamOrigin != "" {
		headers.Set("Origin", upstreamOrigin)
	}

	dialOpts := &websocket.DialOptions{
		HTTPClient: s.upstreamHTTPClient,
		HTTPHeader: headers,
	}
	if requestBinary {
		dialOpts.Subprotocols = []string{binarySubprotocol}
	}

	conn, resp, err := websocket.Dial(ctx, upstreamURL, dialOpts)
	if resp != nil && resp.Body != nil {
		_ = resp.Body.Close()
	}
	if err != nil {
		return nil, errors.New(logx.SanitizeURLError(err))
	}
	return conn, nil
}

func (s *Server) relaySession(clientConn, upstreamConn *websocket.Conn, maskedToken string) {
	// sessionCtx gates active writes and forwarding; canceling it first interrupts
	// any blocked Write (releasing write locks) before attempting polite Close frames.
	// Each side keeps its own readCtx so a failed/timed-out close on a dead peer
	// never aborts the healthy peer's polite WebSocket Close handshake.
	sessionCtx, sessionCancel := context.WithCancel(context.Background())
	defer sessionCancel()

	clientReadCtx, clientReadCancel := context.WithCancel(context.Background())
	defer clientReadCancel()

	upstreamReadCtx, upstreamReadCancel := context.WithCancel(context.Background())
	defer upstreamReadCancel()

	writeTimeout := s.writeTimeout()
	closeTimeout := s.closeTimeout()

	var (
		closeClientOnce   sync.Once
		closeUpstreamOnce sync.Once
		teardownDoneOnce  sync.Once
		tearingDown       atomic.Bool
		firstFrameOnce    sync.Once
		firstFrameSeen    atomic.Bool
		firstFrameCh      = make(chan struct{})
		teardownDoneCh    = make(chan struct{})
		activityCh        = make(chan struct{}, 1)
	)

	markActivity := func() {
		select {
		case activityCh <- struct{}{}:
		default:
		}
	}

	finishTeardown := func() {
		clientReadCancel()
		upstreamReadCancel()
		teardownDoneOnce.Do(func() { close(teardownDoneCh) })
	}

	closeConnPolite := func(conn *websocket.Conn, cancelRead context.CancelFunc, code websocket.StatusCode, reason string, fallbackToNormal bool) {
		if !isValidWireCloseCode(code) {
			if fallbackToNormal {
				code = websocket.StatusNormalClosure
				reason = ""
			} else {
				cancelRead()
				_ = conn.CloseNow()
				return
			}
		}

		done := make(chan error, 1)
		go func() {
			defer func() {
				if rec := recover(); rec != nil {
					done <- fmt.Errorf("close conn panic: %T", rec)
				}
			}()
			done <- conn.Close(code, truncateCloseReason(reason))
		}()

		timer := time.NewTimer(closeTimeout)
		defer timer.Stop()

		select {
		case err := <-done:
			if err != nil {
				cancelRead()
				_ = conn.CloseNow()
			}
		case <-timer.C:
			// Cancel only this connection's readCtx to force-close its underlying TCP
			// socket immediately without aborting the peer's polite Close handshake.
			cancelRead()
			_ = conn.CloseNow()
		}
	}

	closeClient := func(code websocket.StatusCode, reason string) {
		closeClientOnce.Do(func() {
			if clientConn == nil {
				clientReadCancel()
				return
			}
			closeConnPolite(clientConn, clientReadCancel, code, reason, true)
		})
	}

	closeUpstream := func(code websocket.StatusCode, reason string) {
		closeUpstreamOnce.Do(func() {
			if upstreamConn == nil {
				upstreamReadCancel()
				return
			}
			closeConnPolite(upstreamConn, upstreamReadCancel, code, reason, false)
		})
	}

	var pumpWg sync.WaitGroup
	pumpWg.Add(2)

	// Upstream -> Client
	go func() {
		defer pumpWg.Done()
		defer func() {
			if rec := recover(); rec != nil {
				s.logger.Error("vnc_relay_pump_panic",
					"direction", "upstream_to_client",
					"token", maskedToken,
					"panic", sanitizePanicValue(rec),
				)
				if tearingDown.CompareAndSwap(false, true) {
					sessionCancel()
					upstreamReadCancel()
					if upstreamConn != nil {
						_ = upstreamConn.CloseNow()
					}
					closeClient(websocket.StatusInternalError, "internal relay error")
					finishTeardown()
				}
			}
		}()
		for {
			msgType, data, err := upstreamConn.Read(upstreamReadCtx)
			if err != nil {
				if !tearingDown.CompareAndSwap(false, true) {
					return
				}
				sessionCancel()
				upstreamReadCancel()
				_ = upstreamConn.CloseNow()
				if !firstFrameSeen.Load() {
					closeClient(websocket.StatusInternalError, upstreamSilentReason)
				} else if code := websocket.CloseStatus(err); isValidWireCloseCode(code) {
					closeClient(code, "")
				} else {
					closeClient(websocket.StatusNormalClosure, "")
				}
				finishTeardown()
				return
			}

			if len(data) > 0 && (msgType == websocket.MessageBinary || msgType == websocket.MessageText) {
				firstFrameSeen.Store(true)
				firstFrameOnce.Do(func() { close(firstFrameCh) })
			}
			markActivity()

			if sessionCtx.Err() != nil {
				return
			}
			writeCtx, writeCancel := context.WithTimeout(sessionCtx, writeTimeout)
			writeErr := clientConn.Write(writeCtx, msgType, data)
			writeCancel()
			if writeErr != nil {
				if !tearingDown.CompareAndSwap(false, true) {
					return
				}
				sessionCancel()
				clientReadCancel()
				_ = clientConn.CloseNow()
				closeUpstream(websocket.StatusNormalClosure, "")
				finishTeardown()
				return
			}
			s.metrics.AddBytesUpstreamToClient(int64(len(data)))
		}
	}()

	// Client -> Upstream
	go func() {
		defer pumpWg.Done()
		defer func() {
			if rec := recover(); rec != nil {
				s.logger.Error("vnc_relay_pump_panic",
					"direction", "client_to_upstream",
					"token", maskedToken,
					"panic", sanitizePanicValue(rec),
				)
				if tearingDown.CompareAndSwap(false, true) {
					sessionCancel()
					clientReadCancel()
					if clientConn != nil {
						_ = clientConn.CloseNow()
					}
					closeUpstream(websocket.StatusInternalError, "internal relay error")
					finishTeardown()
				}
			}
		}()
		for {
			msgType, data, err := clientConn.Read(clientReadCtx)
			if err != nil {
				if !tearingDown.CompareAndSwap(false, true) {
					return
				}
				sessionCancel()
				clientReadCancel()
				_ = clientConn.CloseNow()
				if code := websocket.CloseStatus(err); isValidWireCloseCode(code) {
					closeUpstream(code, "")
				} else {
					closeUpstream(websocket.StatusNormalClosure, "")
				}
				finishTeardown()
				return
			}

			markActivity()

			if sessionCtx.Err() != nil {
				return
			}
			writeCtx, writeCancel := context.WithTimeout(sessionCtx, writeTimeout)
			writeErr := upstreamConn.Write(writeCtx, msgType, data)
			writeCancel()
			if writeErr != nil {
				if !tearingDown.CompareAndSwap(false, true) {
					return
				}
				sessionCancel()
				upstreamReadCancel()
				_ = upstreamConn.CloseNow()
				if !firstFrameSeen.Load() {
					closeClient(websocket.StatusInternalError, upstreamSilentReason)
				} else {
					closeClient(websocket.StatusNormalClosure, "")
				}
				finishTeardown()
				return
			}
			s.metrics.AddBytesClientToUpstream(int64(len(data)))
		}
	}()

	// Watchdog: first-frame timeout, idle timeout, and graceful shutdown.
	firstFrameTimer := time.NewTimer(s.cfg.FirstFrameTimeout)
	defer firstFrameTimer.Stop()
	firstFrameC := firstFrameTimer.C

	idleTimer := time.NewTimer(s.cfg.IdleTimeout)
	defer idleTimer.Stop()

	closeBoth := func(clientCode websocket.StatusCode, clientReason string, upstreamCode websocket.StatusCode, upstreamReason string) {
		if !tearingDown.CompareAndSwap(false, true) {
			<-teardownDoneCh
			return
		}
		sessionCancel()
		var closeWg sync.WaitGroup
		closeWg.Add(2)
		go func() {
			defer closeWg.Done()
			closeClient(clientCode, clientReason)
		}()
		go func() {
			defer closeWg.Done()
			closeUpstream(upstreamCode, upstreamReason)
		}()
		closeWg.Wait()
		finishTeardown()
	}

	for {
		select {
		case <-firstFrameCh:
			if !firstFrameTimer.Stop() {
				select {
				case <-firstFrameTimer.C:
				default:
				}
			}
			firstFrameC = nil
			firstFrameCh = nil

		case <-firstFrameC:
			if !firstFrameSeen.Load() {
				s.metrics.IncFirstFrameTimeout()
				s.logger.Warn("vnc_relay_first_frame_timeout",
					"token", maskedToken,
					"timeout", s.cfg.FirstFrameTimeout.String(),
				)
				closeBoth(
					websocket.StatusInternalError, upstreamSilentReason,
					websocket.StatusNormalClosure, "first frame timeout",
				)
				goto cleanup
			}
			firstFrameC = nil

		case <-activityCh:
			if !idleTimer.Stop() {
				select {
				case <-idleTimer.C:
				default:
				}
			}
			idleTimer.Reset(s.cfg.IdleTimeout)

		case <-idleTimer.C:
			s.metrics.IncIdleTimeout()
			s.logger.Info("vnc_relay_idle_timeout",
				"token", maskedToken,
				"timeout", s.cfg.IdleTimeout.String(),
			)
			closeBoth(
				websocket.StatusNormalClosure, "idle timeout",
				websocket.StatusNormalClosure, "idle timeout",
			)
			goto cleanup

		case <-s.shutdownCtx.Done():
			closeBoth(
				websocket.StatusGoingAway, "server shutting down",
				websocket.StatusGoingAway, "server shutting down",
			)
			goto cleanup

		case <-teardownDoneCh:
			goto cleanup
		}
	}

cleanup:
	// Ensure both sides are closed before waiting for pump goroutines.
	closeBoth(
		websocket.StatusNormalClosure, "",
		websocket.StatusNormalClosure, "",
	)
	pumpWg.Wait()
}

func buildUpstreamURLAndOrigin(params *UpstreamParams, defaultOrigin string, allowPrivate bool, allowInsecureWS bool) (string, string, error) {
	host := strings.TrimSpace(params.Host)
	port := int(params.Port)
	if host == "" || port <= 0 || port > 65535 {
		return "", "", errors.New("invalid upstream host or port")
	}
	if err := netguard.ValidateHost(host, allowPrivate); err != nil {
		return "", "", err
	}

	rawPath := strings.TrimSpace(params.Path)
	if rawPath == "" {
		rawPath = "/"
	} else if !strings.HasPrefix(rawPath, "/") {
		rawPath = "/" + rawPath
	}

	origin := strings.TrimSpace(params.Origin)
	if origin == "" {
		origin = strings.TrimSpace(defaultOrigin)
	}

	for _, part := range []string{host, rawPath, origin} {
		if strings.ContainsAny(part, "\r\n\x00") {
			return "", "", errors.New("upstream parameters contain illegal control characters")
		}
	}

	scheme := "wss"
	if !bool(params.Encrypt) {
		if !allowInsecureWS {
			return "", "", errors.New("insecure ws:// upstream is disabled; enable encrypt or VNC_RELAY_ALLOW_INSECURE_WS")
		}
		scheme = "ws"
	}

	unbracketedHost := strings.Trim(host, "[]")
	authority := net.JoinHostPort(unbracketedHost, strconv.Itoa(port))
	return scheme + "://" + authority + rawPath, origin, nil
}

func buildUpstreamTLSConfig(sslVerify bool, caBundle string) (*tls.Config, error) {
	tlsCfg := &tls.Config{
		MinVersion:         tls.VersionTLS12,
		InsecureSkipVerify: !sslVerify, //nolint:gosec // G402: operator-controlled upstream TLS verification flag, defaults to true
	}
	if caBundle == "" {
		return tlsCfg, nil
	}
	pemBytes, err := os.ReadFile(caBundle) //nolint:gosec // G304: caBundle path is supplied via trusted operator config
	if err != nil {
		return nil, fmt.Errorf("vncrelay: read ca-bundle %q: %w", caBundle, err)
	}
	pool := x509.NewCertPool()
	if !pool.AppendCertsFromPEM(pemBytes) {
		return nil, fmt.Errorf("vncrelay: no valid certificates in ca-bundle %q", caBundle)
	}
	tlsCfg.RootCAs = pool
	return tlsCfg, nil
}

func clientRequestsSubprotocol(r *http.Request, target string) bool {
	for _, header := range r.Header.Values("Sec-WebSocket-Protocol") {
		for _, part := range strings.Split(header, ",") {
			if strings.EqualFold(strings.TrimSpace(part), target) {
				return true
			}
		}
	}
	return false
}

func isValidWireCloseCode(code websocket.StatusCode) bool {
	if code < 1000 || code >= 5000 {
		return false
	}
	switch code {
	case websocket.StatusNoStatusRcvd,
		websocket.StatusAbnormalClosure,
		websocket.StatusTLSHandshake,
		1004:
		return false
	default:
		return true
	}
}

func truncateCloseReason(reason string) string {
	// RFC 6455 limits close control frame payload to 125 bytes (2-byte code + <=123-byte UTF-8 reason).
	const maxReasonBytes = 123
	if len(reason) <= maxReasonBytes {
		return reason
	}
	b := []byte(reason)[:maxReasonBytes]
	for len(b) > 0 && !utf8.Valid(b) {
		b = b[:len(b)-1]
	}
	return string(b)
}

func isValidRelayToken(token string) bool {
	if len(token) < minRelayTokenLen || len(token) > maxRelayTokenLen {
		return false
	}
	for i := 0; i < len(token); i++ {
		c := token[i]
		isLower := c >= 'a' && c <= 'z'
		isUpper := c >= 'A' && c <= 'Z'
		isDigit := c >= '0' && c <= '9'
		if !isLower && !isUpper && !isDigit && c != '_' && c != '-' {
			return false
		}
	}
	return true
}

func (s *Server) tryAcquireIPSlot(ip string) bool {
	if s.cfg.MaxConnectionsPerIP <= 0 {
		return true
	}
	s.quotaMu.Lock()
	defer s.quotaMu.Unlock()
	if s.activeByIP[ip] >= s.cfg.MaxConnectionsPerIP {
		return false
	}
	s.activeByIP[ip]++
	return true
}

func (s *Server) releaseIPSlot(ip string) {
	if s.cfg.MaxConnectionsPerIP <= 0 {
		return
	}
	s.quotaMu.Lock()
	defer s.quotaMu.Unlock()
	if cur := s.activeByIP[ip]; cur <= 1 {
		delete(s.activeByIP, ip)
	} else {
		s.activeByIP[ip] = cur - 1
	}
}

func (s *Server) tryAcquireServiceSlot(serviceID int64) bool {
	if serviceID <= 0 || s.cfg.MaxConnectionsPerService <= 0 {
		return true
	}
	s.quotaMu.Lock()
	defer s.quotaMu.Unlock()
	if s.activeByService[serviceID] >= s.cfg.MaxConnectionsPerService {
		return false
	}
	s.activeByService[serviceID]++
	return true
}

func (s *Server) releaseServiceSlot(serviceID int64) {
	if serviceID <= 0 || s.cfg.MaxConnectionsPerService <= 0 {
		return
	}
	s.quotaMu.Lock()
	defer s.quotaMu.Unlock()
	if cur := s.activeByService[serviceID]; cur <= 1 {
		delete(s.activeByService, serviceID)
	} else {
		s.activeByService[serviceID] = cur - 1
	}
}

func (s *Server) extractClientIP(r *http.Request) string {
	return extractClientIPWithTrustedProxies(r, s.trustedProxies)
}

func extractClientIP(r *http.Request) string {
	return extractClientIPWithTrustedProxies(r, defaultTrustedProxyPrefixes)
}

func extractClientIPWithTrustedProxies(r *http.Request, trustedProxies []netip.Prefix) string {
	remoteHost := strings.TrimSpace(r.RemoteAddr)
	if h, _, err := net.SplitHostPort(remoteHost); err == nil {
		remoteHost = h
	}
	remoteAddr, remoteOK := parseClientAddr(remoteHost)
	if remoteOK && isTrustedProxy(remoteAddr, trustedProxies) {
		// 多跳代理链路下合并全部 X-Forwarded-For 头值并从右向左剥离受信任代理，
		// 避免多头注入绕过或盲信客户端伪造的首段地址；无合法 XFF 时再回退 X-Real-IP。
		if ip, ok := parseXFFRightToLeft(r.Header.Values("X-Forwarded-For"), trustedProxies); ok {
			return ip
		}
		if realIP, ok := parseClientAddr(r.Header.Get("X-Real-IP")); ok {
			return realIP.String()
		}
	}
	if remoteOK {
		return remoteAddr.String()
	}
	if remoteHost != "" {
		return remoteHost
	}
	return "unknown"
}

func parseClientAddr(raw string) (netip.Addr, bool) {
	trimmed := strings.Trim(strings.TrimSpace(raw), "[]")
	if trimmed == "" {
		return netip.Addr{}, false
	}
	addr, err := netip.ParseAddr(trimmed)
	if err != nil {
		return netip.Addr{}, false
	}
	return addr.Unmap(), true
}

func isTrustedProxy(addr netip.Addr, trusted []netip.Prefix) bool {
	for _, pfx := range trusted {
		if pfx.Contains(addr) {
			return true
		}
	}
	return false
}

func parseXFFRightToLeft(headerValues []string, trusted []netip.Prefix) (string, bool) {
	if len(headerValues) == 0 {
		return "", false
	}
	var entries []string
	for _, header := range headerValues {
		for _, part := range strings.Split(header, ",") {
			if trimmed := strings.TrimSpace(part); trimmed != "" {
				entries = append(entries, trimmed)
			}
		}
	}
	var lastValid netip.Addr
	var hasValid bool
	for i := len(entries) - 1; i >= 0; i-- {
		addr, ok := parseClientAddr(entries[i])
		if !ok {
			if hasValid {
				return lastValid.String(), true
			}
			return "", false
		}
		lastValid = addr
		hasValid = true
		if !isTrustedProxy(addr, trusted) {
			return addr.String(), true
		}
	}
	if hasValid {
		return lastValid.String(), true
	}
	return "", false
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

type ipBucket struct {
	tokens   float64
	lastSeen time.Time
}

type consumeRateLimiter struct {
	mu         sync.Mutex
	ratePerSec float64
	burst      float64
	maxEntries int
	idleTTL    time.Duration
	now        func() time.Time
	lastSweep  time.Time
	buckets    map[string]*ipBucket
}

func newConsumeRateLimiter(ratePerSec float64, burst int, maxEntries int, idleTTL time.Duration, now func() time.Time) *consumeRateLimiter {
	if now == nil {
		now = time.Now
	}
	if burst <= 0 {
		burst = defaultConsumeRateBurst
	}
	if ratePerSec <= 0 {
		ratePerSec = defaultConsumeRatePerSec
	}
	if maxEntries <= 0 {
		maxEntries = defaultConsumeRateMaxEntries
	}
	if idleTTL <= 0 {
		idleTTL = defaultConsumeRateIdleTTL
	}
	return &consumeRateLimiter{
		ratePerSec: ratePerSec,
		burst:      float64(burst),
		maxEntries: maxEntries,
		idleTTL:    idleTTL,
		now:        now,
		lastSweep:  now(),
		buckets:    make(map[string]*ipBucket),
	}
}

func (l *consumeRateLimiter) Allow(ip string) bool {
	now := l.now()

	l.mu.Lock()
	defer l.mu.Unlock()

	if now.Sub(l.lastSweep) >= time.Minute || len(l.buckets) >= l.maxEntries {
		l.evictIdleLocked(now)
		l.lastSweep = now
	}

	b, ok := l.buckets[ip]
	if !ok {
		if len(l.buckets) >= l.maxEntries {
			l.evictOldestLocked()
		}
		b = &ipBucket{
			tokens:   l.burst,
			lastSeen: now,
		}
		l.buckets[ip] = b
	} else {
		elapsed := now.Sub(b.lastSeen).Seconds()
		if elapsed > 0 {
			b.tokens += elapsed * l.ratePerSec
			if b.tokens > l.burst {
				b.tokens = l.burst
			}
		}
		b.lastSeen = now
	}

	if b.tokens < 1.0 {
		return false
	}
	b.tokens -= 1.0
	return true
}

func (l *consumeRateLimiter) evictIdleLocked(now time.Time) {
	for k, b := range l.buckets {
		if now.Sub(b.lastSeen) >= l.idleTTL {
			delete(l.buckets, k)
		}
	}
}

func (l *consumeRateLimiter) evictOldestLocked() {
	var oldestKey string
	var oldestTime time.Time
	first := true
	for k, b := range l.buckets {
		if first || b.lastSeen.Before(oldestTime) {
			oldestKey = k
			oldestTime = b.lastSeen
			first = false
		}
	}
	if !first {
		delete(l.buckets, oldestKey)
	}
}

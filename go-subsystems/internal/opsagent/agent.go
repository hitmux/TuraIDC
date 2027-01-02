package opsagent

import (
	"context"
	"errors"
	"fmt"
	"io"
	"log/slog"
	"net"
	"net/http"
	"os"
	"sync"
	"time"

	"github.com/caokai674/TuraIDC/go-subsystems/pkg/internalauth"
	"github.com/caokai674/TuraIDC/go-subsystems/pkg/logx"
)

const (
	maxProbeBodyDrainBytes = 64 * 1024
	maxResponseHeaderBytes = 64 << 10 // 64 KiB cap on upstream HTTP response headers
	maxServerHeaderBytes   = 16 << 10 // 16 KiB cap on inbound HTTP request headers
)

// ProbeResult captures one HTTP probe execution.
type ProbeResult struct {
	Target              string
	URL                 string
	OK                  bool
	StatusCode          int
	DurationMS          int64
	ConsecutiveFailures int64
	Error               string
}

// Option customizes Agent construction (e.g. deterministic clock for tests).
type Option func(*agentOptions)

type agentOptions struct {
	now func() time.Time
}

// WithClock overrides the time source used by the agent and archiver.
func WithClock(now func() time.Time) Option {
	return func(o *agentOptions) {
		if now != nil {
			o.now = now
		}
	}
}

// Agent runs continuous lightweight health/readiness probes and optional
// streaming gzip log archiving with Prometheus observability.
type Agent struct {
	cfg             Config
	logger          *slog.Logger
	metrics         *Metrics
	signer          *internalauth.Signer
	httpClient      *http.Client
	flushHTTPClient *http.Client
	archiver        *LogArchiver
	now             func() time.Time

	mu                sync.Mutex
	prevFailureCounts map[string]int64
}

// NewAgent validates cfg and constructs a ready-to-run ops-agent.
func NewAgent(cfg Config, logger *slog.Logger, opts ...Option) (*Agent, error) {
	if err := cfg.Validate(); err != nil {
		return nil, err
	}
	if logger == nil {
		logger = logx.NewLogger(os.Stderr, logx.ParseLevel(cfg.LogLevel))
	}

	var aOpts agentOptions
	for _, opt := range opts {
		if opt != nil {
			opt(&aOpts)
		}
	}
	if aOpts.now == nil {
		aOpts.now = time.Now
	}

	var signer *internalauth.Signer
	if cfg.InternalSecret != "" {
		var signerOpts []internalauth.Option
		signerOpts = append(signerOpts, internalauth.WithClock(aOpts.now))
		var err error
		signer, err = internalauth.NewSigner(cfg.InternalSecret, signerOpts...)
		if err != nil {
			return nil, err
		}
	}

	metrics := NewMetrics()

	var archiver *LogArchiver
	if cfg.LogArchiveDir != "" {
		var err error
		archiver, err = NewLogArchiver(
			cfg.LogArchiveDir,
			cfg.LogRetentionDays,
			cfg.LogMaxBytes,
			cfg.LogArchiveDryRun,
			logger,
			metrics,
			aOpts.now,
		)
		if err != nil {
			return nil, err
		}
	}

	transport := &http.Transport{
		Proxy:                  nil,
		MaxResponseHeaderBytes: maxResponseHeaderBytes,
		MaxIdleConns:           8,
		MaxIdleConnsPerHost:    4,
		IdleConnTimeout:        60 * time.Second,
	}

	noRedirect := func(_ *http.Request, _ []*http.Request) error {
		return http.ErrUseLastResponse
	}

	httpClient := &http.Client{
		Transport:     transport,
		Timeout:       cfg.ProbeTimeout,
		CheckRedirect: noRedirect,
	}

	flushHTTPClient := &http.Client{
		Transport:     transport,
		Timeout:       cfg.FlushIPBanTimeout,
		CheckRedirect: noRedirect,
	}

	return &Agent{
		cfg:               cfg,
		logger:            logger,
		metrics:           metrics,
		signer:            signer,
		httpClient:        httpClient,
		flushHTTPClient:   flushHTTPClient,
		archiver:          archiver,
		now:               aOpts.now,
		prevFailureCounts: make(map[string]int64, 2),
	}, nil
}

// Metrics returns the agent's telemetry registry.
func (a *Agent) Metrics() *Metrics {
	return a.metrics
}

// Archiver returns the configured LogArchiver, or nil if archiving is disabled.
func (a *Agent) Archiver() *LogArchiver {
	return a.archiver
}

// ProbeOnce runs a single probe pass across all configured probe URLs.
func (a *Agent) ProbeOnce(ctx context.Context) []ProbeResult {
	var results []ProbeResult
	if a.cfg.HealthURL != "" {
		results = append(results, a.probeTarget(ctx, "health", a.cfg.HealthURL))
	}
	if a.cfg.ReadyURL != "" {
		results = append(results, a.probeTarget(ctx, "ready", a.cfg.ReadyURL))
	}
	return results
}

// FlushIPBanHitsOnce triggers a single signed POST request to Laravel's
// internal IP-ban hit-flush endpoint when OPS_AGENT_FLUSH_IP_BAN_URL is set.
func (a *Agent) FlushIPBanHitsOnce(ctx context.Context) error {
	if a.cfg.FlushIPBanURL == "" {
		return nil
	}
	if a.signer == nil {
		return errors.New("opsagent: flush-ip-ban-url configured without internal HMAC signer")
	}

	a.metrics.IncIPBanFlushRuns()
	flushCtx, cancel := context.WithTimeout(ctx, a.cfg.FlushIPBanTimeout)
	defer cancel()

	req, err := http.NewRequestWithContext(flushCtx, http.MethodPost, a.cfg.FlushIPBanURL, nil)
	if err != nil {
		a.metrics.IncIPBanFlushErrors()
		return fmt.Errorf("opsagent: build ip-ban flush request: %w", err)
	}
	if a.cfg.InternalAPIHost != "" {
		req.Host = a.cfg.InternalAPIHost
	}
	req.Header.Set("Accept", "application/json")
	req.Header.Set("User-Agent", "turaidc-edge-ops-agent")
	if err := a.signer.SignRequest(req, nil); err != nil {
		a.metrics.IncIPBanFlushErrors()
		return fmt.Errorf("opsagent: sign ip-ban flush request: %w", err)
	}

	resp, err := a.flushHTTPClient.Do(req)
	if err != nil {
		a.metrics.IncIPBanFlushErrors()
		return fmt.Errorf("opsagent: ip-ban flush request failed: %w", err)
	}
	defer func() { _ = resp.Body.Close() }()
	_, _ = io.Copy(io.Discard, io.LimitReader(resp.Body, maxProbeBodyDrainBytes))

	if resp.StatusCode < 200 || resp.StatusCode >= 300 {
		a.metrics.IncIPBanFlushErrors()
		return fmt.Errorf("opsagent: ip-ban flush unexpected status %d", resp.StatusCode)
	}
	return nil
}

// ArchiveOnce executes one streaming gzip archive pass if LogArchiveDir is configured.
func (a *Agent) ArchiveOnce(ctx context.Context) (ArchiveReport, error) {
	if a.archiver == nil {
		return ArchiveReport{}, nil
	}
	return a.archiver.ArchiveOnce(ctx)
}

func (a *Agent) probeTarget(ctx context.Context, target, targetURL string) ProbeResult {
	start := time.Now()
	probeCtx, cancel := context.WithTimeout(ctx, a.cfg.ProbeTimeout)
	defer cancel()

	res := ProbeResult{
		Target: target,
		URL:    targetURL,
	}

	req, err := http.NewRequestWithContext(probeCtx, http.MethodGet, targetURL, nil)
	if err != nil {
		res.DurationMS = time.Since(start).Milliseconds()
		res.Error = logx.SanitizeURLError(err)
		a.finishProbe(&res)
		return res
	}
	if a.cfg.InternalAPIHost != "" && validateLoopbackHTTPURL(targetURL) == nil {
		req.Host = a.cfg.InternalAPIHost
	}
	req.Header.Set("User-Agent", "turaidc-edge-ops-agent/1")

	resp, err := a.httpClient.Do(req)
	if err != nil {
		res.DurationMS = time.Since(start).Milliseconds()
		res.Error = logx.SanitizeURLError(err)
		a.finishProbe(&res)
		return res
	}
	// Drain bounded body to allow HTTP keep-alive connection reuse without unbounded memory growth.
	_, _ = io.CopyN(io.Discard, resp.Body, maxProbeBodyDrainBytes)
	_ = resp.Body.Close()

	res.StatusCode = resp.StatusCode
	res.DurationMS = time.Since(start).Milliseconds()
	if resp.StatusCode >= 200 && resp.StatusCode < 300 {
		res.OK = true
	} else {
		res.Error = fmt.Sprintf("unexpected HTTP status %d", resp.StatusCode)
	}
	a.finishProbe(&res)
	return res
}

func (a *Agent) finishProbe(res *ProbeResult) {
	a.mu.Lock()
	prevFailures := a.prevFailureCounts[res.Target]
	consecutive := a.metrics.RecordProbe(res.Target, res.OK)
	res.ConsecutiveFailures = consecutive
	a.prevFailureCounts[res.Target] = consecutive
	a.mu.Unlock()

	safeURL := logx.SanitizeURL(res.URL)
	safeErr := ""
	if res.Error != "" {
		safeErr = logx.SanitizeURLError(errors.New(res.Error))
	}

	if res.OK {
		if prevFailures > 0 {
			a.logger.Info("ops_agent_probe_recovered",
				"target", res.Target,
				"url", safeURL,
				"status_code", res.StatusCode,
				"duration_ms", res.DurationMS,
				"previous_consecutive_failures", prevFailures,
			)
		} else {
			a.logger.Debug("ops_agent_probe_ok",
				"target", res.Target,
				"url", safeURL,
				"status_code", res.StatusCode,
				"duration_ms", res.DurationMS,
			)
		}
		return
	}

	if consecutive >= int64(a.cfg.AlertThreshold) {
		a.metrics.IncProbeAlerts()
		a.logger.Error("ops_agent_probe_alert",
			"target", res.Target,
			"url", safeURL,
			"status_code", res.StatusCode,
			"consecutive_failures", consecutive,
			"alert_threshold", a.cfg.AlertThreshold,
			"duration_ms", res.DurationMS,
			"error", safeErr,
		)
		return
	}

	a.logger.Warn("ops_agent_probe_failed",
		"target", res.Target,
		"url", safeURL,
		"status_code", res.StatusCode,
		"consecutive_failures", consecutive,
		"alert_threshold", a.cfg.AlertThreshold,
		"duration_ms", res.DurationMS,
		"error", safeErr,
	)
}

func (a *Agent) newMetricsServer() *http.Server {
	return &http.Server{
		Handler:           a.metrics.Handler(),
		ReadHeaderTimeout: 5 * time.Second,
		ReadTimeout:       10 * time.Second,
		WriteTimeout:      10 * time.Second,
		IdleTimeout:       60 * time.Second,
		MaxHeaderBytes:    maxServerHeaderBytes,
	}
}

func (a *Agent) runSafely(worker string, fn func()) {
	defer func() {
		if rec := recover(); rec != nil {
			a.logger.Error("ops_agent_worker_panic",
				"worker", worker,
				"panic", sanitizePanicValue(rec),
			)
		}
	}()
	fn()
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

// Run starts the metrics/health server, probe loop, and optional log archive
// loop, blocking until ctx is canceled or a fatal error occurs.
func (a *Agent) Run(ctx context.Context) error {
	var metricsServer *http.Server
	var metricsLn net.Listener
	var err error

	if a.cfg.MetricsAddr != "" {
		metricsLn, err = net.Listen("tcp", a.cfg.MetricsAddr)
		if err != nil {
			return fmt.Errorf("opsagent: listen metrics %s: %w", a.cfg.MetricsAddr, err)
		}
		metricsServer = a.newMetricsServer()
	}

	errCh := make(chan error, 1)
	if metricsServer != nil {
		go func() {
			defer func() {
				if rec := recover(); rec != nil {
					a.logger.Error("ops_agent_worker_panic",
						"worker", "metrics_server",
						"panic", sanitizePanicValue(rec),
					)
				}
			}()
			if serveErr := metricsServer.Serve(metricsLn); serveErr != nil && !errors.Is(serveErr, http.ErrServerClosed) {
				errCh <- fmt.Errorf("opsagent: metrics server: %w", serveErr)
			}
		}()
	}

	a.metrics.SetReady(true)
	a.logger.Info("ops_agent_started",
		"health_url", logx.SanitizeURL(a.cfg.HealthURL),
		"ready_url", logx.SanitizeURL(a.cfg.ReadyURL),
		"probe_interval", a.cfg.ProbeInterval.String(),
		"alert_threshold", a.cfg.AlertThreshold,
		"metrics_addr", a.cfg.MetricsAddr,
		"hmac_signing_enabled", a.signer != nil,
		"log_archive_dir", a.cfg.LogArchiveDir,
		"log_archive_dry_run", a.cfg.LogArchiveDryRun,
	)

	loopCtx, loopCancel := context.WithCancel(ctx)
	var loopWg sync.WaitGroup

	// Probe loop: immediate initial probe + periodic ticks.
	loopWg.Add(1)
	go func() {
		defer loopWg.Done()
		defer func() {
			if rec := recover(); rec != nil {
				a.logger.Error("ops_agent_worker_panic",
					"worker", "probe_loop",
					"panic", sanitizePanicValue(rec),
				)
			}
		}()
		a.runSafely("probe", func() {
			a.ProbeOnce(loopCtx)
		})

		ticker := time.NewTicker(a.cfg.ProbeInterval)
		defer ticker.Stop()
		for {
			select {
			case <-loopCtx.Done():
				return
			case <-ticker.C:
				a.runSafely("probe", func() {
					a.ProbeOnce(loopCtx)
				})
			}
		}
	}()

	// Optional log archiver loop.
	if a.archiver != nil {
		loopWg.Add(1)
		go func() {
			defer loopWg.Done()
			defer func() {
				if rec := recover(); rec != nil {
					a.logger.Error("ops_agent_worker_panic",
						"worker", "archive_loop",
						"panic", sanitizePanicValue(rec),
					)
				}
			}()
			ticker := time.NewTicker(a.cfg.LogArchiveInterval)
			defer ticker.Stop()
			for {
				select {
				case <-loopCtx.Done():
					return
				case <-ticker.C:
					a.runSafely("archive", func() {
						if _, archErr := a.ArchiveOnce(loopCtx); archErr != nil && !errors.Is(archErr, context.Canceled) {
							a.logger.Warn("ops_agent_archive_pass_failed", "error", archErr.Error())
						}
					})
				}
			}
		}()
	}

	// Optional signed IP-ban hit-flush loop.
	if a.cfg.FlushIPBanURL != "" {
		loopWg.Add(1)
		go func() {
			defer loopWg.Done()
			defer func() {
				if rec := recover(); rec != nil {
					a.logger.Error("ops_agent_worker_panic",
						"worker", "flush_ip_ban_loop",
						"panic", sanitizePanicValue(rec),
					)
				}
			}()
			ticker := time.NewTicker(a.cfg.FlushIPBanInterval)
			defer ticker.Stop()
			for {
				select {
				case <-loopCtx.Done():
					return
				case <-ticker.C:
					a.runSafely("flush_ip_ban", func() {
						if flushErr := a.FlushIPBanHitsOnce(loopCtx); flushErr != nil && !errors.Is(flushErr, context.Canceled) {
							a.logger.Warn("ops_agent_ip_ban_flush_failed", "error", logx.SanitizeURLError(flushErr))
						}
					})
				}
			}
		}()
	}

	var runErr error
	select {
	case <-ctx.Done():
	case runErr = <-errCh:
	}

	a.metrics.SetReady(false)
	a.logger.Info("ops_agent_shutting_down")
	loopCancel()

	shutdownCtx, cancel := context.WithTimeout(context.Background(), a.cfg.ShutdownTimeout)
	defer cancel()

	if metricsServer != nil {
		if err := metricsServer.Shutdown(shutdownCtx); err != nil {
			a.logger.Warn("ops_agent_metrics_shutdown_forced_close", "error", err.Error())
			_ = metricsServer.Close()
		}
	}

	done := make(chan struct{})
	go func() {
		loopWg.Wait()
		close(done)
	}()
	select {
	case <-done:
	case <-shutdownCtx.Done():
		a.logger.Warn("ops_agent_shutdown_timeout")
	}

	if tr, ok := a.httpClient.Transport.(*http.Transport); ok {
		tr.CloseIdleConnections()
	}

	a.logger.Info("ops_agent_stopped")
	return runErr
}

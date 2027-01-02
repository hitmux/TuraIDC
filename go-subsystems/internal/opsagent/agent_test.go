package opsagent

import (
	"bytes"
	"compress/gzip"
	"context"
	"errors"
	"fmt"
	"io"
	"log/slog"
	"net"
	"net/http"
	"net/http/httptest"
	"os"
	"path/filepath"
	"strings"
	"sync"
	"sync/atomic"
	"testing"
	"time"

	"github.com/caokai674/TuraIDC/go-subsystems/pkg/internalauth"
	"github.com/caokai674/TuraIDC/go-subsystems/pkg/logx"
)

type syncBuffer struct {
	mu  sync.Mutex
	buf bytes.Buffer
}

func (b *syncBuffer) Write(p []byte) (int, error) {
	b.mu.Lock()
	defer b.mu.Unlock()
	return b.buf.Write(p)
}

func (b *syncBuffer) String() string {
	b.mu.Lock()
	defer b.mu.Unlock()
	return b.buf.String()
}

func freeMetricsAddr(t *testing.T) string {
	t.Helper()
	ln, err := net.Listen("tcp", "127.0.0.1:0")
	if err != nil {
		t.Fatalf("net.Listen: %v", err)
	}
	addr := ln.Addr().String()
	_ = ln.Close()
	return addr
}

func TestConfig_DefaultsAndParsing(t *testing.T) {
	t.Parallel()

	cfg, err := LoadConfig(nil, func(string) (string, bool) { return "", false })
	if err != nil {
		t.Fatalf("LoadConfig default failed: %v", err)
	}
	if cfg.ProbeInterval != DefaultProbeInterval || cfg.MetricsAddr != DefaultMetricsAddr {
		t.Fatalf("unexpected defaults: %+v", cfg)
	}
	if cfg.InternalSecret != "" || cfg.LogArchiveDir != "" {
		t.Fatalf("optional fields should default empty: %+v", cfg)
	}

	cfg2, err := LoadConfig([]string{"--log-archive-dry-run=true"}, func(key string) (string, bool) {
		switch key {
		case "OPS_AGENT_HEALTH_URL":
			return "http://127.0.0.1:9000/health", true
		case "OPS_AGENT_READY_URL":
			return "", true
		case "OPS_AGENT_PROBE_INTERVAL":
			return "5s", true
		case "OPS_AGENT_METRICS_ADDR":
			return "", true
		case "OPS_AGENT_INTERNAL_SECRET":
			return "ops-optional-secret", true
		case "OPS_AGENT_LOG_ARCHIVE_DIR":
			return "/var/log/turaidc", true
		default:
			return "", false
		}
	})
	if err != nil {
		t.Fatalf("LoadConfig custom failed: %v", err)
	}
	if cfg2.HealthURL != "http://127.0.0.1:9000/health" || cfg2.ReadyURL != "" {
		t.Fatalf("unexpected probe URLs: health=%q ready=%q", cfg2.HealthURL, cfg2.ReadyURL)
	}
	if cfg2.MetricsAddr != "" || cfg2.InternalSecret != "ops-optional-secret" || !cfg2.LogArchiveDryRun {
		t.Fatalf("unexpected custom config: %+v", cfg2)
	}

	// Invalid URL must fail validation.
	if _, err := LoadConfig([]string{"--health-url=ftp://invalid"}, nil); !errors.Is(err, ErrInvalidConfig) {
		t.Fatalf("expected ErrInvalidConfig for ftp URL, got %v", err)
	}
}

func TestAgent_ProbeConsecutiveFailuresAlertAndRecovery(t *testing.T) {
	t.Parallel()

	var healthStatus atomic.Int32
	healthStatus.Store(http.StatusOK)

	targetSrv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		switch r.URL.Path {
		case "/api/health":
			w.WriteHeader(int(healthStatus.Load()))
			_, _ = w.Write([]byte(`{"status":"check"}`))
		case "/api/ready":
			w.WriteHeader(http.StatusOK)
			_, _ = w.Write([]byte(`{"status":"ready"}`))
		default:
			http.NotFound(w, r)
		}
	}))
	defer targetSrv.Close()

	var logs syncBuffer
	logger := logx.NewLogger(&logs, slog.LevelDebug)

	cfg := DefaultConfig()
	cfg.HealthURL = targetSrv.URL + "/api/health"
	cfg.ReadyURL = targetSrv.URL + "/api/ready"
	cfg.AlertThreshold = 2
	cfg.MetricsAddr = ""

	agent, err := NewAgent(cfg, logger)
	if err != nil {
		t.Fatalf("NewAgent: %v", err)
	}

	ctx := context.Background()

	// Pass 1: healthy.
	res := agent.ProbeOnce(ctx)
	if len(res) != 2 || !res[0].OK || !res[1].OK {
		t.Fatalf("expected both probes healthy, got %+v", res)
	}
	if agent.Metrics().HealthUp() != 1 || agent.Metrics().ReadyUp() != 1 {
		t.Fatalf("expected up gauges=1, got health=%d ready=%d", agent.Metrics().HealthUp(), agent.Metrics().ReadyUp())
	}

	// Switch /api/health to 503.
	healthStatus.Store(http.StatusServiceUnavailable)

	// Failure 1: warning only, below AlertThreshold=2.
	res = agent.ProbeOnce(ctx)
	if res[0].OK || res[0].ConsecutiveFailures != 1 {
		t.Fatalf("expected 1 consecutive failure, got %+v", res[0])
	}
	if agent.Metrics().ProbeAlertsTotal() != 0 {
		t.Fatalf("ProbeAlertsTotal = %d, want 0 before threshold", agent.Metrics().ProbeAlertsTotal())
	}

	// Failure 2: reaches AlertThreshold=2 -> emits structured JSON ops_agent_probe_alert.
	res = agent.ProbeOnce(ctx)
	if res[0].OK || res[0].ConsecutiveFailures != 2 {
		t.Fatalf("expected 2 consecutive failures, got %+v", res[0])
	}
	if agent.Metrics().ProbeAlertsTotal() != 1 {
		t.Fatalf("ProbeAlertsTotal = %d, want 1", agent.Metrics().ProbeAlertsTotal())
	}
	if !strings.Contains(logs.String(), `"msg":"ops_agent_probe_alert"`) {
		t.Fatalf("expected structured ops_agent_probe_alert log, got:\n%s", logs.String())
	}

	// Recover /api/health to 200 -> consecutive failures reset, recovery log emitted.
	healthStatus.Store(http.StatusOK)
	res = agent.ProbeOnce(ctx)
	if !res[0].OK || res[0].ConsecutiveFailures != 0 {
		t.Fatalf("expected health recovery, got %+v", res[0])
	}
	if agent.Metrics().HealthUp() != 1 || agent.Metrics().ConsecutiveFailures("health") != 0 {
		t.Fatalf("expected recovered metrics, got up=%d failures=%d", agent.Metrics().HealthUp(), agent.Metrics().ConsecutiveFailures("health"))
	}
	if !strings.Contains(logs.String(), `"msg":"ops_agent_probe_recovered"`) {
		t.Fatalf("expected ops_agent_probe_recovered log, got:\n%s", logs.String())
	}
}

func TestAgent_ProbesNeverAttachInternalHMACHeaders(t *testing.T) {
	t.Parallel()

	const secret = "ops-agent-probe-hmac-secret-32b"

	var sawAuthHeader atomic.Bool
	var probeCount atomic.Int32
	targetSrv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if r.Header.Get(internalauth.HeaderTimestamp) != "" ||
			r.Header.Get(internalauth.HeaderNonce) != "" ||
			r.Header.Get(internalauth.HeaderSignature) != "" {
			sawAuthHeader.Store(true)
		}
		probeCount.Add(1)
		w.WriteHeader(http.StatusOK)
	}))
	defer targetSrv.Close()

	cfg := DefaultConfig()
	cfg.HealthURL = targetSrv.URL + "/api/health"
	cfg.ReadyURL = targetSrv.URL + "/api/ready"
	cfg.InternalSecret = secret
	cfg.MetricsAddr = ""

	agent, err := NewAgent(cfg, logx.NewLogger(io.Discard, slog.LevelError))
	if err != nil {
		t.Fatalf("NewAgent: %v", err)
	}

	res := agent.ProbeOnce(context.Background())
	if len(res) != 2 || !res[0].OK || !res[1].OK {
		t.Fatalf("expected probes OK, got %+v", res)
	}
	if probeCount.Load() != 2 {
		t.Fatalf("probeCount = %d, want 2", probeCount.Load())
	}
	if sawAuthHeader.Load() {
		t.Fatalf("public health/ready probes must NOT carry internal HMAC headers")
	}
}

func TestArchiver_StreamingGzipDryRunAndReal(t *testing.T) {
	t.Parallel()

	rootDir := t.TempDir()
	now := time.Date(2026, 12, 26, 12, 0, 0, 0, time.UTC)

	// 1. Aged log file (10 days old, small).
	oldPath := filepath.Join(rootDir, "laravel-2026-12-16.log")
	oldContent := []byte("2026-12-16 INFO old log line 1\n2026-12-16 INFO old log line 2\n")
	if err := os.WriteFile(oldPath, oldContent, 0o600); err != nil {
		t.Fatalf("write old.log: %v", err)
	}
	oldTime := now.Add(-10 * 24 * time.Hour)
	if err := os.Chtimes(oldPath, oldTime, oldTime); err != nil {
		t.Fatalf("chtimes old.log: %v", err)
	}

	// 2. Oversized log file (> 64 KiB, spanning multiple 32 KiB streaming buffers).
	subDir := filepath.Join(rootDir, "workers")
	if err := os.MkdirAll(subDir, 0o755); err != nil {
		t.Fatalf("mkdir workers: %v", err)
	}
	bigPath := filepath.Join(subDir, "queue-2026-12-24.log")
	bigContent := bytes.Repeat([]byte("2026-12-24 worker-job-payload-line-0123456789abcdef\n"), 2000) // ~104 KiB
	if err := os.WriteFile(bigPath, bigContent, 0o600); err != nil {
		t.Fatalf("write big.log: %v", err)
	}
	coldTime := now.Add(-10 * time.Minute)
	if err := os.Chtimes(bigPath, coldTime, coldTime); err != nil {
		t.Fatalf("chtimes big.log: %v", err)
	}

	// 3. Fresh small log file (must NOT be archived).
	freshPath := filepath.Join(rootDir, "current.log")
	if err := os.WriteFile(freshPath, []byte("fresh line\n"), 0o600); err != nil {
		t.Fatalf("write current.log: %v", err)
	}

	// 4. Already compressed file (must be skipped).
	existingGz := filepath.Join(rootDir, "already.log.gz")
	if err := os.WriteFile(existingGz, []byte("pre-compressed"), 0o600); err != nil {
		t.Fatalf("write already.log.gz: %v", err)
	}
	_ = os.Chtimes(existingGz, oldTime, oldTime)

	// Step A: Dry-run must identify both files without touching disk.
	metrics := NewMetrics()
	dryArchiver, err := NewLogArchiver(rootDir, 7, 64*1024, true, logx.NewLogger(io.Discard, slog.LevelInfo), metrics, func() time.Time { return now })
	if err != nil {
		t.Fatalf("NewLogArchiver dry-run: %v", err)
	}
	dryReport, err := dryArchiver.ArchiveOnce(context.Background())
	if err != nil {
		t.Fatalf("dry ArchiveOnce: %v", err)
	}
	if len(dryReport.Entries) != 2 {
		t.Fatalf("dry-run entries = %d, want 2; report=%+v", len(dryReport.Entries), dryReport)
	}
	for _, e := range dryReport.Entries {
		if !e.DryRun {
			t.Fatalf("expected DryRun=true on entry %+v", e)
		}
		if _, err := os.Stat(e.ArchivePath); !os.IsNotExist(err) {
			t.Fatalf("dry-run must not create archive %s", e.ArchivePath)
		}
		if _, err := os.Stat(e.SourcePath); err != nil {
			t.Fatalf("dry-run must preserve source %s: %v", e.SourcePath, err)
		}
	}

	// Step B: Real compression pass.
	realArchiver, err := NewLogArchiver(rootDir, 7, 64*1024, false, logx.NewLogger(io.Discard, slog.LevelInfo), metrics, func() time.Time { return now })
	if err != nil {
		t.Fatalf("NewLogArchiver real: %v", err)
	}
	realReport, err := realArchiver.ArchiveOnce(context.Background())
	if err != nil {
		t.Fatalf("real ArchiveOnce: %v", err)
	}
	if len(realReport.Entries) != 2 || realReport.Errors != 0 {
		t.Fatalf("unexpected real report: %+v", realReport)
	}

	// Verify originals removed and .gz files decompress byte-for-byte identically.
	verifyGz := func(srcPath string, want []byte) {
		t.Helper()
		if _, err := os.Stat(srcPath); !os.IsNotExist(err) {
			t.Fatalf("expected original %s to be removed after archiving", srcPath)
		}
		gzPath := srcPath + ".gz"
		f, err := os.Open(gzPath)
		if err != nil {
			t.Fatalf("open %s: %v", gzPath, err)
		}
		defer func() { _ = f.Close() }()
		gr, err := gzip.NewReader(f)
		if err != nil {
			t.Fatalf("gzip.NewReader(%s): %v", gzPath, err)
		}
		defer func() { _ = gr.Close() }()
		got, err := io.ReadAll(gr)
		if err != nil {
			t.Fatalf("read gzip %s: %v", gzPath, err)
		}
		if !bytes.Equal(got, want) {
			t.Fatalf("decompressed content mismatch for %s: len(got)=%d len(want)=%d", gzPath, len(got), len(want))
		}
	}

	verifyGz(oldPath, oldContent)
	verifyGz(bigPath, bigContent)

	// Fresh and already-.gz files must remain untouched.
	if _, err := os.Stat(freshPath); err != nil {
		t.Fatalf("fresh file should remain untouched: %v", err)
	}
	if _, err := os.Stat(existingGz); err != nil {
		t.Fatalf("existing .gz should remain untouched: %v", err)
	}

	if metrics.ArchivedFilesTotal() != 2 {
		t.Fatalf("ArchivedFilesTotal = %d, want 2", metrics.ArchivedFilesTotal())
	}
	wantBytes := uint64(len(oldContent) + len(bigContent))
	if metrics.ArchivedBytesTotal() != wantBytes {
		t.Fatalf("ArchivedBytesTotal = %d, want %d", metrics.ArchivedBytesTotal(), wantBytes)
	}
}

func TestArchiver_PathTraversalAndSymlinkEscapeBlocked(t *testing.T) {
	t.Parallel()

	baseDir := t.TempDir()
	rootDir := filepath.Join(baseDir, "logs")
	outsideDir := filepath.Join(baseDir, "outside")
	if err := os.MkdirAll(rootDir, 0o755); err != nil {
		t.Fatalf("mkdir rootDir: %v", err)
	}
	if err := os.MkdirAll(outsideDir, 0o755); err != nil {
		t.Fatalf("mkdir outsideDir: %v", err)
	}

	secretFile := filepath.Join(outsideDir, "secret.log")
	if err := os.WriteFile(secretFile, []byte("sensitive-outside-data\n"), 0o600); err != nil {
		t.Fatalf("write secretFile: %v", err)
	}
	oldTime := time.Now().Add(-30 * 24 * time.Hour)
	_ = os.Chtimes(secretFile, oldTime, oldTime)

	// Direct traversal paths must be rejected by ValidatePathWithinRoot.
	traversalCases := []string{
		"../outside/secret.log",
		"sub/../../outside/secret.log",
		secretFile,
		".",
		"",
		"bad\x00name.log",
	}
	for _, tc := range traversalCases {
		if _, err := ValidatePathWithinRoot(rootDir, tc); !errors.Is(err, ErrPathEscape) {
			t.Fatalf("ValidatePathWithinRoot(%q) = %v, want ErrPathEscape", tc, err)
		}
	}

	// Symlink file pointing outside rootDir must be rejected.
	escapeFileLink := filepath.Join(rootDir, "escape.log")
	if err := os.Symlink(secretFile, escapeFileLink); err != nil {
		t.Fatalf("symlink file: %v", err)
	}
	if _, err := ValidatePathWithinRoot(rootDir, escapeFileLink); !errors.Is(err, ErrPathEscape) {
		t.Fatalf("ValidatePathWithinRoot(symlink file) = %v, want ErrPathEscape", err)
	}

	// Symlink directory pointing outside rootDir must be rejected.
	escapeDirLink := filepath.Join(rootDir, "escape-dir")
	if err := os.Symlink(outsideDir, escapeDirLink); err != nil {
		t.Fatalf("symlink dir: %v", err)
	}
	if _, err := ValidatePathWithinRoot(rootDir, filepath.Join(escapeDirLink, "secret.log")); !errors.Is(err, ErrPathEscape) {
		t.Fatalf("ValidatePathWithinRoot(via symlink dir) = %v, want ErrPathEscape", err)
	}

	// Full ArchiveOnce walk must block symlinks and leave outside secret untouched.
	metrics := NewMetrics()
	archiver, err := NewLogArchiver(rootDir, 1, 1, false, logx.NewLogger(io.Discard, slog.LevelWarn), metrics, nil)
	if err != nil {
		t.Fatalf("NewLogArchiver: %v", err)
	}
	report, err := archiver.ArchiveOnce(context.Background())
	if err != nil {
		t.Fatalf("ArchiveOnce: %v", err)
	}
	if report.BlockedPaths < 2 {
		t.Fatalf("BlockedPaths = %d, want >= 2 (file + dir symlinks)", report.BlockedPaths)
	}
	if len(report.Entries) != 0 {
		t.Fatalf("expected 0 archived entries, got %+v", report.Entries)
	}
	if _, err := os.Stat(secretFile); err != nil {
		t.Fatalf("outside secret file must remain untouched: %v", err)
	}
	if _, err := os.Stat(secretFile + ".gz"); !os.IsNotExist(err) {
		t.Fatalf("outside secret file must never be compressed")
	}
}

func TestAgent_RunMetricsAndGracefulShutdown(t *testing.T) {
	t.Parallel()

	targetSrv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		w.WriteHeader(http.StatusOK)
	}))
	defer targetSrv.Close()

	metricsAddr := freeMetricsAddr(t)
	cfg := DefaultConfig()
	cfg.HealthURL = targetSrv.URL + "/api/health"
	cfg.ReadyURL = targetSrv.URL + "/api/ready"
	cfg.ProbeInterval = 50 * time.Millisecond
	cfg.MetricsAddr = metricsAddr

	agent, err := NewAgent(cfg, logx.NewLogger(io.Discard, slog.LevelInfo))
	if err != nil {
		t.Fatalf("NewAgent: %v", err)
	}

	ctx, cancel := context.WithCancel(context.Background())
	errCh := make(chan error, 1)
	go func() {
		errCh <- agent.Run(ctx)
	}()

	metricsBase := fmt.Sprintf("http://%s", metricsAddr)
	deadline := time.Now().Add(3 * time.Second)
	for time.Now().Before(deadline) {
		resp, err := http.Get(metricsBase + "/readyz")
		if err == nil {
			_ = resp.Body.Close()
			if resp.StatusCode == http.StatusOK &&
				agent.Metrics().HealthProbesTotal() >= 1 &&
				agent.Metrics().ReadyProbesTotal() >= 1 {
				break
			}
		}
		time.Sleep(20 * time.Millisecond)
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
	body, _ := io.ReadAll(respM.Body)
	_ = respM.Body.Close()

	text := string(body)
	for _, want := range []string{
		"turaidc_ops_agent_probe_up{target=\"health\"} 1",
		"turaidc_ops_agent_probe_up{target=\"ready\"} 1",
		"turaidc_ops_agent_probes_total",
		"turaidc_ops_agent_archive_runs_total",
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
		t.Fatalf("ops-agent did not shut down cleanly within timeout")
	}
}

func TestFlushIPBanHits_SignedAndFailClosedConfig(t *testing.T) {
	t.Parallel()

	// 1. FlushIPBanURL configured without any secret must fail closed.
	_, err := LoadConfig(nil, func(k string) (string, bool) {
		if k == "OPS_AGENT_FLUSH_IP_BAN_URL" {
			return "http://127.0.0.1:8000/api/internal/v1/ops/flush-ip-ban-hits", true
		}
		return "", false
	})
	if err == nil {
		t.Fatalf("expected error when OPS_AGENT_FLUSH_IP_BAN_URL is set without internal secret")
	}

	// 2. Fallback to INTERNAL_SUBSYSTEM_SECRET succeeds and signs POST request.
	const sharedSecret = "ops-agent-shared-internal-secret-123456"
	var verified atomic.Bool
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if r.Method != http.MethodPost || r.URL.Path != "/api/internal/v1/ops/flush-ip-ban-hits" {
			w.WriteHeader(http.StatusNotFound)
			return
		}
		verifier, vErr := internalauth.NewSigner(sharedSecret)
		if vErr != nil {
			w.WriteHeader(http.StatusInternalServerError)
			return
		}
		if err := verifier.VerifyRequest(r, nil); err != nil {
			w.WriteHeader(http.StatusUnauthorized)
			return
		}
		verified.Store(true)
		w.Header().Set("Content-Type", "application/json")
		_, _ = w.Write([]byte(`{"code":0,"data":{"updated":3}}`))
	}))
	defer srv.Close()

	cfg, err := LoadConfig(nil, func(k string) (string, bool) {
		switch k {
		case "INTERNAL_SUBSYSTEM_SECRET":
			return sharedSecret, true
		case "OPS_AGENT_FLUSH_IP_BAN_URL":
			return srv.URL + "/api/internal/v1/ops/flush-ip-ban-hits", true
		case "OPS_AGENT_METRICS_ADDR":
			return "", true
		default:
			return "", false
		}
	})
	if err != nil {
		t.Fatalf("LoadConfig failed: %v", err)
	}

	agent, err := NewAgent(cfg, logx.NewLogger(io.Discard, slog.LevelWarn))
	if err != nil {
		t.Fatalf("NewAgent failed: %v", err)
	}

	if err := agent.FlushIPBanHitsOnce(context.Background()); err != nil {
		t.Fatalf("FlushIPBanHitsOnce failed: %v", err)
	}
	if !verified.Load() {
		t.Fatalf("expected flush endpoint to receive valid HMAC-signed POST request")
	}
	if agent.Metrics().IPBanFlushRunsTotal() != 1 || agent.Metrics().IPBanFlushErrorsTotal() != 0 {
		t.Fatalf("unexpected flush metrics: runs=%d errors=%d",
			agent.Metrics().IPBanFlushRunsTotal(), agent.Metrics().IPBanFlushErrorsTotal())
	}
}

func TestArchiver_MinColdAgeAndExclusiveDestProtection(t *testing.T) {
	t.Parallel()

	rootDir := t.TempDir()
	now := time.Date(2026, 12, 26, 12, 0, 0, 0, time.UTC)

	// Historical dated oversized log modified only 1 minute ago (< default 5m MinColdAge).
	activePath := filepath.Join(rootDir, "laravel-2026-12-25.log")
	activeContent := bytes.Repeat([]byte("active-log-line-0123456789\n"), 100)
	if err := os.WriteFile(activePath, activeContent, 0o600); err != nil {
		t.Fatalf("write laravel-2026-12-25.log: %v", err)
	}
	recentTime := now.Add(-1 * time.Minute)
	if err := os.Chtimes(activePath, recentTime, recentTime); err != nil {
		t.Fatalf("chtimes laravel-2026-12-25.log: %v", err)
	}

	// Pre-create active.log.gz to verify exclusive destination never overwrites existing archive.
	preExistingGz := activePath + ".gz"
	if err := os.WriteFile(preExistingGz, []byte("keep-existing-archive"), 0o600); err != nil {
		t.Fatalf("write preExistingGz: %v", err)
	}

	archiver, err := NewLogArchiver(rootDir, 0, 512, false, logx.NewLogger(io.Discard, slog.LevelWarn), NewMetrics(), func() time.Time { return now })
	if err != nil {
		t.Fatalf("NewLogArchiver: %v", err)
	}
	if archiver.MinColdAge != DefaultLogMinColdAge {
		t.Fatalf("MinColdAge = %s, want %s", archiver.MinColdAge, DefaultLogMinColdAge)
	}

	// Pass 1: active file must NOT be archived or unlinked while within MinColdAge.
	report1, err := archiver.ArchiveOnce(context.Background())
	if err != nil {
		t.Fatalf("ArchiveOnce pass 1: %v", err)
	}
	if len(report1.Entries) != 0 {
		t.Fatalf("expected active log to be skipped within MinColdAge, got %+v", report1.Entries)
	}
	if _, err := os.Stat(activePath); err != nil {
		t.Fatalf("active.log should not have been unlinked: %v", err)
	}

	// Pass 2: once file is cold (>= 5m), archive succeeds without overwriting pre-existing .gz.
	coldTime := now.Add(-6 * time.Minute)
	if err := os.Chtimes(activePath, coldTime, coldTime); err != nil {
		t.Fatalf("chtimes cold: %v", err)
	}
	report2, err := archiver.ArchiveOnce(context.Background())
	if err != nil {
		t.Fatalf("ArchiveOnce pass 2: %v", err)
	}
	if len(report2.Entries) != 1 {
		t.Fatalf("expected 1 archived entry after cold age, got %+v", report2)
	}
	if report2.Entries[0].ArchivePath == preExistingGz {
		t.Fatalf("archive overwrote pre-existing %s", preExistingGz)
	}
	gotExisting, err := os.ReadFile(preExistingGz)
	if err != nil || string(gotExisting) != "keep-existing-archive" {
		t.Fatalf("pre-existing .gz was modified: content=%q err=%v", gotExisting, err)
	}
}

func TestFlushIPBanHits_LoopbackGuardAndIndependentTimeout(t *testing.T) {
	t.Parallel()

	// Non-loopback FlushIPBanURL must be rejected.
	for _, badURL := range []string{
		"http://10.0.0.1:8000/api/internal/v1/ops/flush-ip-ban-hits",
		"https://example.com/api/internal/v1/ops/flush-ip-ban-hits",
		"http://192.168.1.5:8000/api/internal/v1/ops/flush-ip-ban-hits",
		"http://" + "demo-u" + ":" + "demo-p" + "@127.0.0.1:8000/api/internal/v1/ops/flush-ip-ban-hits",
	} {
		_, err := LoadConfig(nil, func(k string) (string, bool) {
			switch k {
			case "INTERNAL_SUBSYSTEM_SECRET":
				return "shared-secret-value-123456", true
			case "OPS_AGENT_FLUSH_IP_BAN_URL":
				return badURL, true
			default:
				return "", false
			}
		})
		if !errors.Is(err, ErrInvalidConfig) {
			t.Fatalf("LoadConfig(%q) = %v, want ErrInvalidConfig", badURL, err)
		}
	}

	// Loopback hosts (127.0.0.1, ::1, localhost) are accepted.
	for _, okURL := range []string{
		"http://127.0.0.1:8000/api/internal/v1/ops/flush-ip-ban-hits",
		"http://[::1]:8000/api/internal/v1/ops/flush-ip-ban-hits",
		"http://localhost:8000/api/internal/v1/ops/flush-ip-ban-hits",
	} {
		cfg, err := LoadConfig(nil, func(k string) (string, bool) {
			switch k {
			case "INTERNAL_SUBSYSTEM_SECRET":
				return "shared-secret-value-123456", true
			case "OPS_AGENT_FLUSH_IP_BAN_URL":
				return okURL, true
			default:
				return "", false
			}
		})
		if err != nil {
			t.Fatalf("LoadConfig(%q) unexpected error: %v", okURL, err)
		}
		if cfg.FlushIPBanTimeout != DefaultFlushIPBanTimeout {
			t.Fatalf("FlushIPBanTimeout = %s, want %s", cfg.FlushIPBanTimeout, DefaultFlushIPBanTimeout)
		}
	}

	// Flush uses independent longer timeout (30s) rather than short ProbeTimeout.
	const secret = "flush-independent-timeout-secret"
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		time.Sleep(120 * time.Millisecond)
		w.WriteHeader(http.StatusOK)
	}))
	defer srv.Close()

	cfg := DefaultConfig()
	cfg.InternalSecret = secret
	cfg.ProbeTimeout = 40 * time.Millisecond
	cfg.FlushIPBanURL = srv.URL + "/api/internal/v1/ops/flush-ip-ban-hits"
	cfg.MetricsAddr = ""

	agent, err := NewAgent(cfg, logx.NewLogger(io.Discard, slog.LevelWarn))
	if err != nil {
		t.Fatalf("NewAgent: %v", err)
	}
	if err := agent.FlushIPBanHitsOnce(context.Background()); err != nil {
		t.Fatalf("FlushIPBanHitsOnce should use independent 30s timeout, got error: %v", err)
	}
}

func TestArchiver_SkipsDotfilesNonLogAndCleansOrphanTmp(t *testing.T) {
	t.Parallel()

	rootDir := t.TempDir()
	now := time.Date(2026, 12, 26, 12, 0, 0, 0, time.UTC)
	oldTime := now.Add(-10 * 24 * time.Hour)

	// Files that MUST be skipped even though old and large.
	skipFiles := []string{
		".env",
		".hidden.log",
		"README.txt",
		"worker.pid",
	}
	for _, name := range skipFiles {
		p := filepath.Join(rootDir, name)
		if err := os.WriteFile(p, bytes.Repeat([]byte("keep-me\n"), 200), 0o600); err != nil {
			t.Fatalf("write %s: %v", name, err)
		}
		_ = os.Chtimes(p, oldTime, oldTime)
	}

	// Orphaned temp file (> 1h old) MUST be purged on real run, kept on dry-run.
	staleTmp := filepath.Join(rootDir, ".archive-deadbeef01020304.gz.tmp")
	if err := os.WriteFile(staleTmp, []byte("partial-gzip"), 0o600); err != nil {
		t.Fatalf("write staleTmp: %v", err)
	}
	staleTime := now.Add(-2 * time.Hour)
	_ = os.Chtimes(staleTmp, staleTime, staleTime)

	// Fresh temp file (< 1h old) MUST NOT be purged (could belong to an active run).
	freshTmp := filepath.Join(rootDir, ".archive-cafebabe01020304.gz.tmp")
	if err := os.WriteFile(freshTmp, []byte("in-progress"), 0o600); err != nil {
		t.Fatalf("write freshTmp: %v", err)
	}
	freshTime := now.Add(-10 * time.Minute)
	_ = os.Chtimes(freshTmp, freshTime, freshTime)

	// One eligible historical .log file.
	validLog := filepath.Join(rootDir, "app-2026-12-16.log")
	if err := os.WriteFile(validLog, []byte("old log line\n"), 0o600); err != nil {
		t.Fatalf("write app-2026-12-16.log: %v", err)
	}
	_ = os.Chtimes(validLog, oldTime, oldTime)

	// Dry-run leaves staleTmp intact.
	dryArchiver, err := NewLogArchiver(rootDir, 7, 100, true, logx.NewLogger(io.Discard, slog.LevelInfo), NewMetrics(), func() time.Time { return now })
	if err != nil {
		t.Fatalf("NewLogArchiver dry: %v", err)
	}
	dryReport, err := dryArchiver.ArchiveOnce(context.Background())
	if err != nil {
		t.Fatalf("dry ArchiveOnce: %v", err)
	}
	if len(dryReport.Entries) != 1 {
		t.Fatalf("dry entries = %d, want 1 (only app.log)", len(dryReport.Entries))
	}
	if _, err := os.Stat(staleTmp); err != nil {
		t.Fatalf("dry-run should not remove staleTmp: %v", err)
	}

	// Real run archives only app.log, keeps dotfiles/non-.log and freshTmp, and deletes staleTmp.
	realArchiver, err := NewLogArchiver(rootDir, 7, 100, false, logx.NewLogger(io.Discard, slog.LevelInfo), NewMetrics(), func() time.Time { return now })
	if err != nil {
		t.Fatalf("NewLogArchiver real: %v", err)
	}
	realReport, err := realArchiver.ArchiveOnce(context.Background())
	if err != nil {
		t.Fatalf("real ArchiveOnce: %v", err)
	}
	if len(realReport.Entries) != 1 || realReport.Errors != 0 {
		t.Fatalf("unexpected realReport: %+v", realReport)
	}
	if _, err := os.Stat(validLog + ".gz"); err != nil {
		t.Fatalf("expected app.log.gz to exist: %v", err)
	}
	for _, name := range skipFiles {
		p := filepath.Join(rootDir, name)
		if _, err := os.Stat(p); err != nil {
			t.Fatalf("skipped file %s should remain intact: %v", name, err)
		}
		if _, err := os.Stat(p + ".gz"); !os.IsNotExist(err) {
			t.Fatalf("skipped file %s must not be archived", name)
		}
	}
	if _, err := os.Stat(staleTmp); !os.IsNotExist(err) {
		t.Fatalf("expected stale orphan tmp %s to be deleted", staleTmp)
	}
	if _, err := os.Stat(freshTmp); err != nil {
		t.Fatalf("fresh tmp %s must not be deleted: %v", freshTmp, err)
	}
}

func TestArchiver_ConcurrentAppendAbortsUnlinkAndRemovesPartialArchive(t *testing.T) {
	t.Parallel()

	rootDir := t.TempDir()
	now := time.Date(2026, 12, 26, 12, 0, 0, 0, time.UTC)
	oldTime := now.Add(-10 * 24 * time.Hour)

	logPath := filepath.Join(rootDir, "appending-2026-12-16.log")
	initialContent := "line-1-before-archive\n"
	appendedLine := "line-2-appended-mid-compression\n"
	if err := os.WriteFile(logPath, []byte(initialContent), 0o600); err != nil {
		t.Fatalf("write appending-2026-12-16.log: %v", err)
	}
	_ = os.Chtimes(logPath, oldTime, oldTime)

	var logs syncBuffer
	metrics := NewMetrics()
	archiver, err := NewLogArchiver(rootDir, 7, 1024, false, logx.NewLogger(&logs, slog.LevelDebug), metrics, func() time.Time { return now })
	if err != nil {
		t.Fatalf("NewLogArchiver: %v", err)
	}
	// Simulate concurrent writer appending to logPath while gzip was streaming.
	archiver.afterStreamHook = func(relSrc string) {
		f, openErr := os.OpenFile(filepath.Join(rootDir, filepath.FromSlash(relSrc)), os.O_APPEND|os.O_WRONLY, 0o600)
		if openErr != nil {
			return
		}
		_, _ = f.WriteString(appendedLine)
		_ = f.Close()
	}

	report, err := archiver.ArchiveOnce(context.Background())
	if err != nil {
		t.Fatalf("ArchiveOnce: %v", err)
	}
	if len(report.Entries) != 0 {
		t.Fatalf("expected 0 archived entries on concurrent append, got %+v", report.Entries)
	}
	if report.Errors != 0 {
		t.Fatalf("concurrent append skip should be non-fatal (Errors=0), got %d", report.Errors)
	}
	if report.SkippedFiles < 1 {
		t.Fatalf("expected SkippedFiles >= 1, got %+v", report)
	}
	if metrics.ArchiveErrorsTotal() != 0 {
		t.Fatalf("ArchiveErrorsTotal = %d, want 0 for non-fatal skip", metrics.ArchiveErrorsTotal())
	}

	// Source file must remain intact with BOTH original and appended lines.
	gotContent, err := os.ReadFile(logPath)
	if err != nil {
		t.Fatalf("source log was lost: %v", err)
	}
	if string(gotContent) != initialContent+appendedLine {
		t.Fatalf("source log content = %q, want %q", string(gotContent), initialContent+appendedLine)
	}

	// Newly published .gz must have been removed so no stale/partial archive remains.
	entries, err := os.ReadDir(rootDir)
	if err != nil {
		t.Fatalf("ReadDir: %v", err)
	}
	for _, e := range entries {
		if strings.HasSuffix(e.Name(), ".gz") || strings.HasSuffix(e.Name(), ".gz.tmp") {
			t.Fatalf("unexpected leftover archive artifact %q after concurrent append abort", e.Name())
		}
	}
	if !strings.Contains(logs.String(), `"msg":"ops_agent_archive_source_modified_skipped"`) {
		t.Fatalf("expected warning log ops_agent_archive_source_modified_skipped, got:\n%s", logs.String())
	}
}

func TestAgent_InternalAPIHostOverrideAndSanitizedLogs(t *testing.T) {
	t.Parallel()

	// Reject CR/LF/whitespace in OPS_AGENT_INTERNAL_API_HOST.
	for _, badHost := range []string{
		"api.example.com\r\nX-Test: 1",
		"api.example.com\nbar",
		"api example.com",
		"api\texample.com",
	} {
		_, err := LoadConfig(nil, func(k string) (string, bool) {
			if k == "OPS_AGENT_INTERNAL_API_HOST" {
				return badHost, true
			}
			return "", false
		})
		if !errors.Is(err, ErrInvalidConfig) {
			t.Fatalf("LoadConfig(OPS_AGENT_INTERNAL_API_HOST=%q) = %v, want ErrInvalidConfig", badHost, err)
		}
	}

	const secret = "ops-host-override-secret-123456"
	var mu sync.Mutex
	seenHosts := map[string]string{}
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		mu.Lock()
		seenHosts[r.URL.Path] = r.Host
		mu.Unlock()
		if r.URL.Path == "/api/health" {
			w.WriteHeader(http.StatusServiceUnavailable)
			return
		}
		w.WriteHeader(http.StatusOK)
	}))
	defer srv.Close()

	var logs syncBuffer
	cfg, err := LoadConfig(nil, func(k string) (string, bool) {
		switch k {
		case "OPS_AGENT_HEALTH_URL":
			return srv.URL + "/api/health?probe_token=SecretHealthTok1", true
		case "OPS_AGENT_READY_URL":
			return srv.URL + "/api/ready?probe_token=SecretReadyTok2", true
		case "OPS_AGENT_FLUSH_IP_BAN_URL":
			return srv.URL + "/api/internal/v1/ops/flush-ip-ban-hits", true
		case "OPS_AGENT_INTERNAL_API_HOST":
			return "api.turaidc.internal", true
		case "INTERNAL_SUBSYSTEM_SECRET":
			return secret, true
		case "OPS_AGENT_METRICS_ADDR":
			return "", true
		default:
			return "", false
		}
	})
	if err != nil {
		t.Fatalf("LoadConfig: %v", err)
	}

	agent, err := NewAgent(cfg, logx.NewLogger(&logs, slog.LevelDebug))
	if err != nil {
		t.Fatalf("NewAgent: %v", err)
	}

	agent.ProbeOnce(context.Background())
	if err := agent.FlushIPBanHitsOnce(context.Background()); err != nil {
		t.Fatalf("FlushIPBanHitsOnce: %v", err)
	}

	mu.Lock()
	for _, p := range []string{"/api/health", "/api/ready", "/api/internal/v1/ops/flush-ip-ban-hits"} {
		if got := seenHosts[p]; got != "api.turaidc.internal" {
			t.Fatalf("Host header for %s = %q, want api.turaidc.internal", p, got)
		}
	}
	mu.Unlock()

	logged := logs.String()
	for _, leak := range []string{"SecretHealthTok1", "SecretReadyTok2", "probe_token="} {
		if strings.Contains(logged, leak) {
			t.Fatalf("sensitive query secret %q leaked into opsagent logs:\n%s", leak, logged)
		}
	}
}

func TestArchiver_SkipsActiveAndTodayLogsEvenWhenOverMaxBytes(t *testing.T) {
	t.Parallel()

	rootDir := t.TempDir()
	now := time.Date(2026, 12, 26, 12, 0, 0, 0, time.UTC)
	coldTime := now.Add(-15 * time.Minute)
	oversized := bytes.Repeat([]byte("active-worker-log-line-0123456789\n"), 100)

	// Fixed-name active log and today's daily log MUST NOT be unlinked even when oversized & cold.
	keepFiles := []string{
		"laravel.log",
		"laravel-2026-12-26.log",
	}
	for _, name := range keepFiles {
		p := filepath.Join(rootDir, name)
		if err := os.WriteFile(p, oversized, 0o600); err != nil {
			t.Fatalf("write %s: %v", name, err)
		}
		_ = os.Chtimes(p, coldTime, coldTime)
	}

	// Yesterday's daily log and an already-rotated file (.log.1) ARE safe to archive.
	archiveFiles := []string{
		"laravel-2026-12-25.log",
		"laravel.log.1",
	}
	for _, name := range archiveFiles {
		p := filepath.Join(rootDir, name)
		if err := os.WriteFile(p, oversized, 0o600); err != nil {
			t.Fatalf("write %s: %v", name, err)
		}
		_ = os.Chtimes(p, coldTime, coldTime)
	}

	archiver, err := NewLogArchiver(rootDir, 7, 512, false, logx.NewLogger(io.Discard, slog.LevelWarn), NewMetrics(), func() time.Time { return now })
	if err != nil {
		t.Fatalf("NewLogArchiver: %v", err)
	}
	report, err := archiver.ArchiveOnce(context.Background())
	if err != nil {
		t.Fatalf("ArchiveOnce: %v", err)
	}
	if len(report.Entries) != 2 || report.Errors != 0 {
		t.Fatalf("unexpected report: %+v", report)
	}

	for _, name := range keepFiles {
		p := filepath.Join(rootDir, name)
		if _, err := os.Stat(p); err != nil {
			t.Fatalf("active log %s was unexpectedly unlinked: %v", name, err)
		}
		if _, err := os.Stat(p + ".gz"); !os.IsNotExist(err) {
			t.Fatalf("active log %s must not be archived", name)
		}
	}
	for _, name := range archiveFiles {
		p := filepath.Join(rootDir, name)
		if _, err := os.Stat(p); !os.IsNotExist(err) {
			t.Fatalf("historical/rotated log %s should have been archived and removed", name)
		}
		if _, err := os.Stat(p + ".gz"); err != nil {
			t.Fatalf("expected %s.gz to exist: %v", name, err)
		}
	}
}

type roundTripperFunc func(*http.Request) (*http.Response, error)

func (f roundTripperFunc) RoundTrip(r *http.Request) (*http.Response, error) {
	return f(r)
}

func TestAgent_MaxResponseHeaderBytesAndMetricsServerTimeouts(t *testing.T) {
	t.Parallel()

	targetSrv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		val := strings.Repeat("H", 1024)
		for i := 0; i < 80; i++ {
			w.Header().Set(fmt.Sprintf("X-Huge-%02d", i), val)
		}
		w.WriteHeader(http.StatusOK)
	}))
	defer targetSrv.Close()

	cfg := DefaultConfig()
	cfg.HealthURL = targetSrv.URL + "/api/health"
	cfg.ReadyURL = ""
	cfg.MetricsAddr = ""

	agent, err := NewAgent(cfg, logx.NewLogger(io.Discard, slog.LevelError))
	if err != nil {
		t.Fatalf("NewAgent: %v", err)
	}

	if tr, ok := agent.httpClient.Transport.(*http.Transport); !ok || tr.MaxResponseHeaderBytes != 64<<10 {
		t.Fatalf("opsagent transport MaxResponseHeaderBytes not set to 64 KiB")
	}

	metricsSrv := agent.newMetricsServer()
	if metricsSrv.ReadTimeout != 10*time.Second ||
		metricsSrv.WriteTimeout != 10*time.Second ||
		metricsSrv.IdleTimeout != 60*time.Second ||
		metricsSrv.MaxHeaderBytes != 16<<10 {
		t.Fatalf("metrics http.Server = read:%s write:%s idle:%s maxHdr:%d, want 10s/10s/60s/16KiB",
			metricsSrv.ReadTimeout, metricsSrv.WriteTimeout, metricsSrv.IdleTimeout, metricsSrv.MaxHeaderBytes)
	}

	res := agent.ProbeOnce(context.Background())
	if len(res) != 1 || res[0].OK {
		t.Fatalf("expected >64 KiB response headers probe to fail, got %+v", res)
	}
}

func TestAgent_BackgroundGoroutinePanicRecovery(t *testing.T) {
	t.Parallel()

	var logs syncBuffer
	cfg := DefaultConfig()
	cfg.HealthURL = "http://127.0.0.1:8000/api/health"
	cfg.ReadyURL = ""
	cfg.MetricsAddr = ""
	cfg.ProbeInterval = 30 * time.Millisecond

	agent, err := NewAgent(cfg, logx.NewLogger(&logs, slog.LevelDebug))
	if err != nil {
		t.Fatalf("NewAgent: %v", err)
	}

	var calls atomic.Int32
	agent.httpClient.Transport = roundTripperFunc(func(r *http.Request) (*http.Response, error) {
		calls.Add(1)
		panic("probe boom https://" + "admin" + ":" + "OpsSecretPass" + "@127.0.0.1:8000/health?token=OpsSecretTok")
	})

	ctx, cancel := context.WithCancel(context.Background())
	errCh := make(chan error, 1)
	go func() {
		errCh <- agent.Run(ctx)
	}()

	deadline := time.Now().Add(2 * time.Second)
	for calls.Load() < 2 && time.Now().Before(deadline) {
		time.Sleep(15 * time.Millisecond)
	}
	cancel()

	select {
	case runErr := <-errCh:
		if runErr != nil {
			t.Fatalf("Run returned error: %v", runErr)
		}
	case <-time.After(3 * time.Second):
		t.Fatalf("ops-agent did not shut down cleanly after worker panic recovery")
	}

	if calls.Load() < 2 {
		t.Fatalf("probe loop did not survive initial panic; calls=%d, want >= 2", calls.Load())
	}

	logged := logs.String()
	if !strings.Contains(logged, `"msg":"ops_agent_worker_panic"`) {
		t.Fatalf("expected ops_agent_worker_panic log, got:\n%s", logged)
	}
	for _, leak := range []string{"OpsSecretPass", "OpsSecretTok", "token="} {
		if strings.Contains(logged, leak) {
			t.Fatalf("panic secret %q leaked into ops-agent logs:\n%s", leak, logged)
		}
	}
}

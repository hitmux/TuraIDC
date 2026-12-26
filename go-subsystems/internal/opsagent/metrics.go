package opsagent

import (
	"fmt"
	"net/http"
	"strings"
	"sync/atomic"
)

// Metrics holds lock-free operational metrics for ops-agent.
type Metrics struct {
	ready atomic.Bool

	healthUp                  atomic.Int64
	readyUp                   atomic.Int64
	healthConsecutiveFailures atomic.Int64
	readyConsecutiveFailures  atomic.Int64
	healthProbesTotal         atomic.Uint64
	readyProbesTotal          atomic.Uint64
	healthFailuresTotal       atomic.Uint64
	readyFailuresTotal        atomic.Uint64
	probeAlertsTotal          atomic.Uint64

	archiveRunsTotal   atomic.Uint64
	archivedFilesTotal atomic.Uint64
	archivedBytesTotal atomic.Uint64
	archiveErrorsTotal atomic.Uint64

	ipBanFlushRunsTotal   atomic.Uint64
	ipBanFlushErrorsTotal atomic.Uint64
}

// NewMetrics creates a Metrics registry (not ready until SetReady(true)).
func NewMetrics() *Metrics {
	return &Metrics{}
}

func (m *Metrics) SetReady(ready bool) { m.ready.Store(ready) }
func (m *Metrics) IsReady() bool       { return m.ready.Load() }

func (m *Metrics) RecordProbe(target string, ok bool) int64 {
	var consecutive int64
	switch target {
	case "health":
		m.healthProbesTotal.Add(1)
		if ok {
			m.healthUp.Store(1)
			m.healthConsecutiveFailures.Store(0)
			return 0
		}
		m.healthUp.Store(0)
		m.healthFailuresTotal.Add(1)
		consecutive = m.healthConsecutiveFailures.Add(1)
	case "ready":
		m.readyProbesTotal.Add(1)
		if ok {
			m.readyUp.Store(1)
			m.readyConsecutiveFailures.Store(0)
			return 0
		}
		m.readyUp.Store(0)
		m.readyFailuresTotal.Add(1)
		consecutive = m.readyConsecutiveFailures.Add(1)
	}
	return consecutive
}

func (m *Metrics) ConsecutiveFailures(target string) int64 {
	switch target {
	case "health":
		return m.healthConsecutiveFailures.Load()
	case "ready":
		return m.readyConsecutiveFailures.Load()
	default:
		return 0
	}
}

func (m *Metrics) IncProbeAlerts()             { m.probeAlertsTotal.Add(1) }
func (m *Metrics) ProbeAlertsTotal() uint64    { return m.probeAlertsTotal.Load() }
func (m *Metrics) HealthUp() int64             { return m.healthUp.Load() }
func (m *Metrics) ReadyUp() int64              { return m.readyUp.Load() }
func (m *Metrics) HealthProbesTotal() uint64   { return m.healthProbesTotal.Load() }
func (m *Metrics) ReadyProbesTotal() uint64    { return m.readyProbesTotal.Load() }
func (m *Metrics) HealthFailuresTotal() uint64 { return m.healthFailuresTotal.Load() }
func (m *Metrics) ReadyFailuresTotal() uint64  { return m.readyFailuresTotal.Load() }

func (m *Metrics) IncArchiveRuns()            { m.archiveRunsTotal.Add(1) }
func (m *Metrics) ArchiveRunsTotal() uint64   { return m.archiveRunsTotal.Load() }
func (m *Metrics) IncArchivedFiles()          { m.archivedFilesTotal.Add(1) }
func (m *Metrics) ArchivedFilesTotal() uint64 { return m.archivedFilesTotal.Load() }
func (m *Metrics) AddArchivedBytes(n int64) {
	if n > 0 {
		m.archivedBytesTotal.Add(uint64(n))
	}
}
func (m *Metrics) ArchivedBytesTotal() uint64 { return m.archivedBytesTotal.Load() }
func (m *Metrics) IncArchiveErrors()          { m.archiveErrorsTotal.Add(1) }
func (m *Metrics) ArchiveErrorsTotal() uint64 { return m.archiveErrorsTotal.Load() }

func (m *Metrics) IncIPBanFlushRuns()           { m.ipBanFlushRunsTotal.Add(1) }
func (m *Metrics) IPBanFlushRunsTotal() uint64  { return m.ipBanFlushRunsTotal.Load() }
func (m *Metrics) IncIPBanFlushErrors()         { m.ipBanFlushErrorsTotal.Add(1) }
func (m *Metrics) IPBanFlushErrorsTotal() uint64 { return m.ipBanFlushErrorsTotal.Load() }

// RenderPrometheus formats all ops-agent metrics in Prometheus text exposition 0.0.4.
func (m *Metrics) RenderPrometheus() string {
	var b strings.Builder
	b.Grow(1024)

	fmt.Fprintf(&b, "# HELP turaidc_ops_agent_probe_up Whether the latest probe target check succeeded (1=up, 0=down).\n")
	fmt.Fprintf(&b, "# TYPE turaidc_ops_agent_probe_up gauge\n")
	fmt.Fprintf(&b, "turaidc_ops_agent_probe_up{target=\"health\"} %d\n", m.healthUp.Load())
	fmt.Fprintf(&b, "turaidc_ops_agent_probe_up{target=\"ready\"} %d\n", m.readyUp.Load())

	fmt.Fprintf(&b, "# HELP turaidc_ops_agent_probe_consecutive_failures Current consecutive failure count per probe target.\n")
	fmt.Fprintf(&b, "# TYPE turaidc_ops_agent_probe_consecutive_failures gauge\n")
	fmt.Fprintf(&b, "turaidc_ops_agent_probe_consecutive_failures{target=\"health\"} %d\n", m.healthConsecutiveFailures.Load())
	fmt.Fprintf(&b, "turaidc_ops_agent_probe_consecutive_failures{target=\"ready\"} %d\n", m.readyConsecutiveFailures.Load())

	fmt.Fprintf(&b, "# HELP turaidc_ops_agent_probes_total Cumulative probe executions per target.\n")
	fmt.Fprintf(&b, "# TYPE turaidc_ops_agent_probes_total counter\n")
	fmt.Fprintf(&b, "turaidc_ops_agent_probes_total{target=\"health\"} %d\n", m.healthProbesTotal.Load())
	fmt.Fprintf(&b, "turaidc_ops_agent_probes_total{target=\"ready\"} %d\n", m.readyProbesTotal.Load())

	fmt.Fprintf(&b, "# HELP turaidc_ops_agent_probe_failures_total Cumulative probe failures per target.\n")
	fmt.Fprintf(&b, "# TYPE turaidc_ops_agent_probe_failures_total counter\n")
	fmt.Fprintf(&b, "turaidc_ops_agent_probe_failures_total{target=\"health\"} %d\n", m.healthFailuresTotal.Load())
	fmt.Fprintf(&b, "turaidc_ops_agent_probe_failures_total{target=\"ready\"} %d\n", m.readyFailuresTotal.Load())

	fmt.Fprintf(&b, "# HELP turaidc_ops_agent_probe_alerts_total Cumulative structured alerts emitted when consecutive failures reached threshold.\n")
	fmt.Fprintf(&b, "# TYPE turaidc_ops_agent_probe_alerts_total counter\n")
	fmt.Fprintf(&b, "turaidc_ops_agent_probe_alerts_total %d\n", m.probeAlertsTotal.Load())

	fmt.Fprintf(&b, "# HELP turaidc_ops_agent_archive_runs_total Cumulative log archive scans executed.\n")
	fmt.Fprintf(&b, "# TYPE turaidc_ops_agent_archive_runs_total counter\n")
	fmt.Fprintf(&b, "turaidc_ops_agent_archive_runs_total %d\n", m.archiveRunsTotal.Load())

	fmt.Fprintf(&b, "# HELP turaidc_ops_agent_archived_files_total Cumulative log files compressed into gzip archives.\n")
	fmt.Fprintf(&b, "# TYPE turaidc_ops_agent_archived_files_total counter\n")
	fmt.Fprintf(&b, "turaidc_ops_agent_archived_files_total %d\n", m.archivedFilesTotal.Load())

	fmt.Fprintf(&b, "# HELP turaidc_ops_agent_archived_bytes_total Cumulative original bytes archived.\n")
	fmt.Fprintf(&b, "# TYPE turaidc_ops_agent_archived_bytes_total counter\n")
	fmt.Fprintf(&b, "turaidc_ops_agent_archived_bytes_total %d\n", m.archivedBytesTotal.Load())

	fmt.Fprintf(&b, "# HELP turaidc_ops_agent_archive_errors_total Cumulative errors or blocked path escapes during log archiving.\n")
	fmt.Fprintf(&b, "# TYPE turaidc_ops_agent_archive_errors_total counter\n")
	fmt.Fprintf(&b, "turaidc_ops_agent_archive_errors_total %d\n", m.archiveErrorsTotal.Load())

	fmt.Fprintf(&b, "# HELP turaidc_ops_agent_ip_ban_flush_runs_total Cumulative signed IP-ban hit flush requests.\n")
	fmt.Fprintf(&b, "# TYPE turaidc_ops_agent_ip_ban_flush_runs_total counter\n")
	fmt.Fprintf(&b, "turaidc_ops_agent_ip_ban_flush_runs_total %d\n", m.ipBanFlushRunsTotal.Load())

	fmt.Fprintf(&b, "# HELP turaidc_ops_agent_ip_ban_flush_errors_total Cumulative failed IP-ban hit flush requests.\n")
	fmt.Fprintf(&b, "# TYPE turaidc_ops_agent_ip_ban_flush_errors_total counter\n")
	fmt.Fprintf(&b, "turaidc_ops_agent_ip_ban_flush_errors_total %d\n", m.ipBanFlushErrorsTotal.Load())

	return b.String()
}

// Handler exposes /healthz, /readyz, and /metrics HTTP endpoints.
func (m *Metrics) Handler() http.Handler {
	mux := http.NewServeMux()
	mux.HandleFunc("/healthz", func(w http.ResponseWriter, r *http.Request) {
		if r.Method != http.MethodGet && r.Method != http.MethodHead {
			http.Error(w, "method not allowed", http.StatusMethodNotAllowed)
			return
		}
		w.Header().Set("Content-Type", "application/json; charset=utf-8")
		w.WriteHeader(http.StatusOK)
		_, _ = w.Write([]byte("{\"status\":\"ok\"}\n"))
	})
	mux.HandleFunc("/readyz", func(w http.ResponseWriter, r *http.Request) {
		if r.Method != http.MethodGet && r.Method != http.MethodHead {
			http.Error(w, "method not allowed", http.StatusMethodNotAllowed)
			return
		}
		w.Header().Set("Content-Type", "application/json; charset=utf-8")
		if !m.IsReady() {
			w.WriteHeader(http.StatusServiceUnavailable)
			_, _ = w.Write([]byte("{\"status\":\"not_ready\"}\n"))
			return
		}
		w.WriteHeader(http.StatusOK)
		_, _ = w.Write([]byte("{\"status\":\"ready\"}\n"))
	})
	mux.HandleFunc("/metrics", func(w http.ResponseWriter, r *http.Request) {
		if r.Method != http.MethodGet && r.Method != http.MethodHead {
			http.Error(w, "method not allowed", http.StatusMethodNotAllowed)
			return
		}
		w.Header().Set("Content-Type", "text/plain; version=0.0.4; charset=utf-8")
		w.WriteHeader(http.StatusOK)
		_, _ = w.Write([]byte(m.RenderPrometheus()))
	})
	return mux
}

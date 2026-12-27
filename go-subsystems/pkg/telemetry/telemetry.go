package telemetry

import (
	"fmt"
	"net/http"
	"strings"
	"sync/atomic"
)

// Metrics holds lock-free operational counters and gauges for turaidc-edge.
type Metrics struct {
	ready atomic.Bool

	activeConnections       atomic.Int64
	totalConnections        atomic.Uint64
	rejectedConnections     atomic.Uint64
	upstreamRefreshes       atomic.Uint64
	upstreamRefreshSuccess  atomic.Uint64
	bytesClientToUpstream   atomic.Uint64
	bytesUpstreamToClient   atomic.Uint64
	firstFrameTimeouts      atomic.Uint64
	idleTimeouts            atomic.Uint64
}

// NewMetrics creates a new Metrics instance (not ready until SetReady(true)).
func NewMetrics() *Metrics {
	return &Metrics{}
}

func (m *Metrics) SetReady(ready bool) { m.ready.Store(ready) }
func (m *Metrics) IsReady() bool       { return m.ready.Load() }

func (m *Metrics) IncActiveConnections() int64 {
	m.totalConnections.Add(1)
	return m.activeConnections.Add(1)
}

func (m *Metrics) DecActiveConnections() int64 {
	return m.activeConnections.Add(-1)
}

func (m *Metrics) ActiveConnections() int64  { return m.activeConnections.Load() }
func (m *Metrics) TotalConnections() uint64  { return m.totalConnections.Load() }
func (m *Metrics) IncRejected()              { m.rejectedConnections.Add(1) }
func (m *Metrics) Rejected() uint64          { return m.rejectedConnections.Load() }
func (m *Metrics) IncUpstreamRefresh()       { m.upstreamRefreshes.Add(1) }
func (m *Metrics) UpstreamRefreshes() uint64 { return m.upstreamRefreshes.Load() }
func (m *Metrics) IncUpstreamRefreshOK()     { m.upstreamRefreshSuccess.Add(1) }
func (m *Metrics) IncFirstFrameTimeout()     { m.firstFrameTimeouts.Add(1) }
func (m *Metrics) FirstFrameTimeouts() uint64 {
	return m.firstFrameTimeouts.Load()
}
func (m *Metrics) IncIdleTimeout() { m.idleTimeouts.Add(1) }

func (m *Metrics) AddBytesClientToUpstream(n int64) {
	if n > 0 {
		m.bytesClientToUpstream.Add(uint64(n))
	}
}

func (m *Metrics) AddBytesUpstreamToClient(n int64) {
	if n > 0 {
		m.bytesUpstreamToClient.Add(uint64(n))
	}
}

func (m *Metrics) BytesClientToUpstream() uint64 { return m.bytesClientToUpstream.Load() }
func (m *Metrics) BytesUpstreamToClient() uint64 { return m.bytesUpstreamToClient.Load() }

// RenderPrometheus formats all metrics using the standard Prometheus text
// exposition format (version 0.0.4) with zero external dependencies.
func (m *Metrics) RenderPrometheus() string {
	var b strings.Builder
	b.Grow(1024)

	fmt.Fprintf(&b, "# HELP turaidc_vnc_relay_active_connections Current number of active VNC relay WebSocket sessions.\n")
	fmt.Fprintf(&b, "# TYPE turaidc_vnc_relay_active_connections gauge\n")
	fmt.Fprintf(&b, "turaidc_vnc_relay_active_connections %d\n", m.activeConnections.Load())

	fmt.Fprintf(&b, "# HELP turaidc_vnc_relay_connections_total Cumulative number of accepted VNC relay WebSocket sessions.\n")
	fmt.Fprintf(&b, "# TYPE turaidc_vnc_relay_connections_total counter\n")
	fmt.Fprintf(&b, "turaidc_vnc_relay_connections_total %d\n", m.totalConnections.Load())

	fmt.Fprintf(&b, "# HELP turaidc_vnc_relay_rejected_connections_total Cumulative number of rejected VNC relay requests.\n")
	fmt.Fprintf(&b, "# TYPE turaidc_vnc_relay_rejected_connections_total counter\n")
	fmt.Fprintf(&b, "turaidc_vnc_relay_rejected_connections_total %d\n", m.rejectedConnections.Load())

	fmt.Fprintf(&b, "# HELP turaidc_vnc_relay_upstream_refreshes_total Cumulative number of upstream VNC token refresh attempts.\n")
	fmt.Fprintf(&b, "# TYPE turaidc_vnc_relay_upstream_refreshes_total counter\n")
	fmt.Fprintf(&b, "turaidc_vnc_relay_upstream_refreshes_total %d\n", m.upstreamRefreshes.Load())

	fmt.Fprintf(&b, "# HELP turaidc_vnc_relay_upstream_refresh_success_total Cumulative number of successful upstream VNC reconnects after refresh.\n")
	fmt.Fprintf(&b, "# TYPE turaidc_vnc_relay_upstream_refresh_success_total counter\n")
	fmt.Fprintf(&b, "turaidc_vnc_relay_upstream_refresh_success_total %d\n", m.upstreamRefreshSuccess.Load())

	fmt.Fprintf(&b, "# HELP turaidc_vnc_relay_forwarded_bytes_total Cumulative bytes forwarded by the VNC relay.\n")
	fmt.Fprintf(&b, "# TYPE turaidc_vnc_relay_forwarded_bytes_total counter\n")
	fmt.Fprintf(&b, "turaidc_vnc_relay_forwarded_bytes_total{direction=\"client_to_upstream\"} %d\n", m.bytesClientToUpstream.Load())
	fmt.Fprintf(&b, "turaidc_vnc_relay_forwarded_bytes_total{direction=\"upstream_to_client\"} %d\n", m.bytesUpstreamToClient.Load())

	fmt.Fprintf(&b, "# HELP turaidc_vnc_relay_first_frame_timeouts_total Cumulative number of sessions closed with 1011 due to silent upstream.\n")
	fmt.Fprintf(&b, "# TYPE turaidc_vnc_relay_first_frame_timeouts_total counter\n")
	fmt.Fprintf(&b, "turaidc_vnc_relay_first_frame_timeouts_total %d\n", m.firstFrameTimeouts.Load())

	fmt.Fprintf(&b, "# HELP turaidc_vnc_relay_idle_timeouts_total Cumulative number of sessions closed due to idle timeout.\n")
	fmt.Fprintf(&b, "# TYPE turaidc_vnc_relay_idle_timeouts_total counter\n")
	fmt.Fprintf(&b, "turaidc_vnc_relay_idle_timeouts_total %d\n", m.idleTimeouts.Load())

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

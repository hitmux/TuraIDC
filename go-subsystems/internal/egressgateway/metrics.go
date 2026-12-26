package egressgateway

import (
	"fmt"
	"net/http"
	"strings"
	"sync/atomic"
)

// Metrics holds lock-free operational counters and gauges for egress-gateway.
type Metrics struct {
	ready atomic.Bool

	requestsTotal       atomic.Uint64
	batchRequestsTotal  atomic.Uint64
	ssrfBlockedTotal    atomic.Uint64
	schemeBlockedTotal  atomic.Uint64
	timeoutsTotal       atomic.Uint64
	authRejectedTotal   atomic.Uint64
	errorsTotal         atomic.Uint64
	fanoutConcurrency   atomic.Int64
	fanoutPeakObserved  atomic.Int64
}

// NewMetrics creates a Metrics registry (not ready until SetReady(true)).
func NewMetrics() *Metrics {
	return &Metrics{}
}

func (m *Metrics) SetReady(ready bool)     { m.ready.Store(ready) }
func (m *Metrics) IsReady() bool           { return m.ready.Load() }
func (m *Metrics) IncRequests()            { m.requestsTotal.Add(1) }
func (m *Metrics) RequestsTotal() uint64   { return m.requestsTotal.Load() }
func (m *Metrics) IncBatchRequests()       { m.batchRequestsTotal.Add(1) }
func (m *Metrics) BatchRequestsTotal() uint64 { return m.batchRequestsTotal.Load() }
func (m *Metrics) IncSSRFBlocked()         { m.ssrfBlockedTotal.Add(1) }
func (m *Metrics) SSRFBlockedTotal() uint64 { return m.ssrfBlockedTotal.Load() }
func (m *Metrics) IncSchemeBlocked()       { m.schemeBlockedTotal.Add(1) }
func (m *Metrics) SchemeBlockedTotal() uint64 { return m.schemeBlockedTotal.Load() }
func (m *Metrics) IncTimeouts()            { m.timeoutsTotal.Add(1) }
func (m *Metrics) TimeoutsTotal() uint64   { return m.timeoutsTotal.Load() }
func (m *Metrics) IncAuthRejected()        { m.authRejectedTotal.Add(1) }
func (m *Metrics) AuthRejectedTotal() uint64 { return m.authRejectedTotal.Load() }
func (m *Metrics) IncErrors()              { m.errorsTotal.Add(1) }
func (m *Metrics) ErrorsTotal() uint64     { return m.errorsTotal.Load() }

func (m *Metrics) IncFanoutConcurrency() int64 {
	cur := m.fanoutConcurrency.Add(1)
	for {
		peak := m.fanoutPeakObserved.Load()
		if cur <= peak || m.fanoutPeakObserved.CompareAndSwap(peak, cur) {
			break
		}
	}
	return cur
}

func (m *Metrics) DecFanoutConcurrency() int64 {
	return m.fanoutConcurrency.Add(-1)
}

func (m *Metrics) FanoutConcurrency() int64  { return m.fanoutConcurrency.Load() }
func (m *Metrics) FanoutPeakObserved() int64 { return m.fanoutPeakObserved.Load() }

// RenderPrometheus formats all egress-gateway metrics in Prometheus text exposition 0.0.4.
func (m *Metrics) RenderPrometheus() string {
	var b strings.Builder
	b.Grow(1024)

	fmt.Fprintf(&b, "# HELP turaidc_egress_gateway_requests_total Cumulative number of outbound egress fetch requests processed.\n")
	fmt.Fprintf(&b, "# TYPE turaidc_egress_gateway_requests_total counter\n")
	fmt.Fprintf(&b, "turaidc_egress_gateway_requests_total %d\n", m.requestsTotal.Load())

	fmt.Fprintf(&b, "# HELP turaidc_egress_gateway_batch_requests_total Cumulative number of batch-fetch API calls processed.\n")
	fmt.Fprintf(&b, "# TYPE turaidc_egress_gateway_batch_requests_total counter\n")
	fmt.Fprintf(&b, "turaidc_egress_gateway_batch_requests_total %d\n", m.batchRequestsTotal.Load())

	fmt.Fprintf(&b, "# HELP turaidc_egress_gateway_ssrf_blocked_total Cumulative number of outbound requests blocked by SSRF policy.\n")
	fmt.Fprintf(&b, "# TYPE turaidc_egress_gateway_ssrf_blocked_total counter\n")
	fmt.Fprintf(&b, "turaidc_egress_gateway_ssrf_blocked_total %d\n", m.ssrfBlockedTotal.Load())

	fmt.Fprintf(&b, "# HELP turaidc_egress_gateway_scheme_blocked_total Cumulative number of outbound requests blocked due to disallowed URL scheme.\n")
	fmt.Fprintf(&b, "# TYPE turaidc_egress_gateway_scheme_blocked_total counter\n")
	fmt.Fprintf(&b, "turaidc_egress_gateway_scheme_blocked_total %d\n", m.schemeBlockedTotal.Load())

	fmt.Fprintf(&b, "# HELP turaidc_egress_gateway_timeouts_total Cumulative number of outbound requests that timed out.\n")
	fmt.Fprintf(&b, "# TYPE turaidc_egress_gateway_timeouts_total counter\n")
	fmt.Fprintf(&b, "turaidc_egress_gateway_timeouts_total %d\n", m.timeoutsTotal.Load())

	fmt.Fprintf(&b, "# HELP turaidc_egress_gateway_auth_rejected_total Cumulative number of inbound requests rejected due to HMAC or nonce replay failure.\n")
	fmt.Fprintf(&b, "# TYPE turaidc_egress_gateway_auth_rejected_total counter\n")
	fmt.Fprintf(&b, "turaidc_egress_gateway_auth_rejected_total %d\n", m.authRejectedTotal.Load())

	fmt.Fprintf(&b, "# HELP turaidc_egress_gateway_errors_total Cumulative number of outbound requests ending with an error.\n")
	fmt.Fprintf(&b, "# TYPE turaidc_egress_gateway_errors_total counter\n")
	fmt.Fprintf(&b, "turaidc_egress_gateway_errors_total %d\n", m.errorsTotal.Load())

	fmt.Fprintf(&b, "# HELP turaidc_egress_gateway_fanout_concurrency Current number of in-flight outbound requests.\n")
	fmt.Fprintf(&b, "# TYPE turaidc_egress_gateway_fanout_concurrency gauge\n")
	fmt.Fprintf(&b, "turaidc_egress_gateway_fanout_concurrency %d\n", m.fanoutConcurrency.Load())

	fmt.Fprintf(&b, "# HELP turaidc_egress_gateway_fanout_peak_concurrency Peak observed concurrent outbound requests.\n")
	fmt.Fprintf(&b, "# TYPE turaidc_egress_gateway_fanout_peak_concurrency gauge\n")
	fmt.Fprintf(&b, "turaidc_egress_gateway_fanout_peak_concurrency %d\n", m.fanoutPeakObserved.Load())

	return b.String()
}

// Handler exposes /healthz, /readyz, and /metrics endpoints.
func (m *Metrics) Handler() http.Handler {
	mux := http.NewServeMux()
	mux.HandleFunc("/healthz", m.ServeHealthz)
	mux.HandleFunc("/readyz", m.ServeReadyz)
	mux.HandleFunc("/metrics", m.ServeMetrics)
	return mux
}

func (m *Metrics) ServeHealthz(w http.ResponseWriter, r *http.Request) {
	if r.Method != http.MethodGet && r.Method != http.MethodHead {
		http.Error(w, "method not allowed", http.StatusMethodNotAllowed)
		return
	}
	w.Header().Set("Content-Type", "application/json; charset=utf-8")
	w.WriteHeader(http.StatusOK)
	_, _ = w.Write([]byte("{\"status\":\"ok\"}\n"))
}

func (m *Metrics) ServeReadyz(w http.ResponseWriter, r *http.Request) {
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
}

func (m *Metrics) ServeMetrics(w http.ResponseWriter, r *http.Request) {
	if r.Method != http.MethodGet && r.Method != http.MethodHead {
		http.Error(w, "method not allowed", http.StatusMethodNotAllowed)
		return
	}
	w.Header().Set("Content-Type", "text/plain; version=0.0.4; charset=utf-8")
	w.WriteHeader(http.StatusOK)
	_, _ = w.Write([]byte(m.RenderPrometheus()))
}

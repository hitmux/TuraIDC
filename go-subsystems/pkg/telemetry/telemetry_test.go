package telemetry

import (
	"net/http"
	"net/http/httptest"
	"strings"
	"sync"
	"testing"
)

func TestTelemetryEndpoints(t *testing.T) {
	t.Parallel()

	m := NewMetrics()
	h := m.Handler()

	// /healthz always returns 200.
	rec := httptest.NewRecorder()
	h.ServeHTTP(rec, httptest.NewRequest(http.MethodGet, "/healthz", nil))
	if rec.Code != http.StatusOK {
		t.Fatalf("/healthz status = %d, want 200", rec.Code)
	}

	// /readyz starts 503 until marked ready.
	rec = httptest.NewRecorder()
	h.ServeHTTP(rec, httptest.NewRequest(http.MethodGet, "/readyz", nil))
	if rec.Code != http.StatusServiceUnavailable {
		t.Fatalf("/readyz initial status = %d, want 503", rec.Code)
	}

	m.SetReady(true)
	rec = httptest.NewRecorder()
	h.ServeHTTP(rec, httptest.NewRequest(http.MethodGet, "/readyz", nil))
	if rec.Code != http.StatusOK {
		t.Fatalf("/readyz after ready status = %d, want 200", rec.Code)
	}

	// Exercise concurrent updates under -race.
	var wg sync.WaitGroup
	for i := 0; i < 8; i++ {
		wg.Add(1)
		go func() {
			defer wg.Done()
			m.IncActiveConnections()
			m.IncRejected()
			m.IncUpstreamRefresh()
			m.IncUpstreamRefreshOK()
			m.AddBytesClientToUpstream(128)
			m.AddBytesUpstreamToClient(256)
			m.IncFirstFrameTimeout()
			m.DecActiveConnections()
		}()
	}
	wg.Wait()

	rec = httptest.NewRecorder()
	h.ServeHTTP(rec, httptest.NewRequest(http.MethodGet, "/metrics", nil))
	if rec.Code != http.StatusOK {
		t.Fatalf("/metrics status = %d, want 200", rec.Code)
	}
	body := rec.Body.String()
	expectedLines := []string{
		"turaidc_vnc_relay_active_connections 0",
		"turaidc_vnc_relay_connections_total 8",
		"turaidc_vnc_relay_rejected_connections_total 8",
		"turaidc_vnc_relay_upstream_refreshes_total 8",
		"turaidc_vnc_relay_forwarded_bytes_total{direction=\"client_to_upstream\"} 1024",
		"turaidc_vnc_relay_forwarded_bytes_total{direction=\"upstream_to_client\"} 2048",
		"turaidc_vnc_relay_first_frame_timeouts_total 8",
	}
	for _, want := range expectedLines {
		if !strings.Contains(body, want) {
			t.Fatalf("/metrics missing %q in:\n%s", want, body)
		}
	}
}

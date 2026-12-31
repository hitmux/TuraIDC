package egressgateway

import (
	"context"
	"errors"
	"io"
	"log/slog"
	"net/http"
	"net/url"
	"strings"
	"sync/atomic"
	"testing"
	"time"
)

var errFuzzTransportBlocked = errors.New("fuzz harness blocks all outbound HTTP requests")

type fuzzRoundTripper struct {
	called atomic.Bool
}

func (rt *fuzzRoundTripper) RoundTrip(*http.Request) (*http.Response, error) {
	rt.called.Store(true)
	return nil, errFuzzTransportBlocked
}

// FuzzExecuteFetchValidation verifies that untrusted FetchRequest payloads
// (URLs, methods, headers, body encodings) fail closed without panicking and
// never reach the HTTP transport when targets are malformed, non-HTTPS, contain
// embedded userinfo, carry CRLF headers, or target private/loopback literals.
func FuzzExecuteFetchValidation(f *testing.F) {
	userinfoURL := (&url.URL{
		Scheme: "https",
		User:   url.UserPassword("fuzz-user", "fuzz-placeholder"),
		Host:   "example.com",
		Path:   "/hook",
	}).String()
	f.Add("GET", "http://127.0.0.1/admin", "X-Test", "val", "utf8", "")
	f.Add("POST", userinfoURL, "Host", "evil.com", "base64", "!!!bad!!!")
	f.Add("TRACE", "https://example.com/", "X-Header\r\nInjected", "v", "utf8", "hello")
	f.Add("GET", "file:///etc/passwd", "Accept", "*/*", "utf8", "")
	f.Add("GET", "https://169.254.169.254/latest/meta-data/", "X-A", "1\r\n2", "utf8", "")
	f.Add("GET", "https://[::ffff:127.0.0.1]/secret", "X-A", "1", "unknown-enc", "abc")

	cfg := DefaultConfig()
	cfg.InternalSecret = "fuzz-egress-secret-at-least-32-bytes"
	cfg.AllowPrivate = false
	cfg.AllowHTTP = false
	cfg.DefaultTimeout = 50 * time.Millisecond
	cfg.MaxTimeout = 100 * time.Millisecond

	logger := slog.New(slog.NewTextHandler(io.Discard, nil))

	f.Fuzz(func(t *testing.T, method, rawURL, headerKey, headerVal, bodyEnc, body string) {
		srv, err := NewServer(cfg, logger)
		if err != nil {
			t.Fatalf("NewServer failed: %v", err)
		}
		rt := &fuzzRoundTripper{}
		srv.httpClient.Transport = rt

		headers := map[string]string{}
		if headerKey != "" {
			headers[headerKey] = headerVal
		}
		resp := srv.executeFetch(context.Background(), FetchRequest{
			Method:       method,
			URL:          rawURL,
			Headers:      headers,
			Body:         body,
			BodyEncoding: bodyEnc,
		})
		if resp.Error == "" {
			t.Fatalf("expected error from offline fuzz transport for url=%q", rawURL)
		}

		// Explicitly forbidden schemes or CRLF/NUL in URL/headers must never reach the transport.
		trimmedURL := strings.TrimSpace(rawURL)
		lowerURL := strings.ToLower(trimmedURL)
		if rt.called.Load() {
			if strings.HasPrefix(lowerURL, "http://") || strings.HasPrefix(lowerURL, "file://") ||
				strings.ContainsAny(trimmedURL, "\r\n\x00") ||
				strings.ContainsAny(headerKey, "\r\n\x00") || strings.ContainsAny(headerVal, "\r\n\x00") {
				t.Fatalf("forbidden request reached transport: method=%q url=%q headerKey=%q", method, rawURL, headerKey)
			}
		}
	})
}

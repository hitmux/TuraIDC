package vncrelay

import (
	"strings"
	"testing"
)

// FuzzOriginNormalization verifies NormalizeOrigin idempotency, canonical output
// guarantees, and defense-in-depth behavior in IsAllowedOrigin.
func FuzzOriginNormalization(f *testing.F) {
	seeds := []struct {
		client  string
		allowed string
		def     string
	}{
		{"https://console.example.com", "https://console.example.com:443", ""},
		{"http://example.com:80", "http://EXAMPLE.COM", ""},
		{"https://[::1]:8443/path?x=1", "https://[::1]:8443", ""},
		{"https://evil.com", "https://console.example.com", ""},
		{"javascript:alert(1)", "https://console.example.com", ""},
		{"javascript://example.com", "https://console.example.com", ""},
		{"A://::", "https://console.example.com", ""},
		{"http://::", "https://console.example.com", ""},
		{"https://[0::1]:0443", "https://[::1]", ""},
		{"", "https://console.example.com", ""},
		{"  HTTPS://Console.Example.COM:443/foo  ", "", "https://console.example.com"},
	}
	for _, s := range seeds {
		f.Add(s.client, s.allowed, s.def)
	}

	f.Fuzz(func(t *testing.T, clientOrigin, allowedOrigin, defaultOrigin string) {
		norm := NormalizeOrigin(clientOrigin)
		if norm != "" {
			if norm != strings.ToLower(norm) {
				t.Fatalf("NormalizeOrigin(%q) returned non-lowercase %q", clientOrigin, norm)
			}
			if !strings.Contains(norm, "://") {
				t.Fatalf("NormalizeOrigin(%q) missing scheme separator: %q", clientOrigin, norm)
			}
			// Idempotency: normalizing an already normalized origin must be stable.
			if again := NormalizeOrigin(norm); again != norm {
				t.Fatalf("NormalizeOrigin not idempotent: %q -> %q -> %q", clientOrigin, norm, again)
			}
		}

		allowed := IsAllowedOrigin(clientOrigin, allowedOrigin, defaultOrigin)
		expected := NormalizeOrigin(allowedOrigin)
		if expected == "" {
			expected = NormalizeOrigin(defaultOrigin)
		}
		if expected != "" && norm == "" && allowed {
			t.Fatalf("IsAllowedOrigin allowed empty/invalid clientOrigin %q when expected=%q", clientOrigin, expected)
		}
	})
}

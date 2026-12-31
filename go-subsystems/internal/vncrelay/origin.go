package vncrelay

import (
	"net"
	"net/url"
	"strings"
)

// NormalizeOrigin normalizes an Origin URL into lowercase scheme://host[:port],
// stripping default ports (80 for http, 443 for https). Matches VncRelayCommand::normalizeOrigin.
func NormalizeOrigin(raw string) string {
	trimmed := strings.TrimSpace(raw)
	if trimmed == "" {
		return ""
	}
	u, err := url.Parse(trimmed)
	if err != nil {
		return ""
	}
	scheme := strings.ToLower(strings.TrimSpace(u.Scheme))
	host := strings.ToLower(strings.TrimSpace(u.Hostname()))
	if scheme == "" || host == "" {
		return ""
	}

	formattedHost := host
	if strings.Contains(host, ":") {
		formattedHost = "[" + host + "]"
	}

	port := strings.TrimSpace(u.Port())
	defaultPort := "80"
	if scheme == "https" {
		defaultPort = "443"
	}
	if port != "" && port != defaultPort {
		return scheme + "://" + net.JoinHostPort(host, port)
	}
	return scheme + "://" + formattedHost
}

// IsAllowedOrigin performs fail-closed defense-in-depth Origin comparison.
// If neither allowedOrigin nor defaultOrigin is configured (normalizes to empty),
// returns false so misconfigured callers never silently bypass Origin checks.
// Otherwise clientOrigin must normalize to the exact same origin (case-insensitive).
func IsAllowedOrigin(clientOrigin, allowedOrigin, defaultOrigin string) bool {
	expected := NormalizeOrigin(allowedOrigin)
	if expected == "" {
		expected = NormalizeOrigin(defaultOrigin)
	}
	if expected == "" {
		return false
	}
	actual := NormalizeOrigin(clientOrigin)
	if actual == "" {
		return false
	}
	return strings.EqualFold(expected, actual)
}

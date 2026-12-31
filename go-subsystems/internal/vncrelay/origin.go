package vncrelay

import (
	"net"
	"net/netip"
	"net/url"
	"strconv"
	"strings"
)

// NormalizeOrigin normalizes an HTTP(S) Origin URL into lowercase scheme://host[:port],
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
	if scheme != "http" && scheme != "https" {
		return ""
	}
	host := strings.ToLower(strings.TrimSpace(u.Hostname()))
	if host == "" {
		return ""
	}

	formattedHost := host
	if strings.Contains(host, ":") {
		addr, parseErr := netip.ParseAddr(host)
		if parseErr != nil || !addr.Is6() || addr.Zone() != "" {
			return ""
		}
		host = addr.String()
		formattedHost = "[" + host + "]"
	} else if !isValidOriginHost(host) {
		return ""
	}

	rawPort := strings.TrimSpace(u.Port())
	port := ""
	if rawPort != "" {
		portNum, parseErr := strconv.Atoi(rawPort)
		if parseErr != nil || portNum < 1 || portNum > 65535 {
			return ""
		}
		port = strconv.Itoa(portNum)
	}

	defaultPort := "80"
	if scheme == "https" {
		defaultPort = "443"
	}
	if port != "" && port != defaultPort {
		return scheme + "://" + net.JoinHostPort(host, port)
	}
	return scheme + "://" + formattedHost
}

func isValidOriginHost(host string) bool {
	for i := 0; i < len(host); i++ {
		c := host[i]
		if c <= 0x20 || c >= 0x7f {
			return false
		}
		switch c {
		case '/', '\\', '?', '#', '@', '[', ']', '%', ':':
			return false
		}
	}
	return true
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

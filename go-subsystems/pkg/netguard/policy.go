package netguard

import (
	"context"
	"errors"
	"fmt"
	"net"
	"net/netip"
	"strings"
	"syscall"
	"time"
	"unicode"
)

// ErrBlockedAddress indicates that a target host or resolved IP address is
// blocked by the SSRF public-IP policy.
var ErrBlockedAddress = errors.New("address is private, reserved, or otherwise disallowed")

// ErrInvalidHost indicates that a target host is empty or contains illegal characters.
var ErrInvalidHost = errors.New("invalid target host")

var (
	blockedIPv4Prefixes = mustParsePrefixes(
		"0.0.0.0/8",
		"10.0.0.0/8",
		"100.64.0.0/10",
		"127.0.0.0/8",
		"169.254.0.0/16",
		"172.16.0.0/12",
		"192.0.0.0/24",
		"192.0.2.0/24",
		"192.88.99.0/24",
		"192.168.0.0/16",
		"198.18.0.0/15",
		"198.51.100.0/24",
		"203.0.113.0/24",
		"224.0.0.0/4",
		"240.0.0.0/4",
	)

	ipv6GlobalUnicastPrefix = netip.MustParsePrefix("2000::/3")

	blockedIPv6Prefixes = mustParsePrefixes(
		"2001::/23",
		"2001:db8::/32",
		"2002::/16",
		"3fff::/20",
	)
)

func mustParsePrefixes(cidrs ...string) []netip.Prefix {
	out := make([]netip.Prefix, 0, len(cidrs))
	for _, cidr := range cidrs {
		out = append(out, netip.MustParsePrefix(cidr))
	}
	return out
}

// AllowsIP reports whether raw is a globally routable public IP address.
// The policy matches backend/app/Support/PublicIpPolicy.php byte-for-byte:
// IPv4-mapped (::ffff:a.b.c.d) and IPv4-compatible (::a.b.c.d, 96-bit zero prefix)
// IPv6 addresses are normalized to IPv4 before CIDR evaluation.
func AllowsIP(raw string) bool {
	cleaned := strings.Trim(raw, "[] \t\r\n")
	if cleaned == "" {
		return false
	}

	addr, err := netip.ParseAddr(cleaned)
	if err != nil || addr.Zone() != "" {
		return false
	}

	if addr.Is6() {
		b := addr.As16()
		if isAllZero(b[:12]) || (isAllZero(b[:10]) && b[10] == 0xff && b[11] == 0xff) {
			addr = netip.AddrFrom4([4]byte{b[12], b[13], b[14], b[15]})
		}
	}

	if addr.Is4() {
		for _, prefix := range blockedIPv4Prefixes {
			if prefix.Contains(addr) {
				return false
			}
		}
		return true
	}

	// IPv6 accepts only global unicast outside blocked special-purpose ranges.
	if !ipv6GlobalUnicastPrefix.Contains(addr) {
		return false
	}
	for _, prefix := range blockedIPv6Prefixes {
		if prefix.Contains(addr) {
			return false
		}
	}
	return true
}

// IsPrivateOrReservedIP is the inverse of AllowsIP.
func IsPrivateOrReservedIP(raw string) bool {
	return !AllowsIP(raw)
}

func isAllZero(b []byte) bool {
	for _, v := range b {
		if v != 0 {
			return false
		}
	}
	return true
}

// ValidateHost checks whether a hostname or IP literal is syntactically valid
// and allowed under allowPrivate.
func ValidateHost(host string, allowPrivate bool) error {
	if host == "" || strings.ContainsAny(host, "\x00@/\\?#") {
		return fmt.Errorf("netguard: %w", ErrInvalidHost)
	}
	for _, r := range host {
		if unicode.IsSpace(r) {
			return fmt.Errorf("netguard: %w", ErrInvalidHost)
		}
	}
	trimmed := host
	if allowPrivate {
		return nil
	}

	// Unwrap IPv6 brackets and trailing DNS root dot before denylist checks.
	unbracketed := strings.Trim(trimmed, "[]")
	lower := strings.TrimSuffix(strings.ToLower(unbracketed), ".")

	switch lower {
	case "localhost", "localhost.localdomain", "ip6-localhost", "0.0.0.0", "::", "::1":
		return fmt.Errorf("netguard: %w: %s", ErrBlockedAddress, trimmed)
	}
	if strings.HasPrefix(lower, "0.0.0.0") {
		return fmt.Errorf("netguard: %w: %s", ErrBlockedAddress, trimmed)
	}

	if addr, err := netip.ParseAddr(unbracketed); err == nil {
		if !AllowsIP(addr.String()) {
			return fmt.Errorf("netguard: %w: %s", ErrBlockedAddress, trimmed)
		}
	}

	return nil
}

// SafeDialer returns a *net.Dialer that enforces AllowsIP on the actual kernel
// connect target via Dialer.Control when allowPrivate is false, preventing DNS
// rebinding (TOCTOU) attacks.
func SafeDialer(allowPrivate bool, timeout time.Duration) *net.Dialer {
	if timeout <= 0 {
		timeout = 10 * time.Second
	}
	d := &net.Dialer{
		Timeout:   timeout,
		KeepAlive: 30 * time.Second,
	}
	if allowPrivate {
		return d
	}

	d.Control = func(_ string, address string, _ syscall.RawConn) error {
		host, _, err := net.SplitHostPort(address)
		if err != nil {
			return fmt.Errorf("netguard: invalid connect target %q: %w", address, err)
		}
		if !AllowsIP(host) {
			return fmt.Errorf("netguard: %w: %s", ErrBlockedAddress, host)
		}
		return nil
	}
	return d
}

// SafeDialContext returns a DialContext function combining pre-dial hostname
// validation with SafeDialer's kernel-level IP verification.
func SafeDialContext(allowPrivate bool, timeout time.Duration) func(ctx context.Context, network, addr string) (net.Conn, error) {
	dialer := SafeDialer(allowPrivate, timeout)
	return func(ctx context.Context, network, addr string) (net.Conn, error) {
		host, _, err := net.SplitHostPort(addr)
		if err != nil {
			return nil, fmt.Errorf("netguard: invalid dial address %q: %w", addr, err)
		}
		if err := ValidateHost(host, allowPrivate); err != nil {
			return nil, err
		}
		return dialer.DialContext(ctx, network, addr)
	}
}

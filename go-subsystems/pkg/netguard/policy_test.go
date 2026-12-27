package netguard

import (
	"context"
	"errors"
	"net"
	"testing"
	"time"
)

func TestAllowsIP_PrivateAndReservedRejected(t *testing.T) {
	t.Parallel()

	// Complete parity with backend/tests/Feature/VncRelayPrivateIpGuardTest.php
	// plus additional CIDR boundary cases from PublicIpPolicy.php.
	cases := []struct {
		ip    string
		label string
	}{
		// IPv4-mapped IPv6
		{"::ffff:127.0.0.1", "IPv4-mapped loopback"},
		{"::ffff:169.254.169.254", "IPv4-mapped cloud metadata"},
		{"::ffff:10.0.0.5", "IPv4-mapped RFC1918 10/8"},
		{"::ffff:192.168.1.1", "IPv4-mapped RFC1918 192.168/16"},
		{"::ffff:172.16.0.1", "IPv4-mapped RFC1918 172.16/12"},
		{"::ffff:100.64.0.1", "IPv4-mapped CGNAT"},
		{"::ffff:0.0.0.0", "IPv4-mapped unspecified"},
		{"::FFFF:127.0.0.1", "uppercase IPv4-mapped loopback"},
		// IPv4-compatible IPv6
		{"::127.0.0.1", "IPv4-compatible loopback"},
		// Bare IPv4 & IPv6 private/reserved
		{"127.0.0.1", "bare IPv4 loopback"},
		{"10.1.2.3", "bare RFC1918 10/8"},
		{"169.254.169.254", "bare cloud metadata"},
		{"192.168.0.10", "bare RFC1918 192.168/16"},
		{"::1", "IPv6 loopback"},
		{"ff02::1", "IPv6 multicast"},
		{"2001:db8::1", "IPv6 documentation"},
		{"2002:7f00:1::1", "6to4 embedded loopback"},
		{"::", "IPv6 unspecified"},
		{"fe80::1", "IPv6 link-local"},
		{"fc00::1", "IPv6 ULA fc00"},
		{"fd12:3456::1", "IPv6 ULA fd"},
		{"not-an-ip", "invalid input rejected"},
		// RFC 6890 special-purpose ranges
		{"192.0.2.1", "TEST-NET-1"},
		{"198.51.100.1", "TEST-NET-2"},
		{"203.0.113.10", "TEST-NET-3"},
		{"::ffff:203.0.113.10", "IPv4-mapped TEST-NET-3"},
		{"198.18.0.1", "benchmarking 198.18/15"},
		{"192.88.99.1", "deprecated 6to4 relay anycast"},
		{"224.0.0.1", "IPv4 multicast"},
		{"239.255.255.250", "IPv4 multicast SSDP"},
		{"240.0.0.1", "IPv4 reserved 240/4"},
		{"255.255.255.255", "limited broadcast"},
		{"::ffff:224.0.0.1", "IPv4-mapped multicast"},
		// Extra boundary & formatting cases
		{"", "empty string"},
		{"   ", "whitespace only"},
		{"[::1]", "bracketed IPv6 loopback"},
		{"[::ffff:127.0.0.1]", "bracketed IPv4-mapped loopback"},
		{"fe80::1%eth0", "IPv6 with zone ID"},
		{"192.0.0.1", "IETF protocol assignments 192.0.0.0/24"},
		{"172.31.255.255", "RFC1918 172.16/12 upper bound"},
		{"198.19.255.255", "benchmarking 198.18/15 upper bound"},
		{"2001:0::1", "IPv6 Teredo / IETF 2001::/23"},
		{"2001:1ff::1", "IPv6 2001::/23 upper bound"},
		{"3fff::1", "IPv6 documentation 3fff::/20"},
		{"1000::1", "IPv6 outside 2000::/3"},
		{"4000::1", "IPv6 outside 2000::/3 upper"},
	}

	for _, tc := range cases {
		tc := tc
		t.Run(tc.label+"_"+tc.ip, func(t *testing.T) {
			t.Parallel()
			if AllowsIP(tc.ip) {
				t.Fatalf("expected %q (%s) to be rejected", tc.ip, tc.label)
			}
			if !IsPrivateOrReservedIP(tc.ip) {
				t.Fatalf("expected IsPrivateOrReservedIP(%q) == true", tc.ip)
			}
		})
	}
}

func TestAllowsIP_PublicAllowed(t *testing.T) {
	t.Parallel()

	// Complete parity with all 13 public cases in VncRelayPrivateIpGuardTest.php.
	cases := []struct {
		ip    string
		label string
	}{
		{"8.8.8.8", "public IPv4 Google DNS"},
		{"1.1.1.1", "public IPv4 Cloudflare DNS"},
		{"9.9.9.9", "public IPv4 Quad9"},
		{"104.16.0.1", "public IPv4 CDN"},
		{"::ffff:8.8.8.8", "IPv4-mapped public address"},
		{"2001:4860:4860::8888", "public IPv6 Google"},
		{"2400:3200::1", "public IPv6 Alibaba"},
		{"192.0.1.255", "between 192.0.0.0/24 and 192.0.2.0/24"},
		{"198.17.255.255", "just before 198.18.0.0/15"},
		{"198.20.0.1", "just after 198.18.0.0/15"},
		{"223.255.255.255", "just before 224.0.0.0/4"},
		{"100.63.255.255", "just before 100.64.0.0/10"},
		{"100.128.0.1", "just after 100.64.0.0/10"},
		// Bracketed & trimmed public IPv6
		{" [2001:4860:4860::8888] ", "bracketed public IPv6"},
	}

	for _, tc := range cases {
		tc := tc
		t.Run(tc.label+"_"+tc.ip, func(t *testing.T) {
			t.Parallel()
			if !AllowsIP(tc.ip) {
				t.Fatalf("expected %q (%s) to be allowed", tc.ip, tc.label)
			}
			if IsPrivateOrReservedIP(tc.ip) {
				t.Fatalf("expected IsPrivateOrReservedIP(%q) == false", tc.ip)
			}
		})
	}
}

func TestValidateHost(t *testing.T) {
	t.Parallel()

	blocked := []string{
		"localhost",
		"LOCALHOST",
		"localhost.",
		"localhost.localdomain",
		"ip6-localhost",
		"0.0.0.0",
		"::",
		"::1",
		"[::1]",
		"127.0.0.1",
		"::ffff:127.0.0.1",
	}
	for _, host := range blocked {
		if err := ValidateHost(host, false); !errors.Is(err, ErrBlockedAddress) {
			t.Fatalf("ValidateHost(%q, false) = %v, want ErrBlockedAddress", host, err)
		}
	}

	if err := ValidateHost("bad\r\nhost", false); !errors.Is(err, ErrInvalidHost) {
		t.Fatalf("expected ErrInvalidHost for CRLF host, got %v", err)
	}
	invalidHosts := []string{
		"",
		" ",
		"example.com ",
		" example.com",
		"bad host.example.com",
		"bad\thost.example.com",
		"user@example.com",
		"example.com/path",
		`example.com\path`,
		"example.com?query=1",
		"example.com#fragment",
		"null\x00byte.example.com",
	}
	for _, h := range invalidHosts {
		for _, allowPrivate := range []bool{false, true} {
			if err := ValidateHost(h, allowPrivate); !errors.Is(err, ErrInvalidHost) {
				t.Fatalf("ValidateHost(%q, allowPrivate=%v) = %v, want ErrInvalidHost", h, allowPrivate, err)
			}
		}
	}
	if err := ValidateHost("localhost", true); err != nil {
		t.Fatalf("ValidateHost(localhost, true) unexpected error: %v", err)
	}
	if err := ValidateHost("vnc.example.com", false); err != nil {
		t.Fatalf("ValidateHost(vnc.example.com, false) unexpected error: %v", err)
	}
}

func TestSafeDialer_BlocksLoopbackAndAllowsWhenPermitted(t *testing.T) {
	t.Parallel()

	ln, err := net.Listen("tcp", "127.0.0.1:0")
	if err != nil {
		t.Fatalf("failed to start loopback listener: %v", err)
	}
	defer func() { _ = ln.Close() }()

	go func() {
		for {
			conn, acceptErr := ln.Accept()
			if acceptErr != nil {
				return
			}
			_ = conn.Close()
		}
	}()

	ctx, cancel := context.WithTimeout(context.Background(), 2*time.Second)
	defer cancel()

	// Strict SafeDialer must reject loopback at Control hook before connect(2).
	strictDialer := SafeDialer(false, time.Second)
	if conn, err := strictDialer.DialContext(ctx, "tcp", ln.Addr().String()); err == nil {
		_ = conn.Close()
		t.Fatalf("expected strict SafeDialer to block %s", ln.Addr().String())
	} else if !errors.Is(err, ErrBlockedAddress) {
		t.Fatalf("expected ErrBlockedAddress, got %v", err)
	}

	// SafeDialContext must also reject localhost hostname directly.
	_, port, _ := net.SplitHostPort(ln.Addr().String())
	strictDialCtx := SafeDialContext(false, time.Second)
	if conn, err := strictDialCtx(ctx, "tcp", net.JoinHostPort("localhost", port)); err == nil {
		_ = conn.Close()
		t.Fatalf("expected strict SafeDialContext to block localhost")
	} else if !errors.Is(err, ErrBlockedAddress) {
		t.Fatalf("expected ErrBlockedAddress for localhost, got %v", err)
	}

	// Permissive dialer (dev/testing) succeeds.
	permissiveDialer := SafeDialer(true, time.Second)
	conn, err := permissiveDialer.DialContext(ctx, "tcp", ln.Addr().String())
	if err != nil {
		t.Fatalf("expected allowPrivate SafeDialer to succeed, got %v", err)
	}
	_ = conn.Close()
}

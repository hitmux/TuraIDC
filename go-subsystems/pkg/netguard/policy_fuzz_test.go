package netguard

import (
	"net/netip"
	"strings"
	"testing"
	"unicode"
)

// FuzzAllowsIP verifies that AllowsIP never panics on arbitrary inputs, always
// agrees with IsPrivateOrReservedIP, and never permits loopback, link-local,
// private, multicast, unspecified, or zoned addresses.
func FuzzAllowsIP(f *testing.F) {
	seeds := []string{
		"",
		"127.0.0.1",
		"10.0.0.1",
		"169.254.169.254",
		"172.16.0.1",
		"192.168.1.1",
		"100.64.0.1",
		"0.0.0.0",
		"8.8.8.8",
		"1.1.1.1",
		"::1",
		"::ffff:127.0.0.1",
		"::ffff:169.254.169.254",
		"::127.0.0.1",
		"[::ffff:10.0.0.1]",
		"fe80::1%eth0",
		"2001:db8::1",
		"2606:4700:4700::1111",
		"not-an-ip",
	}
	for _, s := range seeds {
		f.Add(s)
	}

	f.Fuzz(func(t *testing.T, raw string) {
		allowed := AllowsIP(raw)
		if IsPrivateOrReservedIP(raw) == allowed {
			t.Fatalf("IsPrivateOrReservedIP(%q) did not invert AllowsIP", raw)
		}
		if !allowed {
			return
		}

		cleaned := strings.Trim(raw, "[] \t\r\n")
		addr, err := netip.ParseAddr(cleaned)
		if err != nil {
			t.Fatalf("AllowsIP(%q) returned true for unparseable IP: %v", raw, err)
		}
		if addr.Zone() != "" {
			t.Fatalf("AllowsIP(%q) allowed zoned address", raw)
		}
		unmapped := addr.Unmap()
		if unmapped.IsLoopback() || unmapped.IsPrivate() || unmapped.IsLinkLocalUnicast() ||
			unmapped.IsLinkLocalMulticast() || unmapped.IsMulticast() || unmapped.IsUnspecified() {
			t.Fatalf("AllowsIP(%q) allowed non-public address %s", raw, unmapped)
		}
	})
}

// FuzzValidateHost verifies syntactic rejection of control/delimiter characters
// and SSRF blocking of private literals when allowPrivate is false.
func FuzzValidateHost(f *testing.F) {
	seeds := []string{
		"",
		"example.com",
		"localhost",
		"localhost.",
		"127.0.0.1",
		"[::1]",
		"::ffff:169.254.169.254",
		"0.0.0.0",
		"evil.com@127.0.0.1",
		"evil.com/path",
		"evil.com?x=1",
		"evil.com#frag",
		"evil.com\x00.safe.com",
		"evil.com\r\nX-Test: 1",
		"8.8.8.8",
	}
	for _, s := range seeds {
		f.Add(s, false)
		f.Add(s, true)
	}

	f.Fuzz(func(t *testing.T, host string, allowPrivate bool) {
		err := ValidateHost(host, allowPrivate)
		if err != nil {
			return
		}

		if host == "" || strings.ContainsAny(host, "\x00@/\\?#") {
			t.Fatalf("ValidateHost(%q, %v) accepted illegal delimiter/empty host", host, allowPrivate)
		}
		for _, r := range host {
			if unicode.IsSpace(r) {
				t.Fatalf("ValidateHost(%q, %v) accepted whitespace", host, allowPrivate)
			}
		}

		if !allowPrivate {
			unbracketed := strings.Trim(host, "[]")
			if addr, parseErr := netip.ParseAddr(unbracketed); parseErr == nil && !AllowsIP(addr.String()) {
				t.Fatalf("ValidateHost(%q, false) accepted blocked IP literal %s", host, addr)
			}
		}
	})
}

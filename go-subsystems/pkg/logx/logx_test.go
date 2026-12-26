package logx

import (
	"bytes"
	"encoding/json"
	"errors"
	"fmt"
	"log/slog"
	"net/url"
	"strings"
	"testing"
)

func TestMaskToken(t *testing.T) {
	t.Parallel()

	tests := []struct {
		in   string
		want string
	}{
		{"", ""},
		{"   ", ""},
		{"abc", "***"},
		{"12345678", "********"},
		{"123456789", "1234*6789"},
		{"abcd12345678wxyz", "abcd********wxyz"},
	}
	for _, tc := range tests {
		if got := MaskToken(tc.in); got != tc.want {
			t.Fatalf("MaskToken(%q) = %q, want %q", tc.in, got, tc.want)
		}
	}
}

func TestMaskUpstreamPath(t *testing.T) {
	t.Parallel()

	tests := []struct {
		in   string
		want string
	}{
		{"", ""},
		{"/websockify?password=secret&token=xyz", "/websockify"},
		{"websockify?token=abc#frag", "websockify"},
		{"wss://vnc.example.com/websockify?password=topsecret", "/websockify"},
		{"?password=onlyquery", ""},
	}
	for _, tc := range tests {
		if got := MaskUpstreamPath(tc.in); got != tc.want {
			t.Fatalf("MaskUpstreamPath(%q) = %q, want %q", tc.in, got, tc.want)
		}
	}
}

func TestMaskSecret(t *testing.T) {
	t.Parallel()

	if got := MaskSecret(""); got != "" {
		t.Fatalf("expected empty string, got %q", got)
	}
	if got := MaskSecret("super-secret-key"); got != "***" {
		t.Fatalf("expected ***, got %q", got)
	}
}

func TestNewLogger_JSONOutput(t *testing.T) {
	t.Parallel()

	var buf bytes.Buffer
	logger := NewLogger(&buf, ParseLevel("info"))
	logger.Info("vnc_event", "token", MaskToken("abcd12345678wxyz"))

	var parsed map[string]any
	if err := json.Unmarshal(buf.Bytes(), &parsed); err != nil {
		t.Fatalf("expected valid JSON log line, got %q: %v", buf.String(), err)
	}
	if parsed["msg"] != "vnc_event" {
		t.Fatalf("unexpected msg: %v", parsed["msg"])
	}
	if parsed["token"] != "abcd********wxyz" {
		t.Fatalf("unexpected masked token: %v", parsed["token"])
	}
	if ParseLevel("debug") != slog.LevelDebug || ParseLevel("warn") != slog.LevelWarn || ParseLevel("error") != slog.LevelError {
		t.Fatalf("ParseLevel mapping failed")
	}
}

func TestSanitizeURLError(t *testing.T) {
	t.Parallel()

	if got := SanitizeURLError(nil); got != "" {
		t.Fatalf("SanitizeURLError(nil) = %q, want empty", got)
	}

	direct := &url.Error{
		Op:  "Get",
		URL: "wss://" + "admin" + ":" + "superpass" + "@vnc.example.com:8006/websockify?password=secret123&ticket=tokXYZ&token=abc#fragSecret",
		Err: errors.New("connection refused"),
	}
	gotDirect := SanitizeURLError(direct)
	for _, leak := range []string{"admin", "superpass", "password=", "secret123", "ticket=", "tokXYZ", "token=", "fragSecret"} {
		if strings.Contains(gotDirect, leak) {
			t.Fatalf("direct error leaked %q in %q", leak, gotDirect)
		}
	}
	if !strings.Contains(gotDirect, `Get "wss://vnc.example.com:8006/websockify": connection refused`) {
		t.Fatalf("unexpected sanitized direct error: %q", gotDirect)
	}

	wrapped := fmt.Errorf("failed to WebSocket dial: %w", direct)
	gotWrapped := SanitizeURLError(wrapped)
	for _, leak := range []string{"superpass", "secret123", "tokXYZ", "fragSecret"} {
		if strings.Contains(gotWrapped, leak) {
			t.Fatalf("wrapped error leaked %q in %q", leak, gotWrapped)
		}
	}
	if !strings.Contains(gotWrapped, "wss://vnc.example.com:8006/websockify") {
		t.Fatalf("expected sanitized host/path in wrapped error: %q", gotWrapped)
	}

	nested := &url.Error{
		Op:  "Get",
		URL: "https://" + "outer" + ":" + "pass1" + "@outer.example.com/a?token=outerSecret",
		Err: &url.Error{
			Op:  "Dial",
			URL: "wss://" + "inner" + ":" + "pass2" + "@inner.example.com/b?password=innerSecret",
			Err: errors.New("eof"),
		},
	}
	gotNested := SanitizeURLError(nested)
	for _, leak := range []string{"pass1", "outerSecret", "pass2", "innerSecret"} {
		if strings.Contains(gotNested, leak) {
			t.Fatalf("nested error leaked %q in %q", leak, gotNested)
		}
	}

	inlineErr := fmt.Errorf("dial failed for wss://u:p%shost.example.com/ws?ticket=inlineSecret: bad gateway", string(rune(64)))
	joined := errors.Join(direct, inlineErr)
	gotJoined := SanitizeURLError(joined)
	for _, leak := range []string{"superpass", "secret123", "inlineSecret", "u:p@"} {
		if strings.Contains(gotJoined, leak) {
			t.Fatalf("joined error leaked %q in %q", leak, gotJoined)
		}
	}
}

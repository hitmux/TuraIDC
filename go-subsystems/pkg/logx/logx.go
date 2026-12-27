package logx

import (
	"errors"
	"fmt"
	"io"
	"log/slog"
	"net/url"
	"os"
	"strings"
)

// NewLogger creates a structured JSON slog.Logger writing to w (defaults to os.Stderr).
func NewLogger(w io.Writer, level slog.Level) *slog.Logger {
	if w == nil {
		w = os.Stderr
	}
	handler := slog.NewJSONHandler(w, &slog.HandlerOptions{
		Level: level,
	})
	return slog.New(handler)
}

// ParseLevel converts a level string (debug/info/warn/error) into slog.Level,
// defaulting to slog.LevelInfo.
func ParseLevel(raw string) slog.Level {
	switch strings.ToLower(strings.TrimSpace(raw)) {
	case "debug":
		return slog.LevelDebug
	case "warn", "warning":
		return slog.LevelWarn
	case "error":
		return slog.LevelError
	default:
		return slog.LevelInfo
	}
}

// MaskToken redacts a relay token for safe logging, matching VncRelayCommand::maskToken:
// tokens of length <= 8 are fully masked; longer tokens keep only the first 4 and last 4 chars.
func MaskToken(token string) string {
	token = strings.TrimSpace(token)
	if token == "" {
		return ""
	}
	if len(token) <= 8 {
		return strings.Repeat("*", len(token))
	}
	return token[:4] + strings.Repeat("*", len(token)-8) + token[len(token)-4:]
}

// MaskUpstreamPath strips query parameters and fragments from an upstream VNC path
// so embedded passwords or tickets are never emitted to logs.
func MaskUpstreamPath(rawPath string) string {
	trimmed := strings.TrimSpace(rawPath)
	if trimmed == "" {
		return ""
	}
	if u, err := url.Parse(trimmed); err == nil && strings.TrimSpace(u.Path) != "" {
		return strings.TrimSpace(u.Path)
	}
	if idx := strings.IndexAny(trimmed, "?#"); idx >= 0 {
		return trimmed[:idx]
	}
	return trimmed
}

// MaskSecret redacts a secret completely without exposing any prefix or suffix.
func MaskSecret(secret string) string {
	if strings.TrimSpace(secret) == "" {
		return ""
	}
	return "***"
}

// SanitizeURLError recursively unwraps *url.Error values and strips URL userinfo,
// query strings, and fragments so embedded upstream credentials (e.g. password=,
// token=, ticket=) are never emitted to logs or error messages.
func SanitizeURLError(err error) string {
	if err == nil {
		return ""
	}
	return sanitizeErrorDepth(err, 0)
}

func sanitizeErrorDepth(err error, depth int) string {
	if err == nil {
		return ""
	}
	if depth > 16 {
		return sanitizeInlineURLs(err.Error())
	}

	var directUE *url.Error
	if ue, ok := err.(*url.Error); ok { //nolint:errorlint // intentionally checking direct *url.Error; wrapped errors are traversed below
		directUE = ue
	}
	if directUE != nil {
		return formatSanitizedURLError(directUE, depth)
	}

	raw := err.Error()
	var urlErrs []*url.Error
	collectURLErrors(err, &urlErrs, depth)
	for _, ue := range urlErrs {
		orig := ue.Error()
		sanitized := formatSanitizedURLError(ue, depth+1)
		if orig != "" {
			raw = strings.ReplaceAll(raw, orig, sanitized)
		}
		if ue.URL != "" {
			raw = strings.ReplaceAll(raw, ue.URL, sanitizeURLString(ue.URL))
		}
	}
	return sanitizeInlineURLs(raw)
}

func collectURLErrors(err error, out *[]*url.Error, depth int) {
	if err == nil || depth > 16 {
		return
	}
	if ue, ok := err.(*url.Error); ok { //nolint:errorlint // intentionally checking current node during recursive Unwrap traversal
		*out = append(*out, ue)
		collectURLErrors(ue.Err, out, depth+1)
		return
	}
	if multi, ok := err.(interface{ Unwrap() []error }); ok {
		for _, child := range multi.Unwrap() {
			collectURLErrors(child, out, depth+1)
		}
		return
	}
	if child := errors.Unwrap(err); child != nil {
		collectURLErrors(child, out, depth+1)
	}
}

func formatSanitizedURLError(ue *url.Error, depth int) string {
	safeURL := sanitizeURLString(ue.URL)
	inner := sanitizeErrorDepth(ue.Err, depth+1)
	switch {
	case ue.Op != "" && inner != "":
		return fmt.Sprintf("%s %q: %s", ue.Op, safeURL, inner)
	case ue.Op != "":
		return fmt.Sprintf("%s %q", ue.Op, safeURL)
	case inner != "":
		return fmt.Sprintf("%q: %s", safeURL, inner)
	default:
		return fmt.Sprintf("%q", safeURL)
	}
}

// SanitizeURL strips URL userinfo, query strings, and fragments from a URL string
// so embedded credentials or tokens are never emitted to logs.
func SanitizeURL(rawURL string) string {
	return sanitizeURLString(rawURL)
}

func sanitizeURLString(rawURL string) string {
	trimmed := strings.TrimSpace(rawURL)
	if trimmed == "" {
		return ""
	}
	if u, err := url.Parse(trimmed); err == nil {
		u.User = nil
		u.RawQuery = ""
		u.Fragment = ""
		u.ForceQuery = false
		if u.Scheme != "" || u.Host != "" {
			if u.Path != "" {
				u.Path = MaskUpstreamPath(u.Path)
			}
			return u.String()
		}
		return MaskUpstreamPath(trimmed)
	}

	cleaned := trimmed
	if idx := strings.IndexAny(cleaned, "?#"); idx >= 0 {
		cleaned = cleaned[:idx]
	}
	if schemeIdx := strings.Index(cleaned, "://"); schemeIdx >= 0 {
		rest := cleaned[schemeIdx+3:]
		slashIdx := strings.IndexByte(rest, '/')
		authority := rest
		pathPart := ""
		if slashIdx >= 0 {
			authority = rest[:slashIdx]
			pathPart = rest[slashIdx:]
		}
		if atIdx := strings.LastIndexByte(authority, '@'); atIdx >= 0 {
			authority = authority[atIdx+1:]
		}
		return cleaned[:schemeIdx+3] + authority + pathPart
	}
	return cleaned
}

func sanitizeInlineURLs(s string) string {
	schemes := []string{"wss://", "ws://", "https://", "http://"}
	out := s
	for _, scheme := range schemes {
		searchFrom := 0
		for {
			idx := indexFoldASCII(out[searchFrom:], scheme)
			if idx < 0 {
				break
			}
			start := searchFrom + idx
			end := start + len(scheme)
			for end < len(out) {
				ch := out[end]
				if ch <= ' ' || ch == '"' || ch == '\'' || ch == ')' || ch == '>' || ch == ',' || ch == ';' {
					break
				}
				end++
			}
			token := out[start:end]
			clean := sanitizeURLString(token)
			out = out[:start] + clean + out[end:]
			searchFrom = start + len(clean)
		}
	}
	return out
}

func indexFoldASCII(s, lowerNeedle string) int {
	n := len(lowerNeedle)
	if n == 0 {
		return 0
	}
	if n > len(s) {
		return -1
	}
	for i := 0; i <= len(s)-n; i++ {
		match := true
		for j := 0; j < n; j++ {
			c := s[i+j]
			if c >= 'A' && c <= 'Z' {
				c += 'a' - 'A'
			}
			if c != lowerNeedle[j] {
				match = false
				break
			}
		}
		if match {
			return i
		}
	}
	return -1
}

package vncrelay

import (
	"errors"
	"flag"
	"fmt"
	"io"
	"net/netip"
	"net/url"
	"strconv"
	"strings"
	"time"
)

const (
	DefaultHost                     = "127.0.0.1"
	DefaultPort                     = 8100
	DefaultPath                     = "/ws/vnc"
	DefaultMetricsAddr              = "127.0.0.1:8101"
	DefaultInternalAPIBase          = "http://127.0.0.1:8000"
	DefaultMaxConnections           = 2048
	DefaultMaxConnectionsPerIP      = 16
	DefaultMaxConnectionsPerService = 8
	DefaultTrustedProxies           = "127.0.0.0/8,::1/128"
	DefaultHandshakeTimeout         = 15 * time.Second
	DefaultIdleTimeout              = 300 * time.Second
	DefaultFirstFrameTimeout        = 20 * time.Second
	DefaultMaxMessageBytes          = int64(1048576)
	DefaultShutdownTimeout          = 10 * time.Second
	DefaultLogLevel                 = "info"
	DefaultSSLVerify                = true
	DefaultAllowPrivateUpstream     = false
	DefaultAllowInsecureWS          = false
)

var (
	ErrEmptyInternalSecret = errors.New("vncrelay: VNC_RELAY_INTERNAL_SECRET or INTERNAL_SUBSYSTEM_SECRET is required and must not be empty")
	ErrInvalidConfig       = errors.New("vncrelay: invalid configuration")
)

// Config holds runtime settings for the vnc-relay subcommand.
type Config struct {
	Host                     string
	Port                     int
	Path                     string
	MetricsAddr              string
	InternalAPIBase          string
	InternalAPIHost          string
	InternalSecret           string
	MaxConnections           int
	MaxConnectionsPerIP      int
	MaxConnectionsPerService int
	TrustedProxies           string
	HandshakeTimeout         time.Duration
	IdleTimeout              time.Duration
	FirstFrameTimeout        time.Duration
	MaxMessageBytes          int64
	SSLVerify                bool
	CABundle                 string
	AllowPrivateUpstream     bool
	AllowInsecureWS          bool
	DefaultOrigin            string
	ShutdownTimeout          time.Duration
	LogLevel                 string
}

// DefaultConfig returns a Config populated with safe production defaults.
func DefaultConfig() Config {
	return Config{
		Host:                     DefaultHost,
		Port:                     DefaultPort,
		Path:                     DefaultPath,
		MetricsAddr:              DefaultMetricsAddr,
		InternalAPIBase:          DefaultInternalAPIBase,
		MaxConnections:           DefaultMaxConnections,
		MaxConnectionsPerIP:      DefaultMaxConnectionsPerIP,
		MaxConnectionsPerService: DefaultMaxConnectionsPerService,
		TrustedProxies:           DefaultTrustedProxies,
		HandshakeTimeout:         DefaultHandshakeTimeout,
		IdleTimeout:              DefaultIdleTimeout,
		FirstFrameTimeout:        DefaultFirstFrameTimeout,
		MaxMessageBytes:          DefaultMaxMessageBytes,
		SSLVerify:                DefaultSSLVerify,
		AllowPrivateUpstream:     DefaultAllowPrivateUpstream,
		AllowInsecureWS:          DefaultAllowInsecureWS,
		ShutdownTimeout:          DefaultShutdownTimeout,
		LogLevel:                 DefaultLogLevel,
	}
}

// LoadConfig parses configuration from environment variables (via lookupEnv,
// e.g. os.LookupEnv) and overrides them with CLI flags from args, then validates
// the resulting Config.
func LoadConfig(args []string, lookupEnv func(string) (string, bool)) (Config, error) {
	if lookupEnv == nil {
		lookupEnv = func(string) (string, bool) { return "", false }
	}
	getenv := func(key string) string {
		v, _ := lookupEnv(key)
		return v
	}
	cfg := DefaultConfig()

	if v := strings.TrimSpace(getenv("VNC_RELAY_HOST")); v != "" {
		cfg.Host = v
	}
	if v := strings.TrimSpace(getenv("VNC_RELAY_PORT")); v != "" {
		p, err := strconv.Atoi(v)
		if err != nil {
			return cfg, fmt.Errorf("%w: VNC_RELAY_PORT=%q: %w", ErrInvalidConfig, v, err)
		}
		cfg.Port = p
	}
	if v := strings.TrimSpace(getenv("VNC_RELAY_PATH")); v != "" {
		cfg.Path = v
	}
	if v, ok := lookupEnv("VNC_RELAY_METRICS_ADDR"); ok {
		cfg.MetricsAddr = strings.TrimSpace(v)
	}
	if v := strings.TrimSpace(getenv("VNC_RELAY_INTERNAL_API_BASE")); v != "" {
		cfg.InternalAPIBase = v
	}
	if v := strings.TrimSpace(getenv("VNC_RELAY_INTERNAL_API_HOST")); v != "" {
		cfg.InternalAPIHost = v
	}
	if v := strings.TrimSpace(getenv("VNC_RELAY_INTERNAL_SECRET")); v != "" {
		cfg.InternalSecret = v
	} else if v := strings.TrimSpace(getenv("INTERNAL_SUBSYSTEM_SECRET")); v != "" {
		cfg.InternalSecret = v
	}
	if v := strings.TrimSpace(getenv("VNC_RELAY_MAX_CONNECTIONS")); v != "" {
		n, err := strconv.Atoi(v)
		if err != nil {
			return cfg, fmt.Errorf("%w: VNC_RELAY_MAX_CONNECTIONS=%q: %w", ErrInvalidConfig, v, err)
		}
		cfg.MaxConnections = n
	}
	if v := strings.TrimSpace(getenv("VNC_RELAY_MAX_CONNECTIONS_PER_IP")); v != "" {
		n, err := strconv.Atoi(v)
		if err != nil {
			return cfg, fmt.Errorf("%w: VNC_RELAY_MAX_CONNECTIONS_PER_IP=%q: %w", ErrInvalidConfig, v, err)
		}
		cfg.MaxConnectionsPerIP = n
	}
	if v := strings.TrimSpace(getenv("VNC_RELAY_MAX_CONNECTIONS_PER_SERVICE")); v != "" {
		n, err := strconv.Atoi(v)
		if err != nil {
			return cfg, fmt.Errorf("%w: VNC_RELAY_MAX_CONNECTIONS_PER_SERVICE=%q: %w", ErrInvalidConfig, v, err)
		}
		cfg.MaxConnectionsPerService = n
	}
	if v, ok := lookupEnv("VNC_RELAY_TRUSTED_PROXIES"); ok {
		cfg.TrustedProxies = strings.TrimSpace(v)
	}
	if v := strings.TrimSpace(getenv("VNC_RELAY_HANDSHAKE_TIMEOUT")); v != "" {
		d, err := parseDurationFlex(v)
		if err != nil {
			return cfg, fmt.Errorf("%w: VNC_RELAY_HANDSHAKE_TIMEOUT=%q: %w", ErrInvalidConfig, v, err)
		}
		cfg.HandshakeTimeout = d
	} else if v := strings.TrimSpace(getenv("VNC_RELAY_CONNECT_TIMEOUT")); v != "" {
		d, err := parseDurationFlex(v)
		if err != nil {
			return cfg, fmt.Errorf("%w: VNC_RELAY_CONNECT_TIMEOUT=%q: %w", ErrInvalidConfig, v, err)
		}
		cfg.HandshakeTimeout = d
	}
	if v := strings.TrimSpace(getenv("VNC_RELAY_IDLE_TIMEOUT")); v != "" {
		d, err := parseDurationFlex(v)
		if err != nil {
			return cfg, fmt.Errorf("%w: VNC_RELAY_IDLE_TIMEOUT=%q: %w", ErrInvalidConfig, v, err)
		}
		cfg.IdleTimeout = d
	}
	if v := strings.TrimSpace(getenv("VNC_RELAY_FIRST_FRAME_TIMEOUT")); v != "" {
		d, err := parseDurationFlex(v)
		if err != nil {
			return cfg, fmt.Errorf("%w: VNC_RELAY_FIRST_FRAME_TIMEOUT=%q: %w", ErrInvalidConfig, v, err)
		}
		cfg.FirstFrameTimeout = d
	}
	if v := strings.TrimSpace(getenv("VNC_RELAY_MAX_MESSAGE_BYTES")); v != "" {
		n, err := strconv.ParseInt(v, 10, 64)
		if err != nil {
			return cfg, fmt.Errorf("%w: VNC_RELAY_MAX_MESSAGE_BYTES=%q: %w", ErrInvalidConfig, v, err)
		}
		cfg.MaxMessageBytes = n
	}
	if v := strings.TrimSpace(getenv("VNC_RELAY_SSL_VERIFY")); v != "" {
		b, err := parseBoolFlex(v)
		if err != nil {
			return cfg, fmt.Errorf("%w: VNC_RELAY_SSL_VERIFY=%q: %w", ErrInvalidConfig, v, err)
		}
		cfg.SSLVerify = b
	}
	if v := strings.TrimSpace(getenv("VNC_RELAY_CA_BUNDLE")); v != "" {
		cfg.CABundle = v
	}
	if v := strings.TrimSpace(getenv("VNC_RELAY_ALLOW_PRIVATE_UPSTREAM")); v != "" {
		b, err := parseBoolFlex(v)
		if err != nil {
			return cfg, fmt.Errorf("%w: VNC_RELAY_ALLOW_PRIVATE_UPSTREAM=%q: %w", ErrInvalidConfig, v, err)
		}
		cfg.AllowPrivateUpstream = b
	}
	if v := strings.TrimSpace(getenv("VNC_RELAY_ALLOW_INSECURE_WS")); v != "" {
		b, err := parseBoolFlex(v)
		if err != nil {
			return cfg, fmt.Errorf("%w: VNC_RELAY_ALLOW_INSECURE_WS=%q: %w", ErrInvalidConfig, v, err)
		}
		cfg.AllowInsecureWS = b
	}
	if v := strings.TrimSpace(getenv("VNC_RELAY_DEFAULT_ORIGIN")); v != "" {
		cfg.DefaultOrigin = v
	}
	if v := strings.TrimSpace(getenv("VNC_RELAY_LOG_LEVEL")); v != "" {
		cfg.LogLevel = v
	}

	fs := flag.NewFlagSet("vnc-relay", flag.ContinueOnError)
	fs.SetOutput(io.Discard)
	fs.StringVar(&cfg.Host, "host", cfg.Host, "Listen host (VNC_RELAY_HOST)")
	fs.IntVar(&cfg.Port, "port", cfg.Port, "Listen port (VNC_RELAY_PORT)")
	fs.StringVar(&cfg.Path, "path", cfg.Path, "WebSocket endpoint path (VNC_RELAY_PATH)")
	fs.StringVar(&cfg.MetricsAddr, "metrics-addr", cfg.MetricsAddr, "Metrics/health listen address, empty to disable (VNC_RELAY_METRICS_ADDR)")
	fs.StringVar(&cfg.InternalAPIBase, "internal-api-base", cfg.InternalAPIBase, "Laravel internal API base URL (VNC_RELAY_INTERNAL_API_BASE)")
	fs.StringVar(&cfg.InternalAPIHost, "internal-api-host", cfg.InternalAPIHost, "Optional Host header override for internal API requests (VNC_RELAY_INTERNAL_API_HOST)")
	fs.StringVar(&cfg.InternalSecret, "internal-secret", cfg.InternalSecret, "Shared HMAC secret for internal API (VNC_RELAY_INTERNAL_SECRET, fallback INTERNAL_SUBSYSTEM_SECRET)")
	fs.IntVar(&cfg.MaxConnections, "max-connections", cfg.MaxConnections, "Maximum concurrent relay connections (VNC_RELAY_MAX_CONNECTIONS)")
	fs.IntVar(&cfg.MaxConnectionsPerIP, "max-connections-per-ip", cfg.MaxConnectionsPerIP, "Maximum active relay connections per client IP (VNC_RELAY_MAX_CONNECTIONS_PER_IP)")
	fs.IntVar(&cfg.MaxConnectionsPerService, "max-connections-per-service", cfg.MaxConnectionsPerService, "Maximum active relay connections per service_id (VNC_RELAY_MAX_CONNECTIONS_PER_SERVICE)")
	fs.StringVar(&cfg.TrustedProxies, "trusted-proxies", cfg.TrustedProxies, "Comma-separated trusted proxy IPs/CIDRs for X-Forwarded-For parsing, empty to disable (VNC_RELAY_TRUSTED_PROXIES)")
	fs.DurationVar(&cfg.HandshakeTimeout, "handshake-timeout", cfg.HandshakeTimeout, "Handshake timeout (VNC_RELAY_HANDSHAKE_TIMEOUT)")
	fs.DurationVar(&cfg.IdleTimeout, "idle-timeout", cfg.IdleTimeout, "Bidirectional idle timeout (VNC_RELAY_IDLE_TIMEOUT)")
	fs.DurationVar(&cfg.FirstFrameTimeout, "first-frame-timeout", cfg.FirstFrameTimeout, "Upstream first-frame timeout (VNC_RELAY_FIRST_FRAME_TIMEOUT)")
	fs.Int64Var(&cfg.MaxMessageBytes, "max-message-bytes", cfg.MaxMessageBytes, "Maximum WebSocket message size in bytes (VNC_RELAY_MAX_MESSAGE_BYTES)")
	fs.BoolVar(&cfg.SSLVerify, "ssl-verify", cfg.SSLVerify, "Verify upstream TLS certificates (VNC_RELAY_SSL_VERIFY)")
	fs.StringVar(&cfg.CABundle, "ca-bundle", cfg.CABundle, "Optional PEM CA bundle path for upstream TLS (VNC_RELAY_CA_BUNDLE)")
	fs.BoolVar(&cfg.AllowPrivateUpstream, "allow-private-upstream", cfg.AllowPrivateUpstream, "Allow dialing private/reserved upstream IPs (dev only) (VNC_RELAY_ALLOW_PRIVATE_UPSTREAM)")
	fs.BoolVar(&cfg.AllowInsecureWS, "allow-insecure-ws", cfg.AllowInsecureWS, "Allow plaintext ws:// upstream VNC targets (VNC_RELAY_ALLOW_INSECURE_WS)")
	fs.StringVar(&cfg.DefaultOrigin, "default-origin", cfg.DefaultOrigin, "Fallback Origin header / allowed origin (VNC_RELAY_DEFAULT_ORIGIN)")
	fs.StringVar(&cfg.LogLevel, "log-level", cfg.LogLevel, "Structured log level: debug|info|warn|error (VNC_RELAY_LOG_LEVEL)")

	if err := fs.Parse(args); err != nil {
		return cfg, err
	}

	if err := cfg.Validate(); err != nil {
		return cfg, err
	}
	return cfg, nil
}

// Validate enforces fail-closed invariants before starting the server.
func (c *Config) Validate() error {
	c.Host = strings.TrimSpace(c.Host)
	c.Path = strings.TrimSpace(c.Path)
	c.InternalAPIBase = strings.TrimRight(strings.TrimSpace(c.InternalAPIBase), "/")
	c.InternalAPIHost = strings.TrimSpace(c.InternalAPIHost)
	c.MetricsAddr = strings.TrimSpace(c.MetricsAddr)
	if strings.EqualFold(c.MetricsAddr, "disabled") || strings.EqualFold(c.MetricsAddr, "off") {
		c.MetricsAddr = ""
	}
	c.CABundle = strings.TrimSpace(c.CABundle)
	c.DefaultOrigin = strings.TrimSpace(c.DefaultOrigin)
	c.TrustedProxies = strings.TrimSpace(c.TrustedProxies)
	if strings.EqualFold(c.TrustedProxies, "none") || strings.EqualFold(c.TrustedProxies, "off") || strings.EqualFold(c.TrustedProxies, "disabled") {
		c.TrustedProxies = ""
	}

	if strings.TrimSpace(c.InternalSecret) == "" {
		return ErrEmptyInternalSecret
	}
	if c.Host == "" {
		return fmt.Errorf("%w: host must not be empty", ErrInvalidConfig)
	}
	if c.Port <= 0 || c.Port > 65535 {
		return fmt.Errorf("%w: port %d out of range [1, 65535]", ErrInvalidConfig, c.Port)
	}
	if c.Path == "" {
		c.Path = DefaultPath
	}
	if !strings.HasPrefix(c.Path, "/") {
		c.Path = "/" + c.Path
	}
	if err := validateInternalAPIBase(c.InternalAPIBase); err != nil {
		return fmt.Errorf("%w: internal API base URL %q: %w", ErrInvalidConfig, c.InternalAPIBase, err)
	}
	if c.InternalAPIHost != "" && hasInvalidHostHeader(c.InternalAPIHost) {
		return fmt.Errorf("%w: internal API host header %q must not contain whitespace or control characters", ErrInvalidConfig, c.InternalAPIHost)
	}
	if c.MaxConnections <= 0 {
		return fmt.Errorf("%w: max-connections must be positive", ErrInvalidConfig)
	}
	if c.MaxConnectionsPerIP <= 0 {
		return fmt.Errorf("%w: max-connections-per-ip must be positive", ErrInvalidConfig)
	}
	if c.MaxConnectionsPerService <= 0 {
		return fmt.Errorf("%w: max-connections-per-service must be positive", ErrInvalidConfig)
	}
	if _, err := parseTrustedProxies(c.TrustedProxies); err != nil {
		return fmt.Errorf("%w: trusted-proxies %q: %w", ErrInvalidConfig, c.TrustedProxies, err)
	}
	if c.HandshakeTimeout <= 0 {
		return fmt.Errorf("%w: handshake-timeout must be positive", ErrInvalidConfig)
	}
	if c.IdleTimeout <= 0 {
		return fmt.Errorf("%w: idle-timeout must be positive", ErrInvalidConfig)
	}
	if c.FirstFrameTimeout <= 0 {
		return fmt.Errorf("%w: first-frame-timeout must be positive", ErrInvalidConfig)
	}
	if c.MaxMessageBytes <= 0 {
		return fmt.Errorf("%w: max-message-bytes must be positive", ErrInvalidConfig)
	}
	if c.ShutdownTimeout <= 0 {
		c.ShutdownTimeout = DefaultShutdownTimeout
	}
	return nil
}

// parseDurationFlex accepts standard Go duration strings ("15s", "5m") as well
// as bare integer seconds ("15", "300") common in .env files.
func parseDurationFlex(raw string) (time.Duration, error) {
	if secs, err := strconv.Atoi(raw); err == nil {
		return time.Duration(secs) * time.Second, nil
	}
	return time.ParseDuration(raw)
}

func parseBoolFlex(raw string) (bool, error) {
	switch strings.ToLower(strings.TrimSpace(raw)) {
	case "1", "true", "yes", "on":
		return true, nil
	case "0", "false", "no", "off":
		return false, nil
	default:
		return false, fmt.Errorf("invalid boolean value %q", raw)
	}
}

func validateInternalAPIBase(raw string) error {
	parsedBase, err := url.Parse(raw)
	if err != nil || parsedBase.Host == "" || parsedBase.Hostname() == "" {
		return errors.New("must be a valid http:// or https:// base URL")
	}
	if parsedBase.User != nil {
		return errors.New("must not contain embedded userinfo")
	}
	if (parsedBase.Path != "" && parsedBase.Path != "/") || parsedBase.RawQuery != "" || parsedBase.ForceQuery || parsedBase.Fragment != "" {
		return errors.New("must not contain path, query, or fragment")
	}
	switch strings.ToLower(parsedBase.Scheme) {
	case "https":
		return nil
	case "http":
		if !isLoopbackHost(parsedBase.Hostname()) {
			return errors.New("http:// is only allowed for loopback hosts (127.0.0.1, ::1, localhost); use https:// otherwise")
		}
		return nil
	default:
		return errors.New("scheme must be http or https")
	}
}

func isLoopbackHost(host string) bool {
	normalized := strings.ToLower(strings.TrimSuffix(strings.TrimSpace(host), "."))
	switch normalized {
	case "127.0.0.1", "::1", "localhost":
		return true
	default:
		return false
	}
}

func hasInvalidHostHeader(host string) bool {
	for i := 0; i < len(host); i++ {
		b := host[i]
		if b <= 0x20 || b == 0x7f {
			return true
		}
	}
	return false
}

func parseTrustedProxies(raw string) ([]netip.Prefix, error) {
	trimmed := strings.TrimSpace(raw)
	if trimmed == "" || strings.EqualFold(trimmed, "none") || strings.EqualFold(trimmed, "off") || strings.EqualFold(trimmed, "disabled") {
		return nil, nil
	}
	parts := strings.Split(trimmed, ",")
	out := make([]netip.Prefix, 0, len(parts))
	for _, part := range parts {
		item := strings.TrimSpace(part)
		if item == "" {
			continue
		}
		if strings.Contains(item, "/") {
			pfx, err := netip.ParsePrefix(item)
			if err != nil {
				return nil, fmt.Errorf("invalid CIDR %q: %w", item, err)
			}
			out = append(out, pfx.Masked())
			continue
		}
		addr, err := netip.ParseAddr(strings.Trim(item, "[]"))
		if err != nil {
			return nil, fmt.Errorf("invalid IP %q: %w", item, err)
		}
		addr = addr.Unmap()
		out = append(out, netip.PrefixFrom(addr, addr.BitLen()))
	}
	return out, nil
}

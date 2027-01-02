package egressgateway

import (
	"errors"
	"flag"
	"fmt"
	"io"
	"net"
	"strconv"
	"strings"
	"time"

	"github.com/caokai674/TuraIDC/go-subsystems/pkg/internalauth"
)

const (
	DefaultHost             = "127.0.0.1"
	DefaultPort             = 8110
	DefaultMetricsAddr      = "127.0.0.1:8111"
	DefaultMaxConcurrency   = 64
	DefaultMaxBodyBytes     = int64(4194304) // 4 MiB
	DefaultAllowPrivate     = false
	DefaultAllowHTTP        = false
	DefaultAllowNonLoopback = false
	DefaultSSLVerify        = true
	DefaultTimeout          = 15 * time.Second
	DefaultMaxTimeout       = 60 * time.Second
	MinNonceTTL             = 2*internalauth.DefaultMaxSkew + 10*time.Second
	DefaultNonceTTL         = 3 * time.Minute
	DefaultShutdownTime     = 10 * time.Second
	DefaultLogLevel         = "info"
	MaxBatchSize            = 100
)

var (
	ErrEmptyInternalSecret = errors.New("egressgateway: EGRESS_GATEWAY_INTERNAL_SECRET or INTERNAL_SUBSYSTEM_SECRET is required and must not be empty")
	ErrInvalidConfig       = errors.New("egressgateway: invalid configuration")
)

// Config holds runtime settings for the egress-gateway subcommand.
type Config struct {
	Host             string
	Port             int
	MetricsAddr      string
	InternalSecret   string
	MaxConcurrency   int
	MaxBodyBytes     int64
	AllowPrivate     bool
	AllowHTTP        bool
	AllowNonLoopback bool
	SSLVerify        bool
	CABundle         string
	DefaultTimeout   time.Duration
	MaxTimeout       time.Duration
	NonceTTL         time.Duration
	ShutdownTimeout  time.Duration
	LogLevel         string
}

// DefaultConfig returns a Config populated with strict production defaults.
func DefaultConfig() Config {
	return Config{
		Host:             DefaultHost,
		Port:             DefaultPort,
		MetricsAddr:      DefaultMetricsAddr,
		MaxConcurrency:   DefaultMaxConcurrency,
		MaxBodyBytes:     DefaultMaxBodyBytes,
		AllowPrivate:     DefaultAllowPrivate,
		AllowHTTP:        DefaultAllowHTTP,
		AllowNonLoopback: DefaultAllowNonLoopback,
		SSLVerify:        DefaultSSLVerify,
		DefaultTimeout:   DefaultTimeout,
		MaxTimeout:       DefaultMaxTimeout,
		NonceTTL:         DefaultNonceTTL,
		ShutdownTimeout:  DefaultShutdownTime,
		LogLevel:         DefaultLogLevel,
	}
}

// LoadConfig parses configuration from environment variables (via lookupEnv)
// and overrides them with CLI flags from args, then validates fail-closed invariants.
func LoadConfig(args []string, lookupEnv func(string) (string, bool)) (Config, error) {
	if lookupEnv == nil {
		lookupEnv = func(string) (string, bool) { return "", false }
	}
	getenv := func(key string) string {
		v, _ := lookupEnv(key)
		return v
	}

	cfg := DefaultConfig()

	if v := strings.TrimSpace(getenv("EGRESS_GATEWAY_HOST")); v != "" {
		cfg.Host = v
	}
	if v := strings.TrimSpace(getenv("EGRESS_GATEWAY_PORT")); v != "" {
		p, err := strconv.Atoi(v)
		if err != nil {
			return cfg, fmt.Errorf("%w: EGRESS_GATEWAY_PORT=%q: %w", ErrInvalidConfig, v, err)
		}
		cfg.Port = p
	}
	if v, ok := lookupEnv("EGRESS_GATEWAY_METRICS_ADDR"); ok {
		cfg.MetricsAddr = strings.TrimSpace(v)
	}
	if v := strings.TrimSpace(getenv("EGRESS_GATEWAY_INTERNAL_SECRET")); v != "" {
		cfg.InternalSecret = v
	} else if v := strings.TrimSpace(getenv("INTERNAL_SUBSYSTEM_SECRET")); v != "" {
		cfg.InternalSecret = v
	}
	if v := strings.TrimSpace(getenv("EGRESS_GATEWAY_MAX_CONCURRENCY")); v != "" {
		n, err := strconv.Atoi(v)
		if err != nil {
			return cfg, fmt.Errorf("%w: EGRESS_GATEWAY_MAX_CONCURRENCY=%q: %w", ErrInvalidConfig, v, err)
		}
		cfg.MaxConcurrency = n
	}
	if v := strings.TrimSpace(getenv("EGRESS_GATEWAY_MAX_BODY_BYTES")); v != "" {
		n, err := strconv.ParseInt(v, 10, 64)
		if err != nil {
			return cfg, fmt.Errorf("%w: EGRESS_GATEWAY_MAX_BODY_BYTES=%q: %w", ErrInvalidConfig, v, err)
		}
		cfg.MaxBodyBytes = n
	}
	if v := strings.TrimSpace(getenv("EGRESS_GATEWAY_ALLOW_PRIVATE")); v != "" {
		b, err := parseBoolFlex(v)
		if err != nil {
			return cfg, fmt.Errorf("%w: EGRESS_GATEWAY_ALLOW_PRIVATE=%q: %w", ErrInvalidConfig, v, err)
		}
		cfg.AllowPrivate = b
	}
	if v := strings.TrimSpace(getenv("EGRESS_GATEWAY_ALLOW_HTTP")); v != "" {
		b, err := parseBoolFlex(v)
		if err != nil {
			return cfg, fmt.Errorf("%w: EGRESS_GATEWAY_ALLOW_HTTP=%q: %w", ErrInvalidConfig, v, err)
		}
		cfg.AllowHTTP = b
	}
	if v := strings.TrimSpace(getenv("EGRESS_GATEWAY_ALLOW_NON_LOOPBACK")); v != "" {
		b, err := parseBoolFlex(v)
		if err != nil {
			return cfg, fmt.Errorf("%w: EGRESS_GATEWAY_ALLOW_NON_LOOPBACK=%q: %w", ErrInvalidConfig, v, err)
		}
		cfg.AllowNonLoopback = b
	}
	if v := strings.TrimSpace(getenv("EGRESS_GATEWAY_SSL_VERIFY")); v != "" {
		b, err := parseBoolFlex(v)
		if err != nil {
			return cfg, fmt.Errorf("%w: EGRESS_GATEWAY_SSL_VERIFY=%q: %w", ErrInvalidConfig, v, err)
		}
		cfg.SSLVerify = b
	}
	if v := strings.TrimSpace(getenv("EGRESS_GATEWAY_CA_BUNDLE")); v != "" {
		cfg.CABundle = v
	}
	if v := strings.TrimSpace(getenv("EGRESS_GATEWAY_DEFAULT_TIMEOUT")); v != "" {
		d, err := parseDurationFlex(v)
		if err != nil {
			return cfg, fmt.Errorf("%w: EGRESS_GATEWAY_DEFAULT_TIMEOUT=%q: %w", ErrInvalidConfig, v, err)
		}
		cfg.DefaultTimeout = d
	} else if v := strings.TrimSpace(getenv("EGRESS_GATEWAY_TIMEOUT")); v != "" {
		d, err := parseDurationFlex(v)
		if err != nil {
			return cfg, fmt.Errorf("%w: EGRESS_GATEWAY_TIMEOUT=%q: %w", ErrInvalidConfig, v, err)
		}
		cfg.DefaultTimeout = d
	}
	if v := strings.TrimSpace(getenv("EGRESS_GATEWAY_MAX_TIMEOUT")); v != "" {
		d, err := parseDurationFlex(v)
		if err != nil {
			return cfg, fmt.Errorf("%w: EGRESS_GATEWAY_MAX_TIMEOUT=%q: %w", ErrInvalidConfig, v, err)
		}
		cfg.MaxTimeout = d
	}
	if v := strings.TrimSpace(getenv("EGRESS_GATEWAY_NONCE_TTL")); v != "" {
		d, err := parseDurationFlex(v)
		if err != nil {
			return cfg, fmt.Errorf("%w: EGRESS_GATEWAY_NONCE_TTL=%q: %w", ErrInvalidConfig, v, err)
		}
		cfg.NonceTTL = d
	}
	if v := strings.TrimSpace(getenv("EGRESS_GATEWAY_LOG_LEVEL")); v != "" {
		cfg.LogLevel = v
	}

	fs := flag.NewFlagSet("egress-gateway", flag.ContinueOnError)
	fs.SetOutput(io.Discard)
	fs.StringVar(&cfg.Host, "host", cfg.Host, "Listen host (EGRESS_GATEWAY_HOST)")
	fs.IntVar(&cfg.Port, "port", cfg.Port, "Listen port (EGRESS_GATEWAY_PORT)")
	fs.StringVar(&cfg.MetricsAddr, "metrics-addr", cfg.MetricsAddr, "Metrics/health listen address, empty to disable (EGRESS_GATEWAY_METRICS_ADDR)")
	fs.StringVar(&cfg.InternalSecret, "internal-secret", cfg.InternalSecret, "Shared HMAC secret (EGRESS_GATEWAY_INTERNAL_SECRET, fallback INTERNAL_SUBSYSTEM_SECRET)")
	fs.IntVar(&cfg.MaxConcurrency, "max-concurrency", cfg.MaxConcurrency, "Maximum concurrent outbound requests (EGRESS_GATEWAY_MAX_CONCURRENCY)")
	fs.Int64Var(&cfg.MaxBodyBytes, "max-body-bytes", cfg.MaxBodyBytes, "Maximum outbound response body bytes (EGRESS_GATEWAY_MAX_BODY_BYTES)")
	fs.BoolVar(&cfg.AllowPrivate, "allow-private", cfg.AllowPrivate, "Allow dialing private/reserved IPs (dev only) (EGRESS_GATEWAY_ALLOW_PRIVATE)")
	fs.BoolVar(&cfg.AllowHTTP, "allow-http", cfg.AllowHTTP, "Allow plain http:// targets in addition to https:// (dev only) (EGRESS_GATEWAY_ALLOW_HTTP)")
	fs.BoolVar(&cfg.AllowNonLoopback, "allow-non-loopback", cfg.AllowNonLoopback, "Allow binding/accepting non-loopback addresses for controlled deployments (EGRESS_GATEWAY_ALLOW_NON_LOOPBACK)")
	fs.BoolVar(&cfg.SSLVerify, "ssl-verify", cfg.SSLVerify, "Verify outbound TLS certificates (EGRESS_GATEWAY_SSL_VERIFY)")
	fs.StringVar(&cfg.CABundle, "ca-bundle", cfg.CABundle, "Optional PEM CA bundle path for outbound TLS (EGRESS_GATEWAY_CA_BUNDLE)")
	fs.DurationVar(&cfg.DefaultTimeout, "default-timeout", cfg.DefaultTimeout, "Default per-request timeout (EGRESS_GATEWAY_DEFAULT_TIMEOUT)")
	fs.DurationVar(&cfg.MaxTimeout, "max-timeout", cfg.MaxTimeout, "Maximum allowed per-request timeout (EGRESS_GATEWAY_MAX_TIMEOUT)")
	fs.DurationVar(&cfg.NonceTTL, "nonce-ttl", cfg.NonceTTL, "Nonce replay protection TTL (EGRESS_GATEWAY_NONCE_TTL)")
	fs.StringVar(&cfg.LogLevel, "log-level", cfg.LogLevel, "Structured log level: debug|info|warn|error (EGRESS_GATEWAY_LOG_LEVEL)")

	if err := fs.Parse(args); err != nil {
		return cfg, err
	}
	if err := cfg.Validate(); err != nil {
		return cfg, err
	}
	return cfg, nil
}

// Validate enforces fail-closed invariants before starting the gateway.
func (c *Config) Validate() error {
	c.Host = strings.TrimSpace(c.Host)
	c.MetricsAddr = strings.TrimSpace(c.MetricsAddr)
	if strings.EqualFold(c.MetricsAddr, "disabled") || strings.EqualFold(c.MetricsAddr, "off") {
		c.MetricsAddr = ""
	}
	c.CABundle = strings.TrimSpace(c.CABundle)

	if strings.TrimSpace(c.InternalSecret) == "" {
		return ErrEmptyInternalSecret
	}
	if c.Host == "" {
		return fmt.Errorf("%w: host must not be empty", ErrInvalidConfig)
	}
	if !c.AllowNonLoopback && !isLoopbackBindHost(c.Host) {
		return fmt.Errorf("%w: host %q must be a loopback address unless EGRESS_GATEWAY_ALLOW_NON_LOOPBACK is enabled", ErrInvalidConfig, c.Host)
	}
	if c.Port <= 0 || c.Port > 65535 {
		return fmt.Errorf("%w: port %d out of range [1, 65535]", ErrInvalidConfig, c.Port)
	}
	if c.MaxConcurrency <= 0 {
		return fmt.Errorf("%w: max-concurrency must be positive", ErrInvalidConfig)
	}
	if c.MaxBodyBytes <= 0 {
		return fmt.Errorf("%w: max-body-bytes must be positive", ErrInvalidConfig)
	}
	if c.DefaultTimeout <= 0 {
		return fmt.Errorf("%w: default-timeout must be positive", ErrInvalidConfig)
	}
	if c.MaxTimeout <= 0 {
		return fmt.Errorf("%w: max-timeout must be positive", ErrInvalidConfig)
	}
	if c.DefaultTimeout > c.MaxTimeout {
		return fmt.Errorf("%w: default-timeout (%s) cannot exceed max-timeout (%s)", ErrInvalidConfig, c.DefaultTimeout, c.MaxTimeout)
	}
	if c.NonceTTL < MinNonceTTL {
		return fmt.Errorf("%w: nonce-ttl (%s) must be at least %s", ErrInvalidConfig, c.NonceTTL, MinNonceTTL)
	}
	if c.ShutdownTimeout <= 0 {
		c.ShutdownTimeout = DefaultShutdownTime
	}
	return nil
}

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

func isLoopbackBindHost(host string) bool {
	trimmed := strings.TrimSpace(host)
	trimmed = strings.Trim(trimmed, "[]")
	normalized := strings.ToLower(strings.TrimSuffix(trimmed, "."))
	if normalized == "localhost" {
		return true
	}
	ip := net.ParseIP(trimmed)
	return ip != nil && ip.IsLoopback()
}

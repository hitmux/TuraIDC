package opsagent

import (
	"errors"
	"flag"
	"fmt"
	"io"
	"net/url"
	"strconv"
	"strings"
	"time"
)

const (
	DefaultHealthURL          = "http://127.0.0.1:8000/api/health"
	DefaultReadyURL           = "http://127.0.0.1:8000/api/ready"
	DefaultProbeInterval      = 15 * time.Second
	DefaultProbeTimeout       = 5 * time.Second
	DefaultAlertThreshold     = 3
	DefaultMetricsAddr        = "127.0.0.1:8120"
	DefaultLogArchiveInterval = 1 * time.Hour
	DefaultLogRetentionDays   = 7
	DefaultLogMaxBytes        = int64(104857600) // 100 MiB
	DefaultFlushIPBanInterval = 5 * time.Minute
	DefaultFlushIPBanTimeout  = 30 * time.Second
	DefaultShutdownTimeout    = 10 * time.Second
	DefaultLogLevel           = "info"
)

var ErrInvalidConfig = errors.New("opsagent: invalid configuration")

// Config holds runtime settings for the ops-agent daemon subcommand.
type Config struct {
	HealthURL          string
	ReadyURL           string
	ProbeInterval      time.Duration
	ProbeTimeout       time.Duration
	AlertThreshold     int
	MetricsAddr        string
	InternalAPIHost    string
	InternalSecret     string
	FlushIPBanURL      string
	FlushIPBanInterval time.Duration
	FlushIPBanTimeout  time.Duration
	LogArchiveDir      string
	LogArchiveInterval time.Duration
	LogRetentionDays   int
	LogMaxBytes        int64
	LogArchiveDryRun   bool
	ShutdownTimeout    time.Duration
	LogLevel           string
}

// DefaultConfig returns safe production defaults for ops-agent.
func DefaultConfig() Config {
	return Config{
		HealthURL:          DefaultHealthURL,
		ReadyURL:           DefaultReadyURL,
		ProbeInterval:      DefaultProbeInterval,
		ProbeTimeout:       DefaultProbeTimeout,
		AlertThreshold:     DefaultAlertThreshold,
		MetricsAddr:        DefaultMetricsAddr,
		FlushIPBanInterval: DefaultFlushIPBanInterval,
		FlushIPBanTimeout:  DefaultFlushIPBanTimeout,
		LogArchiveInterval: DefaultLogArchiveInterval,
		LogRetentionDays:   DefaultLogRetentionDays,
		LogMaxBytes:        DefaultLogMaxBytes,
		ShutdownTimeout:    DefaultShutdownTimeout,
		LogLevel:           DefaultLogLevel,
	}
}

// LoadConfig parses configuration from environment variables (via lookupEnv)
// and CLI flags, then validates the resulting Config.
func LoadConfig(args []string, lookupEnv func(string) (string, bool)) (Config, error) {
	if lookupEnv == nil {
		lookupEnv = func(string) (string, bool) { return "", false }
	}
	getenv := func(key string) string {
		v, _ := lookupEnv(key)
		return v
	}

	cfg := DefaultConfig()

	if v, ok := lookupEnv("OPS_AGENT_HEALTH_URL"); ok {
		cfg.HealthURL = strings.TrimSpace(v)
	}
	if v, ok := lookupEnv("OPS_AGENT_READY_URL"); ok {
		cfg.ReadyURL = strings.TrimSpace(v)
	}
	if v := strings.TrimSpace(getenv("OPS_AGENT_PROBE_INTERVAL")); v != "" {
		d, err := parseDurationFlex(v)
		if err != nil {
			return cfg, fmt.Errorf("%w: OPS_AGENT_PROBE_INTERVAL=%q: %v", ErrInvalidConfig, v, err)
		}
		cfg.ProbeInterval = d
	}
	if v := strings.TrimSpace(getenv("OPS_AGENT_PROBE_TIMEOUT")); v != "" {
		d, err := parseDurationFlex(v)
		if err != nil {
			return cfg, fmt.Errorf("%w: OPS_AGENT_PROBE_TIMEOUT=%q: %v", ErrInvalidConfig, v, err)
		}
		cfg.ProbeTimeout = d
	}
	if v := strings.TrimSpace(getenv("OPS_AGENT_ALERT_THRESHOLD")); v != "" {
		n, err := strconv.Atoi(v)
		if err != nil {
			return cfg, fmt.Errorf("%w: OPS_AGENT_ALERT_THRESHOLD=%q: %v", ErrInvalidConfig, v, err)
		}
		cfg.AlertThreshold = n
	}
	if v, ok := lookupEnv("OPS_AGENT_METRICS_ADDR"); ok {
		cfg.MetricsAddr = strings.TrimSpace(v)
	}
	if v := strings.TrimSpace(getenv("OPS_AGENT_INTERNAL_API_HOST")); v != "" {
		cfg.InternalAPIHost = v
	}
	if v := strings.TrimSpace(getenv("OPS_AGENT_INTERNAL_SECRET")); v != "" {
		cfg.InternalSecret = v
	} else if v := strings.TrimSpace(getenv("INTERNAL_SUBSYSTEM_SECRET")); v != "" {
		cfg.InternalSecret = v
	}
	if v, ok := lookupEnv("OPS_AGENT_FLUSH_IP_BAN_URL"); ok {
		cfg.FlushIPBanURL = strings.TrimSpace(v)
	}
	if v := strings.TrimSpace(getenv("OPS_AGENT_FLUSH_IP_BAN_INTERVAL")); v != "" {
		d, err := parseDurationFlex(v)
		if err != nil {
			return cfg, fmt.Errorf("%w: OPS_AGENT_FLUSH_IP_BAN_INTERVAL=%q: %v", ErrInvalidConfig, v, err)
		}
		cfg.FlushIPBanInterval = d
	}
	if v := strings.TrimSpace(getenv("OPS_AGENT_FLUSH_IP_BAN_TIMEOUT")); v != "" {
		d, err := parseDurationFlex(v)
		if err != nil {
			return cfg, fmt.Errorf("%w: OPS_AGENT_FLUSH_IP_BAN_TIMEOUT=%q: %v", ErrInvalidConfig, v, err)
		}
		cfg.FlushIPBanTimeout = d
	}
	if v := strings.TrimSpace(getenv("OPS_AGENT_LOG_ARCHIVE_DIR")); v != "" {
		cfg.LogArchiveDir = v
	}
	if v := strings.TrimSpace(getenv("OPS_AGENT_LOG_ARCHIVE_INTERVAL")); v != "" {
		d, err := parseDurationFlex(v)
		if err != nil {
			return cfg, fmt.Errorf("%w: OPS_AGENT_LOG_ARCHIVE_INTERVAL=%q: %v", ErrInvalidConfig, v, err)
		}
		cfg.LogArchiveInterval = d
	}
	if v := strings.TrimSpace(getenv("OPS_AGENT_LOG_RETENTION_DAYS")); v != "" {
		n, err := strconv.Atoi(v)
		if err != nil {
			return cfg, fmt.Errorf("%w: OPS_AGENT_LOG_RETENTION_DAYS=%q: %v", ErrInvalidConfig, v, err)
		}
		cfg.LogRetentionDays = n
	}
	if v := strings.TrimSpace(getenv("OPS_AGENT_LOG_MAX_BYTES")); v != "" {
		n, err := strconv.ParseInt(v, 10, 64)
		if err != nil {
			return cfg, fmt.Errorf("%w: OPS_AGENT_LOG_MAX_BYTES=%q: %v", ErrInvalidConfig, v, err)
		}
		cfg.LogMaxBytes = n
	}
	if v := strings.TrimSpace(getenv("OPS_AGENT_LOG_ARCHIVE_DRY_RUN")); v != "" {
		b, err := parseBoolFlex(v)
		if err != nil {
			return cfg, fmt.Errorf("%w: OPS_AGENT_LOG_ARCHIVE_DRY_RUN=%q: %v", ErrInvalidConfig, v, err)
		}
		cfg.LogArchiveDryRun = b
	}
	if v := strings.TrimSpace(getenv("OPS_AGENT_LOG_LEVEL")); v != "" {
		cfg.LogLevel = v
	}

	fs := flag.NewFlagSet("ops-agent", flag.ContinueOnError)
	fs.SetOutput(io.Discard)
	fs.StringVar(&cfg.HealthURL, "health-url", cfg.HealthURL, "Target health probe URL (OPS_AGENT_HEALTH_URL)")
	fs.StringVar(&cfg.ReadyURL, "ready-url", cfg.ReadyURL, "Target readiness probe URL (OPS_AGENT_READY_URL)")
	fs.DurationVar(&cfg.ProbeInterval, "probe-interval", cfg.ProbeInterval, "Health/ready probe interval (OPS_AGENT_PROBE_INTERVAL)")
	fs.DurationVar(&cfg.ProbeTimeout, "probe-timeout", cfg.ProbeTimeout, "Per-probe HTTP timeout (OPS_AGENT_PROBE_TIMEOUT)")
	fs.IntVar(&cfg.AlertThreshold, "alert-threshold", cfg.AlertThreshold, "Consecutive probe failures before emitting alert log (OPS_AGENT_ALERT_THRESHOLD)")
	fs.StringVar(&cfg.MetricsAddr, "metrics-addr", cfg.MetricsAddr, "Metrics/health listen address, empty to disable (OPS_AGENT_METRICS_ADDR)")
	fs.StringVar(&cfg.InternalAPIHost, "internal-api-host", cfg.InternalAPIHost, "Optional Host header override for loopback internal API requests (OPS_AGENT_INTERNAL_API_HOST)")
	fs.StringVar(&cfg.InternalSecret, "internal-secret", cfg.InternalSecret, "Optional HMAC secret for signed internal callbacks (OPS_AGENT_INTERNAL_SECRET or INTERNAL_SUBSYSTEM_SECRET)")
	fs.StringVar(&cfg.FlushIPBanURL, "flush-ip-ban-url", cfg.FlushIPBanURL, "Optional loopback internal Laravel endpoint to flush IP ban hit counts (OPS_AGENT_FLUSH_IP_BAN_URL)")
	fs.DurationVar(&cfg.FlushIPBanInterval, "flush-ip-ban-interval", cfg.FlushIPBanInterval, "Interval between signed IP ban hit flushes (OPS_AGENT_FLUSH_IP_BAN_INTERVAL)")
	fs.DurationVar(&cfg.FlushIPBanTimeout, "flush-ip-ban-timeout", cfg.FlushIPBanTimeout, "HTTP timeout for signed IP ban hit flush requests (OPS_AGENT_FLUSH_IP_BAN_TIMEOUT)")
	fs.StringVar(&cfg.LogArchiveDir, "log-archive-dir", cfg.LogArchiveDir, "Optional local log directory for streaming gzip archiving (OPS_AGENT_LOG_ARCHIVE_DIR)")
	fs.DurationVar(&cfg.LogArchiveInterval, "log-archive-interval", cfg.LogArchiveInterval, "Interval between log archive passes (OPS_AGENT_LOG_ARCHIVE_INTERVAL)")
	fs.IntVar(&cfg.LogRetentionDays, "log-retention-days", cfg.LogRetentionDays, "Archive log files older than N days (OPS_AGENT_LOG_RETENTION_DAYS)")
	fs.Int64Var(&cfg.LogMaxBytes, "log-max-bytes", cfg.LogMaxBytes, "Archive log files larger than N bytes (OPS_AGENT_LOG_MAX_BYTES)")
	fs.BoolVar(&cfg.LogArchiveDryRun, "log-archive-dry-run", cfg.LogArchiveDryRun, "Run log archiver in dry-run mode without modifying files (OPS_AGENT_LOG_ARCHIVE_DRY_RUN)")
	fs.StringVar(&cfg.LogLevel, "log-level", cfg.LogLevel, "Structured log level: debug|info|warn|error (OPS_AGENT_LOG_LEVEL)")

	if err := fs.Parse(args); err != nil {
		return cfg, err
	}
	if err := cfg.Validate(); err != nil {
		return cfg, err
	}
	return cfg, nil
}

// Validate checks configuration sanity before starting ops-agent.
func (c *Config) Validate() error {
	c.HealthURL = strings.TrimSpace(c.HealthURL)
	c.ReadyURL = strings.TrimSpace(c.ReadyURL)
	c.MetricsAddr = strings.TrimSpace(c.MetricsAddr)
	if strings.EqualFold(c.MetricsAddr, "disabled") || strings.EqualFold(c.MetricsAddr, "off") {
		c.MetricsAddr = ""
	}
	c.InternalAPIHost = strings.TrimSpace(c.InternalAPIHost)
	c.InternalSecret = strings.TrimSpace(c.InternalSecret)
	c.FlushIPBanURL = strings.TrimSpace(c.FlushIPBanURL)
	c.LogArchiveDir = strings.TrimSpace(c.LogArchiveDir)

	if c.InternalAPIHost != "" && hasInvalidHostHeader(c.InternalAPIHost) {
		return fmt.Errorf("%w: internal-api-host %q must not contain whitespace or control characters", ErrInvalidConfig, c.InternalAPIHost)
	}

	if c.FlushIPBanURL != "" {
		if err := validateLoopbackHTTPURL(c.FlushIPBanURL); err != nil {
			return fmt.Errorf("%w: flush-ip-ban-url %q: %v", ErrInvalidConfig, c.FlushIPBanURL, err)
		}
		if c.InternalSecret == "" {
			return fmt.Errorf("%w: flush-ip-ban-url requires OPS_AGENT_INTERNAL_SECRET or INTERNAL_SUBSYSTEM_SECRET", ErrInvalidConfig)
		}
		if c.FlushIPBanInterval <= 0 {
			return fmt.Errorf("%w: flush-ip-ban-interval must be positive", ErrInvalidConfig)
		}
	}
	if c.FlushIPBanTimeout <= 0 {
		c.FlushIPBanTimeout = DefaultFlushIPBanTimeout
	}

	if c.HealthURL != "" {
		if err := validateHTTPURL(c.HealthURL); err != nil {
			return fmt.Errorf("%w: health-url %q: %v", ErrInvalidConfig, c.HealthURL, err)
		}
	}
	if c.ReadyURL != "" {
		if err := validateHTTPURL(c.ReadyURL); err != nil {
			return fmt.Errorf("%w: ready-url %q: %v", ErrInvalidConfig, c.ReadyURL, err)
		}
	}
	if c.ProbeInterval <= 0 {
		return fmt.Errorf("%w: probe-interval must be positive", ErrInvalidConfig)
	}
	if c.ProbeTimeout <= 0 {
		return fmt.Errorf("%w: probe-timeout must be positive", ErrInvalidConfig)
	}
	if c.AlertThreshold <= 0 {
		return fmt.Errorf("%w: alert-threshold must be positive", ErrInvalidConfig)
	}
	if c.LogArchiveDir != "" {
		if c.LogArchiveInterval <= 0 {
			return fmt.Errorf("%w: log-archive-interval must be positive", ErrInvalidConfig)
		}
		if c.LogRetentionDays < 0 {
			return fmt.Errorf("%w: log-retention-days must be non-negative", ErrInvalidConfig)
		}
		if c.LogMaxBytes < 0 {
			return fmt.Errorf("%w: log-max-bytes must be non-negative", ErrInvalidConfig)
		}
	}
	if c.ShutdownTimeout <= 0 {
		c.ShutdownTimeout = DefaultShutdownTimeout
	}
	return nil
}

func validateHTTPURL(raw string) error {
	u, err := url.Parse(raw)
	if err != nil || (u.Scheme != "http" && u.Scheme != "https") || u.Host == "" {
		return errors.New("must be a valid http:// or https:// URL")
	}
	return nil
}

func validateLoopbackHTTPURL(raw string) error {
	u, err := url.Parse(raw)
	if err != nil || (u.Scheme != "http" && u.Scheme != "https") || u.Host == "" {
		return errors.New("must be a valid http:// or https:// URL")
	}
	if u.User != nil {
		return errors.New("must not contain embedded userinfo")
	}
	host := strings.ToLower(strings.TrimSuffix(u.Hostname(), "."))
	switch host {
	case "127.0.0.1", "::1", "localhost":
		return nil
	default:
		return fmt.Errorf("host %q must be a local loopback address (127.0.0.1, ::1, or localhost)", u.Hostname())
	}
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

func hasInvalidHostHeader(host string) bool {
	for i := 0; i < len(host); i++ {
		b := host[i]
		if b <= 0x20 || b == 0x7f {
			return true
		}
	}
	return false
}

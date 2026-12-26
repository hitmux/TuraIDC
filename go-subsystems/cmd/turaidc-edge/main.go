package main

import (
	"context"
	"errors"
	"fmt"
	"os"
	"os/signal"
	"runtime"
	"sort"
	"syscall"

	"github.com/caokai674/TuraIDC/go-subsystems/internal/egressgateway"
	"github.com/caokai674/TuraIDC/go-subsystems/internal/opsagent"
	"github.com/caokai674/TuraIDC/go-subsystems/internal/vncrelay"
	"github.com/caokai674/TuraIDC/go-subsystems/pkg/logx"
)

// Build-time metadata injected via -ldflags.
var (
	version   = "0.1.0-dev"
	commit    = "unknown"
	buildTime = "unknown"
)

type subcommand struct {
	Name    string
	Summary string
	Run     func(ctx context.Context, args []string) error
}

// commandRegistry holds all registered turaidc-edge subcommands.
var commandRegistry = map[string]subcommand{
	"vnc-relay": {
		Name:    "vnc-relay",
		Summary: "Start the noVNC WebSocket relay server",
		Run:     runVncRelay,
	},
	"egress-gateway": {
		Name:    "egress-gateway",
		Summary: "Start the HMAC-authenticated SSRF-hardened egress gateway",
		Run:     runEgressGateway,
	},
	"ops-agent": {
		Name:    "ops-agent",
		Summary: "Start the lightweight health probe and log archive daemon",
		Run:     runOpsAgent,
	},
	"version": {
		Name:    "version",
		Summary: "Print turaidc-edge build and Go runtime version",
		Run:     runVersion,
	},
}

func main() {
	if len(os.Args) < 2 {
		printUsage()
		os.Exit(2)
	}

	name := os.Args[1]
	if name == "-h" || name == "--help" || name == "help" {
		printUsage()
		return
	}

	cmd, ok := commandRegistry[name]
	if !ok {
		fmt.Fprintf(os.Stderr, "unknown subcommand %q\n\n", name)
		printUsage()
		os.Exit(2)
	}

	ctx, stop := signal.NotifyContext(context.Background(), syscall.SIGINT, syscall.SIGTERM)
	defer stop()

	if err := cmd.Run(ctx, os.Args[2:]); err != nil && !errors.Is(err, context.Canceled) {
		fmt.Fprintf(os.Stderr, "turaidc-edge %s: %v\n", name, err)
		os.Exit(1)
	}
}

func runVncRelay(ctx context.Context, args []string) error {
	cfg, err := vncrelay.LoadConfig(args, os.LookupEnv)
	if err != nil {
		return err
	}
	logger := logx.NewLogger(os.Stderr, logx.ParseLevel(cfg.LogLevel))
	srv, err := vncrelay.NewServer(cfg, logger)
	if err != nil {
		return err
	}
	return srv.Run(ctx)
}

func runEgressGateway(ctx context.Context, args []string) error {
	cfg, err := egressgateway.LoadConfig(args, os.LookupEnv)
	if err != nil {
		return err
	}
	logger := logx.NewLogger(os.Stderr, logx.ParseLevel(cfg.LogLevel))
	srv, err := egressgateway.NewServer(cfg, logger)
	if err != nil {
		return err
	}
	return srv.Run(ctx)
}

func runOpsAgent(ctx context.Context, args []string) error {
	cfg, err := opsagent.LoadConfig(args, os.LookupEnv)
	if err != nil {
		return err
	}
	logger := logx.NewLogger(os.Stderr, logx.ParseLevel(cfg.LogLevel))
	agent, err := opsagent.NewAgent(cfg, logger)
	if err != nil {
		return err
	}
	return agent.Run(ctx)
}

func runVersion(_ context.Context, _ []string) error {
	fmt.Printf("turaidc-edge version=%s commit=%s built=%s go=%s %s/%s\n",
		version, commit, buildTime, runtime.Version(), runtime.GOOS, runtime.GOARCH)
	return nil
}

func printUsage() {
	fmt.Fprintln(os.Stderr, "Usage: turaidc-edge <subcommand> [flags]")
	fmt.Fprintln(os.Stderr, "\nAvailable subcommands:")
	names := make([]string, 0, len(commandRegistry))
	for name := range commandRegistry {
		names = append(names, name)
	}
	sort.Strings(names)
	for _, name := range names {
		cmd := commandRegistry[name]
		fmt.Fprintf(os.Stderr, "  %-16s %s\n", cmd.Name, cmd.Summary)
	}
}

package opsagent

import (
	"compress/gzip"
	"context"
	"crypto/rand"
	"encoding/hex"
	"errors"
	"fmt"
	"io"
	"io/fs"
	"log/slog"
	"os"
	"path"
	"path/filepath"
	"regexp"
	"strings"
	"time"
)

var (
	dailyLogDatePattern  = regexp.MustCompile(`(?i)-(\d{4}-\d{2}-\d{2})\.log$`)
	rotatedLogFileSuffix = regexp.MustCompile(`(?i)\.log\.\d+$`)
)

const (
	archiveCopyBufSize   = 32 * 1024 // Fixed 32 KiB buffer for streaming gzip (zero memory bloat).
	DefaultLogMinColdAge = 5 * time.Minute
)

var (
	// ErrPathEscape indicates a candidate file or symlink resolves outside the configured archive root.
	ErrPathEscape = errors.New("opsagent: path escapes archive root directory")
	// ErrSymlinkBlocked indicates a symlink was encountered inside the archive root and refused.
	ErrSymlinkBlocked = errors.New("opsagent: symlinks are not allowed inside archive directory")
	// ErrSourceModified indicates the source log was appended or modified while streaming gzip.
	ErrSourceModified = errors.New("opsagent: source file modified during archiving")
)

// ArchiveEntry records one file evaluated or compressed during an archive run.
type ArchiveEntry struct {
	SourcePath      string
	ArchivePath     string
	OriginalBytes   int64
	CompressedBytes int64
	Reason          string
	DryRun          bool
}

// ArchiveReport summarizes a single ArchiveOnce pass.
type ArchiveReport struct {
	ScannedFiles int
	Entries      []ArchiveEntry
	SkippedFiles int
	BlockedPaths int
	Errors       int
}

// LogArchiver performs streaming gzip compression of aged or oversized log files
// while strictly enforcing directory containment via Go 1.24 os.OpenRoot.
type LogArchiver struct {
	rootDir       string
	retentionDays int
	maxBytes      int64
	// MinColdAge requires files eligible via max_bytes to remain unmodified for at
	// least this duration before archiving/unlinking (defaults to DefaultLogMinColdAge).
	// Tests may set MinColdAge = 0 or inject a clock via now.
	MinColdAge time.Duration
	dryRun     bool
	now        func() time.Time
	logger     *slog.Logger
	metrics    *Metrics
	// Optional hook invoked in tests immediately after streaming gzip publishes
	// and before pre-unlink source verification.
	afterStreamHook func(relSrc string)
}

// NewLogArchiver creates a LogArchiver bound to rootDir.
func NewLogArchiver(rootDir string, retentionDays int, maxBytes int64, dryRun bool, logger *slog.Logger, metrics *Metrics, now func() time.Time) (*LogArchiver, error) {
	cleaned := strings.TrimSpace(rootDir)
	if cleaned == "" {
		return nil, fmt.Errorf("%w: archive root directory must not be empty", ErrInvalidConfig)
	}
	if now == nil {
		now = time.Now
	}
	return &LogArchiver{
		rootDir:       cleaned,
		retentionDays: retentionDays,
		maxBytes:      maxBytes,
		MinColdAge:    DefaultLogMinColdAge,
		dryRun:        dryRun,
		now:           now,
		logger:        logger,
		metrics:       metrics,
	}, nil
}

// ResolveRoot validates that rootDir exists, is a directory, and returns its canonical path.
func ResolveRoot(rootDir string) (string, error) {
	if strings.TrimSpace(rootDir) == "" || strings.ContainsRune(rootDir, '\x00') {
		return "", ErrPathEscape
	}
	absRoot, err := filepath.Abs(rootDir)
	if err != nil {
		return "", err
	}
	realRoot, err := filepath.EvalSymlinks(absRoot)
	if err != nil {
		return "", err
	}
	info, err := os.Stat(realRoot)
	if err != nil {
		return "", err
	}
	if !info.IsDir() {
		return "", fmt.Errorf("opsagent: archive root %q is not a directory", realRoot)
	}
	return realRoot, nil
}

// ValidatePathWithinRoot ensures candidate resolves strictly inside realRoot and
// does not traverse parent directories or follow any symlink along its path.
func ValidatePathWithinRoot(rootDir, candidate string) (string, error) {
	realRoot, err := ResolveRoot(rootDir)
	if err != nil {
		return "", err
	}
	root, err := os.OpenRoot(realRoot)
	if err != nil {
		return "", err
	}
	defer func() { _ = root.Close() }()

	rel, err := relPathWithinRoot(realRoot, candidate)
	if err != nil {
		return "", err
	}
	if err := verifyNoSymlinkSegments(root, rel, true); err != nil {
		return "", err
	}

	absCandidate := filepath.Join(realRoot, filepath.FromSlash(rel))
	if _, err := root.Lstat(rel); err != nil {
		if os.IsNotExist(err) {
			return absCandidate, nil
		}
		return "", err
	}
	return absCandidate, nil
}

// relPathWithinRoot normalizes candidate into a clean slash-separated relative path
// guaranteed not to escape realRoot.
func relPathWithinRoot(realRoot, candidate string) (string, error) {
	if strings.ContainsRune(candidate, '\x00') || strings.TrimSpace(candidate) == "" {
		return "", ErrPathEscape
	}

	var absCandidate string
	if filepath.IsAbs(candidate) {
		absCandidate = filepath.Clean(candidate)
	} else {
		absCandidate = filepath.Clean(filepath.Join(realRoot, candidate))
	}

	rel, err := filepath.Rel(realRoot, absCandidate)
	if err != nil {
		return "", fmt.Errorf("%w: %w", ErrPathEscape, err)
	}
	if rel == "." || rel == ".." || strings.HasPrefix(rel, ".."+string(filepath.Separator)) || filepath.IsAbs(rel) {
		return "", fmt.Errorf("%w: %q", ErrPathEscape, candidate)
	}

	relSlash := filepath.ToSlash(rel)
	parts := strings.Split(relSlash, "/")
	for _, part := range parts {
		if part == "" || part == "." || part == ".." {
			return "", fmt.Errorf("%w: %q", ErrPathEscape, candidate)
		}
	}
	return relSlash, nil
}

// verifyNoSymlinkSegments checks every component of rel inside root via root.Lstat
// to reject both escaping and intra-root symlinks.
func verifyNoSymlinkSegments(root *os.Root, rel string, allowMissingLeaf bool) error {
	parts := strings.Split(rel, "/")
	cur := ""
	for i, part := range parts {
		if part == "" || part == "." || part == ".." {
			return fmt.Errorf("%w: %q", ErrPathEscape, rel)
		}
		if cur == "" {
			cur = part
		} else {
			cur = cur + "/" + part
		}
		fi, err := root.Lstat(cur)
		if err != nil {
			if os.IsNotExist(err) && allowMissingLeaf && i == len(parts)-1 {
				return nil
			}
			return err
		}
		if fi.Mode()&os.ModeSymlink != 0 {
			return fmt.Errorf("%w: %w: %q", ErrPathEscape, ErrSymlinkBlocked, cur)
		}
	}
	return nil
}

// ArchiveFile validates candidate against rootDir via os.OpenRoot and compresses
// it using streaming gzip (or reports dry-run details when dryRun is true).
func (a *LogArchiver) ArchiveFile(ctx context.Context, candidate string, reason string) (ArchiveEntry, error) {
	realRoot, err := ResolveRoot(a.rootDir)
	if err != nil {
		return ArchiveEntry{}, err
	}
	root, err := os.OpenRoot(realRoot)
	if err != nil {
		return ArchiveEntry{}, err
	}
	defer func() { _ = root.Close() }()

	relSrc, err := relPathWithinRoot(realRoot, candidate)
	if err != nil {
		return ArchiveEntry{}, err
	}
	return a.archiveRelFile(ctx, root, realRoot, relSrc, reason)
}

func (a *LogArchiver) archiveRelFile(ctx context.Context, root *os.Root, realRoot, relSrc, reason string) (ArchiveEntry, error) {
	if err := verifyNoSymlinkSegments(root, relSrc, false); err != nil {
		return ArchiveEntry{}, err
	}

	lstatInfo, err := root.Lstat(relSrc)
	if err != nil {
		return ArchiveEntry{}, err
	}
	if lstatInfo.Mode()&os.ModeSymlink != 0 {
		return ArchiveEntry{}, fmt.Errorf("%w: %w: %q", ErrPathEscape, ErrSymlinkBlocked, relSrc)
	}
	if !lstatInfo.Mode().IsRegular() {
		return ArchiveEntry{}, fmt.Errorf("opsagent: %q is not a regular file", relSrc)
	}

	relDst, err := a.pickDestRelPath(root, relSrc)
	if err != nil {
		return ArchiveEntry{}, err
	}

	safeSrc := filepath.Join(realRoot, filepath.FromSlash(relSrc))
	dstPath := filepath.Join(realRoot, filepath.FromSlash(relDst))

	entry := ArchiveEntry{
		SourcePath:    safeSrc,
		ArchivePath:   dstPath,
		OriginalBytes: lstatInfo.Size(),
		Reason:        reason,
		DryRun:        a.dryRun,
	}

	if a.dryRun {
		if a.logger != nil {
			a.logger.Info("ops_agent_archive_dry_run",
				"source", safeSrc,
				"archive", dstPath,
				"bytes", lstatInfo.Size(),
				"reason", reason,
			)
		}
		return entry, nil
	}

	finalRelDst, compressedBytes, fdInfo, err := a.streamGzipInRoot(ctx, root, relSrc, relDst, lstatInfo)
	if err != nil {
		return ArchiveEntry{}, err
	}
	entry.ArchivePath = filepath.Join(realRoot, filepath.FromSlash(finalRelDst))

	if a.afterStreamHook != nil {
		a.afterStreamHook(relSrc)
	}

	// Re-verify source identity, size, and mtime immediately before unlinking to
	// prevent TOCTOU swaps or losing lines appended while streaming gzip.
	curInfo, err := root.Lstat(relSrc)
	if err != nil {
		_ = root.Remove(finalRelDst)
		return ArchiveEntry{}, fmt.Errorf("opsagent: verify source before remove %q: %w", safeSrc, err)
	}
	if curInfo.Mode()&os.ModeSymlink != 0 || !curInfo.Mode().IsRegular() || !os.SameFile(fdInfo, curInfo) {
		_ = root.Remove(finalRelDst)
		return ArchiveEntry{}, fmt.Errorf("opsagent: source %q changed during archiving; refusing to unlink", safeSrc)
	}
	if curInfo.Size() != fdInfo.Size() || !curInfo.ModTime().Equal(fdInfo.ModTime()) {
		_ = root.Remove(finalRelDst)
		return ArchiveEntry{}, fmt.Errorf("%w: %q (size %d->%d); removed archive and kept source", ErrSourceModified, safeSrc, fdInfo.Size(), curInfo.Size())
	}

	if err := root.Remove(relSrc); err != nil {
		return ArchiveEntry{}, fmt.Errorf("opsagent: remove archived source %q: %w", safeSrc, err)
	}

	entry.OriginalBytes = fdInfo.Size()
	entry.CompressedBytes = compressedBytes
	if a.metrics != nil {
		a.metrics.IncArchivedFiles()
		a.metrics.AddArchivedBytes(fdInfo.Size())
	}
	if a.logger != nil {
		a.logger.Info("ops_agent_archive_completed",
			"source", safeSrc,
			"archive", entry.ArchivePath,
			"original_bytes", fdInfo.Size(),
			"compressed_bytes", compressedBytes,
			"reason", reason,
		)
	}
	return entry, nil
}

func (a *LogArchiver) pickDestRelPath(root *os.Root, relSrc string) (string, error) {
	relDst := relSrc + ".gz"
	if _, statErr := root.Lstat(relDst); statErr == nil {
		relDst = fmt.Sprintf("%s.%d.gz", relSrc, a.now().UTC().UnixNano())
	} else if !os.IsNotExist(statErr) {
		return "", statErr
	}
	if err := verifyNoSymlinkSegments(root, relDst, true); err != nil {
		return "", err
	}
	return relDst, nil
}

// isArchivableLogFilename allows only rotated (*.log.<N>) or historical daily
// (*-YYYY-MM-DD.log strictly earlier than today in both local and UTC time) logs.
// Fixed-name active logs (e.g. laravel.log) and today's daily log are intentionally
// skipped to prevent unlinking an inode still held open by long-lived PHP workers.
func isArchivableLogFilename(name string, now time.Time) bool {
	if strings.HasPrefix(name, ".") {
		return false
	}
	if rotatedLogFileSuffix.MatchString(name) {
		return true
	}
	m := dailyLogDatePattern.FindStringSubmatch(name)
	if len(m) != 2 {
		return false
	}
	parsedDate, err := time.Parse("2006-01-02", m[1])
	if err != nil {
		return false
	}
	dateKey := parsedDate.Format("2006-01-02")
	todayLocal := now.Format("2006-01-02")
	todayUTC := now.UTC().Format("2006-01-02")
	return dateKey < todayLocal && dateKey < todayUTC
}

// ArchiveOnce walks rootDir via os.OpenRoot and archives eligible log files
// according to retention age, size, and MinColdAge quiet window.
func (a *LogArchiver) ArchiveOnce(ctx context.Context) (ArchiveReport, error) {
	var report ArchiveReport
	if a.metrics != nil {
		a.metrics.IncArchiveRuns()
	}

	realRoot, err := ResolveRoot(a.rootDir)
	if err != nil {
		if a.metrics != nil {
			a.metrics.IncArchiveErrors()
		}
		return report, err
	}

	root, err := os.OpenRoot(realRoot)
	if err != nil {
		if a.metrics != nil {
			a.metrics.IncArchiveErrors()
		}
		return report, err
	}
	defer func() { _ = root.Close() }()

	now := a.now()
	retentionCutoff := time.Duration(a.retentionDays) * 24 * time.Hour

	walkErr := fs.WalkDir(root.FS(), ".", func(relPath string, d fs.DirEntry, err error) error {
		if ctx.Err() != nil {
			return ctx.Err()
		}
		if err != nil {
			report.Errors++
			if a.metrics != nil {
				a.metrics.IncArchiveErrors()
			}
			return nil
		}
		if relPath == "." {
			return nil
		}

		// Never follow symlinks inside the archive tree.
		if d.Type()&os.ModeSymlink != 0 {
			report.BlockedPaths++
			if a.metrics != nil {
				a.metrics.IncArchiveErrors()
			}
			if a.logger != nil {
				a.logger.Warn("ops_agent_archive_symlink_blocked", "path", filepath.Join(realRoot, filepath.FromSlash(relPath)))
			}
			return nil
		}

		if d.IsDir() {
			return nil
		}

		name := d.Name()
		// Clean up orphaned temporary archive files left behind by crashed runs.
		if strings.HasPrefix(name, ".archive-") && strings.HasSuffix(name, ".gz.tmp") {
			if info, infoErr := root.Lstat(relPath); infoErr == nil && info.Mode().IsRegular() && now.Sub(info.ModTime()) > time.Hour {
				if !a.dryRun {
					if rmErr := root.Remove(relPath); rmErr != nil {
						if a.logger != nil {
							a.logger.Warn("ops_agent_archive_orphan_cleanup_failed",
								"path", filepath.Join(realRoot, filepath.FromSlash(relPath)),
								"error", rmErr.Error(),
							)
						}
					} else if a.logger != nil {
						a.logger.Info("ops_agent_archive_orphan_cleaned",
							"path", filepath.Join(realRoot, filepath.FromSlash(relPath)),
						)
					}
				}
			}
			report.SkippedFiles++
			return nil
		}
		// Skip dotfiles, non-log files, and active/today log files so long-lived workers
		// (php-fpm / queue:work --max-time=3600) never write into an unlinked orphan inode.
		if !isArchivableLogFilename(name, now) {
			report.SkippedFiles++
			return nil
		}

		report.ScannedFiles++
		info, infoErr := root.Lstat(relPath)
		if infoErr != nil {
			report.Errors++
			if a.metrics != nil {
				a.metrics.IncArchiveErrors()
			}
			return nil
		}
		if info.Mode()&os.ModeSymlink != 0 {
			report.BlockedPaths++
			if a.metrics != nil {
				a.metrics.IncArchiveErrors()
			}
			return nil
		}
		if !info.Mode().IsRegular() {
			report.SkippedFiles++
			return nil
		}

		age := now.Sub(info.ModTime())
		reason := ""
		if a.retentionDays > 0 && age >= retentionCutoff {
			reason = "retention_age"
		} else if a.maxBytes > 0 && info.Size() >= a.maxBytes {
			if a.MinColdAge <= 0 || age >= a.MinColdAge {
				reason = "max_bytes"
			}
		}
		if reason == "" {
			report.SkippedFiles++
			return nil
		}

		entry, archErr := a.archiveRelFile(ctx, root, realRoot, relPath, reason)
		if archErr != nil {
			if errors.Is(archErr, ErrSourceModified) {
				report.SkippedFiles++
				if a.logger != nil {
					a.logger.Warn("ops_agent_archive_source_modified_skipped",
						"path", filepath.Join(realRoot, filepath.FromSlash(relPath)),
						"reason", archErr.Error(),
					)
				}
				return nil
			}
			if errors.Is(archErr, ErrPathEscape) || errors.Is(archErr, ErrSymlinkBlocked) {
				report.BlockedPaths++
			} else {
				report.Errors++
			}
			if a.metrics != nil {
				a.metrics.IncArchiveErrors()
			}
			if a.logger != nil {
				a.logger.Warn("ops_agent_archive_file_failed",
					"path", filepath.Join(realRoot, filepath.FromSlash(relPath)),
					"error", archErr.Error(),
				)
			}
			return nil
		}
		report.Entries = append(report.Entries, entry)
		return nil
	})

	return report, walkErr
}

type contextReader struct {
	ctx context.Context
	r   io.Reader
}

func (cr *contextReader) Read(p []byte) (int, error) {
	if err := cr.ctx.Err(); err != nil {
		return 0, err
	}
	return cr.r.Read(p)
}

func randomTempSuffix() (string, error) {
	var b [8]byte
	if _, err := rand.Read(b[:]); err != nil {
		return "", err
	}
	return hex.EncodeToString(b[:]), nil
}

func createTempInRoot(root *os.Root, relDir string) (*os.File, string, error) {
	for attempt := 0; attempt < 8; attempt++ {
		suffix, err := randomTempSuffix()
		if err != nil {
			return nil, "", err
		}
		tmpName := ".archive-" + suffix + ".gz.tmp"
		tmpRel := tmpName
		if relDir != "." && relDir != "" {
			tmpRel = path.Join(relDir, tmpName)
		}
		f, err := root.OpenFile(tmpRel, os.O_CREATE|os.O_EXCL|os.O_WRONLY, 0o600)
		if err == nil {
			return f, tmpRel, nil
		}
		if !os.IsExist(err) {
			return nil, "", err
		}
	}
	return nil, "", errors.New("opsagent: failed to allocate unique temporary archive file")
}

func (a *LogArchiver) streamGzipInRoot(
	ctx context.Context,
	root *os.Root,
	relSrc string,
	relDst string,
	lstatInfo os.FileInfo,
) (string, int64, os.FileInfo, error) {
	srcFile, err := root.Open(relSrc)
	if err != nil {
		return "", 0, nil, fmt.Errorf("opsagent: open source %q: %w", relSrc, err)
	}
	defer func() { _ = srcFile.Close() }()

	fdInfo, err := srcFile.Stat()
	if err != nil {
		return "", 0, nil, fmt.Errorf("opsagent: stat open source fd %q: %w", relSrc, err)
	}
	if !fdInfo.Mode().IsRegular() || !os.SameFile(lstatInfo, fdInfo) {
		return "", 0, nil, fmt.Errorf("%w: source file %q changed or is not a regular file after open", ErrPathEscape, relSrc)
	}

	relDir := path.Dir(relDst)
	tmpFile, tmpRel, err := createTempInRoot(root, relDir)
	if err != nil {
		return "", 0, nil, fmt.Errorf("opsagent: create temp archive: %w", err)
	}
	cleanupTmp := true
	defer func() {
		if cleanupTmp {
			_ = root.Remove(tmpRel)
		}
	}()

	gz := gzip.NewWriter(tmpFile)
	gz.Name = path.Base(relSrc)

	buf := make([]byte, archiveCopyBufSize)
	if _, err := io.CopyBuffer(gz, &contextReader{ctx: ctx, r: srcFile}, buf); err != nil {
		_ = gz.Close()
		_ = tmpFile.Close()
		return "", 0, nil, fmt.Errorf("opsagent: stream gzip %q: %w", relSrc, err)
	}
	if err := gz.Close(); err != nil {
		_ = tmpFile.Close()
		return "", 0, nil, fmt.Errorf("opsagent: finalize gzip %q: %w", relSrc, err)
	}
	if err := tmpFile.Sync(); err != nil {
		_ = tmpFile.Close()
		return "", 0, nil, fmt.Errorf("opsagent: sync archive %q: %w", tmpRel, err)
	}
	tmpStat, err := tmpFile.Stat()
	if err != nil {
		_ = tmpFile.Close()
		return "", 0, nil, fmt.Errorf("opsagent: stat archive %q: %w", tmpRel, err)
	}
	compressedSize := tmpStat.Size()
	if err := tmpFile.Close(); err != nil {
		return "", 0, nil, fmt.Errorf("opsagent: close archive %q: %w", tmpRel, err)
	}
	if err := srcFile.Close(); err != nil {
		return "", 0, nil, fmt.Errorf("opsagent: close source %q: %w", relSrc, err)
	}

	finalRelDst, err := a.publishArchiveExcl(root, tmpRel, relSrc, relDst)
	if err != nil {
		return "", 0, nil, err
	}
	// publishArchiveExcl already removed tmpRel via root.Remove; skip deferred removal.
	cleanupTmp = false
	return finalRelDst, compressedSize, fdInfo, nil
}

// publishArchiveExcl publishes tmpRel strictly inside os.Root using
// root.OpenFile(..., O_CREATE|O_EXCL|O_WRONLY) so it never escapes os.Root
// confinement, never overwrites an existing archive, and never follows symlinks.
func (a *LogArchiver) publishArchiveExcl(root *os.Root, tmpRel, relSrc, initialRelDst string) (string, error) {
	candidate := initialRelDst
	for attempt := 0; attempt < 5; attempt++ {
		if err := verifyNoSymlinkSegments(root, candidate, true); err != nil {
			return "", err
		}
		if _, statErr := root.Lstat(candidate); statErr == nil {
			candidate = fmt.Sprintf("%s.%d.%d.gz", relSrc, a.now().UTC().UnixNano(), attempt+1)
			continue
		} else if !os.IsNotExist(statErr) {
			return "", statErr
		}

		dstFile, err := root.OpenFile(candidate, os.O_CREATE|os.O_EXCL|os.O_WRONLY, 0o600)
		if err != nil {
			if os.IsExist(err) {
				candidate = fmt.Sprintf("%s.%d.%d.gz", relSrc, a.now().UTC().UnixNano(), attempt+1)
				continue
			}
			return "", fmt.Errorf("opsagent: create exclusive archive %q: %w", candidate, err)
		}
		tmpRead, err := root.Open(tmpRel)
		if err != nil {
			_ = dstFile.Close()
			_ = root.Remove(candidate)
			return "", fmt.Errorf("opsagent: reopen temp archive %q: %w", tmpRel, err)
		}
		buf := make([]byte, archiveCopyBufSize)
		_, copyErr := io.CopyBuffer(dstFile, tmpRead, buf)
		_ = tmpRead.Close()
		if copyErr != nil {
			_ = dstFile.Close()
			_ = root.Remove(candidate)
			return "", fmt.Errorf("opsagent: copy exclusive archive %q: %w", candidate, copyErr)
		}
		if err := dstFile.Sync(); err != nil {
			_ = dstFile.Close()
			_ = root.Remove(candidate)
			return "", fmt.Errorf("opsagent: sync exclusive archive %q: %w", candidate, err)
		}
		if err := dstFile.Close(); err != nil {
			_ = root.Remove(candidate)
			return "", fmt.Errorf("opsagent: close exclusive archive %q: %w", candidate, err)
		}
		if err := root.Remove(tmpRel); err != nil {
			return "", fmt.Errorf("opsagent: remove temp archive %q: %w", tmpRel, err)
		}
		return candidate, nil
	}
	return "", fmt.Errorf("opsagent: failed to publish archive %q without collision", initialRelDst)
}

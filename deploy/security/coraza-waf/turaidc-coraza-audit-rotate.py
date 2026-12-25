#!/usr/bin/env python3
"""Rotate /opt/coraza-waf/logs/audit.log safely as unprivileged UID 1010.

Uses O_NOFOLLOW + fstat + mkstemp streaming gzip + os.replace + ftruncate(open_fd, 0)
to eliminate symlink-following and predictable-path privilege escalation races.
"""
import datetime as dt
import gzip
import os
from pathlib import Path
import stat
import sys
import tempfile

LOG_DIR = Path(os.environ.get('CORAZA_LOG_DIR', '/opt/coraza-waf/logs'))
LOG_FILE = LOG_DIR / 'audit.log'
MIN_BYTES = 20 * 1024 * 1024
KEEP = 14
CHUNK = 256 * 1024


def main() -> int:
    uid = os.geteuid()
    os.umask(0o027)
    try:
        fd = os.open(LOG_FILE, os.O_RDWR | os.O_NOFOLLOW | os.O_NONBLOCK)
    except FileNotFoundError:
        return 0
    except OSError as exc:
        print(f'cannot safely open {LOG_FILE}: {exc}', file=sys.stderr)
        return 1

    tmp_path = None
    try:
        st = os.fstat(fd)
        if not stat.S_ISREG(st.st_mode) or (uid != 0 and st.st_uid != uid):
            print(f'refusing non-regular or untrusted log file {LOG_FILE}', file=sys.stderr)
            return 1
        if st.st_size < MIN_BYTES:
            return 0

        stamp = dt.datetime.now().strftime('%Y%m%d-%H%M%S')
        target = LOG_DIR / f'audit-{stamp}.log.gz'
        tmp_fd, tmp_name = tempfile.mkstemp(prefix='.audit-rotate-', suffix='.gz.tmp', dir=LOG_DIR)
        tmp_path = Path(tmp_name)
        os.fchmod(tmp_fd, 0o640)
        with os.fdopen(tmp_fd, 'wb') as raw_out:
            with gzip.GzipFile(filename=f'audit-{stamp}.log', mode='wb', fileobj=raw_out, compresslevel=6) as gz:
                os.lseek(fd, 0, os.SEEK_SET)
                while True:
                    chunk = os.read(fd, CHUNK)
                    if not chunk:
                        break
                    gz.write(chunk)
            raw_out.flush()
            os.fsync(raw_out.fileno())

        os.replace(tmp_path, target)
        tmp_path = None
        os.ftruncate(fd, 0)
        os.lseek(fd, 0, os.SEEK_SET)
    finally:
        os.close(fd)
        if tmp_path is not None and tmp_path.exists():
            tmp_path.unlink(missing_ok=True)

    archives = sorted(
        (p for p in LOG_DIR.glob('audit-*.log.gz') if p.is_file() and not p.is_symlink()),
        key=lambda p: p.stat().st_mtime_ns,
        reverse=True,
    )
    for old in archives[KEEP:]:
        old.unlink(missing_ok=True)
    return 0


if __name__ == '__main__':
    raise SystemExit(main())

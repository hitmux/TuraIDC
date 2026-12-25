#!/usr/bin/env python3
"""Rotate /opt/coraza-waf/logs/audit.log safely as unprivileged UID 1010.

Uses a persistent non-unlinked flock lockfile inside LOG_DIR, O_NOFOLLOW + fstat,
fast bounded raw snapshot copy -> immediate ftruncate(open_fd, 0) -> offline gzip
compression -> fsync + atomic os.replace, minimizing copytruncate loss window while
remaining compatible with systemd ProtectSystem=strict + PrivateTmp=yes.
"""
import datetime as dt
import errno
import fcntl
import gzip
import os
from pathlib import Path
import stat
import sys
import tempfile

LOG_DIR = Path(os.environ.get('CORAZA_LOG_DIR', '/opt/coraza-waf/logs'))
LOG_FILE = LOG_DIR / 'audit.log'
LOCK_FILE = LOG_DIR / '.audit-rotate.lock'
MIN_BYTES = 20 * 1024 * 1024
KEEP = 14
CHUNK = 256 * 1024


def main() -> int:
    uid = os.geteuid()
    os.umask(0o027)

    try:
        lock_fd = os.open(LOCK_FILE, os.O_CREAT | os.O_RDWR | os.O_NOFOLLOW, 0o640)
    except OSError as exc:
        print(f'cannot safely open lock file {LOCK_FILE}: {exc}', file=sys.stderr)
        return 1

    try:
        lock_st = os.fstat(lock_fd)
        if not stat.S_ISREG(lock_st.st_mode) or (uid != 0 and lock_st.st_uid != uid):
            print(f'refusing non-regular or untrusted lock file {LOCK_FILE}', file=sys.stderr)
            return 1
        try:
            fcntl.flock(lock_fd, fcntl.LOCK_EX | fcntl.LOCK_NB)
        except OSError as exc:
            if exc.errno in (errno.EACCES, errno.EAGAIN):
                return 0
            print(f'cannot lock {LOCK_FILE}: {exc}', file=sys.stderr)
            return 1

        try:
            fd = os.open(LOG_FILE, os.O_RDWR | os.O_NOFOLLOW | os.O_NONBLOCK)
        except FileNotFoundError:
            return 0
        except OSError as exc:
            print(f'cannot safely open {LOG_FILE}: {exc}', file=sys.stderr)
            return 1

        snap_path = None
        tmp_path = None
        try:
            st = os.fstat(fd)
            if not stat.S_ISREG(st.st_mode) or (uid != 0 and st.st_uid != uid):
                print(f'refusing non-regular or untrusted log file {LOG_FILE}', file=sys.stderr)
                return 1
            if st.st_size < MIN_BYTES:
                return 0

            # 1. 在 LOG_DIR 内快速顺序拷贝至初始 st.st_size 字节的快照文件，随后立即 ftruncate，
            #    将 copytruncate 的日志丢失窗口从数秒级 gzip 压缩缩短至毫秒级顺序读写。
            remaining = st.st_size
            snap_fd, snap_name = tempfile.mkstemp(prefix='.audit-snapshot-', suffix='.tmp', dir=LOG_DIR)
            snap_path = Path(snap_name)
            os.fchmod(snap_fd, 0o640)
            with os.fdopen(snap_fd, 'wb') as snap_out:
                os.lseek(fd, 0, os.SEEK_SET)
                while remaining > 0:
                    chunk = os.read(fd, min(CHUNK, remaining))
                    if not chunk:
                        break
                    snap_out.write(chunk)
                    remaining -= len(chunk)
                snap_out.flush()

            os.ftruncate(fd, 0)
            os.lseek(fd, 0, os.SEEK_SET)
            os.close(fd)
            fd = None

            # 2. 离线 gzip 压缩快照（含微秒 + PID 防同秒覆盖）并原子替换落盘。
            stamp = dt.datetime.now().strftime('%Y%m%d-%H%M%S-%f')
            pid = os.getpid()
            target = LOG_DIR / f'audit-{stamp}-{pid}.log.gz'
            tmp_fd, tmp_name = tempfile.mkstemp(prefix='.audit-rotate-', suffix='.gz.tmp', dir=LOG_DIR)
            tmp_path = Path(tmp_name)
            os.fchmod(tmp_fd, 0o640)
            with snap_path.open('rb') as snap_in, os.fdopen(tmp_fd, 'wb') as raw_out:
                with gzip.GzipFile(
                    filename=f'audit-{stamp}-{pid}.log',
                    mode='wb',
                    fileobj=raw_out,
                    compresslevel=6,
                ) as gz:
                    while True:
                        chunk = snap_in.read(CHUNK)
                        if not chunk:
                            break
                        gz.write(chunk)
                raw_out.flush()
                os.fsync(raw_out.fileno())

            os.replace(tmp_path, target)
            tmp_path = None
        finally:
            if fd is not None:
                os.close(fd)
            if snap_path is not None and snap_path.exists():
                snap_path.unlink(missing_ok=True)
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
    finally:
        # 严禁 unlink LOCK_FILE，否则会破坏基于 inode 的 flock 互斥语义
        os.close(lock_fd)


if __name__ == '__main__':
    raise SystemExit(main())

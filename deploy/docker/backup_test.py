"""使用合成导出验证归档权限、并发与失败保护，不连接数据库或 Docker。"""
import concurrent.futures
import gzip
import os
from pathlib import Path
import shutil
import subprocess
import tempfile
import unittest


class BackupTest(unittest.TestCase):
    def test_private_atomic_backup_survives_collisions_and_failure(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            shutil.copy(Path(__file__).with_name('backup.sh'), root / 'backup.sh')
            commands = root / 'bin'
            commands.mkdir()
            docker = commands / 'docker'
            docker.write_text('#!/bin/sh\n[ "${EXPORT_FAIL:-0}" = 0 ] || exit 1\nprintf "synthetic SQL\\n"\n')
            docker.chmod(0o700)
            clock = commands / 'date'
            clock.write_text('#!/bin/sh\nprintf "20261117_000000\\n"\n')
            clock.chmod(0o700)
            env = dict(os.environ, PATH=str(commands) + ':' + os.environ['PATH'])

            def run(fail=False, argument='14'):
                return subprocess.run(['bash', str(root / 'backup.sh'), argument],
                                      env=dict(env, EXPORT_FAIL='1' if fail else '0'),
                                      capture_output=True, text=True, umask=0, timeout=15)

            with concurrent.futures.ThreadPoolExecutor(max_workers=4) as pool:
                results = list(pool.map(lambda _: run(), range(4)))
            self.assertTrue(all(result.returncode == 0 for result in results), results)
            archives = list((root / 'backups').glob('turaidc-*.sql.gz'))
            self.assertEqual(4, len(archives))
            originals = {path.name: path.read_bytes() for path in archives}
            self.assertEqual(0o700, (root / 'backups').stat().st_mode & 0o777)
            for path in archives:
                self.assertEqual(0o600, path.stat().st_mode & 0o777)
                self.assertEqual(b'synthetic SQL\n', gzip.decompress(path.read_bytes()))
            self.assertNotEqual(0, run(fail=True).returncode)
            self.assertNotEqual(0, run(argument='0 -delete').returncode)
            self.assertEqual(originals, {path.name: path.read_bytes() for path in archives})
            self.assertEqual([], list((root / 'backups').glob('.turaidc-*')))


if __name__ == '__main__':
    unittest.main()

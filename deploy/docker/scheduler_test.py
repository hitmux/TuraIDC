"""用合成时钟和任务验证分钟槽、独立探针、互斥与停止。"""
import os
from pathlib import Path
import shutil
import signal
import subprocess
import tempfile
import time
import unittest


class SchedulerTest(unittest.TestCase):
    def test_minute_slots_failure_visibility_liveness_and_shutdown(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            (root / 'storage/framework').mkdir(parents=True)
            commands = root / 'bin'
            commands.mkdir()
            clock = root / 'clock'
            clock.write_text('119')
            date = commands / 'date'
            date.write_text('#!/bin/sh\ncat "$FAKE_CLOCK"\n')
            date.chmod(0o700)
            task = commands / 'php'
            task.write_text('#!/bin/sh\necho "$2" >> "$FAKE_TASK_LOG"\nexit 7\n')
            task.chmod(0o700)
            loop = Path(__file__).parent / 'backend/scheduler-loop.sh'
            env = dict(os.environ, PATH=str(commands)+':'+os.environ['PATH'],
                       FAKE_CLOCK=str(clock), FAKE_TASK_LOG=str(root / 'tasks'),
                       TURAIDC_SCHEDULER_BACKEND_DIR=str(root), TURAIDC_SCHEDULER_PHP=str(task))
            processes = []
            try:
                for mode in ('schedule', 'liveness'):
                    processes.append(subprocess.Popen(['bash', str(loop), mode], env=env,
                                                      stdout=subprocess.PIPE, stderr=subprocess.PIPE, text=True))
                time.sleep(1.2)
                duplicate = subprocess.run(['bash', str(loop)], env=env, capture_output=True, timeout=5)
                self.assertNotEqual(0, duplicate.returncode)
                clock.write_text('120')
                time.sleep(1.2)
                clock.write_text('180')
                time.sleep(1.2)
                clock.write_text('60')  # 时钟回拨不重复执行旧槽。
                time.sleep(1.2)
            finally:
                for process in processes:
                    process.send_signal(signal.SIGTERM)
                results = [process.communicate(timeout=5) for process in processes]
            tasks = (root / 'tasks').read_text().splitlines()
            self.assertEqual(3, tasks.count('schedule:run'))
            self.assertEqual(3, tasks.count('scheduler:liveness'))
            self.assertTrue(all('exit=7' in errors for output, errors in results))
            self.assertTrue(all(process.returncode == 0 for process in processes))


if __name__ == '__main__':
    unittest.main()

"""用合成时钟和任务验证分钟槽、独立探针、互斥与停止。"""
import os
from pathlib import Path
import select
import signal
import subprocess
import tempfile
import time
import unittest


class SchedulerTest(unittest.TestCase):
    def setUp(self):
        self.root = Path(self.enterContext(tempfile.TemporaryDirectory()))
        (self.root / 'storage/framework').mkdir(parents=True)
        commands = self.root / 'bin'
        commands.mkdir()
        self.clock = self.root / 'clock'
        self.set_clock('119')
        date = commands / 'date'
        date.write_text('#!/bin/sh\ncat "$FAKE_CLOCK"\n')
        date.chmod(0o700)
        self.task = commands / 'php'
        self.tasks = self.root / 'tasks'
        self.loop = Path(__file__).parent / 'backend/scheduler-loop.sh'
        self.env = dict(os.environ, PATH=f'{commands}:{os.environ["PATH"]}',
                        FAKE_CLOCK=str(self.clock), FAKE_TASK_LOG=str(self.tasks),
                        TURAIDC_SCHEDULER_BACKEND_DIR=str(self.root), TURAIDC_SCHEDULER_PHP=str(self.task))

    def write_task(self, script):
        self.task.write_text('#!/bin/sh\n' + script)
        self.task.chmod(0o700)

    def set_clock(self, seconds):
        next_clock = self.clock.with_suffix('.next')
        next_clock.write_text(seconds)
        next_clock.replace(self.clock)

    def start_loop(self, mode='schedule'):
        process = subprocess.Popen(['bash', str(self.loop), mode], env=self.env,
                                   stdout=subprocess.PIPE, stderr=subprocess.PIPE, text=True)
        self.addCleanup(self.stop_loop, process)
        return process

    def stop_loop(self, process):
        if process.poll() is None:
            process.send_signal(signal.SIGTERM)
        return process.communicate(timeout=5)

    def read_tasks(self):
        return self.tasks.read_text().splitlines() if self.tasks.exists() else []

    def wait_until(self, condition):
        deadline = time.monotonic() + 5
        while not condition():
            if time.monotonic() >= deadline:
                self.fail('等待合成调度状态超时')
            time.sleep(0.02)

    def assert_loop_locked(self):
        duplicate = subprocess.run(['bash', str(self.loop)], env=self.env, capture_output=True,
                                   text=True, timeout=5)
        self.assertEqual(1, duplicate.returncode)
        self.assertIn('已有运行进程', duplicate.stderr)

    def test_minute_slots_failure_visibility_liveness_and_shutdown(self):
        self.write_task('echo "$2" >> "$FAKE_TASK_LOG"\nexit 7\n')
        processes = [self.start_loop(mode) for mode in ('schedule', 'liveness')]
        self.wait_until(lambda: len(self.read_tasks()) == 2)
        self.assert_loop_locked()
        self.set_clock('120')
        self.wait_until(lambda: len(self.read_tasks()) == 4)
        self.set_clock('180')
        self.wait_until(lambda: len(self.read_tasks()) == 6)
        self.set_clock('60')  # 时钟回拨不重复执行旧槽。
        time.sleep(1.2)
        results = [self.stop_loop(process) for process in processes]
        tasks = self.read_tasks()
        self.assertEqual(3, tasks.count('schedule:run'))
        self.assertEqual(3, tasks.count('scheduler:liveness'))
        self.assertTrue(all('exit=7' in errors for _, errors in results))
        self.assertTrue(all(process.returncode == 0 for process in processes))

    def test_liveness_keeps_running_and_schedule_skips_missed_slots(self):
        self.write_task('echo "$2" >> "$FAKE_TASK_LOG"\n'
                        'if [ "$2" = schedule:run ] && [ ! -e release ]; then\n'
                        '  while [ ! -e release ]; do sleep 0.05; done\n'
                        'fi\n')
        schedule = self.start_loop()
        liveness = self.start_loop('liveness')
        self.wait_until(lambda: len(self.read_tasks()) == 2)
        for second, count in (('120', 2), ('180', 3), ('240', 4)):
            self.set_clock(second)
            self.wait_until(lambda: self.read_tasks().count('scheduler:liveness') == count)
        self.set_clock('180')
        time.sleep(1.2)
        self.assertEqual(4, self.read_tasks().count('scheduler:liveness'))
        self.assertEqual(1, self.read_tasks().count('schedule:run'))
        self.set_clock('240')
        (self.root / 'release').touch()
        self.wait_until(lambda: self.read_tasks().count('schedule:run') == 2)
        time.sleep(1.2)
        self.assertEqual(2, self.read_tasks().count('schedule:run'))
        for process in (schedule, liveness):
            self.stop_loop(process)
            self.assertEqual(0, process.returncode)

    def test_restart_acquires_lock_while_background_task_is_alive(self):
        self.write_task('echo "$2" >> "$FAKE_TASK_LOG"\n'
                        'if [ ! -e background-pid ]; then\n'
                        '  sleep 30 </dev/null >/dev/null 2>&1 &\n'
                        '  echo "$!" > background-pid\n'
                        'fi\n')
        original = self.start_loop()
        pid_file = self.root / 'background-pid'
        self.wait_until(lambda: pid_file.exists() and bool(pid_file.read_text().strip()))
        background = int(pid_file.read_text())
        try:
            readable, _, _ = select.select([original.stdout], [], [], 5)
            self.assertIn(original.stdout, readable)
            self.assertIn('exit=0', original.stdout.readline())
            self.stop_loop(original)
            self.assertEqual(0, original.returncode)
            os.kill(background, 0)
            replacement = self.start_loop()
            self.wait_until(lambda: self.read_tasks().count('schedule:run') == 2 or replacement.poll() is not None)
            self.assertIsNone(replacement.poll(), '新循环在后台任务存活时未取得锁')
            os.kill(background, 0)
            self.assert_loop_locked()
            self.stop_loop(replacement)
            self.assertEqual(0, replacement.returncode)
        finally:
            try:
                os.kill(background, signal.SIGTERM)
            except ProcessLookupError:
                pass


if __name__ == '__main__':
    unittest.main()

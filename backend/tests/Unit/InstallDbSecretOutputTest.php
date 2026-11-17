<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

final class InstallDbSecretOutputTest extends TestCase
{
    public function test_initial_administrator_password_is_required_and_never_printed(): void
    {
        $python = <<<'PYTHON'
import contextlib, importlib.util, io, os, sys
spec = importlib.util.spec_from_file_location('install_db', sys.argv[1])
module = importlib.util.module_from_spec(spec)
spec.loader.exec_module(module)
module.read_env_value = lambda key: ''
os.environ.pop('INSTALL_ADMIN_PASSWORD', None)
for environment in ['local', 'testing', 'production']:
    output = io.StringIO()
    with contextlib.redirect_stderr(output), contextlib.redirect_stdout(output):
        try:
            module.resolve_admin_password(environment)
            raise AssertionError('空配置必须拒绝')
        except module.InstallDbError:
            pass
secret = 'synthetic-install-admin-secret-20261117'
os.environ['INSTALL_ADMIN_PASSWORD'] = secret
for environment in ['local', 'testing', 'production']:
    output = io.StringIO()
    with contextlib.redirect_stderr(output), contextlib.redirect_stdout(output):
        assert module.resolve_admin_password(environment) == secret
    assert secret not in output.getvalue()
PYTHON;
        $process = new Process(['python3', '-B', '-c', $python, dirname(__DIR__, 2).'/scripts/install_db.py']);
        $process->mustRun();
        self::assertSame('', $process->getOutput());
        self::assertSame('', $process->getErrorOutput());
    }
}

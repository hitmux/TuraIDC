<?php

declare(strict_types=1);

/**
 * 在运行 Laravel Feature 测试前检查测试库连接。
 *
 * 这个脚本只允许连接明确命名的测试库和本机地址，避免测试命令误连开发库或生产库。
 * 它不创建数据库、不输出密码；创建基线库请使用 deploy/docker/ci/run-ci-local.sh。
 */
$env = static function (string $name, string $default = ''): string {
    $value = getenv($name);

    return $value === false ? $default : trim((string) $value);
};

$appEnv = $env('APP_ENV', 'testing');
$host = $env('DB_HOST', '127.0.0.1');
$port = $env('DB_PORT', '3306');
$database = $env('DB_DATABASE', 'idc_test');
$username = $env('DB_USERNAME');
$password = getenv('DB_PASSWORD');
$password = $password === false ? '' : (string) $password;

if ($appEnv !== 'testing') {
    fwrite(STDERR, "拒绝运行：APP_ENV 必须是 testing（当前为 {$appEnv}）。\n");
    exit(2);
}

if (! in_array($host, ['127.0.0.1', 'localhost', '::1'], true)) {
    fwrite(STDERR, "拒绝运行：测试库 DB_HOST 必须是本机地址（当前为 {$host}）。\n");
    exit(2);
}

if ($database === '' || ! preg_match('/(?:^|[_-])test(?:$|[_-])/i', $database)) {
    fwrite(STDERR, "拒绝运行：DB_DATABASE 必须包含 test（当前为 {$database}）。\n");
    exit(2);
}

if ($username === '') {
    fwrite(STDERR, "测试库凭据未配置：请设置 DB_USERNAME 和 DB_PASSWORD，或使用本地 Docker CI。\n");
    exit(2);
}

if (! extension_loaded('pdo_mysql')) {
    fwrite(STDERR, "缺少 pdo_mysql 扩展，无法检查 MySQL 测试库。\n");
    exit(2);
}

$dsn = "mysql:host={$host};port={$port};dbname={$database};charset=utf8mb4";

try {
    $pdo = new PDO($dsn, $username, $password, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_TIMEOUT => 3,
    ]);
    $pdo->query('SELECT 1');
} catch (Throwable $exception) {
    $message = preg_replace('/(?:password|using password):?\s*[^\s)]*/i', '[REDACTED]', $exception->getMessage()) ?: '连接失败';
    fwrite(STDERR, "测试库连接失败：{$message}\n");
    fwrite(STDERR, "建议：回到仓库根目录运行 bash deploy/docker/ci/run-ci-local.sh backend（需要 Docker），或按 docs/develop/testing.md 配置本机 idc_test。\n");
    exit(1);
}

fwrite(STDOUT, "测试库连接通过：{$host}:{$port}/{$database}\n");

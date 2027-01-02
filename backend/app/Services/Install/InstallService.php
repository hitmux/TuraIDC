<?php

declare(strict_types=1);

namespace App\Services\Install;

use App\Models\AdminUser;
use App\Models\Role;
use App\Services\Admin\Rbac\BuiltinAdminRoleService;
use App\Support\EnvironmentRequirements;
use App\Support\PrivateFileWriter;
use Database\Seeders\SettingsSeeder;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PDO;
use Redis;
use RuntimeException;
use Throwable;

/**
 * 安装服务：Web 向导与 app:install 命令共用的唯一安装实现。
 *
 * 流程对齐 scripts/install_db.py：建库 → 导入 schema baseline → 增量迁移
 * → 同步内置角色 → 创建管理员 → 种入默认配置 → 写安装锁。
 * 全程进程内执行，不依赖 mysql 客户端与 Python。
 */
class InstallService
{
    /** 安装锁文件（存在即视为已安装） */
    public const LOCK_FILE = 'install.lock';

    /** schema baseline 真源 */
    private const SCHEMA_FILE = 'database/schema/mysql-schema.sql';

    /** .env 生成模板 */
    private const ENV_TEMPLATE = '.env.example';

    /** 管理员密码最小长度（对齐 install_db.py 生产环境要求） */
    public const ADMIN_PASSWORD_MIN_LENGTH = 12;

    /** 生成 .env 时需要替换的键（保持 .env.example 其余行原样） */
    private const REPLACEABLE_KEYS = [
        'APP_NAME', 'APP_ENV', 'APP_DEBUG', 'APP_URL', 'APP_KEY', 'APP_PREVIOUS_KEYS',
        'FRONTEND_URL', 'CLIENT_CONSOLE_URL', 'ADMIN_URL',
        'DB_HOST', 'DB_PORT', 'DB_DATABASE', 'DB_USERNAME', 'DB_PASSWORD', 'DB_URL', 'DB_SOCKET',
        'REDIS_HOST', 'REDIS_PORT', 'REDIS_PASSWORD',
        'SESSION_SECURE_COOKIE',
        'TICKET_UPSTREAM_CALLBACK_SECRET',
        'SEO_SITE_URL', 'SEO_FRONTEND_SHELL_URL',
    ];

    /**
     * 是否已安装：安装锁存在或已有管理员账号。
     */
    public function isInstalled(): bool
    {
        if (is_file($this->lockPath())) {
            return true;
        }

        // 锁文件丢失（如手动清理 storage）时以管理员表兜底，避免已装站点暴露向导。
        try {
            return Schema::hasTable((new AdminUser)->getTable())
                && AdminUser::query()->exists();
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * 环境检测项。
     *
     * @return list<array{name: string, required: bool, passed: bool, message: string}>
     */
    public function requirements(): array
    {
        // 环境要求由 EnvironmentRequirements 统一定义，安装向导与 app:doctor
        // 共用同一份清单，避免两处漂移。版本与扩展检测用 version_compare 而非
        // PHP_VERSION_ID >= X：composer.json 已把 php 约束固定，静态分析会判该
        // 比较恒真，但运行期 PHP 版本仍可能低于约束，这条检测必须保留实际判断。
        $items = EnvironmentRequirements::inspect();

        $items[] = [
            'name' => 'Composer 依赖已安装（vendor/）',
            'required' => true,
            'passed' => is_file(base_path('vendor/autoload.php')),
            'message' => '',
        ];
        $items[] = [
            'name' => 'schema baseline 存在',
            'required' => true,
            'passed' => is_file($this->schemaPath()),
            'message' => '',
        ];
        $items[] = [
            'name' => '.env 模板存在',
            'required' => true,
            'passed' => is_file(base_path(self::ENV_TEMPLATE)),
            'message' => '',
        ];
        $items[] = [
            'name' => 'storage/ 目录可写',
            'required' => true,
            'passed' => is_writable(storage_path()),
            'message' => '',
        ];
        $items[] = [
            'name' => 'bootstrap/cache/ 目录可写',
            'required' => true,
            'passed' => is_writable(base_path('bootstrap/cache')),
            'message' => '',
        ];
        $items[] = [
            'name' => '.env 可写（不存在或可写入）',
            'required' => true,
            'passed' => $this->envFileWritable(),
            'message' => '',
        ];

        foreach ($items as &$item) {
            $item['message'] = trim($item['message']);
        }

        return $items;
    }

    public function requirementsPassed(): bool
    {
        foreach ($this->requirements() as $item) {
            if ($item['required'] && ! $item['passed']) {
                return false;
            }
        }

        return true;
    }

    /**
     * 测试数据库连接（不写任何配置）。
     *
     * @param  array{host: string, port: int, database: string, username: string, password: string}  $config
     * @return array{ok: bool, message: string, database_exists: bool, database_empty: bool}
     */
    public function testDatabase(array $config): array
    {
        try {
            $pdo = $this->makePdo($config['host'], (int) $config['port'], '', $config['username'], $config['password']);
        } catch (Throwable $exception) {
            // 详细原因仅写日志（对外回显由 InstallController 固定文案，避免内网探测）。
            Log::debug('安装向导数据库连接测试失败', [
                'host' => (string) $config['host'],
                'port' => (int) $config['port'],
                'error' => $exception->getMessage(),
            ]);

            return ['ok' => false, 'message' => '数据库连接失败：'.$exception->getMessage(), 'database_exists' => false, 'database_empty' => false];
        }

        try {
            $versionNotice = $this->assertSupportedDatabaseVersion($pdo);
        } catch (InstallException $exception) {
            return ['ok' => false, 'message' => $exception->getMessage(), 'database_exists' => false, 'database_empty' => false];
        }

        $database = trim((string) $config['database']);
        if ($database === '') {
            return ['ok' => false, 'message' => '数据库名不能为空', 'database_exists' => false, 'database_empty' => false];
        }

        $exists = $this->databaseExists($pdo, $database);
        $tableCount = 0;
        if ($exists) {
            $statement = $pdo->prepare('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = ?');
            $statement->execute([$database]);
            $tableCount = (int) $statement->fetchColumn();
        }

        $message = $exists
            ? sprintf('连接成功，库已存在（%d 张表）', $tableCount)
            : '连接成功，库不存在（将自动创建）';
        if ($versionNotice !== null) {
            $message .= '；'.$versionNotice;
        }

        return [
            'ok' => true,
            'message' => $message,
            'database_exists' => $exists,
            'database_empty' => $tableCount === 0,
        ];
    }

    /**
     * 测试 Redis 连接（不写任何配置）。
     *
     * @param  array{host: string, port: int, password: string}  $config
     * @return array{ok: bool, message: string}
     */
    public function testRedis(array $config): array
    {
        if (! extension_loaded('redis')) {
            return ['ok' => false, 'message' => 'PHP redis 扩展未安装'];
        }

        try {
            $redis = new Redis;
            $connected = $redis->connect($config['host'], (int) $config['port'], 3.0);
            if (! $connected) {
                return ['ok' => false, 'message' => 'Redis 连接失败'];
            }
            $password = trim((string) $config['password']);
            if ($password !== '' && ! $redis->auth($password)) {
                return ['ok' => false, 'message' => 'Redis 密码认证失败'];
            }
            $pong = (string) $redis->ping();
        } catch (Throwable $exception) {
            // 详细原因仅写日志（对外回显由 InstallController 固定文案，避免内网探测）。
            Log::debug('安装向导 Redis 连接测试失败', [
                'host' => (string) $config['host'],
                'port' => (int) $config['port'],
                'error' => $exception->getMessage(),
            ]);

            return ['ok' => false, 'message' => 'Redis 连接失败：'.$exception->getMessage()];
        }

        return ['ok' => true, 'message' => 'Redis 连接正常（'.$pong.'）'];
    }

    /**
     * 执行安装主流程。
     *
     * @param  array<string, mixed>  $payload  已通过 validatePayload 校验的配置
     * @param  callable(string): void  $logger  步骤日志回调
     * @return array{admin_username: string, admin_email: string}
     *
     * @throws InstallException 安装失败（消息可直接展示给用户）
     */
    public function install(array $payload, callable $logger): array
    {
        if ($this->isInstalled()) {
            throw new InstallException('系统已安装，如需重装请先删除 '.$this->lockPath());
        }

        // 并发防重入：用文件独占创建实现原子锁（安装期 Redis/DB 尚未就绪，无法用 Cache::lock）。
        // 锁文件同时是安装完成标记（writeLock 覆盖为 JSON），内容可区分「安装中」与「已完成」。
        $lockHandle = @fopen($this->lockPath(), 'x');
        if ($lockHandle === false) {
            $lockContent = (string) @file_get_contents($this->lockPath());
            if (str_starts_with(ltrim($lockContent), '{')) {
                throw new InstallException('系统已安装，如需重装请先删除 '.$this->lockPath());
            }
            throw new InstallException('安装正在进行中，请稍后重试；若上次安装被中断，请先删除 '.$this->lockPath());
        }
        fwrite($lockHandle, 'installing');
        fclose($lockHandle);

        try {
            if (! $this->requirementsPassed()) {
                throw new InstallException('环境检测未通过，请先处理未满足的必选项');
            }

            return $this->performInstall($payload, $logger);
        } catch (Throwable $exception) {
            // 任一环节失败：清理进行中的安装锁，允许修复后重试；
            // 仅全部步骤成功后才由 writeLock 写入完成标记。
            @unlink($this->lockPath());

            if ($exception instanceof InstallException) {
                throw $exception;
            }

            throw new InstallException('安装失败：'.$exception->getMessage());
        }
    }

    /**
     * 安装主流程（不含锁与并发控制，由 install() 统一包裹）。
     *
     * @param  array<string, mixed>  $payload  已通过 validatePayload 校验的配置
     * @param  callable(string): void  $logger  步骤日志回调
     * @return array{admin_username: string, admin_email: string}
     *
     * @throws InstallException 安装失败（消息可直接展示给用户）
     */
    private function performInstall(array $payload, callable $logger): array
    {
        // 数据库：确保库存在。
        $logger('连接数据库并确认目标库');
        $database = (string) $payload['db_database'];
        try {
            $adminPdo = $this->makePdo($payload['db_host'], (int) $payload['db_port'], '', $payload['db_username'], $payload['db_password']);
        } catch (Throwable $exception) {
            throw new InstallException('数据库连接失败：'.$exception->getMessage());
        }
        if (($versionNotice = $this->assertSupportedDatabaseVersion($adminPdo)) !== null) {
            $logger($versionNotice);
        }
        if (! $this->databaseExists($adminPdo, $database)) {
            $logger('创建数据库 '.$database);
            try {
                $adminPdo->exec(
                    sprintf(
                        'CREATE DATABASE IF NOT EXISTS `%s` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci',
                        str_replace('`', '``', $database)
                    )
                );
            } catch (Throwable $exception) {
                throw new InstallException('创建数据库失败：'.$exception->getMessage());
            }
        }

        // 空库导入 schema baseline；非空库跳过（由增量迁移对齐）。
        try {
            $dbPdo = $this->makePdo($payload['db_host'], (int) $payload['db_port'], $database, $payload['db_username'], $payload['db_password']);
        } catch (Throwable $exception) {
            throw new InstallException('目标库连接失败：'.$exception->getMessage());
        }
        $statement = $dbPdo->prepare('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = ?');
        $statement->execute([$database]);
        $tableCount = (int) $statement->fetchColumn();

        // 在初始化空库时生成密钥。已有库必须继续使用现有密钥和轮换历史。
        $appKey = $this->resolveAppKey($tableCount);
        $logger('生成 .env 配置文件');
        $this->writeEnvironmentFile($payload, $appKey);
        $this->refreshRuntimeConfig($payload, $appKey);

        if ($tableCount === 0) {
            $logger('导入数据库结构（schema baseline）');
            $sql = file_get_contents($this->schemaPath());
            if ($sql === false || trim($sql) === '') {
                throw new InstallException('schema baseline 文件为空：'.$this->schemaPath());
            }
            try {
                $dbPdo->exec($sql);
            } catch (Throwable $exception) {
                throw new InstallException('导入数据库结构失败：'.$exception->getMessage());
            }
        } else {
            $logger(sprintf('目标库已有 %d 张表，跳过 baseline 导入', $tableCount));
        }

        // 增量迁移（进程内 Artisan，配置已刷新）。
        $logger('执行数据库增量迁移');
        try {
            Artisan::call('migrate', ['--force' => true]);
            $output = trim(Artisan::output());
            if ($output !== '') {
                $logger($output);
            }
        } catch (Throwable $exception) {
            throw new InstallException('数据库迁移失败：'.$exception->getMessage());
        }

        // 默认配置与通知模板。
        $logger('写入系统默认配置与通知模板');
        try {
            SettingsSeeder::seed();
        } catch (Throwable $exception) {
            throw new InstallException('默认配置写入失败：'.$exception->getMessage());
        }

        // 管理员账号。
        $logger('创建管理员账号');
        $this->createAdmin(
            (string) $payload['admin_username'],
            (string) $payload['admin_password'],
            (string) $payload['admin_email']
        );

        $logger('清理缓存并写入安装锁');
        $this->clearCaches();
        $this->writeLock();

        Log::info('[install] 系统安装完成', ['database' => $database]);

        return [
            'admin_username' => (string) $payload['admin_username'],
            'admin_email' => (string) $payload['admin_email'],
        ];
    }

    /**
     * 校验安装参数，失败抛 InstallException。
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed> 规范化后的 payload
     */
    public function validatePayload(array $payload): array
    {
        $get = static fn (string $key, mixed $default = '') => is_string($payload[$key] ?? null) ? trim($payload[$key]) : $default;

        $normalized = [
            'app_name' => $get('app_name') ?: '图拉云',
            'app_url' => rtrim($get('app_url'), '/'),
            'frontend_url' => rtrim($get('frontend_url'), '/'),
            'client_console_url' => rtrim($get('client_console_url'), '/'),
            'admin_url' => rtrim($get('admin_url'), '/'),
            'db_host' => $get('db_host') ?: '127.0.0.1',
            'db_port' => (int) ($get('db_port') ?: 3306),
            'db_database' => $get('db_database'),
            'db_username' => $get('db_username'),
            'db_password' => (string) ($payload['db_password'] ?? ''),
            'redis_host' => $get('redis_host') ?: '127.0.0.1',
            'redis_port' => (int) ($get('redis_port') ?: 6379),
            'redis_password' => (string) ($payload['redis_password'] ?? ''),
            'admin_username' => $get('admin_username'),
            'admin_email' => $get('admin_email'),
            'admin_password' => (string) ($payload['admin_password'] ?? ''),
        ];

        $normalizedUrls = [];
        foreach (['app_url', 'frontend_url', 'client_console_url', 'admin_url'] as $urlKey) {
            $parsed = $this->normalizePublicUrl($urlKey, (string) $normalized[$urlKey]);
            $normalized[$urlKey] = $parsed['public'];
            $normalizedUrls[$urlKey] = $parsed;
        }

        if ($normalizedUrls['app_url']['path'] !== '') {
            throw new InstallException('地址配置无效：app_url 必须是无路径根地址（如 https://api.example.com），不要附带 /api 等子路径');
        }

        // 唯一性约束对齐 backend/scripts/build_frontends.mjs 与 frontend-user-v3-www/vite.config.js：
        // 允许单域名子路径部署（如 https://example.com、/console、/admin），
        // 三个前端完整地址必须互不相同，且官网与控制台同源时控制台必须带非空子路径；
        // APP_URL 允许与官网同源（API 以 /api 路径区分）。
        $frontendPublicUrls = [
            'frontend_url' => $normalizedUrls['frontend_url']['public'],
            'client_console_url' => $normalizedUrls['client_console_url']['public'],
            'admin_url' => $normalizedUrls['admin_url']['public'],
        ];
        $duplicates = array_keys(array_diff_assoc($frontendPublicUrls, array_unique($frontendPublicUrls)));
        if ($duplicates !== []) {
            throw new InstallException('站点地址不能重复：'.$duplicates[0].' 与另一前端地址完全相同（同源部署请使用不同子路径，如 /console、/admin）');
        }

        if ($normalizedUrls['frontend_url']['origin'] === $normalizedUrls['client_console_url']['origin']
            && $normalizedUrls['client_console_url']['path'] === '') {
            throw new InstallException('地址配置无效：client_console_url 与官网同源时必须带子路径（如 '.$normalizedUrls['client_console_url']['origin'].'/console）');
        }

        $schemes = array_unique(array_map(static fn (array $item): string => $item['scheme'], $normalizedUrls));
        if (count($schemes) !== 1) {
            throw new InstallException('四个公开地址必须使用同一协议（统一 HTTP 或 HTTPS），避免浏览器混合内容');
        }

        foreach (['db_database' => '数据库名', 'db_username' => '数据库用户名'] as $key => $label) {
            if ((string) $normalized[$key] === '') {
                throw new InstallException($label.'不能为空');
            }
        }
        $normalized['db_host'] = $this->normalizeDatabaseHost($normalized['db_host']);

        // 数据库名会进入 DSN 拼接（;dbname=）与 CREATE DATABASE 标识符，
        // 限定为 MySQL 标识符字符集，防止 `;` 等注入额外 DSN 参数。
        if (preg_match('/\A[a-zA-Z0-9_]{1,64}\z/', $normalized['db_database']) !== 1) {
            throw new InstallException('数据库名须为 1-64 位字母、数字或下划线');
        }

        $username = (string) $normalized['admin_username'];
        if (! preg_match('/\A[a-zA-Z][a-zA-Z0-9_]{2,31}\z/', $username)) {
            throw new InstallException('管理员用户名需以字母开头，3-32 位字母数字下划线');
        }

        $email = (string) $normalized['admin_email'];
        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new InstallException('管理员邮箱格式无效');
        }

        $password = (string) $normalized['admin_password'];
        if (strlen($password) < self::ADMIN_PASSWORD_MIN_LENGTH) {
            throw new InstallException('管理员密码长度不能少于 '.self::ADMIN_PASSWORD_MIN_LENGTH.' 位');
        }

        return $normalized;
    }

    /**
     * 基于 .env.example 生成 .env，仅替换白名单键，其余注释与默认值原样保留。
     *
     * @param  array<string, mixed>  $payload
     */
    private function writeEnvironmentFile(array $payload, string $appKey): void
    {
        $templatePath = base_path(self::ENV_TEMPLATE);
        $template = file_get_contents($templatePath);
        if ($template === false) {
            throw new InstallException('无法读取 .env 模板：'.$templatePath);
        }

        $values = [
            'APP_NAME' => (string) $payload['app_name'],
            'APP_ENV' => 'production',
            'APP_DEBUG' => 'false',
            'APP_URL' => (string) $payload['app_url'],
            'APP_KEY' => $appKey,
            'APP_PREVIOUS_KEYS' => implode(',', config('app.previous_keys', [])),
            'FRONTEND_URL' => (string) $payload['frontend_url'],
            'CLIENT_CONSOLE_URL' => (string) $payload['client_console_url'],
            'ADMIN_URL' => (string) $payload['admin_url'],
            'DB_HOST' => (string) $payload['db_host'],
            'DB_PORT' => (string) $payload['db_port'],
            'DB_DATABASE' => (string) $payload['db_database'],
            'DB_USERNAME' => (string) $payload['db_username'],
            'DB_PASSWORD' => (string) $payload['db_password'],
            'DB_URL' => '',
            'DB_SOCKET' => '',
            'REDIS_HOST' => (string) $payload['redis_host'],
            'REDIS_PORT' => (string) $payload['redis_port'],
            'REDIS_PASSWORD' => (string) $payload['redis_password'],
            'SESSION_SECURE_COOKIE' => strtolower((string) parse_url((string) $payload['app_url'], PHP_URL_SCHEME)) === 'https' ? 'true' : 'false',
            // 随机生成回调签名密钥，避免空密钥下上游回调验签失效。
            'TICKET_UPSTREAM_CALLBACK_SECRET' => Str::random(48),
            // 官网 SEO 渲染：向导已知部署路径与官网地址，显式写入本机前端产物路径，零网络依赖。
            'SEO_SITE_URL' => (string) $payload['frontend_url'],
            'SEO_FRONTEND_SHELL_URL' => $this->defaultSeoShellUrl(),
        ];

        $replaced = [];
        $lines = preg_split('/\r\n|\r|\n/', $template) ?: [];
        foreach ($lines as &$line) {
            $trimmed = ltrim($line);
            if ($trimmed === '' || str_starts_with($trimmed, '#')) {
                continue;
            }
            $equalsPosition = strpos($trimmed, '=');
            if ($equalsPosition === false) {
                continue;
            }
            $key = substr($trimmed, 0, $equalsPosition);
            if (! in_array($key, self::REPLACEABLE_KEYS, true) || isset($replaced[$key])) {
                continue;
            }
            $indent = substr($line, 0, strlen($line) - strlen($trimmed));
            $line = $indent.$key.'='.$this->formatEnvValue((string) $values[$key]);
            $replaced[$key] = true;
        }
        unset($line);

        // 模板中不存在的白名单键（理论上不会发生）追加到文件末尾。
        foreach ($values as $key => $value) {
            if (! isset($replaced[$key])) {
                $lines[] = $key.'='.$this->formatEnvValue((string) $value);
            }
        }

        $envPath = base_path('.env');
        try {
            PrivateFileWriter::write($envPath, implode(PHP_EOL, $lines).PHP_EOL);
        } catch (RuntimeException $exception) {
            throw new InstallException('写入私有 .env 失败，请检查 backend 目录权限');
        }
    }

    /**
     * 官网 index.html 模板地址：源码部署直接读同机前端构建产物。
     * backend/ 与 frontend-user-v3-www/ 在仓库里同级，故从 base_path() 上跳一层定位。
     */
    private function defaultSeoShellUrl(): string
    {
        $dist = dirname(base_path()).DIRECTORY_SEPARATOR
            .'frontend-user-v3-www'.DIRECTORY_SEPARATOR
            .'dist'.DIRECTORY_SEPARATOR.'index.html';

        return 'file://'.str_replace('\\', '/', $dist);
    }

    /**
     * 规范化公开 URL，口径对齐 backend/scripts/build_frontends.mjs：
     * 允许无路径根地址或干净的子路径地址（如 https://example.com/console），
     * 拒绝非 HTTP(S)、账号信息、查询串、锚点及非法路径段。
     *
     * @return array{scheme: string, origin: string, path: string, public: string}
     */
    private function normalizePublicUrl(string $urlKey, string $rawValue): array
    {
        $value = trim($rawValue);
        if ($value === '' || ! filter_var($value, FILTER_VALIDATE_URL)) {
            throw new InstallException('地址配置无效：'.$urlKey.' 需为完整 HTTP(S) URL（如 https://api.example.com）');
        }

        $parts = parse_url($value);
        if (! is_array($parts)) {
            throw new InstallException('地址配置无效：'.$urlKey.' 无法解析');
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        if (! in_array($scheme, ['http', 'https'], true)
            || $host === ''
            || isset($parts['user'])
            || isset($parts['pass'])
            || isset($parts['query'])
            || isset($parts['fragment'])) {
            throw new InstallException('地址配置无效：'.$urlKey.' 必须是无账号信息、无查询串的 HTTP(S) 地址');
        }

        $trimmedPath = rtrim((string) ($parts['path'] ?? ''), '/');
        if ($trimmedPath !== '' && preg_match('/\A\/[A-Za-z0-9\-_]+(\/[A-Za-z0-9\-_]+)*\z/', $trimmedPath) !== 1) {
            throw new InstallException('地址配置无效：'.$urlKey.' 路径只允许字母、数字、中划线和下划线');
        }

        $port = isset($parts['port']) ? (int) $parts['port'] : null;
        $isDefaultPort = ($scheme === 'http' && $port === 80) || ($scheme === 'https' && $port === 443);
        $origin = $scheme.'://'.$host.($port !== null && ! $isDefaultPort ? ':'.$port : '');

        return [
            'scheme' => $scheme,
            'origin' => $origin,
            'path' => $trimmedPath,
            'public' => $origin.$trimmedPath,
        ];
    }

    private function formatEnvValue(string $value): string
    {
        if (str_contains($value, "\n") || str_contains($value, "\r") || str_contains($value, "\0")) {
            throw new InstallException('环境变量值不能包含换行符或空字符');
        }

        if ($value === '') {
            return '';
        }
        // 含空格、#、引号、反斜杠或 $ 的值必须加双引号并转义，防止 dotenv 截断或变量展开。
        if (preg_match('/[\s#"\'$\\\\]/', $value) === 1) {
            return '"'.str_replace(['\\', '"', '$'], ['\\\\', '\\"', '\\$'], $value).'"';
        }

        return $value;
    }

    private function resolveAppKey(int $tableCount): string
    {
        $key = (string) config('app.key', '');
        $cipher = (string) config('app.cipher');
        if ($key === '' && $tableCount === 0) {
            return 'base64:'.base64_encode(Encrypter::generateKey($cipher));
        }

        $decoded = str_starts_with($key, 'base64:') ? base64_decode(substr($key, 7), true) : $key;
        if ($decoded === false || ! Encrypter::supported($decoded, $cipher)) {
            throw new InstallException('请配置有效的现有 APP_KEY 后再安装');
        }

        return $key;
    }

    /**
     * 让当前进程立即应用新 .env 的关键连接配置（Artisan::call 不会重读 .env）。
     *
     * @param  array<string, mixed>  $payload
     */
    private function refreshRuntimeConfig(array $payload, string $appKey): void
    {
        config()->set('database.connections.mysql.url', null);
        config()->set('database.connections.mysql.unix_socket', '');
        config()->set('database.connections.mysql.host', (string) $payload['db_host']);
        config()->set('database.connections.mysql.port', (int) $payload['db_port']);
        config()->set('database.connections.mysql.database', (string) $payload['db_database']);
        config()->set('database.connections.mysql.username', (string) $payload['db_username']);
        config()->set('database.connections.mysql.password', (string) $payload['db_password']);

        $redisPassword = (string) $payload['redis_password'] !== '' ? (string) $payload['redis_password'] : null;
        // 项目使用 default / cache / volatile 三个 Redis 连接，全部指向同一实例。
        foreach (['default', 'cache', 'volatile'] as $connection) {
            config()->set('database.redis.'.$connection.'.host', (string) $payload['redis_host']);
            config()->set('database.redis.'.$connection.'.port', (int) $payload['redis_port']);
            config()->set('database.redis.'.$connection.'.password', $redisPassword);
        }

        config()->set('app.key', $appKey);

        DB::purge('mysql');
    }

    /**
     * 同步内置角色并创建超级管理员（对齐 install_db.py 的 bootstrap 逻辑）。
     */
    private function createAdmin(string $username, string $password, string $email): void
    {
        try {
            app(BuiltinAdminRoleService::class)->sync();

            $superAdminRole = Role::query()->where('name', 'super_admin')->first();
            if (! $superAdminRole instanceof Role) {
                throw new RuntimeException('super_admin 角色不存在');
            }

            $admin = AdminUser::query()->firstOrNew(['username' => $username]);
            if ($admin->exists) {
                throw new InstallException('管理员用户名已存在：'.$username);
            }

            $admin->forceFill([
                'role_id' => (int) $superAdminRole->id,
                'nickname' => '超级管理员',
                'email' => $email,
                'password' => $password,
                'status' => 1,
            ])->save();

            if (Schema::hasTable('admin_user_roles')) {
                DB::table('admin_user_roles')->updateOrInsert(
                    [
                        'admin_user_id' => (int) $admin->id,
                        'role_id' => (int) $superAdminRole->id,
                    ],
                    []
                );
            }
        } catch (InstallException $installException) {
            throw $installException;
        } catch (Throwable $exception) {
            throw new InstallException('管理员创建失败：'.$exception->getMessage());
        }
    }

    private function clearCaches(): void
    {
        foreach (['config:clear', 'cache:clear', 'route:clear', 'view:clear'] as $command) {
            try {
                Artisan::call($command);
            } catch (Throwable) {
                // 清缓存失败不影响安装结果。
            }
        }
    }

    private function writeLock(): void
    {
        $payload = json_encode([
            'installed_at' => now()->toIso8601String(),
            'version' => (string) config('app.version', ''),
        ], JSON_UNESCAPED_UNICODE);

        try {
            $lockPath = $this->lockPath();
            $directory = realpath(dirname($lockPath));
            if ($directory === false) {
                throw new RuntimeException('无法定位安装锁目录');
            }
            PrivateFileWriter::write($directory.DIRECTORY_SEPARATOR.basename($lockPath), (string) $payload.PHP_EOL);
        } catch (RuntimeException) {
            throw new InstallException('写入安装锁失败：'.$this->lockPath());
        }
    }

    private function lockPath(): string
    {
        return storage_path('app/'.self::LOCK_FILE);
    }

    private function schemaPath(): string
    {
        return base_path(self::SCHEMA_FILE);
    }

    private function envFileWritable(): bool
    {
        $envPath = base_path('.env');

        return ! is_file($envPath) || is_writable($envPath);
    }

    private function databaseExists(PDO $pdo, string $database): bool
    {
        $statement = $pdo->prepare('SELECT COUNT(*) FROM information_schema.schemata WHERE schema_name = ?');

        return $statement->execute([$database]) && (int) $statement->fetchColumn() > 0;
    }

    /**
     * 数据库最低版本闸门。
     *
     * 达标但属兼容档（MySQL 5.7.x）时返回警示文案供安装日志展示；8.0+ / MariaDB 10.3+
     * 返回 null；不达标直接抛 InstallException——此前没有任何版本探测，过低版本会在
     * 安装向导一路绿灯，直到运行期才在个别页面炸出 SQL 语法错误，极难排查。
     *
     * 下限依据（本仓实测）：5.7.8 起才有 json 类型（基线 58 个 json 列）与虚拟生成列上的
     * 唯一索引（ticket_delivery_rules.supplier_scope_key）；MariaDB 取 Laravel 12 官方
     * 支持矩阵的 10.3。版本串解析不出来时保守放行，不因未知发行版误拦。
     */
    private function assertSupportedDatabaseVersion(PDO $pdo): ?string
    {
        return $this->checkDatabaseVersionString((string) $pdo->query('SELECT VERSION()')->fetchColumn());
    }

    /**
     * 版本串判定（与 PDO 取值解耦，便于直接对各发行版版本串做单测）。
     */
    private function checkDatabaseVersionString(string $raw): ?string
    {
        $isMariaDb = stripos($raw, 'mariadb') !== false;

        // MariaDB 10.x 会在握手包版本串前加 `5.5.5-` 假前缀（老客户端按字符串比大小会把
        // 10.0 判成比 5.5 小），11.0 起取消。`SELECT VERSION()` 通常不带该前缀，但经
        // ProxySQL/MaxScale 等代理、或改用 PDO::ATTR_SERVER_VERSION 取值时会带上；
        // 若直接取第一个版本号会把 10.3 误读成 5.5.5 而拒绝安装，故先剥前缀再解析。
        $candidate = $isMariaDb ? preg_replace('/^5\.5\.5-/', '', $raw) : $raw;

        if (! preg_match('/(\d+\.\d+(?:\.\d+)?)/', (string) $candidate, $matches)) {
            return null;
        }
        $version = $matches[1];

        if ($isMariaDb) {
            if (version_compare($version, '10.3', '<')) {
                throw new InstallException(sprintf('MariaDB 版本过低（当前 %s）：最低需要 10.3。', $raw));
            }

            return null;
        }

        if (version_compare($version, '5.7.8', '<')) {
            throw new InstallException(sprintf('MySQL 版本过低（当前 %s）：最低需要 5.7.8，推荐 8.0+。', $raw));
        }
        if (version_compare($version, '8.0.0', '<')) {
            return sprintf(
                'MySQL %s：兼容支持档（5.7 已停止官方维护，建议尽快升级到 8.0+）。'
                .'强烈建议在 my.cnf 设置 explicit_defaults_for_timestamp=ON：'
                .'5.7 默认 OFF 时首个无显式默认值的 timestamp 列会被隐式附加 '
                .'ON UPDATE CURRENT_TIMESTAMP，与 8.0 行为不一致。',
                $raw
            );
        }

        return null;
    }

    private function normalizeDatabaseHost(string $host): string
    {
        $host = trim($host) ?: '127.0.0.1';
        $ip = str_starts_with($host, '[') && str_ends_with($host, ']') ? substr($host, 1, -1) : $host;
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
            return $ip;
        }
        if (preg_match('/\A[a-zA-Z0-9_.-]+\z/', $host) !== 1) {
            throw new InstallException('数据库主机须为主机名或 IP 地址');
        }

        return $host;
    }

    private function makePdo(string $host, int $port, string $database, string $username, string $password): PDO
    {
        $dsn = sprintf(
            'mysql:host=%s;port=%d%s;charset=utf8mb4',
            $this->normalizeDatabaseHost($host),
            $port,
            $database !== '' ? ';dbname='.$database : ''
        );

        return new PDO($dsn, $username, $password, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_TIMEOUT => 5,
        ]);
    }
}

<?php

declare(strict_types=1);

return [
    /*
    |--------------------------------------------------------------------------
    | 静态 OPcache 威胁库路径（亚微秒 O(1) 查找，0 SQL / 0 Redis RTT）
    |--------------------------------------------------------------------------
    |
    | 沿用生产实战方案：通过 Artisan 命令把离线/开源黑名单编译为 PHP 静态数组文件，
    | 请求热路径直接命中 PHP OPcache 共享内存。
    |
    */
    'email_ban_feed_path' => env('SECURITY_EMAIL_BAN_FEED_PATH', base_path('bootstrap/cache/banned_emails_feeds.php')),
    'ip_ban_feed_path' => env('SECURITY_IP_BAN_FEED_PATH', base_path('bootstrap/cache/dangerous_ips_feeds.php')),

    /*
    |--------------------------------------------------------------------------
    | 邮箱黑名单策略配置
    |--------------------------------------------------------------------------
    */
    'email_ban' => [
        // 同一 IP 在窗口内连续使用黑名单邮箱触发尝试的自动封禁阈值
        'auto_ban_ip_enabled' => (bool) env('SECURITY_EMAIL_BAN_AUTO_BAN_IP', true),
        'auto_ban_ip_threshold' => (int) env('SECURITY_EMAIL_BAN_AUTO_BAN_THRESHOLD', 5),
        'auto_ban_ip_window_seconds' => (int) env('SECURITY_EMAIL_BAN_AUTO_BAN_WINDOW', 600),
        'auto_ban_ip_duration_seconds' => (int) env('SECURITY_EMAIL_BAN_AUTO_BAN_DURATION', 86400),
    ],

    /*
    |--------------------------------------------------------------------------
    | 高性能危险 IP 拦截中间件配置
    |--------------------------------------------------------------------------
    */
    'ip_block' => [
        'enabled' => (bool) env('SECURITY_IP_BLOCK_ENABLED', true),
        // 上线灰度可设为 true：仅记录告警日志不拦截
        'observe_only' => (bool) env('SECURITY_IP_BLOCK_OBSERVE_ONLY', false),
        'log_hits' => (bool) env('SECURITY_IP_BLOCK_LOG_HITS', true),
        // 管理员防自锁静态白名单（逗号分隔，支持单 IP 与 CIDR）
        'allowlist' => array_values(array_filter(array_map(
            static fn (string $item): string => trim($item),
            explode(',', (string) env('SECURITY_IP_ALLOWLIST', '127.0.0.1,::1'))
        ))),
        // 探活与必要外部回调可按需豁免，防止误封网关出口 IP
        'except' => [
            'api/health',
            'api/ready',
        ],
        // WAF 命中高危/严重规则后自动晋升临时封禁
        'waf_auto_ban_enabled' => (bool) env('SECURITY_WAF_AUTO_BAN_ENABLED', true),
        'waf_auto_ban_threshold' => (int) env('SECURITY_WAF_AUTO_BAN_THRESHOLD', 3),
        'waf_auto_ban_window_seconds' => (int) env('SECURITY_WAF_AUTO_BAN_WINDOW', 600),
        'waf_auto_ban_duration_seconds' => (int) env('SECURITY_WAF_AUTO_BAN_DURATION', 86400),
    ],

    /*
    |--------------------------------------------------------------------------
    | 边缘 WAF 异步回推联动（SafeLine 雷池 / Cloudflare IP Lists）
    |--------------------------------------------------------------------------
    |
    | 遵守密钥空值即拒绝原则：任一必要凭据为空时拒绝发起同步调用，绝不降级。
    |
    */
    'edge_sync' => [
        'timeout_seconds' => (int) env('SECURITY_EDGE_SYNC_TIMEOUT', 5),
        'safeline' => [
            'enabled' => (bool) env('SAFELINE_SYNC_ENABLED', false),
            'api_base' => rtrim(trim((string) env('SAFELINE_API_BASE', '')), '/'),
            'api_token' => trim((string) env('SAFELINE_API_TOKEN', '')),
            'ip_group_id' => (int) env('SAFELINE_IP_GROUP_ID', 0),
            'verify_tls' => (bool) env('SAFELINE_VERIFY_TLS', true),
        ],
        'cloudflare' => [
            'enabled' => (bool) env('CLOUDFLARE_IP_SYNC_ENABLED', false),
            'account_id' => trim((string) env('CLOUDFLARE_ACCOUNT_ID', '')),
            'ip_list_id' => trim((string) env('CLOUDFLARE_IP_LIST_ID', '')),
            'api_token' => trim((string) env('CLOUDFLARE_API_TOKEN', '')),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | 管理后台访问与账号创建加固（可选，默认保持通用兼容）
    |--------------------------------------------------------------------------
    |
    | - allowed_ips：逗号或空白分隔的 IP/CIDR 白名单；留空表示不限制。配置后，
    |   整个 api/v2/admin 路由组（含登录、会话探测与全部管理端 API）在 PHP 层强制校验。
    | - lock_staff_creation：设为 true 时禁止通过管理端 API 创建新管理员账号，
    |   适用于单管理员或冻结后台账号变更的高安全场景。
    |
    */
    'admin_access' => [
        'enforce_ip_allowlist' => filter_var(
            env('SECURITY_ADMIN_IP_ALLOWLIST_ENFORCE', false),
            FILTER_VALIDATE_BOOLEAN,
            FILTER_NULL_ON_FAILURE
        ) ?? false,
        'allowed_ips' => array_values(array_filter(array_map(
            static fn (string $item): string => trim($item),
            preg_split('/[\s,]+/', (string) env('SECURITY_ADMIN_ALLOWED_IPS', '')) ?: []
        ), static fn (string $item): bool => $item !== '')),
        'allowed_usernames' => array_values(array_filter(array_map(
            static fn (string $item): string => mb_strtolower(trim($item)),
            preg_split('/[\s,]+/', (string) env('SECURITY_ADMIN_ALLOWED_USERNAMES', '')) ?: []
        ), static fn (string $item): bool => $item !== '')),
        'lock_staff_creation' => filter_var(
            env('SECURITY_ADMIN_LOCK_STAFF_CREATION', false),
            FILTER_VALIDATE_BOOLEAN,
            FILTER_NULL_ON_FAILURE
        ) ?? false,
    ],

    /*
    |--------------------------------------------------------------------------
    | 旧站迁移密码平滑升级（仅限普通客户登录，管理员始终强制 bcrypt）
    |--------------------------------------------------------------------------
    |
    | 留空表示关闭；填入智简魔方旧站 database.authcode 后，支持老客户以原密码登录
    | 并在同一事务内自动重哈希为 bcrypt，过渡期结束后清空即可彻底关闭。
    |
    */
    'legacy_password' => [
        'zjmf_authcode' => (string) env('ZJMF_LEGACY_PASSWORD_AUTHCODE', ''),
    ],
];

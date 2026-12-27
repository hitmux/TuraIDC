<?php

/*
|--------------------------------------------------------------------------
| IDC 业务配置
|--------------------------------------------------------------------------
*/

return [
    // 站点名称
    'site_name' => env('IDC_SITE_NAME', '图拉云'),

    // 订单自动取消时间（分钟）
    'order_auto_cancel_minutes' => 30,

    // 账单逾期宽限天数
    'invoice_overdue_grace_days' => 3,

    // 服务暂停后自动终止天数
    'service_terminate_days' => 30,

    // 自动续费提前天数（到期前 N 天自动扣款）
    'auto_renew_days_before' => 3,

    // 计费周期映射（天数）
    'billing_cycle_days' => [
        'monthly' => 30,
        'quarterly' => 90,
        'semi' => 180,
        'yearly' => 365,
        'biennial' => 730,
        'triennial' => 1095,
    ],

    // 支持的支付网关
    'payment_gateways' => [
        'balance' => '余额支付',
        'alipay' => '支付宝',
        'wechat' => '微信支付',
    ],
    // 实名认证配置
    'verification' => [
        'api' => env('VERIFICATION_API', ''),
        'key' => env('VERIFICATION_KEY', ''),
        'biz_code' => env('VERIFICATION_BIZ_CODE', 'FACE'),
        'api_endpoint' => env('VERIFICATION_API_ENDPOINT', 'https://idc.stay33.cn/realname/certapi.php'),
        'free_attempts' => env('VERIFICATION_FREE_ATTEMPTS', 3), // 单用户免费认证次数
        'retry_fee' => env('VERIFICATION_RETRY_FEE', 2.00), // 失败后再次认证费用（元）
    ],

    // 主机面板接口
    'hosting_panel_api' => [
        // 部分上游会基于 User-Agent 对既有面板流量做兼容放行，这里保留旧版请求头作为默认值。
        'user_agent' => 'mozilla/5.0 (compatible; msie 5.01; windows nt 5.0)',
        'ssl_verify' => env('HOSTING_PANEL_API_SSL_VERIFY', env('APP_ENV') !== 'local'),
        'ca_bundle' => env('HOSTING_PANEL_API_CA_BUNDLE', ''),
        'allowed_hosts' => env('HOSTING_PANEL_API_ALLOWED_HOSTS', ''),
        'jwt_cache_store' => env('HOSTING_PANEL_API_JWT_CACHE_STORE', 'redis'),
        'dns_resolver_timeout' => (int) env('HOSTING_PANEL_API_DNS_TIMEOUT', 3),
        'connect_timeout' => (int) env('HOSTING_PANEL_API_CONNECT_TIMEOUT', 15),
        'timeout' => 900,
    ],

    // 短信配置
    'sms' => [
        'api_endpoint' => env('SMS_API_ENDPOINT', 'https://dypnsapi.aliyuncs.com/'),
    ],

    // GeeTest 行为验证
    'geetest' => [
        'enabled' => env('GEETEST_ENABLED', false),
        'captcha_id' => env('GEETEST_CAPTCHA_ID', ''),
        'captcha_key' => env('GEETEST_CAPTCHA_KEY', ''),
    ],

    'vnc_relay' => [
        'host' => env('VNC_RELAY_HOST', '127.0.0.1'),
        'port' => (int) env('VNC_RELAY_PORT', 8100),
        'path' => env('VNC_RELAY_PATH', '/ws/vnc'),
        'ssl_verify' => env('VNC_RELAY_SSL_VERIFY', env('APP_ENV') !== 'local'),
        'ca_bundle' => env('VNC_RELAY_CA_BUNDLE', ''),
        'connect_timeout' => (int) env('VNC_RELAY_CONNECT_TIMEOUT', 10),
        // 本地联调常在代理 fake-ip 环境（Clash TUN 等）运行，任意域名统一解析为
        // 198.18/15 与 fc00::/7 ULA 假地址，SSRF 内网段拦截会误杀合法 VNC 上游，
        // 且本地 Relay 仅监听 127.0.0.1 内网端口。默认本地跳过校验、生产保持严格，
        // 可用 VNC_RELAY_ALLOW_PRIVATE_UPSTREAM 显式覆盖（生产不建议开启）。
        'allow_private_upstream' => (bool) env('VNC_RELAY_ALLOW_PRIVATE_UPSTREAM', env('APP_ENV') === 'local'),
    ],

    // 同仓 Go 模块化子系统（turaidc-edge）内部控制面通信配置
    'internal_subsystem' => [
        // 留空时一律 fail-closed（返回 503 拒服），绝不降级为空密钥计算 HMAC
        'secret' => trim((string) env('INTERNAL_SUBSYSTEM_SECRET', '')),
        'max_skew_seconds' => (int) env('INTERNAL_SUBSYSTEM_MAX_SKEW_SECONDS', 60),
        'allowed_ips' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('INTERNAL_SUBSYSTEM_ALLOWED_IPS', '127.0.0.1,::1')),
        ))),
    ],

    // 同仓 Go 安全出站与并发扇出边车（turaidc-edge egress-gateway）
    'egress_gateway' => [
        'enabled' => (bool) env('EGRESS_GATEWAY_ENABLED', false),
        'base_url' => trim((string) env('EGRESS_GATEWAY_BASE_URL', 'http://127.0.0.1:8110')),
        'timeout' => (int) env('EGRESS_GATEWAY_TIMEOUT', 30),
        'max_concurrency' => (int) env('EGRESS_GATEWAY_MAX_CONCURRENCY', 32),
    ],

    // 官网 SEO 动态渲染（Laravel 生成完整 HTML，解决 SPA 无 SEO 问题）
    'seo' => [
        // 前端构建产物 shell（index.html）地址。
        // 默认直接读同机构建产物，零网络依赖，也不依赖官网站点自身在线
        // （file:// 方式，前端重建后按 mtime 立即生效）。
        // 显式配置非空 SEO_FRONTEND_SHELL_URL 始终优先；缺失或留空时均回退本地同机构建产物。
        // 本地联调或分机部署可指向 http(s) 地址。
        'frontend_shell_url' => trim((string) env('SEO_FRONTEND_SHELL_URL', '')) !== ''
            ? trim((string) env('SEO_FRONTEND_SHELL_URL', ''))
            : 'file://'.base_path('../frontend-user-v3-www/dist/index.html'),
        // shell 模板缓存秒数（构建产物 hash 变化后最长延迟该时长生效）
        'shell_cache_ttl' => (int) env('SEO_SHELL_CACHE_TTL', 600),
        'frontend_cookie_domain' => (string) env('CLIENT_SESSION_COOKIE_DOMAIN', ''),
        // 整页渲染结果缓存秒数（内容版本变化会自动失效，见 ContentPublishedCacheVersion）
        'cache_ttl' => (int) env('SEO_CACHE_TTL', 300),
        // 站点公开地址，用于 canonical / sitemap / JSON-LD。
        // 回退链 SEO_SITE_URL → FRONTEND_URL → APP_URL：双域名部署下 APP_URL 是 API 域名，
        // 把全站规范化到 API 域名是错的，因此优先取官网域名 FRONTEND_URL；两者都未配置时留空，
        // 由部署方显式设置 SEO_SITE_URL（留空会让 sitemap/canonical 退化为相对路径，必须配置）。
        'site_url' => env('SEO_SITE_URL', (string) (env('FRONTEND_URL', env('APP_URL', '')))),
        // IndexNow 的密钥/接口/批量配置不在这里：它属于 SEO 插件（plugins/addons/seo），
        // 由管理端插件配置页维护，避免同一份密钥出现两个真源。
    ],

];

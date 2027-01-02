<?php

declare(strict_types=1);

namespace App\Services\System;

use App\Exceptions\BusinessException;
use App\Http\Requests\Admin\V2\Setting\UpdateSettingsRequest;
use App\Models\AdminUser;
use App\Models\Setting;
use App\Models\SystemSetting;
use App\Models\ThirdProductGroup;
use App\Support\AdminPermissions;
use App\Support\AutomationScheduleExpression;
use App\Support\ContentPublishedCacheVersion;
use App\Support\EmailCanonicalizer;
use App\Support\ProductProvisionHostname;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class SettingService
{
    /** 账户策略（实名 / 手机号 / 邮箱是否强制）所用设置分组 */
    public const ACCOUNT_POLICY_GROUP = 'account';

    /** 安全准入策略（邮箱后缀白名单 / 别名拦截等）所用设置分组 */
    public const SECURITY_ACCESS_GROUP = 'security';

    public const GENERIC_OPERATION_READ = 'read';

    public const GENERIC_OPERATION_WRITE = 'write';

    public const GENERIC_OPERATION_SECRET = 'secret';

    /**
     * 已有专用控制器与独立权限边界的配置分组：
     * 禁止经由通用 /v2/admin/settings（列表/保存/密钥读取）访问，防止权限绕过。
     *
     * @var list<string>
     */
    public const DEDICATED_SETTING_GROUPS = [
        'ticket_upstream',
        'ticket_pre_reply',
        'open_api',
        'ai',
    ];

    /**
     * 通用 /v2/admin/settings 接口允许访问的分组与对应域权限映射（fail-closed：未登记分组一律 403）。
     *
     * @var array<string, array{read: string, write: string, secret: string}>
     */
    public const GROUP_PERMISSION_MAP = [
        'basic' => [
            self::GENERIC_OPERATION_READ => AdminPermissions::SETTINGS_VIEW,
            self::GENERIC_OPERATION_WRITE => AdminPermissions::SETTINGS_MANAGE,
            self::GENERIC_OPERATION_SECRET => AdminPermissions::SETTINGS_SECRET_REVEAL,
        ],
        'system' => [
            self::GENERIC_OPERATION_READ => AdminPermissions::SETTINGS_VIEW,
            self::GENERIC_OPERATION_WRITE => AdminPermissions::SETTINGS_MANAGE,
            self::GENERIC_OPERATION_SECRET => AdminPermissions::SETTINGS_SECRET_REVEAL,
        ],
        'notification' => [
            self::GENERIC_OPERATION_READ => AdminPermissions::SETTINGS_VIEW,
            self::GENERIC_OPERATION_WRITE => AdminPermissions::SETTINGS_MANAGE,
            self::GENERIC_OPERATION_SECRET => AdminPermissions::SETTINGS_SECRET_REVEAL,
        ],
        'automation' => [
            self::GENERIC_OPERATION_READ => AdminPermissions::SETTINGS_VIEW,
            self::GENERIC_OPERATION_WRITE => AdminPermissions::SETTINGS_MANAGE,
            self::GENERIC_OPERATION_SECRET => AdminPermissions::SETTINGS_SECRET_REVEAL,
        ],
        'account' => [
            self::GENERIC_OPERATION_READ => AdminPermissions::SETTINGS_VIEW,
            self::GENERIC_OPERATION_WRITE => AdminPermissions::SETTINGS_MANAGE,
            self::GENERIC_OPERATION_SECRET => AdminPermissions::SETTINGS_SECRET_REVEAL,
        ],
        'referral' => [
            self::GENERIC_OPERATION_READ => AdminPermissions::SETTINGS_VIEW,
            self::GENERIC_OPERATION_WRITE => AdminPermissions::SETTINGS_MANAGE,
            self::GENERIC_OPERATION_SECRET => AdminPermissions::SETTINGS_SECRET_REVEAL,
        ],
        'finance' => [
            self::GENERIC_OPERATION_READ => AdminPermissions::SETTINGS_VIEW,
            self::GENERIC_OPERATION_WRITE => AdminPermissions::SETTINGS_MANAGE,
            self::GENERIC_OPERATION_SECRET => AdminPermissions::SETTINGS_SECRET_REVEAL,
        ],
        'security' => [
            self::GENERIC_OPERATION_READ => AdminPermissions::SETTINGS_VIEW,
            self::GENERIC_OPERATION_WRITE => AdminPermissions::SETTINGS_MANAGE,
            self::GENERIC_OPERATION_SECRET => AdminPermissions::SETTINGS_SECRET_REVEAL,
        ],
        'log_archive' => [
            self::GENERIC_OPERATION_READ => AdminPermissions::SETTINGS_VIEW,
            self::GENERIC_OPERATION_WRITE => AdminPermissions::SETTINGS_MANAGE,
            self::GENERIC_OPERATION_SECRET => AdminPermissions::SETTINGS_SECRET_REVEAL,
        ],
        'home_hero' => [
            self::GENERIC_OPERATION_READ => AdminPermissions::SETTINGS_VIEW,
            self::GENERIC_OPERATION_WRITE => AdminPermissions::SETTINGS_MANAGE,
            self::GENERIC_OPERATION_SECRET => AdminPermissions::SETTINGS_SECRET_REVEAL,
        ],
        'traffic_package' => [
            self::GENERIC_OPERATION_READ => AdminPermissions::SETTINGS_VIEW,
            self::GENERIC_OPERATION_WRITE => AdminPermissions::SETTINGS_MANAGE,
            self::GENERIC_OPERATION_SECRET => AdminPermissions::SETTINGS_SECRET_REVEAL,
        ],
        'traffic_package_catalog' => [
            self::GENERIC_OPERATION_READ => AdminPermissions::PRODUCT_LIST,
            self::GENERIC_OPERATION_WRITE => AdminPermissions::PRODUCT_MANAGE,
            self::GENERIC_OPERATION_SECRET => AdminPermissions::SETTINGS_SECRET_REVEAL,
        ],
        'product' => [
            self::GENERIC_OPERATION_READ => AdminPermissions::PRODUCT_LIST,
            self::GENERIC_OPERATION_WRITE => AdminPermissions::PRODUCT_MANAGE,
            self::GENERIC_OPERATION_SECRET => AdminPermissions::SETTINGS_SECRET_REVEAL,
        ],
        'product_display' => [
            self::GENERIC_OPERATION_READ => AdminPermissions::SETTINGS_VIEW,
            self::GENERIC_OPERATION_WRITE => AdminPermissions::SETTINGS_MANAGE,
            self::GENERIC_OPERATION_SECRET => AdminPermissions::SETTINGS_SECRET_REVEAL,
        ],
        'content' => [
            self::GENERIC_OPERATION_READ => AdminPermissions::CONTENT_LIST,
            self::GENERIC_OPERATION_WRITE => AdminPermissions::CONTENT_MANAGE,
            self::GENERIC_OPERATION_SECRET => AdminPermissions::SETTINGS_SECRET_REVEAL,
        ],
    ];

    public const REFERRAL_COOKIE_TTL_KEY = 'cookie_ttl_days';

    public const DEFAULT_REFERRAL_COOKIE_TTL_DAYS = 30;

    public const MAX_REFERRAL_COOKIE_TTL_DAYS = 365;

    private const FIXED_RENEW_NOTICE_DAYS = [7, 3, 1];

    private const LOG_ARCHIVE_SETTING_KEYS = [
        'retention_days',
        'file_retention_days',
        'pt_archiver_binary',
        'pt_archiver_defaults_file',
        'concurrency',
        'batch_size',
        'sleep_seconds',
    ];

    /** 仅允许服务端配置文件/环境变量控制的归档执行路径，禁止经后台 Web/DB 覆盖 */
    private const LOG_ARCHIVE_SERVER_ONLY_KEYS = [
        'pt_archiver_binary',
        'pt_archiver_defaults_file',
    ];

    private const PLUGIN_OWNED_SETTING_GROUPS = [
        'message_limit',
    ];

    private const PLUGIN_SETTING_KEYS = [
        'system' => [
            'captcha_enabled',
            'captcha_driver',
            'geetest_enabled',
            'geetest_captcha_id',
            'geetest_captcha_key',
        ],
        'payment' => [
            'alipay_enabled',
            'alipay_name',
            'alipay_app_id',
            'alipay_private_key',
            'alipay_public_key',
        ],
        'notification' => [
            'email_host',
            'email_port',
            'email_username',
            'email_password',
            'email_from_name',
            'email_encryption',
            'email_timeout_seconds',
            'sms_driver',
            'sms_provider',
            'sms_access_key',
            'sms_secret_key',
            'sms_sign_name',
            'sms_template_code',
        ],
        'verification' => [
            'verification_driver',
            'verification_api',
            'verification_key',
            'verification_biz_code',
            'free_attempts',
            'retry_fee',
        ],
    ];

    public static function defaultTrafficPackageConfig(): array
    {
        return [
            'traffic_package_enabled' => true,
            'traffic_package_display_threshold_percent' => 0,
            'traffic_package_button_text' => '购买流量包',
            'traffic_package_option_field' => 'flow_limit',
            'traffic_package_option_keyword' => '流量',
            'traffic_package_allow_choice_mode' => true,
            'traffic_package_allow_quantity_mode' => true,
        ];
    }

    /**
     * 账户策略：是否强制实名、强制绑定手机号、强制绑定邮箱。
     *
     * 默认全部关闭。默认关闭而不是默认打开，是因为存量站点里存在大量未实名/无手机的老用户：
     * 升级后一上线就开始拦人，等于把运营策略变更做成一次事故。
     *
     * @return array{require_verification: bool, require_phone: bool, require_email: bool}
     */
    public static function defaultAccountPolicyConfig(): array
    {
        return [
            'require_verification' => false,
            'require_phone' => false,
            'require_email' => false,
        ];
    }

    /**
     * @return array{require_verification: bool, require_phone: bool, require_email: bool}
     */
    public function getAccountPolicyConfig(): array
    {
        $defaults = self::defaultAccountPolicyConfig();

        return [
            'require_verification' => $this->getBool(self::ACCOUNT_POLICY_GROUP, 'require_verification', $defaults['require_verification']),
            'require_phone' => $this->getBool(self::ACCOUNT_POLICY_GROUP, 'require_phone', $defaults['require_phone']),
            'require_email' => $this->getBool(self::ACCOUNT_POLICY_GROUP, 'require_email', $defaults['require_email']),
        ];
    }

    /**
     * 邮箱准入策略默认值（默认关闭白名单，避免存量站点升级后意外拦截）。
     *
     * @return array{
     *     email_domain_whitelist_enabled: bool,
     *     email_domain_whitelist: list<string>,
     *     email_block_plus_alias: bool,
     *     email_block_gmail_dots: bool
     * }
     */
    public static function defaultEmailAccessPolicyConfig(): array
    {
        return [
            'email_domain_whitelist_enabled' => false,
            'email_domain_whitelist' => ['qq.com', '163.com', 'gmail.com', '126.com', 'yeah.net', 'sina.com', '139.com'],
            'email_block_plus_alias' => true,
            'email_block_gmail_dots' => true,
        ];
    }

    /**
     * @return array{
     *     email_domain_whitelist_enabled: bool,
     *     email_domain_whitelist: list<string>,
     *     email_block_plus_alias: bool,
     *     email_block_gmail_dots: bool
     * }
     */
    public function getEmailAccessPolicyConfig(): array
    {
        $defaults = self::defaultEmailAccessPolicyConfig();
        $values = Setting::getRequiredGroupValues(self::SECURITY_ACCESS_GROUP, $defaults);

        return [
            'email_domain_whitelist_enabled' => in_array($values['email_domain_whitelist_enabled'], [true, 1, '1', 'true', 'on'], true),
            'email_domain_whitelist' => $this->parseDomainList($values['email_domain_whitelist']),
            'email_block_plus_alias' => in_array($values['email_block_plus_alias'], [true, 1, '1', 'true', 'on'], true),
            'email_block_gmail_dots' => in_array($values['email_block_gmail_dots'], [true, 1, '1', 'true', 'on'], true),
        ];
    }

    /**
     * 注册期 FFraud（https://ffraud.com/docs）IP + 邮箱信誉风控配置。
     *
     * 默认值来自 config/security_access.php（环境变量），后台安全策略设置存在时覆盖默认值。
     *
     * @return array<string, mixed>
     */
    public function getFfraudConfig(): array
    {
        $base = (array) config('security_access.ffraud', []);
        $defaults = [
            'ffraud_enabled' => (bool) ($base['enabled'] ?? false),
            'ffraud_api_base' => rtrim(trim((string) ($base['api_base'] ?? 'https://api.ffraud.com')), '/'),
            'ffraud_api_key' => trim((string) ($base['api_key'] ?? '')),
            'ffraud_timeout_seconds' => (int) ($base['timeout_seconds'] ?? 5),
            'ffraud_cache_ttl_ip_seconds' => (int) ($base['cache_ttl_ip_seconds'] ?? 600),
            'ffraud_cache_ttl_email_seconds' => (int) ($base['cache_ttl_email_seconds'] ?? 1800),
            'ffraud_fail_mode' => strtolower(trim((string) ($base['fail_mode'] ?? 'open'))),
            'ffraud_check_ip' => (bool) ($base['check_ip'] ?? true),
            'ffraud_check_email' => (bool) ($base['check_email'] ?? true),
            'ffraud_ip_max_fraud_score' => (int) ($base['ip_max_fraud_score'] ?? 85),
            'ffraud_ip_block_tor' => (bool) ($base['ip_block_tor'] ?? true),
            'ffraud_ip_block_proxy' => (bool) ($base['ip_block_proxy'] ?? true),
            'ffraud_ip_block_vpn' => (bool) ($base['ip_block_vpn'] ?? false),
            'ffraud_ip_block_hosting' => (bool) ($base['ip_block_hosting'] ?? false),
            'ffraud_ip_block_abuser' => (bool) ($base['ip_block_abuser'] ?? true),
            'ffraud_email_block_disposable' => (bool) ($base['email_block_disposable'] ?? true),
            'ffraud_email_block_alias' => (bool) ($base['email_block_alias'] ?? true),
            'ffraud_email_block_spammer' => (bool) ($base['email_block_spammer'] ?? true),
            'ffraud_email_block_role' => (bool) ($base['email_block_role'] ?? false),
        ];

        $stored = Setting::getGroupValues(self::SECURITY_ACCESS_GROUP);
        $pick = static fn (string $key): mixed => array_key_exists($key, $stored) ? $stored[$key] : $defaults[$key];
        $asBool = static fn (mixed $value, bool $fallback): bool => is_bool($value)
            ? $value
            : (filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? $fallback);

        $failMode = strtolower(trim((string) $pick('ffraud_fail_mode')));
        if (! in_array($failMode, ['open', 'closed'], true)) {
            $failMode = 'open';
        }

        $apiKey = trim((string) $pick('ffraud_api_key'));

        return [
            'enabled' => $asBool($pick('ffraud_enabled'), $defaults['ffraud_enabled']),
            // api_base 仅由服务端环境变量/配置决定，禁止被可写数据库设置覆盖导致 API Key 外泄至第三方域名
            'api_base' => $defaults['ffraud_api_base'] !== '' ? $defaults['ffraud_api_base'] : 'https://api.ffraud.com',
            'api_key' => $apiKey,
            'timeout_seconds' => max(2, min(15, (int) $pick('ffraud_timeout_seconds'))),
            'cache_ttl_ip_seconds' => max(30, min(86400, (int) $pick('ffraud_cache_ttl_ip_seconds'))),
            'cache_ttl_email_seconds' => max(30, min(86400, (int) $pick('ffraud_cache_ttl_email_seconds'))),
            'fail_mode' => $failMode,
            'check_ip' => $asBool($pick('ffraud_check_ip'), $defaults['ffraud_check_ip']),
            'check_email' => $asBool($pick('ffraud_check_email'), $defaults['ffraud_check_email']),
            'ip_max_fraud_score' => max(1, min(100, (int) $pick('ffraud_ip_max_fraud_score'))),
            'ip_block_tor' => $asBool($pick('ffraud_ip_block_tor'), $defaults['ffraud_ip_block_tor']),
            'ip_block_proxy' => $asBool($pick('ffraud_ip_block_proxy'), $defaults['ffraud_ip_block_proxy']),
            'ip_block_vpn' => $asBool($pick('ffraud_ip_block_vpn'), $defaults['ffraud_ip_block_vpn']),
            'ip_block_hosting' => $asBool($pick('ffraud_ip_block_hosting'), $defaults['ffraud_ip_block_hosting']),
            'ip_block_abuser' => $asBool($pick('ffraud_ip_block_abuser'), $defaults['ffraud_ip_block_abuser']),
            'email_block_disposable' => $asBool($pick('ffraud_email_block_disposable'), $defaults['ffraud_email_block_disposable']),
            'email_block_alias' => $asBool($pick('ffraud_email_block_alias'), $defaults['ffraud_email_block_alias']),
            'email_block_spammer' => $asBool($pick('ffraud_email_block_spammer'), $defaults['ffraud_email_block_spammer']),
            'email_block_role' => $asBool($pick('ffraud_email_block_role'), $defaults['ffraud_email_block_role']),
        ];
    }

    /**
     * @return list<string>
     */
    private function parseDomainList(mixed $raw): array
    {
        $items = [];
        if (is_array($raw)) {
            $items = $raw;
        } elseif (is_string($raw)) {
            $trimmed = trim($raw);
            if ($trimmed !== '' && str_starts_with($trimmed, '[')) {
                $decoded = json_decode($trimmed, true);
                if (is_array($decoded)) {
                    $items = $decoded;
                }
            } else {
                $items = preg_split('/[\s,;\n\r、]+/u', $trimmed) ?: [];
            }
        }

        $normalized = [];
        foreach ($items as $item) {
            $domain = EmailCanonicalizer::normalizeDomain(is_scalar($item) ? (string) $item : null);
            if ($domain !== null) {
                $normalized[$domain] = true;
            }
        }

        return array_keys($normalized);
    }

    public function getReferralCookieTtlDays(): int
    {
        return $this->getInt(
            'referral',
            self::REFERRAL_COOKIE_TTL_KEY,
            self::DEFAULT_REFERRAL_COOKIE_TTL_DAYS,
            0,
            self::MAX_REFERRAL_COOKIE_TTL_DAYS,
        );
    }

    public static function defaultAutomationConfig(): array
    {
        return [
            'expire_suspend_enabled' => true,
            'expire_suspend_after_days' => 0,
            'expire_suspend_notify_enabled' => true,
            'expire_unsuspend_notify_enabled' => true,
            'expire_terminate_enabled' => false,
            'expire_terminate_after_days' => 7,
            'service_lifecycle_schedule_mode' => AutomationScheduleExpression::MODE_EVERY_FIFTEEN_MINUTES,
            'service_lifecycle_schedule_time' => '00:00:00',
            'renew_notice_enabled' => true,
            'renew_notice_days_before' => self::FIXED_RENEW_NOTICE_DAYS,
            'renew_create_invoice_enabled' => true,
            'invoice_unpaid_reminder_enabled' => true,
            'invoice_unpaid_before_due_days' => 1,
            'invoice_overdue_reminder_days' => [1, 3, 5],
            'invoice_overdue_after_days' => 0,
            'billing_maintenance_schedule_mode' => AutomationScheduleExpression::MODE_HOURLY,
            'billing_maintenance_schedule_time' => '00:00:00',
            'ticket_auto_close_enabled' => true,
            'ticket_auto_close_after_hours' => 48,
            'ticket_auto_close_schedule_mode' => AutomationScheduleExpression::MODE_HOURLY,
            'ticket_auto_close_schedule_time' => '00:00:00',
            'pending_order_cleanup_enabled' => true,
            'pending_order_cleanup_after_hours' => 1,
            'pending_recharge_cleanup_enabled' => true,
            'pending_recharge_cleanup_after_days' => 3,
            'order_cleanup_schedule_mode' => AutomationScheduleExpression::MODE_EVERY_FIFTEEN_MINUTES,
            'order_cleanup_schedule_time' => '00:00:00',
            'product_description_sync_schedule_mode' => AutomationScheduleExpression::MODE_DAILY,
            'product_description_sync_schedule_time' => '03:45:00',
            'supplier_low_balance_alert_repeat_hours' => 24,
            'supplier_balance_log_retention_days' => 30,
        ];
    }

    /**
     * @return array{retention_days: int, file_retention_days: int, pt_archiver_binary: string, pt_archiver_defaults_file: string, concurrency: int, batch_size: int, sleep_seconds: int}
     */
    public static function defaultLogArchiveConfig(): array
    {
        return [
            'retention_days' => (int) config('log_archive.retention_days', 30),
            'file_retention_days' => (int) config('log_archive.file_retention_days', 180),
            'pt_archiver_binary' => (string) config('log_archive.pt_archiver_binary', '/usr/bin/pt-archiver'),
            'pt_archiver_defaults_file' => (string) config('log_archive.pt_archiver_defaults_file', '/etc/turaidc/pt-archiver.cnf'),
            'concurrency' => (int) config('log_archive.concurrency', 2),
            'batch_size' => (int) config('log_archive.batch_size', 1000),
            'sleep_seconds' => (int) config('log_archive.sleep_seconds', 1),
        ];
    }

    /**
     * 校验当前管理员是否允许通过通用 /v2/admin/settings 接口访问或修改指定配置分组。
     *
     * 规则：
     * 1. 专用控制器分组（DEDICATED_SETTING_GROUPS）一律 403 拒绝；
     * 2. 未在 GROUP_PERMISSION_MAP 登记的未知分组一律 403 fail-closed；
     * 3. 命中白名单分组时，必须持有对应域权限（超级管理员 * 自动放行）。
     */
    public function assertGenericGroupAuthorized(string $group, string $operation, ?AdminUser $operator): void
    {
        $normalizedGroup = strtolower(trim($group));

        if ($this->isDedicatedSettingGroup($normalizedGroup)) {
            throw new BusinessException('该配置分组已有专用管理接口，禁止通过通用配置接口访问', 40300, 403);
        }

        $policy = self::GROUP_PERMISSION_MAP[$normalizedGroup] ?? null;
        if ($policy === null) {
            throw new BusinessException('不允许通过通用配置接口访问该配置分组', 40300, 403);
        }

        $requiredPermission = $policy[$operation] ?? null;
        if ($requiredPermission === null || ! $operator instanceof AdminUser || ! $operator->hasPermission($requiredPermission)) {
            throw new BusinessException('当前账号无权操作该配置分组', 40300, 403);
        }
    }

    public function isDedicatedSettingGroup(string $group): bool
    {
        return in_array(strtolower(trim($group)), self::DEDICATED_SETTING_GROUPS, true);
    }

    public function getGroupSettings(string $group): Collection
    {
        if ($this->isDedicatedSettingGroup($group)) {
            throw new BusinessException('该配置分组已有专用管理接口，禁止通过通用配置接口访问', 40300, 403);
        }

        if ($this->isPluginOwnedSettingGroup($group)) {
            return collect();
        }

        $fallbackSettingMap = $this->getGroupFallbackSettings($group);
        $storedSettings = $this->getStoredSettings($group);
        $automationConfig = trim($group) === 'automation' ? $this->getAutomationConfig() : [];

        $fallbackSettings = collect($fallbackSettingMap)
            ->map(fn (mixed $fallbackValue, string $key) => $this->formatSettingPayload(
                $group,
                $key,
                $this->resolveSettingValue($group, $key, $fallbackValue)
            ));

        $dynamicSettings = $storedSettings
            ->reject(fn ($setting, string $key) => array_key_exists($key, $fallbackSettingMap))
            ->reject(fn ($setting, string $key) => $this->isPluginSettingKey($group, $key))
            ->reject(fn ($setting, string $key) => $this->isNotificationTemplateSettingKey($group, $key))
            ->reject(fn ($setting, string $key) => $this->isUnsupportedLogArchiveSettingKey($group, $key))
            ->map(function (SystemSetting $setting) use ($group, $automationConfig): array {
                $key = (string) ($setting->item_key ?? '');
                $shouldNormalizeScheduleValue = str_ends_with($key, '_schedule_mode')
                    || str_ends_with($key, '_schedule_time');

                return $this->formatSettingPayload(
                    (string) ($setting->group_key ?? $group),
                    $key,
                    $shouldNormalizeScheduleValue
                        ? ($automationConfig[$key] ?? $setting->item_value ?? '')
                        : ($setting->item_value ?? ''),
                );
            });

        return $fallbackSettings
            ->concat($dynamicSettings)
            ->values();
    }

    /**
     * 保存分组设置；若包含原始脚本片段键（如 analytics_head_code），强制要求携带超级管理员操作者上下文（fail-closed），
     * 并在值发生变更时写入操作审计日志（仅记录摘要哈希与长度，不落原始脚本原文）。
     *
     * @param  array<string, mixed>  $settings
     * @param  array{operator?: mixed, ip_address?: string, trace_id?: string}|null  $auditContext
     */
    public function saveGroupSettings(string $group, array $settings, ?array $auditContext = null): void
    {
        $normalizedGroup = strtolower(trim($group));
        if ($normalizedGroup === '' || $group !== $normalizedGroup) {
            throw ValidationException::withMessages(['group' => '配置分组仅允许规范小写且不能包含前后空白']);
        }

        if ($this->isDedicatedSettingGroup($normalizedGroup)) {
            throw new BusinessException('该配置分组已有专用管理接口，禁止通过通用配置接口访问', 40300, 403);
        }

        if (is_array($auditContext) && array_key_exists('operator', $auditContext)) {
            $operator = $auditContext['operator'] instanceof AdminUser ? $auditContext['operator'] : null;
            $this->assertGenericGroupAuthorized($normalizedGroup, self::GENERIC_OPERATION_WRITE, $operator);
        }

        if ($this->isPluginOwnedSettingGroup($normalizedGroup)) {
            return;
        }

        $normalizedSettings = [];
        foreach ($settings as $rawKey => $value) {
            $keyStr = (string) $rawKey;
            $normalizedKey = strtolower(trim($keyStr));

            if ($normalizedKey === '' || $keyStr !== $normalizedKey) {
                throw ValidationException::withMessages(['settings.'.$keyStr => '配置键名仅允许规范小写且不能包含前后空白']);
            }

            if (array_key_exists($normalizedKey, $normalizedSettings)) {
                throw ValidationException::withMessages(['settings.'.$keyStr => '配置键名存在大小写或空白重复']);
            }

            $normalizedSettings[$normalizedKey] = $value;
        }

        $rawCodeKeys = array_values(array_intersect(
            UpdateSettingsRequest::RAW_CODE_KEYS,
            array_keys($normalizedSettings)
        ));

        /** @var array<string, string> $previousRawCodeValues */
        $previousRawCodeValues = [];

        if ($rawCodeKeys !== []) {
            if ($normalizedGroup !== 'basic') {
                throw ValidationException::withMessages(['settings.analytics_head_code' => '统计代码仅允许在基础设置分组中配置']);
            }

            // fail-closed：未传入操作者上下文或非超级管理员一律拒绝写入原始脚本配置
            $operator = is_array($auditContext) ? ($auditContext['operator'] ?? null) : null;
            if (! $operator instanceof AdminUser
                || ! in_array(AdminPermissions::ALL, $operator->resolvedPermissions(), true)) {
                throw new BusinessException('仅超级管理员可修改统计代码配置', 40300, 403);
            }

            foreach ($rawCodeKeys as $codeKey) {
                $previousRawCodeValues[$codeKey] = (string) Setting::getValue($normalizedGroup, $codeKey, '');
            }
        }

        $prepared = $this->prepareSettingsForSave($normalizedGroup, $normalizedSettings);
        if ($normalizedGroup === 'notification') {
            $templateSettingKeys = $this->notificationTemplateSettingKeys($normalizedGroup, $prepared);
            $prepared = app(NotificationTemplateService::class)->extractTemplateSettings($prepared);
            $this->deleteStoredSettings($normalizedGroup, array_values(array_diff($templateSettingKeys, array_map('strval', array_keys($prepared)))));
        }

        $isBasicGroup = $normalizedGroup === 'basic';
        Setting::setValues($normalizedGroup, $this->filterPluginSettings($normalizedGroup, $prepared));

        if ($rawCodeKeys !== []) {
            $operator = $auditContext['operator'] ?? null;
            $operatorId = $operator instanceof AdminUser ? (int) $operator->id : null;
            $operatorName = $operator instanceof AdminUser
                ? (string) ($operator->username ?? $operator->nickname ?? '')
                : '';
            $ipAddress = trim((string) ($auditContext['ip_address'] ?? ''));
            $traceId = trim((string) ($auditContext['trace_id'] ?? ''));

            foreach ($rawCodeKeys as $codeKey) {
                $previousValue = $previousRawCodeValues[$codeKey];
                $newValue = (string) ($prepared[$codeKey] ?? '');
                if ($previousValue === $newValue) {
                    continue;
                }

                app(OperationLogService::class)->write(
                    userId: $operatorId,
                    userType: $operatorId !== null ? 'admin' : 'system',
                    action: 'settings.raw_code.update',
                    module: 'settings',
                    targetId: 0,
                    detail: [
                        'group' => $normalizedGroup,
                        'key' => $codeKey,
                        'operator_name' => $operatorName,
                        'previous_length' => strlen($previousValue),
                        'previous_sha256' => $previousValue !== '' ? hash('sha256', $previousValue) : '',
                        'new_length' => strlen($newValue),
                        'new_sha256' => $newValue !== '' ? hash('sha256', $newValue) : '',
                        'cleared' => trim($newValue) === '',
                        'trace_id' => $traceId,
                    ],
                    ipAddress: $ipAddress !== '' ? $ipAddress : null,
                );
            }
        }

        // 基础设置（站点名/logo 等）直接进入 SEO 渲染结果：bump 内容版本让
        // seo:www:page:* 与 sitemap 缓存立即失效，改名/换 logo 不用等 TTL 过期。
        if ($isBasicGroup) {
            ContentPublishedCacheVersion::bump();
        }
    }

    /**
     * 显式清空指定敏感配置（写入空字符串覆盖存储值与环境变量回退，绕过常规保存时的空值保护）。
     */
    public function clearSensitiveSetting(string $group, string $key): void
    {
        $normalizedGroup = strtolower(trim($group));
        $normalizedKey = strtolower(trim($key));
        if ($normalizedGroup === '' || $normalizedKey === '' || ! Setting::isSensitiveKey($normalizedKey)) {
            return;
        }

        Setting::setValue($normalizedGroup, $normalizedKey, '');
    }

    public function revealSensitiveSetting(string $group, string $key): array
    {
        $settingKey = trim($key);
        $settingGroup = trim($group);
        if ($this->isDedicatedSettingGroup($settingGroup)) {
            throw new BusinessException('该配置分组已有专用管理接口，禁止通过通用配置接口访问', 40300, 403);
        }
        if ($settingKey === '' || $this->isPluginSettingKey($settingGroup, $settingKey) || ! Setting::isSensitiveKey($settingKey)) {
            throw new BusinessException('敏感配置不存在', 42200);
        }

        $value = Setting::getValue($settingGroup, $settingKey, '');
        if (! $this->hasSettingValue($value)) {
            throw new BusinessException('敏感配置尚未填写', 42200);
        }

        return [
            'group' => $settingGroup,
            'key' => $settingKey,
            'value' => $value,
        ];
    }

    public function getProvisionHostnameConfig(): array
    {
        $enforce = $this->getBool('system', 'provision_hostname_enforce', false);
        $unifyPrefix = $this->getBool('system', 'provision_hostname_unify_prefix', false);
        $prefix = $this->sanitizeHostnamePrefix(
            $this->getString('system', 'provision_hostname_prefix', 'srv')
        );
        $charsets = $this->parseProvisionHostnameCharsets(
            $this->getString('system', 'provision_hostname_charsets', 'number')
        );
        $length = $this->getInt(
            'system',
            'provision_hostname_length',
            12,
            ProductProvisionHostname::MIN_LENGTH,
            ProductProvisionHostname::MAX_LENGTH_CEILING
        );
        $maxLength = $this->getInt(
            'system',
            'provision_hostname_max_length',
            ProductProvisionHostname::DEFAULT_MAX_LENGTH,
            ProductProvisionHostname::MIN_LENGTH,
            ProductProvisionHostname::MAX_LENGTH_CEILING
        );
        $prefix = $prefix !== '' ? $prefix : 'srv';

        return [
            'enforce' => $enforce,
            'unify_prefix' => $unifyPrefix,
            'prefix' => $prefix,
            // 生成长度不得超过硬上限：这两项都可由商家在后台改，但长度必须让位给上限，
            // 否则「MySQL 用户名 16 位」这条约束会被配置值自身绕过。
            'length' => min(max($length, mb_strlen($prefix)), $maxLength),
            'max_length' => $maxLength,
            'charsets' => $charsets,
            'pool' => $this->buildProvisionHostnamePool($charsets),
        ];
    }

    public function normalizeHostname(string $hostname, bool $forceLowercase = true): string
    {
        $value = trim($hostname);
        if ($forceLowercase) {
            $value = mb_strtolower($value);
        }

        $value = preg_replace('/[^a-zA-Z0-9-]+/', '-', $value) ?? '';
        $value = preg_replace('/-+/', '-', $value) ?? '';
        $value = trim($value, '-');

        if ($value === '') {
            return '';
        }

        return mb_substr($value, 0, 63);
    }

    public function sanitizeHostnameFragment(string $value): string
    {
        $value = $this->normalizeHostname($value, true);

        return trim($value, '-');
    }

    public function sanitizeHostnamePrefix(string $value): string
    {
        $value = preg_replace('/[^a-zA-Z]+/', '', trim($value)) ?? '';
        $value = mb_strtolower($value);

        return mb_substr($value, 0, 10);
    }

    public function getAutomationConfig(): array
    {
        $defaults = self::defaultAutomationConfig();

        return [
            'expire_suspend_enabled' => $this->getBool('automation', 'expire_suspend_enabled', $defaults['expire_suspend_enabled']),
            'expire_suspend_after_days' => $this->getInt('automation', 'expire_suspend_after_days', $defaults['expire_suspend_after_days'], 0, 365),
            'expire_suspend_notify_enabled' => $this->getBool('automation', 'expire_suspend_notify_enabled', $defaults['expire_suspend_notify_enabled']),
            'expire_unsuspend_notify_enabled' => $this->getBool('automation', 'expire_unsuspend_notify_enabled', $defaults['expire_unsuspend_notify_enabled']),
            'expire_terminate_enabled' => $this->getBool('automation', 'expire_terminate_enabled', $defaults['expire_terminate_enabled']),
            'expire_terminate_after_days' => $this->getInt('automation', 'expire_terminate_after_days', $defaults['expire_terminate_after_days'], 1, 365),
            'service_lifecycle_schedule_mode' => $this->getScheduleMode('automation', 'service_lifecycle_schedule_mode', $defaults['service_lifecycle_schedule_mode']),
            'service_lifecycle_schedule_time' => $this->getScheduleTime('automation', 'service_lifecycle_schedule_time', $defaults['service_lifecycle_schedule_time']),
            'renew_notice_enabled' => $this->getBool('automation', 'renew_notice_enabled', $defaults['renew_notice_enabled']),
            'renew_notice_days_before' => self::FIXED_RENEW_NOTICE_DAYS,
            'renew_create_invoice_enabled' => $this->getBool('automation', 'renew_create_invoice_enabled', $defaults['renew_create_invoice_enabled']),
            'invoice_unpaid_reminder_enabled' => $this->getBool('automation', 'invoice_unpaid_reminder_enabled', $defaults['invoice_unpaid_reminder_enabled']),
            'invoice_unpaid_before_due_days' => $this->getInt('automation', 'invoice_unpaid_before_due_days', $defaults['invoice_unpaid_before_due_days'], 0, 30),
            'invoice_overdue_reminder_days' => $this->parseIntegerList($this->getString('automation', 'invoice_overdue_reminder_days', '1,3,5'), 0, 365),
            'invoice_overdue_after_days' => $this->getInt('automation', 'invoice_overdue_after_days', $defaults['invoice_overdue_after_days'], 0, 365),
            'billing_maintenance_schedule_mode' => $this->getScheduleMode('automation', 'billing_maintenance_schedule_mode', $defaults['billing_maintenance_schedule_mode']),
            'billing_maintenance_schedule_time' => $this->getScheduleTime('automation', 'billing_maintenance_schedule_time', $defaults['billing_maintenance_schedule_time']),
            'ticket_auto_close_enabled' => $this->getBool('automation', 'ticket_auto_close_enabled', $defaults['ticket_auto_close_enabled']),
            'ticket_auto_close_after_hours' => $this->getInt('automation', 'ticket_auto_close_after_hours', $defaults['ticket_auto_close_after_hours'], 1, 720),
            'ticket_auto_close_schedule_mode' => $this->getScheduleMode('automation', 'ticket_auto_close_schedule_mode', $defaults['ticket_auto_close_schedule_mode']),
            'ticket_auto_close_schedule_time' => $this->getScheduleTime('automation', 'ticket_auto_close_schedule_time', $defaults['ticket_auto_close_schedule_time']),
            'pending_order_cleanup_enabled' => $this->pendingOrderCleanupEnabled(),
            'pending_order_cleanup_after_hours' => $this->getInt('automation', 'pending_order_cleanup_after_hours', $defaults['pending_order_cleanup_after_hours'], 1, 720),
            'pending_recharge_cleanup_enabled' => $this->getBool('automation', 'pending_recharge_cleanup_enabled', $defaults['pending_recharge_cleanup_enabled']),
            'pending_recharge_cleanup_after_days' => $this->getInt('automation', 'pending_recharge_cleanup_after_days', $defaults['pending_recharge_cleanup_after_days'], 0, 365),
            'order_cleanup_schedule_mode' => $this->getScheduleMode('automation', 'order_cleanup_schedule_mode', $defaults['order_cleanup_schedule_mode']),
            'order_cleanup_schedule_time' => $this->getScheduleTime('automation', 'order_cleanup_schedule_time', $defaults['order_cleanup_schedule_time']),
            // 余额跌破阈值后的重复告警间隔；余额回升到阈值以上会立即清除标记，
            // 因此这个间隔只约束"持续不足"期间的重复提醒，不会延误"再次跌破"的首报。
            'product_description_sync_schedule_mode' => $this->getScheduleMode('automation', 'product_description_sync_schedule_mode', $defaults['product_description_sync_schedule_mode']),
            'product_description_sync_schedule_time' => $this->getScheduleTime('automation', 'product_description_sync_schedule_time', $defaults['product_description_sync_schedule_time']),
            'supplier_low_balance_alert_repeat_hours' => $this->getInt('automation', 'supplier_low_balance_alert_repeat_hours', $defaults['supplier_low_balance_alert_repeat_hours'], 1, 720),
            'supplier_balance_log_retention_days' => $this->getInt('automation', 'supplier_balance_log_retention_days', $defaults['supplier_balance_log_retention_days'], 1, 365),
        ];
    }

    /**
     * @return array{retention_days: int, file_retention_days: int, pt_archiver_binary: string, pt_archiver_defaults_file: string, concurrency: int, batch_size: int, sleep_seconds: int}
     */
    public function getLogArchiveConfig(): array
    {
        $defaults = self::defaultLogArchiveConfig();

        return [
            'retention_days' => $this->getInt('log_archive', 'retention_days', $defaults['retention_days'], 1, 3650),
            'file_retention_days' => $this->getInt('log_archive', 'file_retention_days', $defaults['file_retention_days'], 1, 3650),
            // 执行二进制与默认凭据文件仅读取服务端 config/env，严禁被数据库设置覆盖
            'pt_archiver_binary' => $defaults['pt_archiver_binary'],
            'pt_archiver_defaults_file' => $defaults['pt_archiver_defaults_file'],
            'concurrency' => $this->getInt('log_archive', 'concurrency', $defaults['concurrency'], 1, 8),
            'batch_size' => $this->getInt('log_archive', 'batch_size', $defaults['batch_size'], 100, 10000),
            'sleep_seconds' => $this->getInt('log_archive', 'sleep_seconds', $defaults['sleep_seconds'], 0, 60),
        ];
    }

    public function getTrafficPackageConfig(): array
    {
        $defaults = self::defaultTrafficPackageConfig();

        return [
            'enabled' => $this->getBool('traffic_package', 'traffic_package_enabled', $defaults['traffic_package_enabled']),
            'display_threshold_percent' => $this->getInt(
                'traffic_package',
                'traffic_package_display_threshold_percent',
                $defaults['traffic_package_display_threshold_percent'],
                0,
                100
            ),
            'button_text' => $this->getString(
                'traffic_package',
                'traffic_package_button_text',
                $defaults['traffic_package_button_text']
            ),
            'option_field' => $this->getString(
                'traffic_package',
                'traffic_package_option_field',
                $defaults['traffic_package_option_field']
            ),
            'option_keyword' => $this->getString(
                'traffic_package',
                'traffic_package_option_keyword',
                $defaults['traffic_package_option_keyword']
            ),
            'allow_choice_mode' => $this->getBool(
                'traffic_package',
                'traffic_package_allow_choice_mode',
                $defaults['traffic_package_allow_choice_mode']
            ),
            'allow_quantity_mode' => $this->getBool(
                'traffic_package',
                'traffic_package_allow_quantity_mode',
                $defaults['traffic_package_allow_quantity_mode']
            ),
        ];
    }

    public function getTrafficPackageCatalog(): array
    {
        $raw = Setting::getValue('traffic_package_catalog', 'items', '[]');

        if (! is_string($raw) || trim($raw) === '') {
            return [];
        }

        $decoded = json_decode($raw, true);
        if (! is_array($decoded)) {
            return [];
        }

        return collect($decoded)
            ->filter(fn ($item) => is_array($item))
            ->map(fn (array $item) => $this->normalizeTrafficPackageCatalogItem($item))
            ->filter(fn (array $item) => (int) $item['category_id'] > 0 && (int) $item['target_value'] > 0)
            ->sortBy([
                ['product_type', 'asc'],
                ['category_id', 'asc'],
                ['sort_order', 'asc'],
                ['target_value', 'asc'],
            ])
            ->values()
            ->all();
    }

    /**
     * 流量包加价方式：none 不加价 / percent 按成本比例 / fixed 每个固定加价金额。
     *
     * 流量包不走上游的代理折扣，上游给我们的价格就是成本，所以售价 = 成本 + 加价。
     * 上游价（cost_price）与加价规则都存进目录项，售价（price）始终是算出来的最终值，
     * 这样「一键对接」拉一次就是可直接卖的价，不用手工再改一遍。
     */
    public static function applyTrafficPackageMarkup(float $cost, string $markupType, float $markupValue): float
    {
        $cost = max($cost, 0.0);

        if ($cost <= 0) {
            return 0.0;
        }

        $markupValue = max($markupValue, 0.0);

        return round(match ($markupType) {
            'percent' => $cost * (1 + $markupValue / 100),
            'fixed' => $cost + $markupValue,
            default => $cost,
        }, 2);
    }

    public function getTrafficPackageCatalogForCategory(int $categoryId, string $productType = '', int $productId = 0): array
    {
        $normalizedType = trim($productType);
        $normalizedProductId = max($productId, 0);
        $categoryIds = $this->resolveTrafficPackageCategoryIds($categoryId);

        return collect($this->getTrafficPackageCatalog())
            ->filter(function (array $item) use ($categoryIds, $normalizedType, $normalizedProductId) {
                if (! in_array((int) $item['category_id'], $categoryIds, true)) {
                    return false;
                }

                if ($normalizedType === '') {
                    if ($normalizedProductId <= 0) {
                        return true;
                    }
                } elseif (trim((string) $item['product_type']) !== $normalizedType) {
                    return false;
                }

                if ($normalizedProductId <= 0) {
                    return true;
                }

                $productIds = is_array($item['product_ids'] ?? null) ? $item['product_ids'] : [];

                return $productIds === [] || in_array($normalizedProductId, $productIds, true);
            })
            ->values()
            ->all();
    }

    private function resolveTrafficPackageCategoryIds(int $categoryId): array
    {
        $categoryId = max($categoryId, 0);
        if ($categoryId <= 0) {
            return [];
        }

        $ids = [$categoryId];
        $thirdGroup = ThirdProductGroup::query()
            ->select(['id', 'second_product_group_id'])
            ->find($categoryId);

        if ($thirdGroup instanceof ThirdProductGroup && (int) ($thirdGroup->second_product_group_id ?? 0) > 0) {
            $ids[] = (int) $thirdGroup->second_product_group_id;
        }

        return array_values(array_unique($ids));
    }

    public function saveTrafficPackageCatalog(array $items): void
    {
        $normalized = $this->validateAndNormalizeTrafficPackageCatalogItems($items);

        Setting::setValue(
            'traffic_package_catalog',
            'items',
            json_encode($normalized, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
        );
    }

    private function getString(string $group, string $key, string $default = ''): string
    {
        return trim((string) Setting::getValue($group, $key, $default));
    }

    /**
     * @return Collection<string, SystemSetting>
     */
    private function getStoredSettings(string $group): Collection
    {
        return SystemSetting::query()
            ->where('group_key', $group)
            ->get()
            ->keyBy(fn (SystemSetting $setting) => (string) $setting->item_key);
    }

    /**
     * 返回管理端需要直接回显的默认配置。
     *
     * @return array<string, mixed>
     */
    private function getGroupFallbackSettings(string $group): array
    {
        return match ($group) {
            // 开通主机名这几个键必须始终回显默认值：管理端只有在列表里拿到 key 才会渲染输入框，
            // 老库没有这两条新配置时，界面会整段消失，商家以为功能不存在。
            'system' => [
                'provision_hostname_enforce' => '0',
                'provision_hostname_unify_prefix' => '0',
                'provision_hostname_prefix' => 'srv',
                'provision_hostname_charsets' => 'number',
                'provision_hostname_length' => '12',
                'provision_hostname_max_length' => (string) ProductProvisionHostname::DEFAULT_MAX_LENGTH,
            ],
            'log_archive' => self::defaultLogArchiveConfig(),
            // 账户策略三个开关始终回显（默认关闭），管理端不必等有人保存过一次才看得到开关
            self::ACCOUNT_POLICY_GROUP => array_map(
                fn (bool $enabled): string => $enabled ? '1' : '0',
                self::defaultAccountPolicyConfig()
            ),
            'referral' => [self::REFERRAL_COOKIE_TTL_KEY => (string) self::DEFAULT_REFERRAL_COOKIE_TTL_DAYS],
            'traffic_package' => [
                'traffic_package_enabled' => '1',
                'traffic_package_display_threshold_percent' => '0',
                'traffic_package_button_text' => '购买流量包',
                'traffic_package_option_field' => 'flow_limit',
                'traffic_package_option_keyword' => '流量',
                'traffic_package_allow_choice_mode' => '1',
                'traffic_package_allow_quantity_mode' => '1',
            ],
            default => [],
        };
    }

    private function resolveSettingValue(string $group, string $key, mixed $fallbackValue = ''): mixed
    {
        if (trim($group) === 'log_archive' && in_array($key, self::LOG_ARCHIVE_SERVER_ONLY_KEYS, true)) {
            return $fallbackValue;
        }

        $value = Setting::getValue($group, $key);

        return ($value !== null && $value !== '') ? $value : $fallbackValue;
    }

    /**
     * @return array<string, mixed>
     */
    private function formatSettingPayload(string $group, string $key, mixed $value): array
    {
        $isSecret = Setting::isSensitiveKey($key);

        return [
            'group' => $group,
            'key' => $key,
            'value' => $isSecret ? '' : $value,
            'is_secret' => $isSecret,
            'has_value' => $this->hasSettingValue($value),
            'masked_value' => $isSecret
                ? $this->maskSecretValue($value)
                : (is_string($value) ? trim($value) : (string) $value),
        ];
    }

    /**
     * 敏感配置空值表示保留旧值，避免后台读取掩码后误覆盖真实密钥。
     *
     * @param  array<string, mixed>  $settings
     * @return array<string, mixed>
     */
    private function prepareSettingsForSave(string $group, array $settings): array
    {
        foreach ($settings as $key => $value) {
            if (! Setting::isSensitiveKey((string) $key)) {
                continue;
            }

            if (is_string($value) && trim($value) === '') {
                unset($settings[$key]);
            }
        }

        $this->validateAutomationScheduleSettings($group, $settings);
        $this->validateLogArchiveSettings($group, $settings);
        $this->validateSecurityAccessSettings($group, $settings);
        $this->validateReferralCookieTtl($group, $settings);
        $settings = $this->prepareTrafficPackageCatalogSettings($group, $settings);
        $settings = $this->prepareAccountPolicySettings($group, $settings);

        return $settings;
    }

    private function validateSecurityAccessSettings(string $group, array $settings): void
    {
        if (strcasecmp($group, self::SECURITY_ACCESS_GROUP) !== 0) {
            return;
        }

        foreach (array_keys($settings) as $key) {
            if (strcasecmp(rtrim((string) $key), 'ffraud_api_base') === 0) {
                throw ValidationException::withMessages([
                    'settings.ffraud_api_base' => 'FFraud 服务端接口基地址仅允许通过服务端环境变量配置，禁止经由后台设置修改',
                ]);
            }
        }
    }

    private function validateReferralCookieTtl(string $group, array $settings): void
    {
        if (strcasecmp($group, 'referral') !== 0) {
            return;
        }

        foreach ($settings as $key => $value) {
            if (strcasecmp(rtrim((string) $key), self::REFERRAL_COOKIE_TTL_KEY) !== 0) {
                continue;
            }
            $days = is_int($value) || is_string($value)
                ? filter_var($value, FILTER_VALIDATE_INT, [
                    'options' => ['min_range' => 0, 'max_range' => self::MAX_REFERRAL_COOKIE_TTL_DAYS],
                ])
                : false;
            if ($group !== 'referral' || $key !== self::REFERRAL_COOKIE_TTL_KEY || $days === false) {
                throw ValidationException::withMessages([self::REFERRAL_COOKIE_TTL_KEY => '邀请码 Cookie 有效期配置无效']);
            }
        }
    }

    /**
     * 账户策略只接受三个开关，且一律归一成 '1' / '0'。
     *
     * 归一而不是原样落库，是因为它被当成布尔判据使用：管理端的 t-switch 会提交 true/false，
     * 直接调用 API 的可能提交 1/'on'，落库形态不统一会让 getBool 之外的读者各猜一套。
     *
     * @param  array<string, mixed>  $settings
     * @return array<string, mixed>
     */
    private function prepareAccountPolicySettings(string $group, array $settings): array
    {
        if (trim($group) !== self::ACCOUNT_POLICY_GROUP) {
            return $settings;
        }

        $unsupported = array_diff(
            array_map('strval', array_keys($settings)),
            array_keys(self::defaultAccountPolicyConfig())
        );

        if ($unsupported !== []) {
            throw new BusinessException('账户策略配置包含不受支持的字段：'.implode('、', $unsupported), 42200);
        }

        return array_map(
            fn (mixed $value): string => in_array($value, [true, 1, '1', 'true', 'on'], true) ? '1' : '0',
            $settings
        );
    }

    /**
     * @param  array<string, mixed>  $settings
     * @return array<string, mixed>
     */
    private function filterPluginSettings(string $group, array $settings): array
    {
        return array_filter(
            $settings,
            fn (string|int $key): bool => ! $this->isPluginSettingKey($group, (string) $key),
            ARRAY_FILTER_USE_KEY
        );
    }

    private function isPluginSettingKey(string $group, string $key): bool
    {
        $group = trim($group);
        $key = trim($key);

        return $key !== '' && in_array($key, self::PLUGIN_SETTING_KEYS[$group] ?? [], true);
    }

    private function isUnsupportedLogArchiveSettingKey(string $group, string $key): bool
    {
        return trim($group) === 'log_archive'
            && ! in_array(trim($key), self::LOG_ARCHIVE_SETTING_KEYS, true);
    }

    private function isNotificationTemplateSettingKey(string $group, string $key): bool
    {
        if (trim($group) !== 'notification') {
            return false;
        }

        return preg_match('/^(email_template_(subject|content|css|enabled)|sms_template_(content|provider_template_id|enabled))_.+$/', trim($key)) === 1;
    }

    /**
     * @param  array<string, mixed>  $settings
     * @return array<int, string>
     */
    private function notificationTemplateSettingKeys(string $group, array $settings): array
    {
        return array_values(array_filter(
            array_map('strval', array_keys($settings)),
            fn (string $key): bool => $this->isNotificationTemplateSettingKey($group, $key)
        ));
    }

    /**
     * @param  array<int, string>  $keys
     */
    private function deleteStoredSettings(string $group, array $keys): void
    {
        $keys = array_values(array_filter(array_map('trim', $keys), fn (string $key): bool => $key !== ''));
        if ($keys === []) {
            return;
        }

        SystemSetting::query()
            ->where('group_key', trim($group))
            ->whereIn('item_key', $keys)
            ->delete();

        Setting::forgetCachedGroup(trim($group));
    }

    private function isPluginOwnedSettingGroup(string $group): bool
    {
        return in_array(trim($group), self::PLUGIN_OWNED_SETTING_GROUPS, true);
    }

    private function maskSecretValue(mixed $value): string
    {
        return $this->hasSettingValue($value) ? '******' : '';
    }

    private function hasSettingValue(mixed $value): bool
    {
        if ($value === null) {
            return false;
        }

        if (is_string($value)) {
            return trim($value) !== '';
        }

        return true;
    }

    private function getInt(string $group, string $key, int $default, int $min, int $max): int
    {
        $value = Setting::getValue($group, $key, $default);
        $value = is_numeric($value) ? (int) $value : $default;

        return max($min, min($max, $value));
    }

    public function pendingOrderCleanupEnabled(): bool
    {
        return $this->getBool('automation', 'pending_order_cleanup_enabled', self::defaultAutomationConfig()['pending_order_cleanup_enabled']);
    }

    private function getBool(string $group, string $key, bool $default): bool
    {
        $value = Setting::getValue($group, $key, $default ? '1' : '0');

        return in_array($value, [true, 1, '1', 'true', 'on'], true);
    }

    private function getScheduleMode(string $group, string $key, string $default): string
    {
        return AutomationScheduleExpression::normalizeMode(
            $this->getString($group, $key, $default),
            $default
        );
    }

    private function getScheduleTime(string $group, string $key, string $default): string
    {
        return AutomationScheduleExpression::normalizeTime(
            $this->getString($group, $key, $default),
            $default
        );
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    private function validateAutomationScheduleSettings(string $group, array $settings): void
    {
        if (trim($group) !== 'automation') {
            return;
        }

        $current = $this->getAutomationConfig();
        $definitions = [
            'service_lifecycle' => '服务生命周期',
            'billing_maintenance' => '账单自动化',
            'ticket_auto_close' => '工单自动关闭',
            'order_cleanup' => '账单与充值清理',
            'product_description_sync' => '商品描述同步',
        ];

        foreach ($definitions as $prefix => $label) {
            $modeKey = $prefix.'_schedule_mode';
            $timeKey = $prefix.'_schedule_time';
            $mode = trim((string) ($settings[$modeKey] ?? $current[$modeKey] ?? ''));
            $time = trim((string) ($settings[$timeKey] ?? $current[$timeKey] ?? '00:00:00'));

            if (! in_array($mode, AutomationScheduleExpression::modes(), true)) {
                throw new BusinessException("{$label}的执行周期不受支持");
            }

            if (in_array($mode, [AutomationScheduleExpression::MODE_HOURLY, AutomationScheduleExpression::MODE_DAILY], true)
                && ! AutomationScheduleExpression::isHeartbeatAlignedTime($time)) {
                throw new BusinessException("{$label}的执行时间仅支持分钟为 00、15、30 或 45，且秒必须为 00");
            }
        }
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    private function validateLogArchiveSettings(string $group, array $settings): void
    {
        if (trim($group) !== 'log_archive') {
            return;
        }

        $keys = array_map('strval', array_keys($settings));
        if (array_intersect($keys, self::LOG_ARCHIVE_SERVER_ONLY_KEYS) !== []) {
            throw new BusinessException('pt-archiver 执行路径与配置文件仅允许由服务端配置指定，禁止通过后台修改', 42200);
        }

        if (array_diff($keys, self::LOG_ARCHIVE_SETTING_KEYS) !== []) {
            throw new BusinessException('日志归档配置包含不受支持的字段', 42200);
        }

        $resolved = array_replace($this->getLogArchiveConfig(), $settings);

        $integerRules = [
            'retention_days' => ['日志保留天数', 1, 3650],
            'file_retention_days' => ['归档文件保留天数', 1, 3650],
            'concurrency' => ['并发数', 1, 8],
            'batch_size' => ['批量大小', 100, 10000],
            'sleep_seconds' => ['批次间隔', 0, 60],
        ];

        foreach ($integerRules as $key => [$label, $minimum, $maximum]) {
            $value = $resolved[$key] ?? null;
            if (filter_var($value, FILTER_VALIDATE_INT) === false
                || (int) $value < $minimum
                || (int) $value > $maximum) {
                throw new BusinessException("{$label}必须在 {$minimum} 到 {$maximum} 之间", 42200);
            }
        }
    }

    private function parseProvisionHostnameCharsets(string $value): array
    {
        $items = collect(explode(',', $value))
            ->map(fn (string $item) => trim($item))
            ->filter(fn (string $item) => in_array($item, ['number', 'uppercase', 'lowercase'], true))
            ->unique()
            ->values()
            ->all();

        return $items !== [] ? $items : ['number'];
    }

    private function buildProvisionHostnamePool(array $charsets): string
    {
        $pool = '';

        if (in_array('number', $charsets, true)) {
            $pool .= '0123456789';
        }

        if (in_array('uppercase', $charsets, true)) {
            $pool .= 'ABCDEFGHIJKLMNOPQRSTUVWXYZ';
        }

        if (in_array('lowercase', $charsets, true)) {
            $pool .= 'abcdefghijklmnopqrstuvwxyz';
        }

        return $pool !== '' ? $pool : '0123456789';
    }

    private function parseIntegerList(string $value, int $min = 0, int $max = 365): array
    {
        return collect(explode(',', $value))
            ->map(fn (string $item) => trim($item))
            ->filter(fn (string $item) => $item !== '' && is_numeric($item))
            ->map(fn (string $item) => max($min, min($max, (int) $item)))
            ->unique()
            ->sort()
            ->values()
            ->all();
    }

    private function normalizeTrafficPackageCatalogItem(array $item): array
    {
        $categoryId = max((int) ($item['category_id'] ?? 0), 0);
        $targetValue = max((int) ($item['target_value'] ?? 0), 0);
        $costPrice = is_numeric($item['cost_price'] ?? null) ? max((float) $item['cost_price'], 0) : 0.0;
        $markupType = in_array(trim((string) ($item['markup_type'] ?? '')), ['percent', 'fixed'], true)
            ? trim((string) $item['markup_type'])
            : 'none';
        $markupValue = is_numeric($item['markup_value'] ?? null) ? max((float) $item['markup_value'], 0) : 0.0;

        // 有成本价且设了加价规则时以成本价重算售价：规则是权威值，避免手工售价与规则互相打架
        $priceValue = $costPrice > 0 && $markupType !== 'none'
            ? self::applyTrafficPackageMarkup($costPrice, $markupType, $markupValue)
            : (is_numeric($item['price'] ?? null) ? max((float) $item['price'], 0) : 0.0);

        $price = number_format($priceValue, 2, '.', '');
        $sortOrder = max((int) ($item['sort_order'] ?? 0), 0);
        $label = trim((string) ($item['label'] ?? ''));

        if ($label === '' && $targetValue > 0) {
            $label = $targetValue >= 1024 && $targetValue % 1024 === 0
                ? ((int) ($targetValue / 1024)).'T'
                : $targetValue.'G';
        }

        $requestedEnabled = in_array($item['enabled'] ?? 1, [true, 1, '1', 'true', 'on'], true);

        return [
            'category_id' => $categoryId,
            'product_type' => trim((string) ($item['product_type'] ?? '')),
            'product_ids' => collect((array) ($item['product_ids'] ?? []))
                ->map(fn ($value) => (int) $value)
                ->filter(fn (int $value) => $value > 0)
                ->unique()
                ->values()
                ->all(),
            'label' => $label,
            'target_value' => $targetValue,
            'cost_price' => number_format($costPrice, 2, '.', ''),
            'markup_type' => $markupType,
            'markup_value' => $markupValue,
            'price' => $price,
            // 防御兜底：售价 <= 0 的历史或异常记录一律强制停用，阻断零元购流量包
            'enabled' => ($requestedEnabled && $priceValue > 0) ? 1 : 0,
            'sort_order' => $sortOrder,
        ];
    }

    /**
     * 校验并规范化流量包目录：已启用的档位严禁出现 price <= 0。
     *
     * @param  array<int, mixed>  $items
     * @return list<array<string, mixed>>
     */
    private function validateAndNormalizeTrafficPackageCatalogItems(array $items): array
    {
        $normalized = [];
        foreach ($items as $rawItem) {
            if (! is_array($rawItem)) {
                continue;
            }

            $requestedEnabled = in_array($rawItem['enabled'] ?? 1, [true, 1, '1', 'true', 'on'], true);
            $item = $this->normalizeTrafficPackageCatalogItem($rawItem);
            if ((int) $item['category_id'] <= 0 || (int) $item['target_value'] <= 0) {
                continue;
            }

            if ($requestedEnabled && (float) $item['price'] <= 0) {
                throw new BusinessException('已启用的流量包售价必须大于 0', 42200, 422);
            }

            $normalized[] = $item;
        }

        return collect($normalized)
            ->sortBy([
                ['product_type', 'asc'],
                ['category_id', 'asc'],
                ['sort_order', 'asc'],
                ['target_value', 'asc'],
            ])
            ->values()
            ->all();
    }

    /**
     * 经通用设置接口保存 traffic_package_catalog.items 时复用同一校验逻辑，阻断零元流量包绕过落库。
     *
     * @param  array<string, mixed>  $settings
     * @return array<string, mixed>
     */
    private function prepareTrafficPackageCatalogSettings(string $group, array $settings): array
    {
        if (trim($group) !== 'traffic_package_catalog' || ! array_key_exists('items', $settings)) {
            return $settings;
        }

        $rawItems = $settings['items'];
        if (is_string($rawItems)) {
            $trimmed = trim($rawItems);
            if ($trimmed === '') {
                $decoded = [];
            } else {
                $decoded = json_decode($trimmed, true);
                if (! is_array($decoded)) {
                    throw new BusinessException('流量包目录格式无效', 42200, 422);
                }
            }
        } elseif (is_array($rawItems)) {
            $decoded = $rawItems;
        } else {
            throw new BusinessException('流量包目录格式无效', 42200, 422);
        }

        $normalized = $this->validateAndNormalizeTrafficPackageCatalogItems($decoded);
        $settings['items'] = json_encode($normalized, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return $settings;
    }
}

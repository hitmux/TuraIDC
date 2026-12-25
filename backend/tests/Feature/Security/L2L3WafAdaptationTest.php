<?php

declare(strict_types=1);

namespace Tests\Feature\Security;

use App\Support\Waf\PayloadScanner;
use Illuminate\Http\Request;
use Tests\TestCase;

/**
 * L2（Coraza + OWASP CRS v4）+ L3（SafeLine CE 9.4）+ L4（应用 WAF）深度适配契约与回归测试。
 *
 * 锁定以下核心安全与防误报不变量：
 * 1. Coraza 规则全量符合 Go RE2 语法约束、无重复规则 ID、无 CRS 保留 ID 冲突；
 * 2. 禁止在业务/回调/ZJMF 上游路径使用整路径 `ctl:ruleEngine=Off`（仅允许用于严格链式校验的 L3 SafeLine 质询静态路径）；
 * 3. 完整放行 TuraIDC 所需的 REST 方法（PUT/DELETE/PATCH）、CRS v4.30 异常分预初始化、SafeLine/TuraIDC Cookie 定向豁免与凭据审计脱敏；
 * 4. L3 SafeLine 回环交接配置强制 `$realip_remote_addr != "127.0.0.1"`、`/.safeline/` 404 兜底与 `/ws/vnc` 3600s WebSocket 透传；
 * 5. SafeLine CE 9.4 策略模板严格遵循控制面 ACL 契约，且 JSON API 规则绝不下发 HTML 质询；
 * 6. L4 `config/waf.php` 补齐日志汇总/预回复/OpenAPI 工单/安全封禁理由豁免及高置信框架/旧入口探针规则。
 */
final class L2L3WafAdaptationTest extends TestCase
{
    public function test_coraza_modular_and_single_file_rules_are_re2_safe_unique_and_avoid_blanket_rule_engine_off(): void
    {
        $modularFiles = [
            base_path('../deploy/security/coraza-waf/rules/00-coraza-override.conf'),
            base_path('../deploy/security/coraza-waf/rules/10-crs-setup-override.conf'),
            base_path('../deploy/security/coraza-waf/rules/20-turaidc-before-crs.conf'),
            base_path('../deploy/security/coraza-waf/rules/25-turaidc-readonly-frontend.conf'),
            base_path('../deploy/security/coraza-waf/rules/90-turaidc-after-crs.conf'),
        ];
        $singleFile = base_path('../deploy/security/coraza-crs-v4-turaidc-exclusions.conf');

        foreach (array_merge($modularFiles, [$singleFile]) as $file) {
            self::assertFileExists($file);
            $content = (string) file_get_contents($file);

            // Go RE2 禁止负向/正向后行与负向前瞻断言，以及超 999 量词
            $nonCommentLines = array_filter(
                preg_split('/\r\n|\n|\r/', $content) ?: [],
                static fn (string $line): bool => ! str_starts_with(ltrim($line), '#')
            );
            $activeBody = implode("\n", $nonCommentLines);
            self::assertDoesNotMatchRegularExpression('/\(\?[<!=]/', $activeBody, "检测到 Go RE2 不支持的零宽断言：{$file}");
            self::assertDoesNotMatchRegularExpression('/\{[1-9][0-9]{3,}\s*,?/', $activeBody, "检测到 Go RE2 不支持的超长量词（>999）：{$file}");
            // 禁止重定义 @coraza.conf-recommended 内置规则 200002 / 200003
            self::assertDoesNotMatchRegularExpression('/\bid:(?:200002|200003)\b/', $activeBody, "不得重复定义内置规则 200002/200003：{$file}");
        }

        // 模块化规则集内部规则 ID 全局唯一
        $modularIds = [];
        foreach ($modularFiles as $file) {
            $active = $this->activeLines((string) file_get_contents($file));
            preg_match_all('/\bid:(\d+)\b/', $active, $matches);
            foreach ($matches[1] as $id) {
                $existing = $modularIds[$id] ?? '';
                self::assertArrayNotHasKey($id, $modularIds, "模块化 Coraza 规则存在重复 ID {$id}（{$file} 与 {$existing}）");
                $modularIds[$id] = basename($file);
            }
        }

        // 单文件规则内部规则 ID 全局唯一
        $singleActive = $this->activeLines((string) file_get_contents($singleFile));
        preg_match_all('/\bid:(\d+)\b/', $singleActive, $singleMatches);
        $singleIdCounts = array_count_values($singleMatches[1]);
        foreach ($singleIdCounts as $id => $count) {
            self::assertSame(1, $count, "单文件 Coraza 规则存在重复 ID {$id}");
        }

        // 严禁在业务/回调/ZJMF 路径使用整路径 ctl:ruleEngine=Off（仅允许用于 L3 SafeLine 质询与静态路径两条规则）
        foreach ([$modularFiles[2], $singleFile] as $file) {
            $active = $this->activeLines((string) file_get_contents($file));
            self::assertSame(
                2,
                substr_count($active, 'ctl:ruleEngine=Off'),
                "除 SafeLine 质询与静态路径（2 条链尾规则）外禁止整路径关闭 ruleEngine：{$file}"
            );
            self::assertStringContainsString('^/\.safeline/challenge/v2/', $active);
            self::assertStringContainsString('^/\.safeline/static/', $active);
            self::assertStringContainsString('ctl:auditLogParts=-H', $active);
            self::assertStringContainsString('ctl:requestBodyLimit=11534336', $active);
            self::assertStringContainsString('ctl:requestBodyLimit=1048576', $active);
            self::assertSame(
                2,
                substr_count($active, 'ctl:requestBodyLimit=11534336'),
                "非 media-files 与非 POST 应拆分为 2 条独立 phase:1 11MiB 限额规则：{$file}"
            );
            self::assertStringContainsString('^multipart/form-data\s*;\s*(?:[^;]+;\s*)*boundary=', $active);
            self::assertStringContainsString('REQUEST_HEADERS:Proxy', $active);
            self::assertStringContainsString('&REQUEST_HEADERS:Content-Type "@gt 1"', $active);
            self::assertStringContainsString('&REQUEST_HEADERS:Content-Type "@eq 0"', $active);
            self::assertStringContainsString('(?:bind-)?redirect', $active);
            self::assertStringContainsString('ARGS_GET_NAMES "@rx ^\s"', $active);
            self::assertStringNotContainsString('FILES|FILES_NAMES', $active);
            self::assertStringContainsString('SecRule FILES ', $active);
            self::assertStringContainsString('SecRule FILES_NAMES ', $active);
            self::assertStringContainsString('\$\(', $active);
            self::assertStringContainsString('^/(?:index\.php/)?(?:api/)?(?:composer\.(?:json|lock)|artisan(?:/|$)', $active);
            self::assertStringContainsString('description_keyword', $active);
            self::assertStringContainsString('ticket-pre-reply-settings', $active);
            self::assertStringContainsString('analytics_head_code', $active);
            self::assertStringContainsString('client_console_icon', $active);
            self::assertStringContainsString('server_address', $active);
            self::assertStringContainsString('api_base', $active);
            self::assertStringContainsString('api_endpoint', $active);
            self::assertStringContainsString('ticket_hostname', $active);
            self::assertStringContainsString('upstream_binding\.base_url|website', $active);
            self::assertStringContainsString('ctl:ruleRemoveTargetById=931120;ARGS:icon', $active);
            self::assertStringContainsString('ctl:ruleRemoveTargetByTag=attack-rce;ARGS:client_secret', $active);
            self::assertStringContainsString('ctl:ruleRemoveTargetByTag=attack-rce;ARGS:oldPassword', $active);
            self::assertStringContainsString('ctl:ruleRemoveTargetByTag=attack-lfi;ARGS:newPassword', $active);
        }

        // CRS setup 关键防误报与 CRS v4.30 兼容性契约
        $crsOverride = $this->activeLines((string) file_get_contents($modularFiles[1]));
        foreach ([$crsOverride, $singleActive] as $setup) {
            self::assertStringContainsString('PUT DELETE PATCH', $setup);
            self::assertStringContainsString('tx.blocking_paranoia_level=1', $setup);
            self::assertStringContainsString('tx.detection_paranoia_level=2', $setup);
            self::assertStringContainsString('tx.blocking_inbound_anomaly_score=0', $setup);
            self::assertStringContainsString('tx.crs_validate_utf8_encoding=1', $setup);
            self::assertStringNotContainsString('.com/', $setup);
        }

        // Post-CRS 与单文件均覆盖 SafeLine JWT Cookie 与 TuraIDC 加密 Cookie 定向豁免（全小写 + (?i) 适配 Coraza 小写键名）
        $afterCrsActive = $this->activeLines((string) file_get_contents($modularFiles[4]));
        foreach ([$afterCrsActive, $singleActive] as $cookieRules) {
            self::assertStringContainsString('sl-session|sl_jwt_session|sl_jwt_sign|sl-challenge-jwt', $cookieRules);
            self::assertStringContainsString(
                '(?i)(?:(?:__host-)?tura_(?:client|admin)_session_v1|tura_console_area_ticket_[0-9]+|xsrf-token)',
                $cookieRules
            );
            self::assertStringNotContainsString('__Host-', $cookieRules);
            self::assertStringNotContainsString('XSRF-TOKEN', $cookieRules);
        }
    }

    public function test_caddy_l2_and_safeline_l3_handoff_templates_enforce_trust_boundaries(): void
    {
        $caddyfile = (string) file_get_contents(base_path('../deploy/security/coraza-waf/conf/Caddyfile.example'));
        self::assertStringContainsString('order coraza_waf first', $caddyfile);
        self::assertStringContainsString('trusted_proxies_strict', $caddyfile);
        self::assertStringContainsString('client_ip_headers CF-Connecting-IP', $caddyfile);
        self::assertStringContainsString('ocsp_stapling off', $caddyfile);
        self::assertStringContainsString('header_up X-Real-IP {client_ip}', $caddyfile);
        self::assertStringContainsString('header_up -CF-Connecting-IP', $caddyfile);
        self::assertStringContainsString('request>headers>Authorization delete', $caddyfile);
        self::assertStringContainsString('request>headers>Cookie delete', $caddyfile);
        self::assertStringContainsString('resp_headers>Set-Cookie delete', $caddyfile);
        self::assertStringContainsString('Include /etc/coraza/rules/25-turaidc-readonly-frontend.conf', $caddyfile);
        self::assertStringContainsString('Include /etc/coraza/rules/90-turaidc-after-crs.conf', $caddyfile);
        self::assertStringContainsString('response_header_timeout 3600s', $caddyfile);
        self::assertStringContainsString('respond "Misdirected Request" 421', $caddyfile);

        $stagingCaddyfile = (string) file_get_contents(base_path('../deploy/security/coraza-waf/conf/Caddyfile.staging.example'));
        foreach ([$caddyfile, $stagingCaddyfile] as $caddyConf) {
            self::assertSame(
                4,
                substr_count($caddyConf, 'header ?Strict-Transport-Security "max-age=31536000; includeSubDomains"'),
                '四个 HTTPS 站点均应声明条件 HSTS 头'
            );
            self::assertSame(
                4,
                substr_count($caddyConf, 'max_size 64KB'),
                '四个站点均应对 /.safeline/challenge/v2/* 施加 64KB 请求体上限'
            );
        }

        $compose = (string) file_get_contents(base_path('../deploy/security/coraza-waf/docker-compose.yaml.example'));
        $composeActive = $this->activeLines($compose);
        self::assertStringContainsString('size=384m', $composeActive);
        self::assertStringContainsString('mem_limit: 1024m', $composeActive);
        self::assertSame(4, substr_count($composeActive, 'selinux: z'));
        self::assertStringContainsString('- /etc/localtime:/etc/localtime:ro', $composeActive);
        self::assertStringNotContainsString('/etc/localtime:ro,z', $composeActive);

        $apiHandoff = (string) file_get_contents(base_path('../deploy/security/safeline-l3/IF_backend_api_l2.conf.example'));
        $frontendsHandoff = (string) file_get_contents(base_path('../deploy/security/safeline-l3/IF_backend_frontends_l2.conf.example'));
        foreach ([$apiHandoff, $frontendsHandoff] as $handoff) {
            self::assertStringContainsString('set_real_ip_from 127.0.0.1;', $handoff);
            self::assertStringContainsString('if ($realip_remote_addr != "127.0.0.1")', $handoff);
            self::assertStringContainsString('location ^~ /.safeline/', $handoff);
            self::assertStringContainsString('return 404;', $handoff);
            self::assertStringContainsString('proxy_set_header CF-Connecting-IP "";', $handoff);
            self::assertStringNotContainsString('172.22.223.10', $handoff);
            self::assertStringContainsString('http://<SAFELINE_CHAOS_IP>:8080/challenge/v2/;', $handoff);
            self::assertStringContainsString('client_max_body_size 64k;', $handoff);
        }
        self::assertSame(1, substr_count($apiHandoff, 'client_max_body_size 64k;'));
        self::assertSame(3, substr_count($frontendsHandoff, 'client_max_body_size 64k;'));
        self::assertStringContainsString('location ^~ /ws/vnc', $apiHandoff);
        self::assertStringContainsString('proxy_read_timeout 3600s;', $apiHandoff);
        self::assertStringContainsString('t1k_body_size 1024k;', $apiHandoff);
    }

    public function test_safeline_ce94_policy_template_matches_control_plane_schema_and_uses_deny_for_api(): void
    {
        $yaml = (string) file_get_contents(base_path('../deploy/security/safeline-turaidc-policy.example.yaml'));

        self::assertStringContainsString('schema: safeline-ce-9.4', $yaml);
        self::assertStringContainsString('management:', $yaml);
        self::assertStringContainsString('api_base:', $yaml);
        self::assertStringContainsString('persistent_block:', $yaml);
        self::assertStringContainsString('turaidc-zjmf-login-ip', $yaml);
        self::assertStringContainsString('turaidc-site-quote-ip', $yaml);
        self::assertStringContainsString('turaidc-vnc-token-exchange-ip', $yaml);
        self::assertStringContainsString('turaidc-install-wizard-ip', $yaml);
        self::assertStringNotContainsString('path_regex:', $yaml);

        // 核验每条 site_rate_limits 的 operator 属于 SafeLine CE 9.4 支持集合，且 API 站点不使用 HTML 质询 challenge_v1
        preg_match_all('/^\s+operator:\s*(\S+)/m', $yaml, $operators);
        self::assertNotEmpty($operators[1]);
        foreach ($operators[1] as $op) {
            self::assertContains($op, ['eq', 'prefix', 're', 'has'], "SafeLine CE 9.4 不支持 ACL operator: {$op}");
        }

        preg_match_all('/^\s+action:\s*(\S+)/m', $yaml, $actions);
        self::assertNotEmpty($actions[1]);
        foreach ($actions[1] as $action) {
            self::assertSame('deny', $action, 'JSON API 站点限流必须使用 deny，禁止返回 HTML 质询页');
        }
    }

    public function test_l4_waf_config_blocks_laravel_internal_probes_and_exempts_admin_security_and_log_summaries(): void
    {
        /** @var array<string, mixed> $wafConfig */
        $wafConfig = require base_path('config/waf.php');
        $scanner = new PayloadScanner($wafConfig);

        // 新增高置信路径规则必须拦截
        foreach ([
            '/_ignition/execute-solution',
            '/index.php/_ignition/health-check',
            '/api/horizon/api/stats',
            '/vendor/phpunit/phpunit/src/Util/PHP/eval-stdin.php',
            '/composer.json',
            '/wp-login.php',
            '/admin0419/login',
            '/login/v10/auth',
        ] as $maliciousPath) {
            $hit = $scanner->inspect(Request::create($maliciousPath, 'GET'));
            self::assertNotNull($hit, "L4 WAF 未拦截高置信扫描路径：{$maliciousPath}");
            self::assertSame('path', $hit['group']);
        }

        // 正常业务路径及含框架关键词的动态 slug 不受误伤
        foreach ([
            '/api/v2/site/ai-skill/cloud/SKILL.md',
            '/api/v2/site/products',
            '/api/v2/client/tickets',
            '/api/v2/client/auth/social/oauth/horizon/start',
            '/api/v2/admin/integration-plugins/phpunit-demo',
            '/api/v2/client/auth/social/oauth/telescope/start',
        ] as $cleanPath) {
            self::assertNull($scanner->inspect(Request::create($cleanPath, 'GET')), "正常路径被 L4 WAF 误伤：{$cleanPath}");
        }

        // 补齐后的 L4 豁免路径与 L2 对齐
        $except = (array) ($wafConfig['except'] ?? []);
        foreach ([
            'api/v2/admin/log-summaries*',
            'api/v2/admin/ticket-pre-reply-settings',
            'api/v2/open/tickets*',
            'api/v2/admin/security/email-blocks*',
            'api/v2/admin/security/ip-blocks*',
            'api/v2/admin/finance/reconciliations*',
        ] as $pattern) {
            self::assertContains($pattern, $except, "L4 WAF 缺少防误报豁免路径：{$pattern}");
        }
    }

    private function activeLines(string $content): string
    {
        $lines = array_filter(
            preg_split('/\r\n|\n|\r/', $content) ?: [],
            static fn (string $line): bool => ! str_starts_with(ltrim($line), '#')
        );

        return implode("\n", $lines);
    }
}

<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Support\SensitiveDataSanitizer;
use Tests\TestCase;

class SensitiveDataSanitizerTest extends TestCase
{
    public function test_sanitize_text_redacts_oauth_client_credentials_in_urls(): void
    {
        $message = 'cURL error for https://example.test/oauth/token?client_id=api-key&client_secret=secret-value&grant_type=client_credentials';

        $sanitized = SensitiveDataSanitizer::sanitizeText($message);

        $this->assertStringNotContainsString('api-key', $sanitized);
        $this->assertStringNotContainsString('secret-value', $sanitized);
        $this->assertStringContainsString('client_id="[REDACTED]"', $sanitized);
        $this->assertStringContainsString('client_secret="[REDACTED]"', $sanitized);
    }

    public function test_sanitize_text_redacts_pii_and_bearer_tokens(): void
    {
        $message = 'user demo@example.com phone 13800138000 ip 203.0.113.10 Authorization: Bearer abc.def.ghi';

        $sanitized = SensitiveDataSanitizer::sanitizeText($message);

        $this->assertStringNotContainsString('demo@example.com', $sanitized);
        $this->assertStringNotContainsString('13800138000', $sanitized);
        $this->assertStringNotContainsString('203.0.113.10', $sanitized);
        $this->assertStringNotContainsString('abc.def.ghi', $sanitized);
        $this->assertStringContainsString('[REDACTED_EMAIL]', $sanitized);
        $this->assertStringContainsString('[REDACTED_PHONE]', $sanitized);
        $this->assertStringContainsString('[REDACTED_IP]', $sanitized);
        $this->assertStringContainsString('Authorization: "[REDACTED]"', $sanitized);
    }

    public function test_authorization_headers_and_camel_case_credentials_are_fully_redacted(): void
    {
        foreach (['Basic', 'JWT', 'Bearer'] as $scheme) {
            $text = SensitiveDataSanitizer::sanitizeText("Authorization: {$scheme} synthetic-credential\nstatus=ok");
            $this->assertStringNotContainsString('synthetic-credential', $text);
            $this->assertStringContainsString('status=ok', $text);
        }

        $this->assertSame(['apiKey' => '[REDACTED]', 'refreshToken' => '[REDACTED]'],
            SensitiveDataSanitizer::sanitize(['apiKey' => 'synthetic', 'refreshToken' => 'synthetic']));
    }

    public function test_sanitize_redacts_identity_fields(): void
    {
        $sanitized = SensitiveDataSanitizer::sanitize([
            'email' => 'demo@example.com',
            'phone' => '13800138000',
            'account' => 'demo@example.com',
            'nested' => [
                'ip_address' => '203.0.113.10',
            ],
        ]);

        $this->assertSame('[REDACTED]', $sanitized['email'] ?? null);
        $this->assertSame('[REDACTED]', $sanitized['phone'] ?? null);
        $this->assertSame('[REDACTED]', $sanitized['account'] ?? null);
        $this->assertSame('[REDACTED]', $sanitized['nested']['ip_address'] ?? null);
    }

    public function test_sanitize_redacts_two_factor_oauth_intent_and_analytics_code(): void
    {
        $sanitized = SensitiveDataSanitizer::sanitize([
            'recovery_code' => 'ABCDE12345',
            'two_factor_code' => '246810',
            'twoFactorCode' => '135791',
            'old_code' => '654321',
            'social_register_intent' => 'intent-secret-48',
            'analytics_head_code' => '<script>window.__PRIVATE__=1;</script>',
        ]);

        $this->assertSame('[REDACTED]', $sanitized['recovery_code'] ?? null);
        $this->assertSame('[REDACTED]', $sanitized['two_factor_code'] ?? null);
        $this->assertSame('[REDACTED]', $sanitized['twoFactorCode'] ?? null);
        $this->assertSame('[REDACTED]', $sanitized['old_code'] ?? null);
        $this->assertSame('[REDACTED]', $sanitized['social_register_intent'] ?? null);
        $this->assertSame('[REDACTED]', $sanitized['analytics_head_code'] ?? null);

        $text = SensitiveDataSanitizer::sanitizeText(
            'recovery_code=ABCDE12345&two_factor_code=246810&old_code=654321&social_register_intent=intent-secret-48&analytics_head_code=head-secret-1 '
            .'recoveryCode=XYZ98765&twoFactorCode=135791&oldCode=112233&socialRegisterIntent=camel-intent-99&analyticsHeadCode=camel-head-2 '
            .'recovery-code: KEBAB54321 two-factor-code: 778899 status=ok'
        );
        $this->assertStringNotContainsString('ABCDE12345', $text);
        $this->assertStringNotContainsString('246810', $text);
        $this->assertStringNotContainsString('654321', $text);
        $this->assertStringNotContainsString('135791', $text);
        $this->assertStringNotContainsString('112233', $text);
        $this->assertStringNotContainsString('778899', $text);
        $this->assertStringNotContainsString('intent-secret-48', $text);
        $this->assertStringNotContainsString('head-secret-1', $text);
        $this->assertStringNotContainsString('XYZ98765', $text);
        $this->assertStringNotContainsString('camel-intent-99', $text);
        $this->assertStringNotContainsString('camel-head-2', $text);
        $this->assertStringNotContainsString('KEBAB54321', $text);
        $this->assertStringContainsString('status=ok', $text);
    }

    public function test_sanitize_redacts_kv_pairs_and_auth_secret_fields_and_query_params(): void
    {
        $sanitized = SensitiveDataSanitizer::sanitize([
            'recovery_codes' => ['RC11111111', 'RC22222222'],
            'otpauth_uri' => 'otpauth://totp/App:user?secret=JBSWY3DPEHPK3PXP&issuer=App',
            'code_verifier' => 'verifier-secret-999',
            'social_exchange' => 'exchange-secret-888',
            'attestation_object' => 'attest-secret-777',
            'settings' => [
                ['key' => 'api_key', 'value' => 'kv-api-secret-1', 'group' => 'sms'],
                ['name' => 'clientSecret', 'value' => 'kv-client-secret-2'],
                ['field' => 'recovery_codes', 'value' => ['RC33333333']],
                ['key' => 'provider_key', 'value' => 'zjmf_finance'],
                ['key' => 'site_name', 'value' => 'TuraIDC'],
            ],
        ]);

        $this->assertSame('[REDACTED]', $sanitized['recovery_codes'] ?? null);
        $this->assertSame('[REDACTED]', $sanitized['otpauth_uri'] ?? null);
        $this->assertSame('[REDACTED]', $sanitized['code_verifier'] ?? null);
        $this->assertSame('[REDACTED]', $sanitized['social_exchange'] ?? null);
        $this->assertSame('[REDACTED]', $sanitized['attestation_object'] ?? null);

        $this->assertSame('api_key', $sanitized['settings'][0]['key'] ?? null);
        $this->assertSame('[REDACTED]', $sanitized['settings'][0]['value'] ?? null);
        $this->assertSame('sms', $sanitized['settings'][0]['group'] ?? null);
        $this->assertSame('clientSecret', $sanitized['settings'][1]['name'] ?? null);
        $this->assertSame('[REDACTED]', $sanitized['settings'][1]['value'] ?? null);
        $this->assertSame('recovery_codes', $sanitized['settings'][2]['field'] ?? null);
        $this->assertSame('[REDACTED]', $sanitized['settings'][2]['value'] ?? null);
        // 非敏感元数据键与普通配置项值保持可读
        $this->assertSame('zjmf_finance', $sanitized['settings'][3]['value'] ?? null);
        $this->assertSame('TuraIDC', $sanitized['settings'][4]['value'] ?? null);

        $encoded = (string) json_encode($sanitized);
        foreach (['RC11111111', 'JBSWY3DPEHPK3PXP', 'verifier-secret-999', 'exchange-secret-888', 'attest-secret-777', 'kv-api-secret-1', 'kv-client-secret-2', 'RC33333333'] as $secret) {
            $this->assertStringNotContainsString($secret, $encoded);
        }

        $queryText = SensitiveDataSanitizer::sanitizeText(
            'https://idp.example.test/cb?secret=TOTPS3CR3T&code=AUTH999&code_verifier=VERIF888&social_exchange=EXCH777&state=public-ok'
        );
        $this->assertStringNotContainsString('TOTPS3CR3T', $queryText);
        $this->assertStringNotContainsString('AUTH999', $queryText);
        $this->assertStringNotContainsString('VERIF888', $queryText);
        $this->assertStringNotContainsString('EXCH777', $queryText);
        $this->assertStringContainsString('state=public-ok', $queryText);

        $deepEncodedName = '%73ecret';
        for ($i = 0; $i < 10; $i++) {
            $deepEncodedName = str_replace('%', '%25', $deepEncodedName);
        }
        $encodedPair = SensitiveDataSanitizer::sanitize([
            ['name' => 'api%5Fkey', 'value' => 'encoded-kv-secret-1'],
            ['name' => $deepEncodedName, 'value' => 'deep-kv-secret-2'],
        ]);
        $encodedPairJson = (string) json_encode($encodedPair);
        $this->assertStringNotContainsString('encoded-kv-secret-1', $encodedPairJson);
        $this->assertStringNotContainsString('deep-kv-secret-2', $encodedPairJson);
    }
}

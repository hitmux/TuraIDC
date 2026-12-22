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
            'old_code' => '654321',
            'social_register_intent' => 'intent-secret-48',
            'analytics_head_code' => '<script>window.__PRIVATE__=1;</script>',
        ]);

        $this->assertSame('[REDACTED]', $sanitized['recovery_code'] ?? null);
        $this->assertSame('[REDACTED]', $sanitized['old_code'] ?? null);
        $this->assertSame('[REDACTED]', $sanitized['social_register_intent'] ?? null);
        $this->assertSame('[REDACTED]', $sanitized['analytics_head_code'] ?? null);

        $text = SensitiveDataSanitizer::sanitizeText(
            'recovery_code=ABCDE12345&social_register_intent=intent-secret-48&analytics_head_code=head-secret-1 '
            .'recoveryCode=XYZ98765&socialRegisterIntent=camel-intent-99&analyticsHeadCode=camel-head-2 '
            .'recovery-code: KEBAB54321 status=ok'
        );
        $this->assertStringNotContainsString('ABCDE12345', $text);
        $this->assertStringNotContainsString('intent-secret-48', $text);
        $this->assertStringNotContainsString('head-secret-1', $text);
        $this->assertStringNotContainsString('XYZ98765', $text);
        $this->assertStringNotContainsString('camel-intent-99', $text);
        $this->assertStringNotContainsString('camel-head-2', $text);
        $this->assertStringNotContainsString('KEBAB54321', $text);
        $this->assertStringContainsString('status=ok', $text);
    }
}

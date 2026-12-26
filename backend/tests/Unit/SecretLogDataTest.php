<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Models\Payment;
use App\Support\ProtectLogSecrets;
use App\Support\SecretLogData;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use Tests\TestCase;

final class SecretLogDataTest extends TestCase
{
    public function test_secrets_are_fingerprinted_while_business_fields_remain_complete(): void
    {
        config(['logging.fingerprint_key' => str_repeat('synthetic', 8), 'logging.fingerprint_key_id' => 'test-1']);
        $secret = 'synthetic-secret-123';
        $data = ['key' => $secret, 'nested' => ['secret' => $secret], 'code' => 10000, 'ip' => '192.0.2.1', 'username' => '业务账号'];
        $result = SecretLogData::sanitize($data);
        $this->assertSame(10000, $result['code']);
        $this->assertSame('192.0.2.1', $result['ip']);
        $this->assertSame('业务账号', $result['username']);
        $this->assertStringNotContainsString($secret, json_encode($result));
        $this->assertSame(SecretLogData::fingerprint($secret, 'test'), SecretLogData::fingerprint($secret, 'test'));
        $this->assertNotSame(SecretLogData::fingerprint($secret, 'one'), SecretLogData::fingerprint($secret, 'two'));
        foreach (['https://gateway.test/?key='.$secret, 'failure k%65y='.rawurlencode($secret), '{"key":"'.$secret.'"}', 'Authorization: Bearer '.$secret] as $text) {
            $this->assertStringNotContainsString($secret, SecretLogData::text($text));
        }
        $payment = new Payment;
        $payment->callback_raw = $data;
        $this->assertStringNotContainsString($secret, $payment->getAttributes()['callback_raw']);
    }

    public function test_final_logger_processor_removes_wrapped_exception_secrets(): void
    {
        config(['logging.fingerprint_key' => str_repeat('synthetic', 8), 'logging.fingerprint_key_id' => 'test-1']);
        $handler = new TestHandler;
        $logger = new \Illuminate\Log\Logger(new Logger('secret-test', [$handler]));
        (new ProtectLogSecrets)($logger);
        $cause = new \LogicException('Authorization: Bearer synthetic-original-token');
        $exception = new \RuntimeException('password=synthetic-password', previous: $cause);
        $logger->error('https://gateway.test/?key=synthetic-log-key', [
            'exception' => $exception,
            'code' => 10000, 'ip' => '192.0.2.1',
        ]);
        $record = $handler->getRecords()[0];
        $encoded = json_encode([$record->message, $record->context]);
        $this->assertStringNotContainsString('synthetic-log-key', $encoded);
        $this->assertStringNotContainsString('synthetic-password', $encoded);
        $this->assertStringNotContainsString('synthetic-original-token', $encoded);
        $loggedException = $record->context['exception'];
        $this->assertSame(\RuntimeException::class, $loggedException['type']);
        $this->assertSame(__FILE__, $loggedException['file']);
        $this->assertSame($exception->getLine(), $loggedException['line']);
        $this->assertSame(__FUNCTION__, $loggedException['trace'][0]['function']);
        $this->assertSame(\LogicException::class, $loggedException['previous']['type']);
        $this->assertSame($cause->getLine(), $loggedException['previous']['line']);
        $this->assertStringContainsString('[SECRET:hmac-sha256-v1:test-1:', $loggedException['previous']['message']);
        $this->assertSame(10000, $record->context['code']);
        $this->assertSame('192.0.2.1', $record->context['ip']);
    }

    public function test_exception_context_limits_trace_and_causes_and_omits_arguments(): void
    {
        $previous = null;
        for ($index = 0; $index < 6; $index++) {
            $previous = new \LogicException('原因 '.$index, previous: $previous);
        }
        $ignoreArgs = ini_get('zend.exception_ignore_args');
        ini_set('zend.exception_ignore_args', '0');
        try {
            $exception = $this->exceptionWithDeepTrace(25, $previous, 'synthetic-argument', (object) ['payload' => 'synthetic-object']);
        } finally {
            ini_set('zend.exception_ignore_args', (string) $ignoreArgs);
        }

        $this->assertContains('synthetic-argument', $exception->getTrace()[0]['args']);
        $context = SecretLogData::sanitize($exception);
        $this->assertCount(20, $context['trace']);
        $this->assertTrue($context['trace_truncated']);
        $this->assertStringNotContainsString('synthetic-', (string) json_encode($context));
        foreach ($context['trace'] as $frame) {
            $this->assertArrayNotHasKey('args', $frame);
            $this->assertArrayNotHasKey('object', $frame);
        }
        for ($depth = 1; $depth < 5; $depth++) {
            $context = $context['previous'];
        }
        $this->assertSame('原因 2', $context['message']);
        $this->assertTrue($context['previous_truncated']);
        $this->assertArrayNotHasKey('previous', $context);
    }

    private function exceptionWithDeepTrace(int $remaining, \Throwable $previous, string $argument, object $object): \RuntimeException
    {
        if ($remaining === 0) {
            return new \RuntimeException('异常', previous: $previous);
        }

        return $this->exceptionWithDeepTrace($remaining - 1, $previous, $argument, $object);
    }

    public function test_final_logger_processor_preserves_task_and_provider_identifiers(): void
    {
        foreach (['', str_repeat('synthetic', 8)] as $key) {
            config(['logging.fingerprint_key' => $key, 'logging.fingerprint_key_id' => 'test-1']);
            $handler = new TestHandler;
            $logger = new \Illuminate\Log\Logger(new Logger('secret-test', [$handler]));
            (new ProtectLogSecrets)($logger);
            $logger->info('调度供应商任务', [
                'provider_key' => 'zjmf_finance',
                'taskKey' => 'upstream:stock-sync',
                'provider_api_key' => 'synthetic-provider-secret',
                'nested' => ['task_key' => ['id' => 'scheduler:refresh', 'key' => 'synthetic-nested-secret']],
                'details' => ['provider_key' => 'Authorization: Bearer synthetic-text-secret'],
            ]);

            $context = $handler->getRecords()[0]->context;
            $this->assertSame('zjmf_finance', $context['provider_key']);
            $this->assertSame('upstream:stock-sync', $context['taskKey']);
            $this->assertSame('scheduler:refresh', $context['nested']['task_key']['id']);
            $marker = $key === '' ? '[SECRET:fingerprint-unavailable]' : '[SECRET:hmac-sha256-v1:test-1:';
            $this->assertStringStartsWith($marker, $context['provider_api_key']);
            $this->assertStringStartsWith($marker, $context['nested']['task_key']['key']);
            $this->assertStringContainsString($marker, $context['details']['provider_key']);
            $this->assertStringNotContainsString('synthetic-', (string) json_encode($context));
        }
    }

    public function test_encoded_separators_and_basic_authorization_cannot_leak_secret_suffixes(): void
    {
        config(['logging.fingerprint_key' => str_repeat('a', 32), 'logging.fingerprint_key_id' => 'edge']);
        foreach ([
            '{"password":"prefix%22secret-suffix","code":200}',
            'https://gateway.test/?key=%22prefix%22secret-suffix&code=200',
            'https://gateway.test/?k%65y=prefix%26secret-suffix&code=200',
            'Authorization: Basic secret-suffix',
            'password=prefix secret-suffix',
            json_encode(json_encode(['password' => 'secret-suffix', 'code' => 200])),
        ] as $text) {
            $safe = SecretLogData::text($text);
            $this->assertStringNotContainsString('secret-suffix', $safe);
            $this->assertSame($safe, SecretLogData::text($safe));
        }
        $structured = SecretLogData::sanitize(['apiKey' => 'secret-suffix', '%70assword' => 'secret-suffix', 'code' => 200]);
        $this->assertStringNotContainsString('secret-suffix', json_encode($structured));
        $this->assertSame(200, $structured['code']);
    }

    public function test_missing_key_and_rotation_never_fall_back_to_plaintext(): void
    {
        config(['logging.fingerprint_key' => '', 'logging.fingerprint_key_id' => '']);
        $this->assertSame('[SECRET:fingerprint-unavailable]', SecretLogData::fingerprint('secret', 'test'));
        config(['logging.fingerprint_key' => str_repeat('a', 32), 'logging.fingerprint_key_id' => 'one']);
        $before = SecretLogData::fingerprint('secret', 'test');
        config(['logging.fingerprint_key' => str_repeat('b', 32), 'logging.fingerprint_key_id' => 'two']);
        $this->assertNotSame($before, SecretLogData::fingerprint('secret', 'test'));
    }

    public function test_recovery_code_and_social_register_intent_are_fingerprinted(): void
    {
        config(['logging.fingerprint_key' => str_repeat('s', 32), 'logging.fingerprint_key_id' => 'test-rc']);
        $recovery = 'REC-SECRET-999';
        $twoFactorCode = '246810';
        $intent = 'INTENT-SECRET-888';

        $structured = SecretLogData::sanitize([
            'recovery_code' => $recovery,
            'recoveryCode' => $recovery,
            'two_factor_code' => $twoFactorCode,
            'twoFactorCode' => $twoFactorCode,
            'two-factor-code' => $twoFactorCode,
            'social_register_intent' => $intent,
            'social-register-intent' => $intent,
        ]);
        $encoded = (string) json_encode($structured);
        $this->assertStringNotContainsString($recovery, $encoded);
        $this->assertStringNotContainsString($twoFactorCode, $encoded);
        $this->assertStringNotContainsString($intent, $encoded);

        $text = SecretLogData::text("recovery_code={$recovery}&two_factor_code={$twoFactorCode}&social_register_intent={$intent}");
        $this->assertStringNotContainsString($recovery, $text);
        $this->assertStringNotContainsString($twoFactorCode, $text);
        $this->assertStringNotContainsString($intent, $text);
    }

    public function test_kv_pairs_and_new_auth_secret_fields_are_fingerprinted_while_bare_key_stays_fingerprinted(): void
    {
        config(['logging.fingerprint_key' => str_repeat('k', 32), 'logging.fingerprint_key_id' => 'test-kv']);

        $topSecret = 'test-top-level-key-secret-1';
        $nestedSecret = 'test-nested-key-secret-2';
        $kvSecret1 = 'kv-api-key-secret-3';
        $kvSecret2 = 'kv-client-secret-4';
        $kvCodes = ['RC-KV-001', 'RC-KV-002'];
        $otpauth = 'otpauth://totp/App:user?secret=JBSWY3DPEHPK3PXP&issuer=App';

        $structured = SecretLogData::sanitize([
            'key' => $topSecret,
            'nested' => ['key' => $nestedSecret],
            'recovery_codes' => ['RC-TOP-001'],
            'otpauth_uri' => $otpauth,
            'code_verifier' => 'pkce-verifier-secret',
            'social_exchange' => 'social-exchange-secret',
            'attestation_object' => 'webauthn-attest-secret',
            'items' => [
                ['key' => 'api_key', 'value' => $kvSecret1, 'group' => 'sms'],
                ['name' => 'clientSecret', 'value' => $kvSecret2],
                ['field' => 'recovery_codes', 'value' => $kvCodes],
            ],
        ]);

        // 顶层与嵌套普通 key => secret 必须保持严格指纹化
        $this->assertStringStartsWith('[SECRET:hmac-sha256-v1:test-kv:', (string) $structured['key']);
        $this->assertStringStartsWith('[SECRET:hmac-sha256-v1:test-kv:', (string) $structured['nested']['key']);

        // {key|name|field, value} 键值对保留元数据键名可读，value 按 kv:<field> 指纹化
        $this->assertSame('api_key', $structured['items'][0]['key']);
        $this->assertSame('sms', $structured['items'][0]['group']);
        $this->assertSame(SecretLogData::fingerprint($kvSecret1, 'kv:api_key'), $structured['items'][0]['value']);

        $this->assertSame('clientSecret', $structured['items'][1]['name']);
        $this->assertSame(SecretLogData::fingerprint($kvSecret2, 'kv:client_secret'), $structured['items'][1]['value']);

        $this->assertSame('recovery_codes', $structured['items'][2]['field']);
        $this->assertStringStartsWith('[SECRET:hmac-sha256-v1:test-kv:', (string) $structured['items'][2]['value']);

        $encoded = (string) json_encode($structured);
        foreach ([
            $topSecret,
            $nestedSecret,
            $kvSecret1,
            $kvSecret2,
            'RC-KV-001',
            'RC-TOP-001',
            'JBSWY3DPEHPK3PXP',
            'pkce-verifier-secret',
            'social-exchange-secret',
            'webauthn-attest-secret',
        ] as $secret) {
            $this->assertStringNotContainsString($secret, $encoded);
        }

        // 防止裸密钥 + value 兄弟键绕过指纹化，以及超深 URL 编码（10 层嵌套）绕过
        $deepEncodedName = '%73ecret';
        for ($i = 0; $i < 10; $i++) {
            $deepEncodedName = str_replace('%', '%25', $deepEncodedName);
        }
        $tricky = SecretLogData::sanitize([
            ['key' => 'sk_live_secret_12345', 'value' => 'foo'],
            ['name' => $deepEncodedName, 'value' => 'deep-real-secret-999'],
        ]);
        $trickyJson = (string) json_encode($tricky);
        $this->assertStringNotContainsString('sk_live_secret_12345', $trickyJson);
        $this->assertStringNotContainsString('deep-real-secret-999', $trickyJson);
    }
}

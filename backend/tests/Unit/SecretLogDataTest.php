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
        $handler = new TestHandler;
        $logger = new \Illuminate\Log\Logger(new Logger('secret-test', [$handler]));
        (new ProtectLogSecrets)($logger);
        $logger->error('https://gateway.test/?key=synthetic-log-key', [
            'exception' => new \RuntimeException('password=synthetic-password'),
            'code' => 10000, 'ip' => '192.0.2.1',
        ]);
        $record = $handler->getRecords()[0];
        $encoded = json_encode([$record->message, $record->context]);
        $this->assertStringNotContainsString('synthetic-log-key', $encoded);
        $this->assertStringNotContainsString('synthetic-password', $encoded);
        $this->assertSame(10000, $record->context['code']);
        $this->assertSame('192.0.2.1', $record->context['ip']);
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
}

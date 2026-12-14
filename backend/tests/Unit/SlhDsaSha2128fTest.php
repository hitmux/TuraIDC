<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Integrations\Plugins\SlhDsaSha2128f;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/**
 * NIST FIPS 205 SLH-DSA-SHA2-128f 纯哈希后量子签名单元测试与 OpenSSL 3.5 KAT 互操作验证。
 */
class SlhDsaSha2128fTest extends TestCase
{
    public function test_keypair_sign_and_verify_roundtrip(): void
    {
        $seed = hash('sha256', 'turaidc-slh-dsa-seed-a', true).substr(hash('sha256', 'turaidc-slh-dsa-seed-b', true), 0, 16);
        $kp = SlhDsaSha2128f::generateKeyPair($seed);

        $this->assertSame(SlhDsaSha2128f::PUBLIC_KEY_BYTES, strlen($kp['public_key']));
        $this->assertSame(SlhDsaSha2128f::SECRET_KEY_BYTES, strlen($kp['secret_key']));
        $this->assertSame($kp['public_key'], SlhDsaSha2128f::publicKeyFromSecretKey($kp['secret_key']));

        $message = '{"schema":1,"plugins":[{"slug":"ai_assistant"}]}';
        $signature = SlhDsaSha2128f::sign($message, $kp['secret_key']);

        $this->assertSame(SlhDsaSha2128f::SIGNATURE_BYTES, strlen($signature));
        $this->assertTrue(SlhDsaSha2128f::verify($message, $signature, $kp['public_key']));

        // 篡改消息、签名、公钥、上下文均必须失败
        $this->assertFalse(SlhDsaSha2128f::verify($message.' ', $signature, $kp['public_key']));

        $tamperedSig = $signature;
        $tamperedSig[1024] = chr(ord($tamperedSig[1024]) ^ 0x01);
        $this->assertFalse(SlhDsaSha2128f::verify($message, $tamperedSig, $kp['public_key']));

        $tamperedPub = $kp['public_key'];
        $tamperedPub[0] = chr(ord($tamperedPub[0]) ^ 0x80);
        $this->assertFalse(SlhDsaSha2128f::verify($message, $signature, $tamperedPub));

        $this->assertFalse(SlhDsaSha2128f::verify($message, $signature, $kp['public_key'], 'wrong-context'));
    }

    public function test_deterministic_signing_and_context_domain_separation(): void
    {
        $seed = str_repeat("\x11", 48);
        $kp = SlhDsaSha2128f::generateKeyPair($seed);
        $optRand = substr($kp['public_key'], 0, SlhDsaSha2128f::N);

        $sig1 = SlhDsaSha2128f::sign('domain-test', $kp['secret_key'], 'plugin-index', $optRand);
        $sig2 = SlhDsaSha2128f::sign('domain-test', $kp['secret_key'], 'plugin-index', $optRand);

        $this->assertSame($sig1, $sig2);
        $this->assertTrue(SlhDsaSha2128f::verify('domain-test', $sig1, $kp['public_key'], 'plugin-index'));
        $this->assertFalse(SlhDsaSha2128f::verify('domain-test', $sig1, $kp['public_key'], ''));
    }

    public function test_verifies_openssl_35_fips_205_known_answer_vector(): void
    {
        $fixturePath = dirname(__DIR__).'/Fixtures/slh-dsa-sha2-128f-openssl-kat.json';
        $this->assertFileExists($fixturePath);

        /** @var array{algorithm: string, message: string, public_key_base64: string, signature_base64: string} $kat */
        $kat = json_decode((string) file_get_contents($fixturePath), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame(SlhDsaSha2128f::ALGORITHM, $kat['algorithm']);
        $publicKey = base64_decode($kat['public_key_base64'], true);
        $signature = base64_decode($kat['signature_base64'], true);

        $this->assertIsString($publicKey);
        $this->assertIsString($signature);
        $this->assertSame(SlhDsaSha2128f::PUBLIC_KEY_BYTES, strlen($publicKey));
        $this->assertSame(SlhDsaSha2128f::SIGNATURE_BYTES, strlen($signature));
        $this->assertTrue(SlhDsaSha2128f::verify($kat['message'], $signature, $publicKey));
        $this->assertFalse(SlhDsaSha2128f::verify($kat['message'].'!', $signature, $publicKey));
    }

    public function test_verify_rejects_malformed_lengths(): void
    {
        $this->assertFalse(SlhDsaSha2128f::verify('msg', str_repeat("\x00", 64), str_repeat("\x00", 32)));
        $this->assertFalse(SlhDsaSha2128f::verify('msg', str_repeat("\x00", SlhDsaSha2128f::SIGNATURE_BYTES), str_repeat("\x00", 31)));
        $this->assertFalse(SlhDsaSha2128f::verify('msg', str_repeat("\x00", SlhDsaSha2128f::SIGNATURE_BYTES), str_repeat("\x00", 32), str_repeat('a', 256)));
    }

    public function test_empty_message_and_max_context_roundtrip(): void
    {
        $kp = SlhDsaSha2128f::generateKeyPair(str_repeat("\x22", 48));
        $maxContext = str_repeat('c', 255);
        $optRand = substr($kp['public_key'], 0, SlhDsaSha2128f::N);

        $sig = SlhDsaSha2128f::sign('', $kp['secret_key'], $maxContext, $optRand);

        $this->assertTrue(SlhDsaSha2128f::verify('', $sig, $kp['public_key'], $maxContext));
        $this->assertFalse(SlhDsaSha2128f::verify('', $sig, $kp['public_key'], str_repeat('c', 254)));
    }

    public function test_sign_rejects_invalid_secret_key_length(): void
    {
        $this->expectException(InvalidArgumentException::class);
        SlhDsaSha2128f::sign('msg', str_repeat("\x00", 32));
    }

    public function test_invalid_seed_context_and_opt_rand_throw(): void
    {
        $kp = SlhDsaSha2128f::generateKeyPair(str_repeat("\x33", 48));

        try {
            SlhDsaSha2128f::generateKeyPair(str_repeat("\x00", 47));
            $this->fail('47 字节种子应抛出异常');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        try {
            SlhDsaSha2128f::publicKeyFromSecretKey(str_repeat("\x00", 63));
            $this->fail('63 字节私钥应抛出异常');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        try {
            SlhDsaSha2128f::sign('msg', $kp['secret_key'], str_repeat('x', 256));
            $this->fail('超长上下文应抛出异常');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        try {
            SlhDsaSha2128f::sign('msg', $kp['secret_key'], '', str_repeat("\x00", 15));
            $this->fail('15 字节随机化因子应抛出异常');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }
    }
}

<?php

declare(strict_types=1);

namespace Tests\Unit\Casts;

use App\Casts\LegacyEncrypted;
use App\Casts\StrictEncrypted;
use App\Models\OAuthProvider;
use App\Models\UserTwoFactor;
use App\Services\Auth\OAuth\GenericOAuth2Driver;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class LegacyEncryptedTest extends TestCase
{
    public function test_legacy_encrypted_rethrows_decrypt_exception_for_wrong_key_envelope_and_keeps_plaintext_compatible(): void
    {
        $cast = new LegacyEncrypted;
        $otherEncrypter = new Encrypter(random_bytes(32), 'AES-256-CBC');
        $wrongKeyEnvelope = $otherEncrypter->encryptString('110101199001011234');

        // 历史明文 id_card 仍兼容可读
        $this->assertSame('110101199001011234', $cast->get(null, 'id_card', '110101199001011234', []));
        $this->assertSame('', $cast->get(null, 'id_card', null, []));
        $this->assertSame('', $cast->get(null, 'id_card', '', []));

        // 符合 Laravel 加密信封结构（iv/value/mac）但密钥不匹配时必须 fail-closed 抛 DecryptException
        $this->assertTrue(LegacyEncrypted::looksLikeEncryptedPayload($wrongKeyEnvelope));
        $this->expectException(DecryptException::class);
        $cast->get(null, 'id_card', $wrongKeyEnvelope, []);
    }

    public function test_strict_encrypted_and_models_fail_closed_on_wrong_key_and_never_send_ciphertext(): void
    {
        $otherEncrypter = new Encrypter(random_bytes(32), 'AES-256-CBC');
        $wrongTotpCipher = $otherEncrypter->encryptString('JBSWY3DPEHPK3PXP');
        $wrongOAuthCipher = $otherEncrypter->encryptString('oauth-secret-plain');

        // StrictEncrypted 对任意非空不可解密值（含纯文本）都 fail-closed
        $strictCast = new StrictEncrypted;
        $this->assertSame('', $strictCast->get(null, 'secret_cipher', '', []));
        $this->assertSame('', $strictCast->get(null, 'secret_cipher', null, []));

        try {
            $strictCast->get(null, 'secret_cipher', 'plain-not-encrypted', []);
            $this->fail('StrictEncrypted 不得放行未加密字符串');
        } catch (DecryptException) {
            $this->addToAssertionCount(1);
        }

        // UserTwoFactor.secret_cipher 错密钥时抛 DecryptException
        $twoFactor = new UserTwoFactor;
        $twoFactor->setRawAttributes(['secret_cipher' => $wrongTotpCipher], true);

        try {
            $twoFactor->getAttribute('secret_cipher');
            $this->fail('UserTwoFactor 错密钥读取 secret_cipher 必须抛 DecryptException');
        } catch (DecryptException) {
            $this->addToAssertionCount(1);
        }

        // OAuthProvider.client_secret_cipher 错密钥时抛 DecryptException，且绝不把密文发给上游 token_url
        $provider = new OAuthProvider;
        $provider->setRawAttributes([
            'code' => 'wrong-key-oidc',
            'driver' => OAuthProvider::DRIVER_OAUTH2,
            'client_id' => 'cid',
            'client_secret_cipher' => $wrongOAuthCipher,
            'auth_url' => 'https://idp.example.test/authorize',
            'token_url' => 'https://idp.example.test/token',
            'userinfo_url' => 'https://idp.example.test/userinfo',
        ], true);

        Http::fake();
        $driver = new GenericOAuth2Driver;

        try {
            $driver->exchangeCode($provider, 'auth-code-1', 'https://api.example.test/callback');
            $this->fail('OAuthProvider 错密钥换取 token 必须抛 DecryptException');
        } catch (DecryptException) {
            $this->addToAssertionCount(1);
        }

        Http::assertNothingSent();
    }
}

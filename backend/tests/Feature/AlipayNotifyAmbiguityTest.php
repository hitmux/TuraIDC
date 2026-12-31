<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Http\Middleware\VerifyAlipayCallbackSignature;
use App\Services\Integrations\Plugins\PluginFileLoader;
use App\Services\Integrations\Plugins\PluginScanner;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;
use TuraIDC\Plugins\Gateways\AliPay\Lib\AlipayClient;

/**
 * 支付宝当面付异步通知验签的「签名串歧义」护栏。
 *
 * 支付宝的待签名串是 urldecode(http_build_query($params))：键或值里带 & / =
 * 就能让同一串签名被重新切分成另一组参数（同平台其他商户的合法回调可被改写
 * 成指向本站账单）；数组/对象不被签名串覆盖却会被下游当标量消费。两类都必须拒。
 */
class AlipayNotifyAmbiguityTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $manifest = app(PluginScanner::class)->requireManifest('payment', 'ali_pay');
        app(PluginFileLoader::class)->ensureLoaded($manifest);
    }

    /**
     * @return array{private_key:string, public_key:string}
     */
    private function rsaKeyPair(): array
    {
        $configPath = tempnam(sys_get_temp_dir(), 'turaidc-openssl-');
        $config = "[req]\ndistinguished_name=req_distinguished_name\n[req_distinguished_name]\n";
        file_put_contents($configPath, $config);

        try {
            $key = openssl_pkey_new([
                'config' => $configPath,
                'private_key_bits' => 2048,
                'private_key_type' => OPENSSL_KEYTYPE_RSA,
            ]);
            openssl_pkey_export($key, $privateKey, null, ['config' => $configPath]);
            $details = openssl_pkey_get_details($key);

            // AlipayClient 的配置口径是纯 base64 公钥体（它会自己补 PEM 头）
            $rawPublicKey = preg_replace('/-----[^-]+-----|\s+/', '', (string) $details['key']);

            return ['private_key' => $privateKey, 'public_key' => (string) $rawPublicKey];
        } finally {
            if (is_file($configPath)) {
                unlink($configPath);
            }
        }
    }

    private function sign(array $payload, string $privateKey): string
    {
        $params = $payload;
        unset($params['sign'], $params['sign_type']);
        ksort($params);
        $pairs = [];
        foreach ($params as $key => $value) {
            if ($value === null || $value === '' || is_array($value) || is_object($value)) {
                continue;
            }
            $pairs[] = $key.'='.(string) $value;
        }
        openssl_sign(urldecode(http_build_query($params)), $signature, $privateKey, OPENSSL_ALGO_SHA256);

        return base64_encode($signature);
    }

    public function test_valid_rsa_notify_verifies_and_ambiguous_fields_are_rejected(): void
    {
        $keys = $this->rsaKeyPair();
        $client = new AlipayClient([
            'alipay_app_id' => '2026000000000001',
            'alipay_public_key' => $keys['public_key'],
        ]);

        $payload = [
            'app_id' => '2026000000000001',
            'out_trade_no' => 'PAY202612240001',
            'trade_no' => 'ALI202612240001',
            'trade_status' => 'TRADE_SUCCESS',
            'total_amount' => '12.30',
            'sign_type' => 'RSA2',
        ];
        $payload['sign'] = $this->sign($payload, $keys['private_key']);

        $this->assertTrue($client->verifyNotify($payload), '合法签名必须通过');

        // 把 pid 风格的值塞进相邻字段：签名串字节不变（同平台另一商户的合法回调被改写）
        $forged = $payload;
        $forged['app_id'] = '2026000000000001&x=1';
        $this->assertFalse($client->verifyNotify($forged), '值里带 & 的字段必须拒绝');

        $withArray = $payload;
        $withArray['total_amount'] = ['12.30'];
        $this->assertFalse($client->verifyNotify($withArray), '数组字段必须拒绝');

        $withAmbiguousEmptyKey = $payload;
        $withAmbiguousEmptyKey['foo&app_id=evil'] = '';
        $this->assertFalse($client->verifyNotify($withAmbiguousEmptyKey), '键名含 & 且值为空的字段也必须拒绝');
    }

    public function test_precreate_sanitizes_sign_separators_in_subject(): void
    {
        $keys = $this->rsaKeyPair();
        $rawPrivateKey = (string) preg_replace('/-----[^-]+-----|\s+/', '', $keys['private_key']);
        config(['alipay.gateway' => 'https://openapi.alipay.example.test/gateway.do']);

        $client = new AlipayClient([
            'app_id' => '2026000000000001',
            'private_key' => $rawPrivateKey,
            'alipay_public_key' => $keys['public_key'],
        ]);

        Http::fake([
            'openapi.alipay.example.test/*' => Http::response([
                'alipay_trade_precreate_response' => [
                    'code' => '10000',
                    'msg' => 'Success',
                    'qr_code' => 'https://qr.alipay.com/bax123456',
                ],
            ], 200),
        ]);

        $client->precreate(
            'PAY202612240002',
            19.90,
            'VPS & Cloud = Pro',
            '30m'
        );

        Http::assertSent(static function (Request $request): bool {
            $bizContent = json_decode((string) ($request->data()['biz_content'] ?? ''), true);
            $subject = (string) ($bizContent['subject'] ?? '');

            return $subject !== '' && ! str_contains($subject, '&') && ! str_contains($subject, '=');
        });
    }

    public function test_alipay_callback_middleware_rejects_raw_php_key_aliasing_and_duplicate_keys(): void
    {
        $middleware = app(VerifyAlipayCallbackSignature::class);
        $next = static fn () => response('success', 200);

        $aliasedRequest = \Illuminate\Http\Request::create(
            '/api/v1/payment/alipay/notify?out.trade.no=PAY1&trade_status=TRADE_SUCCESS',
            'POST'
        );
        $this->assertSame(401, $middleware->handle($aliasedRequest, $next)->getStatusCode());

        $duplicateBodyRequest = \Illuminate\Http\Request::create(
            '/api/v1/payment/alipay/notify',
            'POST',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/x-www-form-urlencoded'],
            'out_trade_no=PAY1&out_trade_no=PAY2&trade_status=TRADE_SUCCESS'
        );
        $this->assertSame(401, $middleware->handle($duplicateBodyRequest, $next)->getStatusCode());
    }
}

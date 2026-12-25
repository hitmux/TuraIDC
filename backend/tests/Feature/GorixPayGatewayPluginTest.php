<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Constants\PaymentGatewayCode;
use App\Exceptions\BusinessException;
use App\Services\Integrations\Payments\Data\PaymentRefundRequest;
use App\Services\Integrations\Plugins\PluginFileLoader;
use App\Services\Integrations\Plugins\PluginScanner;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;
use TuraIDC\Plugins\Gateways\Gorixpay\GorixPayPlugin;
use TuraIDC\Plugins\Gateways\Gorixpay\Lib\GorixPayClient;

/**
 * GorixPay 独立网关插件。
 *
 * 拆分前的 epay 插件把「易支付协议」与「GorixPay」混在一个 sign_type 选项里，
 * 版本（V1/V2）与品牌都不清晰。本文件钉住拆分后的契约：
 * 默认 V2、V2 走 /api/pay/create 且响应验签、V1 回退 mapi.php、
 * 通知地址指向 gorixpay 自己的回调、以及易支付插件那条安全提醒。
 */
class GorixPayGatewayPluginTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'app.name' => '财务测试',
            'app.url' => 'https://api.example.test',
            'app.frontend_url' => 'https://pay.example.test',
            'app.client_console_url' => 'https://console.example.test',
        ]);
    }

    public function test_manifest_defaults_to_v2_and_no_longer_mixes_sign_type(): void
    {
        $manifest = app(PluginScanner::class)->requireManifest('payment', 'gorixpay');

        $this->assertSame(PaymentGatewayCode::GORIXPAY, $manifest->key);
        $this->assertSame(GorixPayPlugin::class, $manifest->entryClass);
        $this->assertContains('precreate', $manifest->capabilities);
        $this->assertContains('notify_verify', $manifest->capabilities);

        $schema = collect($manifest->configSchema)->keyBy('key');

        // 版本选择：默认 V2，两个选项（configSchema 是规范化结构，默认值落在 default）
        $this->assertSame('V2', $schema['version']['default'] ?? null);
        $this->assertSame(
            ['V2', 'V1'],
            array_column($schema['version']['options'] ?? [], 'value')
        );

        // 拆分后不该再把版本藏在 sign_type 里
        $this->assertArrayNotHasKey('sign_type', $schema->all());
        // V1/V2 各自需要的密钥项都在
        foreach (['merchant_id', 'api_endpoint', 'merchant_key', 'merchant_private_key', 'platform_public_key'] as $key) {
            $this->assertArrayHasKey($key, $schema->all());
        }
    }

    public function test_v2_precreate_calls_pay_create_with_rsa_timestamp_and_verifies_response(): void
    {
        $this->loadPlugin();
        $keys = $this->rsaKeyPair();
        $sent = [];
        $sentUrl = '';

        Http::fake(function ($request) use (&$sent, &$sentUrl, $keys) {
            $sentUrl = $request->url();
            parse_str($request->body(), $sent);

            // 模拟平台：响应由平台私钥签名
            $body = [
                'code' => 0,
                'trade_no' => 'GX20261213001',
                'pay_type' => 'jump',
                'pay_info' => 'https://gorix.example.test/cashier.php?trade_no=GX20261213001',
                'timestamp' => (string) time(),
                'sign_type' => 'RSA',
            ];
            $body['sign'] = $this->rsaSign($this->canonicalString($body), $keys['private_key']);

            return Http::response($body);
        });

        $client = new GorixPayClient($this->config([
            'merchant_private_key' => $keys['private_key'],
            'platform_public_key' => $keys['public_key'],
        ]));

        $result = $client->precreate('ORDER001', 12.3, '图拉云 测试订单');

        $this->assertSame(
            'https://gorix.example.test/cashier.php?trade_no=GX20261213001',
            $result['qr_code']
        );
        $this->assertStringContainsString('/api/pay/create', $sentUrl);
        $this->assertSame('RSA', $sent['sign_type'] ?? null);
        $this->assertNotSame('', (string) ($sent['timestamp'] ?? ''));
        $this->assertSame('web', $sent['method'] ?? null);
        // 回调必须打到 gorixpay 自己的地址，而不是 epay 的
        $this->assertSame(
            'https://api.example.test/api/v2/client/payment/notify/gorixpay',
            $sent['notify_url'] ?? null
        );
    }

    public function test_v2_precreate_rejects_response_with_invalid_signature(): void
    {
        $this->loadPlugin();
        $keys = $this->rsaKeyPair();
        $otherKeys = $this->rsaKeyPair();

        Http::fake(function () use ($otherKeys) {
            $body = [
                'code' => 0,
                'pay_info' => 'https://gorix.example.test/cashier.php?trade_no=FAKE',
                'timestamp' => (string) time(),
                'sign_type' => 'RSA',
            ];
            // 用无关私钥签名：客户端必须拒绝，否则用户会被导到伪造的收银台
            $body['sign'] = $this->rsaSign($this->canonicalString($body), $otherKeys['private_key']);

            return Http::response($body);
        });

        $client = new GorixPayClient($this->config([
            'merchant_private_key' => $keys['private_key'],
            'platform_public_key' => $keys['public_key'],
        ]));

        $this->expectException(BusinessException::class);
        $this->expectExceptionMessage('验签失败');

        $client->precreate('ORDER002', 12.3, '图拉云 测试订单');
    }

    public function test_v1_precreate_falls_back_to_mapi_with_md5(): void
    {
        $this->loadPlugin();
        $sent = [];
        $sentUrl = '';

        Http::fake(function ($request) use (&$sent, &$sentUrl) {
            $sentUrl = $request->url();
            parse_str($request->body(), $sent);

            return Http::response([
                'code' => 1,
                'msg' => 'ok',
                'qrcode' => 'https://gorix.example.test/pay/alipay/GX1/',
            ]);
        });

        $client = new GorixPayClient($this->config(['version' => 'V1']));
        $result = $client->precreate('ORDER003', 10, '图拉云 V1 订单');

        $this->assertSame('https://gorix.example.test/pay/alipay/GX1/', $result['qr_code']);
        $this->assertStringContainsString('/mapi.php', $sentUrl);
        $this->assertSame('MD5', $sent['sign_type'] ?? null);
        $this->assertSame($this->md5Sign($sent), $sent['sign'] ?? null);
    }

    public function test_notify_verification_prevents_v2_md5_downgrade_and_allows_v1_rsa_upgrade(): void
    {
        $this->loadPlugin();
        $keys = $this->rsaKeyPair();

        // V2 配置下即使残留 MD5 密钥，也严禁接受 sign_type=MD5 降级回调
        $v2Client = new GorixPayClient($this->config([
            'version' => 'V2',
            'merchant_private_key' => $keys['private_key'],
            'platform_public_key' => $keys['public_key'],
        ]));

        $md5Notify = [
            'pid' => '10001',
            'trade_no' => 'GX20261213002',
            'out_trade_no' => 'ORDER004',
            'money' => '10.00',
            'trade_status' => 'TRADE_SUCCESS',
            'timestamp' => (string) time(),
            'sign_type' => 'MD5',
        ];
        $md5Notify['sign'] = $this->md5Sign($md5Notify);

        $this->assertFalse($v2Client->verifyNotify($md5Notify));

        $rsaNotify = [
            'pid' => '10001',
            'trade_no' => 'GX20261213003',
            'out_trade_no' => 'ORDER005',
            'money' => '10.00',
            'trade_status' => 'TRADE_SUCCESS',
            'timestamp' => (string) time(),
            'sign_type' => 'RSA',
        ];
        $rsaNotify['sign'] = $this->rsaSign($this->canonicalString($rsaNotify), $keys['private_key']);

        $this->assertTrue($v2Client->verifyNotify($rsaNotify));
        $this->assertFalse($v2Client->verifyNotify($rsaNotify + ['extra' => ['value']]));
        $stale = array_replace($rsaNotify, ['timestamp' => (string) (time() - 301)]);
        $stale['sign'] = $this->rsaSign($this->canonicalString($stale), $keys['private_key']);
        $this->assertFalse($v2Client->verifyNotify($stale));

        // V1 商户同时配置了平台公钥时，允许接受 MD5 或更安全的 RSA 通知，但拒绝未知 sign_type
        $v1Client = new GorixPayClient($this->config([
            'version' => 'V1',
            'platform_public_key' => $keys['public_key'],
        ]));
        $this->assertTrue($v1Client->verifyNotify($md5Notify));
        $this->assertTrue($v1Client->verifyNotify($rsaNotify));
        $this->assertFalse($v1Client->verifyNotify(array_merge($md5Notify, ['sign_type' => 'UNKNOWN'])));

        // 被篡改的金额必须验不过
        $tampered = $rsaNotify;
        $tampered['money'] = '0.01';
        $this->assertFalse($v2Client->verifyNotify($tampered));
    }

    public function test_v2_query_accepts_a_signed_numeric_decimal_amount(): void
    {
        $this->loadPlugin();
        $keys = $this->rsaKeyPair();
        $body = [
            'code' => 0,
            'pid' => '10001',
            'out_trade_no' => 'ORDER006',
            'trade_no' => 'GX006',
            'status' => 1,
            'money' => 19.99,
            'timestamp' => time(),
        ];
        $body['sign'] = $this->rsaSign($this->canonicalString($body), $keys['private_key']);
        Http::fake(['*' => Http::response($body)]);
        $client = new GorixPayClient($this->config([
            'merchant_private_key' => $keys['private_key'],
            'platform_public_key' => $keys['public_key'],
        ]));

        $this->assertSame('19.99', $client->query('ORDER006')['total_amount']);
    }

    public function test_v2_refund_and_lookup_reject_unsigned_success_responses(): void
    {
        $this->loadPlugin();
        $keys = $this->rsaKeyPair();
        Http::fake(['*' => Http::response(['code' => 0, 'status' => 'success'])]);
        $client = new GorixPayClient($this->config([
            'merchant_private_key' => $keys['private_key'],
            'platform_public_key' => $keys['public_key'],
        ]));

        try {
            $client->refund(new PaymentRefundRequest('ORDER006', 19.99, outRequestNo: 'REFUND006'));
            $this->fail('未验签的退款响应不得成功返回');
        } catch (BusinessException $exception) {
            $this->assertStringContainsString('退款响应验签失败', $exception->getMessage());
        }

        $this->expectException(BusinessException::class);
        $this->expectExceptionMessage('退款查询响应验签失败');
        $client->refundQuery('REFUND006');
    }

    public function test_v2_refund_and_query_validate_timestamp_pid_and_order_identifiers(): void
    {
        $this->loadPlugin();
        $keys = $this->rsaKeyPair();
        $signBody = function (array $body) use ($keys): array {
            $body['sign'] = $this->rsaSign($this->canonicalString($body), $keys['private_key']);

            return $body;
        };

        $validRefund = $signBody([
            'code' => 0,
            'pid' => '10001',
            'refund_no' => 'RF-PLAT-1',
            'out_refund_no' => 'REFUND007',
            'trade_no' => 'GX007',
            'out_trade_no' => 'ORDER007',
            'money' => '19.99',
            'status' => '1',
            'timestamp' => (string) time(),
            'sign_type' => 'RSA',
        ]);
        $staleRefund = $signBody([
            'code' => 0,
            'pid' => '10001',
            'refund_no' => 'RF-PLAT-1',
            'out_refund_no' => 'REFUND007',
            'out_trade_no' => 'ORDER007',
            'money' => '19.99',
            'status' => '1',
            'timestamp' => (string) (time() - 301),
            'sign_type' => 'RSA',
        ]);
        $wrongPidRefund = $signBody([
            'code' => 0,
            'pid' => '99999',
            'refund_no' => 'RF-PLAT-1',
            'out_refund_no' => 'REFUND007',
            'out_trade_no' => 'ORDER007',
            'money' => '19.99',
            'status' => '1',
            'timestamp' => (string) time(),
            'sign_type' => 'RSA',
        ]);
        $wrongOrderRefund = $signBody([
            'code' => 0,
            'pid' => '10001',
            'refund_no' => 'RF-PLAT-1',
            'out_refund_no' => 'REFUND007',
            'out_trade_no' => 'ORDER-OTHER',
            'money' => '19.99',
            'status' => '1',
            'timestamp' => (string) time(),
            'sign_type' => 'RSA',
        ]);
        $wrongRefundNoRefund = $signBody([
            'code' => 0,
            'pid' => '10001',
            'refund_no' => 'RF-PLAT-1',
            'out_refund_no' => 'REFUND-OTHER',
            'out_trade_no' => 'ORDER007',
            'money' => '19.99',
            'status' => '1',
            'timestamp' => (string) time(),
            'sign_type' => 'RSA',
        ]);
        $wrongPidQuery = $signBody([
            'code' => 0,
            'pid' => '99999',
            'refund_no' => 'RF-PLAT-1',
            'out_refund_no' => 'REFUND007',
            'out_trade_no' => 'ORDER007',
            'money' => '19.99',
            'status' => '1',
            'timestamp' => (string) time(),
            'sign_type' => 'RSA',
        ]);
        $wrongRefundNoQuery = $signBody([
            'code' => 0,
            'pid' => '10001',
            'refund_no' => 'RF-PLAT-1',
            'out_refund_no' => 'REFUND-OTHER',
            'out_trade_no' => 'ORDER007',
            'money' => '19.99',
            'status' => '1',
            'timestamp' => (string) time(),
            'sign_type' => 'RSA',
        ]);
        $staleQuery = $signBody([
            'code' => 0,
            'pid' => '10001',
            'refund_no' => 'RF-PLAT-1',
            'out_refund_no' => 'REFUND007',
            'out_trade_no' => 'ORDER007',
            'money' => '19.99',
            'status' => '1',
            'timestamp' => (string) (time() - 301),
            'sign_type' => 'RSA',
        ]);

        Http::fakeSequence()
            ->push($validRefund)
            ->push($staleRefund)
            ->push($wrongPidRefund)
            ->push($wrongOrderRefund)
            ->push($wrongRefundNoRefund)
            ->push($wrongPidQuery)
            ->push($wrongRefundNoQuery)
            ->push($staleQuery);

        $client = new GorixPayClient($this->config([
            'merchant_private_key' => $keys['private_key'],
            'platform_public_key' => $keys['public_key'],
        ]));
        $req = new PaymentRefundRequest('ORDER007', 19.99, tradeNo: 'GX007', outRequestNo: 'REFUND007');

        $ok = $client->refund($req);
        $this->assertSame('RF-PLAT-1', $ok['refund_no']);

        foreach (['验签失败', '商户号不匹配', '订单号不匹配', '退款单号不匹配'] as $expected) {
            try {
                $client->refund($req);
                $this->fail("V2 退款响应异常未被拦截: {$expected}");
            } catch (BusinessException $exception) {
                $this->assertStringContainsString($expected, $exception->getMessage());
            }
        }

        foreach (['商户号不匹配', '退款单号不匹配', '验签失败'] as $expected) {
            try {
                $client->refundQuery('REFUND007');
                $this->fail("V2 退款查询响应异常未被拦截: {$expected}");
            } catch (BusinessException $exception) {
                $this->assertStringContainsString($expected, $exception->getMessage());
            }
        }
    }

    public function test_v1_refund_validates_pid_and_out_trade_no_without_undefined_variable(): void
    {
        $this->loadPlugin();

        Http::fakeSequence()
            ->push([
                'code' => 0,
                'pid' => '10001',
                'out_trade_no' => 'ORDER-V1-001',
                'trade_no' => 'GX-V1-001',
                'msg' => 'ok',
            ])
            ->push([
                'code' => 0,
                'pid' => '99999',
                'out_trade_no' => 'ORDER-V1-001',
                'msg' => 'ok',
            ])
            ->push([
                'code' => 0,
                'pid' => '10001',
                'out_trade_no' => 'ORDER-OTHER',
                'msg' => 'ok',
            ]);

        $client = new GorixPayClient($this->config(['version' => 'V1']));
        $request = new PaymentRefundRequest('ORDER-V1-001', 12.50, tradeNo: 'GX-V1-001');

        $ok = $client->refund($request);
        $this->assertSame('ORDER-V1-001', $ok['out_trade_no']);
        $this->assertSame('12.50', $ok['refund_fee']);

        foreach (['商户号不匹配', '订单号不匹配'] as $expected) {
            try {
                $client->refund($request);
                $this->fail("V1 退款响应异常未被拦截: {$expected}");
            } catch (BusinessException $exception) {
                $this->assertStringContainsString($expected, $exception->getMessage());
            }
        }
    }

    public function test_v2_responses_reject_non_scalar_fields_and_v1_first_string_skips_arrays(): void
    {
        $this->loadPlugin();
        $keys = $this->rsaKeyPair();

        $signBody = function (array $body) use ($keys): array {
            $body['sign'] = $this->rsaSign($this->canonicalString($body), $keys['private_key']);

            return $body;
        };

        $precreateWithArrayPayInfo = $signBody([
            'code' => 0,
            'trade_no' => 'GX-NONSCALAR-1',
            'pay_type' => 'jump',
            'timestamp' => (string) time(),
            'sign_type' => 'RSA',
        ]);
        // 注入未参与签名的数组 pay_info：verifyV2Response 必须在验签前直接拒绝
        $precreateWithArrayPayInfo['pay_info'] = ['url' => 'https://evil.example.test/phish'];

        $queryWithArrayField = $signBody([
            'code' => 0,
            'pid' => '10001',
            'out_trade_no' => 'ORDER-NS-1',
            'trade_no' => 'GX-NS-1',
            'status' => 1,
            'money' => '10.00',
            'timestamp' => (string) time(),
        ]);
        $queryWithArrayField['extra'] = ['injected'];

        $refundWithArrayField = $signBody([
            'code' => 0,
            'pid' => '10001',
            'refund_no' => 'RF-NS-1',
            'out_refund_no' => 'OUT-RF-NS-1',
            'out_trade_no' => 'ORDER-NS-1',
            'money' => '10.00',
            'status' => '1',
            'timestamp' => (string) time(),
            'sign_type' => 'RSA',
        ]);
        $refundWithArrayField['meta'] = ['bad'];

        Http::fakeSequence()
            ->push($precreateWithArrayPayInfo)
            ->push($queryWithArrayField)
            ->push($refundWithArrayField)
            ->push([
                'code' => 1,
                'msg' => 'ok',
                'qrcode' => ['invalid' => 'array'],
                'payurl' => 'https://gorix.example.test/pay/alipay/SAFE-V1/',
            ]);

        $v2Client = new GorixPayClient($this->config([
            'merchant_private_key' => $keys['private_key'],
            'platform_public_key' => $keys['public_key'],
        ]));

        try {
            $v2Client->precreate('ORDER-NS-1', 10.0, '测试非标量拦截');
            $this->fail('含数组 pay_info 的 V2 下单响应必须被拒绝');
        } catch (BusinessException $exception) {
            $this->assertStringContainsString('验签失败', $exception->getMessage());
        }

        try {
            $v2Client->query('ORDER-NS-1');
            $this->fail('含非标量字段的 V2 查单响应必须被拒绝');
        } catch (BusinessException $exception) {
            $this->assertStringContainsString('验签失败', $exception->getMessage());
        }

        try {
            $v2Client->refund(new PaymentRefundRequest('ORDER-NS-1', 10.0, outRequestNo: 'OUT-RF-NS-1'));
            $this->fail('含非标量字段的 V2 退款响应必须被拒绝');
        } catch (BusinessException $exception) {
            $this->assertStringContainsString('验签失败', $exception->getMessage());
        }

        $v1Client = new GorixPayClient($this->config(['version' => 'V1']));
        $v1Result = $v1Client->precreate('ORDER-V1-NS', 10.0, '测试 V1 非标量跳过');
        $this->assertSame('https://gorix.example.test/pay/alipay/SAFE-V1/', $v1Result['qr_code']);
    }

    public function test_epay_plugin_carries_security_notice_and_drops_gorixpay_copy(): void
    {
        $manifest = app(PluginScanner::class)->requireManifest('payment', 'epay');
        $schema = collect($manifest->configSchema)->keyBy('key');

        $this->assertSame('易支付', $manifest->name);

        $security = $schema['epay_security'] ?? null;
        $this->assertNotNull($security, '易支付插件必须带安全提醒');
        // 规范化结构里源文件的 title 落在 label
        $this->assertSame('Epay 安全提醒', $security['label'] ?? null);
        $this->assertSame('danger', $security['theme'] ?? null);
        $this->assertSame(
            'Epay 是一种支付协议，不是某个固定官网。请自行核验服务提供方，不要轻信他人搭建的第三方 Epay 站点。',
            $security['content'] ?? null
        );

        // GorixPay 的说明已迁到独立插件
        $this->assertArrayNotHasKey('epay_intro', $schema->all());
        $this->assertStringNotContainsString(
            'GorixPay 是用 Go 重写的彩虹易支付',
            json_encode($schema->all(), JSON_UNESCAPED_UNICODE)
        );
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function config(array $overrides = []): array
    {
        return array_merge([
            'enabled' => true,
            'version' => 'V2',
            'api_endpoint' => 'https://gorix.example.test',
            'merchant_id' => '10001',
            'merchant_key' => 'secret-key',
            'payment_types' => ['alipay'],
        ], $overrides);
    }

    private function loadPlugin(): void
    {
        $manifest = app(PluginScanner::class)->requireManifest('payment', 'gorixpay');
        app(PluginFileLoader::class)->ensureLoaded($manifest);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function md5Sign(array $payload): string
    {
        return md5($this->canonicalString($payload).'secret-key');
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function canonicalString(array $payload): string
    {
        unset($payload['sign'], $payload['sign_type']);
        ksort($payload, SORT_STRING);

        $pairs = [];
        foreach ($payload as $key => $value) {
            if ($value === null || $value === '' || is_array($value) || is_object($value)) {
                continue;
            }

            $pairs[] = $key.'='.(string) $value;
        }

        return implode('&', $pairs);
    }

    private function rsaSign(string $content, string $privateKey): string
    {
        $key = openssl_pkey_get_private($privateKey);
        if ($key === false) {
            throw new \RuntimeException('测试私钥加载失败');
        }

        $signature = '';
        if (! openssl_sign($content, $signature, $key, OPENSSL_ALGO_SHA256)) {
            throw new \RuntimeException('测试签名失败');
        }

        return base64_encode($signature);
    }

    /**
     * @return array{private_key:string, public_key:string}
     */
    private function rsaKeyPair(): array
    {
        $configPath = tempnam(sys_get_temp_dir(), 'turaidc-gorix-openssl-');
        if ($configPath === false) {
            throw new \RuntimeException('测试 OpenSSL 临时配置创建失败');
        }

        $config = "[req]\ndistinguished_name=req_distinguished_name\n[req_distinguished_name]\n";
        if (file_put_contents($configPath, $config) === false) {
            unlink($configPath);

            throw new \RuntimeException('测试 OpenSSL 临时配置写入失败');
        }

        try {
            $key = openssl_pkey_new([
                'config' => $configPath,
                'private_key_bits' => 2048,
                'private_key_type' => OPENSSL_KEYTYPE_RSA,
            ]);
            if ($key === false) {
                throw new \RuntimeException('测试 RSA 密钥生成失败');
            }

            $privateKey = '';
            if (! openssl_pkey_export($key, $privateKey, null, ['config' => $configPath])) {
                throw new \RuntimeException('测试 RSA 私钥导出失败');
            }

            $details = openssl_pkey_get_details($key);
            if (! is_array($details) || ! is_string($details['key'] ?? null) || $details['key'] === '') {
                throw new \RuntimeException('测试 RSA 公钥导出失败');
            }

            return [
                'private_key' => $privateKey,
                'public_key' => $details['key'],
            ];
        } finally {
            if (is_file($configPath)) {
                unlink($configPath);
            }
        }
    }
}

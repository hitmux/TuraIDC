<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Exceptions\BusinessException;
use App\Services\Integrations\Plugins\PluginFileLoader;
use App\Services\Integrations\Plugins\PluginScanner;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;
use TuraIDC\Plugins\Gateways\AliPay\Lib\AlipayClient;

final class AlipayQueryResponseSignatureTest extends TestCase
{
    public function test_successful_query_requires_and_verifies_response_signature(): void
    {
        [$privateKey, $publicKey] = $this->keyPair();
        $response = [
            'code' => '10000',
            'msg' => 'Success',
            'trade_status' => 'TRADE_SUCCESS',
            'out_trade_no' => 'ORDER-1',
            'trade_no' => 'TRADE-1',
            'total_amount' => '1.00',
        ];

        config(['alipay.gateway' => 'https://openapi.alipay.com/gateway.do']);
        $integerResponse = array_replace($response, ['total_amount' => 1]);
        Http::fakeSequence()
            ->push($this->signedResponse($response, $privateKey))
            ->push($this->signedResponse($integerResponse, $privateKey));

        $result = $this->client($privateKey, $publicKey)->query('ORDER-1');

        $this->assertSame('ORDER-1', $result['out_trade_no']);
        $this->assertSame('TRADE-1', $result['trade_no']);
        $this->assertSame('1.00', $result['total_amount']);
        $this->assertSame($response, $result['raw']);

        $integerResult = $this->client($privateKey, $publicKey)->query('ORDER-1');
        $this->assertSame(1, $integerResult['total_amount']);
        $this->assertSame($integerResponse, $integerResult['raw']);
    }

    public function test_notify_requires_explicit_rsa2_sign_type(): void
    {
        [$privateKey, $publicKey] = $this->keyPair();
        $params = ['app_id' => '2021000000000000', 'out_trade_no' => 'ORDER-1', 'trade_status' => 'TRADE_SUCCESS'];
        $signature = $this->signNotify($params, $privateKey, OPENSSL_ALGO_SHA256);
        $client = $this->client($privateKey, $publicKey);

        $this->assertTrue($client->verifyNotify($params + ['sign_type' => 'RSA2', 'sign' => $signature]));
        $this->assertFalse($client->verifyNotify($params + ['sign' => $signature]));
        $this->assertFalse($client->verifyNotify($params + ['sign_type' => 'RSA', 'sign' => $signature]));
    }

    public function test_notify_rejects_sha1_and_malformed_base64_signatures(): void
    {
        [$privateKey, $publicKey] = $this->keyPair();
        $params = ['app_id' => '2021000000000000', 'out_trade_no' => 'ORDER-1', 'trade_status' => 'TRADE_SUCCESS'];
        $client = $this->client($privateKey, $publicKey);

        $this->assertFalse($client->verifyNotify($params + [
            'sign_type' => 'RSA2',
            'sign' => $this->signNotify($params, $privateKey, OPENSSL_ALGO_SHA1),
        ]));
        $this->assertFalse($client->verifyNotify($params + ['sign_type' => 'RSA2', 'sign' => '%%%invalid%%%']));
    }

    public function test_gbk_query_uses_raw_signature_bytes_and_decodes_the_verified_node(): void
    {
        [$privateKey, $publicKey] = $this->keyPair();
        $response = [
            'code' => '10000',
            // 「乗」的 GBK 尾字节为 0x5c，扫描原字节时不能当成 JSON 转义。
            'msg' => '乗',
            'trade_status' => 'TRADE_SUCCESS',
            'out_trade_no' => 'ORDER-1',
            'trade_no' => 'TRADE-1',
            'total_amount' => '1.00',
        ];
        $body = $this->signedResponse($response, $privateKey, 'GBK');
        // 业务节点前也含多字节字段，覆盖原始签名片段的起始偏移。
        $prefix = mb_convert_encoding('{"说明":"测试",', 'GBK', 'UTF-8');
        Http::fake(fn () => Http::response($prefix.substr($body, 1)));

        $result = $this->client($privateKey, $publicKey)->query('ORDER-1');

        $this->assertSame($response, $result['raw']);
        $this->assertSame('TRADE_SUCCESS', $result['trade_status']);
    }

    public function test_unsigned_successful_query_is_rejected(): void
    {
        [$privateKey, $publicKey] = $this->keyPair();
        $response = [
            'code' => '10000',
            'msg' => 'Success',
            'trade_status' => 'TRADE_SUCCESS',
            'out_trade_no' => 'ORDER-2',
            'trade_no' => 'TRADE-2',
            'total_amount' => '1.00',
        ];

        config(['alipay.gateway' => 'https://openapi.alipay.com/gateway.do']);
        Http::fake(fn () => Http::response(json_encode([
            'alipay_trade_query_response' => $response,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)));

        $this->expectException(BusinessException::class);
        $this->expectExceptionMessage('支付宝订单查询响应验签失败');
        $this->client($privateKey, $publicKey)->query('ORDER-2');
    }

    public function test_invalid_business_codes_cannot_smuggle_a_paid_status(): void
    {
        [$privateKey, $publicKey] = $this->keyPair();
        $codes = [['code' => 10000], ['code' => ['10000']], [], ['code' => '40004'],
            ['code' => '40004', 'sub_code' => 'ACQ.TRADE_NOT_EXIST']];
        $responses = Http::fakeSequence();
        foreach ($codes as $code) {
            $body = $this->signedResponse($code + [
                'trade_status' => 'TRADE_SUCCESS', 'out_trade_no' => 'ORDER-1',
                'trade_no' => 'TRADE-1', 'total_amount' => '1.00',
            ], $privateKey);
            $responses->push($body);
        }
        foreach ($codes as $_) {
            try {
                $this->client($privateKey, $publicKey)->query('ORDER-1');
                $this->fail('异常业务码未被拒绝');
            } catch (BusinessException $exception) {
                $this->assertStringContainsString('查询响应异常', $exception->getMessage());
            }
        }
    }

    public function test_signed_trade_not_exist_stays_pending_until_a_later_successful_query(): void
    {
        [$privateKey, $publicKey] = $this->keyPair();
        $pending = ['code' => '40004', 'sub_code' => 'ACQ.TRADE_NOT_EXIST'];
        $paid = [
            'code' => '10000', 'trade_status' => 'TRADE_SUCCESS', 'out_trade_no' => 'ORDER-1',
            'trade_no' => 'TRADE-1', 'total_amount' => '1.00',
        ];
        Http::fakeSequence()->push($this->signedResponse($pending, $privateKey))
            ->push($this->signedResponse($paid, $privateKey))
            ->push(json_encode(['alipay_trade_query_response' => $pending]));
        $client = $this->client($privateKey, $publicKey);

        $this->assertSame([
            'trade_status' => 'ACQ.TRADE_NOT_EXIST', 'trade_no' => '', 'out_trade_no' => '',
            'total_amount' => '0.00', 'raw' => $pending,
        ], $client->query('ORDER-1'));
        $this->assertSame('TRADE_SUCCESS', $client->query('ORDER-1')['trade_status']);

        $this->expectException(BusinessException::class);
        $this->expectExceptionMessage('验签失败');
        $client->query('ORDER-1');
    }

    public function test_query_response_requires_matching_public_key(): void
    {
        [$privateKey, $publicKey] = $this->keyPair();
        [$differentKey] = $this->keyPair();
        $response = ['code' => '10000', 'trade_status' => 'WAIT_BUYER_PAY'];
        Http::fakeSequence()
            ->push($this->signedResponse($response, $differentKey))
            ->push($this->signedResponse($response, $privateKey));

        foreach ([$publicKey, ''] as $verificationKey) {
            try {
                $this->client($privateKey, $verificationKey)->query('ORDER-1');
                $this->fail('不可验证的查询响应未被拒绝');
            } catch (BusinessException $exception) {
                $this->assertStringContainsString('验签失败', $exception->getMessage());
            }
        }
    }

    public function test_paid_response_requires_a_valid_decimal_amount(): void
    {
        [$privateKey, $publicKey] = $this->keyPair();
        $amounts = [[], ['total_amount' => '待确认'], ['total_amount' => '1.234'], ['total_amount' => true]];
        $responses = Http::fakeSequence();
        foreach ($amounts as $amount) {
            $responses->push($this->signedResponse($amount + [
                'code' => '10000', 'trade_status' => 'TRADE_SUCCESS',
                'out_trade_no' => 'ORDER-1', 'trade_no' => 'TRADE-1',
            ], $privateKey));
        }

        foreach ($amounts as $_) {
            try {
                $this->client($privateKey, $publicKey)->query('ORDER-1');
                $this->fail('缺少合法金额的已支付响应未被拒绝');
            } catch (BusinessException $exception) {
                $this->assertStringContainsString('查询响应异常', $exception->getMessage());
            }
        }
    }

    public function test_paid_response_rejects_json_floats_as_amounts(): void
    {
        [$privateKey, $publicKey] = $this->keyPair();
        $amounts = ['1.25', '1.2345678901234567890123456789', '1.25e0'];
        $responses = Http::fakeSequence();
        foreach ($amounts as $amount) {
            $segment = '{"code":"10000","trade_status":"TRADE_SUCCESS","out_trade_no":"ORDER-1","trade_no":"TRADE-1","total_amount":'.$amount.'}';
            $responses->push($this->signedResponseSegment($segment, $privateKey));
        }

        foreach ($amounts as $_) {
            try {
                $this->client($privateKey, $publicKey)->query('ORDER-1');
                $this->fail('浮点金额未被拒绝');
            } catch (BusinessException $exception) {
                $this->assertStringContainsString('查询响应异常', $exception->getMessage());
            }
        }
    }

    public function test_duplicate_nodes_and_escaped_duplicate_fields_are_rejected(): void
    {
        [$privateKey, $publicKey] = $this->keyPair();
        $segment = '{"code":"10000","trade_status":"WAIT_BUYER_PAY","out_trade_no":"ORDER-1"}';
        $signature = '';
        openssl_sign($segment, $signature, $privateKey, OPENSSL_ALGO_SHA256);
        $forged = '{"code":"10000","trade_status":"TRADE_SUCCESS","out_trade_no":"ORDER-1"}';
        $bodies = [
            '{"alipay_trade_query_response":'.$segment.',"alipay_trade_query_response":'.$forged.',"sign":"'.base64_encode($signature).'"}',
            '{"alipay_trade_query_response":{"code":"40004","co\\u0064e":"10000","trade_status":"TRADE_SUCCESS"},"sign":"'.base64_encode($signature).'"}',
        ];
        $responses = Http::fakeSequence();
        foreach ($bodies as $body) {
            $responses->push($body);
        }
        foreach ($bodies as $_) {
            try {
                $this->client($privateKey, $publicKey)->query('ORDER-1');
                $this->fail('歧义 JSON 未被拒绝');
            } catch (BusinessException $exception) {
                $this->assertStringContainsString('验签失败', $exception->getMessage());
            }
        }
    }

    private function client(string $privateKey, string $publicKey): AlipayClient
    {
        $manifest = app(PluginScanner::class)->requireManifest('payment', 'ali_pay');
        app(PluginFileLoader::class)->ensureLoaded($manifest);
        config(['alipay.alipay_public_key' => '']);
        Cache::put('payment.alipay.settings', ['alipay_public_key' => ''], 60);

        return new AlipayClient([
            'app_id' => '2021000000000000',
            'private_key' => $this->stripPem($privateKey),
            'alipay_public_key' => $this->stripPem($publicKey),
            'alipay_enabled' => true,
        ]);
    }

    private function signedResponse(array $response, string $privateKey, string $charset = 'UTF-8'): string
    {
        $segment = (string) json_encode($response, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return $this->signedResponseSegment(mb_convert_encoding($segment, $charset, 'UTF-8'), $privateKey);
    }

    private function signedResponseSegment(string $segment, string $privateKey): string
    {
        $signature = '';
        openssl_sign($segment, $signature, $privateKey, OPENSSL_ALGO_SHA256);

        return '{"alipay_trade_query_response":'.$segment.',"sign":"'.base64_encode($signature).'"}';
    }

    private function signNotify(array $params, string $privateKey, int $algorithm): string
    {
        ksort($params);
        $stringToSign = urldecode(http_build_query($params));
        $signature = '';
        openssl_sign($stringToSign, $signature, $privateKey, $algorithm);

        return base64_encode($signature);
    }

    /** @return array{0: string, 1: string} */
    private function keyPair(): array
    {
        $key = openssl_pkey_new([
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
            'private_key_bits' => 2048,
        ]);
        if ($key === false) {
            self::fail('无法生成测试 RSA 密钥');
        }

        openssl_pkey_export($key, $privateKey);
        $details = openssl_pkey_get_details($key);
        if (! is_string($privateKey) || ! is_array($details) || ! is_string($details['key'] ?? null)) {
            self::fail('测试 RSA 密钥导出失败');
        }

        return [$privateKey, $details['key']];
    }

    private function stripPem(string $pem): string
    {
        return trim((string) preg_replace('/-----[^-]+-----|\s+/', '', $pem));
    }
}

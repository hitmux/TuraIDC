<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Exceptions\BusinessException;
use App\Services\Integrations\Plugins\PluginFileLoader;
use App\Services\Integrations\Plugins\PluginScanner;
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
        Http::fake(fn () => Http::response($this->signedResponse($response, $privateKey)));

        $result = $this->client($privateKey, $publicKey)->query('ORDER-1');

        $this->assertSame('ORDER-1', $result['out_trade_no']);
        $this->assertSame('TRADE-1', $result['trade_no']);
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
        foreach ([10000, ['10000'], null, '40004'] as $code) {
            Http::fake(fn () => Http::response(['alipay_trade_query_response' => [
                'code' => $code, 'trade_status' => 'TRADE_SUCCESS', 'out_trade_no' => 'ORDER-1',
                'trade_no' => 'TRADE-1', 'total_amount' => '1.00',
            ]]));
            try {
                $this->client($privateKey, $publicKey)->query('ORDER-1');
                $this->fail('异常业务码未被拒绝');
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
        foreach ([
            '{"alipay_trade_query_response":'.$segment.',"alipay_trade_query_response":'.$forged.',"sign":"'.base64_encode($signature).'"}',
            '{"alipay_trade_query_response":{"code":"40004","co\\u0064e":"10000","trade_status":"TRADE_SUCCESS"},"sign":"'.base64_encode($signature).'"}',
        ] as $body) {
            Http::fake(fn () => Http::response($body));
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

        return new AlipayClient([
            'app_id' => '2021000000000000',
            'private_key' => $this->stripPem($privateKey),
            'alipay_public_key' => $this->stripPem($publicKey),
            'alipay_enabled' => true,
        ]);
    }

    private function signedResponse(array $response, string $privateKey): string
    {
        $segment = (string) json_encode($response, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $signature = '';
        openssl_sign($segment, $signature, $privateKey, OPENSSL_ALGO_SHA256);

        return '{"alipay_trade_query_response":'.$segment.',"sign":"'.base64_encode($signature).'"}';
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

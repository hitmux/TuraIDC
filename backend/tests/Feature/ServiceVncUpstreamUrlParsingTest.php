<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\ClientServiceConsole\ServiceVncService;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;
use ReflectionMethod;
use Tests\TestCase;

class ServiceVncUpstreamUrlParsingTest extends TestCase
{
    /** @param  array<string, mixed>  $expected */
    #[DataProvider('encodedWssUrlProvider')]
    public function test_decodes_upstream_novnc_url_to_relay_params(string $upstreamUrl, array $expected): void
    {
        $params = $this->extractVncParams($upstreamUrl);

        foreach ($expected as $key => $value) {
            $this->assertArrayHasKey($key, $params, '缺少字段：'.$key);
            $this->assertSame($value, $params[$key], '字段不匹配：'.$key);
        }
    }

    /**
     * @return array<string, array{0: string, 1: array<string, mixed>}>
     */
    public static function encodedWssUrlProvider(): array
    {
        // 连续的 ~ 使 base64 中包含 +，覆盖查询串的表单解码行为。
        $wss = 'wss://vnchost.example.test/cloud_ws?token=abc~~~';
        $encoded = base64_encode($wss);
        $expected = [
            'host' => 'vnchost.example.test',
            'port' => 443,
            'encrypt' => '1',
            'path' => 'cloud_ws?token=abc~~~',
            'origin' => 'https://vnchost.example.test',
        ];
        $novnc = 'https://panel.example.test/dcim/novnc?url=';

        return [
            'base64 原文' => [$novnc.$encoded, $expected],
            '单层 URL 编码' => [$novnc.rawurlencode($encoded), $expected],
            '双层 URL 编码' => [$novnc.rawurlencode(rawurlencode($encoded)), $expected],
        ];
    }

    public function test_rejects_cleartext_vnc_urls(): void
    {
        $ws = base64_encode('ws://10.1.2.3:6080/ws/vnc?token=abc');

        $this->assertSame([], $this->extractVncParams('https://panel.example.com/dcim/novnc?url='.urlencode($ws)));
        $this->assertSame([], $this->extractVncParams('http://10.1.2.3:6080/ws/vnc?token=abc'));
        $this->assertSame([], $this->extractVncParams('ws://10.1.2.3:6080/ws/vnc?token=abc'));
    }

    public function test_returns_empty_params_for_unparsable_url(): void
    {
        $this->assertSame([], $this->extractVncParams('https://panel.example.com/dcim/novnc?url=not-a-valid-base64'));
        $this->assertSame([], $this->extractVncParams(''));
    }

    /**
     * @return array<string, mixed>
     */
    private function extractVncParams(string $upstreamUrl): array
    {
        $service = (new ReflectionClass(ServiceVncService::class))->newInstanceWithoutConstructor();
        $method = new ReflectionMethod(ServiceVncService::class, 'extractVncParams');

        /** @var array<string, mixed> $params */
        $params = $method->invoke($service, $upstreamUrl);

        return $params;
    }
}

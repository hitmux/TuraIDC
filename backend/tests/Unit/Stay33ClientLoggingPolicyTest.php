<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Exceptions\BusinessException;
use App\Services\Integrations\Plugins\PluginFileLoader;
use App\Services\Integrations\Plugins\PluginScanner;
use Tests\TestCase;
use TuraIDC\Plugins\Certification\Stay33\Logic\Stay33Client;

class Stay33ClientLoggingPolicyTest extends TestCase
{
    public function test_stay33_client_rejects_private_endpoint_before_native_curl(): void
    {
        $manifest = app(PluginScanner::class)->requireManifest('verification', 'stay33');
        app(PluginFileLoader::class)->ensureLoaded($manifest);
        $client = new Stay33Client(['api' => 'synthetic-api', 'key' => 'synthetic-key', 'api_endpoint' => 'https://127.0.0.1']);

        $this->expectException(BusinessException::class);
        $this->expectExceptionMessage('内网或保留地址');
        $client->initialize('测试', '110101199001010011', 'IDENTITY_CARD', 'https://return.example.test');
    }

    public function test_stay33_client_does_not_log_routine_api_requests_at_info_level(): void
    {
        $source = (string) file_get_contents(base_path('plugins/certification/stay33/logic/Stay33Client.php'));

        $this->assertStringNotContainsString("Log::info('[实名认证] API请求'", $source);
        $this->assertStringContainsString("Log::error('[实名认证] CURL请求失败'", $source);
    }
}

<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\ApiKeyUsageLog;
use App\Models\Setting;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class OpenApiPruneUsageLogsTest extends TestCase
{
    use DatabaseTransactions;

    public function test_deletes_expired_logs_and_keeps_recent_ones(): void
    {
        $expired = ApiKeyUsageLog::query()->create([
            'api_key_id' => 0,
            'user_id' => 0,
            'method' => 'GET',
            'path' => '/api/v2/open/prune-expired',
            'status_code' => 401,
            'ip' => '203.0.113.9',
            'duration_ms' => 1,
            'created_at' => now()->subDays(120),
        ]);

        $recent = ApiKeyUsageLog::query()->create([
            'api_key_id' => 0,
            'user_id' => 0,
            'method' => 'GET',
            'path' => '/api/v2/open/prune-recent',
            'status_code' => 200,
            'ip' => '203.0.113.9',
            'duration_ms' => 2,
            'created_at' => now()->subDays(2),
        ]);

        Setting::setValues('open_api', ['usage_log_retention_days' => '90']);

        $this->artisan('open-api:prune-usage-logs')->expectsOutputToContain('删除')->assertSuccessful();

        $this->assertNull(ApiKeyUsageLog::query()->find($expired->id));
        $this->assertNotNull(ApiKeyUsageLog::query()->find($recent->id));

        // 显式覆盖保留天数
        $this->artisan('open-api:prune-usage-logs', ['--days' => '1'])->assertSuccessful();
        $this->assertNull(ApiKeyUsageLog::query()->find($recent->id));
    }

    public function test_prunes_both_open_api_and_zjmf_upstream_channels_by_default_and_respects_channel_filter(): void
    {
        Setting::setValues('open_api', ['usage_log_retention_days' => '30']);

        $expiredOpenApi = ApiKeyUsageLog::query()->create([
            'api_key_id' => 0,
            'user_id' => 0,
            'channel' => ApiKeyUsageLog::CHANNEL_OPEN_API,
            'method' => 'GET',
            'path' => '/api/v2/open/expired',
            'status_code' => 200,
            'ip' => '203.0.113.10',
            'duration_ms' => 1,
            'created_at' => now()->subDays(40),
        ]);

        $expiredZjmf = ApiKeyUsageLog::query()->create([
            'api_key_id' => 0,
            'user_id' => 0,
            'channel' => ApiKeyUsageLog::CHANNEL_ZJMF_UPSTREAM,
            'method' => 'POST',
            'path' => '/api/v2/zjmf/expired',
            'status_code' => 200,
            'ip' => '203.0.113.11',
            'duration_ms' => 1,
            'created_at' => now()->subDays(40),
        ]);

        $recentZjmf = ApiKeyUsageLog::query()->create([
            'api_key_id' => 0,
            'user_id' => 0,
            'channel' => ApiKeyUsageLog::CHANNEL_ZJMF_UPSTREAM,
            'method' => 'POST',
            'path' => '/api/v2/zjmf/recent',
            'status_code' => 200,
            'ip' => '203.0.113.11',
            'duration_ms' => 1,
            'created_at' => now()->subDays(5),
        ]);

        // 先测仅清理 zjmf_upstream
        $this->artisan('open-api:prune-usage-logs', ['--channel' => 'zjmf_upstream'])->assertSuccessful();
        $this->assertNull(ApiKeyUsageLog::query()->find($expiredZjmf->id));
        $this->assertNotNull(ApiKeyUsageLog::query()->find($recentZjmf->id));
        $this->assertNotNull(ApiKeyUsageLog::query()->find($expiredOpenApi->id));

        // 默认同时清理两个渠道
        $expiredZjmf2 = ApiKeyUsageLog::query()->create([
            'api_key_id' => 0,
            'user_id' => 0,
            'channel' => ApiKeyUsageLog::CHANNEL_ZJMF_UPSTREAM,
            'method' => 'POST',
            'path' => '/api/v2/zjmf/expired-2',
            'status_code' => 200,
            'ip' => '203.0.113.12',
            'duration_ms' => 1,
            'created_at' => now()->subDays(40),
        ]);

        $this->artisan('open-api:prune-usage-logs')->assertSuccessful();
        $this->assertNull(ApiKeyUsageLog::query()->find($expiredOpenApi->id));
        $this->assertNull(ApiKeyUsageLog::query()->find($expiredZjmf2->id));
        $this->assertNotNull(ApiKeyUsageLog::query()->find($recentZjmf->id));

        $this->artisan('open-api:prune-usage-logs', ['--channel' => 'invalid_channel'])->assertFailed();
    }
}

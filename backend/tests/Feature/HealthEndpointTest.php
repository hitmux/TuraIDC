<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\System\ProductionReadinessService;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Tests\TestCase;

class HealthEndpointTest extends TestCase
{
    private string $limiterDirectory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->limiterDirectory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'turaidc-ready-test-'.Str::uuid();
        config(['health.readiness_limiter_path' => $this->limiterDirectory]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->limiterDirectory);

        parent::tearDown();
    }

    public function test_liveness_endpoint_does_not_depend_on_downstream_services(): void
    {
        $this->getJson('/api/health')
            ->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonPath('data.status', 'alive');
    }

    public function test_readiness_endpoint_returns_healthy_component_projection(): void
    {
        $this->app->instance(ProductionReadinessService::class, $this->fakeReadiness(true));

        $this->getJson('/api/ready')
            ->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonPath('data.status', 'ready')
            ->assertJsonPath('data.checks.scheduler', true);
    }

    public function test_readiness_endpoint_returns_503_without_exposing_internal_errors(): void
    {
        $this->app->instance(ProductionReadinessService::class, $this->fakeReadiness(false));

        $this->getJson('/api/ready')
            ->assertStatus(503)
            ->assertJsonPath('code', 50300)
            ->assertJsonPath('data.status', 'not_ready')
            ->assertJsonMissingPath('data.error');
    }

    public function test_readiness_endpoint_is_rate_limited_without_limiting_liveness(): void
    {
        $this->app->instance(ProductionReadinessService::class, $this->fakeReadiness(true));
        $this->freezeTime();

        for ($index = 0; $index < 30; $index++) {
            $this->getJson('/api/ready')->assertOk();
        }

        $this->getJson('/api/ready')->assertTooManyRequests();
        $this->getJson('/api/health')->assertOk();
        $this->travel(-1)->minute();
        $this->getJson('/api/ready')->assertTooManyRequests();
        $this->travel(2)->minutes();
        $this->getJson('/api/ready')->assertOk();
    }

    public function test_readiness_projects_redis_failure_even_for_browser_requests(): void
    {
        config(['cache.default' => 'redis', 'session.driver' => 'redis', 'sanctum.stateful' => ['www.example.test']]);
        Redis::shouldReceive('connection')->andThrow(new \RuntimeException('synthetic Redis failure'));

        $this->getJson('/api/ready', ['Origin' => 'http://www.example.test'])
            ->assertStatus(503)
            ->assertJsonPath('data.checks.cache', false)
            ->assertJsonPath('data.checks.storage', true)
            ->assertJsonMissingPath('data.error');
        $this->getJson('/api/health', ['Origin' => 'http://www.example.test'])->assertOk();
    }

    public function test_readiness_projects_application_storage_failure(): void
    {
        $this->app->useStoragePath($this->limiterDirectory.'/missing-storage');

        $this->getJson('/api/ready')
            ->assertStatus(503)
            ->assertJsonPath('data.checks.cache', true)
            ->assertJsonPath('data.checks.storage', false);
    }

    public function test_readiness_returns_structured_503_when_its_limiter_cannot_write(): void
    {
        config(['health.readiness_limiter_path' => __FILE__]);

        $this->getJson('/api/ready')
            ->assertStatus(503)
            ->assertJsonPath('code', 50300)
            ->assertJsonPath('data.status', 'not_ready')
            ->assertJsonPath('data.checks.rate_limit', false);
        $this->getJson('/api/health')->assertOk();
    }

    public function test_limiter_recovers_from_an_interrupted_storage_update(): void
    {
        $this->app->instance(ProductionReadinessService::class, $this->fakeReadiness(true));
        $this->freezeTime();
        $this->getJson('/api/ready')->assertOk()->assertHeader('X-RateLimit-Remaining', '29');

        // 模拟限流目录权限被篡改导致 fail-closed，随后恢复权限并遗留半截临时文件，验证状态完整恢复。
        chmod($this->limiterDirectory, 0722);
        try {
            $this->getJson('/api/ready')->assertStatus(503)->assertJsonPath('data.checks.rate_limit', false);
        } finally {
            chmod($this->limiterDirectory, 0700);
        }
        File::put($this->limiterDirectory.'/.private-interrupted', '{');

        $this->getJson('/api/ready')->assertOk()->assertHeader('X-RateLimit-Remaining', '28');
    }

    public function test_redis_queue_readiness_rejects_excessive_backlog_and_accepts_healthy_queues(): void
    {
        config([
            'queue.default' => 'redis',
            'queue.connections.redis.driver' => 'redis',
            'queue.connections.redis.connection' => 'default',
            'queue.connections.redis.queue' => 'default',
            'health.queue_max_pending_jobs' => 10,
        ]);

        $healthyRedis = \Mockery::mock();
        $healthyRedis->shouldReceive('ping')->once()->andReturn('PONG');
        $healthyRedis->shouldReceive('llen')->andReturn(1);
        Redis::shouldReceive('connection')->with('default')->once()->andReturn($healthyRedis);

        $healthy = app(ProductionReadinessService::class)->check();
        $this->assertTrue($healthy['checks']['queue']);

        $backloggedRedis = \Mockery::mock();
        $backloggedRedis->shouldReceive('ping')->once()->andReturn('PONG');
        $backloggedRedis->shouldReceive('llen')->andReturn(20);
        Redis::shouldReceive('connection')->with('default')->once()->andReturn($backloggedRedis);

        $unhealthy = app(ProductionReadinessService::class)->check();
        $this->assertFalse($unhealthy['checks']['queue']);
        $this->assertFalse($unhealthy['ready']);
    }

    private function fakeReadiness(bool $ready): ProductionReadinessService
    {
        return new class($ready) extends ProductionReadinessService
        {
            public function __construct(private readonly bool $ready) {}

            public function check(): array
            {
                return [
                    'ready' => $this->ready,
                    'checks' => [
                        'database' => $this->ready,
                        'cache' => $this->ready,
                        'storage' => $this->ready,
                        'scheduler' => $this->ready,
                    ],
                ];
            }
        };
    }
}

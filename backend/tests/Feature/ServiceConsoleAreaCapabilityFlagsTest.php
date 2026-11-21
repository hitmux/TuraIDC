<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\RefreshNatCapabilityJob;
use App\Models\Service;
use App\Models\Supplier;
use App\Models\User;
use App\Services\ClientServiceConsole\NatModulePageReader;
use App\Services\ClientServiceConsole\ServiceConsoleAreaService;
use App\Services\ClientServiceConsole\ServiceConsoleAssetService;
use App\Services\ClientServiceConsole\ServiceDetailService;
use App\Services\Upstream\Contracts\ProvidesBoundedCustomModulePage;
use App\Services\Upstream\Support\UpstreamRequestDeadline;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use ReflectionClass;
use Tests\TestCase;

/**
 * 控制台能力接口里的「驱动级具名能力」标志位。
 *
 * 背景：快照 / ISO 面板的显隐由 `snapshot_supported` / `iso_supported` 决定，
 * 而这两个位与「自定义 HTML 模块」无关。魔方云这类直连驱动没有
 * `fetchCustomModulePage`（`fetchable=false`），如果把标志位算在模块解析成功分支里，
 * 两个面板会跟着自定义区域一起被藏掉——驱动明明有 `getSnapshots`/`getIsoImages`。
 */
class ServiceConsoleAreaCapabilityFlagsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
    }

    public function test_flags_follow_driver_capabilities_even_when_custom_modules_are_absent(): void
    {
        $payload = $this->capabilitiesWith(new class
        {
            public function getSnapshots(Supplier $supplier, int $hostId, ?string $jwt = null): array
            {
                return ['status' => 200, 'data' => ['list' => []]];
            }

            public function getIsoImages(Supplier $supplier, int $hostId, ?string $jwt = null): array
            {
                return ['status' => 200, 'data' => ['list' => []]];
            }
        });

        $this->assertTrue($payload['snapshot_supported']);
        $this->assertTrue($payload['iso_supported']);
        // 驱动没有自定义模块页面，这一位必须仍然是 false
        $this->assertFalse($payload['fetchable']);
    }

    public function test_flags_are_false_when_the_driver_has_no_such_capability(): void
    {
        $payload = $this->capabilitiesWith(new class
        {
            public function login(Supplier $supplier): string
            {
                return 'jwt';
            }
        });

        $this->assertFalse($payload['snapshot_supported']);
        $this->assertFalse($payload['iso_supported']);
    }

    /**
     * 模块列表读取失败时，标志位仍按已探明的驱动能力回填。
     *
     * 这条是真正的回归点：上游没有 `supported_modules` 端点时，整段会落进 catch，
     * 若标志位只在成功分支赋值，快照/ISO 面板就永远不出现。
     */
    public function test_flags_survive_a_module_listing_failure(): void
    {
        $payload = $this->capabilitiesWith(
            new class
            {
                public function getSnapshots(Supplier $supplier, int $hostId, ?string $jwt = null): array
                {
                    return ['status' => 200, 'data' => ['list' => []]];
                }
            },
            throwOnModules: true
        );

        $this->assertFalse($payload['supported']);
        $this->assertTrue($payload['snapshot_supported']);
        $this->assertFalse($payload['iso_supported']);
    }

    public function test_slow_nat_probe_uses_one_budget_and_queues_recovery(): void
    {
        config(['queue.default' => 'database']);
        Queue::fake();
        $runtime = $this->createMock(ProvidesBoundedCustomModulePage::class);
        $runtime->expects($this->once())->method('fetchCustomModulePageWithin')
            ->willReturnCallback(function (Supplier $supplier, int $hostId, string $key, string $jwt, UpstreamRequestDeadline $deadline): string {
                $remaining = $deadline->remainingMilliseconds();
                $this->assertGreaterThan(0, $remaining);
                $this->assertLessThanOrEqual(2000, $remaining);
                usleep(($remaining + 5) * 1000);

                return '';
            });

        $started = hrtime(true);
        $this->assertFalse($this->capabilitiesWith($runtime)['nat_supported']);
        $this->assertLessThan(3000, (hrtime(true) - $started) / 1_000_000);
        Queue::assertPushed(RefreshNatCapabilityJob::class, 1);
        Queue::assertPushed(RefreshNatCapabilityJob::class, fn (RefreshNatCapabilityJob $job) => $job->uniqueId() === '11:77');
    }

    public function test_concurrent_capability_probe_for_same_host_returns_without_starting_another_probe(): void
    {
        config(['queue.default' => 'database']);
        Queue::fake();
        $lock = NatModulePageReader::lock(11, 77);
        $this->assertTrue($lock->get());

        $runtime = $this->createMock(ProvidesBoundedCustomModulePage::class);
        // 仅在锁释放后获取一次页面。调用端通过同一供应商实例键竞争。
        $runtime->expects($this->once())->method('fetchCustomModulePageWithin')->willReturn('<section>NAT</section>');
        try {
            $this->assertFalse($this->capabilitiesWith($runtime)['nat_supported']);
            Queue::assertNothingPushed();
        } finally {
            $lock->release();
        }

        // 缓存中的能力响应仍保留短 TTL，用另一次独立的本地服务查询同一上游主机。
        $this->assertTrue($this->capabilitiesWith($runtime, serviceId: 3459)['nat_supported']);
        Queue::assertNothingPushed();
    }

    /**
     * @return array<string, mixed>
     */
    private function capabilitiesWith(object $runtime, bool $throwOnModules = false, int $serviceId = 3458): array
    {
        $detailService = $this->getMockBuilder(ServiceDetailService::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['findUserService', 'canManageService', 'resolveUpstreamContext', 'fetchSupportedModules'])
            ->getMock();

        $service = (new ReflectionClass(Service::class))->newInstanceWithoutConstructor();
        $service->id = $serviceId;
        $service->user_id = 2041;

        $user = (new ReflectionClass(User::class))->newInstanceWithoutConstructor();
        $user->id = 2041;

        $supplier = new Supplier;
        $supplier->id = 11;

        $detailService->method('findUserService')->willReturn($service);
        $detailService->method('canManageService')->willReturn(true);
        $detailService->method('resolveUpstreamContext')->willReturn([$runtime, $supplier, 77, 'jwt']);

        if ($throwOnModules) {
            $detailService->method('fetchSupportedModules')->willThrowException(new \RuntimeException('上游没有 supported_modules'));
        } else {
            $detailService->method('fetchSupportedModules')->willReturn([]);
        }

        return (new ServiceConsoleAreaService($detailService, new ServiceConsoleAssetService))
            ->capabilitiesForUser($user, $serviceId);
    }
}

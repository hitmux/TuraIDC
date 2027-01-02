<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Exceptions\BusinessException;
use App\Models\Service;
use App\Services\ClientServiceConsole\ServiceDetailService;
use App\Services\ClientServiceConsole\ServiceNatService;
use App\Services\ClientServiceConsole\ServiceSecurityGroupService;
use App\Services\ClientServiceConsole\ServiceTransformService;
use App\Services\System\OperationLogService;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class ServiceSecurityGroupOwnershipFilterTest extends TestCase
{
    #[Test]
    public function it_only_returns_security_groups_that_belong_to_the_current_machine(): void
    {
        $service = new ServiceSecurityGroupService(
            $this->createMock(OperationLogService::class),
            $this->createMock(ServiceDetailService::class),
            $this->createMock(ServiceTransformService::class),
            $this->createMock(ServiceNatService::class),
        );

        $html = <<<'HTML'
<div class="table-responsive">
  <table>
    <tbody>
      <tr>
        <td>（当前）machine-current-group</td>
        <td>当前机器正在使用</td>
        <td>
          <button class="trview" data-id="101">查看</button>
          <button class="apply" data-id="101" disabled>已应用</button>
          <button class="deletegroup" data-id="101">删除</button>
        </td>
      </tr>
      <tr>
        <td>other-machine-group</td>
        <td>不是当前机器的候选安全组</td>
        <td>
          <button class="apply" data-id="102">应用</button>
          <button class="deletegroup" data-id="102">删除</button>
        </td>
      </tr>
    </tbody>
  </table>
</div>
HTML;

        $groups = $this->invokePrivateMethod($service, 'extractSecurityGroupRows', [
            $html,
            ['ids' => [101]],
        ]);

        $this->assertCount(1, $groups);
        $this->assertSame(101, $groups[0]['id']);
        $this->assertSame('machine-current-group', $groups[0]['name']);
        $this->assertTrue($groups[0]['is_applied']);
    }

    #[Test]
    public function it_filters_out_other_machine_groups_even_when_both_rows_are_viewable(): void
    {
        $service = new ServiceSecurityGroupService(
            $this->createMock(OperationLogService::class),
            $this->createMock(ServiceDetailService::class),
            $this->createMock(ServiceTransformService::class),
            $this->createMock(ServiceNatService::class),
        );

        $html = <<<'HTML'
<div class="table-responsive">
  <table>
    <tbody>
      <tr>
        <td>1</td>
        <td>当前机器安全组</td>
        <td>
          <button class="trview" data-id="976">查看</button>
          <button class="apply" data-id="976">应用</button>
          <button class="deletegroup" data-id="976">删除</button>
        </td>
      </tr>
      <tr>
        <td>123</td>
        <td>别人的安全组</td>
        <td>
          <button class="trview" data-id="1001">查看</button>
          <button class="apply" data-id="1001">应用</button>
          <button class="deletegroup" data-id="1001">删除</button>
        </td>
      </tr>
    </tbody>
  </table>
</div>
HTML;

        $groups = $this->invokePrivateMethod($service, 'extractSecurityGroupRows', [
            $html,
            ['ids' => [976]],
        ]);

        $this->assertCount(1, $groups);
        $this->assertSame(976, $groups[0]['id']);
        $this->assertSame('1', $groups[0]['name']);
        $this->assertFalse($groups[0]['is_applied']);
    }

    #[Test]
    public function it_reads_persistent_owned_security_group_ids_from_service_provision_data(): void
    {
        $service = new ServiceSecurityGroupService(
            $this->createMock(OperationLogService::class),
            $this->createMock(ServiceDetailService::class),
            $this->createMock(ServiceTransformService::class),
            $this->createMock(ServiceNatService::class),
        );

        $localService = $this->unbootedService();
        $localService->setRawAttributes(['id' => 901, 'provision_data' => json_encode(['owned_security_group_ids' => [1337, '1337', 0, -1, 2002]])]);
        $localService->setAttribute('provision_data', ['owned_security_group_ids' => [1337, '1337', 0, -1, 2002]]);

        $bindings = $this->invokePrivateMethod($service, 'resolveOwnedSecurityGroupBindingsForService', [$localService]);

        $this->assertSame(['ids' => [1337, 2002]], $bindings);
    }

    #[Test]
    public function it_rejects_viewing_security_group_rules_when_group_is_not_bound_to_current_host(): void
    {
        $service = new ServiceSecurityGroupService(
            $this->createMock(OperationLogService::class),
            $this->createMock(ServiceDetailService::class),
            $this->createMock(ServiceTransformService::class),
            $this->createMock(ServiceNatService::class),
        );

        $allowed = $this->invokePrivateMethod($service, 'isSecurityGroupBoundToBindings', [
            ['ids' => [976]],
            1001,
        ]);

        $this->assertFalse($allowed);
    }

    #[Test]
    public function it_allows_viewing_security_group_rules_when_group_is_bound_to_current_host(): void
    {
        $service = new ServiceSecurityGroupService(
            $this->createMock(OperationLogService::class),
            $this->createMock(ServiceDetailService::class),
            $this->createMock(ServiceTransformService::class),
            $this->createMock(ServiceNatService::class),
        );

        $allowed = $this->invokePrivateMethod($service, 'isSecurityGroupBoundToBindings', [
            ['ids' => [1001, 976]],
            1001,
        ]);

        $this->assertTrue($allowed);
    }

    #[Test]
    public function it_rejects_matching_security_group_by_name_collision_when_id_is_not_owned(): void
    {
        $service = new ServiceSecurityGroupService(
            $this->createMock(OperationLogService::class),
            $this->createMock(ServiceDetailService::class),
            $this->createMock(ServiceTransformService::class),
            $this->createMock(ServiceNatService::class),
        );

        $allowed = $this->invokePrivateMethod($service, 'isSecurityGroupBoundToBindings', [
            ['ids' => [1001, 976], 'names' => ['222']],
            1007,
        ]);

        $this->assertFalse($allowed);
    }

    #[Test]
    public function it_rejects_hidden_security_group_ids_for_write_operations(): void
    {
        $service = new class($this->createMock(OperationLogService::class), $this->createMock(ServiceDetailService::class), $this->createMock(ServiceTransformService::class), $this->createMock(ServiceNatService::class)) extends ServiceSecurityGroupService
        {
            public function resolveSecurityGroupContext(Service $service, bool $fresh = false): array
            {
                return [
                    'groups' => [
                        ['id' => 976, 'name' => '1'],
                    ],
                    'raw_groups' => [
                        ['id' => 976, 'name' => '1'],
                        ['id' => 1001, 'name' => '123'],
                    ],
                ];
            }
        };

        $this->expectException(BusinessException::class);
        $this->expectExceptionMessage('安全组不存在或不允许当前服务操作');

        $this->invokePrivateMethod($service, 'assertSecurityGroupVisibleToCurrentHost', [$this->unbootedService(), 1001]);
    }

    #[Test]
    public function it_allows_visible_security_group_ids_for_write_operations(): void
    {
        $service = new class($this->createMock(OperationLogService::class), $this->createMock(ServiceDetailService::class), $this->createMock(ServiceTransformService::class), $this->createMock(ServiceNatService::class)) extends ServiceSecurityGroupService
        {
            public function resolveSecurityGroupContext(Service $service, bool $fresh = false): array
            {
                return [
                    'groups' => [
                        ['id' => 976, 'name' => '1'],
                    ],
                    'raw_groups' => [
                        ['id' => 976, 'name' => '1'],
                        ['id' => 1001, 'name' => '123'],
                    ],
                ];
            }
        };

        $context = $this->invokePrivateMethod($service, 'assertSecurityGroupVisibleToCurrentHost', [$this->unbootedService(), 976]);

        $this->assertSame([['id' => 976, 'name' => '1']], $context['groups']);
    }

    /**
     * 免启动 Service 实例：bootSoftDeletes 会触发 Schema facade，纯单测进程不可用，
     * 且首个 new Service 的启动顺序会让本组测试互相依赖（顺带修掉既有顺序性失败）。
     */
    private function unbootedService(): Service
    {
        return (new \ReflectionClass(Service::class))->newInstanceWithoutConstructor();
    }

    private function invokePrivateMethod(object $target, string $method, array $arguments = []): mixed
    {
        $reflection = new \ReflectionMethod($target, $method);

        return $reflection->invokeArgs($target, $arguments);
    }
}

<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\ClientServiceConsole\ServiceConsoleAreaService;
use PHPUnit\Framework\TestCase;

/**
 * 端口转发（NAT）能力判定：独立 IP 与端口转发互斥。
 *
 * 生产实例 ser111608170755 是独立 IP 产品（dedicated_ip = ip_address），但上游
 * 按供应商级下发模块列表，里面带 NAT 转发模块，导致控制台多出「端口转发」面板。
 * 判定规则抽成静态纯函数后在这里锁住。
 */
class ServiceConsoleNatCapabilityTest extends TestCase
{
    public function test_module_without_nat_never_supports_nat(): void
    {
        $this->assertFalse(ServiceConsoleAreaService::resolveNatSupported(false, ''));
        $this->assertFalse(ServiceConsoleAreaService::resolveNatSupported(false, '1.2.3.4'));
    }

    public function test_shared_ip_instance_keeps_nat_when_module_declares_it(): void
    {
        $this->assertTrue(ServiceConsoleAreaService::resolveNatSupported(true, ''));
        $this->assertTrue(ServiceConsoleAreaService::resolveNatSupported(true, null));
        $this->assertTrue(ServiceConsoleAreaService::resolveNatSupported(true, '--'));
        $this->assertTrue(ServiceConsoleAreaService::resolveNatSupported(true, '0.0.0.0'));
    }

    public function test_dedicated_ip_instance_drops_nat_even_if_module_declares_it(): void
    {
        // 生产实例 ser111608170755：dedicated_ip = 85.137.240.166
        $this->assertFalse(ServiceConsoleAreaService::resolveNatSupported(true, '85.137.240.166'));
        $this->assertFalse(ServiceConsoleAreaService::resolveNatSupported(true, ' 1.2.3.4 '));
        $this->assertFalse(ServiceConsoleAreaService::resolveNatSupported(true, '100.128.0.1'));
    }

    public function test_private_and_cgnat_ips_keep_nat_when_module_declares_it(): void
    {
        foreach (['10.0.0.1', '172.16.0.1', '192.168.1.10', '100.64.0.1', '100.127.255.254'] as $ip) {
            $this->assertTrue(ServiceConsoleAreaService::resolveNatSupported(true, $ip), "{$ip} 不应被视为独立公网 IP");
        }
    }

    public function test_explicit_nat_template_or_mode_keeps_nat_even_with_public_ip(): void
    {
        $this->assertTrue(ServiceConsoleAreaService::resolveNatSupported(true, '85.137.240.166', forceNat: true));
        $this->assertFalse(ServiceConsoleAreaService::resolveNatSupported(false, '85.137.240.166', forceNat: true));
    }
}

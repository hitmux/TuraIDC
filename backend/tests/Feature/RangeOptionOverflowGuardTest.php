<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Exceptions\BusinessException;
use App\Services\Order\Concerns\HandlesOrderCalculation;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class RangeOptionOverflowGuardTest extends TestCase
{
    #[Test]
    public function range_option_throws_when_value_exceeds_all_steps_without_open_ended_tier(): void
    {
        $probe = new CalculationProbe;

        $this->expectException(BusinessException::class);
        $this->expectExceptionMessage('配置项「CPU 核心数」超出可选范围');

        $probe->probeRangeOption([
            'name' => 'CPU 核心数',
            'field' => 'cpu',
            'qty_minimum' => 1,
            'qty_stage' => 1,
            'sub' => [
                ['qty_minimum' => 1, 'qty_maximum' => 4, 'pricing' => ['monthly' => '10.00']],
                ['qty_minimum' => 5, 'qty_maximum' => 8, 'pricing' => ['monthly' => '20.00']],
            ],
        ], 'monthly', ['cpu' => 999999], 'cpu');
    }

    #[Test]
    public function range_option_charges_normally_when_open_ended_tier_exists(): void
    {
        $probe = new CalculationProbe;

        $result = $probe->probeRangeOption([
            'name' => 'IP 数量',
            'field' => 'ip_num',
            'qty_minimum' => 1,
            'qty_stage' => 1,
            'sub' => [
                ['qty_minimum' => 1, 'qty_maximum' => 2, 'pricing' => ['monthly' => '5.00']],
                // 无上限兜底段（qty_maximum = 0）
                ['qty_minimum' => 3, 'qty_maximum' => 0, 'pricing' => ['monthly' => '3.00']],
            ],
        ], 'monthly', ['ip_num' => 10], 'ip_num');

        $this->assertGreaterThan(0, $result['amount']);
        $this->assertSame(10, $result['selected_value']);
    }

    #[Test]
    public function range_option_charges_within_defined_steps(): void
    {
        $probe = new CalculationProbe;

        $result = $probe->probeRangeOption([
            'name' => '内存',
            'field' => 'memory',
            'qty_minimum' => 1,
            'qty_stage' => 1,
            'sub' => [
                ['qty_minimum' => 1, 'qty_maximum' => 4, 'pricing' => ['monthly' => '8.00']],
                ['qty_minimum' => 5, 'qty_maximum' => 8, 'pricing' => ['monthly' => '15.00']],
            ],
        ], 'monthly', ['memory' => 4], 'memory');

        $this->assertSame(32.0, $result['amount']);
        $this->assertSame(4, $result['selected_value']);
    }

    #[Test]
    public function zero_priced_placeholder_tier_does_not_shadow_later_priced_tier(): void
    {
        $probe = new CalculationProbe;

        // 上游把「首档免费」写成 qty_minimum=0、qty_maximum=0 的占位 sub（0GB），
        // 而 0 在这套计费里同时表示「无上限」，于是零价档位先命中就把 0 元返回了，
        // 后面真正的「额外数据盘 1..300、每 10GB 3 元」永远轮不到。
        $result = $probe->probeRangeOption([
            'name' => '数据盘',
            'field' => 'datadisk',
            'qty_minimum' => 0,
            'qty_stage' => 10,
            'sub' => [
                ['qty_minimum' => 0, 'qty_maximum' => 0, 'pricing' => []],
                ['qty_minimum' => 1, 'qty_maximum' => 300, 'pricing' => ['monthly' => '3.00']],
            ],
        ], 'monthly', ['datadisk' => 30], 'datadisk');

        // 30GB = 3 个 10GB 台阶 × 3.00
        $this->assertSame(9.0, $result['amount']);
        $this->assertSame(30, $result['selected_value']);
    }

    #[Test]
    public function zero_quantity_still_costs_nothing_when_only_free_tier_matches(): void
    {
        $probe = new CalculationProbe;

        $result = $probe->probeRangeOption([
            'name' => '数据盘',
            'field' => 'datadisk',
            'qty_minimum' => 0,
            'qty_stage' => 10,
            'sub' => [
                ['qty_minimum' => 0, 'qty_maximum' => 0, 'pricing' => []],
                ['qty_minimum' => 1, 'qty_maximum' => 300, 'pricing' => ['monthly' => '3.00']],
            ],
        ], 'monthly', ['datadisk' => 0], 'datadisk');

        $this->assertSame(0.0, $result['amount']);
    }

    #[Test]
    public function range_option_without_visible_steps_keeps_zero_amount(): void
    {
        $probe = new CalculationProbe;

        $result = $probe->probeRangeOption([
            'name' => '带宽',
            'field' => 'bw',
            'qty_minimum' => 1,
            'qty_stage' => 1,
            'sub' => [],
        ], 'monthly', ['bw' => 100], 'bw');

        $this->assertSame(0.0, $result['amount']);
    }

    #[Test]
    public function value_in_tier_gap_inside_declared_range_is_priced_by_next_tier(): void
    {
        $probe = new CalculationProbe;

        // 上游把「系统盘 120G 免费」和「131~1024 每 G 0.8 元」之间的 121~130 留成了空隙。
        // 声明范围是 120~1024，前台滑块能拖到 121，此前会拿到「超出可选范围」而无法下单。
        $item = [
            'name' => '系统盘',
            'field' => 'system_disk_size',
            'option_type' => 15,
            'qty_minimum' => 120,
            'qty_maximum' => 1024,
            'qty_stage' => 1,
            'sub' => [
                ['qty_minimum' => 120, 'qty_maximum' => 120, 'pricing' => []],
                ['qty_minimum' => 131, 'qty_maximum' => 1024, 'pricing' => ['monthly' => '0.80']],
            ],
        ];

        // 阶梯型（option_type 15）：131 落在 131~1024 档，按「区间内数量」
        // （131 - 131 + 1 = 1 个台阶）计费，与上游魔方 quantityStagePrice 一致。
        foreach ([121, 125, 130, 131] as $value) {
            $result = $probe->probeRangeOption($item, 'monthly', ['system_disk_size' => $value], 'system_disk_size');

            $this->assertSame(0.8, $result['amount'], "取值 {$value} 应按下一档计 1 个台阶");
            $this->assertSame($value, $result['selected_value']);
        }

        $free = $probe->probeRangeOption($item, 'monthly', ['system_disk_size' => 120], 'system_disk_size');
        $this->assertSame(0.0, $free['amount']);
    }

    #[Test]
    public function value_in_tier_gap_without_following_tier_charges_by_lower_tier(): void
    {
        $probe = new CalculationProbe;

        // 只有 1~100 一档，声明范围却到 200：101~200 无档位覆盖，
        // 既不能 0 元放行，也不能让用户下不了单。
        $result = $probe->probeRangeOption([
            'name' => '数据盘',
            'field' => 'data_disk_size',
            'qty_minimum' => 1,
            'qty_maximum' => 200,
            'qty_stage' => 1,
            'sub' => [
                ['qty_minimum' => 1, 'qty_maximum' => 100, 'pricing' => ['monthly' => '1.00']],
            ],
        ], 'monthly', ['data_disk_size' => 150], 'data_disk_size');

        $this->assertSame(150.0, $result['amount']);
    }

    #[Test]
    public function value_beyond_declared_range_still_throws_with_zero_placeholder_tier_present(): void
    {
        $probe = new CalculationProbe;

        // 有界子档虽然覆盖 999，父项只对外销售到 300。
        $this->expectException(BusinessException::class);
        $this->expectExceptionMessage('配置项「数据盘」超出可选范围');

        $probe->probeRangeOption([
            'name' => '数据盘',
            'field' => 'datadisk',
            'qty_minimum' => 0,
            'qty_maximum' => 300,
            'qty_stage' => 10,
            'sub' => [
                ['qty_minimum' => 0, 'qty_maximum' => 0, 'pricing' => []],
                ['qty_minimum' => 1, 'qty_maximum' => 1000, 'pricing' => ['monthly' => '3.00']],
            ],
        ], 'monthly', ['datadisk' => 999], 'datadisk');
    }

    #[Test]
    public function free_only_placeholder_group_keeps_legacy_free_reading(): void
    {
        $probe = new CalculationProbe;

        // 整组只有不带单价的 0/0 档位、组内没有有界档位时，它承担整段父项范围，
        // 按 0 元（与引入本条判据前一致）——上游把范围写在父项上、这项不单卖。
        $result = $probe->probeRangeOption([
            'name' => 'IP数量',
            'field' => 'ip_num',
            'qty_minimum' => 1,
            'qty_maximum' => 5,
            'qty_stage' => 1,
            'sub' => [
                ['qty_minimum' => 0, 'qty_maximum' => 0, 'pricing' => []],
            ],
        ], 'monthly', ['ip_num' => 5], 'ip_num');

        $this->assertSame(0.0, $result['amount']);
    }

    #[Test]
    public function open_ended_reading_is_still_capped_by_declared_range(): void
    {
        $probe = new CalculationProbe;

        // 同样的「IP数量 1~5 + 0/0 免费档」，填 6 已越过父项声明的可选范围，
        // 不能被无上限读法放行成免费。
        $this->expectException(BusinessException::class);
        $this->expectExceptionMessage('配置项「IP数量」超出可选范围');

        $probe->probeRangeOption([
            'name' => 'IP数量',
            'field' => 'ip_num',
            'qty_minimum' => 1,
            'qty_maximum' => 5,
            'qty_stage' => 1,
            'sub' => [
                ['qty_minimum' => 0, 'qty_maximum' => 0, 'pricing' => []],
            ],
        ], 'monthly', ['ip_num' => 6], 'ip_num');
    }

    #[Test]
    public function all_placeholder_tiers_fall_back_to_open_ended_reading(): void
    {
        $probe = new CalculationProbe;

        // 全部档位都是 0/0（上游把范围写在父项声明里，档位只给单价）时，
        // 0/0 不能被读成「只支持 0」，否则整个区间会变成下不了单。
        $item = [
            'name' => '系统盘',
            'field' => 'system_disk_size',
            'qty_minimum' => 40,
            'qty_maximum' => 1000,
            'qty_stage' => 1,
            'sub' => [
                ['qty_minimum' => 0, 'qty_maximum' => 0, 'pricing' => []],
                ['qty_minimum' => 0, 'qty_maximum' => 0, 'pricing' => ['monthly' => '1.00']],
            ],
        ];

        $result = $probe->probeRangeOption($item, 'monthly', ['system_disk_size' => 500], 'system_disk_size');

        $this->assertSame(500.0, $result['amount']);
    }

    #[Test]
    public function multi_tier_non_stage_option_above_last_tier_falls_back_to_last_tier(): void
    {
        $probe = new CalculationProbe;

        // 两档非阶梯型：1~100 每 G 1 元、101~200 每 G 2 元，声明上限 300；
        // 取 250 超出末档但仍在声明范围内，必须回退最后一档（min=101, price=2.00）而非首档（min=1, price=1.00）。
        $result = $probe->probeRangeOption([
            'name' => '数据盘',
            'field' => 'data_disk_size',
            'option_type' => 14,
            'qty_minimum' => 1,
            'qty_maximum' => 300,
            'qty_stage' => 1,
            'sub' => [
                ['qty_minimum' => 1, 'qty_maximum' => 100, 'pricing' => ['monthly' => '1.00']],
                ['qty_minimum' => 101, 'qty_maximum' => 200, 'pricing' => ['monthly' => '2.00']],
            ],
        ], 'monthly', ['data_disk_size' => 250], 'data_disk_size');

        $this->assertSame(500.0, $result['amount']);
        $this->assertSame(250, $result['selected_value']);
    }

    #[Test]
    public function multi_tier_stage_option_falls_back_to_last_tier_above_max_and_next_tier_in_middle_gap(): void
    {
        $probe = new CalculationProbe;

        // 两档阶梯型（option_type=15）：1~100 每 G 1 元、121~200 每 G 2 元，声明上限 300
        $item = [
            'name' => '系统盘',
            'field' => 'system_disk_size',
            'option_type' => 15,
            'qty_minimum' => 1,
            'qty_maximum' => 300,
            'qty_stage' => 1,
            'sub' => [
                ['qty_minimum' => 1, 'qty_maximum' => 100, 'pricing' => ['monthly' => '1.00']],
                ['qty_minimum' => 121, 'qty_maximum' => 200, 'pricing' => ['monthly' => '2.00']],
            ],
        ];

        // 1) 超末档（250 > 200）：回退末档（min=121, price=2.00），阶梯步数 = 250 - 121 + 1 = 130 → 260.0
        $overflow = $probe->probeRangeOption($item, 'monthly', ['system_disk_size' => 250], 'system_disk_size');
        $this->assertSame(260.0, $overflow['amount']);
        $this->assertSame(250, $overflow['selected_value']);

        // 2) 中间空隙（110 落在 100 与 121 之间）：命中下一档（min=121, price=2.00），按 1 步计价 → 2.0
        $gap = $probe->probeRangeOption($item, 'monthly', ['system_disk_size' => 110], 'system_disk_size');
        $this->assertSame(2.0, $gap['amount']);
        $this->assertSame(110, $gap['selected_value']);
    }

    #[Test]
    public function absurdly_large_range_value_does_not_overflow_to_negative_steps(): void
    {
        // 无上限阶梯档 + step=1：PHP 会把超大数字字符串饱和成 PHP_INT_MAX，
        // ceil() 的浮点结果强转 int 会溢出成负数 → 总价变负。必须拒掉而不是靠下游兜底。
        $probe = new CalculationProbe;

        $this->expectException(BusinessException::class);
        $this->expectExceptionMessage('配置项数量过大，超出可选范围');

        $probe->probeRangeOption([
            'name' => '额外硬盘',
            'field' => 'datadisk',
            'qty_minimum' => 0,
            'qty_maximum' => 0,
            'qty_stage' => 1,
            'sub' => [
                ['qty_minimum' => 1, 'qty_maximum' => 0, 'pricing' => ['monthly' => '1.00']],
            ],
        ], 'monthly', ['datadisk' => (string) PHP_INT_MAX], 'datadisk');
    }
}

final class CalculationProbe
{
    use HandlesOrderCalculation;

    /**
     * @param  array<string, mixed>  $item
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    public function probeRangeOption(array $item, string $billingCycle, array $config, string $field): array
    {
        return $this->calculateRangeOptionExtraDetail($item, $billingCycle, $config, $field);
    }
}

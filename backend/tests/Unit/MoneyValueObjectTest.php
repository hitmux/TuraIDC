<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\ValueObjects\Money;
use InvalidArgumentException;
use OverflowException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Money 不可变金额值对象单元测试：整数分精度、十进制解析、基点缩放与溢出边界。
 */
final class MoneyValueObjectTest extends TestCase
{
    public function test_construction_formatting_and_serialization(): void
    {
        $zero = Money::zero();
        $this->assertSame(0, $zero->cents());
        $this->assertSame('0.00', $zero->toYuanString());
        $this->assertSame('0.00', (string) $zero);
        $this->assertSame('"0.00"', json_encode($zero, JSON_THROW_ON_ERROR));

        $positive = Money::fromCents(1230);
        $this->assertSame(1230, $positive->cents());
        $this->assertSame('12.30', $positive->toYuanString());
        $this->assertSame('"12.30"', json_encode($positive, JSON_THROW_ON_ERROR));

        $smallNegative = Money::fromCents(-5);
        $this->assertSame(-5, $smallNegative->cents());
        $this->assertSame('-0.05', $smallNegative->toYuanString());
        $this->assertSame('-0.05', (string) $smallNegative);

        $negativeYuan = Money::fromCents(-100);
        $this->assertSame('-1.00', $negativeYuan->toYuanString());

        // PHP_INT_MIN 格式化不能经过 float
        $minMoney = Money::fromCents(PHP_INT_MIN);
        $this->assertSame('-92233720368547758.08', $minMoney->toYuanString());
    }

    public function test_from_yuan_parses_integers_and_exact_decimal_strings(): void
    {
        $this->assertSame(0, Money::fromYuan(0)->cents());
        $this->assertSame(1500, Money::fromYuan(15)->cents());
        $this->assertSame(-2500, Money::fromYuan(-25)->cents());

        $this->assertSame(1230, Money::fromYuan('12.3')->cents());
        $this->assertSame(1230, Money::fromYuan('12.30')->cents());
        $this->assertSame(1230, Money::fromYuan(' +0012.30 ')->cents());
        $this->assertSame(-5, Money::fromYuan('-0.05')->cents());
        $this->assertSame(0, Money::fromYuan('-0.00')->cents());
        $this->assertSame('0.00', Money::fromYuan('-0.00')->toYuanString());
        $this->assertSame(PHP_INT_MAX, Money::fromYuan('92233720368547758.07')->cents());
        $this->assertSame(PHP_INT_MIN, Money::fromYuan('-92233720368547758.08')->cents());
    }

    public function test_from_yuan_supports_explicit_half_up_rounding(): void
    {
        $this->assertSame(1235, Money::fromYuan('12.345', true)->cents());
        $this->assertSame(1234, Money::fromYuan('12.344', true)->cents());
        $this->assertSame(-1235, Money::fromYuan('-12.345', true)->cents());
        $this->assertSame(-1234, Money::fromYuan('-12.344', true)->cents());
        $this->assertSame(1000, Money::fromYuan('9.995', true)->cents());
        $this->assertSame(-1000, Money::fromYuan('-9.995', true)->cents());
    }

    public function test_from_numeric_preserves_decimal_string_precision_and_handles_int_and_float(): void
    {
        // 大额高精度十进制字符串不经过 float 转换，分位精确无损
        $highPrecision = Money::fromNumeric('99999999999999.99');
        $this->assertSame(9_999_999_999_999_999, $highPrecision->cents());
        $this->assertSame('99999999999999.99', $highPrecision->toYuanString());
        $this->assertSame('-99999999999999.99', Money::fromNumeric('-99999999999999.99')->toYuanString());

        // int 与 string
        $this->assertSame(0, Money::fromNumeric(0)->cents());
        $this->assertSame(1500, Money::fromNumeric(15)->cents());
        $this->assertSame(-2500, Money::fromNumeric(-25)->cents());
        $this->assertSame(1235, Money::fromNumeric(' 12.345 ')->cents());
        $this->assertSame(1234, Money::fromNumeric('12.34', false)->cents());

        // 有限 float：默认允许四舍五入，关闭舍入时接受精确到分并拒绝亚分浮点
        $this->assertSame(1234, Money::fromNumeric(12.34)->cents());
        $this->assertSame(1235, Money::fromNumeric(12.345)->cents());
        $this->assertSame(1234, Money::fromNumeric(12.34, false)->cents());
        $this->assertSame(0, Money::fromNumeric(-0.0, false)->cents());
    }

    public function test_parse_or_zero_handles_scientific_leading_trailing_dot_and_invalid_inputs(): void
    {
        // 标准十进制（大额不经浮点）
        $this->assertSame(9_999_999_999_999_999, Money::parseOrZero('99999999999999.99')->cents());
        $this->assertSame(1235, Money::parseOrZero(' 12.345 ')->cents());

        // 合法 PHP 数值字符串边界：科学计数法、前导/尾随小数点
        $this->assertSame(0, Money::parseOrZero('0E-8')->cents());
        $this->assertSame(0, Money::parseOrZero('1e-5')->cents());
        $this->assertSame(15000, Money::parseOrZero('1.5E2')->cents());
        $this->assertSame(50, Money::parseOrZero('.50')->cents());
        $this->assertSame(-25, Money::parseOrZero('-.25')->cents());
        $this->assertSame(500, Money::parseOrZero('5.')->cents());
        $this->assertSame(1000, Money::parseOrZero('+10.')->cents());

        // Money 实例直通
        $existing = Money::fromCents(420);
        $this->assertSame($existing, Money::parseOrZero($existing));

        // 非法或非有限输入安全降级为零元，绝不抛未捕获异常
        $this->assertSame(0, Money::parseOrZero(null)->cents());
        $this->assertSame(0, Money::parseOrZero('')->cents());
        $this->assertSame(0, Money::parseOrZero('abc')->cents());
        $this->assertSame(0, Money::parseOrZero(INF)->cents());
        $this->assertSame(0, Money::parseOrZero(-INF)->cents());
        $this->assertSame(0, Money::parseOrZero(NAN)->cents());
        $this->assertSame(0, Money::parseOrZero('1e9999')->cents());
    }

    #[DataProvider('invalidNumericProvider')]
    public function test_from_numeric_rejects_non_finite_and_invalid_values(mixed $invalid, bool $allowRounding): void
    {
        $this->expectException(InvalidArgumentException::class);

        Money::fromNumeric($invalid, $allowRounding);
    }

    /**
     * @return array<string, array{0: mixed, 1: bool}>
     */
    public static function invalidNumericProvider(): array
    {
        return [
            'positive inf' => [INF, true],
            'negative inf' => [-INF, true],
            'nan' => [NAN, true],
            'positive inf strict' => [INF, false],
            'nan strict' => [NAN, false],
            'sub cent float strict' => [12.345, false],
            'tiny scientific float strict' => [1e-6, false],
            'sub cent string strict' => ['12.345', false],
            'scientific string' => ['1e2', true],
            'empty string' => ['', true],
            'non numeric string' => ['abc', true],
            'null' => [null, true],
            'bool' => [true, true],
            'array' => [[12.34], true],
            'object' => [new \stdClass, true],
        ];
    }

    #[DataProvider('invalidYuanStringProvider')]
    public function test_from_yuan_rejects_malformed_or_excess_precision_strings(string $invalid): void
    {
        $this->expectException(InvalidArgumentException::class);

        Money::fromYuan($invalid);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function invalidYuanStringProvider(): array
    {
        return [
            'empty' => [''],
            'whitespace' => ['   '],
            'scientific lowercase' => ['1e2'],
            'scientific uppercase' => ['1.5E3'],
            'scientific negative exp' => ['1e-2'],
            'three decimals strict' => ['12.345'],
            'sub cent strict' => ['0.001'],
            'non numeric' => ['abc'],
            'currency suffix' => ['12.34元'],
            'thousands separator' => ['1,000.00'],
            'missing integer part' => ['.50'],
            'trailing dot' => ['12.'],
            'multiple dots' => ['1.2.3'],
            'nan' => ['NaN'],
            'inf' => ['INF'],
            'space after sign' => ['- 5.00'],
        ];
    }

    public function test_arithmetic_and_immutability(): void
    {
        // 经典二进制浮点坑：0.10 + 0.20 必须严格等于 0.30
        $a = Money::fromYuan('0.10');
        $b = Money::fromYuan('0.20');
        $sum = $a->add($b);

        $this->assertSame(30, $sum->cents());
        $this->assertSame('0.30', $sum->toYuanString());
        $this->assertSame(10, $a->cents());
        $this->assertSame(20, $b->cents());

        $diff = $a->subtract($b);
        $this->assertSame(-10, $diff->cents());
        $this->assertSame('-0.10', $diff->toYuanString());

        $this->assertSame(10, $diff->abs()->cents());
        $this->assertSame(10, $diff->negate()->cents());
        $this->assertSame(-10, $a->negate()->cents());
        $this->assertSame(0, Money::zero()->negate()->cents());
    }

    public function test_multiply_percentage_uses_basis_points_and_half_up_rounding(): void
    {
        // 10000 = 100%，8500 = 85% 折扣，50 = 0.5% 手续费
        $this->assertSame(1999, Money::fromYuan('19.99')->multiplyPercentage(10_000)->cents());
        $this->assertSame(0, Money::fromYuan('19.99')->multiplyPercentage(0)->cents());
        $this->assertSame(1699, Money::fromYuan('19.99')->multiplyPercentage(8_500)->cents());

        // 半分位严格 half-up（远离零）
        $this->assertSame(1, Money::fromYuan('1.00')->multiplyPercentage(50)->cents());
        $this->assertSame(0, Money::fromYuan('1.00')->multiplyPercentage(49)->cents());
        $this->assertSame(1, Money::fromCents(1)->multiplyPercentage(5_000)->cents());
        $this->assertSame(-1, Money::fromCents(-1)->multiplyPercentage(5_000)->cents());
        $this->assertSame(-1, Money::fromCents(1)->multiplyPercentage(-5_000)->cents());
        $this->assertSame(1, Money::fromCents(-1)->multiplyPercentage(-5_000)->cents());

        // 加价 150%
        $this->assertSame(1500, Money::fromYuan('10.00')->multiplyPercentage(15_000)->cents());

        // 大额不发生中间乘积溢出（10^15 * 10000 直接乘会超过 PHP_INT_MAX）
        $large = Money::fromCents(1_000_000_000_000_000);
        $this->assertSame(1_000_000_000_000_000, $large->multiplyPercentage(10_000)->cents());
        $this->assertSame(850_000_000_000_000, $large->multiplyPercentage(8_500)->cents());
    }

    public function test_predicates_and_comparisons(): void
    {
        $neg = Money::fromCents(-100);
        $zero = Money::zero();
        $pos = Money::fromCents(250);

        $this->assertTrue($zero->isZero());
        $this->assertFalse($zero->isPositive());
        $this->assertFalse($zero->isNegative());

        $this->assertTrue($pos->isPositive());
        $this->assertFalse($pos->isZero());
        $this->assertFalse($pos->isNegative());

        $this->assertTrue($neg->isNegative());
        $this->assertFalse($neg->isZero());
        $this->assertFalse($neg->isPositive());

        $this->assertTrue($pos->greaterThan($neg));
        $this->assertFalse($neg->greaterThan($pos));
        $this->assertFalse($pos->greaterThan(Money::fromCents(250)));

        $this->assertTrue($neg->lessThan($pos));
        $this->assertFalse($pos->lessThan($neg));
        $this->assertTrue($pos->equals(Money::fromYuan('2.50')));
        $this->assertFalse($pos->equals($neg));

        $this->assertSame(250, $neg->max($pos)->cents());
        $this->assertSame(250, $pos->max($neg)->cents());
        $this->assertSame(-100, $neg->min($pos)->cents());
        $this->assertSame(-100, $pos->min($neg)->cents());
    }

    public function test_overflow_guards_reject_out_of_range_values(): void
    {
        $this->assertThrowsOverflow(static fn (): Money => Money::fromYuan(PHP_INT_MAX));
        $this->assertThrowsOverflow(static fn (): Money => Money::fromYuan('92233720368547758.08'));
        $this->assertThrowsOverflow(static fn (): Money => Money::fromYuan('-92233720368547758.09'));
        $this->assertThrowsOverflow(static fn (): Money => Money::fromCents(PHP_INT_MAX)->add(Money::fromCents(1)));
        $this->assertThrowsOverflow(static fn (): Money => Money::fromCents(PHP_INT_MIN)->subtract(Money::fromCents(1)));
        $this->assertThrowsOverflow(static fn (): Money => Money::fromCents(PHP_INT_MIN)->abs());
        $this->assertThrowsOverflow(static fn (): Money => Money::fromCents(PHP_INT_MIN)->negate());
        $this->assertSame('239.88', Money::fromYuan('19.99')->multiplyInt(12)->toYuanString());
        $this->assertSame('-239.88', Money::fromYuan('19.99')->multiplyInt(-12)->toYuanString());
        $this->assertSame('0.00', Money::fromYuan('19.99')->multiplyInt(0)->toYuanString());
        $this->assertThrowsOverflow(static fn (): Money => Money::fromCents(PHP_INT_MAX)->multiplyPercentage(20_000));
        $this->assertThrowsOverflow(static fn (): Money => Money::fromCents(PHP_INT_MAX)->multiplyInt(2));
        $this->assertThrowsOverflow(static fn (): Money => Money::fromCents(PHP_INT_MIN)->multiplyInt(1));
    }

    /**
     * @param  callable(): mixed  $callback
     */
    private function assertThrowsOverflow(callable $callback): void
    {
        try {
            $callback();
            $this->fail('预期抛出 OverflowException，但未抛出');
        } catch (OverflowException) {
            $this->addToAssertionCount(1);
        }
    }
}

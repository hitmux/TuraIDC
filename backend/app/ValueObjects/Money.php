<?php

declare(strict_types=1);

namespace App\ValueObjects;

use InvalidArgumentException;
use JsonSerializable;
use OverflowException;
use Stringable;

/**
 * 不可变金额值对象（以整数“分”为单位存储，彻底杜绝二进制浮点精度污染）。
 *
 * 设计约束：
 * - 不依赖 bcmath 扩展，纯 64 位整数与十进制字符串定标解析实现；
 * - 拒绝科学计数法、非数字字符与隐式浮点入参；
 * - 算术与百分比运算均执行整数溢出保护，避免静默退化为 float。
 */
final readonly class Money implements JsonSerializable, Stringable
{
    public const int CENTS_PER_YUAN = 100;

    /** 基点满额刻度：10000 表示 100%，1 表示 0.01% */
    public const int BASIS_POINTS_SCALE = 10_000;

    private const int BASIS_POINTS_HALF = 5_000;

    private function __construct(
        private int $cents,
    ) {}

    /**
     * 从整数分构造金额对象。
     */
    public static function fromCents(int $cents): self
    {
        return new self($cents);
    }

    /**
     * 构造零金额对象。
     */
    public static function zero(): self
    {
        return new self(0);
    }

    /**
     * 从“元”金额构造金额对象（支持精确十进制字符串或整数）。
     *
     * 默认严格拒绝超过 2 位小数的输入；当 `$allowRounding` 为 true 时，
     * 对超出 2 位小数的部分采用纯十进制四舍五入（half-up，远离零方向）。
     */
    public static function fromYuan(string|int $amount, bool $allowRounding = false): self
    {
        if (is_int($amount)) {
            if ($amount > intdiv(PHP_INT_MAX, self::CENTS_PER_YUAN)
                || $amount < intdiv(PHP_INT_MIN, self::CENTS_PER_YUAN)) {
                throw new OverflowException('金额换算为分时发生整数溢出');
            }

            return new self($amount * self::CENTS_PER_YUAN);
        }

        $raw = trim($amount);
        if ($raw === '' || preg_match('/\A([+-])?(\d+)(?:\.(\d+))?\z/', $raw, $matches) !== 1) {
            throw new InvalidArgumentException('金额格式无效，仅支持标准十进制数字字符串');
        }

        $negative = $matches[1] === '-';
        $integerDigits = ltrim($matches[2], '0');
        if ($integerDigits === '') {
            $integerDigits = '0';
        }

        $fractionDigits = $matches[3] ?? '';
        $carry = 0;

        if (strlen($fractionDigits) > 2) {
            if (! $allowRounding) {
                throw new InvalidArgumentException('金额小数位不能超过 2 位');
            }

            if ((int) $fractionDigits[2] >= 5) {
                $carry = 1;
            }

            $fractionDigits = substr($fractionDigits, 0, 2);
        } else {
            $fractionDigits = str_pad($fractionDigits, 2, '0');
        }

        $fractionCents = (int) $fractionDigits + $carry;
        $extraYuan = intdiv($fractionCents, self::CENTS_PER_YUAN);
        $remainingCents = $fractionCents % self::CENTS_PER_YUAN;

        $cents = self::assembleCentsFromParts($integerDigits, $extraYuan, $remainingCents, $negative);

        return new self($cents);
    }

    /**
     * 从混合数值（int / 十进制 string / 有限 float）安全构造金额对象。
     *
     * - int 与十进制字符串直接走纯整数/字符串定标解析，不经过 float 转换，避免大额精度损失；
     * - float 强制校验 `is_finite()`，拒绝 INF / -INF / NAN；
     * - 其他类型或非法字符串统一抛出 `InvalidArgumentException`。
     */
    public static function fromNumeric(mixed $value, bool $allowRounding = true): self
    {
        if (is_int($value)) {
            return self::fromYuan($value, $allowRounding);
        }

        if (is_string($value)) {
            $trimmed = trim($value);
            if ($trimmed === '' || preg_match('/\A[+-]?\d+(?:\.\d+)?\z/', $trimmed) !== 1) {
                throw new InvalidArgumentException('金额格式无效，仅支持标准十进制数字字符串');
            }

            return self::fromYuan($trimmed, $allowRounding);
        }

        if (is_float($value)) {
            if (! is_finite($value)) {
                throw new InvalidArgumentException('Amount must be a finite number.');
            }

            if ($allowRounding) {
                return self::fromYuan(number_format($value, 2, '.', ''), true);
            }

            $formatted = (string) $value;
            if (preg_match('/\A[+-]?\d+(?:\.\d+)?\z/', $formatted) === 1) {
                return self::fromYuan($formatted, false);
            }

            if (abs($value) < 1.0) {
                throw new InvalidArgumentException('金额小数位不能超过 2 位');
            }

            return self::fromYuan(number_format($value, 0, '.', ''), false);
        }

        throw new InvalidArgumentException('金额必须为整数、有限浮点数或十进制数字字符串');
    }

    /**
     * 容错解析任意金额输入为不可变 `Money` 值对象；无法识别、空值或非有限值时安全返回零元。
     *
     * 兼容历史库表与上游回调中合法的 PHP 数值字符串（标准十进制、前导/尾随小数点如 `.50`/`5.`、
     * 以及科学计数法如 `0E-8`/`1e-5`），同时对标准十进制继续走纯字符串定标路径不经浮点。
     */
    public static function parseOrZero(mixed $value, bool $allowRounding = true): self
    {
        if ($value instanceof self) {
            return $value;
        }

        if (is_int($value)) {
            return self::fromYuan($value, $allowRounding);
        }

        if (is_float($value)) {
            if (! is_finite($value)) {
                return self::zero();
            }

            return self::fromNumeric($value, $allowRounding);
        }

        if (is_string($value)) {
            $trimmed = trim($value);
            if ($trimmed === '') {
                return self::zero();
            }

            if (preg_match('/\A[+-]?\d+(?:\.\d+)?\z/', $trimmed) === 1) {
                return self::fromYuan($trimmed, $allowRounding);
            }

            // 前导小数点（如 ".50"、"-.25"）与尾随小数点（如 "5."、"+10."）纯字符串规范化
            if (preg_match('/\A([+-])?\.(\d+)\z/', $trimmed, $m) === 1) {
                return self::fromYuan(($m[1] !== '' ? $m[1] : '').'0.'.$m[2], $allowRounding);
            }

            if (preg_match('/\A([+-])?(\d+)\.\z/', $trimmed, $m) === 1) {
                return self::fromYuan(($m[1] !== '' ? $m[1] : '').$m[2], $allowRounding);
            }

            if (is_numeric($trimmed)) {
                $asFloat = (float) $trimmed;
                if (! is_finite($asFloat)) {
                    return self::zero();
                }

                return self::fromNumeric($asFloat, $allowRounding);
            }

            return self::zero();
        }

        return self::zero();
    }

    /**
     * 获取底层整数分值。
     */
    public function cents(): int
    {
        return $this->cents;
    }

    /**
     * 格式化为固定 2 位小数的“元”字符串（如 "12.30"、"-0.05"），全程不经浮点。
     */
    public function toYuanString(): string
    {
        $sign = $this->cents < 0 ? '-' : '';
        $yuan = abs(intdiv($this->cents, self::CENTS_PER_YUAN));
        $rem = abs($this->cents % self::CENTS_PER_YUAN);

        return $sign.$yuan.'.'.str_pad((string) $rem, 2, '0', STR_PAD_LEFT);
    }

    /**
     * 金额相加，发生 64 位整数溢出时抛出异常。
     */
    public function add(self $other): self
    {
        if (($other->cents > 0 && $this->cents > PHP_INT_MAX - $other->cents)
            || ($other->cents < 0 && $this->cents < PHP_INT_MIN - $other->cents)) {
            throw new OverflowException('金额相加发生整数溢出');
        }

        return new self($this->cents + $other->cents);
    }

    /**
     * 金额相减，发生 64 位整数溢出时抛出异常。
     */
    public function subtract(self $other): self
    {
        if (($other->cents < 0 && $this->cents > PHP_INT_MAX + $other->cents)
            || ($other->cents > 0 && $this->cents < PHP_INT_MIN + $other->cents)) {
            throw new OverflowException('金额相减发生整数溢出');
        }

        return new self($this->cents - $other->cents);
    }

    /**
     * 按整数倍放大金额，带 64 位整数溢出保护（避免静默提升为 float 触发 TypeError）。
     */
    public function multiplyInt(int $multiplier): self
    {
        if ($this->cents === 0 || $multiplier === 0) {
            return self::zero();
        }

        if ($this->cents === PHP_INT_MIN || $multiplier === PHP_INT_MIN) {
            throw new OverflowException('金额整数倍增触及最小整数边界');
        }

        $negative = ($this->cents < 0) !== ($multiplier < 0);
        $magnitude = self::safeMultiplyPositive(abs($this->cents), abs($multiplier));

        return new self($negative ? -$magnitude : $magnitude);
    }

    /**
     * 按基点比例缩放金额（10000 = 100%，四舍五入 half-up）。
     *
     * 通过商余拆分避免大额计算时的中间乘积溢出，全程使用纯整数运算。
     */
    public function multiplyPercentage(int $basisPoints): self
    {
        if ($this->cents === 0 || $basisPoints === 0) {
            return self::zero();
        }

        if ($this->cents === PHP_INT_MIN || $basisPoints === PHP_INT_MIN) {
            throw new OverflowException('金额百分比计算触及最小整数边界');
        }

        $negative = ($this->cents < 0) !== ($basisPoints < 0);
        $absCents = abs($this->cents);
        $absBps = abs($basisPoints);

        $centsQuotient = intdiv($absCents, self::BASIS_POINTS_SCALE);
        $centsRemainder = $absCents % self::BASIS_POINTS_SCALE;
        $bpsQuotient = intdiv($absBps, self::BASIS_POINTS_SCALE);
        $bpsRemainder = $absBps % self::BASIS_POINTS_SCALE;

        $term1 = self::safeMultiplyPositive($centsQuotient, $absBps);
        $term2 = self::safeMultiplyPositive($centsRemainder, $bpsQuotient);

        // 余数均小于 10000，乘积上限 99,980,001，绝不会发生 64 位整数溢出
        $remainderProduct = $centsRemainder * $bpsRemainder;
        $term3 = intdiv($remainderProduct, self::BASIS_POINTS_SCALE);
        if (($remainderProduct % self::BASIS_POINTS_SCALE) >= self::BASIS_POINTS_HALF) {
            $term3++;
        }

        $magnitude = self::safeAddPositive(self::safeAddPositive($term1, $term2), $term3);

        return new self($negative ? -$magnitude : $magnitude);
    }

    /**
     * 取绝对值。
     */
    public function abs(): self
    {
        if ($this->cents === PHP_INT_MIN) {
            throw new OverflowException('最小整数金额无法取绝对值');
        }

        return $this->cents < 0 ? new self(-$this->cents) : $this;
    }

    /**
     * 取相反数。
     */
    public function negate(): self
    {
        if ($this->cents === PHP_INT_MIN) {
            throw new OverflowException('最小整数金额无法取相反数');
        }

        return new self(-$this->cents);
    }

    public function isZero(): bool
    {
        return $this->cents === 0;
    }

    public function isPositive(): bool
    {
        return $this->cents > 0;
    }

    public function isNegative(): bool
    {
        return $this->cents < 0;
    }

    public function greaterThan(self $other): bool
    {
        return $this->cents > $other->cents;
    }

    public function lessThan(self $other): bool
    {
        return $this->cents < $other->cents;
    }

    public function equals(self $other): bool
    {
        return $this->cents === $other->cents;
    }

    public function max(self $other): self
    {
        return $this->cents >= $other->cents ? $this : $other;
    }

    public function min(self $other): self
    {
        return $this->cents <= $other->cents ? $this : $other;
    }

    public function __toString(): string
    {
        return $this->toYuanString();
    }

    public function jsonSerialize(): string
    {
        return $this->toYuanString();
    }

    /**
     * 将十进制整数部分与分位安全组合为 64 位整数分，防止超大字符串静默截断或溢出。
     */
    private static function assembleCentsFromParts(
        string $integerDigits,
        int $extraYuan,
        int $remainingCents,
        bool $negative,
    ): int {
        $maxYuanDigits = (string) intdiv(PHP_INT_MAX, self::CENTS_PER_YUAN);
        $maxLen = strlen($maxYuanDigits);

        if (strlen($integerDigits) > $maxLen
            || (strlen($integerDigits) === $maxLen && strcmp($integerDigits, $maxYuanDigits) > 0)) {
            throw new OverflowException('金额超出 64 位整数分可表示范围');
        }

        $yuan = (int) $integerDigits;
        if ($extraYuan > 0) {
            if ($yuan > intdiv(PHP_INT_MAX, self::CENTS_PER_YUAN) - $extraYuan) {
                throw new OverflowException('金额舍入进位后超出 64 位整数分可表示范围');
            }
            $yuan += $extraYuan;
        }

        if ($negative) {
            $minYuan = intdiv(PHP_INT_MIN, self::CENTS_PER_YUAN);
            $negYuan = -$yuan;
            if ($negYuan < $minYuan) {
                throw new OverflowException('负金额超出 64 位整数分可表示范围');
            }

            $base = $negYuan * self::CENTS_PER_YUAN;
            if ($base < PHP_INT_MIN + $remainingCents) {
                throw new OverflowException('负金额超出 64 位整数分可表示范围');
            }

            return $base - $remainingCents;
        }

        $base = $yuan * self::CENTS_PER_YUAN;
        if ($base > PHP_INT_MAX - $remainingCents) {
            throw new OverflowException('金额超出 64 位整数分可表示范围');
        }

        return $base + $remainingCents;
    }

    private static function safeMultiplyPositive(int $a, int $b): int
    {
        if ($a === 0 || $b === 0) {
            return 0;
        }

        if ($a > intdiv(PHP_INT_MAX, $b)) {
            throw new OverflowException('金额百分比计算结果超出 64 位整数范围');
        }

        return $a * $b;
    }

    private static function safeAddPositive(int $a, int $b): int
    {
        if ($a > PHP_INT_MAX - $b) {
            throw new OverflowException('金额百分比计算累加超出 64 位整数范围');
        }

        return $a + $b;
    }
}

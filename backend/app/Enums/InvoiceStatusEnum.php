<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * 账单状态强类型枚举，与 App\Constants\InvoiceStatus 数值定义严格一致。
 *
 * 注意：数值 4 在历史常量定义中未分配，本枚举保持精确对齐。
 */
enum InvoiceStatusEnum: int
{
    case Unpaid = 0; // 未付
    case Paid = 1; // 已付
    case Cancelled = 2; // 已取消
    case Overdue = 3; // 逾期
    case Refunded = 5; // 已退款
    case PartiallyRefunded = 6; // 部分退款

    /**
     * 获取账单状态中文标签。
     */
    public function label(): string
    {
        return match ($this) {
            self::Unpaid => '未付',
            self::Paid => '已付',
            self::Cancelled => '已取消',
            self::Overdue => '逾期',
            self::Refunded => '已退款',
            self::PartiallyRefunded => '部分退款',
        };
    }

    /**
     * 判断账单是否处于已付状态。
     */
    public function isPaid(): bool
    {
        return $this === self::Paid;
    }

    /**
     * 判断账单是否已发生退款（包含全额退款与部分退款）。
     */
    public function isRefunded(): bool
    {
        return match ($this) {
            self::Refunded, self::PartiallyRefunded => true,
            self::Unpaid, self::Paid, self::Cancelled, self::Overdue => false,
        };
    }

    /**
     * 校验账单状态是否允许迁移到目标状态（同状态自迁移返回 false）。
     */
    public function canTransitionTo(self $target): bool
    {
        return match ($this) {
            self::Unpaid => in_array($target, [self::Paid, self::Overdue, self::Cancelled], true),
            self::Overdue => in_array($target, [self::Paid, self::Cancelled], true),
            self::Paid => in_array($target, [self::PartiallyRefunded, self::Refunded], true),
            self::PartiallyRefunded => $target === self::Refunded,
            self::Cancelled, self::Refunded => false,
        };
    }

    /**
     * 兼容旧代码中的整型、数字字符串及规范英文名入参；非法或未知值返回 null。
     */
    public static function tryFromLegacy(mixed $value): ?self
    {
        if ($value instanceof self) {
            return $value;
        }

        if (is_int($value)) {
            return self::tryFrom($value);
        }

        if (! is_string($value)) {
            return null;
        }

        $normalized = trim($value);
        if ($normalized === '') {
            return null;
        }

        if (ctype_digit($normalized)) {
            return self::tryFrom((int) $normalized);
        }

        return match (strtolower($normalized)) {
            'unpaid' => self::Unpaid,
            'paid' => self::Paid,
            'cancelled', 'canceled' => self::Cancelled,
            'overdue' => self::Overdue,
            'refunded' => self::Refunded,
            'partially_refunded', 'partially-refunded', 'partiallyrefunded' => self::PartiallyRefunded,
            default => null,
        };
    }
}

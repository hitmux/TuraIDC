<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * 订单状态强类型枚举，与 App\Constants\OrderStatus 数值定义严格一致。
 */
enum OrderStatusEnum: int
{
    case Pending = 0; // 待付款
    case Paid = 1; // 已付款
    case Processing = 2; // 开通中
    case Completed = 3; // 已完成
    case Cancelled = 4; // 已取消
    case Refunded = 5; // 已退款

    /**
     * 获取订单状态中文标签。
     */
    public function label(): string
    {
        return match ($this) {
            self::Pending => '待付款',
            self::Paid => '已付款',
            self::Processing => '开通中',
            self::Completed => '已完成',
            self::Cancelled => '已取消',
            self::Refunded => '已退款',
        };
    }

    /**
     * 判断订单是否已处于结束态（已完成、已取消或已退款）。
     *
     * 注：已完成属于正常履约终态，但仍允许在售后场景下迁移至已退款；
     * 已取消与已退款属于不可逆终态。
     */
    public function isFinal(): bool
    {
        return match ($this) {
            self::Completed, self::Cancelled, self::Refunded => true,
            self::Pending, self::Paid, self::Processing => false,
        };
    }

    /**
     * 校验订单状态是否允许迁移到目标状态（同状态自迁移返回 false）。
     */
    public function canTransitionTo(self $target): bool
    {
        return match ($this) {
            self::Pending => in_array($target, [self::Paid, self::Cancelled], true),
            self::Paid => in_array($target, [self::Processing, self::Completed, self::Refunded], true),
            self::Processing => in_array($target, [self::Completed, self::Refunded], true),
            self::Completed => $target === self::Refunded,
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
            'pending' => self::Pending,
            'paid' => self::Paid,
            'processing' => self::Processing,
            'completed' => self::Completed,
            'cancelled', 'canceled' => self::Cancelled,
            'refunded' => self::Refunded,
            default => null,
        };
    }
}

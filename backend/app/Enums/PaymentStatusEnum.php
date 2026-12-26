<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * 支付记录状态强类型枚举，与 App\Constants\PaymentStatus 数值定义严格一致。
 *
 * 支付记录只做状态流转、禁止物理删除。
 */
enum PaymentStatusEnum: int
{
    case Pending = 0; // 待支付
    case Success = 1; // 成功
    case Failed = 2; // 失败
    case Refunded = 3; // 已退款
    case Cancelled = 4; // 已取消

    /**
     * 获取支付状态中文标签。
     */
    public function label(): string
    {
        return match ($this) {
            self::Pending => '待支付',
            self::Success => '成功',
            self::Failed => '失败',
            self::Refunded => '已退款',
            self::Cancelled => '已取消',
        };
    }

    /**
     * 判断支付记录是否已处于不可再迁移的终态（失败、已退款、已取消）。
     *
     * 注：支付成功仍可能因售后退款迁移至已退款，因此不视为严格终态。
     */
    public function isTerminal(): bool
    {
        return match ($this) {
            self::Failed, self::Refunded, self::Cancelled => true,
            self::Pending, self::Success => false,
        };
    }

    /**
     * 校验支付状态是否允许迁移到目标状态（同状态自迁移返回 false）。
     */
    public function canTransitionTo(self $target): bool
    {
        return match ($this) {
            self::Pending => in_array($target, [self::Success, self::Failed, self::Cancelled], true),
            self::Success => $target === self::Refunded,
            self::Failed, self::Refunded, self::Cancelled => false,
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
            'success' => self::Success,
            'failed' => self::Failed,
            'refunded' => self::Refunded,
            'cancelled', 'canceled' => self::Cancelled,
            default => null,
        };
    }
}

<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * 服务实例状态强类型枚举，与 App\Constants\ServiceStatus 数值定义严格一致。
 */
enum ServiceStatusEnum: int
{
    case Pending = 0; // 开通中
    case Active = 1; // 已开通
    case Suspended = 2; // 已暂停
    case Expired = 3; // 已到期
    case Cancelled = 4; // 已取消

    /**
     * 获取服务状态中文标签。
     */
    public function label(): string
    {
        return match ($this) {
            self::Pending => '开通中',
            self::Active => '已开通',
            self::Suspended => '已暂停',
            self::Expired => '已到期',
            self::Cancelled => '已取消',
        };
    }

    /**
     * 判断当前状态是否允许访问控制台与 VNC。
     */
    public function isConsoleAccessible(): bool
    {
        return $this === self::Active;
    }

    /**
     * 校验服务状态是否允许迁移到目标状态（同状态自迁移返回 false）。
     */
    public function canTransitionTo(self $target): bool
    {
        return match ($this) {
            self::Pending => in_array($target, [self::Active, self::Cancelled], true),
            self::Active => in_array($target, [self::Suspended, self::Expired, self::Cancelled], true),
            self::Suspended => in_array($target, [self::Active, self::Expired, self::Cancelled], true),
            self::Expired => in_array($target, [self::Active, self::Suspended, self::Cancelled], true),
            self::Cancelled => false,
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
            'active' => self::Active,
            'suspended' => self::Suspended,
            'expired' => self::Expired,
            'cancelled', 'canceled' => self::Cancelled,
            default => null,
        };
    }
}

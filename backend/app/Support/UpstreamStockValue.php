<?php

declare(strict_types=1);

namespace App\Support;

final class UpstreamStockValue
{
    public static function parse(mixed $value): ?int
    {
        if (is_string($value) && preg_match('/\A(?:-1|[0-9]+)\z/', $value) === 1) {
            $value = (int) $value;
        }

        // 本地 products.stock 是有符号 INT。
        return is_int($value) && $value >= -1 && $value <= 2147483647 ? $value : null;
    }

    public static function fromProduct(array $product): ?int
    {
        if (array_key_exists('stock', $product)) {
            return self::parse($product['stock']);
        }

        return self::fromControlledProduct($product);
    }

    public static function fromControlledProduct(array $product): ?int
    {
        return match ($product['stock_control'] ?? null) {
            0, '0' => -1,
            1, '1' => self::finite($product['qty'] ?? null),
            default => null,
        };
    }

    public static function finite(mixed $value): ?int
    {
        $stock = self::parse($value);

        return $stock !== -1 ? $stock : null;
    }
}

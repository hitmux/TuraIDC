<?php

declare(strict_types=1);

namespace App\Support;

use App\Exceptions\BusinessException;

final class SubmittedSecret
{
    public static function rejectMask(mixed $value): void
    {
        if (is_array($value)) {
            foreach ($value as $item) {
                self::rejectMask($item);
            }

            return;
        }

        if (is_string($value) && preg_match('/^[*•●]{3,}$/uD', trim($value)) === 1) {
            throw new BusinessException('请填写实际密钥或留空保留现有密钥', 42200);
        }
    }
}

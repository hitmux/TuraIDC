<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Log\Logger;
use Monolog\LogRecord;

/** 覆盖通用异常与二次包装出口，避免处理过的上下文再带回原始异常对象。 */
final class ProtectLogSecrets
{
    public function __invoke(Logger $logger): void
    {
        $logger->pushProcessor(static fn (LogRecord $record): LogRecord => $record->with(
            message: SecretLogData::text($record->message),
            context: SecretLogData::sanitize($record->context),
            extra: SecretLogData::sanitize($record->extra),
        ));
    }
}

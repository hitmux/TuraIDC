<?php

declare(strict_types=1);

return [
    // 仅在明确确认下游不支持 v2 时临时开启；默认禁止自动降级。
    'allow_outbound_legacy_sync_fallback' => filter_var(
        env('ZJMF_ALLOW_OUTBOUND_LEGACY_SYNC_FALLBACK', false),
        FILTER_VALIDATE_BOOLEAN,
        FILTER_NULL_ON_FAILURE
    ) ?? false,
];

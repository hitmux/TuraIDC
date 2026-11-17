<?php

declare(strict_types=1);

return [
    // 兼容 3.7.6 legacy MD5 回调；默认关闭，迁移期间按环境显式开启并审计。
    'allow_inbound_legacy_sync_signatures' => filter_var(
        env('ZJMF_ALLOW_INBOUND_LEGACY_SYNC_SIGNATURES', false),
        FILTER_VALIDATE_BOOLEAN,
        FILTER_NULL_ON_FAILURE
    ) ?? false,

    // legacy 兼容开启时必须同时设置来源白名单；空白名单 fail-closed。
    'inbound_legacy_sync_allowed_ips' => env('ZJMF_INBOUND_LEGACY_SYNC_ALLOWED_IPS', ''),

    // 仅在明确确认下游不支持 v2 时临时开启；默认禁止自动降级。
    'allow_outbound_legacy_sync_fallback' => filter_var(
        env('ZJMF_ALLOW_OUTBOUND_LEGACY_SYNC_FALLBACK', false),
        FILTER_VALIDATE_BOOLEAN,
        FILTER_NULL_ON_FAILURE
    ) ?? false,
];

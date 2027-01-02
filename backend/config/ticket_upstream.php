<?php

declare(strict_types=1);

return [
    'callback_secret' => env('TICKET_UPSTREAM_CALLBACK_SECRET', ''),

    // 新版回调是否强制要求 timestamp + nonce 防重放字段。
    // 默认开启以防重放攻击；仅历史未升级客户端在显式配置 false 的迁移窗口内可临时关闭。
    'callback_require_freshness' => filter_var(
        env('TICKET_UPSTREAM_CALLBACK_REQUIRE_FRESHNESS', true),
        FILTER_VALIDATE_BOOLEAN,
        FILTER_NULL_ON_FAILURE
    ) ?? true,

    // 上游 /upload_image 是否启用。默认关闭，必须在管理端开启后才能配置工单传递规则。
    'upload_image_enabled' => filter_var(
        env('TICKET_UPSTREAM_UPLOAD_IMAGE_ENABLED', false),
        FILTER_VALIDATE_BOOLEAN,
        FILTER_NULL_ON_FAILURE
    ) ?? false,

    // 上游 /upload_image 是否强制凭证校验，默认必须开启。
    // 旧上游若暂时不能携带 id/token，只能额外显式打开兼容开关并配置来源白名单。
    'upload_token_required' => filter_var(
        env('TICKET_UPSTREAM_UPLOAD_TOKEN_REQUIRED', true),
        FILTER_VALIDATE_BOOLEAN,
        FILTER_NULL_ON_FAILURE
    ) ?? true,

    // 迁移窗口兼容开关：无 token 请求还必须来自 upload_allowed_ips，默认关闭。
    'upload_legacy_anonymous_enabled' => filter_var(
        env('TICKET_UPSTREAM_UPLOAD_LEGACY_ANONYMOUS_ENABLED', false),
        FILTER_VALIDATE_BOOLEAN,
        FILTER_NULL_ON_FAILURE
    ) ?? false,

    // 上游附件上传的防滥用配置（可在管理端「工单传递设置」页调整，存于 settings 表 ticket_upstream 组）：
    // - upload_allowed_ips：白名单 IP/CIDR（逗号或换行分隔），白名单内不限速
    // - upload_rate_limit：非白名单来源每分钟上传次数上限，0 表示不限速
    // - upload_block_non_whitelisted：true 时直接拒绝白名单外的所有上传（忽略 rate_limit）
    'upload_allowed_ips' => env('TICKET_UPSTREAM_UPLOAD_ALLOWED_IPS', ''),
    'upload_rate_limit' => (int) env('TICKET_UPSTREAM_UPLOAD_RATE_LIMIT', 30),
    'upload_block_non_whitelisted' => filter_var(
        env('TICKET_UPSTREAM_UPLOAD_BLOCK_NON_WHITELISTED', true),
        FILTER_VALIDATE_BOOLEAN,
        FILTER_NULL_ON_FAILURE
    ) ?? true,

    // 上传文件「已保存但未被工单回复引用」的自动删除保留期（分钟）。
    // 上传成功返回 savename 后，若超过该时长仍未被回调持久化引用，文件会被每分钟清理任务删除。
    'upload_unused_retention_minutes' => (int) env('TICKET_UPSTREAM_UPLOAD_UNUSED_RETENTION_MINUTES', 5),
];

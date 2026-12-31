<?php

$rawExternalWorker = env('TURAIDC_EXTERNAL_QUEUE_WORKER');
$externalWorker = ($rawExternalWorker === null || (is_string($rawExternalWorker) && trim($rawExternalWorker) === ''))
    ? strtolower((string) env('QUEUE_CONNECTION', 'redis')) === 'redis'
    : (is_bool($rawExternalWorker)
        ? $rawExternalWorker
        : filter_var($rawExternalWorker, FILTER_VALIDATE_BOOLEAN));

return [
    // 推荐默认采用 Redis 队列 + 常驻 systemd Worker（deploy/systemd/turaidc-queue-worker@.service）。
    // 旧的 database 队列 + 每分钟 cron `queue:drain` 模式已标记废弃归档，仅按显式 env 保留兼容。
    'default' => env('QUEUE_CONNECTION', 'redis'),

    // provision 单独成组：上游开通任务的 timeout 可达 1200s，而 queue:work 对逗号
    // 队列列表是严格优先级消费，把它和通知/优惠券/推荐奖励串在同一个 worker 里，
    // 一个卡在上游 API 的开通任务会让其余业务全部排在后面（队头阻塞）。
    'turaidc_provision_queues' => env('TURAIDC_PROVISION_QUEUES', 'provision'),
    'turaidc_business_queues' => env('TURAIDC_BUSINESS_QUEUES', 'referral,notification,coupon,default'),
    'turaidc_schedule_queue' => env('TURAIDC_SCHEDULE_QUEUE', 'automation'),
    'turaidc_schedule_fast_queue' => env('TURAIDC_SCHEDULE_FAST_QUEUE', 'automation-fast'),
    'turaidc_schedule_heavy_queue' => env('TURAIDC_SCHEDULE_HEAVY_QUEUE', 'automation-heavy'),
    // 按队列驱动自动推导默认值：推荐 Redis 队列默认启用外部常驻 Worker，
    // 存量显式配置 QUEUE_CONNECTION=database 或测试环境 sync 且未显式声明该变量（或为空串）时回退自动推导，避免升级后 queue:drain 静默停摆。
    'external_worker' => $externalWorker,
    'turaidc_worker_timeout' => 1200,
    'turaidc_worker_max_timeout' => 3600,
    'turaidc_worker_tries' => 3,
    'turaidc_worker_drain_lock_ttl' => 3960,
    // 按持有者记录的观测心跳，失联时由互斥锁自身的 TTL 兜底。
    'turaidc_worker_drain_heartbeat_ttl' => 90,

    'connections' => [
        'sync' => [
            'driver' => 'sync',
        ],

        'database' => [
            'driver' => 'database',
            'connection' => env('DB_QUEUE_CONNECTION'),
            'table' => env('DB_QUEUE_TABLE', 'jobs'),
            'queue' => env('DB_QUEUE', 'default'),
            'retry_after' => max(3900, (int) env('DB_QUEUE_RETRY_AFTER', 3900)),
            'after_commit' => true,
        ],

        'redis' => [
            'driver' => 'redis',
            'connection' => env('REDIS_QUEUE_CONNECTION', 'default'),
            'queue' => env('REDIS_QUEUE', 'default'),
            'retry_after' => max(3900, (int) env('REDIS_QUEUE_RETRY_AFTER', 3900)),
            'block_for' => env('REDIS_QUEUE_BLOCK_FOR'),
            'after_commit' => true,
        ],
    ],

    'batching' => [
        'database' => env('DB_CONNECTION', 'mysql'),
        'table' => env('DB_QUEUE_BATCHES_TABLE', 'job_batches'),
    ],

    'failed' => [
        'driver' => env('QUEUE_FAILED_DRIVER', 'database-uuids'),
        'database' => env('DB_CONNECTION', 'mysql'),
        'table' => env('DB_QUEUE_FAILED_TABLE', 'failed_jobs'),
    ],
];

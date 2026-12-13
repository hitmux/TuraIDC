<?php

return [
    'readiness_limiter_path' => env('HEALTH_READINESS_LIMITER_PATH')
        ?: sys_get_temp_dir().DIRECTORY_SEPARATOR.'turaidc-ready-'.substr(hash('sha256', base_path()), 0, 16),
    'scheduler_max_age_seconds' => (int) env('HEALTH_SCHEDULER_MAX_AGE_SECONDS', 180),
    'scheduler_task_failure_window_seconds' => (int) env('HEALTH_SCHEDULER_TASK_FAILURE_WINDOW_SECONDS', 900),
    'external_liveness_loop' => (bool) env('TURAIDC_EXTERNAL_LIVENESS_LOOP', false),
    'queue_max_pending_jobs' => (int) env('HEALTH_QUEUE_MAX_PENDING_JOBS', 10000),
];

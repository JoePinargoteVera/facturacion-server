<?php

declare(strict_types=1);

return [
    'slow_query_ms' => (int) env('SLOW_QUERY_MS', 750),
    'queue_pending_alert_threshold' => (int) env('QUEUE_PENDING_ALERT_THRESHOLD', 100),
    'queue_oldest_job_alert_seconds' => (int) env('QUEUE_OLDEST_JOB_ALERT_SECONDS', 300),
];

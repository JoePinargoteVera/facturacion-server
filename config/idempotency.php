<?php

return [
    'header' => env('IDEMPOTENCY_HEADER', 'Idempotency-Key'),
    'ttl_hours' => (int) env('IDEMPOTENCY_TTL_HOURS', 24),
    'minimum_key_length' => 8,
    'maximum_key_length' => 128,
];

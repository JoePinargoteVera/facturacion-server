<?php

return [
    'enabled' => env('APP_ENV') === 'desktop',
    'backup_path' => env('DESKTOP_BACKUP_PATH', storage_path('backups')),
    'backup_key' => env('DESKTOP_BACKUP_KEY'),
    'secrets_path' => env('DESKTOP_SECRETS_PATH'),
    'local_files_path' => env('DESKTOP_LOCAL_FILES_PATH', storage_path('app')),
    'backup_retention' => (int) env('DESKTOP_BACKUP_RETENTION', 14),
    'backup_interval_hours' => (int) env('DESKTOP_BACKUP_INTERVAL_HOURS', 24),
];

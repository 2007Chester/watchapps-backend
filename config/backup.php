<?php

return [
    'directory' => env('WATCHAPPS_BACKUP_DIR', '/var/backups/watchapps/db'),
    'retention_days' => (int) env('WATCHAPPS_BACKUP_RETENTION_DAYS', 14),
];

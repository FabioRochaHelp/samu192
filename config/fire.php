<?php

declare(strict_types=1);

return [
    'dashboard_map_days' => (int) env('FIRE_DASHBOARD_MAP_DAYS', 60),
    'dashboard_map_limit' => (int) env('FIRE_DASHBOARD_MAP_LIMIT', 500),
    'import_batch_incremental' => (int) env('FIRE_IMPORT_BATCH_INCREMENTAL', 100),
    'import_batch_bulk' => (int) env('FIRE_IMPORT_BATCH_BULK', 1000),
];

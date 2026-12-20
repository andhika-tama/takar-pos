<?php

return [
    // Folder holding pg_dump and pg_restore (PostgreSQL 18 client). Empty: found on PATH, as in the Docker image.
    'pg_bin_dir' => env('PG_BIN_DIR', ''),

    // DEMO-1, DEMO-2: a demo install seeds the synthetic shop (DemoSeeder) and labels every screen as sample data.
    'demo' => (bool) env('TAKAR_DEMO', false),
    'demo_password' => env('DEMO_PASSWORD') ?: 'takar-demo', // for the demo accounts owner and kasir; never printed
    'demo_sales' => (int) (env('DEMO_SALES') ?: 50000),
];

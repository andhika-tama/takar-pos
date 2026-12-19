<?php

return [
    // Folder holding pg_dump and pg_restore (PostgreSQL 18 client). Empty: found on PATH, as in the Docker image.
    'pg_bin_dir' => env('PG_BIN_DIR', ''),
];

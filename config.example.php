<?php
/**
 * Optional configuration overrides.
 *
 * Copy this file to config.php (same folder) and edit what you need.
 * Environment variables work too and are handy for containers:
 *   PAGESNAP_DATA           data folder (database + uploaded files)
 *   PAGESNAP_MAX_UPLOAD_MB  upload size limit in MB (default 100)
 *   PAGESNAP_DEBUG          1 to show error details (never on a shared server)
 */

return [
    // Where the SQLite database, uploaded files and the error log live.
    // The default, server_app/data, is blocked by .htaccess / nginx.conf.example
    // and verified by Settings → Security check. For extra safety point this at
    // a folder outside the web root, e.g. dirname(__DIR__) . '/pagesnap-data'.
    'data_dir' => __DIR__ . '/data',

    // Largest single upload accepted from the browser or a phone, in MB.
    // PHP's upload_max_filesize and post_max_size must be at least as large.
    'max_upload_mb' => 100,

    // Show PHP error details in responses (local debugging only).
    'debug' => false,
];

<?php
declare(strict_types=1);

/**
 * Page Snap Server — front controller.
 *
 * This file sits in the app root, which is meant to be the document root (or a
 * sub folder of it, e.g. cPanel's public_html/pagesnap). It routes:
 *
 *   /api/admin/*   JSON API for the React admin app (app/admin_api.php)
 *   /api/*         phone app API — Page Snap PC Sync v1 (app/api.php)
 *   /s/<token>     public expiring share pages, streamed files, and the SPA
 *                  shell for every other GET route (app/web.php)
 *
 * app/, data/ and tests/ are blocked by .htaccess (Apache), nginx.conf.example
 * (nginx) and router.php (PHP built-in server); index.php never routes to them.
 */

require __DIR__ . '/app/bootstrap.php';

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
$path = parse_url($uri, PHP_URL_PATH);
if (!is_string($path) || $path === '') {
    $path = '/';
}
$path = preg_replace('#/{2,}#', '/', $path) ?? $path;
if ($path !== '/') {
    $path = rtrim($path, '/');
}

// When the app is served from a sub folder (e.g. WAMP: /pc_app), routes are
// matched without the mount prefix. Calls that reach the front controller
// directly at the host root (the /api/v1/* rewrite used for phone linking)
// keep their full path.
$base = base_path();
if ($base !== '' && ($path === $base || str_starts_with($path, $base . '/'))) {
    $path = substr($path, strlen($base));
    if ($path === '' || $path === false) {
        $path = '/';
    }
}

if (str_starts_with($path, '/api/admin/')) {
    require APP_ROOT . '/app/web.php';
    require APP_ROOT . '/app/admin_api.php';
    admin_api_dispatch($method, $path);
    exit;
}

if (str_starts_with($path, '/api/')) {
    require APP_ROOT . '/app/api.php';
    api_dispatch($method, $path);
    exit;
}

require APP_ROOT . '/app/web.php';
web_dispatch($method, $path);

<?php
declare(strict_types=1);

/**
 * Router for PHP's built-in web server:
 *
 *   php -S 0.0.0.0:8080 router.php
 *
 * router.php is required: without it the built-in server would hand out every
 * file in this folder, including data/database.sqlite. With it, only real
 * files under assets/ are served statically; every other request goes to the
 * front controller.
 */

require __DIR__ . '/app/builtin_router.php';

$path = parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
$path = is_string($path) && $path !== '' ? $path : '/';

if (builtin_static_file(__DIR__, $path) !== null) {
    return false;
}

require __DIR__ . '/index.php';

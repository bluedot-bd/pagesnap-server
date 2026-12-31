<?php
declare(strict_types=1);

/**
 * Static file policy of PHP's built-in web server, shared by router.php and
 * the security check (which verifies it in-process, because a single-process
 * built-in server cannot send an HTTP request to itself).
 *
 * Only real files below assets/ are ever served directly. Everything else —
 * app/, data/, tests/, config.php, README.md — is handled by index.php, which
 * routes only to the app and answers 404 for anything else.
 */

/** Extensions the built-in server may hand out from assets/. */
const BUILTIN_ASSET_EXTENSIONS = ['css', 'js', 'svg', 'png', 'jpg', 'jpeg', 'gif', 'webp', 'ico', 'woff', 'woff2', 'txt', 'map'];

/**
 * Absolute path of the static file the built-in server should serve, or null
 * when the request must go to the front controller instead.
 */
function builtin_static_file(string $docRoot, string $requestPath): ?string
{
    $path = rawurldecode($requestPath);
    if ($path === '' || $path[0] !== '/' || str_contains($path, "\0") || str_contains($path, '\\')) {
        return null;
    }
    if (!str_starts_with($path, '/assets/')) {
        return null;
    }

    $root = realpath($docRoot);
    $assets = realpath($docRoot . DIRECTORY_SEPARATOR . 'assets');
    if ($root === false || $assets === false || !str_starts_with($assets, $root . DIRECTORY_SEPARATOR)) {
        return null;
    }

    $file = realpath($docRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, ltrim($path, '/')));
    if ($file === false
        || !is_file($file)
        || !str_starts_with($file, $assets . DIRECTORY_SEPARATOR)
        || str_contains(substr($file, strlen($assets)), DIRECTORY_SEPARATOR . '.')) {
        return null;
    }

    return in_array(strtolower((string) pathinfo($file, PATHINFO_EXTENSION)), BUILTIN_ASSET_EXTENSIONS, true) ? $file : null;
}

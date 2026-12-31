<?php
declare(strict_types=1);

/**
 * Page Snap Server — bootstrap.
 *
 * Plain PHP + SQLite, no Composer, no framework. Every request enters through
 * index.php (in the app root) which loads this file first.
 */

const APP_VERSION = '1.0.0';
define('APP_ROOT', dirname(__DIR__));

date_default_timezone_set('UTC');
error_reporting(E_ALL);

/**
 * Configuration: defaults, then optional server_app/config.php overrides.
 */
function config(?string $key = null, $default = null)
{
    static $config = null;
    if ($config === null) {
        $config = [
            'data_dir' => getenv('PAGESNAP_DATA') ?: APP_ROOT . DIRECTORY_SEPARATOR . 'data',
            'max_upload_mb' => (int) (getenv('PAGESNAP_MAX_UPLOAD_MB') ?: 100),
            'debug' => getenv('PAGESNAP_DEBUG') === '1',
        ];
        $file = APP_ROOT . DIRECTORY_SEPARATOR . 'config.php';
        if (is_file($file)) {
            $override = require $file;
            if (is_array($override)) {
                $config = array_merge($config, $override);
            }
        }
    }
    return $key === null ? $config : ($config[$key] ?? $default);
}

require __DIR__ . '/helpers.php';
require __DIR__ . '/icons.php';
require __DIR__ . '/db.php';
require __DIR__ . '/library.php';
require __DIR__ . '/shares.php';
require __DIR__ . '/phones.php';
require __DIR__ . '/auth.php';
require __DIR__ . '/security.php';

// Make sure the private data folder exists and is writable.
$dataDir = (string) config('data_dir');
foreach ([$dataDir, $dataDir . DIRECTORY_SEPARATOR . 'files'] as $dir) {
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
}
if (!is_dir($dataDir) || !is_writable($dataDir)) {
    if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: text/plain; charset=utf-8');
    }
    echo "Page Snap Server: the data folder is missing or not writable:\n" . $dataDir . "\n";
    exit;
}

ini_set('display_errors', config('debug') ? '1' : '0');
ini_set('log_errors', '1');
ini_set('error_log', $dataDir . DIRECTORY_SEPARATOR . 'error.log');

set_exception_handler(static function (Throwable $e): void {
    error_log('[pagesnap] ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
    if (!headers_sent()) {
        http_response_code(500);
    }
    $uri = (string) ($_SERVER['REQUEST_URI'] ?? '');
    $isApi = str_starts_with((string) parse_url($uri, PHP_URL_PATH), '/api/');
    if ($isApi) {
        if (!headers_sent()) {
            header('Content-Type: application/json; charset=utf-8');
        }
        echo json_encode([
            'ok' => false,
            'error' => config('debug') ? $e->getMessage() : 'Internal server error.',
        ]);
        return;
    }
    if (!headers_sent()) {
        header('Content-Type: text/html; charset=utf-8');
    }
    $detail = config('debug')
        ? e($e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')')
        : 'The server hit an unexpected error. Check the error log in the data folder.';
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<title>Server error · Page Snap Server</title><link rel="stylesheet" href="' . e(asset('app.css')) . '"></head>'
        . '<body class="guest"><main class="guest-main"><section class="card guest-card guest-card-center">'
        . '<div class="empty-icon">' . icon('alert-triangle') . '</div>'
        . '<h1 class="guest-title">Something went wrong</h1>'
        . '<p class="muted guest-desc">' . $detail . '</p>'
        . '<a class="btn btn-outline" href="' . e(url('/files')) . '">Back to files</a>'
        . '</section></main></body></html>';
});

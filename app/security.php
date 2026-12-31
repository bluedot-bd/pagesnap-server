<?php
declare(strict_types=1);

require_once __DIR__ . '/builtin_router.php';

/**
 * Active security check.
 *
 * Apache and LiteSpeed obey .htaccess, nginx ignores it, and PHP's built-in
 * server hands out everything unless router.php is used. Rules on paper prove
 * nothing, so the server asks its own web address for the things that must
 * never be public and reports what the web server actually answered.
 *
 * A single-process built-in server cannot send a request to itself, so there
 * the same question is answered in-process from the router policy in
 * app/builtin_router.php.
 */

/** Seconds a stored result is reused before the next admin page re-checks. */
const SECURITY_CHECK_TTL = 120;

/**
 * Web path of a folder when it lives inside the app folder, e.g. '/data';
 * null when it is stored somewhere else (outside the web-accessible tree).
 */
function security_web_path(string $absolute): ?string
{
    $app = realpath(APP_ROOT);
    $real = realpath($absolute);
    if ($app === false || $real === false) {
        return null;
    }
    $app = rtrim(str_replace('\\', '/', $app), '/');
    $real = str_replace('\\', '/', $real);
    if (!str_starts_with($real, $app . '/')) {
        return null;
    }
    return substr($real, strlen($app));
}

/**
 * What the check asks for. `note` marks a path that is already safe by
 * location; `optional` probes only run when the file exists.
 *
 * @return array<int, array{id:string, label:string, path:string, kind:string, sentinel?:string, note?:string, optional?:bool}>
 */
function security_probes(): array
{
    $dataWeb = security_web_path((string) config('data_dir'));
    $outside = 'The data folder is stored outside the app folder, so the web server cannot reach it.';

    // Prefer a real upload over the folder itself: a server can refuse folder
    // listings (403) while still handing out the files inside.
    $uploadPath = ($dataWeb ?? '/data') . '/files/';
    $uploadKind = 'listing';
    if ($dataWeb !== null) {
        try {
            $stored = db()->query('SELECT stored_name FROM files ORDER BY id LIMIT 1')->fetchColumn();
            if (is_string($stored) && $stored !== '') {
                $uploadPath .= rawurlencode($stored);
                $uploadKind = 'binary';
            }
        } catch (Throwable $e) {
            // No database yet — fall back to the folder probe.
        }
    }

    $probes = [
        [
            'id' => 'database',
            'label' => 'SQLite database',
            'path' => ($dataWeb ?? '/data') . '/database.sqlite',
            'kind' => 'sqlite',
        ],
        [
            'id' => 'uploads',
            'label' => 'Uploaded files',
            'path' => $uploadPath,
            'kind' => $uploadKind,
        ],
        ['id' => 'app', 'label' => 'Application code', 'path' => '/app/helpers.php', 'kind' => 'php'],
        [
            'id' => 'tests',
            'label' => 'Test suite',
            'path' => '/tests/smoke_test.php',
            'kind' => 'php',
            'sentinel' => 'Page Snap smoke test runs from the command line only',
        ],
        ['id' => 'config', 'label' => 'Local configuration', 'path' => '/config.php', 'kind' => 'php', 'optional' => true],
    ];

    if ($dataWeb === null) {
        foreach ($probes as &$probe) {
            if ($probe['id'] === 'database' || $probe['id'] === 'uploads') {
                $probe['note'] = $outside;
            }
        }
        unset($probe);
    }

    return $probes;
}

/**
 * Decide what an HTTP answer means for a probe.
 *
 * @param array{kind:string, path:string, sentinel?:string} $probe
 * @return array{state:string, detail:string} state: protected | exposed | unknown
 */
function security_judge(array $probe, int $status, string $body): array
{
    $sentinel = (string) ($probe['sentinel'] ?? '');
    if ($sentinel !== '' && str_contains($body, $sentinel)) {
        // The blocked folder is reachable far enough for its script to answer.
        return ['state' => 'exposed', 'detail' => 'The script answered the web request (HTTP ' . $status . ').'];
    }

    $refused = in_array($status, [401, 403, 404, 410], true);
    $served = in_array($status, [200, 206], true);

    if ($probe['kind'] === 'sqlite') {
        if ($served && str_starts_with($body, 'SQLite format 3')) {
            return ['state' => 'exposed', 'detail' => 'The database file was downloaded (HTTP ' . $status . ').'];
        }
        if ($refused) {
            return ['state' => 'protected', 'detail' => 'Blocked (HTTP ' . $status . ').'];
        }
        if ($served) {
            return ['state' => 'unknown', 'detail' => 'HTTP ' . $status . ' came back, but it was not the database. Open ' . $probe['path'] . ' yourself to check.'];
        }
        return ['state' => 'unknown', 'detail' => 'Unexpected answer (HTTP ' . $status . ').'];
    }

    if ($probe['kind'] === 'listing' || $probe['kind'] === 'binary') {
        if ($served) {
            return ['state' => 'exposed', 'detail' => ($probe['kind'] === 'binary' ? 'An uploaded file was downloaded' : 'The folder was served') . ' over HTTP (HTTP ' . $status . ').'];
        }
        if ($refused) {
            return ['state' => 'protected', 'detail' => 'Blocked (HTTP ' . $status . ').'];
        }
        return ['state' => 'unknown', 'detail' => 'Unexpected answer (HTTP ' . $status . ').'];
    }

    // PHP source: if it is reachable at all, PHP has either run it (empty 200)
    // or the web server handed out the source.
    if ($served) {
        return ['state' => 'exposed', 'detail' => 'The web server answered the request (HTTP ' . $status . ') instead of refusing it.'];
    }
    if ($refused) {
        return ['state' => 'protected', 'detail' => 'Blocked (HTTP ' . $status . ').'];
    }
    return ['state' => 'unknown', 'detail' => 'Unexpected answer (HTTP ' . $status . ').'];
}

/**
 * GET a URL on this same server, reading at most the first 4 KB — enough to
 * recognise a leaked database or PHP source without downloading uploads.
 *
 * @return array{status:int, body:string, error:string} status 0 = no HTTP answer
 */
function security_http_get(string $url): array
{
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        if ($ch !== false) {
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_CONNECTTIMEOUT => 3,
                CURLOPT_TIMEOUT => 5,
                CURLOPT_RANGE => '0-4095',
                // This only talks to ourselves; a self-signed LAN certificate
                // says nothing about whether a path is served.
                CURLOPT_SSL_VERIFYPEER => false,
                CURLOPT_SSL_VERIFYHOST => 0,
                CURLOPT_USERAGENT => 'PageSnapServer security check',
                CURLOPT_HTTPHEADER => ['Cache-Control: no-cache'],
            ]);
            $body = curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $error = $body === false ? (string) curl_error($ch) : '';
            if ($status > 0) {
                return ['status' => $status, 'body' => is_string($body) ? substr($body, 0, 4096) : '', 'error' => ''];
            }
            return ['status' => 0, 'body' => '', 'error' => $error !== '' ? $error : 'No response'];
        }
    }

    if (!filter_var((string) ini_get('allow_url_fopen'), FILTER_VALIDATE_BOOLEAN)) {
        return ['status' => 0, 'body' => '', 'error' => 'cURL is missing and allow_url_fopen is off'];
    }
    $context = stream_context_create([
        'http' => [
            'method' => 'GET',
            'header' => "Cache-Control: no-cache\r\nUser-Agent: PageSnapServer security check\r\n",
            'ignore_errors' => true,
            'follow_location' => 0,
            'timeout' => 5,
        ],
        'ssl' => ['verify_peer' => false, 'verify_peer_name' => false],
    ]);
    $fp = @fopen($url, 'rb', false, $context);
    if ($fp === false) {
        $last = error_get_last();
        return ['status' => 0, 'body' => '', 'error' => (string) ($last['message'] ?? 'Connection failed')];
    }
    $status = 0;
    foreach ($http_response_header ?? [] as $line) {
        if (preg_match('#^HTTP/\S+\s+(\d+)#', $line, $m)) {
            $status = (int) $m[1];
        }
    }
    $body = (string) fread($fp, 4096);
    fclose($fp);
    return ['status' => $status, 'body' => $body, 'error' => $status > 0 ? '' : 'No HTTP status line'];
}

/**
 * Run every probe and return a storable result:
 *   ['at' => unix time, 'ok' => bool, 'results' => [['id','label','path','state','detail'], …]]
 * `ok` is true when nothing was found exposed (unverified probes do not flip it).
 *
 * @return array{at:int, ok:bool, results:array<int, array{id:string, label:string, path:string, state:string, detail:string}>}
 */
function security_run(): array
{
    $results = [];
    $ok = true;
    $builtin = PHP_SAPI === 'cli-server';
    $base = request_origin() . base_path();

    foreach (security_probes() as $probe) {
        $row = ['id' => $probe['id'], 'label' => $probe['label'], 'path' => $probe['path']];

        if (!empty($probe['note'])) {
            $results[] = $row + ['state' => 'protected', 'detail' => $probe['note']];
            continue;
        }
        if (!empty($probe['optional']) && !is_file(APP_ROOT . str_replace('/', DIRECTORY_SEPARATOR, $probe['path']))) {
            continue;
        }

        if ($builtin) {
            $served = builtin_static_file(APP_ROOT, $probe['path']);
            $results[] = $row + ($served === null
                ? ['state' => 'protected', 'detail' => 'Not served: router.php only hands out files under assets/.']
                : ['state' => 'exposed', 'detail' => 'The built-in server router would serve ' . $served . '.']);
            $ok = $ok && $served === null;
            continue;
        }

        $response = security_http_get($base . $probe['path']);
        if ($response['status'] === 0) {
            $results[] = $row + ['state' => 'unknown', 'detail' => 'The server could not reach ' . $base . ' from PHP (' . $response['error'] . '). Open ' . $probe['path'] . ' in a browser to check it yourself.'];
            continue;
        }
        $judged = security_judge($probe, $response['status'], $response['body']);
        $ok = $ok && $judged['state'] !== 'exposed';
        $results[] = $row + $judged;
    }

    return ['at' => time(), 'ok' => $ok, 'results' => $results];
}

/**
 * Latest result, running the probes again when the stored one is stale or
 * when $force is set.
 *
 * @return array{at:int, ok:bool, results:array<int, array{id:string, label:string, path:string, state:string, detail:string}>}
 */
function security_check(bool $force = false): array
{
    if (!$force) {
        $stored = json_decode((string) setting('security_check', ''), true);
        if (is_array($stored)
            && isset($stored['at'], $stored['ok'], $stored['results'])
            && is_array($stored['results'])
            && time() - (int) $stored['at'] < SECURITY_CHECK_TTL) {
            return $stored;
        }
    }
    $result = security_run();
    set_setting('security_check', (string) json_encode($result));
    return $result;
}

/** Exposed paths from the last stored check; empty when clean or never run. */
function security_failures(): array
{
    $stored = json_decode((string) setting('security_check', ''), true);
    if (!is_array($stored) || empty($stored['results']) || !is_array($stored['results']) || !empty($stored['ok'])) {
        return [];
    }
    return array_values(array_filter($stored['results'], static fn($r): bool => is_array($r) && ($r['state'] ?? '') === 'exposed'));
}

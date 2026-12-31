<?php
declare(strict_types=1);

/**
 * End-to-end smoke test for Page Snap Server.
 *
 *   php tests/smoke_test.php
 *
 * Starts PHP's built-in server on a free local port with a temporary data
 * folder and drives the real HTTP surface: the React SPA shell, the JSON admin
 * API (setup with email, login, brute-force lockout, files, folders, uploads,
 * shares, phones + QR pairing data, phone API, codes, settings, security
 * check, account changes), the server-rendered public share pages and the
 * private folders. Exit code 0 means every check passed.
 */

if (PHP_SAPI !== 'cli') {
    // The security check probes this file through the web server: it must
    // answer (so exposure is detected) without ever running the tests.
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    echo "Page Snap smoke test runs from the command line only.\n";
    exit(1);
}

$root = dirname(__DIR__);
$php = PHP_BINARY;
$tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'pagesnap-smoke-' . bin2hex(random_bytes(4));
$dataDir = $tmp . DIRECTORY_SEPARATOR . 'data';
if (!mkdir($dataDir, 0775, true) && !is_dir($dataDir)) {
    fwrite(STDERR, "Could not create temp folder $dataDir\n");
    exit(2);
}

function rrmdir(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    foreach (array_diff(scandir($dir) ?: [], ['.', '..']) as $item) {
        $path = $dir . DIRECTORY_SEPARATOR . $item;
        is_dir($path) ? rrmdir($path) : @unlink($path);
    }
    @rmdir($dir);
}

$GLOBALS['cleanup'] = ['dir' => $tmp, 'proc' => null];
register_shutdown_function(static function (): void {
    $c = $GLOBALS['cleanup'];
    if (is_resource($c['proc'])) {
        @proc_terminate($c['proc']);
        @proc_close($c['proc']);
    }
    rrmdir($c['dir']);
});

function free_port(): int
{
    $sock = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    if (!$sock) {
        return 18080 + random_int(0, 500);
    }
    $name = (string) stream_socket_get_name($sock, false);
    fclose($sock);
    return (int) substr($name, strrpos($name, ':') + 1);
}

$port = free_port();
$base = 'http://127.0.0.1:' . $port;

$env = getenv();
$env['PAGESNAP_DATA'] = $dataDir;
$env['PAGESNAP_DEBUG'] = '0';
$log = $tmp . DIRECTORY_SEPARATOR . 'server.log';
$proc = proc_open(
    [$php, '-S', '127.0.0.1:' . $port, 'router.php'],
    [0 => ['pipe', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']],
    $pipes,
    $root,
    $env
);
if (!is_resource($proc)) {
    fwrite(STDERR, "Could not start the PHP built-in server.\n");
    exit(2);
}
$GLOBALS['cleanup']['proc'] = $proc;

$ready = false;
for ($i = 0; $i < 80; $i++) {
    $fp = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
    if ($fp) {
        fclose($fp);
        $ready = true;
        break;
    }
    usleep(100000);
}
if (!$ready) {
    fwrite(STDERR, "Server did not start on port $port. Log:\n" . @file_get_contents($log) . "\n");
    exit(2);
}

// ---------------------------------------------------------------------------
// Tiny HTTP client (cookies + manual redirects so status codes can be asserted)
// ---------------------------------------------------------------------------

final class Http
{
    /** @var array<string,string> */
    public array $cookies = [];
    public string $csrf = '';

    public function __construct(private string $base)
    {
    }

    /** @return array{status:int, headers:array<string,string>, body:string, json:mixed} */
    public function req(string $method, string $path, ?string $body = null, array $headers = []): array
    {
        $url = str_starts_with($path, 'http') ? $path : $this->base . $path;
        if ($body !== null && $body !== '') {
            $hasLength = false;
            foreach ($headers as $header) {
                if (stripos($header, 'Content-Length:') === 0) {
                    $hasLength = true;
                }
            }
            if (!$hasLength) {
                // PHP's HTTP wrapper needs an explicit length, otherwise
                // multipart bodies are not parsed by the server.
                $headers[] = 'Content-Length: ' . strlen($body);
            }
        }
        if ($this->cookies !== []) {
            $pairs = [];
            foreach ($this->cookies as $k => $v) {
                $pairs[] = $k . '=' . $v;
            }
            $headers[] = 'Cookie: ' . implode('; ', $pairs);
        }
        $context = stream_context_create([
            'http' => [
                'method' => $method,
                'header' => implode("\r\n", $headers),
                'content' => $body ?? '',
                'ignore_errors' => true,
                'follow_location' => 0,
                'max_redirects' => 0,
                'timeout' => 20,
                'protocol_version' => 1.1,
                'user_agent' => 'PageSnapSmokeTest/2.0',
            ],
        ]);
        $http_response_header = null;
        $respBody = @file_get_contents($url, false, $context);
        $raw = is_array($http_response_header) ? $http_response_header : [];

        $status = 0;
        $respHeaders = [];
        foreach ($raw as $line) {
            if (preg_match('#^HTTP/\S+\s+(\d+)#', $line, $m)) {
                $status = (int) $m[1];
                $respHeaders = [];
                continue;
            }
            $pos = strpos($line, ':');
            if ($pos === false) {
                continue;
            }
            $name = strtolower(trim(substr($line, 0, $pos)));
            $value = trim(substr($line, $pos + 1));
            if ($name === 'set-cookie') {
                [$pair] = explode(';', $value, 2);
                [$cookieName, $cookieValue] = array_pad(explode('=', $pair, 2), 2, '');
                if ($cookieValue === '') {
                    unset($this->cookies[$cookieName]);
                } else {
                    $this->cookies[$cookieName] = $cookieValue;
                }
            }
            $respHeaders[$name] = $value;
        }
        $decoded = json_decode((string) $respBody, true);
        return ['status' => $status, 'headers' => $respHeaders, 'body' => (string) $respBody, 'json' => $decoded];
    }

    /** @return array{status:int, headers:array<string,string>, body:string, json:mixed} */
    public function get(string $path, array $headers = []): array
    {
        return $this->req('GET', $path, null, $headers);
    }

    /**
     * JSON API call. Sends the session CSRF token on mutations unless told not to.
     *
     * @return array{status:int, headers:array<string,string>, body:string, json:mixed}
     */
    public function api(string $method, string $path, ?array $body = null, bool $csrf = true, array $headers = []): array
    {
        if ($csrf && $method !== 'GET') {
            $headers[] = 'X-CSRF-Token: ' . $this->csrf;
        }
        $payload = null;
        if ($body !== null) {
            $headers[] = 'Content-Type: application/json';
            $payload = json_encode($body);
        }
        return $this->req($method, '/api/admin/' . ltrim($path, '/'), $payload, $headers);
    }

    /** Remember the CSRF token from a session payload. */
    public function adopt(array $session): void
    {
        if (isset($session['csrf']) && is_string($session['csrf'])) {
            $this->csrf = $session['csrf'];
        }
    }

    /** @param array<string,array{0:string,1:string,2:string}> $files name => [filename, content, mime] */
    public function postMultipart(string $path, array $fields, array $files = [], array $headers = []): array
    {
        $boundary = '----pagesnap' . bin2hex(random_bytes(8));
        $body = '';
        foreach ($fields as $name => $value) {
            $body .= "--$boundary\r\nContent-Disposition: form-data; name=\"$name\"\r\n\r\n$value\r\n";
        }
        foreach ($files as $name => [$filename, $content, $mime]) {
            $body .= "--$boundary\r\nContent-Disposition: form-data; name=\"$name\"; filename=\"$filename\"\r\nContent-Type: $mime\r\n\r\n$content\r\n";
        }
        $body .= "--$boundary--\r\n";
        $headers = array_values(array_filter($headers, static fn(string $h): bool => stripos($h, 'Content-Type:') !== 0));
        $headers[] = "Content-Type: multipart/form-data; boundary=$boundary";
        return $this->req('POST', $path, $body, $headers);
    }
}

// ---------------------------------------------------------------------------
// Helpers
// ---------------------------------------------------------------------------

$pass = 0;
$failed = [];

function check(string $name, bool $ok, string $extra = ''): void
{
    global $pass, $failed;
    if ($ok) {
        $pass++;
        echo "  ok   $name\n";
    } else {
        $failed[] = $name . ($extra !== '' ? " ($extra)" : '');
        echo "  FAIL $name" . ($extra !== '' ? " :: $extra" : '') . "\n";
    }
}

function j(array $res): array
{
    return is_array($res['json']) ? $res['json'] : [];
}

require_once $root . '/app/security.php';

$admin = new Http($base);
$anon = new Http($base);
$dbPath = $dataDir . DIRECTORY_SEPARATOR . 'database.sqlite';
$db = static function () use ($dbPath): PDO {
    $pdo = new PDO('sqlite:' . $dbPath);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    return $pdo;
};
$pdf = "%PDF-1.4\n1 0 obj<</Type/Catalog>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF\n";
$png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');

// ---------------------------------------------------------------------------
echo "== React SPA shell, history routes & session ==\n";
// ---------------------------------------------------------------------------
$res = $admin->get('/');
$shell = $res['body'];
check('shell is served at /', $res['status'] === 200 && str_contains($shell, 'id="root"') && str_contains($shell, 'id="pagesnap-boot"'), (string) $res['status']);
check('shell loads app.css, theme.js, logo and the built bundle', str_contains($shell, '/assets/app.css') && str_contains($shell, '/assets/theme.js') && str_contains($shell, '/assets/logo-192.png') && preg_match('#src="(/assets/ui/app\.[^"]+\.js)"#', $shell, $mm) === 1, $shell);
check('shell sends security headers', ($res['headers']['x-frame-options'] ?? '') === 'DENY' && ($res['headers']['content-security-policy'] ?? '') !== '' && str_contains($res['headers']['content-security-policy'] ?? '', "script-src 'self'"));
check('boot block carries base path and version', str_contains($shell, '"base":""') && str_contains($shell, '1.0.0'));
foreach (['/files', '/files/12', '/shares', '/phones', '/codes', '/settings', '/login', '/setup'] as $route) {
    $r = $anon->get($route);
    check('history route ' . $route . ' serves the SPA shell', $r['status'] === 200 && str_contains($r['body'], 'id="pagesnap-boot"') && preg_match('#src="(/assets/ui/app\.[^"]+\.js)"#', $r['body'], $m2) && $m2[1] === $mm[1], (string) $r['status']);
}
$bundleUrl = $mm[1];
$res = $anon->get($bundleUrl);
check('React bundle is served', $res['status'] === 200 && str_contains($res['headers']['content-type'] ?? '', 'javascript') && strlen($res['body']) > 100000, (string) $res['status']);
check('bundle carries the Bluedot Technology credit', str_contains($res['body'], 'Bluedot Technology Ltd.'));
check('bundle states it is made for the Page Snap app', str_contains($res['body'], 'Made for the Page Snap app.'));
$res = $anon->get('/api/v1/ping');
check('phone API still answers at /api/v1 (401 JSON without token)', $res['status'] === 401 && is_array($res['json']));

$res = $anon->get('/api/admin/session');
$sess = j($res);
check('session endpoint: no admin yet', $res['status'] === 200 && ($sess['adminExists'] ?? true) === false && ($sess['authenticated'] ?? true) === false);
check('session endpoint provides a CSRF token', strlen((string) ($sess['csrf'] ?? '')) === 64);
$anon->adopt($sess);
// Each client needs its own session cookie; the admin client fetches its own token.
$admin->adopt(j($admin->get('/api/admin/session')));

// ---------------------------------------------------------------------------
echo "== first-run setup asks for email + password ==\n";
// ---------------------------------------------------------------------------
$res = $admin->api('POST', 'setup', ['email' => 'admin@example.com', 'password' => 'test-password-1', 'confirm' => 'test-password-1'], false);
check('setup without CSRF token is rejected (419)', $res['status'] === 419, (string) $res['status']);
$res = $admin->api('POST', 'setup', ['email' => 'not-an-email', 'password' => 'test-password-1', 'confirm' => 'test-password-1']);
check('setup rejects an invalid email', $res['status'] === 422 && str_contains((string) ($res['json']['error'] ?? ''), 'valid email'), $res['body']);
$res = $admin->api('POST', 'setup', ['email' => '', 'password' => 'test-password-1', 'confirm' => 'test-password-1']);
check('setup requires an email', $res['status'] === 422, (string) $res['status']);
$res = $admin->api('POST', 'setup', ['email' => 'admin@example.com', 'password' => 'short', 'confirm' => 'short']);
check('setup rejects a short password', $res['status'] === 422 && str_contains((string) ($res['json']['error'] ?? ''), 'at least 8 characters'), $res['body']);
$res = $admin->api('POST', 'setup', ['email' => 'admin@example.com', 'password' => 'test-password-1', 'confirm' => 'test-password-2']);
check('setup rejects mismatched passwords', $res['status'] === 422 && str_contains((string) ($res['json']['error'] ?? ''), 'do not match'), $res['body']);
check('nothing was saved by the rejected attempts', (int) $db()->query("SELECT COUNT(*) FROM settings WHERE key = 'admin_password_hash'")->fetchColumn() === 0);

$res = $admin->api('POST', 'setup', ['email' => '  Admin@Example.COM ', 'password' => 'test-password-1', 'confirm' => 'test-password-1']);
$setup = j($res);
check('setup creates the admin account and signs in', $res['status'] === 200 && ($setup['ok'] ?? false) === true && ($setup['session']['authenticated'] ?? false) === true && ($setup['session']['adminEmail'] ?? '') === 'admin@example.com', $res['body']);
check('setup returns the ready flash message', str_contains((string) ($setup['flash']['message'] ?? ''), 'Your server is ready'));
$admin->adopt($setup['session']);
check('admin email is stored normalized', (string) $db()->query("SELECT value FROM settings WHERE key = 'admin_email'")->fetchColumn() === 'admin@example.com');
check('password is stored only as a hash', str_starts_with((string) $db()->query("SELECT value FROM settings WHERE key = 'admin_password_hash'")->fetchColumn(), '$2y$') || str_starts_with((string) $db()->query("SELECT value FROM settings WHERE key = 'admin_password_hash'")->fetchColumn(), '$argon'));
check('schema migration created the auth_throttle table', (int) $db()->query("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = 'auth_throttle'")->fetchColumn() === 1);
check('schema version is now 2', (string) $db()->query("SELECT value FROM settings WHERE key = 'schema_version'")->fetchColumn() === '2');

$res = $admin->api('POST', 'setup', ['email' => 'other@example.com', 'password' => 'test-password-1', 'confirm' => 'test-password-1']);
check('setup cannot run twice (409)', $res['status'] === 409, (string) $res['status']);

$res = $admin->get('/api/admin/session');
$sess = j($res);
check('authenticated session tells the app who is signed in', ($sess['authenticated'] ?? false) === true && ($sess['emailRequired'] ?? false) === true && ($sess['adminEmail'] ?? '') === 'admin@example.com' && is_array($sess['stats'] ?? null) && ($sess['stats']['files'] ?? -1) === 0 && ($sess['securityFailures'] ?? null) === []);
$admin->adopt($sess);

// ---------------------------------------------------------------------------
echo "== login with email + password and brute-force guard ==\n";
// ---------------------------------------------------------------------------
$res = $anon->api('GET', 'files');
check('admin API requires a session (401 JSON)', $res['status'] === 401 && str_contains((string) ($res['json']['error'] ?? ''), 'Not signed in'), $res['body']);

$res = $anon->api('POST', 'login', ['email' => 'admin@example.com', 'password' => 'wrong-password']);
check('wrong password is rejected with a generic message', $res['status'] === 401 && ($res['json']['error'] ?? '') === 'Incorrect email or password.', $res['body']);
$res = $anon->api('POST', 'login', ['email' => 'someone@example.com', 'password' => 'test-password-1']);
check('wrong email is rejected (even with the right password)', $res['status'] === 401 && ($res['json']['error'] ?? '') === 'Incorrect email or password.', $res['body']);
$row = $db()->query("SELECT failures FROM auth_throttle WHERE key = 'account:admin'")->fetchColumn();
check('failures are counted server-side for the account', (int) $row === 2, var_export($row, true));
check('failures are also counted per client IP', (int) $db()->query("SELECT failures FROM auth_throttle WHERE key = 'ip:127.0.0.1'")->fetchColumn() === 2);

$res = $anon->api('POST', 'login', ['email' => 'ADMIN@example.com', 'password' => 'test-password-1']);
$login = j($res);
check('correct email (any case) + password signs in', $res['status'] === 200 && ($login['session']['authenticated'] ?? false) === true && ($login['session']['adminEmail'] ?? '') === 'admin@example.com', $res['body']);
$anon->adopt($login['session']);
check('a successful sign-in clears the failure counters', (int) $db()->query('SELECT COUNT(*) FROM auth_throttle')->fetchColumn() === 0);

// Exhaust the free attempts, then confirm the exponential lockout.
$last = null;
for ($i = 1; $i <= 4; $i++) {
    $last = $anon->api('POST', 'login', ['email' => 'admin@example.com', 'password' => 'nope-' . $i]);
    check("failed attempt $i is 401 (generic message)", $last['status'] === 401 && ($last['json']['error'] ?? '') === 'Incorrect email or password.', $last['status'] . ' ' . $last['body']);
}
$last = $anon->api('POST', 'login', ['email' => 'admin@example.com', 'password' => 'nope-5']);
check('5th failed attempt triggers the first lockout (429 + Retry-After)', $last['status'] === 429 && (int) ($last['json']['retry_after'] ?? 0) === 30 && (int) ($last['headers']['retry-after'] ?? 0) === 30 && str_contains((string) ($last['json']['error'] ?? ''), 'Try again in 30 seconds'), $last['body'] . ' ' . json_encode($last['headers']));
$last = $anon->api('POST', 'login', ['email' => 'admin@example.com', 'password' => 'test-password-1']);
check('while locked even the right password is refused', $last['status'] === 429 && (int) ($last['json']['retry_after'] ?? 0) > 0 && (int) ($last['json']['retry_after'] ?? 0) <= 30, $last['body']);
$rows = $db()->query('SELECT key, failures, locked_until FROM auth_throttle ORDER BY key')->fetchAll();
check('both buckets exist with 5 failures and a future lock', count($rows) === 2 && (int) $rows[0]['failures'] === 5 && (int) $rows[0]['locked_until'] > time() && (int) $rows[1]['failures'] === 5, json_encode($rows));

// Let the first lock expire; the next miss doubles the lockout.
$db()->exec('UPDATE auth_throttle SET locked_until = ' . (time() - 1));
$last = $anon->api('POST', 'login', ['email' => 'admin@example.com', 'password' => 'nope-6']);
check('next failure after the lock doubles the lockout to 60 seconds', $last['status'] === 429 && (int) ($last['json']['retry_after'] ?? 0) === 60, $last['body']);

// A success clears the slate again.
$db()->exec('DELETE FROM auth_throttle');
$res = $anon->api('POST', 'login', ['email' => 'admin@example.com', 'password' => 'test-password-1']);
check('login works again once the lockout is cleared', $res['status'] === 200 && (j($res)['session']['authenticated'] ?? false) === true, $res['body']);
$anon->adopt(j($res)['session']);

// ---------------------------------------------------------------------------
echo "== admin account: email + password changes ==\n";
// ---------------------------------------------------------------------------
$res = $admin->api('POST', 'account/email', ['email' => 'boss@example.com', 'current_password' => 'wrong']);
check('changing the email needs the current password', $res['status'] === 401 && str_contains((string) ($res['json']['error'] ?? ''), 'current password is incorrect'), $res['body']);
$res = $admin->api('POST', 'account/email', ['email' => 'not-an-email', 'current_password' => 'test-password-1']);
check('changing the email validates the address', $res['status'] === 422 && str_contains((string) ($res['json']['error'] ?? ''), 'valid email'), $res['body']);
$res = $admin->api('POST', 'account/email', ['email' => 'Boss@Example.com', 'current_password' => 'test-password-1']);
check('email change succeeds', $res['status'] === 200 && (j($res)['adminEmail'] ?? '') === 'boss@example.com' && str_contains((string) (j($res)['flash']['message'] ?? ''), 'Admin email updated'), $res['body']);

$res = $admin->api('POST', 'account/password', ['current_password' => 'wrong', 'new_password' => 'new-password-2', 'confirm_password' => 'new-password-2']);
check('password change needs the current password', $res['status'] === 401 && str_contains((string) ($res['json']['error'] ?? ''), 'current password is incorrect'), $res['body']);
$res = $admin->api('POST', 'account/password', ['current_password' => 'test-password-1', 'new_password' => 'short', 'confirm_password' => 'short']);
check('new password must be at least 8 characters', $res['status'] === 422 && str_contains((string) ($res['json']['error'] ?? ''), 'at least 8 characters'), $res['body']);
$res = $admin->api('POST', 'account/password', ['current_password' => 'test-password-1', 'new_password' => 'new-password-2', 'confirm_password' => 'different-2']);
check('new passwords must match', $res['status'] === 422 && str_contains((string) ($res['json']['error'] ?? ''), 'do not match'), $res['body']);
$res = $admin->api('POST', 'account/password', ['current_password' => 'test-password-1', 'new_password' => 'new-password-2', 'confirm_password' => 'new-password-2']);
check('password change succeeds and keeps the current session', $res['status'] === 200 && str_contains((string) (j($res)['flash']['message'] ?? ''), 'Password updated'), $res['body']);
check('the admin session still works after the change', $admin->api('GET', 'files')['status'] === 200);

$other = new Http($base);
$s = j($other->get('/api/admin/session'));
$other->adopt($s);
$res = $other->api('POST', 'login', ['email' => 'boss@example.com', 'password' => 'test-password-1']);
check('old password no longer works', $res['status'] === 401, (string) $res['status']);
$res = $other->api('POST', 'login', ['email' => 'boss@example.com', 'password' => 'new-password-2']);
check('new email + new password work', $res['status'] === 200 && (j($res)['session']['authenticated'] ?? false) === true, $res['body']);
$other->adopt(j($res)['session']);

// Legacy installations: no admin email stored → password-only sign-in.
$db()->exec("DELETE FROM settings WHERE key = 'admin_email'");
$res = $other->get('/api/admin/session');
check('legacy install: session flags that no email is set', (j($res)['emailRequired'] ?? true) === false && (j($res)['authenticated'] ?? false) === true, $res['body']);
$res = $other->api('POST', 'logout', []);
check('logout ends the session', $res['status'] === 200 && $other->api('GET', 'files')['status'] === 401, $res['body']);
$other->adopt(j($other->get('/api/admin/session'))); // new session after logout ? new CSRF token
$res = $other->api('POST', 'login', ['email' => '', 'password' => 'new-password-2']);
check('legacy install signs in with the password alone', $res['status'] === 200 && (j($res)['session']['authenticated'] ?? false) === true && (j($res)['session']['emailRequired'] ?? true) === false, $res['body']);
$other->adopt(j($res)['session']);
$res = $other->api('POST', 'account/email', ['email' => 'boss@example.com', 'current_password' => 'new-password-2']);
check('legacy install can add an admin email', $res['status'] === 200 && (j($res)['adminEmail'] ?? '') === 'boss@example.com', $res['body']);
$other->api('POST', 'logout', []);

// ---------------------------------------------------------------------------
echo "== folders, uploads, files ==\n";
// ---------------------------------------------------------------------------
$res = $admin->api('GET', 'files');
$files = j($res);
check('empty library lists nothing', $res['status'] === 200 && ($files['libraryIsEmpty'] ?? false) === true && $files['files'] === [] && $files['folders'] === [] && ($files['pages'] ?? 0) === 1, $res['body']);

$res = $admin->api('POST', 'folders/create', ['folder' => '', 'name' => 'Invoices'], false);
check('folder create without CSRF is rejected (419)', $res['status'] === 419, (string) $res['status']);
$res = $admin->api('POST', 'folders/create', ['folder' => '', 'name' => '../evil']);
check('folder traversal name rejected', $res['status'] === 422 && str_contains((string) ($res['json']['error'] ?? ''), 'cannot contain'), $res['body']);
$res = $admin->api('POST', 'folders/create', ['folder' => '', 'name' => 'Invoices']);
check('folder created', $res['status'] === 200 && (j($res)['path'] ?? '') === 'Invoices' && str_contains((string) (j($res)['flash']['message'] ?? ''), 'Folder “Invoices” created'), $res['body']);
$res = $admin->api('POST', 'folders/create', ['folder' => '', 'name' => 'Invoices']);
check('duplicate folder rejected', $res['status'] === 422 && str_contains((string) ($res['json']['error'] ?? ''), 'already exists'), $res['body']);
$res = $admin->api('POST', 'folders/create', ['folder' => 'Invoices', 'name' => '2026']);
check('nested folder created', $res['status'] === 200 && (j($res)['path'] ?? '') === 'Invoices/2026', $res['body']);
$res = $admin->api('POST', 'folders/create', ['folder' => 'no-such-parent', 'name' => 'X']);
check('folder in a missing parent rejected', $res['status'] === 404, $res['body']);

$res = $admin->postMultipart('/api/admin/files/upload', ['folder' => 'Invoices'], ['files[]' => ['notes.txt', "hello from the web uploader\nline two\n", 'text/plain']], ['X-CSRF-Token: ' . $admin->csrf]);
$up = j($res);
check('web upload succeeds with a flash message', $res['status'] === 200 && ($up['uploaded'] ?? 0) === 1 && str_contains((string) ($up['messages'][0]['message'] ?? ''), 'Uploaded 1 file to Invoices'), $res['body']);
$res = $admin->postMultipart('/api/admin/files/upload', ['folder' => 'Invoices'], ['files[]' => ['notes.txt', "second copy\n", 'text/plain']], ['X-CSRF-Token: ' . $admin->csrf]);
check('duplicate file name gets a suffix (in DB)', $res['status'] === 200 && (int) $db()->query("SELECT COUNT(*) FROM files WHERE folder = 'Invoices' AND name = 'notes (2).txt'")->fetchColumn() === 1, $res['body']);
$res = $admin->postMultipart('/api/admin/files/upload', ['folder' => 'Invoices'], ['files[]' => ['run.exe', 'MZ', 'application/octet-stream']], ['X-CSRF-Token: ' . $admin->csrf]);
check('unsupported upload type reported per file', $res['status'] === 200 && ($up = j($res)) && ($up['failed'] ?? 0) === 1 && str_contains((string) ($up['messages'][0]['message'] ?? ''), 'unsupported file type'), $res['body']);
$res = $admin->postMultipart('/api/admin/files/upload', ['folder' => 'Invoices'], [], ['X-CSRF-Token: ' . $admin->csrf]);
check('upload with no files rejected', $res['status'] === 422 && str_contains((string) ($res['json']['error'] ?? ''), 'at least one file'), $res['body']);
$res = $admin->postMultipart('/api/admin/files/upload', ['folder' => 'gone'], ['files[]' => ['a.txt', 'a', 'text/plain']], ['X-CSRF-Token: ' . $admin->csrf]);
check('upload into a missing folder rejected', $res['status'] === 404 && str_contains((string) ($res['json']['error'] ?? ''), 'no longer exists'), $res['body']);
$res = $admin->postMultipart('/api/admin/files/upload', ['folder' => ''], ['files[]' => ['../../evil.txt', 'traversal name', 'text/plain']], ['X-CSRF-Token: ' . $admin->csrf]);
check('upload file name is stripped of path traversal', $res['status'] === 200 && (int) $db()->query("SELECT COUNT(*) FROM files WHERE folder = '' AND name = 'evil.txt'")->fetchColumn() === 1, $res['body']);
$res = $admin->postMultipart('/api/admin/files/upload', ['folder' => ''], ['files[]' => ['form.txt', '', 'text/plain']], []);
check('upload without CSRF header rejected', $res['status'] === 419, (string) $res['status']);

$res = $admin->api('GET', 'files?folder=Invoices');
$list = j($res);
$names = array_column($list['files'] ?? [], 'name');
check('folder listing shows its files with crumbs and subfolders', $res['status'] === 200 && in_array('notes.txt', $names, true) && in_array('notes (2).txt', $names, true) && ($list['crumbs'][0]['path'] ?? '') === 'Invoices' && ($list['folders'][0]['name'] ?? '') === '2026' && ($list['folders'][0]['count'] ?? -1) === 0, $res['body']);
$files = $list['files'] ?? [];
$first = $files[0] ?? [];
check('file rows are decorated for the UI', isset($first['kind'], $first['kindLabel'], $first['icon'], $first['sizeLabel'], $first['tag']), json_encode($first));
check('allFolders lists every folder', in_array('Invoices', $list['allFolders'] ?? [], true) && in_array('Invoices/2026', $list['allFolders'] ?? [], true));

$res = $admin->api('GET', 'files?folder=missing-folder');
check('missing folder is a 404 with a message', $res['status'] === 404 && str_contains((string) ($res['json']['error'] ?? ''), 'does not exist'), $res['body']);
$res = $admin->api('GET', 'files?q=notes');
$search = j($res);
check('search looks across the library', $res['status'] === 200 && count($search['files'] ?? []) === 2 && ($search['q'] ?? '') === 'notes', $res['body']);
$res = $admin->api('GET', 'files?q=nothing-matches-this');
check('search without hits returns an empty list', ($search = j($res)) && $search['files'] === [] && (int) $search['total'] === 0, $res['body']);

$notesId = (int) $db()->query("SELECT id FROM files WHERE folder = 'Invoices' AND name = 'notes.txt'")->fetchColumn();
$notesCopyId = (int) $db()->query("SELECT id FROM files WHERE folder = 'Invoices' AND name = 'notes (2).txt'")->fetchColumn();
$res = $admin->api('GET', 'files/' . $notesId);
$fd = j($res);
check('file details include preview kind + text + folders', $res['status'] === 200 && ($fd['preview'] ?? '') === 'text' && str_contains((string) ($fd['textPreview'] ?? ''), 'hello from the web uploader') && ($fd['file']['name'] ?? '') === 'notes.txt' && ($fd['file']['sha256'] ?? '') !== '' && $fd['shares'] === [], $res['body']);
$res = $admin->api('GET', 'files/999999');
check('missing file is a 404', $res['status'] === 404 && str_contains((string) ($res['json']['error'] ?? ''), 'does not exist'), $res['body']);

$res = $admin->api('POST', 'files/' . $notesId . '/rename', ['name' => '   ']);
check('empty rename rejected', $res['status'] === 422 && str_contains((string) ($res['json']['error'] ?? ''), 'Enter a file name'), $res['body']);
$res = $admin->api('POST', 'files/' . $notesId . '/rename', ['name' => 'invoice-001.txt']);
check('rename succeeds with a flash message', $res['status'] === 200 && (j($res)['name'] ?? '') === 'invoice-001.txt' && str_contains((string) (j($res)['flash']['message'] ?? ''), 'Renamed to “invoice-001.txt”'), $res['body']);
$res = $admin->api('POST', 'files/' . $notesId . '/move', ['folder' => '']);
check('move to the top level works', $res['status'] === 200 && (j($res)['folder'] ?? null) === '' && str_contains((string) (j($res)['flash']['message'] ?? ''), 'Moved to “Files”'), $res['body']);
$res = $admin->api('POST', 'files/' . $notesId . '/move', ['folder' => 'Invoices']);
check('move into a folder works', $res['status'] === 200 && (j($res)['folder'] ?? '') === 'Invoices', $res['body']);
$res = $admin->api('POST', 'files/' . $notesId . '/move', ['folder' => 'does-not-exist']);
check('move into a missing folder rejected', in_array($res['status'], [404, 422], true), $res['body']);

$res = $admin->get('/files/' . $notesId . '/download');
check('admin download streams the file as an attachment', $res['status'] === 200 && $res['body'] === "hello from the web uploader\nline two\n" && str_contains($res['headers']['content-disposition'] ?? '', 'attachment'), (string) $res['status']);
$res = $admin->get('/files/' . $notesId . '/view');
check('inline view serves the stored file without frame blocking', $res['status'] === 200 && str_contains($res['headers']['content-type'] ?? '', 'text/plain') && !isset($res['headers']['x-frame-options']), (string) $res['status']);
$res = $admin->get('/files/' . $notesId . '/ocr');
check('OCR download is 404 when no OCR text exists', $res['status'] === 404, (string) $res['status']);
$res = $anon->get('/files/' . $notesId . '/download');
check('files stay private without a session (redirect to /login)', $res['status'] === 303 && ($res['headers']['location'] ?? '') === '/login', $res['status'] . ' ' . ($res['headers']['location'] ?? ''));

$res = $admin->api('POST', 'folders/delete', ['path' => 'Invoices']);
check('non-empty folder cannot be deleted', $res['status'] === 422 && str_contains((string) ($res['json']['error'] ?? ''), 'still contains files'), $res['body']);
$res = $admin->api('POST', 'folders/delete', ['path' => 'Invoices/2026']);
check('empty subfolder is deleted', $res['status'] === 200 && str_contains((string) (j($res)['flash']['message'] ?? ''), 'Folder “2026” deleted'), $res['body']);
$res = $admin->api('POST', 'folders/delete', ['path' => '']);
check('root folder cannot be deleted', $res['status'] === 422 && str_contains((string) ($res['json']['error'] ?? ''), 'root folder'), $res['body']);
$res = $admin->api('POST', 'folders/delete', ['path' => 'never-existed']);
check('deleting a missing folder is a 404', $res['status'] === 404, $res['body']);

$res = $admin->api('POST', 'files/' . $notesCopyId . '/delete', []);
check('file delete succeeds with cascade message', $res['status'] === 200 && str_contains((string) (j($res)['flash']['message'] ?? ''), 'Deleted “notes (2).txt”. Its share links were removed too.'), $res['body']);
$res = $admin->api('GET', 'files/' . $notesCopyId);
check('deleted file is gone (404)', $res['status'] === 404, $res['body']);

// ---------------------------------------------------------------------------
echo "== share links: create, public page, limits, revoke, expiry ==\n";
// ---------------------------------------------------------------------------
$res = $admin->api('POST', 'shares/create', ['file_id' => $notesId, 'expiry' => 'custom', 'custom_value' => '0', 'custom_unit' => 'hours']);
check('custom expiry of 0 rejected', $res['status'] === 422 && str_contains((string) ($res['json']['error'] ?? ''), 'how long the link should stay valid'), $res['body']);
$res = $admin->api('POST', 'shares/create', ['file_id' => $notesId, 'expiry' => '3600', 'max_downloads' => 'abc']);
check('non-numeric download limit rejected', $res['status'] === 422 && str_contains((string) ($res['json']['error'] ?? ''), 'whole number'), $res['body']);
$res = $admin->api('POST', 'shares/create', ['file_id' => 999999, 'expiry' => '3600']);
check('share for a missing file is 404', $res['status'] === 404 && str_contains((string) ($res['json']['error'] ?? ''), 'File not found'), $res['body']);

$res = $admin->api('POST', 'shares/create', ['file_id' => $notesId, 'expiry' => '3600', 'max_downloads' => '2', 'note' => 'For the accountant']);
$share = j($res)['share'] ?? [];
$shareToken = (string) ($share['token'] ?? '');
check('share created and returned with its URL', $res['status'] === 200 && preg_match('/^[a-f0-9]{32}$/', $shareToken) === 1 && str_ends_with((string) ($share['url'] ?? ''), '/s/' . $shareToken) && ($share['state'] ?? '') === 'active' && ($share['badgeLabel'] ?? '') === 'Active', $res['body']);

$res = $admin->api('GET', 'shares?created=' . $shareToken);
$sl = j($res);
check('shares page data includes the created banner info', ($sl['created']['file_name'] ?? '') === 'invoice-001.txt' && ($sl['created']['url'] ?? '') === ($share['url'] ?? '') && count($sl['shares'] ?? []) === 1 && ($sl['hasInactive'] ?? true) === false, $res['body']);
check('share list shows the download limit', (int) ($sl['shares'][0]['max_downloads'] ?? 0) === 2 && (int) ($sl['shares'][0]['download_count'] ?? -1) === 0);

$res = $anon->get('/s/' . $shareToken);
$pub = $res['body'];
check('public share page renders without login', $res['status'] === 200 && str_contains($pub, 'Private link') && str_contains($pub, 'invoice-001.txt') && str_contains($pub, 'preview-text'), (string) $res['status']);
check('public share page is noindex + no-store + framed-blocked', str_contains($res['headers']['x-robots-tag'] ?? '', 'noindex') && str_contains($res['headers']['cache-control'] ?? '', 'no-store') && ($res['headers']['x-frame-options'] ?? '') === 'DENY');
check('public share page shows the logo and the Bluedot Technology credit', str_contains($pub, '/assets/logo-192.png') && str_contains($pub, 'Made with') && str_contains($pub, 'Bluedot Technology Ltd.'));
$res = $anon->get('/s/' . $shareToken . '/view');
check('public inline view works and is not counted as a download', $res['status'] === 200 && str_contains($res['body'], 'hello from the web uploader') && (int) $db()->query('SELECT download_count FROM shares WHERE token = ' . $db()->quote($shareToken))->fetchColumn() === 0, (string) $res['status']);
$res = $anon->get('/s/' . $shareToken . '/download');
check('first download works', $res['status'] === 200 && str_contains($res['body'], 'hello from the web uploader') && str_contains($res['headers']['content-disposition'] ?? '', 'attachment'));
$res = $anon->get('/s/' . $shareToken . '/download');
check('second download works', $res['status'] === 200);
$res = $anon->get('/s/' . $shareToken . '/download');
check('third download hits the limit (410)', $res['status'] === 410 && str_contains($res['body'], 'reached its download limit'), (string) $res['status']);
$row = $db()->query('SELECT download_count, max_downloads, last_download_at FROM shares WHERE token = ' . $db()->quote($shareToken))->fetch();
check('download counter stops at the limit', (int) $row['download_count'] === 2 && $row['last_download_at'] !== null);

// Revoke
$res = $admin->api('POST', 'shares/create', ['file_id' => $notesId, 'expiry' => '86400']);
$revokeShare = j($res)['share'] ?? [];
$res = $anon->get('/s/' . $revokeShare['token']);
check('revocable link opens while active', $res['status'] === 200);
$res = $admin->api('POST', 'shares/' . (int) $revokeShare['id'] . '/revoke', []);
check('revoke succeeds with a flash message', $res['status'] === 200 && str_contains((string) (j($res)['flash']['message'] ?? ''), 'revoked'), $res['body']);
$res = $anon->get('/s/' . $revokeShare['token']);
check('revoked link shows the 410 revoked page', $res['status'] === 410 && str_contains($res['body'], 'This link was revoked'), (string) $res['status']);
$res = $anon->get('/s/' . $revokeShare['token'] . '/download');
check('revoked link cannot be downloaded', $res['status'] === 410);
$res = $anon->get('/s/' . $revokeShare['token'] . '/view');
check('revoked link cannot be previewed', $res['status'] === 410);
$res = $admin->api('POST', 'shares/' . (int) $revokeShare['id'] . '/revoke', []);
check('revoking twice is a 409', $res['status'] === 409, $res['body']);

// Expiry
$res = $admin->api('POST', 'shares/create', ['file_id' => $notesId, 'expiry' => 'custom', 'custom_value' => '5', 'custom_unit' => 'minutes']);
$expireToken = (string) (j($res)['share']['token'] ?? '');
$row = $db()->query('SELECT created_at, expires_at FROM shares WHERE token = ' . $db()->quote($expireToken))->fetch();
check('custom expiry is stored in the future', $row && (strtotime($row['expires_at'] . ' UTC') - strtotime($row['created_at'] . ' UTC')) === 300, json_encode($row));
$db()->exec("UPDATE shares SET expires_at = '2020-01-01 00:00:00' WHERE token = " . $db()->quote($expireToken));
$res = $anon->get('/s/' . $expireToken);
check('expired link shows the 410 expired page', $res['status'] === 410 && str_contains($res['body'], 'This link has expired'), (string) $res['status']);
$res = $anon->get('/s/' . $expireToken . '/download');
check('expired link cannot be downloaded', $res['status'] === 410);

$res = $admin->api('POST', 'shares/clear', []);
check('clear inactive removes expired/revoked/limited links', $res['status'] === 200 && (int) (j($res)['removed'] ?? 0) === 3 && str_contains((string) (j($res)['flash']['message'] ?? ''), 'Removed 3 inactive share links'), $res['body']);
check('no share rows are left behind', (int) $db()->query('SELECT COUNT(*) FROM shares')->fetchColumn() === 0);
$res = $admin->api('POST', 'shares/clear', []);
check('clearing with nothing inactive is harmless', $res['status'] === 200 && (int) (j($res)['removed'] ?? -1) === 0 && str_contains((string) (j($res)['flash']['message'] ?? ''), 'no inactive share links'), $res['body']);
$res = $anon->get('/s/' . str_repeat('0', 32));
check('unknown share token is 404', $res['status'] === 404 && str_contains($res['body'], 'Link not found'));

// ---------------------------------------------------------------------------
echo "== phones: pairing QR data, phone API, codes, lifecycle ==\n";
// ---------------------------------------------------------------------------
$res = $admin->api('POST', 'phones/create', ['tag' => '   ']);
check('empty phone tag rejected', $res['status'] === 422 && str_contains((string) ($res['json']['error'] ?? ''), 'Give this phone a tag'), $res['body']);
$res = $admin->api('POST', 'phones/create', ['tag' => '  Office   Phone  ']);
$phone = j($res)['phone'] ?? [];
$phoneId = (int) ($phone['id'] ?? 0);
check('phone created, tag trimmed, starts pending', $res['status'] === 200 && ($phone['tag'] ?? '') === 'Office Phone' && ($phone['state'] ?? '') === 'pending' && ($phone['badgeLabel'] ?? '') === 'Waiting for scan' && $phoneId > 0, $res['body']);

$res = $admin->api('GET', 'phones');
$pd = j($res);
$pair = $pd['pairData'] ?? [];
check('phones page data carries the QR pairing payload source', $res['status'] === 200 && ($pair['name'] ?? '') === 'Page Snap Server' && ($pair['pcId'] ?? '') !== '' && is_string($pair['host'] ?? null) && is_int($pair['port'] ?? null) && ($pair['base'] ?? null) === '' && ($pair['statusUrl'] ?? '') === '/api/admin/phones/__ID__/status', $res['body']);
$phoneToken = (string) ($pair['phones'][(string) $phoneId]['token'] ?? '');
check('pairing data includes each phone token and state', preg_match('/^[a-f0-9]{32}$/', $phoneToken) === 1 && ($pair['phones'][(string) $phoneId]['tag'] ?? '') === 'Office Phone' && ($pair['phones'][(string) $phoneId]['state'] ?? '') === 'pending');
check('upload folder label for the steps card', ($pd['uploadFolderLabel'] ?? '') === 'Phone Uploads');
$res = $admin->api('GET', 'phones?pair=' . $phoneId);
check('?pair=<id> tells the UI to open that QR dialog', ($pd = j($res)) && (int) ($pd['openPairId'] ?? 0) === $phoneId && (int) ($pd['pairData']['open'] ?? 0) === $phoneId, $res['body']);
$res = $anon->get('/api/admin/phones/' . $phoneId . '/status');
check('phone status endpoint needs an admin session', $res['status'] === 401 && is_array($res['json']));
$res = $admin->api('GET', 'phones/' . $phoneId . '/status');
$pjs = j($res);
check('pending phone status before linking', $res['status'] === 200 && ($pjs['state'] ?? '') === 'pending' && array_key_exists('linked_at', $pjs) && $pjs['linked_at'] === null, $res['body']);
$res = $admin->api('GET', 'phones/99999/status');
check('status of a missing phone is JSON 404', $res['status'] === 404 && is_array($res['json']), $res['body']);

$res = $anon->get('/api/v1/ping');
check('phone API without token is 401 JSON', $res['status'] === 401 && is_array($res['json']));
$res = $anon->get('/api/v1/ping', ['Authorization: Bearer not-a-real-token']);
check('phone API with a bad token is 401', $res['status'] === 401 && is_array($res['json']));

$auth = ['Authorization: Bearer ' . $phoneToken, 'Content-Type: application/json'];
$res = $anon->get('/api/v1/ping', $auth);
$ping = j($res);
check('ping answers exactly like the Page Snap PC app', $res['status'] === 200 && ($ping['app'] ?? '') === 'pagesnap-pc' && ($ping['v'] ?? 0) === 1 && ($ping['pcId'] ?? '') === ($pair['pcId'] ?? 'x') && ($ping['name'] ?? '') === 'Page Snap Server' && ($ping['features'] ?? []) === ['scans', 'keys'] && is_int($ping['port'] ?? null), $res['body']);
$res = $admin->api('GET', 'phones/' . $phoneId . '/status');
check('first authenticated ping marks the phone linked', $res['status'] === 200 && (j($res)['state'] ?? '') === 'linked' && !empty(j($res)['linked_at']), $res['body']);

$res = $anon->postMultipart('/api/v1/upload', ['scanId' => 'scan-001', 'ocr' => "Receipt 42\nTotal 100", 'device' => 'Page Snap'], ['file' => ['test.pdf', $pdf, 'application/pdf']], $auth);
$up = j($res);
check('phone upload 201 into Phone Uploads', $res['status'] === 201 && ($up['ok'] ?? false) === true && ($up['saved'] ?? '') === 'test.pdf' && ($up['folder'] ?? '') === 'Phone Uploads', $res['body']);
$phoneFileId = (int) ($up['id'] ?? 0);
$res = $anon->postMultipart('/api/v1/upload', ['scanId' => 'scan-001'], ['file' => ['test.pdf', $pdf, 'application/pdf']], $auth);
check('same scanId is a duplicate', $res['status'] === 200 && (j($res)['duplicate'] ?? false) === true, $res['body']);
$res = $anon->postMultipart('/api/v1/upload', [], ['file' => ['photo.png', $png, 'image/png']], $auth);
$up2 = j($res);
check('upload without scanId accepted', $res['status'] === 201 && ($up2['folder'] ?? '') === 'Phone Uploads', $res['body']);
$res = $anon->postMultipart('/api/v1/upload', [], ['file' => ['run.exe', 'MZ', 'application/octet-stream']], $auth);
check('unsupported phone upload rejected (415)', $res['status'] === 415, $res['body']);
$res = $anon->postMultipart('/api/v1/upload', ['scanId' => 'x'], [], $auth);
check('phone upload without a file rejected (400)', $res['status'] === 400, $res['body']);

$res = $anon->req('POST', '/api/v1/code', json_encode(['text' => 'https://example.com/r/42', 'format' => 'QR_CODE', 'ts' => 1]), $auth);
$code = j($res);
check('scanned code accepted and stored', $res['status'] === 200 && ($code['ok'] ?? false) === true && ($code['typed'] ?? true) === false && ($code['reason'] ?? '') === 'Saved to the server', $res['body']);
$res = $anon->req('POST', '/api/v1/code', json_encode(['text' => 'https://example.com/r/42', 'format' => 'QR_CODE', 'ts' => 1]), $auth);
check('same code inside 600 ms is a duplicate', $res['status'] === 200 && (j($res)['reason'] ?? '') === 'duplicate', $res['body']);
$res = $anon->req('POST', '/api/v1/code', 'not json', $auth);
check('invalid code JSON rejected (400)', $res['status'] === 400, (string) $res['status']);
$res = $anon->req('POST', '/api/v1/code', json_encode(['text' => '   ']), $auth);
check('empty code text rejected (400)', $res['status'] === 400, (string) $res['status']);

$res = $admin->api('GET', 'files?folder=' . rawurlencode('Phone Uploads'));
$pl = j($res);
$tags = array_column($pl['files'] ?? [], 'tag');
check('folder lists phone uploads with the phone tag', $res['status'] === 200 && in_array('test.pdf', array_column($pl['files'] ?? [], 'name'), true) && in_array('photo.png', array_column($pl['files'] ?? [], 'name'), true) && in_array('Office Phone', $tags, true), $res['body']);
$res = $admin->api('GET', 'files?q=office');
check('search finds files by phone tag', $res['status'] === 200 && count(j($res)['files'] ?? []) === 2, $res['body']);
$res = $admin->api('GET', 'files?phone=' . $phoneId);
$pf = j($res);
check('phone filter lists everything that phone uploaded', ($pf['phone']['tag'] ?? '') === 'Office Phone' && count($pf['files'] ?? []) === 2 && ($pf['phoneId'] ?? 0) === $phoneId, $res['body']);

$res = $admin->api('GET', 'files/' . $phoneFileId);
$fd = j($res);
check('phone upload details: PDF preview, OCR text, tag', $res['status'] === 200 && ($fd['preview'] ?? '') === 'pdf' && str_contains((string) ($fd['file']['ocr_text'] ?? ''), 'Receipt 42') && ($fd['file']['tag'] ?? '') === 'Office Phone' && ($fd['file']['source'] ?? '') === 'phone', $res['body']);
$res = $admin->get('/files/' . $phoneFileId . '/view');
check('PDF preview streams inline with application/pdf', $res['status'] === 200 && ($res['headers']['content-type'] ?? '') === 'application/pdf' && $res['body'] === $pdf && !isset($res['headers']['x-frame-options']));
$res = $admin->get('/files/' . $phoneFileId . '/ocr');
check('OCR text downloads as a .txt attachment', $res['status'] === 200 && $res['body'] === "Receipt 42\nTotal 100" && str_contains($res['headers']['content-disposition'] ?? '', 'attachment'), $res['body']);

// Mobile library folders are mirrored under the phone upload folder, and a
// re-sent scan (edited on the phone) replaces the stored copy in place.
$res = $anon->postMultipart('/api/v1/upload', ['scanId' => 'scan-folder-1', 'folder' => 'Personal'], ['file' => ['single.pdf', $pdf, 'application/pdf']], $auth);
$uf = j($res);
check('phone folder becomes a sub folder of the upload folder', $res['status'] === 201 && ($uf['folder'] ?? '') === 'Phone Uploads/Personal' && ($uf['saved'] ?? '') === 'single.pdf', $res['body']);
$folderFileId = (int) ($uf['id'] ?? 0);
$res = $admin->api('GET', 'files?folder=' . rawurlencode('Phone Uploads'));
check('upload folder lists the mirrored phone folder', $res['status'] === 200 && in_array('Personal', array_column(j($res)['folders'] ?? [], 'name'), true) && !in_array('single.pdf', array_column(j($res)['files'] ?? [], 'name'), true), $res['body']);
$res = $admin->api('GET', 'files?folder=' . rawurlencode('Phone Uploads/Personal'));
check('mirrored folder lists the scan with its phone tag', $res['status'] === 200 && str_contains($res['body'], 'single.pdf') && str_contains($res['body'], 'Office Phone'), $res['body']);

$pdf2 = $pdf . "% second page\n";
$res = $anon->postMultipart('/api/v1/upload', ['scanId' => 'scan-folder-1', 'folder' => 'Personal'], ['file' => ['single.pdf', $pdf2, 'application/pdf']], $auth);
$uu = j($res);
check('re-sent scan replaces the stored copy (same id, updated flag)', $res['status'] === 200 && ($uu['ok'] ?? false) === true && ($uu['updated'] ?? false) === true && (int) ($uu['id'] ?? 0) === $folderFileId && ($uu['folder'] ?? '') === 'Phone Uploads/Personal', $res['body']);
$res = $admin->get('/files/' . $folderFileId . '/download');
check('replaced file has the new multi-page content and stays one file', $res['status'] === 200 && $res['body'] === $pdf2 && (int) $db()->query("SELECT COUNT(*) FROM files WHERE name = 'single.pdf'")->fetchColumn() === 1, $res['body']);

$res = $anon->postMultipart('/api/v1/upload', ['scanId' => 'scan-folder-1', 'folder' => 'Business'], ['file' => ['single.pdf', $pdf2, 'application/pdf']], $auth);
check('re-sent scan follows a phone folder change', $res['status'] === 200 && (j($res)['updated'] ?? false) === true && (j($res)['folder'] ?? '') === 'Phone Uploads/Business' && (int) $db()->query('SELECT id FROM files WHERE name = \'single.pdf\'')->fetchColumn() === $folderFileId, $res['body']);
$res = $anon->postMultipart('/api/v1/upload', ['scanId' => 'scan-folder-1', 'folder' => 'Business'], ['file' => ['single.pdf', $pdf2, 'application/pdf']], $auth);
check('unchanged re-send is still a duplicate', $res['status'] === 200 && (j($res)['duplicate'] ?? false) === true, $res['body']);
$res = $anon->postMultipart('/api/v1/upload', ['scanId' => 'scan-folder-1', 'folder' => '../../escape'], ['file' => ['single.pdf', $pdf2, 'application/pdf']], $auth);
check('folder names cannot escape the upload folder', $res['status'] === 200 && (j($res)['folder'] ?? '') === 'Phone Uploads/escape', $res['body']);

$res = $admin->api('GET', 'codes');
$codes = j($res)['codes'] ?? [];
check('codes list shows the scanned code with format and phone tag', $res['status'] === 200 && count($codes) === 1 && ($codes[0]['text'] ?? '') === 'https://example.com/r/42' && ($codes[0]['format'] ?? '') === 'QR_CODE' && ($codes[0]['tag'] ?? '') === 'Office Phone', $res['body']);
$codeId = (int) ($codes[0]['id'] ?? 0);
$res = $admin->api('POST', 'codes/' . $codeId . '/delete', []);
check('code delete succeeds', $res['status'] === 200 && str_contains((string) (j($res)['flash']['message'] ?? ''), 'Code removed'), $res['body']);
$res = $admin->api('POST', 'codes/clear', []);
check('codes clear reports nothing to clear', $res['status'] === 200 && str_contains((string) (j($res)['flash']['message'] ?? ''), 'no codes to clear'), $res['body']);
$res = $anon->req('POST', '/api/v1/code', json_encode(['text' => 'SECOND-CODE', 'format' => 'CODE_128', 'ts' => 2]), $auth);
$res = $admin->api('POST', 'codes/clear', []);
check('codes clear removes stored codes', $res['status'] === 200 && (int) (j($res)['removed'] ?? 0) === 1 && str_contains((string) (j($res)['flash']['message'] ?? ''), 'Cleared 1 code'), $res['body']);

$res = $admin->api('POST', 'phones/' . $phoneId . '/rename', ['tag' => 'Front Desk']);
check('rename phone tag', $res['status'] === 200 && (j($res)['tag'] ?? '') === 'Front Desk' && str_contains((string) (j($res)['flash']['message'] ?? ''), 'Phone renamed to “Front Desk”'), $res['body']);
$res = $admin->api('GET', 'files?phone=' . $phoneId);
check('old uploads show the renamed tag', in_array('Front Desk', array_column(j($res)['files'] ?? [], 'tag'), true), $res['body']);
$res = $admin->api('POST', 'phones/' . $phoneId . '/rename', ['tag' => '']);
check('empty rename rejected', $res['status'] === 422, $res['body']);

$res = $admin->api('POST', 'phones/' . $phoneId . '/revoke', []);
check('revoke phone', $res['status'] === 200 && str_contains((string) (j($res)['flash']['message'] ?? ''), 'Access revoked for “Front Desk”'), $res['body']);
$res = $anon->get('/api/v1/ping', $auth);
check('revoked phone token gets 401', $res['status'] === 401, (string) $res['status']);
$res = $admin->api('GET', 'phones');
check('revoked phone is badged accordingly', in_array('Revoked', array_column(j($res)['phones'] ?? [], 'badgeLabel'), true), $res['body']);
$res = $admin->api('POST', 'phones/' . $phoneId . '/restore', []);
check('restore phone', $res['status'] === 200 && str_contains((string) (j($res)['flash']['message'] ?? ''), 'Restored “Front Desk”'), $res['body']);
$res = $anon->get('/api/v1/ping', $auth);
check('restored phone can ping again', $res['status'] === 200);
$res = $admin->api('POST', 'phones/' . $phoneId . '/delete', []);
check('remove phone', $res['status'] === 200 && str_contains((string) (j($res)['flash']['message'] ?? ''), 'Removed “Front Desk”'), $res['body']);
$res = $anon->get('/api/v1/ping', $auth);
check('removed phone token gets 401', $res['status'] === 401);
$fileRow = $db()->query('SELECT phone_id, phone_tag FROM files WHERE id = ' . $phoneFileId)->fetch();
check('uploaded files survive with the tag snapshot', $fileRow['phone_id'] === null && $fileRow['phone_tag'] === 'Front Desk', json_encode($fileRow));
$res = $admin->api('GET', 'files?folder=' . rawurlencode('Phone Uploads'));
check('files still listed with the tag after the phone is gone', in_array('Front Desk', array_column(j($res)['files'] ?? [], 'tag'), true), $res['body']);
$res = $admin->api('POST', 'phones/' . $phoneId . '/revoke', []);
check('acting on a removed phone is a 404', $res['status'] === 404, $res['body']);

// ---------------------------------------------------------------------------
echo "== settings, second phone, upload destination, public base URL ==\n";
// ---------------------------------------------------------------------------
$res = $admin->api('GET', 'settings');
$st = j($res);
check('settings payload is complete', $res['status'] === 200 && ($st['settings']['serverName'] ?? '') === 'Page Snap Server' && ($st['settings']['uploadFolder'] ?? '') === 'Phone Uploads' && ($st['settings']['serverId'] ?? '') !== '' && ($st['dataDir'] ?? '') === $dataDir && (int) ($st['maxUploadMb'] ?? 0) === 100 && ($st['version'] ?? '') === '1.0.0' && ($st['adminEmail'] ?? '') === 'boss@example.com' && is_array($st['security'] ?? null) && is_array($st['addr'] ?? null), $res['body']);

$res = $admin->api('POST', 'settings', ['server_name' => '  ', 'public_url' => '', 'phone_upload_folder' => '']);
check('empty server name rejected', $res['status'] === 422 && str_contains((string) ($res['json']['error'] ?? ''), 'cannot be empty'), $res['body']);
$res = $admin->api('POST', 'settings', ['server_name' => 'Smoke Hub', 'public_url' => 'ftp://bad', 'phone_upload_folder' => '']);
check('bad public URL rejected', $res['status'] === 422 && str_contains((string) ($res['json']['error'] ?? ''), 'must look like'), $res['body']);
$res = $admin->api('POST', 'settings', ['server_name' => 'Smoke Hub', 'public_url' => 'http://192.168.1.50:8080/', 'phone_upload_folder' => 'Scans/Inbox']);
check('settings saved', $res['status'] === 200 && str_contains((string) (j($res)['flash']['message'] ?? ''), 'Settings saved'), $res['body']);
$res = $admin->api('GET', 'settings');
check('public URL stored without trailing slash, upload folder exists', ($st = j($res)) && ($st['settings']['serverName'] ?? '') === 'Smoke Hub' && ($st['settings']['publicUrl'] ?? '') === 'http://192.168.1.50:8080' && in_array('Scans/Inbox', $st['security']['results'] ? $db()->query("SELECT path FROM folders WHERE path = 'Scans/Inbox'")->fetchAll(PDO::FETCH_COLUMN) : [], true), $res['body']);

$res = $admin->api('POST', 'phones/create', ['tag' => 'Second Phone']);
$secondId = (int) (j($res)['pairId'] ?? 0);
$res = $admin->api('GET', 'phones');
$pd2 = j($res);
check('pairing data uses the public base URL host/port', ($pd2['pairData']['host'] ?? '') === '192.168.1.50' && (int) ($pd2['pairData']['port'] ?? 0) === 8080, json_encode([$pd2['pairData']['host'] ?? null, $pd2['pairData']['port'] ?? null]));
$secondToken = (string) ($pd2['pairData']['phones'][(string) $secondId]['token'] ?? '');
$auth2 = ['Authorization: Bearer ' . $secondToken];
$res = $anon->get('/api/v1/ping', $auth2);
check('ping reports the new server name', (j($res)['name'] ?? '') === 'Smoke Hub', $res['body']);
$res = $anon->postMultipart('/api/v1/upload', ['scanId' => 'scan-002', 'ocr' => 'unicode: অজকেয়ার'], ['file' => ['মোবাইল.pdf', $pdf, 'application/pdf']], $auth2);
$up3 = j($res);
check('phone upload goes to the configured folder (unicode name kept)', $res['status'] === 201 && ($up3['folder'] ?? '') === 'Scans/Inbox' && ($up3['saved'] ?? '') === 'মোবাইল.pdf', $res['body']);
$res = $admin->api('GET', 'files?folder=' . rawurlencode('Scans/Inbox'));
check('nested folder is browsable and tagged', $res['status'] === 200 && str_contains($res['body'], 'মোবাইল.pdf') && str_contains($res['body'], 'Second Phone'), $res['body']);
$res = $admin->api('GET', 'files?folder=Scans');
check('parent folder lists the subfolder', in_array('Inbox', array_column(j($res)['folders'] ?? [], 'name'), true), $res['body']);

$res = $admin->api('POST', 'shares/create', ['file_id' => $phoneFileId, 'expiry' => '3600']);
check('share links use the public base URL', str_starts_with((string) (j($res)['share']['url'] ?? ''), 'http://192.168.1.50:8080/s/'), $res['body']);
$shareIdForCascade = (int) (j($res)['share']['id'] ?? 0);
$res = $admin->api('POST', 'settings', ['server_name' => 'Smoke Hub', 'public_url' => '', 'phone_upload_folder' => 'Scans/Inbox']);
check('settings saved without a public URL', $res['status'] === 200, $res['body']);
$res = $admin->api('POST', 'shares/' . $shareIdForCascade . '/revoke', []);
$res = $admin->api('POST', 'shares/clear', []);
check('cascade share cleared', (int) (j($res)['removed'] ?? 0) === 1, $res['body']);

// ---------------------------------------------------------------------------
echo "== active security check, warning data, public surface ==\n";
// ---------------------------------------------------------------------------
$res = $admin->api('GET', 'settings');
$sec = j($res)['security'] ?? [];
check('security check runs automatically and reports ok', ($sec['ok'] ?? false) === true && count($sec['results'] ?? []) >= 4, json_encode($sec));
$secStates = array_column($sec['results'] ?? [], 'state');
check('database, uploads, app code and tests are all reported blocked', count(array_filter($secStates, static fn($s) => $s === 'protected')) >= 4 && !in_array('exposed', $secStates, true), implode(',', $secStates));
$uploadProbe = null;
foreach ($sec['results'] ?? [] as $r) {
    if ($r['id'] === 'uploads') {
        $uploadProbe = $r;
    }
}
$uploadsOk = $uploadProbe !== null && $uploadProbe['state'] === 'protected' && str_starts_with((string) $uploadProbe['path'], '/data/files/')
    && (strlen((string) $uploadProbe['path']) > strlen('/data/files/') || str_contains((string) $uploadProbe['detail'], 'outside the app folder'));
check('uploads probe is present and blocked (a real uploaded file when data lives in the app folder)', $uploadsOk, json_encode($uploadProbe));
$res = $admin->api('POST', 'settings/security', []);
check('Run check again passes and flashes the result', $res['status'] === 200 && str_contains((string) (j($res)['flash']['message'] ?? ''), 'Security check passed: every private path is blocked.') && (j($res)['securityFailures'] ?? null) === [], $res['body']);
$res = $admin->api('POST', 'settings/security', [], false);
check('security re-run requires CSRF', $res['status'] === 419, (string) $res['status']);

// Simulated exposure: the SPA gets the failures from the session payload.
$fake = ['at' => time(), 'ok' => false, 'results' => [['id' => 'database', 'label' => 'SQLite database', 'path' => '/data/database.sqlite', 'state' => 'exposed', 'detail' => 'The database file was downloaded (HTTP 200).']]];
$db()->prepare("INSERT OR REPLACE INTO settings (key, value) VALUES ('security_check', ?)")->execute([json_encode($fake)]);
$res = $admin->get('/api/admin/session');
$failures = j($res)['securityFailures'] ?? [];
check('exposed result is surfaced to the SPA session (banner data)', count($failures) === 1 && ($failures[0]['path'] ?? '') === '/data/database.sqlite', $res['body']);
$res = $anon->get('/api/admin/session');
check('guests never receive security failure details', !array_key_exists('securityFailures', j($res)));
$db()->exec("DELETE FROM settings WHERE key = 'security_check'");
$res = $admin->get('/api/admin/session');
check('a fresh clean check clears the banner data', (j($res)['securityFailures'] ?? null) === [], $res['body']);

$sqliteProbe = ['id' => 'database', 'label' => 'SQLite database', 'path' => '/data/database.sqlite', 'kind' => 'sqlite'];
$listingProbe = ['id' => 'uploads', 'label' => 'Uploaded files', 'path' => '/data/files/', 'kind' => 'listing'];
$uploadProbeDef = ['id' => 'uploads', 'label' => 'Uploaded files', 'path' => '/data/files/abc123.pdf', 'kind' => 'binary'];
$phpProbe = ['id' => 'app', 'label' => 'Application code', 'path' => '/app/helpers.php', 'kind' => 'php'];
$testsProbe = ['id' => 'tests', 'label' => 'Test suite', 'path' => '/tests/smoke_test.php', 'kind' => 'php', 'sentinel' => 'Page Snap smoke test runs from the command line only'];
check('leaked database body is exposed', security_judge($sqliteProbe, 200, "SQLite format 3\0rest")['state'] === 'exposed');
check('partial database download (206) is exposed', security_judge($sqliteProbe, 206, "SQLite format 3\0")['state'] === 'exposed');
check('database 403/404/401 are protected', security_judge($sqliteProbe, 403, 'Forbidden')['state'] === 'protected' && security_judge($sqliteProbe, 404, '')['state'] === 'protected' && security_judge($sqliteProbe, 401, '')['state'] === 'protected');
check('database 200 html page is not mistaken for a leak', security_judge($sqliteProbe, 200, '<html>home page</html>')['state'] === 'unknown');
check('database 500 is unknown', security_judge($sqliteProbe, 500, '')['state'] === 'unknown');
check('served folder listing is exposed', security_judge($listingProbe, 200, '<title>Index of /data/files</title>')['state'] === 'exposed');
check('refused folder listing is protected', security_judge($listingProbe, 403, '')['state'] === 'protected');
check('downloadable upload is exposed', security_judge($uploadProbeDef, 200, '%PDF-1.4')['state'] === 'exposed' && security_judge($uploadProbeDef, 206, '%PDF')['state'] === 'exposed');
check('refused upload is protected', security_judge($uploadProbeDef, 403, '')['state'] === 'protected' && security_judge($uploadProbeDef, 404, '')['state'] === 'protected');
check('executed PHP file is exposed', security_judge($phpProbe, 200, '')['state'] === 'exposed');
check('leaked PHP source is exposed', security_judge($phpProbe, 200, "<?php\nfunction e(")['state'] === 'exposed');
check('refused PHP file is protected', security_judge($phpProbe, 403, '')['state'] === 'protected' && security_judge($phpProbe, 404, '')['state'] === 'protected');
check('guarded test script answering the web is exposed', security_judge($testsProbe, 403, "Forbidden\nPage Snap smoke test runs from the command line only\n")['state'] === 'exposed');
check('blocked test script is protected', security_judge($testsProbe, 403, 'Forbidden')['state'] === 'protected');
check('built-in router serves real assets', builtin_static_file($root, '/assets/app.css') !== null && builtin_static_file($root, '/assets/logo-192.png') !== null && builtin_static_file($root, '/assets/guest.js') !== null);
check('built-in router refuses database, sources, docs and views', builtin_static_file($root, '/data/database.sqlite') === null && builtin_static_file($root, '/data/files/') === null && builtin_static_file($root, '/app/helpers.php') === null && builtin_static_file($root, '/app/views/app_shell.php') === null && builtin_static_file($root, '/tests/smoke_test.php') === null && builtin_static_file($root, '/router.php') === null && builtin_static_file($root, '/config.example.php') === null);
check('built-in router refuses traversal out of assets', builtin_static_file($root, '/assets/../data/database.sqlite') === null && builtin_static_file($root, '/assets/%2e%2e/app/helpers.php') === null);

$res = $anon->get('/data/database.sqlite');
check('database is not reachable over HTTP', $res['status'] === 404 && !str_contains($res['body'], 'SQLite format 3'), (string) $res['status']);
$res = $anon->get('/data/files/');
check('uploads folder is not reachable over HTTP', $res['status'] === 404, (string) $res['status']);
$res = $anon->get('/app/bootstrap.php');
check('PHP sources are not reachable over HTTP', $res['status'] === 404, (string) $res['status']);
$res = $anon->get('/app/views/app_shell.php');
check('view templates are not reachable over HTTP', $res['status'] === 404, (string) $res['status']);
$res = $anon->get('/tests/smoke_test.php');
check('test suite is not reachable over HTTP', $res['status'] === 404 && !str_contains($res['body'], 'command line only'), (string) $res['status']);
$res = $anon->get('/config.example.php');
check('config files are not served', $res['status'] === 404, (string) $res['status']);
$res = $anon->get('/router.php');
check('router.php is not served', $res['status'] === 404, (string) $res['status']);
$res = $anon->get('/README.md');
check('README is not served', $res['status'] === 404, (string) $res['status']);
$res = $anon->get('/frontend/package.json');
check('UI source folder is not served', $res['status'] === 404, (string) $res['status']);
$res = $anon->get('/.gitignore');
check('dotfiles are not served', $res['status'] === 404, (string) $res['status']);
$res = $anon->get('/assets/%2e%2e/data/database.sqlite');
check('encoded traversal through assets is refused', $res['status'] === 404 && !str_contains($res['body'], 'SQLite format 3'), (string) $res['status']);
$res = $anon->get('/assets/app.css');
check('static assets are still served', $res['status'] === 200 && str_contains($res['headers']['content-type'] ?? '', 'text/css'), (string) $res['status']);
$res = $anon->get('/assets/logo-192.png');
check('logo is served as a PNG', $res['status'] === 200 && str_contains($res['headers']['content-type'] ?? '', 'image/png') && str_starts_with($res['body'], "\x89PNG"), (string) $res['status']);
$res = $anon->postMultipart('/api/admin/setup', ['email' => 'x@example.com'], [], []);
check('unknown API routes answer JSON 404', $anon->api('GET', 'no-such-endpoint')['status'] === 404, (string) $res['status']);

// ---------------------------------------------------------------------------
echo "\n";
if ($failed === []) {
    echo "RESULT: $pass passed, 0 failed\n";
    exit(0);
}
echo "RESULT: $pass passed, " . count($failed) . " failed\n";
foreach ($failed as $name) {
    echo "  - $name\n";
}
echo "Server log: $log\n";
exit(1);

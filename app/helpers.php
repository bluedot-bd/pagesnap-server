<?php
declare(strict_types=1);

/**
 * An expected, user-facing error. `status` doubles as the HTTP status for API
 * responses and carries the error message straight to the UI.
 */
class AppError extends RuntimeException
{
    public int $status;

    public function __construct(string $message, int $status = 422)
    {
        parent::__construct($message);
        $this->status = $status;
    }
}

function e($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function now_utc(): string
{
    return gmdate('Y-m-d H:i:s');
}

function to_ts(string $utc): int
{
    $ts = strtotime($utc . ' UTC');
    return $ts === false ? 0 : $ts;
}

function iso_utc(string $utc): string
{
    return str_replace(' ', 'T', $utc) . 'Z';
}

/** "in 5 minutes" / "2 hours ago" for a unix timestamp delta. */
function human_diff(int $seconds): string
{
    $future = $seconds > 0;
    $s = abs($seconds);
    if ($s < 45) {
        return $future ? 'in a few seconds' : 'just now';
    }
    if ($s < 90) {
        return $future ? 'in 1 minute' : '1 minute ago';
    }
    if ($s < 3600) {
        $n = (int) round($s / 60);
        return $future ? "in $n minutes" : "$n minutes ago";
    }
    if ($s < 5400) {
        return $future ? 'in 1 hour' : '1 hour ago';
    }
    if ($s < 86400) {
        $n = (int) round($s / 3600);
        return $future ? "in $n hours" : "$n hours ago";
    }
    if ($s < 129600) {
        return $future ? 'in 1 day' : '1 day ago';
    }
    if ($s < 2592000) {
        $n = (int) round($s / 86400);
        return $future ? "in $n days" : "$n days ago";
    }
    if ($s < 3888000) {
        return $future ? 'in 1 month' : '1 month ago';
    }
    if ($s < 31536000) {
        $n = (int) round($s / 2592000);
        return $future ? "in $n months" : "$n months ago";
    }
    $n = max(1, (int) round($s / 31536000));
    $unit = $n === 1 ? 'year' : 'years';
    return $future ? "in $n $unit" : "$n $unit ago";
}

function rel_time(string $utc): string
{
    return human_diff(to_ts($utc) - time());
}

/**
 * A <time> element. The browser upgrades it to the visitor's local time and
 * timezone; the server-rendered text is the UTC fallback.
 */
function time_tag(string $utc, string $mode = 'absolute', string $class = ''): string
{
    $iso = iso_utc($utc);
    $fallback = $mode === 'relative'
        ? rel_time($utc)
        : gmdate('M j, Y, H:i', to_ts($utc)) . ' UTC';
    $attrs = 'datetime="' . e($iso) . '" data-format="' . e($mode) . '" title="' . e($iso) . '"';
    if ($class !== '') {
        $attrs .= ' class="' . e($class) . '"';
    }
    return '<time ' . $attrs . '>' . e($fallback) . '</time>';
}

function format_bytes(int $bytes): string
{
    if ($bytes < 1024) {
        return $bytes . ' B';
    }
    $units = ['KB', 'MB', 'GB', 'TB'];
    $value = $bytes / 1024;
    $i = 0;
    while ($value >= 1024 && $i < count($units) - 1) {
        $value /= 1024;
        $i++;
    }
    $decimals = $value >= 100 ? 0 : ($value >= 10 ? 1 : 2);
    return number_format($value, $decimals) . ' ' . $units[$i];
}

function uuid_v4(): string
{
    $data = random_bytes(16);
    $data[6] = chr((ord($data[6]) & 0x0f) | 0x40);
    $data[8] = chr((ord($data[8]) & 0x3f) | 0x80);
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
}

function random_token(int $bytes = 16): string
{
    return bin2hex(random_bytes($bytes));
}

function is_https(): bool
{
    if (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off') {
        return true;
    }
    return strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
}

/** Scheme + host + port of the current request, sanitised. */
function request_origin(): string
{
    $host = (string) ($_SERVER['HTTP_HOST'] ?? '');
    if ($host === '' || !preg_match('/^(\[[0-9a-fA-F:.]+\]|[A-Za-z0-9.\-]+)(:\d{1,5})?$/', $host)) {
        $host = 'localhost';
    }
    return (is_https() ? 'https' : 'http') . '://' . $host;
}

/**
 * URL path the app is mounted under: '' when served from the web root (the
 * built-in server, or a vhost/subdomain pointing at the app folder), or e.g.
 * '/pc_app' when served from a sub folder such as WAMP's
 * http://localhost/pc_app or cPanel's public_html/pagesnap. It follows the
 * front controller's script name, so no configuration is needed.
 */
function base_path(): string
{
    static $base = null;
    if ($base === null) {
        $base = '';
        // The built-in server (router.php) always serves the app folder as its
        // root. Its SCRIPT_NAME follows the request path, which would look like
        // a mount path for URLs that happen to match an existing folder.
        if (PHP_SAPI !== 'cli-server') {
            $script = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? ''));
            $dir = rtrim(dirname($script), '/');
            // dirname() returns '\' for a root-level script on Windows; the
            // mount path is always URL style, so normalise separators first.
            if ($dir !== '' && $dir !== '.' && $dir !== '\\') {
                $base = str_replace('\\', '/', $dir);
            }
        }
    }
    return $base;
}

/** An app URL: url('/files') → '/pc_app/files' (or '/files' at the root). */
function url(string $path = '/'): string
{
    if ($path === '' || $path[0] !== '/') {
        $path = '/' . $path;
    }
    return base_path() . $path;
}

/** A URL under /assets (CSS, JS, fonts, icons). */
function asset(string $path): string
{
    return base_path() . '/assets/' . ltrim($path, '/');
}

/**
 * Public base URL used in share links and pairing QR codes: the "Public base
 * URL" setting when present, otherwise the origin plus the mount path the
 * admin is browsing on (e.g. http://localhost/pc_app).
 */
function base_url(): string
{
    static $base = null;
    if ($base === null) {
        $configured = trim((string) setting('public_url', ''));
        $base = $configured !== '' ? rtrim($configured, '/') : request_origin() . base_path();
    }
    return $base;
}

function share_url(string $token): string
{
    return base_url() . '/s/' . rawurlencode($token);
}

function is_loopback_host(string $host): bool
{
    $h = strtolower(trim($host, '[]'));
    return $h === 'localhost' || $h === '::1' || str_starts_with($h, '127.');
}

function detect_lan_ip(): ?string
{
    $ips = [];
    $serverAddr = (string) ($_SERVER['SERVER_ADDR'] ?? '');
    if ($serverAddr !== '' && !is_loopback_host($serverAddr)) {
        $ips[] = $serverAddr;
    }
    $name = @gethostname();
    if (is_string($name) && $name !== '') {
        $resolved = @gethostbynamel($name);
        if (is_array($resolved)) {
            $ips = array_merge($ips, $resolved);
        }
    }
    foreach ($ips as $ip) {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
            && !is_loopback_host($ip)
            && !str_starts_with($ip, '169.254.')) {
            return $ip;
        }
    }
    return null;
}

/**
 * Host + port a phone should dial. Uses the public base URL, else the
 * address this request came in on, else the machine's LAN address.
 *
 * @return array{host:string, port:int, loopback:bool}
 */
function advertised_address(): array
{
    $host = '';
    $port = 0;

    $public = trim((string) setting('public_url', ''));
    if ($public !== '') {
        $p = parse_url($public);
        if (is_array($p) && !empty($p['host'])) {
            $host = (string) $p['host'];
            $scheme = strtolower((string) ($p['scheme'] ?? 'http'));
            $port = (int) ($p['port'] ?? ($scheme === 'https' ? 443 : 80));
        }
    }

    if ($host === '') {
        $h = (string) ($_SERVER['HTTP_HOST'] ?? '');
        if ($h !== '' && preg_match('/^(\[[0-9a-fA-F:.]+\]|[A-Za-z0-9.\-]+)(?::(\d{1,5}))?$/', $h, $m)) {
            $host = $m[1];
            $port = isset($m[2]) ? (int) $m[2] : (int) ($_SERVER['SERVER_PORT'] ?? 80);
        }
    }

    if ($port <= 0) {
        $port = (int) ($_SERVER['SERVER_PORT'] ?? 80) ?: 80;
    }

    if ($host === '' || is_loopback_host($host)) {
        $lan = detect_lan_ip();
        if ($lan !== null) {
            $host = $lan;
        }
    }

    if ($host === '') {
        $host = 'localhost';
    }

    return ['host' => $host, 'port' => $port, 'loopback' => is_loopback_host($host)];
}

/** Redirect and stop. 303 turns a POST into a GET. */
function redirect(string $to, int $status = 303): void
{
    // App-internal targets are written root-relative ('/files'); add the mount
    // path when the app runs in a sub folder. Targets that already carry it,
    // absolute URLs and protocol-relative URLs are left alone.
    $base = base_path();
    if ($base !== ''
        && str_starts_with($to, '/')
        && !str_starts_with($to, '//')
        && $to !== $base
        && !str_starts_with($to, $base . '/')) {
        $to = $base . $to;
    }
    if (!headers_sent()) {
        header('Location: ' . $to, true, $status);
    }
    exit;
}

/** Only allow same-site absolute paths as a post-login / post-action target. */
function safe_return($value, string $fallback = '/files'): string
{
    if (!is_string($value)) {
        return $fallback;
    }
    $value = trim($value);
    if ($value === '' || $value[0] !== '/' || str_starts_with($value, '//') || str_contains($value, '\\')) {
        return $fallback;
    }
    if (preg_match('/[\x00-\x1F\x7F]/', $value)) {
        return $fallback;
    }
    return $value;
}

function json_out(int $status, array $payload): void
{
    if (!headers_sent()) {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
    }
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
}

/** Send security headers for HTML responses. */
function send_html_security_headers(bool $publicShare = false): void
{
    if (headers_sent()) {
        return;
    }
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('Referrer-Policy: no-referrer');
    header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
    header(
        "Content-Security-Policy: default-src 'self'; img-src 'self' data: blob:; "
        . "style-src 'self' 'unsafe-inline'; script-src 'self'; font-src 'self'; "
        . "connect-src 'self'; frame-src 'self'; object-src 'self'; base-uri 'self'; "
        . "form-action 'self'; frame-ancestors 'none'"
    );
    if ($publicShare) {
        header('Cache-Control: no-store');
        header('X-Robots-Tag: noindex, nofollow, noarchive');
    }
}

/** Escape a string for use inside a SQL LIKE pattern (SQLite ESCAPE '\'). */
function like_escape(string $value): string
{
    return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
}

/**
 * Built React admin bundle (assets/ui, produced by `npm run build` in
 * frontend/). Reads Vite's manifest so hashed file names can change freely.
 *
 * @return array{js:string[], css:string[]}
 */
function ui_assets(): array
{
    static $assets = null;
    if ($assets !== null) {
        return $assets;
    }
    $assets = ['js' => [], 'css' => []];
    $file = APP_ROOT . '/assets/ui/.vite/manifest.json';
    if (!is_file($file)) {
        return $assets;
    }
    $manifest = json_decode((string) file_get_contents($file), true);
    if (!is_array($manifest) || $manifest === []) {
        return $assets;
    }
    $entry = $manifest['src/main.jsx'] ?? $manifest['index.html'] ?? reset($manifest);
    if (!is_array($entry) || empty($entry['file'])) {
        return $assets;
    }
    $assets['js'][] = asset('ui/' . $entry['file']);
    foreach ((array) ($entry['css'] ?? []) as $css) {
        $assets['css'][] = asset('ui/' . $css);
    }
    return $assets;
}

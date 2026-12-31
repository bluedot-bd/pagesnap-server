<?php
declare(strict_types=1);

/**
 * Server-rendered side of the web: PHP sessions / CSRF for the admin API, the
 * HTML shell for the React admin app (assets/ui), and the public pages that
 * stay plain HTML — expiring share links, streamed previews/downloads and
 * error pages.
 */

// ---------------------------------------------------------------------------
// Session, CSRF, rendering
// ---------------------------------------------------------------------------

function session_boot(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    session_name('pagesnap_session');
    session_set_cookie_params([
        'lifetime' => 60 * 60 * 24 * 30,
        // Scope the cookie to the app's mount path (e.g. /pc_app) so it is not
        // sent to other sites hosted on the same domain.
        'path' => base_path() !== '' ? base_path() : '/',
        'secure' => is_https(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    ini_set('session.gc_maxlifetime', (string) (60 * 60 * 24 * 30));
    ini_set('session.use_strict_mode', '1');
    session_start();
}

function csrf_token(): string
{
    if (empty($_SESSION['csrf']) || !is_string($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

/** @return array<int, array{type:string, message:string}> */
function flash_pull(): array
{
    $items = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);
    return is_array($items) ? $items : [];
}

function render_partial(string $view, array $data = []): string
{
    extract($data, EXTR_SKIP);
    ob_start();
    require APP_ROOT . '/app/views/' . $view . '.php';
    return (string) ob_get_clean();
}

/** Render a public view inside the guest layout (share pages, error pages). */
function render(string $view, array $data = [], string $layout = 'layout_guest'): void
{
    $content = render_partial($view, $data);
    $title = (string) ($data['title'] ?? 'Page Snap Server');
    $wide = !empty($data['wide']);
    require APP_ROOT . '/app/views/' . $layout . '.php';
    exit;
}

/** Render a public error page and stop. */
function web_abort(int $status, string $heading, string $message, string $icon = 'alert-triangle'): void
{
    http_response_code($status);
    render('error', [
        'title' => $heading . ' · Page Snap Server',
        'heading' => $heading,
        'message' => $message,
        'icon' => $icon,
    ], 'layout_guest');
}

/** Admin session required for streamed files; browsers are sent to the SPA login. */
function web_require_admin(): void
{
    if (!admin_exists()) {
        redirect('/setup');
    }
    if (!is_admin()) {
        redirect('/login');
    }
}

// ---------------------------------------------------------------------------
// Router
// ---------------------------------------------------------------------------

function web_dispatch(string $method, string $path): void
{
    $routes = [
        ['GET', '#^/s/([a-f0-9]{32})$#', 'web_share_page'],
        ['GET', '#^/s/([a-f0-9]{32})/view$#', 'web_share_view'],
        ['GET', '#^/s/([a-f0-9]{32})/download$#', 'web_share_download'],
        ['GET', '#^/files/(\d+)/download$#', 'web_file_download'],
        ['GET', '#^/files/(\d+)/view$#', 'web_file_view'],
        ['GET', '#^/files/(\d+)/ocr$#', 'web_file_ocr'],
    ];
    foreach ($routes as [$verb, $pattern, $handler]) {
        if ($verb === $method && preg_match($pattern, $path, $matches)) {
            session_boot();
            $handler(...array_map('urldecode', array_slice($matches, 1)));
            return;
        }
    }

    // Anything aimed at the private folders, a dotfile or a concrete file name
    // gets a real 404 instead of the SPA shell. (Static assets are served by
    // the web server before index.php is reached; this covers the rest, e.g.
    // a direct request for /data/database.sqlite under the built-in server.)
    $offLimits = preg_match('#^/(?:app|data|tests|frontend)(?:/|$)#', $path) === 1
        || preg_match('#/\.#', $path) === 1
        || preg_match('#\.[A-Za-z0-9]{1,8}$#', $path) === 1;
    if ($offLimits) {
        session_boot();
        web_abort(404, 'Page not found', 'The page you are looking for does not exist or has moved.');
        return;
    }

    // Every other GET is a route of the React app: serve the shell and let
    // React Router (History API) render it — including unknown paths, which
    // React shows as its own "Page not found" page.
    if ($method === 'GET' || $method === 'HEAD') {
        web_app_shell();
        return;
    }
    session_boot();
    web_abort(404, 'Page not found', 'The page you are looking for does not exist or has moved.');
}

function web_app_shell(): void
{
    send_html_security_headers();
    if (!headers_sent()) {
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: no-cache');
    }
    require APP_ROOT . '/app/views/app_shell.php';
    exit;
}

// ---------------------------------------------------------------------------
// Admin file streams (used by the React app's previews, downloads and links)
// ---------------------------------------------------------------------------

function web_file_download(string $id): void
{
    web_require_admin();
    $file = file_by_id((int) $id);
    if ($file === null) {
        web_abort(404, 'File not found', 'This file does not exist or was deleted.');
    }
    stream_file($file, 'attachment');
}

function web_file_view(string $id): void
{
    web_require_admin();
    $file = file_by_id((int) $id);
    if ($file === null) {
        web_abort(404, 'File not found', 'This file does not exist or was deleted.');
    }
    stream_file($file, 'inline');
}

function web_file_ocr(string $id): void
{
    web_require_admin();
    $file = file_by_id((int) $id);
    if ($file === null || trim((string) ($file['ocr_text'] ?? '')) === '') {
        web_abort(404, 'No OCR text', 'No extracted text was uploaded for this file.');
    }
    $text = (string) $file['ocr_text'];
    $name = preg_replace('/\.[A-Za-z0-9]{1,8}$/', '', (string) $file['name']) . '.txt';
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    header('Content-Type: text/plain; charset=utf-8');
    header('Content-Length: ' . strlen($text));
    header('Content-Disposition: attachment; filename="ocr.txt"; filename*=UTF-8\'\'' . rawurlencode((string) $name));
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, no-store');
    echo $text;
    exit;
}

// ---------------------------------------------------------------------------
// Public share pages (private, expiring links — no login needed)
// ---------------------------------------------------------------------------

function web_share_page(string $token): void
{
    send_html_security_headers(true);
    $share = share_by_token($token);
    if ($share === null) {
        web_abort(404, 'Link not found', 'This share link does not exist. Check that you copied the whole link.', 'link');
    }
    $file = file_by_id((int) $share['file_id']);
    if ($file === null) {
        web_abort(404, 'Link not found', 'The file behind this link is no longer available.', 'link');
    }
    $state = share_state($share);
    if ($state !== 'active') {
        http_response_code(410);
        render('share_gone', [
            'title' => 'Link unavailable · Page Snap Server',
            'state' => $state,
            'share' => $share,
            'file' => $file,
        ], 'layout_guest');
    }
    $preview = preview_mode($file);
    render('share_page', [
        'title' => $file['name'] . ' · Shared with you',
        'share' => $share,
        'file' => $file,
        'kind' => extension_kind((string) $file['ext']),
        'preview' => $preview,
        'textPreview' => $preview === 'text' ? read_text_preview($file) : '',
        'wide' => true,
    ], 'layout_guest');
}

function web_share_view(string $token): void
{
    $share = share_by_token($token);
    if ($share === null) {
        web_abort(404, 'Link not found', 'This share link does not exist.', 'link');
    }
    if (share_state($share) !== 'active') {
        http_response_code(410);
        web_abort(410, 'Link unavailable', 'This share link has expired or was revoked.', 'clock');
    }
    $file = file_by_id((int) $share['file_id']);
    if ($file === null) {
        web_abort(404, 'Link not found', 'The file behind this link is no longer available.', 'link');
    }
    stream_file($file, preview_mode($file) === 'none' ? 'attachment' : 'inline');
}

function web_share_download(string $token): void
{
    $share = share_by_token($token);
    if ($share === null) {
        web_abort(404, 'Link not found', 'This share link does not exist.', 'link');
    }
    if (share_state($share) !== 'active' || !share_claim_download($share)) {
        $fresh = share_by_token($token) ?? $share;
        http_response_code(410);
        render('share_gone', [
            'title' => 'Link unavailable · Page Snap Server',
            'state' => share_state($fresh),
            'share' => $fresh,
            'file' => file_by_id((int) $fresh['file_id']),
        ], 'layout_guest');
    }
    $file = file_by_id((int) $share['file_id']);
    if ($file === null) {
        web_abort(404, 'Link not found', 'The file behind this link is no longer available.', 'link');
    }
    stream_file($file, 'attachment');
}

<?php
declare(strict_types=1);

/**
 * JSON API for the React admin app (assets/ui, source in frontend/).
 *
 * Every URL lives under /api/admin/ (the phone app keeps /api/v1/*). Requests
 * authenticate with the PHP session cookie; every state-changing call must
 * also send the session's CSRF token in the X-CSRF-Token header. Responses are
 * JSON: {ok: true, ...} on success, {ok: false, error: "..."} otherwise.
 * Flash-style feedback is returned as {flash: {type, message}} so the SPA can
 * show it as a toast without reloading the page.
 */

// ---------------------------------------------------------------------------
// Plumbing
// ---------------------------------------------------------------------------

function admin_api_dispatch(string $method, string $path): void
{
    session_boot();
    if (!headers_sent()) {
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        header('Referrer-Policy: no-referrer');
    }
    $route = substr($path, strlen('/api/admin/'));
    try {
        admin_api_route($method, $route);
    } catch (AppError $e) {
        json_out($e->status, ['ok' => false, 'error' => $e->getMessage()]);
    } catch (Throwable $e) {
        error_log('[pagesnap admin api] ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
        json_out(500, ['ok' => false, 'error' => 'Internal server error.']);
    }
}

function admin_api_route(string $method, string $route): void
{
    $routes = [
        ['GET',  '#^session$#', 'admin_api_session'],
        ['POST', '#^setup$#', 'admin_api_setup'],
        ['POST', '#^login$#', 'admin_api_login'],
        ['POST', '#^logout$#', 'admin_api_logout'],

        ['GET',  '#^files$#', 'admin_api_files'],
        ['POST', '#^folders/create$#', 'admin_api_folder_create'],
        ['POST', '#^folders/delete$#', 'admin_api_folder_delete'],
        ['POST', '#^files/upload$#', 'admin_api_upload'],
        ['GET',  '#^files/(\d+)$#', 'admin_api_file_show'],
        ['POST', '#^files/(\d+)/rename$#', 'admin_api_file_rename'],
        ['POST', '#^files/(\d+)/move$#', 'admin_api_file_move'],
        ['POST', '#^files/(\d+)/delete$#', 'admin_api_file_delete'],

        ['GET',  '#^shares$#', 'admin_api_shares'],
        ['POST', '#^shares/create$#', 'admin_api_share_create'],
        ['POST', '#^shares/clear$#', 'admin_api_shares_clear'],
        ['POST', '#^shares/(\d+)/revoke$#', 'admin_api_share_revoke'],

        ['GET',  '#^phones$#', 'admin_api_phones'],
        ['POST', '#^phones/create$#', 'admin_api_phone_create'],
        ['GET',  '#^phones/(\d+)/status$#', 'admin_api_phone_status'],
        ['POST', '#^phones/(\d+)/rename$#', 'admin_api_phone_rename'],
        ['POST', '#^phones/(\d+)/revoke$#', 'admin_api_phone_revoke'],
        ['POST', '#^phones/(\d+)/restore$#', 'admin_api_phone_restore'],
        ['POST', '#^phones/(\d+)/delete$#', 'admin_api_phone_delete'],

        ['GET',  '#^codes$#', 'admin_api_codes'],
        ['POST', '#^codes/clear$#', 'admin_api_codes_clear'],
        ['POST', '#^codes/(\d+)/delete$#', 'admin_api_code_delete'],

        ['GET',  '#^settings$#', 'admin_api_settings'],
        ['POST', '#^settings/security$#', 'admin_api_security_run'],
        ['POST', '#^settings$#', 'admin_api_settings_save'],
        ['POST', '#^account/email$#', 'admin_api_account_email'],
        ['POST', '#^account/password$#', 'admin_api_account_password'],
    ];
    foreach ($routes as [$verb, $pattern, $handler]) {
        if ($verb === $method && preg_match($pattern, $route, $m)) {
            $handler(...array_slice($m, 1));
            return;
        }
    }
    throw new AppError('Unknown endpoint.', 404);
}

/** Signed-in admin required; mutating calls also need the CSRF token. */
function admin_guard(bool $mutate): void
{
    if (!is_admin()) {
        throw new AppError('Not signed in.', 401);
    }
    if ($mutate) {
        $sent = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['_token'] ?? '');
        if (!is_string($sent) || $sent === '' || !hash_equals(csrf_token(), $sent)) {
            throw new AppError('Your session expired before the form was sent. Refresh the page and try again.', 419);
        }
        return;
    }
    // Opening admin pages re-verifies (throttled internally to once per two
    // minutes) that the web server still blocks the private folders.
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
        security_check();
    }
}

/** CSRF check for the public auth endpoints (setup / login / logout). */
function admin_guard_csrf(): void
{
    $sent = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    if (!is_string($sent) || $sent === '' || !hash_equals(csrf_token(), $sent)) {
        throw new AppError('Your session expired before the form was sent. Refresh the page and try again.', 419);
    }
}

/** JSON request body merged over form fields (php://input is read once). */
function admin_input(): array
{
    static $input = null;
    if ($input !== null) {
        return $input;
    }
    $input = $_POST;
    $type = strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? ''));
    if (str_contains($type, 'application/json')) {
        $raw = (string) file_get_contents('php://input', false, null, 0, 1048577);
        if (strlen($raw) > 1048576) {
            throw new AppError('Request body is too large.', 413);
        }
        if ($raw !== '') {
            $json = json_decode($raw, true);
            if (!is_array($json)) {
                throw new AppError('Expected a JSON object.', 400);
            }
            $input = array_merge($input, $json);
        }
    }
    return $input;
}

function admin_flash(string $type, string $message): array
{
    return ['type' => $type, 'message' => $message];
}

function admin_share_row(array $s): array
{
    $state = share_state($s);
    [$badgeClass, $badgeLabel] = share_badge($state);
    $ext = (string) ($s['file_ext'] ?? '');
    $kind = extension_kind($ext);
    return $s + [
        'state' => $state,
        'badgeClass' => $badgeClass,
        'badgeLabel' => $badgeLabel,
        'url' => share_url((string) $s['token']),
        'fileKind' => $kind,
        'fileIcon' => kind_icon($kind),
        'fileSizeLabel' => format_bytes((int) ($s['file_size'] ?? 0)),
    ];
}

/** Session info for the SPA bootstrap. */
function admin_session_payload(): array
{
    $authed = is_admin();
    $payload = [
        'ok' => true,
        'adminExists' => admin_exists(),
        'authenticated' => $authed,
        'emailRequired' => admin_email() !== '',
        'csrf' => csrf_token(),
        'base' => base_path(),
        'version' => APP_VERSION,
    ];
    if ($authed) {
        $payload['adminEmail'] = admin_email();
        $payload['serverName'] = (string) setting('server_name', 'Page Snap Server');
        $payload['stats'] = library_stats();
        $payload['securityFailures'] = security_failures();
    }
    return $payload;
}

/** Shared 429/401 response for a failed throttle-guarded password check. */
function admin_auth_failure(array $result): void
{
    $status = !empty($result['locked']) ? 429 : 401;
    if ($status === 429 && !headers_sent()) {
        header('Retry-After: ' . (int) ($result['retry_after'] ?? 0));
    }
    json_out($status, ['ok' => false, 'error' => $result['error'] ?? 'Incorrect password.', 'retry_after' => (int) ($result['retry_after'] ?? 0)]);
}

// ---------------------------------------------------------------------------
// Session, setup, login
// ---------------------------------------------------------------------------

function admin_api_session(): void
{
    json_out(200, admin_session_payload());
}

function admin_api_setup(): void
{
    admin_guard_csrf();
    if (admin_exists()) {
        throw new AppError('This server is already set up. Sign in instead.', 409);
    }
    $in = admin_input();
    $email = validate_email((string) ($in['email'] ?? ''));
    $password = (string) ($in['password'] ?? '');
    $confirm = (string) ($in['confirm'] ?? '');
    if (strlen($password) < 8) {
        throw new AppError('Use at least 8 characters for the password.');
    }
    if ($password !== $confirm) {
        throw new AppError('The two passwords do not match.');
    }
    admin_create($email, $password);
    mark_admin_session();
    json_out(200, [
        'ok' => true,
        'flash' => admin_flash('success', 'Your server is ready. Link a phone or upload a file to get started.'),
        'session' => admin_session_payload(),
    ]);
}

function admin_api_login(): void
{
    admin_guard_csrf();
    if (!admin_exists()) {
        throw new AppError('This server is not set up yet.', 409);
    }
    $in = admin_input();
    $result = login_attempt((string) ($in['email'] ?? ''), (string) ($in['password'] ?? ''));
    if (!$result['ok']) {
        admin_auth_failure($result);
        return;
    }
    json_out(200, [
        'ok' => true,
        'flash' => admin_flash('success', 'Signed in.'),
        'session' => admin_session_payload(),
    ]);
}

function admin_api_logout(): void
{
    admin_guard_csrf();
    logout_admin();
    json_out(200, ['ok' => true]);
}

// ---------------------------------------------------------------------------
// Files & folders
// ---------------------------------------------------------------------------

function admin_api_files(): void
{
    admin_guard(false);

    $folder = folder_normalize((string) ($_GET['folder'] ?? ''));
    $q = trim((string) ($_GET['q'] ?? ''));
    if (mb_strlen($q) > 100) {
        $q = mb_substr($q, 0, 100);
    }
    $phoneId = isset($_GET['phone']) && ctype_digit((string) $_GET['phone']) ? (int) $_GET['phone'] : 0;
    $phone = $phoneId > 0 ? phone_by_id($phoneId) : null;
    if ($phone === null) {
        $phoneId = 0;
    }
    if ($q === '' && $folder !== '' && !folder_exists($folder)) {
        throw new AppError('This folder does not exist or was deleted.', 404);
    }

    $perPage = 50;
    $page = max(1, (int) ($_GET['page'] ?? 1));
    $result = files_list([
        'folder' => $folder,
        'q' => $q,
        'phone_id' => $phoneId > 0 ? $phoneId : null,
        'limit' => $perPage,
        'offset' => ($page - 1) * $perPage,
    ]);
    $total = (int) $result['total'];
    $pages = max(1, (int) ceil($total / $perPage));

    $folders = [];
    if ($q === '') {
        $counts = folder_file_counts();
        foreach (folders_children($folder) as $path) {
            $folders[] = ['path' => $path, 'name' => folder_name($path), 'count' => $counts[$path] ?? 0];
        }
    }

    $crumbs = [];
    if ($folder !== '') {
        $acc = '';
        foreach (explode('/', $folder) as $segment) {
            $acc = $acc === '' ? $segment : $acc . '/' . $segment;
            $crumbs[] = ['name' => $segment, 'path' => $acc];
        }
    }

    $files = [];
    foreach ($result['items'] as $file) {
        $kind = extension_kind((string) $file['ext']);
        $file['kind'] = $kind;
        $file['kindLabel'] = kind_label($kind);
        $file['icon'] = kind_icon($kind);
        $file['sizeLabel'] = format_bytes((int) $file['size']);
        $file['tag'] = (string) ($file['tag'] ?? '');
        $files[] = $file;
    }

    $stats = library_stats();
    json_out(200, [
        'ok' => true,
        'folder' => $folder,
        'q' => $q,
        'phoneId' => $phoneId,
        'phone' => $phone !== null ? ['id' => (int) $phone['id'], 'tag' => (string) $phone['tag']] : null,
        'files' => $files,
        'folders' => $folders,
        'crumbs' => $crumbs,
        'total' => $total,
        'page' => $page,
        'pages' => $pages,
        'perPage' => $perPage,
        'allFolders' => folders_all(),
        'stats' => $stats,
        'libraryIsEmpty' => $stats['files'] === 0 && $stats['folders'] === 0,
    ]);
}

function admin_api_folder_create(): void
{
    admin_guard(true);
    $in = admin_input();
    $path = folder_create((string) ($in['folder'] ?? ''), (string) ($in['name'] ?? ''));
    json_out(200, [
        'ok' => true,
        'path' => $path,
        'flash' => admin_flash('success', 'Folder “' . folder_name($path) . '” created.'),
    ]);
}

function admin_api_folder_delete(): void
{
    admin_guard(true);
    $in = admin_input();
    $path = folder_normalize((string) ($in['path'] ?? ''));
    folder_delete($path);
    json_out(200, [
        'ok' => true,
        'parent' => folder_parent($path),
        'flash' => admin_flash('success', 'Folder “' . folder_name($path) . '” deleted.'),
    ]);
}

function admin_api_upload(): void
{
    admin_guard(true);

    // A body bigger than post_max_size is discarded by PHP before we see it,
    // so report that clearly instead of failing on missing fields.
    $declared = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
    if (empty($_POST) && empty($_FILES) && $declared > 0) {
        throw new AppError('This upload is larger than the server accepts. Raise post_max_size and upload_max_filesize in php.ini, or upload fewer / smaller files at once.', 413);
    }

    $folder = folder_normalize((string) ($_POST['folder'] ?? ''));
    if ($folder !== '' && !folder_exists($folder)) {
        throw new AppError('That folder no longer exists.', 404);
    }

    $input = $_FILES['files'] ?? null;
    if (!is_array($input) || !isset($input['name'])) {
        throw new AppError('Choose at least one file to upload.');
    }
    if (!is_array($input['name'])) {
        $input = [
            'name' => [$input['name']],
            'tmp_name' => [$input['tmp_name']],
            'error' => [$input['error']],
            'size' => [$input['size']],
        ];
    }

    $maxBytes = max_upload_bytes();
    $maxMb = (int) config('max_upload_mb');
    $uploaded = 0;
    $errors = [];

    foreach ($input['name'] as $i => $rawName) {
        $error = (int) ($input['error'][$i] ?? UPLOAD_ERR_NO_FILE);
        if ($error === UPLOAD_ERR_NO_FILE) {
            continue;
        }
        $name = sanitize_display_name((string) $rawName, 'file');
        if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) {
            $errors[] = "$name is larger than the server allows (check upload_max_filesize and post_max_size in php.ini).";
            continue;
        }
        if ($error !== UPLOAD_ERR_OK) {
            $errors[] = "$name could not be uploaded (error $error).";
            continue;
        }
        if ((int) ($input['size'][$i] ?? 0) > $maxBytes) {
            $errors[] = "$name is larger than the $maxMb MB limit.";
            continue;
        }
        if (!is_allowed_extension(file_extension($name))) {
            $errors[] = "$name has an unsupported file type.";
            continue;
        }
        try {
            library_add_file((string) $input['tmp_name'][$i], $name, ['folder' => $folder, 'source' => 'web']);
            $uploaded++;
        } catch (AppError $e) {
            $errors[] = "$name: " . $e->getMessage();
        } catch (Throwable $e) {
            error_log('[pagesnap upload] ' . $e->getMessage());
            $errors[] = "$name could not be saved.";
        }
    }

    $messages = [];
    if ($uploaded > 0) {
        $messages[] = admin_flash('success', 'Uploaded ' . $uploaded . ' ' . ($uploaded === 1 ? 'file' : 'files') . ' to ' . ($folder === '' ? 'Files' : folder_name($folder)) . '.');
    }
    if ($errors !== []) {
        $shown = array_slice($errors, 0, 3);
        $extra = count($errors) - count($shown);
        $messages[] = admin_flash('error', implode(' ', $shown) . ($extra > 0 ? " And $extra more." : ''));
    }
    json_out(200, ['ok' => true, 'uploaded' => $uploaded, 'failed' => count($errors), 'messages' => $messages, 'folder' => $folder]);
}

function admin_api_file_show(string $id): void
{
    admin_guard(false);
    $file = file_by_id((int) $id);
    if ($file === null) {
        throw new AppError('This file does not exist or was deleted.', 404);
    }
    $preview = preview_mode($file);
    $kind = extension_kind((string) $file['ext']);
    $file['kind'] = $kind;
    $file['kindLabel'] = kind_label($kind);
    $file['icon'] = kind_icon($kind);
    $file['sizeLabel'] = format_bytes((int) $file['size']);
    $file['tag'] = (string) ($file['tag'] ?? '');
    $file['ocr_text'] = (string) ($file['ocr_text'] ?? '');
    $file['sha256'] = (string) ($file['sha256'] ?? '');

    json_out(200, [
        'ok' => true,
        'file' => $file,
        'preview' => $preview,
        'textPreview' => $preview === 'text' ? read_text_preview($file) : '',
        'shares' => array_map('admin_share_row', shares_for_file((int) $file['id'])),
        'allFolders' => folders_all(),
    ]);
}

function admin_api_file_rename(string $id): void
{
    admin_guard(true);
    $in = admin_input();
    $name = files_rename((int) $id, (string) ($in['name'] ?? ''));
    json_out(200, ['ok' => true, 'name' => $name, 'flash' => admin_flash('success', 'Renamed to “' . $name . '”.')]);
}

function admin_api_file_move(string $id): void
{
    admin_guard(true);
    $in = admin_input();
    $file = files_move((int) $id, (string) ($in['folder'] ?? ''));
    $where = $file['folder'] === '' ? 'Files' : folder_name((string) $file['folder']);
    json_out(200, ['ok' => true, 'folder' => (string) $file['folder'], 'flash' => admin_flash('success', 'Moved to “' . $where . '”.')]);
}

function admin_api_file_delete(string $id): void
{
    admin_guard(true);
    $file = file_by_id((int) $id);
    if ($file === null) {
        throw new AppError('That file no longer exists.', 404);
    }
    files_delete((int) $id);
    json_out(200, [
        'ok' => true,
        'folder' => (string) $file['folder'],
        'flash' => admin_flash('success', 'Deleted “' . $file['name'] . '”. Its share links were removed too.'),
    ]);
}

// ---------------------------------------------------------------------------
// Shares
// ---------------------------------------------------------------------------

function admin_api_shares(): void
{
    admin_guard(false);
    $shares = array_map('admin_share_row', shares_all());

    $created = null;
    $createdToken = (string) ($_GET['created'] ?? '');
    if (preg_match('/^[a-f0-9]{32}$/', $createdToken)) {
        $row = share_by_token($createdToken);
        if ($row !== null) {
            $full = share_by_id((int) $row['id']);
            if ($full !== null) {
                $created = admin_share_row($full);
            }
        }
    }

    json_out(200, [
        'ok' => true,
        'shares' => $shares,
        'created' => $created,
        'hasInactive' => in_array(true, array_map(static fn(array $s): bool => $s['state'] !== 'active', $shares), true),
    ]);
}

function admin_api_share_create(): void
{
    admin_guard(true);
    $in = admin_input();
    $fileId = (int) ($in['file_id'] ?? 0);

    $expiry = (string) ($in['expiry'] ?? '');
    if ($expiry === 'custom') {
        $value = (int) ($in['custom_value'] ?? 0);
        $unit = (string) ($in['custom_unit'] ?? 'hours');
        $multiplier = ['minutes' => 60, 'hours' => 3600, 'days' => 86400][$unit] ?? 3600;
        if ($value < 1) {
            throw new AppError('Enter how long the link should stay valid.');
        }
        $ttl = $value * $multiplier;
    } else {
        $ttl = (int) $expiry;
    }

    $maxRaw = trim((string) ($in['max_downloads'] ?? ''));
    $max = null;
    if ($maxRaw !== '') {
        if (!ctype_digit($maxRaw)) {
            throw new AppError('The download limit must be a whole number, or left empty.');
        }
        $max = (int) $maxRaw;
    }

    $share = share_create($fileId, $ttl, $max, (string) ($in['note'] ?? ''));
    $full = share_by_id((int) $share['id']);
    json_out(200, [
        'ok' => true,
        'share' => admin_share_row($full ?? $share),
        'flash' => admin_flash('success', 'Share link created.'),
    ]);
}

function admin_api_share_revoke(string $id): void
{
    admin_guard(true);
    if (!share_revoke((int) $id)) {
        throw new AppError('That share link was already revoked or no longer exists.', 409);
    }
    json_out(200, ['ok' => true, 'flash' => admin_flash('success', 'Share link revoked. It can no longer be opened.')]);
}

function admin_api_shares_clear(): void
{
    admin_guard(true);
    $removed = shares_clear_inactive();
    $message = $removed > 0
        ? 'Removed ' . $removed . ' inactive share ' . ($removed === 1 ? 'link' : 'links') . '.'
        : 'There were no inactive share links to remove.';
    json_out(200, ['ok' => true, 'removed' => $removed, 'flash' => admin_flash('success', $message)]);
}

// ---------------------------------------------------------------------------
// Phones & codes
// ---------------------------------------------------------------------------

/** Everything the QR dialog needs to draw a pairing code. */
function admin_pair_data(int $openPairId, array $phones): array
{
    $addr = advertised_address();
    $data = [
        'name' => (string) setting('server_name', 'Page Snap Server'),
        'pcId' => (string) setting('server_id'),
        'host' => $addr['host'],
        'port' => $addr['port'],
        'loopback' => $addr['loopback'],
        'base' => base_path(),
        'statusUrl' => url('/api/admin/phones/__ID__/status'),
        'open' => $openPairId,
        'phones' => [],
    ];
    foreach ($phones as $phone) {
        $data['phones'][(string) $phone['id']] = [
            'tag' => (string) $phone['tag'],
            'token' => (string) $phone['token'],
            'state' => (string) ($phone['state'] ?? phone_state($phone)),
        ];
    }
    return $data;
}

function admin_phone_row(array $phone): array
{
    $state = phone_state($phone);
    [$badgeClass, $badgeLabel, $dotClass] = phone_badge($state);
    $phone['state'] = $state;
    $phone['badgeClass'] = $badgeClass;
    $phone['badgeLabel'] = $badgeLabel;
    $phone['dotClass'] = $dotClass;
    return $phone;
}

function admin_api_phones(): void
{
    admin_guard(false);
    $phones = array_map('admin_phone_row', phones_all());
    $requested = isset($_GET['pair']) && ctype_digit((string) $_GET['pair']) ? (int) $_GET['pair'] : 0;
    $openPairId = 0;
    foreach ($phones as $phone) {
        if ((int) $phone['id'] === $requested) {
            $openPairId = $requested;
            break;
        }
    }
    $uploadFolder = folder_normalize((string) setting('phone_upload_folder', 'Phone Uploads'));
    json_out(200, [
        'ok' => true,
        'phones' => $phones,
        'pairData' => admin_pair_data($openPairId, $phones),
        'openPairId' => $openPairId,
        'uploadFolder' => $uploadFolder,
        'uploadFolderLabel' => $uploadFolder === '' ? 'Files' : folder_name($uploadFolder),
        'serverName' => (string) setting('server_name', 'Page Snap Server'),
    ]);
}

function admin_api_phone_create(): void
{
    admin_guard(true);
    $in = admin_input();
    $phone = phone_create((string) ($in['tag'] ?? ''));
    json_out(200, [
        'ok' => true,
        'phone' => admin_phone_row($phone + ['file_count' => 0]),
        'pairId' => (int) $phone['id'],
    ]);
}

function admin_api_phone_status(string $id): void
{
    if (!is_admin()) {
        json_out(401, ['ok' => false, 'error' => 'Not signed in.']);
        return;
    }
    $phone = phone_by_id((int) $id);
    if ($phone === null) {
        json_out(404, ['ok' => false, 'error' => 'Phone not found.']);
        return;
    }
    json_out(200, [
        'ok' => true,
        'id' => (int) $phone['id'],
        'state' => phone_state($phone),
        'linked_at' => $phone['linked_at'],
        'last_seen_at' => $phone['last_seen_at'],
    ]);
}

function admin_api_phone_rename(string $id): void
{
    admin_guard(true);
    $phone = phone_by_id((int) $id);
    if ($phone === null) {
        throw new AppError('That phone no longer exists.', 404);
    }
    $in = admin_input();
    $tag = phone_rename((int) $id, (string) ($in['tag'] ?? ''));
    json_out(200, ['ok' => true, 'tag' => $tag, 'flash' => admin_flash('success', 'Phone renamed to “' . $tag . '”. Files it uploaded now show the new tag.')]);
}

function admin_api_phone_revoke(string $id): void
{
    admin_guard(true);
    $phone = phone_by_id((int) $id);
    if ($phone === null) {
        throw new AppError('That phone no longer exists.', 404);
    }
    phone_revoke((int) $id);
    json_out(200, ['ok' => true, 'flash' => admin_flash('success', 'Access revoked for “' . $phone['tag'] . '”. The phone can no longer send until you restore it.')]);
}

function admin_api_phone_restore(string $id): void
{
    admin_guard(true);
    $phone = phone_by_id((int) $id);
    if ($phone === null) {
        throw new AppError('That phone no longer exists.', 404);
    }
    phone_restore((int) $id);
    json_out(200, ['ok' => true, 'flash' => admin_flash('success', 'Restored “' . $phone['tag'] . '”. It can send to the server again.')]);
}

function admin_api_phone_delete(string $id): void
{
    admin_guard(true);
    $phone = phone_by_id((int) $id);
    if ($phone === null) {
        throw new AppError('That phone no longer exists.', 404);
    }
    phone_delete((int) $id);
    json_out(200, ['ok' => true, 'flash' => admin_flash('success', 'Removed “' . $phone['tag'] . '”. Files it uploaded stay in the library.')]);
}

function admin_api_codes(): void
{
    admin_guard(false);
    json_out(200, [
        'ok' => true,
        'codes' => codes_all(300),
        'serverName' => (string) setting('server_name', 'Page Snap Server'),
    ]);
}

function admin_api_code_delete(string $id): void
{
    admin_guard(true);
    code_delete((int) $id);
    json_out(200, ['ok' => true, 'flash' => admin_flash('success', 'Code removed.')]);
}

function admin_api_codes_clear(): void
{
    admin_guard(true);
    $removed = codes_clear();
    $message = $removed > 0
        ? 'Cleared ' . $removed . ' ' . ($removed === 1 ? 'code' : 'codes') . '.'
        : 'There were no codes to clear.';
    json_out(200, ['ok' => true, 'removed' => $removed, 'flash' => admin_flash('success', $message)]);
}

// ---------------------------------------------------------------------------
// Settings & admin account
// ---------------------------------------------------------------------------

function admin_api_settings(): void
{
    admin_guard(false);
    json_out(200, [
        'ok' => true,
        'settings' => [
            'serverName' => (string) setting('server_name', 'Page Snap Server'),
            'publicUrl' => (string) setting('public_url', ''),
            'uploadFolder' => (string) setting('phone_upload_folder', 'Phone Uploads'),
            'serverId' => (string) setting('server_id', ''),
        ],
        'addr' => advertised_address(),
        'dataDir' => (string) config('data_dir'),
        'maxUploadMb' => (int) config('max_upload_mb'),
        'version' => APP_VERSION,
        'stats' => library_stats(),
        'security' => security_check(),
        'adminEmail' => admin_email(),
        'securityFailures' => security_failures(),
    ]);
}

function admin_api_settings_save(): void
{
    admin_guard(true);
    $in = admin_input();

    $name = sanitize_phone_tag((string) ($in['server_name'] ?? ''));
    if ($name === '') {
        throw new AppError('The server name cannot be empty.');
    }
    if (mb_strlen($name) > 60) {
        throw new AppError('Keep the server name under 60 characters.');
    }

    $url = trim((string) ($in['public_url'] ?? ''));
    if ($url !== '') {
        $url = rtrim($url, '/');
        $parts = parse_url($url);
        $valid = is_array($parts)
            && !empty($parts['host'])
            && in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)
            && filter_var($url, FILTER_VALIDATE_URL) !== false
            && !isset($parts['query'])
            && !isset($parts['fragment']);
        if (!$valid) {
            throw new AppError('The public base URL must look like http://192.168.1.5:8080 (no query or #fragment).');
        }
    }

    $folder = folder_normalize((string) ($in['phone_upload_folder'] ?? ''));

    set_setting('server_name', $name);
    set_setting('public_url', $url);
    set_setting('phone_upload_folder', $folder);
    if ($folder !== '') {
        folder_ensure($folder);
    }
    json_out(200, ['ok' => true, 'flash' => admin_flash('success', 'Settings saved.')]);
}

function admin_api_security_run(): void
{
    admin_guard(true);
    $result = security_check(true);
    $exposed = 0;
    $unknown = 0;
    foreach ($result['results'] as $row) {
        if ($row['state'] === 'exposed') {
            $exposed++;
        } elseif ($row['state'] === 'unknown') {
            $unknown++;
        }
    }
    if ($exposed > 0) {
        $flash = admin_flash('error', 'Security check failed: ' . $exposed . ' private ' . ($exposed === 1 ? 'path is' : 'paths are') . ' reachable from the web. See the list under Settings → Security check.');
    } elseif ($unknown > 0) {
        $flash = admin_flash('info', 'Security check could not verify ' . $unknown . ' ' . ($unknown === 1 ? 'path' : 'paths') . '. Open ' . ($unknown === 1 ? 'it' : 'them') . ' in a browser to check manually.');
    } else {
        $flash = admin_flash('success', 'Security check passed: every private path is blocked.');
    }
    json_out(200, ['ok' => true, 'security' => $result, 'securityFailures' => security_failures(), 'flash' => $flash]);
}

function admin_api_account_email(): void
{
    admin_guard(true);
    $in = admin_input();
    $result = verify_password_attempt((string) ($in['current_password'] ?? ''));
    if (!$result['ok']) {
        admin_auth_failure($result);
        return;
    }
    $email = validate_email((string) ($in['email'] ?? ''));
    admin_set_email($email);
    json_out(200, [
        'ok' => true,
        'adminEmail' => $email,
        'emailRequired' => true,
        'flash' => admin_flash('success', 'Admin email updated to ' . $email . '.'),
    ]);
}

function admin_api_account_password(): void
{
    admin_guard(true);
    $in = admin_input();
    $result = verify_password_attempt((string) ($in['current_password'] ?? ''));
    if (!$result['ok']) {
        admin_auth_failure($result);
        return;
    }
    $new = (string) ($in['new_password'] ?? '');
    $confirm = (string) ($in['confirm_password'] ?? '');
    if (strlen($new) < 8) {
        throw new AppError('Use at least 8 characters for the new password.');
    }
    if ($new !== $confirm) {
        throw new AppError('The new passwords do not match.');
    }
    admin_set_password($new);
    $_SESSION['pw_fp'] = password_fingerprint();
    json_out(200, ['ok' => true, 'flash' => admin_flash('success', 'Password updated. Any other signed-in sessions were signed out.')]);
}

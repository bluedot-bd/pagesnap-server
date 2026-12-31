<?php
declare(strict_types=1);

/**
 * Phone API: the Page Snap PC Sync protocol v1 (see pc_app/PROTOCOL.md).
 *
 * The mobile app links by scanning a QR code that carries a `pagesnap-pc`
 * payload. It then calls, with `Authorization: Bearer <phone token>`:
 *
 *   GET  /api/v1/ping    identity + health
 *   POST /api/v1/upload  multipart scan upload (file, scanId, ocr, device,
 *                        folder); a re-sent scanId replaces the stored copy
 *   POST /api/v1/code    scanned barcode/QR text
 *
 * Each phone has its own token, so requests are attributed to that phone's
 * tag. All phones write into the same shared library.
 */

function api_dispatch(string $method, string $path): void
{
    try {
        $phone = api_authenticate();

        switch ($method . ' ' . $path) {
            case 'GET /api/v1/ping':
                api_ping();
                return;
            case 'POST /api/v1/upload':
                api_upload($phone);
                return;
            case 'POST /api/v1/code':
                api_code($phone);
                return;
        }
        api_json(404, ['ok' => false, 'error' => 'Unknown endpoint.']);
    } catch (AppError $e) {
        api_json($e->status, ['ok' => false, 'error' => $e->getMessage()]);
    } catch (Throwable $e) {
        error_log('[pagesnap api] ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
        api_json(500, ['ok' => false, 'error' => 'Internal server error.']);
    }
}

function api_json(int $status, array $payload): void
{
    json_out($status, $payload);
}

/** @return array the phone row, or exits with 401 */
function api_authenticate(): array
{
    $header = (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
    if ($header === '' && function_exists('apache_request_headers')) {
        foreach ((array) apache_request_headers() as $name => $value) {
            if (strtolower((string) $name) === 'authorization') {
                $header = (string) $value;
                break;
            }
        }
    }

    if (!preg_match('/^\s*Bearer\s+(\S+)\s*$/i', $header, $m)) {
        api_unauthorized('Missing bearer token.');
    }
    $phone = phone_by_token($m[1]);
    if ($phone === null || !empty($phone['revoked_at'])) {
        api_unauthorized('Invalid or missing token.');
    }

    phone_touch($phone, (string) ($_SERVER['REMOTE_ADDR'] ?? ''), (string) ($_SERVER['HTTP_USER_AGENT'] ?? ''));
    return $phone;
}

function api_unauthorized(string $error): void
{
    if (!headers_sent()) {
        header('WWW-Authenticate: Bearer');
    }
    api_json(401, ['ok' => false, 'error' => $error]);
    exit;
}

function api_ping(): void
{
    $port = (int) ($_SERVER['SERVER_PORT'] ?? 0);
    if ($port <= 0) {
        $port = (int) (parse_url(base_url(), PHP_URL_PORT) ?: 80);
    }
    api_json(200, [
        'app' => 'pagesnap-pc',
        'v' => 1,
        'pcId' => (string) setting('server_id'),
        'name' => (string) setting('server_name', 'Page Snap Server'),
        'features' => ['scans', 'keys'],
        'port' => $port,
    ]);
}

function api_upload(array $phone): void
{
    $maxBytes = max_upload_bytes();
    $maxMb = (int) config('max_upload_mb');
    $declared = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);

    // Allow a little room for multipart boundaries; the real file size is
    // checked below.
    if ($declared > $maxBytes + 1024 * 1024) {
        throw new AppError("Upload is larger than $maxMb MB.", 413);
    }

    if (!isset($_FILES['file'])) {
        // PHP silently drops the whole body when post_max_size is exceeded.
        if ($declared > 0 && empty($_FILES) && empty($_POST)) {
            throw new AppError('Upload is larger than the server allows (raise post_max_size in php.ini).', 413);
        }
        throw new AppError('The "file" part is missing or empty.', 400);
    }

    $file = $_FILES['file'];
    if (is_array($file['error'])) {
        throw new AppError('Send a single file in the "file" part.', 400);
    }
    $error = (int) $file['error'];
    if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) {
        throw new AppError('Upload is larger than the server allows (raise upload_max_filesize and post_max_size in php.ini).', 413);
    }
    if ($error === UPLOAD_ERR_NO_FILE) {
        throw new AppError('The "file" part is missing or empty.', 400);
    }
    if ($error === UPLOAD_ERR_PARTIAL) {
        throw new AppError('The upload was interrupted. Try again.', 400);
    }
    if ($error !== UPLOAD_ERR_OK) {
        throw new AppError('The file could not be uploaded.', 400);
    }

    $tmp = (string) $file['tmp_name'];
    $size = (int) $file['size'];
    if ($size <= 0 || !is_file($tmp)) {
        throw new AppError('The "file" part is missing or empty.', 400);
    }
    if ($size > $maxBytes) {
        throw new AppError("Upload is larger than $maxMb MB.", 413);
    }

    $original = sanitize_display_name((string) $file['name'], 'scan');
    $ext = file_extension($original);
    if (!is_allowed_extension($ext)) {
        throw new AppError('Unsupported file type' . ($ext !== '' ? ' (.' . $ext . ')' : '') . '.', 415);
    }

    $scanId = trim((string) ($_POST['scanId'] ?? ''));
    if (strlen($scanId) > 200) {
        $scanId = substr($scanId, 0, 200);
    }

    $ocr = (string) ($_POST['ocr'] ?? '');
    $ocr = trim($ocr);
    if (strlen($ocr) > 2000000) {
        $ocr = mb_strcut($ocr, 0, 2000000, 'UTF-8');
    }

    $uploadRoot = folder_normalize((string) setting('phone_upload_folder', 'Phone Uploads'));
    $mobileFolder = folder_normalize((string) ($_POST['folder'] ?? ''));
    // The phone's library folders are mirrored as sub folders of the phone
    // upload folder; scans that are not in a folder land in the folder itself.
    $folder = $mobileFolder === ''
        ? $uploadRoot
        : folder_normalize($uploadRoot === '' ? $mobileFolder : $uploadRoot . '/' . $mobileFolder);

    if ($scanId !== '') {
        $existing = uploads_find($scanId);
        if ($existing !== null) {
            // The phone re-sends a scan after pages, OCR or its folder changed.
            // Replace the stored copy in place; identical re-sends stay no-ops.
            $attrs = ['folder' => $folder];
            if (array_key_exists('ocr', $_POST)) {
                $attrs['ocr_text'] = $ocr;
            }
            $updated = library_update_file((int) $existing['id'], $tmp, $original, $attrs);
            if ($updated === null) {
                api_json(200, ['ok' => true, 'duplicate' => true, 'saved' => $existing['name']]);
                return;
            }
            api_json(200, [
                'ok' => true,
                'updated' => true,
                'saved' => $updated['name'],
                'id' => (int) $updated['id'],
                'folder' => $updated['folder'],
            ]);
            return;
        }
    }

    $row = library_add_file($tmp, $original, [
        'folder' => $folder,
        'source' => 'phone',
        'phone_id' => (int) $phone['id'],
        'phone_tag' => (string) $phone['tag'],
        'ocr_text' => $ocr,
    ]);

    if ($scanId !== '') {
        uploads_add($scanId, (int) $row['id']);
    }

    api_json(201, [
        'ok' => true,
        'saved' => $row['name'],
        'id' => (int) $row['id'],
        'folder' => $row['folder'],
    ]);
}

function api_code(array $phone): void
{
    $raw = (string) file_get_contents('php://input', false, null, 0, 65537);
    if (strlen($raw) > 65536) {
        throw new AppError('The request body is too large.', 413);
    }
    $data = json_decode($raw, true);
    if (!is_array($data)) {
        throw new AppError('Expected a JSON object.', 400);
    }
    $text = $data['text'] ?? null;
    if (!is_string($text) || trim($text) === '') {
        throw new AppError('Missing "text".', 400);
    }
    if (strlen($text) > 8000) {
        throw new AppError('The code text is too long.', 400);
    }
    $format = isset($data['format']) && is_string($data['format'])
        ? substr(trim($data['format']), 0, 40)
        : '';

    // The PC app types a code once; avoid storing the same scan twice when the
    // scanner reports it in consecutive frames.
    $last = code_last_for_phone((int) $phone['id']);
    $nowMs = (int) round(microtime(true) * 1000);
    if ($last !== null && $last['text'] === $text && ($nowMs - (int) $last['received_ms']) < 600) {
        api_json(200, ['ok' => true, 'typed' => false, 'reason' => 'duplicate']);
        return;
    }

    $id = code_add((int) $phone['id'], (string) $phone['tag'], $text, $format);
    api_json(200, [
        'ok' => true,
        'typed' => false,
        'reason' => 'Saved to the server',
        'id' => $id,
    ]);
}

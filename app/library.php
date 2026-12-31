<?php
declare(strict_types=1);

/**
 * The private file library: logical folders + opaque physical files in
 * data/files. Nothing under data/ is web-accessible; files are only streamed
 * through authenticated routes or a valid share link.
 */

function max_upload_bytes(): int
{
    return max(1, (int) config('max_upload_mb')) * 1024 * 1024;
}

function data_files_dir(): string
{
    return rtrim((string) config('data_dir'), '/\\') . DIRECTORY_SEPARATOR . 'files';
}

function allowed_extensions(): array
{
    return [
        'pdf', 'jpg', 'jpeg', 'png', 'webp', 'gif', 'bmp', 'tif', 'tiff', 'heic', 'heif',
        'txt', 'md', 'csv', 'json', 'log', 'rtf',
        'doc', 'docx', 'odt', 'xls', 'xlsx', 'ods', 'ppt', 'pptx', 'odp',
        'zip', '7z', 'rar', 'tar', 'gz',
        'mp3', 'wav', 'm4a', 'ogg', 'flac', 'mp4', 'mov', 'webm', 'mkv',
    ];
}

/** Broad category used for icons, labels and preview decisions. */
function extension_kind(string $ext): string
{
    static $kinds = [
        'pdf' => 'pdf',
        'jpg' => 'image', 'jpeg' => 'image', 'png' => 'image', 'webp' => 'image', 'gif' => 'image',
        'bmp' => 'image', 'tif' => 'image', 'tiff' => 'image', 'heic' => 'image', 'heif' => 'image',
        'txt' => 'text', 'md' => 'text', 'csv' => 'text', 'json' => 'text', 'log' => 'text', 'rtf' => 'text',
        'doc' => 'doc', 'docx' => 'doc', 'odt' => 'doc',
        'xls' => 'sheet', 'xlsx' => 'sheet', 'ods' => 'sheet',
        'ppt' => 'slides', 'pptx' => 'slides', 'odp' => 'slides',
        'zip' => 'archive', '7z' => 'archive', 'rar' => 'archive', 'tar' => 'archive', 'gz' => 'archive',
        'mp3' => 'audio', 'wav' => 'audio', 'm4a' => 'audio', 'ogg' => 'audio', 'flac' => 'audio',
        'mp4' => 'video', 'mov' => 'video', 'webm' => 'video', 'mkv' => 'video',
    ];
    return $kinds[$ext] ?? 'file';
}

function file_extension(string $name): string
{
    $dot = strrpos($name, '.');
    if ($dot === false || $dot === 0 || $dot === strlen($name) - 1) {
        return '';
    }
    $ext = strtolower(substr($name, $dot + 1));
    return preg_match('/^[a-z0-9]{1,8}$/', $ext) ? $ext : '';
}

function is_allowed_extension(string $ext): bool
{
    return $ext !== '' && extension_kind($ext) !== 'file';
}

function kind_label(string $kind): string
{
    static $labels = [
        'pdf' => 'PDF',
        'image' => 'Image',
        'text' => 'Text',
        'doc' => 'Document',
        'sheet' => 'Spreadsheet',
        'slides' => 'Presentation',
        'archive' => 'Archive',
        'audio' => 'Audio',
        'video' => 'Video',
        'file' => 'File',
    ];
    return $labels[$kind] ?? 'File';
}

function kind_icon(string $kind): string
{
    static $icons = [
        'pdf' => 'file-text',
        'image' => 'image',
        'text' => 'file-text',
        'doc' => 'file-text',
        'sheet' => 'table',
        'slides' => 'presentation',
        'archive' => 'archive',
        'audio' => 'music',
        'video' => 'video',
        'file' => 'file',
    ];
    return $icons[$kind] ?? 'file';
}

function detect_mime(string $path): string
{
    if (class_exists('finfo')) {
        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mime = @$finfo->file($path);
        if (is_string($mime) && $mime !== '') {
            return strtolower(trim($mime));
        }
    }
    return 'application/octet-stream';
}

/** Content-Type we are willing to send back for a stored file. */
function response_mime(array $file): string
{
    $ext = (string) ($file['ext'] ?? file_extension((string) $file['name']));
    switch (extension_kind($ext)) {
        case 'pdf':
            return 'application/pdf';
        case 'text':
            return 'text/plain; charset=utf-8';
        case 'image':
            $map = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp', 'gif' => 'image/gif', 'bmp' => 'image/bmp'];
            return $map[$ext] ?? 'application/octet-stream';
        case 'audio':
            $map = ['mp3' => 'audio/mpeg', 'wav' => 'audio/wav', 'm4a' => 'audio/mp4', 'ogg' => 'audio/ogg', 'flac' => 'audio/flac'];
            return $map[$ext] ?? 'application/octet-stream';
        case 'video':
            $map = ['mp4' => 'video/mp4', 'webm' => 'video/webm', 'mov' => 'video/quicktime'];
            return $map[$ext] ?? 'application/octet-stream';
    }
    return 'application/octet-stream';
}

/** How (if at all) a file can be previewed inside the browser. */
function preview_mode(array $file): string
{
    $ext = (string) ($file['ext'] ?? file_extension((string) $file['name']));
    switch (extension_kind($ext)) {
        case 'pdf':
            return 'pdf';
        case 'text':
            return $ext === 'rtf' ? 'none' : 'text';
        case 'image':
            return in_array($ext, ['jpg', 'jpeg', 'png', 'webp', 'gif', 'bmp'], true) ? 'image' : 'none';
        case 'audio':
            return in_array($ext, ['mp3', 'wav', 'm4a', 'ogg'], true) ? 'audio' : 'none';
        case 'video':
            return in_array($ext, ['mp4', 'webm'], true) ? 'video' : 'none';
    }
    return 'none';
}

/** Strip paths, control characters and characters Windows rejects. */
function sanitize_display_name(string $name, string $fallback = 'file'): string
{
    $name = str_replace('\\', '/', $name);
    $pos = strrpos($name, '/');
    if ($pos !== false) {
        $name = substr($name, $pos + 1);
    }
    $name = preg_replace('/[\x00-\x1F\x7F]+/u', '', $name) ?? '';
    $name = str_replace(['/', '\\', ':', '*', '?', '"', '<', '>', '|'], '-', $name);
    $name = trim($name, " \t.");
    if ($name === '') {
        $name = $fallback;
    }
    if (mb_strlen($name) > 140) {
        $ext = '';
        $dot = strrpos($name, '.');
        if ($dot !== false && strlen($name) - $dot <= 12) {
            $ext = substr($name, $dot);
        }
        $name = rtrim(mb_substr($name, 0, 140 - mb_strlen($ext)), " .") . $ext;
    }
    return $name;
}

// ---------------------------------------------------------------------------
// Folders (logical paths like "Invoices" or "Invoices/2026")
// ---------------------------------------------------------------------------

function folder_normalize(string $path): string
{
    $path = str_replace('\\', '/', $path);
    $parts = [];
    foreach (explode('/', $path) as $seg) {
        $seg = preg_replace('/[\x00-\x1F\x7F]+/u', '', $seg) ?? '';
        $seg = trim($seg, " \t.");
        if ($seg === '' || $seg === '.' || $seg === '..') {
            continue;
        }
        if (mb_strlen($seg) > 80) {
            $seg = mb_substr($seg, 0, 80);
        }
        $parts[] = $seg;
    }
    return implode('/', $parts);
}

function folder_name(string $path): string
{
    $pos = strrpos($path, '/');
    return $pos === false ? $path : substr($path, $pos + 1);
}

function folder_parent(string $path): string
{
    $pos = strrpos($path, '/');
    return $pos === false ? '' : substr($path, 0, $pos);
}

/** @return string[] */
function folders_all(): array
{
    return db()->query('SELECT path FROM folders ORDER BY path COLLATE NOCASE')->fetchAll(PDO::FETCH_COLUMN);
}

function folder_exists(string $path): bool
{
    if ($path === '') {
        return true;
    }
    $stmt = db()->prepare('SELECT 1 FROM folders WHERE path = ?');
    $stmt->execute([$path]);
    return $stmt->fetchColumn() !== false;
}

/** Create the folder and every missing parent. */
function folder_ensure(string $path): void
{
    $path = folder_normalize($path);
    if ($path === '') {
        return;
    }
    $stmt = db()->prepare('INSERT OR IGNORE INTO folders (path, created_at) VALUES (?, ?)');
    $now = now_utc();
    $current = '';
    foreach (explode('/', $path) as $segment) {
        $current = $current === '' ? $segment : $current . '/' . $segment;
        $stmt->execute([$current, $now]);
    }
}

function folder_create(string $parent, string $name): string
{
    $parent = folder_normalize($parent);
    $name = preg_replace('/[\x00-\x1F\x7F]+/u', '', $name) ?? '';
    $name = trim($name, " \t.");
    if ($name === '' || $name === '.' || $name === '..') {
        throw new AppError('Enter a folder name.');
    }
    if (preg_match('#[\\\\/:*?"<>|]#', $name)) {
        throw new AppError('Folder names cannot contain \\ / : * ? " < > |');
    }
    if (mb_strlen($name) > 80) {
        throw new AppError('Folder names are limited to 80 characters.');
    }
    if ($parent !== '' && !folder_exists($parent)) {
        throw new AppError('The parent folder no longer exists.', 404);
    }
    $path = $parent === '' ? $name : $parent . '/' . $name;
    if (folder_exists($path)) {
        throw new AppError('A folder with that name already exists here.');
    }
    folder_ensure($path);
    return $path;
}

function folder_delete(string $path): void
{
    $path = folder_normalize($path);
    if ($path === '') {
        throw new AppError('The root folder cannot be deleted.');
    }
    if (!folder_exists($path)) {
        throw new AppError('Folder not found.', 404);
    }
    $pdo = db();
    $liked = like_escape($path) . '/%';
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM files WHERE folder = ? OR folder LIKE ? ESCAPE '\\'");
    $stmt->execute([$path, $liked]);
    if ((int) $stmt->fetchColumn() > 0) {
        throw new AppError('This folder still contains files. Move or delete them first.');
    }
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM folders WHERE path LIKE ? ESCAPE '\\'");
    $stmt->execute([$liked]);
    if ((int) $stmt->fetchColumn() > 0) {
        throw new AppError('This folder has subfolders. Delete them first.');
    }
    $pdo->prepare('DELETE FROM folders WHERE path = ?')->execute([$path]);
}

/** Direct child folders of $parent. @return string[] */
function folders_children(string $parent): array
{
    $prefix = $parent === '' ? '' : $parent . '/';
    $out = [];
    foreach (folders_all() as $path) {
        if ($prefix !== '' && !str_starts_with($path, $prefix)) {
            continue;
        }
        $rest = substr($path, strlen($prefix));
        if ($rest === '' || str_contains($rest, '/')) {
            continue;
        }
        $out[] = $path;
    }
    return $out;
}

/** @return array<string,int> direct file count per folder */
function folder_file_counts(): array
{
    $counts = [];
    foreach (db()->query('SELECT folder, COUNT(*) AS n FROM files GROUP BY folder') as $row) {
        $counts[(string) $row['folder']] = (int) $row['n'];
    }
    return $counts;
}

// ---------------------------------------------------------------------------
// Files
// ---------------------------------------------------------------------------

function file_by_id(int $id): ?array
{
    $stmt = db()->prepare('SELECT f.*, COALESCE(p.tag, f.phone_tag) AS tag
        FROM files f LEFT JOIN phones p ON p.id = f.phone_id WHERE f.id = ?');
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    return $row === false ? null : $row;
}

/**
 * List files. With a search term the whole library is searched by file name
 * and phone tag; otherwise only $folder is listed. A phone id narrows either.
 *
 * @return array{items: array<int,array>, total: int}
 */
function files_list(array $opts = []): array
{
    $q = trim((string) ($opts['q'] ?? ''));
    $folder = folder_normalize((string) ($opts['folder'] ?? ''));
    $phoneId = isset($opts['phone_id']) ? (int) $opts['phone_id'] : 0;
    $limit = max(1, (int) ($opts['limit'] ?? 50));
    $offset = max(0, (int) ($opts['offset'] ?? 0));

    $where = [];
    $params = [];
    if ($q !== '') {
        // Search looks across the whole library.
        $like = '%' . like_escape($q) . '%';
        $where[] = "(f.name LIKE ? ESCAPE '\\' OR COALESCE(p.tag, f.phone_tag, '') LIKE ? ESCAPE '\\')";
        $params[] = $like;
        $params[] = $like;
    } elseif ($phoneId <= 0) {
        $where[] = 'f.folder = ?';
        $params[] = $folder;
    }
    // A phone filter lists everything that phone uploaded, whatever the folder.
    if ($phoneId > 0) {
        $where[] = 'f.phone_id = ?';
        $params[] = $phoneId;
    }
    $base = 'FROM files f LEFT JOIN phones p ON p.id = f.phone_id WHERE ' . implode(' AND ', $where);

    $count = db()->prepare("SELECT COUNT(*) $base");
    $count->execute($params);
    $total = (int) $count->fetchColumn();

    $sql = "SELECT f.id, f.folder, f.name, f.mime, f.ext, f.size, f.source, f.phone_id, f.phone_tag,
                   f.created_at, f.updated_at, COALESCE(p.tag, f.phone_tag) AS tag
            $base ORDER BY f.created_at DESC, f.id DESC LIMIT $limit OFFSET $offset";
    $stmt = db()->prepare($sql);
    $stmt->execute($params);

    return ['items' => $stmt->fetchAll(), 'total' => $total];
}

/** A name that does not collide inside $folder: "scan.pdf", "scan (2).pdf", ... */
function unique_file_name(string $folder, string $name, ?int $excludeId = null): string
{
    $name = sanitize_display_name($name, 'file');
    $dot = strrpos($name, '.');
    $base = $name;
    $ext = '';
    if ($dot !== false && $dot > 0) {
        $base = substr($name, 0, $dot);
        $ext = substr($name, $dot);
    }
    $stmt = db()->prepare('SELECT COUNT(*) FROM files WHERE folder = ? AND name = ? AND id != ?');
    $candidate = $name;
    $i = 2;
    while (true) {
        $stmt->execute([$folder, $candidate, $excludeId ?? 0]);
        if ((int) $stmt->fetchColumn() === 0) {
            return $candidate;
        }
        $candidate = $base . ' (' . $i . ')' . $ext;
        $i++;
    }
}

/**
 * Move an uploaded temp file into the library and record it.
 * Used by both the web uploader and the phone API.
 */
function library_add_file(string $tmpPath, string $originalName, array $attrs = []): array
{
    $originalName = sanitize_display_name($originalName, 'file');
    $ext = file_extension($originalName);
    if (!is_allowed_extension($ext)) {
        throw new AppError('Unsupported file type' . ($ext !== '' ? ' (.' . $ext . ')' : '') . '.', 415);
    }
    $folder = folder_normalize((string) ($attrs['folder'] ?? ''));
    if ($folder !== '') {
        folder_ensure($folder);
    }

    $stored = random_token(12) . '.' . $ext;
    $dest = data_files_dir() . DIRECTORY_SEPARATOR . $stored;
    $moved = is_uploaded_file($tmpPath) ? @move_uploaded_file($tmpPath, $dest) : @rename($tmpPath, $dest);
    if (!$moved) {
        throw new AppError('The server could not store the uploaded file.', 500);
    }
    @chmod($dest, 0640);

    $size = (int) @filesize($dest);
    $mime = detect_mime($dest);
    $sha = @hash_file('sha256', $dest) ?: null;
    $name = unique_file_name($folder, $originalName);
    $now = now_utc();

    $ocr = $attrs['ocr_text'] ?? null;
    if (is_string($ocr)) {
        $ocr = trim($ocr);
        if ($ocr === '') {
            $ocr = null;
        }
    }

    $pdo = db();
    try {
        $stmt = $pdo->prepare('INSERT INTO files
            (folder, name, stored_name, mime, ext, size, sha256, source, phone_id, phone_tag, ocr_text, created_at, updated_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        $stmt->execute([
            $folder,
            $name,
            $stored,
            $mime,
            $ext,
            $size,
            $sha,
            (string) ($attrs['source'] ?? 'web'),
            isset($attrs['phone_id']) ? (int) $attrs['phone_id'] : null,
            $attrs['phone_tag'] ?? null,
            $ocr,
            $now,
            $now,
        ]);
        $id = (int) $pdo->lastInsertId();
    } catch (Throwable $e) {
        @unlink($dest);
        throw $e;
    }

    return (array) file_by_id($id);
}

/**
 * Update an existing library file in place with freshly sent content, a new
 * folder and/or OCR text. The file keeps its id, so share links and the
 * phone's upload mapping keep working after a re-sent (edited) scan.
 *
 * Returns the updated row, or null when nothing actually changed.
 */
function library_update_file(int $id, string $tmpPath, string $originalName, array $attrs = []): ?array
{
    $file = file_by_id($id);
    if ($file === null) {
        return null;
    }
    $originalName = sanitize_display_name($originalName, 'file');
    $ext = file_extension($originalName);
    if (!is_allowed_extension($ext)) {
        throw new AppError('Unsupported file type' . ($ext !== '' ? ' (.' . $ext . ')' : '') . '.', 415);
    }
    $folder = array_key_exists('folder', $attrs)
        ? folder_normalize((string) $attrs['folder'])
        : (string) $file['folder'];

    $oldPath = data_files_dir() . DIRECTORY_SEPARATOR . $file['stored_name'];
    $incomingSha = @hash_file('sha256', $tmpPath) ?: null;
    $contentSame = $incomingSha !== null
        && is_file($oldPath)
        && hash_equals((string) ($file['sha256'] ?? ''), $incomingSha);

    $currentOcr = (string) ($file['ocr_text'] ?? '');
    if ($currentOcr === '') {
        $currentOcr = null;
    }
    $ocr = $currentOcr;
    if (array_key_exists('ocr_text', $attrs)) {
        $ocr = trim((string) $attrs['ocr_text']);
        if ($ocr === '') {
            $ocr = null;
        }
    }

    if ($contentSame && $folder === (string) $file['folder'] && $ocr === $currentOcr) {
        return null;
    }

    $newStored = null;
    $dest = null;
    if ($folder !== '' && $folder !== (string) $file['folder'] && !folder_exists($folder)) {
        folder_ensure($folder);
    }
    if (!$contentSame) {
        $stored = random_token(12) . '.' . $ext;
        $dest = data_files_dir() . DIRECTORY_SEPARATOR . $stored;
        $moved = is_uploaded_file($tmpPath) ? @move_uploaded_file($tmpPath, $dest) : @rename($tmpPath, $dest);
        if (!$moved) {
            throw new AppError('The server could not store the uploaded file.', 500);
        }
        @chmod($dest, 0640);
        $newStored = $stored;
    }

    $name = unique_file_name($folder, $originalName, $id);
    $now = now_utc();
    $pdo = db();
    try {
        if ($newStored !== null) {
            $size = (int) @filesize((string) $dest);
            $mime = detect_mime((string) $dest);
            $sha = @hash_file('sha256', (string) $dest) ?: null;
            $pdo->prepare('UPDATE files SET folder = ?, name = ?, stored_name = ?, mime = ?, ext = ?, size = ?, sha256 = ?, ocr_text = ?, updated_at = ? WHERE id = ?')
                ->execute([$folder, $name, $newStored, $mime, $ext, $size, $sha, $ocr, $now, $id]);
        } else {
            $pdo->prepare('UPDATE files SET folder = ?, name = ?, ocr_text = ?, updated_at = ? WHERE id = ?')
                ->execute([$folder, $name, $ocr, $now, $id]);
        }
    } catch (Throwable $e) {
        if ($dest !== null) {
            @unlink($dest);
        }
        throw $e;
    }
    if ($newStored !== null && is_file($oldPath)) {
        @unlink($oldPath);
    }
    return (array) file_by_id($id);
}

function files_delete(int $id): bool
{
    $file = file_by_id($id);
    if ($file === null) {
        return false;
    }
    db()->prepare('DELETE FROM files WHERE id = ?')->execute([$id]);
    $path = data_files_dir() . DIRECTORY_SEPARATOR . $file['stored_name'];
    if (is_file($path)) {
        @unlink($path);
    }
    return true;
}

/** @return string the stored display name (deduplicated in its folder) */
function files_rename(int $id, string $newName): string
{
    $file = file_by_id($id);
    if ($file === null) {
        throw new AppError('File not found.', 404);
    }
    $name = sanitize_display_name($newName, '');
    if ($name === '') {
        throw new AppError('Enter a file name.');
    }
    $name = unique_file_name((string) $file['folder'], $name, $id);
    db()->prepare('UPDATE files SET name = ?, updated_at = ? WHERE id = ?')->execute([$name, now_utc(), $id]);
    return $name;
}

function files_move(int $id, string $folder): array
{
    $file = file_by_id($id);
    if ($file === null) {
        throw new AppError('File not found.', 404);
    }
    $target = folder_normalize($folder);
    if ($target !== '' && !folder_exists($target)) {
        throw new AppError('The destination folder does not exist.', 404);
    }
    if ($target === (string) $file['folder']) {
        return $file;
    }
    $name = unique_file_name($target, (string) $file['name'], $id);
    db()->prepare('UPDATE files SET folder = ?, name = ?, updated_at = ? WHERE id = ?')
        ->execute([$target, $name, now_utc(), $id]);
    return (array) file_by_id($id);
}

function read_text_preview(array $file, int $maxBytes = 200000): string
{
    $path = data_files_dir() . DIRECTORY_SEPARATOR . $file['stored_name'];
    if (!is_file($path)) {
        return '';
    }
    $data = (string) @file_get_contents($path, false, null, 0, $maxBytes);
    if (!mb_check_encoding($data, 'UTF-8')) {
        $data = mb_convert_encoding($data, 'UTF-8', 'Windows-1252');
    }
    return $data;
}

/** Stream a stored file to the client. */
function stream_file(array $file, string $disposition = 'attachment', ?string $downloadName = null): void
{
    $path = data_files_dir() . DIRECTORY_SEPARATOR . $file['stored_name'];
    if (!is_file($path)) {
        throw new AppError('The file is missing from the server storage.', 404);
    }
    $name = $downloadName ?? (string) $file['name'];
    $ascii = preg_replace('/[^\x20-\x7E]/', '_', $name) ?: 'file';
    $ascii = str_replace(['"', '\\', ';'], '_', $ascii);

    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    if (!headers_sent()) {
        // Inline previews are embedded in our own pages, so drop the
        // frame-blocking headers set for HTML responses first.
        header_remove('X-Frame-Options');
        header_remove('Content-Security-Policy');
        header_remove('Referrer-Policy');
        http_response_code(200);
        header('Content-Type: ' . response_mime($file));
        header('Content-Length: ' . (string) filesize($path));
        header('Content-Disposition: ' . $disposition . '; filename="' . $ascii . '"; filename*=UTF-8\'\'' . rawurlencode($name));
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: private, no-store');
        header('Referrer-Policy: no-referrer');
    }
    readfile($path);
    exit;
}

/** @return array{files:int, bytes:int, folders:int} */
function library_stats(): array
{
    $pdo = db();
    return [
        'files' => (int) $pdo->query('SELECT COUNT(*) FROM files')->fetchColumn(),
        'bytes' => (int) $pdo->query('SELECT COALESCE(SUM(size), 0) FROM files')->fetchColumn(),
        'folders' => (int) $pdo->query('SELECT COUNT(*) FROM folders')->fetchColumn(),
    ];
}

// ---------------------------------------------------------------------------
// Scan id dedupe (phone uploads)
// ---------------------------------------------------------------------------

function uploads_find(string $scanId): ?array
{
    $stmt = db()->prepare('SELECT f.id, f.name FROM uploads u JOIN files f ON f.id = u.file_id WHERE u.scan_id = ?');
    $stmt->execute([$scanId]);
    $row = $stmt->fetch();
    return $row === false ? null : $row;
}

function uploads_add(string $scanId, int $fileId): void
{
    db()->prepare('INSERT OR REPLACE INTO uploads (scan_id, file_id, created_at) VALUES (?, ?, ?)')
        ->execute([$scanId, $fileId, now_utc()]);
}

<?php
declare(strict_types=1);

/**
 * Private, expiring share links. A share is the only way to reach a file
 * without an admin session.
 */

const SHARE_MIN_TTL = 60;
const SHARE_MAX_TTL = 366 * 86400;

function share_create(int $fileId, int $ttlSeconds, ?int $maxDownloads = null, string $note = ''): array
{
    if (file_by_id($fileId) === null) {
        throw new AppError('File not found.', 404);
    }
    if ($ttlSeconds < SHARE_MIN_TTL || $ttlSeconds > SHARE_MAX_TTL) {
        throw new AppError('Choose an expiry between 1 minute and 1 year.');
    }
    if ($maxDownloads !== null && ($maxDownloads < 1 || $maxDownloads > 100000)) {
        throw new AppError('The download limit must be between 1 and 100000, or left empty.');
    }
    $note = trim(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $note) ?? '');
    if (mb_strlen($note) > 120) {
        throw new AppError('Keep the note under 120 characters.');
    }

    $token = random_token(16);
    $stmt = db()->prepare('INSERT INTO shares (token, file_id, note, created_at, expires_at, max_downloads)
        VALUES (?, ?, ?, ?, ?, ?)');
    $stmt->execute([
        $token,
        $fileId,
        $note === '' ? null : $note,
        now_utc(),
        gmdate('Y-m-d H:i:s', time() + $ttlSeconds),
        $maxDownloads,
    ]);
    return (array) share_by_id((int) db()->lastInsertId());
}

function share_by_id(int $id): ?array
{
    $stmt = db()->prepare('SELECT s.*, f.name AS file_name, f.folder AS file_folder, f.ext AS file_ext,
            f.mime AS file_mime, f.size AS file_size
        FROM shares s JOIN files f ON f.id = s.file_id WHERE s.id = ?');
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    return $row === false ? null : $row;
}

function share_by_token(string $token): ?array
{
    $stmt = db()->prepare('SELECT * FROM shares WHERE token = ?');
    $stmt->execute([$token]);
    $row = $stmt->fetch();
    return $row === false ? null : $row;
}

function shares_all(): array
{
    return db()->query('SELECT s.*, f.name AS file_name, f.folder AS file_folder, f.ext AS file_ext,
            f.mime AS file_mime, f.size AS file_size
        FROM shares s JOIN files f ON f.id = s.file_id
        ORDER BY s.created_at DESC, s.id DESC')->fetchAll();
}

function shares_for_file(int $fileId): array
{
    $stmt = db()->prepare('SELECT s.*, f.name AS file_name, f.folder AS file_folder, f.ext AS file_ext,
            f.mime AS file_mime, f.size AS file_size
        FROM shares s JOIN files f ON f.id = s.file_id
        WHERE s.file_id = ? ORDER BY s.created_at DESC, s.id DESC');
    $stmt->execute([$fileId]);
    return $stmt->fetchAll();
}

function share_state(array $share, ?int $now = null): string
{
    $now = $now ?? time();
    if (!empty($share['revoked_at'])) {
        return 'revoked';
    }
    if (to_ts((string) $share['expires_at']) <= $now) {
        return 'expired';
    }
    if ($share['max_downloads'] !== null && (int) $share['download_count'] >= (int) $share['max_downloads']) {
        return 'exhausted';
    }
    return 'active';
}

/** @return array{0:string,1:string} badge class + label for a share state */
function share_badge(string $state): array
{
    switch ($state) {
        case 'active':
            return ['badge-success', 'Active'];
        case 'expired':
            return ['badge-muted', 'Expired'];
        case 'revoked':
            return ['badge-destructive', 'Revoked'];
        case 'exhausted':
            return ['badge-warning', 'Limit reached'];
    }
    return ['badge-muted', ucfirst($state)];
}

function share_revoke(int $id): bool
{
    $stmt = db()->prepare('UPDATE shares SET revoked_at = ? WHERE id = ? AND revoked_at IS NULL');
    $stmt->execute([now_utc(), $id]);
    return $stmt->rowCount() > 0;
}

/**
 * Atomically check that a share can still be used and count one download.
 * Returns false when the link is expired, revoked or out of downloads.
 */
function share_claim_download(array $share): bool
{
    $now = now_utc();
    $stmt = db()->prepare('UPDATE shares
        SET download_count = download_count + 1, last_download_at = ?
        WHERE id = ? AND revoked_at IS NULL AND expires_at > ?
          AND (max_downloads IS NULL OR download_count < max_downloads)');
    $stmt->execute([$now, (int) $share['id'], $now]);
    return $stmt->rowCount() === 1;
}

/** Delete shares that can never be used again. Returns how many were removed. */
function shares_clear_inactive(): int
{
    $stmt = db()->prepare('DELETE FROM shares
        WHERE revoked_at IS NOT NULL OR expires_at <= ?
           OR (max_downloads IS NOT NULL AND download_count >= max_downloads)');
    $stmt->execute([now_utc()]);
    return $stmt->rowCount();
}

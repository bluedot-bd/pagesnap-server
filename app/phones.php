<?php
declare(strict_types=1);

/**
 * Linked phones and the codes they send.
 *
 * Every phone is its own pairing record (tag + secret token) so uploads can be
 * attributed to it. All phones share the same library: there is no per-phone
 * data separation, a phone tag is only a label.
 */

function sanitize_phone_tag(string $tag): string
{
    $tag = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $tag) ?? '';
    $tag = preg_replace('/\s+/u', ' ', $tag) ?? '';
    return trim($tag);
}

function phone_create(string $tag): array
{
    $tag = sanitize_phone_tag($tag);
    if ($tag === '') {
        throw new AppError('Give this phone a tag, for example "Office phone".');
    }
    if (mb_strlen($tag) > 60) {
        throw new AppError('Keep the tag under 60 characters.');
    }
    db()->prepare('INSERT INTO phones (tag, token, created_at) VALUES (?, ?, ?)')
        ->execute([$tag, random_token(16), now_utc()]);
    return (array) phone_by_id((int) db()->lastInsertId());
}

function phone_by_id(int $id): ?array
{
    $stmt = db()->prepare('SELECT * FROM phones WHERE id = ?');
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    return $row === false ? null : $row;
}

function phone_by_token(string $token): ?array
{
    $stmt = db()->prepare('SELECT * FROM phones WHERE token = ?');
    $stmt->execute([$token]);
    $row = $stmt->fetch();
    if ($row === false || !hash_equals((string) $row['token'], $token)) {
        return null;
    }
    return $row;
}

/** Record that a phone just talked to the API (and mark the pairing as linked). */
function phone_touch(array $phone, string $ip, string $userAgent): void
{
    $now = now_utc();
    db()->prepare('UPDATE phones
        SET linked_at = COALESCE(linked_at, ?), last_seen_at = ?, last_ip = ?, user_agent = ?
        WHERE id = ?')
        ->execute([$now, $now, substr($ip, 0, 64), substr($userAgent, 0, 255), (int) $phone['id']]);
}

function phone_state(array $phone): string
{
    if (!empty($phone['revoked_at'])) {
        return 'revoked';
    }
    return !empty($phone['linked_at']) ? 'linked' : 'pending';
}

/** @return array{0:string,1:string,2:string} badge class, label, dot class */
function phone_badge(string $state): array
{
    switch ($state) {
        case 'linked':
            return ['badge-success', 'Linked', 'dot-success'];
        case 'pending':
            return ['badge-warning', 'Waiting for scan', 'dot-warning'];
        case 'revoked':
            return ['badge-destructive', 'Revoked', 'dot-muted'];
    }
    return ['badge-muted', ucfirst($state), 'dot-muted'];
}

function phone_rename(int $id, string $tag): string
{
    $tag = sanitize_phone_tag($tag);
    if ($tag === '') {
        throw new AppError('Give this phone a tag, for example "Office phone".');
    }
    if (mb_strlen($tag) > 60) {
        throw new AppError('Keep the tag under 60 characters.');
    }
    $pdo = db();
    $pdo->prepare('UPDATE phones SET tag = ? WHERE id = ?')->execute([$tag, $id]);
    // Keep the tag copies on files and codes in sync so old uploads show the
    // new tag too — even after the phone is later removed.
    $pdo->prepare('UPDATE files SET phone_tag = ? WHERE phone_id = ?')->execute([$tag, $id]);
    $pdo->prepare('UPDATE codes SET phone_tag = ? WHERE phone_id = ?')->execute([$tag, $id]);
    return $tag;
}

function phone_revoke(int $id): void
{
    db()->prepare('UPDATE phones SET revoked_at = ? WHERE id = ? AND revoked_at IS NULL')
        ->execute([now_utc(), $id]);
}

function phone_restore(int $id): void
{
    db()->prepare('UPDATE phones SET revoked_at = NULL WHERE id = ?')->execute([$id]);
}

function phone_delete(int $id): void
{
    db()->prepare('DELETE FROM phones WHERE id = ?')->execute([$id]);
}

/** All phones with their upload counts, active first. */
function phones_all(): array
{
    return db()->query('SELECT p.*, (SELECT COUNT(*) FROM files f WHERE f.phone_id = p.id) AS file_count
        FROM phones p
        ORDER BY (p.revoked_at IS NULL) DESC, COALESCE(p.linked_at, p.created_at) DESC, p.id DESC')->fetchAll();
}

// ---------------------------------------------------------------------------
// Codes scanned on linked phones (POST /api/v1/code)
// ---------------------------------------------------------------------------

function code_add(int $phoneId, ?string $phoneTag, string $text, string $format): int
{
    $stmt = db()->prepare('INSERT INTO codes (phone_id, phone_tag, text, format, received_at, received_ms)
        VALUES (?, ?, ?, ?, ?, ?)');
    $stmt->execute([
        $phoneId,
        $phoneTag,
        $text,
        $format !== '' ? $format : null,
        now_utc(),
        (int) round(microtime(true) * 1000),
    ]);
    return (int) db()->lastInsertId();
}

function code_last_for_phone(int $phoneId): ?array
{
    $stmt = db()->prepare('SELECT text, received_ms FROM codes WHERE phone_id = ? ORDER BY id DESC LIMIT 1');
    $stmt->execute([$phoneId]);
    $row = $stmt->fetch();
    return $row === false ? null : $row;
}

function codes_all(int $limit = 300): array
{
    $limit = max(1, $limit);
    return db()->query("SELECT c.*, COALESCE(p.tag, c.phone_tag) AS tag
        FROM codes c LEFT JOIN phones p ON p.id = c.phone_id
        ORDER BY c.id DESC LIMIT $limit")->fetchAll();
}

function code_delete(int $id): void
{
    db()->prepare('DELETE FROM codes WHERE id = ?')->execute([$id]);
}

function codes_clear(): int
{
    return db()->exec('DELETE FROM codes');
}

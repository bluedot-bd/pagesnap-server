<?php
declare(strict_types=1);

/**
 * SQLite connection, schema and settings helpers.
 */
function db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }
    $path = rtrim((string) config('data_dir'), '/\\') . DIRECTORY_SEPARATOR . 'database.sqlite';
    $pdo = new PDO('sqlite:' . $path, null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    $pdo->exec('PRAGMA journal_mode = WAL');
    $pdo->exec('PRAGMA foreign_keys = ON');
    $pdo->exec('PRAGMA busy_timeout = 5000');
    db_migrate($pdo);
    db_seed($pdo);
    return $pdo;
}

function db_migrate(PDO $pdo): void
{
    $version = 0;
    try {
        $version = (int) ($pdo->query("SELECT value FROM settings WHERE key = 'schema_version'")->fetchColumn() ?: 0);
    } catch (Throwable $e) {
        $version = 0;
    }
    if ($version < 1) {
    $pdo->exec('BEGIN IMMEDIATE');
    try {
        $pdo->exec('CREATE TABLE IF NOT EXISTS settings (key TEXT PRIMARY KEY, value TEXT NOT NULL)');

        $pdo->exec('CREATE TABLE IF NOT EXISTS folders (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            path TEXT NOT NULL UNIQUE,
            created_at TEXT NOT NULL
        )');

        $pdo->exec('CREATE TABLE IF NOT EXISTS phones (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            tag TEXT NOT NULL,
            token TEXT NOT NULL UNIQUE,
            created_at TEXT NOT NULL,
            linked_at TEXT,
            last_seen_at TEXT,
            last_ip TEXT,
            user_agent TEXT,
            revoked_at TEXT
        )');

        $pdo->exec('CREATE TABLE IF NOT EXISTS files (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            folder TEXT NOT NULL DEFAULT \'\',
            name TEXT NOT NULL,
            stored_name TEXT NOT NULL UNIQUE,
            mime TEXT NOT NULL DEFAULT \'application/octet-stream\',
            ext TEXT NOT NULL DEFAULT \'\',
            size INTEGER NOT NULL DEFAULT 0,
            sha256 TEXT,
            source TEXT NOT NULL DEFAULT \'web\',
            phone_id INTEGER REFERENCES phones(id) ON DELETE SET NULL,
            phone_tag TEXT,
            ocr_text TEXT,
            created_at TEXT NOT NULL,
            updated_at TEXT NOT NULL
        )');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_files_folder ON files(folder)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_files_phone ON files(phone_id)');

        // Maps a phone-side scan id to the file it became, so a re-sent scan is
        // not stored twice. Deleting the file clears the mapping (cascade).
        $pdo->exec('CREATE TABLE IF NOT EXISTS uploads (
            scan_id TEXT PRIMARY KEY,
            file_id INTEGER NOT NULL REFERENCES files(id) ON DELETE CASCADE,
            created_at TEXT NOT NULL
        )');

        $pdo->exec('CREATE TABLE IF NOT EXISTS shares (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            token TEXT NOT NULL UNIQUE,
            file_id INTEGER NOT NULL REFERENCES files(id) ON DELETE CASCADE,
            note TEXT,
            created_at TEXT NOT NULL,
            expires_at TEXT NOT NULL,
            max_downloads INTEGER,
            download_count INTEGER NOT NULL DEFAULT 0,
            last_download_at TEXT,
            revoked_at TEXT
        )');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_shares_file ON shares(file_id)');

        $pdo->exec('CREATE TABLE IF NOT EXISTS codes (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            phone_id INTEGER REFERENCES phones(id) ON DELETE SET NULL,
            phone_tag TEXT,
            text TEXT NOT NULL,
            format TEXT,
            received_at TEXT NOT NULL,
            received_ms INTEGER NOT NULL DEFAULT 0
        )');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_codes_received ON codes(received_at)');

        $stmt = $pdo->prepare("INSERT INTO settings (key, value) VALUES ('schema_version', '1')
            ON CONFLICT(key) DO UPDATE SET value = excluded.value");
        $stmt->execute();
        $pdo->exec('COMMIT');
    } catch (Throwable $e) {
        $pdo->exec('ROLLBACK');
        throw $e;
    }
    }

    if ($version < 2) {
        // v2: persistent brute-force guard for admin sign-in and password checks.
        $pdo->exec('BEGIN IMMEDIATE');
        try {
            $pdo->exec('CREATE TABLE IF NOT EXISTS auth_throttle (
                key TEXT PRIMARY KEY,
                failures INTEGER NOT NULL DEFAULT 0,
                first_failed_at INTEGER NOT NULL,
                last_failed_at INTEGER NOT NULL,
                locked_until INTEGER NOT NULL DEFAULT 0
            )');
            $pdo->exec("INSERT INTO settings (key, value) VALUES ('schema_version', '2')
                ON CONFLICT(key) DO UPDATE SET value = excluded.value");
            $pdo->exec('COMMIT');
        } catch (Throwable $e) {
            $pdo->exec('ROLLBACK');
            throw $e;
        }
    }
}

function db_seed(PDO $pdo): void
{
    $defaults = [
        'server_id' => uuid_v4(),
        'server_name' => 'Page Snap Server',
        'public_url' => '',
        'phone_upload_folder' => 'Phone Uploads',
        'installed_at' => now_utc(),
    ];
    $insert = $pdo->prepare('INSERT OR IGNORE INTO settings (key, value) VALUES (?, ?)');
    foreach ($defaults as $key => $value) {
        $insert->execute([$key, $value]);
    }
}

function &settings_cache(): array
{
    static $cache = [];
    return $cache;
}

function setting(string $key, ?string $default = null): ?string
{
    $cache = &settings_cache();
    if (!array_key_exists($key, $cache)) {
        $stmt = db()->prepare('SELECT value FROM settings WHERE key = ?');
        $stmt->execute([$key]);
        $value = $stmt->fetchColumn();
        $cache[$key] = $value === false ? null : (string) $value;
    }
    return $cache[$key] ?? $default;
}

function set_setting(string $key, string $value): void
{
    $stmt = db()->prepare('INSERT INTO settings (key, value) VALUES (?, ?)
        ON CONFLICT(key) DO UPDATE SET value = excluded.value');
    $stmt->execute([$key, $value]);
    $cache = &settings_cache();
    $cache[$key] = $value;
}

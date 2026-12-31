<?php
declare(strict_types=1);

/**
 * Single-admin authentication: email + password, protected by a persistent
 * brute-force guard.
 *
 * The admin email and password hash live in the settings table; sessions are
 * PHP's native sessions with an HttpOnly cookie. Failed sign-ins are counted
 * server-side per client IP and per admin account, so clearing cookies or
 * switching IPs does not reset them, and repeated failures trigger an
 * exponential lockout (30 s, doubling, up to 1 hour). Successful sign-in (or a
 * successful password check) clears the counters.
 *
 * Installations created before admin emails existed keep working with the
 * password alone until an email is set in Settings.
 */

const AUTH_WINDOW = 900;          // failures older than 15 minutes are forgotten
const AUTH_FREE_ATTEMPTS = 5;     // wrong tries allowed before the first lockout
const AUTH_LOCK_BASE = 30;        // first lockout in seconds; doubles with each further miss
const AUTH_LOCK_MAX = 3600;       // lockouts never exceed one hour

function admin_exists(): bool
{
    return (string) setting('admin_password_hash', '') !== '';
}

function admin_email(): string
{
    return trim((string) setting('admin_email', ''));
}

/** Trim, lowercase and validate an email address; throws AppError when invalid. */
function validate_email(string $raw): string
{
    $email = mb_strtolower(trim($raw));
    if ($email === '' || strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        throw new AppError('Enter a valid email address.');
    }
    return $email;
}

/** Email as typed at sign-in: normalised but never rejected (wrong input just fails the match). */
function email_input(string $raw): string
{
    return mb_strtolower(trim($raw));
}

function admin_create(string $email, string $password): void
{
    set_setting('admin_email', validate_email($email));
    admin_set_password($password);
}

function admin_set_password(string $password): void
{
    set_setting('admin_password_hash', password_hash($password, PASSWORD_DEFAULT));
}

function admin_set_email(string $email): void
{
    set_setting('admin_email', validate_email($email));
}

/** Ties a session to the current password so changing it signs other sessions out. */
function password_fingerprint(): string
{
    return substr(hash('sha256', (string) setting('admin_password_hash', '')), 0, 16);
}

function is_admin(): bool
{
    if (empty($_SESSION['admin'])) {
        return false;
    }
    $fp = (string) ($_SESSION['pw_fp'] ?? '');
    return $fp !== '' && admin_exists() && hash_equals(password_fingerprint(), $fp);
}

function mark_admin_session(): void
{
    session_regenerate_id(true);
    $_SESSION['admin'] = true;
    $_SESSION['pw_fp'] = password_fingerprint();
}

function logout_admin(): void
{
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'], (bool) $params['secure'], (bool) $params['httponly']);
    }
    session_destroy();
}

// ---------------------------------------------------------------------------
// Brute-force guard
// ---------------------------------------------------------------------------

function auth_client_ip(): string
{
    $ip = trim((string) ($_SERVER['REMOTE_ADDR'] ?? ''));
    return $ip !== '' ? substr($ip, 0, 64) : 'unknown';
}

/** Throttle buckets a failed attempt counts against: this client and the admin account. */
function auth_throttle_keys(): array
{
    return ['ip:' . auth_client_ip(), 'account:admin'];
}

function auth_lock_message(int $seconds): string
{
    if ($seconds >= 120) {
        return 'Too many sign-in attempts. Try again in ' . (int) ceil($seconds / 60) . ' minutes.';
    }
    return 'Too many sign-in attempts. Try again in ' . max(1, $seconds) . ' seconds.';
}

/** @return array{locked:bool, retry_after:int} */
function auth_throttle_status(array $keys): array
{
    $until = 0;
    $stmt = db()->prepare('SELECT locked_until FROM auth_throttle WHERE key = ?');
    foreach ($keys as $key) {
        $stmt->execute([$key]);
        $until = max($until, (int) ($stmt->fetchColumn() ?: 0));
    }
    $now = time();
    return ['locked' => $until > $now, 'retry_after' => max(0, $until - $now)];
}

/** Record one failure. Returns the lockout length in seconds (0 = not locked yet). */
function auth_throttle_fail(array $keys): int
{
    $pdo = db();
    $now = time();
    $select = $pdo->prepare('SELECT failures, first_failed_at, locked_until FROM auth_throttle WHERE key = ?');
    $save = $pdo->prepare('INSERT INTO auth_throttle (key, failures, first_failed_at, last_failed_at, locked_until)
        VALUES (?, ?, ?, ?, ?)
        ON CONFLICT(key) DO UPDATE SET failures = excluded.failures, first_failed_at = excluded.first_failed_at,
            last_failed_at = excluded.last_failed_at, locked_until = excluded.locked_until');
    $lock = 0;
    foreach ($keys as $key) {
        $select->execute([$key]);
        $row = $select->fetch();
        $failures = 0;
        $first = $now;
        if (is_array($row)) {
            $failures = (int) $row['failures'];
            $first = (int) $row['first_failed_at'];
            // Once the window has passed and an old lock has expired, start over.
            if ($now - $first > AUTH_WINDOW && (int) $row['locked_until'] <= $now) {
                $failures = 0;
                $first = $now;
            }
        }
        $failures++;
        $until = 0;
        if ($failures >= AUTH_FREE_ATTEMPTS) {
            // 5th failure: 30 s, then 60 s, 120 s ... capped at one hour.
            $seconds = (int) min(AUTH_LOCK_MAX, AUTH_LOCK_BASE * (2 ** min(20, $failures - AUTH_FREE_ATTEMPTS)));
            $until = $now + $seconds;
            $lock = max($lock, $seconds);
        }
        $save->execute([$key, $failures, $first, $now, $until]);
    }
    // Housekeeping: forget buckets that have been quiet for a day.
    $pdo->prepare('DELETE FROM auth_throttle WHERE last_failed_at < ? AND locked_until < ?')->execute([$now - 86400, $now]);
    return $lock;
}

function auth_throttle_clear(array $keys): void
{
    $stmt = db()->prepare('DELETE FROM auth_throttle WHERE key = ?');
    foreach ($keys as $key) {
        $stmt->execute([$key]);
    }
}

/**
 * Check a password against the admin hash with the throttle applied.
 * $identityOk is false when the submitted email does not match the account;
 * the password is still verified so response time does not reveal which part
 * was wrong.
 *
 * @return array{ok:bool, error?:string, retry_after?:int, locked?:bool}
 */
function auth_attempt(string $password, bool $identityOk, string $wrongMessage): array
{
    $keys = auth_throttle_keys();
    $status = auth_throttle_status($keys);
    if ($status['locked']) {
        return ['ok' => false, 'locked' => true, 'error' => auth_lock_message($status['retry_after']), 'retry_after' => $status['retry_after']];
    }

    $hash = (string) setting('admin_password_hash', '');
    $passwordOk = $hash !== '' && password_verify($password, $hash);
    if ($identityOk && $passwordOk) {
        auth_throttle_clear($keys);
        return ['ok' => true];
    }

    usleep(250000);
    $lock = auth_throttle_fail($keys);
    if ($lock > 0) {
        return ['ok' => false, 'locked' => true, 'error' => auth_lock_message($lock), 'retry_after' => $lock];
    }
    return ['ok' => false, 'error' => $wrongMessage, 'retry_after' => 0];
}

/**
 * Try to sign in with email + password. On legacy installs without an admin
 * email only the password is checked.
 *
 * @return array{ok:bool, error?:string, retry_after?:int, locked?:bool}
 */
function login_attempt(string $email, string $password): array
{
    $expected = admin_email();
    $identityOk = $expected === '' || hash_equals($expected, email_input($email));
    $wrong = $expected !== '' ? 'Incorrect email or password.' : 'Incorrect password.';
    $result = auth_attempt($password, $identityOk, $wrong);
    if ($result['ok']) {
        mark_admin_session();
    }
    return $result;
}

/** Re-check the signed-in admin's password (email / password changes) with the same guard. */
function verify_password_attempt(string $password): array
{
    return auth_attempt($password, true, 'The current password is incorrect.');
}

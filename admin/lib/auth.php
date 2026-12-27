<?php
/**
 * Admin auth: session, current user, CSRF token.
 * Sessions start only when the admin cookie is present, so anonymous visitors
 * never get a session (and pages stay cacheable for them).
 */

require_once __DIR__ . '/throttle.php';

const VE_ADMIN_SESSION = 've_admin';

// Never show PHP errors to visitors on a live site (whatever the host's default is).
if (empty(ve_config()['debug'])) {
    ini_set('display_errors', '0');
}

/** Headers for the admin's own pages: no caching, no framing by other sites (clickjacking). */
function ve_admin_headers(): void
{
    header('Cache-Control: no-store, private');
    header('X-Frame-Options: SAMEORIGIN');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: same-origin');
}

/** Ties a session to the current password: changing the password logs out every other session. */
function ve_admin_session_key(?string $passwordHash): string
{
    return hash('sha256', 'session:' . $passwordHash);
}

function ve_admin_is_https(): bool
{
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
}

/** Start the admin session. Without $force it only resumes an existing one. */
function ve_admin_session(bool $force = false): bool
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return true;
    }
    if (!$force && empty($_COOKIE[VE_ADMIN_SESSION])) {
        return false;
    }
    session_name(VE_ADMIN_SESSION);
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => ve_base_url() . '/',
        'httponly' => true,
        'secure'   => ve_admin_is_https(),
        'samesite' => 'Lax',
    ]);
    ini_set('session.use_strict_mode', '1');
    session_start();
    return true;
}

function ve_admin_user(): ?array
{
    static $user = false;
    if ($user !== false) {
        return $user;
    }
    $user = null;
    if (ve_admin_session() && !empty($_SESSION['ve_uid'])) {
        $row = q('SELECT id, email, password_hash FROM users WHERE id = ?', [(int) $_SESSION['ve_uid']])->fetch();
        if ($row && hash_equals(ve_admin_session_key($row['password_hash']), (string) ($_SESSION['ve_key'] ?? ''))) {
            $user = ['id' => $row['id'], 'email' => $row['email']];
        }
    }
    return $user;
}

/** Checks the password and starts the session. The caller asks ve_login_attempt() first. */
function ve_admin_login(string $email, string $password): ?array
{
    $row = q('SELECT id, email, password_hash FROM users WHERE email = ?', [trim($email)])->fetch();
    $known = $row && $row['password_hash'];
    // Unknown account: do the same work on an existing hash (never accepted), so the
    // response time does not reveal which emails have an account.
    $hash = $known ? $row['password_hash'] : (string) q('SELECT password_hash FROM users WHERE password_hash IS NOT NULL ORDER BY id LIMIT 1')->fetchColumn();
    if (!password_verify($password, $hash) || !$known) {
        return null;
    }
    if (password_needs_rehash($hash, PASSWORD_DEFAULT)) {
        $hash = password_hash($password, PASSWORD_DEFAULT);
        q('UPDATE users SET password_hash = ? WHERE id = ?', [$hash, $row['id']]);
    }
    ve_login_clear($email);
    ve_admin_session(true);
    session_regenerate_id(true);
    $_SESSION = ['ve_uid' => (int) $row['id'], 've_key' => ve_admin_session_key($hash)];
    q('UPDATE users SET last_login_at = CURRENT_TIMESTAMP WHERE id = ?', [$row['id']]);
    return ['id' => (int) $row['id'], 'email' => $row['email']];
}

function ve_admin_logout(): void
{
    if (!ve_admin_session()) {
        return;
    }
    $_SESSION = [];
    $p = session_get_cookie_params();
    setcookie(session_name(), '', [
        'expires' => time() - 3600, 'path' => $p['path'], 'secure' => $p['secure'],
        'httponly' => true, 'samesite' => 'Lax',
    ]);
    session_destroy();
}

function ve_admin_csrf(): string
{
    ve_admin_session(true);
    if (empty($_SESSION['ve_csrf'])) {
        $_SESSION['ve_csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['ve_csrf'];
}

function ve_admin_csrf_ok(?string $token): bool
{
    return ve_admin_session() && !empty($_SESSION['ve_csrf']) && is_string($token)
        && hash_equals($_SESSION['ve_csrf'], $token);
}

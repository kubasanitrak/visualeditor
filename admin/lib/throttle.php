<?php
/**
 * Login rate limit. Failed logins are counted per visitor address and per
 * account in login_attempts; over the limit, the password is not even checked.
 *
 * The attempt is recorded before the password check and removed on success, so
 * many parallel requests cannot slip past the count. Attempts refused by the
 * limit are not counted: waiting always helps.
 *
 * Before migration 005 has run (new code just uploaded, Update page not used
 * yet) there is no limit: the owner must be able to log in to run the update.
 */

/** bucket kind => [failures allowed, within this many minutes] */
const VE_LOGIN_LIMITS = [
    'ip'      => [10, 15],  // one visitor guessing
    'account' => [100, 60], // many addresses guessing one account
];

/**
 * The address the limit counts by: REMOTE_ADDR only (forwarded headers can be
 * faked by the visitor). IPv6 counts per /64, the block one connection gets.
 */
function ve_login_ip(): string
{
    $bin = @inet_pton((string) ($_SERVER['REMOTE_ADDR'] ?? ''));
    if ($bin === false) return 'unknown';
    if (strlen($bin) === 16) {
        if (str_starts_with($bin, str_repeat("\0", 10) . "\xff\xff")) return inet_ntop(substr($bin, 12)); // ::ffff:1.2.3.4
        return bin2hex(substr($bin, 0, 8)) . '/64';
    }
    return inet_ntop($bin);
}

/** Limit kind => bucket hash for this visitor and account. */
function ve_login_buckets(string $email): array
{
    return [
        'ip'      => hash('sha256', 'ip:' . ve_login_ip()),
        'account' => hash('sha256', 'account:' . mb_strtolower(trim($email))),
    ];
}

/**
 * Record an attempt. Returns 0 when the password may be checked, else the
 * number of seconds to wait.
 */
function ve_login_attempt(string $email): int
{
    try {
        q('DELETE FROM login_attempts WHERE created_at < NOW() - INTERVAL 1 DAY');
        $wait = 0;
        $ids = [];
        foreach (ve_login_buckets($email) as $kind => $bucket) {
            [$max, $minutes] = VE_LOGIN_LIMITS[$kind];
            q('INSERT INTO login_attempts (bucket) VALUES (?)', [$bucket]);
            $ids[] = $id = (int) db()->lastInsertId();
            // The attempt that has to grow old before another one is allowed.
            $left = q('SELECT TIMESTAMPDIFF(SECOND, NOW(), created_at + INTERVAL ' . $minutes . ' MINUTE) FROM login_attempts
                WHERE bucket = ? AND id < ? AND created_at > NOW() - INTERVAL ' . $minutes . ' MINUTE
                ORDER BY id DESC LIMIT 1 OFFSET ' . ($max - 1), [$bucket, $id])->fetchColumn();
            if ($left !== false) $wait = max($wait, 1, (int) $left);
        }
        if ($wait) {
            q('DELETE FROM login_attempts WHERE id IN (?, ?)', $ids);
        }
        return $wait;
    } catch (PDOException $ex) {
        if ($ex->getCode() === '42S02') return 0; // table not created yet, see above
        throw $ex;
    }
}

/** A correct login clears the count for this visitor and account. */
function ve_login_clear(string $email): void
{
    try {
        q('DELETE FROM login_attempts WHERE bucket IN (?, ?)', array_values(ve_login_buckets($email)));
    } catch (PDOException $ex) {
        if ($ex->getCode() !== '42S02') throw $ex;
    }
}

-- 005: failed logins, counted to slow down password guessing (admin/lib/throttle.php).
-- bucket = SHA-256 of "ip:..." or "account:...", so no addresses or typed emails are stored.
-- Rows older than a day are deleted by the login itself.

CREATE TABLE IF NOT EXISTS login_attempts (
    id         BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    bucket     CHAR(64) NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_login_attempts_bucket (bucket, created_at),
    KEY idx_login_attempts_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

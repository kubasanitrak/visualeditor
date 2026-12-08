<?php
/**
 * Migrations runner. Applies every admin/migrations/NNN_*.sql file that has not
 * been applied yet, in order, and records it in schema_migrations.
 *
 * Browser: http://localhost:8888/visualeditor/admin/install.php  (localhost only)
 * CLI:     php admin/install.php
 */

require dirname(__DIR__) . '/site/lib/db.php';

$isCli = PHP_SAPI === 'cli';
if (!$isCli) {
    $ip = $_SERVER['REMOTE_ADDR'] ?? '';
    if (!in_array($ip, ['127.0.0.1', '::1'], true)) {
        http_response_code(403);
        exit('Installer is available on localhost only.');
    }
    header('Content-Type: text/plain; charset=utf-8');
}

function out(string $line): void
{
    echo $line . PHP_EOL;
}

try {
    $pdo = db();
} catch (PDOException $ex) {
    out('Cannot connect to the database: ' . $ex->getMessage());
    out('Check config/config.php (host, port, name, user, pass) and that MAMP MySQL is running.');
    exit(1);
}

require __DIR__ . '/lib/migrate.php';

out('Admin core ' . VE_CORE_VERSION);
$applied = ve_migrations_applied();
foreach (ve_migrations_all() as $name) {
    if (in_array($name, $applied, true)) {
        out("skip  $name (already applied)");
    }
}
$result = ve_migrations_run('out');
if ($result['failed']) {
    out('Fix the migration and run the installer again. Already applied migrations stay applied.');
    exit(1);
}
$ran = count($result['applied']);
out($ran ? "Done. $ran migration(s) applied." : 'Database is up to date.');
foreach (ve_migrations_status()['unknown'] as $name) {
    out("note  $name is applied but not in admin/migrations/: this database was updated by newer code.");
}

// First admin account from config (email + password hash). Never overwrites an existing user.
$admin = ve_config()['admin'] ?? null;
if (!empty($admin['email']) && !empty($admin['password_hash'])) {
    $exists = q('SELECT id FROM users WHERE email = ?', [$admin['email']])->fetchColumn();
    if ($exists) {
        out("Admin account {$admin['email']} already exists.");
    } elseif (!password_get_info($admin['password_hash'])['algo']) {
        out('Admin not created: config admin.password_hash is not a valid password_hash() value.');
    } else {
        q('INSERT INTO users (email, password_hash) VALUES (?, ?)', [$admin['email'], $admin['password_hash']]);
        out("Admin account {$admin['email']} created.");
    }
} else {
    out('No admin account in config/config.php (admin.email + admin.password_hash). Skipped.');
}

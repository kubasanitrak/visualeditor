<?php
/**
 * Update page for a logged-in owner (live or local): after new admin code is
 * uploaded, it shows the code version against the one recorded in the
 * database, backs the database up to config/backups/ and runs the pending
 * migrations. The CLI / localhost installer (install.php) does the same
 * without the backup and also creates the first admin account.
 */

require dirname(__DIR__) . '/site/lib/render.php';
require __DIR__ . '/lib/auth.php';
require __DIR__ . '/lib/migrate.php';
require __DIR__ . '/lib/dbdump.php';

const VE_UPDATE_BACKUPS_KEEP = 5;

$self = ve_url('admin/update.php');
if (!ve_admin_user()) {
    header('Location: ' . ve_url('admin/login.php') . '?next=' . rawurlencode($self));
    exit;
}
header('Cache-Control: no-store, private');
header('X-Robots-Tag: noindex');

$backupDir = dirname(__DIR__) . '/config/backups';
$log = [];
$error = '';
$backup = null;
$ran = false;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!ve_admin_csrf_ok($_POST['csrf'] ?? null)) {
        $error = 'Your session expired. Reload the page and try again.';
    } else {
        @set_time_limit(300);
        $skipBackup = !empty($_POST['skip_backup']);
        if (!$skipBackup) {
            $name = preg_replace('/[^A-Za-z0-9_-]/', '', (string) (ve_config()['db']['name'] ?? 'site'));
            $file = "$backupDir/$name-before-" . VE_CORE_VERSION . '-' . date('Ymd-His') . '.sql.gz';
            try {
                ve_dump_file($file, ['users' => true, 'note' => 'Backup before updating to admin core ' . VE_CORE_VERSION]);
                $backup = basename($file);
                // Keep the newest few; older backups only fill up the hosting.
                $old = glob("$backupDir/*-before-*.sql.gz") ?: [];
                usort($old, fn($a, $b) => filemtime($b) <=> filemtime($a));
                foreach (array_slice($old, VE_UPDATE_BACKUPS_KEEP) as $f) {
                    @unlink($f);
                }
            } catch (Throwable $ex) {
                $error = 'The backup could not be written, so nothing was changed. '
                       . 'Make config/ writable for PHP, or take a backup in phpMyAdmin (Export) and tick "I have my own backup".';
            }
        }
        if (!$error) {
            $result = ve_migrations_run(function (string $line) use (&$log) { $log[] = $line; });
            $ran = true;
            if ($result['failed']) {
                $error = "Migration {$result['failed']} failed; the ones before it stay applied. "
                       . 'Restore the backup in phpMyAdmin if the site misbehaves, and report the message below.';
            }
        }
    }
}

$status = ve_migrations_status();
$dbVersion = ve_core_db_version();
$state = ve_core_state();
$csrf = ve_admin_csrf();
session_write_close();
$home = ve_base_url() . '/';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>Update</title>
    <link rel="stylesheet" href="<?= e(ve_url('admin/assets/editor.css')) ?>">
</head>
<body class="ve-admin-login-page">
<form class="ve-admin-ui ve-admin-login ve-admin-update" method="post" action="">
    <h1>Update</h1>

    <dl class="ve-admin-update-versions">
        <dt>Editor code</dt><dd><?= e(VE_CORE_VERSION) ?></dd>
        <dt>Database</dt><dd><?= e($dbVersion ?? 'not recorded yet') ?></dd>
    </dl>

    <?php if ($error): ?><p class="ve-admin-error" role="alert"><?= e($error) ?></p><?php endif; ?>

    <?php if ($ran && !$error): ?>
        <p class="ve-admin-update-ok" role="status">
            <?= $log ? 'Updated: ' . count(array_filter($log, fn($l) => str_starts_with($l, 'apply'))) . ' database change(s) applied.' : 'Done: the database was already up to date.' ?>
            <?php if ($backup): ?><br><span class="ve-admin-muted">Backup: config/backups/<?= e($backup) ?></span><?php endif; ?>
        </p>
    <?php endif; ?>

    <?php if ($log): ?><pre class="ve-admin-update-log"><?= e(implode("\n", $log)) ?></pre><?php endif; ?>

    <?php if ($state === 'newer-db'): ?>
        <p class="ve-admin-error">The database was updated by newer editor code than the files on this server
        <?php if ($status['unknown']): ?>(it has <?= e(implode(', ', $status['unknown'])) ?>)<?php endif; ?>.
        Older files were probably uploaded over newer ones: upload the newer <code>admin/</code> folder again. Nothing to do here.</p>
    <?php elseif ($state === 'update'): ?>
        <?php if ($status['pending']): ?>
            <p>New database changes to apply:</p>
            <ul class="ve-admin-update-list"><?php foreach ($status['pending'] as $m): ?><li><code><?= e($m) ?></code></li><?php endforeach; ?></ul>
        <?php else: ?>
            <p>No database changes, only the version is recorded.</p>
        <?php endif; ?>
        <p class="ve-admin-muted">A backup of the database is saved in <code>config/backups/</code> first (the <?= VE_UPDATE_BACKUPS_KEEP ?> newest are kept).</p>
        <?php if ($error && !$ran): ?>
            <label class="ve-admin-check"><input type="checkbox" name="skip_backup" value="1"> I have my own backup</label>
        <?php endif; ?>
        <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
        <button type="submit" class="ve-admin-btn ve-admin-btn-primary">Back up and update</button>
    <?php elseif (!$ran): ?>
        <p class="ve-admin-update-ok">Everything is up to date.</p>
    <?php endif; ?>

    <a class="ve-admin-muted" href="<?= e($home) ?>">Back to the site</a>
</form>
</body>
</html>

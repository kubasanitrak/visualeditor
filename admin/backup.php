<?php
/**
 * Backups page for a logged-in owner: download the whole site's content
 * (database + uploads) as one zip, and the database backups the editor saves
 * on the server by itself. See admin/lib/backup.php.
 */

require dirname(__DIR__) . '/site/lib/render.php';
require __DIR__ . '/lib/auth.php';
require __DIR__ . '/lib/backup.php';

$self = ve_url('admin/backup.php');
if (!ve_admin_user()) {
    header('Location: ' . ve_url('admin/login.php') . '?next=' . rawurlencode($self));
    exit;
}
ve_admin_headers();
header('X-Robots-Tag: noindex');

$error = '';
$csrf = ve_admin_csrf();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!ve_admin_csrf_ok($_POST['csrf'] ?? null)) {
        $error = 'Your session expired. Reload the page and try again.';
    } else {
        session_write_close(); // a long download must not block the editor
        if (isset($_POST['file'])) {
            // One saved database backup: only a name from the list.
            foreach (ve_backup_files() as $file) {
                if (basename($file) !== $_POST['file']) continue;
                while (ob_get_level()) ob_end_clean();
                header('Content-Type: application/gzip');
                header('Content-Disposition: attachment; filename="' . basename($file) . '"');
                header('Content-Length: ' . filesize($file));
                readfile($file);
                exit;
            }
            $error = 'That backup is no longer on the server.';
        } else {
            try {
                if (ve_backup_stream()) {
                    q('INSERT INTO settings (`key`, `value`) VALUES (?, ?) ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)',
                        ['backup', json_encode(['downloaded_at' => gmdate('c')])]);
                }
                exit;
            } catch (Throwable $ex) {
                error_log('[visualeditor] backup: ' . $ex);
                if (headers_sent()) exit;
                $error = $ex instanceof RuntimeException && !$ex instanceof PDOException ? $ex->getMessage() : 'The backup could not be made. Please try again.';
            }
        }
    }
}
if (session_status() === PHP_SESSION_ACTIVE) session_write_close();

$uploads = ve_backup_uploads();
$size = array_sum(array_map(fn($f) => (int) @filesize($f), $uploads));
$saved = ve_backup_files();
$last = strtotime((string) (ve_settings()['backup']['downloaded_at'] ?? '')) ?: null;
$ago = function (int $t): string {
    $days = (int) floor((strtotime('today') - strtotime(date('Y-m-d', $t))) / 86400 + 0.5);
    return $days <= 0 ? 'today' : ($days === 1 ? 'yesterday' : "$days days ago");
};
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>Backups</title>
    <link rel="stylesheet" href="<?= e(ve_url('admin/assets/editor.css') . '?v=' . filemtime(__DIR__ . '/assets/editor.css')) ?>">
</head>
<body class="ve-admin-login-page">
<main class="ve-admin-ui ve-admin-login ve-admin-update">
    <h1>Backups</h1>
    <?php if ($error): ?><p class="ve-admin-error" role="alert"><?= e($error) ?></p><?php endif; ?>

    <p>One file with all your content: pages, texts, settings and <?= count($uploads) ?> uploaded files
       (about <?= e(ve_backup_size($size)) ?>). Keep it on your computer, and keep it private: it also holds the login accounts.</p>
    <p class="ve-admin-muted">Last download: <?= $last ? e(date('j M Y', $last) . ' (' . $ago($last) . ')') : 'never' ?></p>
    <form method="post" action="">
        <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
        <button type="submit" class="ve-admin-btn ve-admin-btn-primary">Download full backup</button>
    </form>

    <hr class="ve-admin-rule">
    <h2>Saved on the server</h2>
    <p class="ve-admin-muted">Before the first change of each day the editor saves the database (texts and settings, not the uploaded files).
       The newest <?= VE_BACKUP_KEEP['daily'] ?> are kept, plus <?= VE_BACKUP_KEEP['before'] ?> from before updates.</p>
    <?php if (!ve_backup_writable()): ?>
        <p class="ve-admin-error">These backups cannot be saved now: PHP cannot write into <code>config/</code>. Make that folder writable in your FTP program.</p>
    <?php endif; ?>
    <?php if ($saved): ?>
        <form method="post" action="">
            <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
            <ul class="ve-admin-backups">
                <?php foreach ($saved as $file): $daily = str_contains(basename($file), '-daily-'); ?>
                    <li><span><time datetime="<?= gmdate('c', filemtime($file)) ?>"><?= e(gmdate('j M Y, H:i', filemtime($file))) ?> UTC</time>
                        <small class="ve-admin-muted"><?= $daily ? 'daily' : 'before an update' ?>, <?= e(ve_backup_size(filesize($file))) ?></small></span>
                        <button type="submit" class="ve-admin-btn" name="file" value="<?= e(basename($file)) ?>" aria-label="Download the backup of <?= e(gmdate('j M Y, H:i', filemtime($file))) ?> UTC">Download</button></li>
                <?php endforeach; ?>
            </ul>
        </form>
    <?php else: ?>
        <p>None yet.</p>
    <?php endif; ?>

    <a class="ve-admin-muted" href="<?= e(ve_base_url() . '/') ?>">Back to the site</a>
</main>
<script>
// Times in the visitor's own time zone (the server's is often UTC).
document.querySelectorAll('time').forEach(t => {
    t.textContent = new Date(t.dateTime).toLocaleString('en-GB', { day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' });
});
</script>
</body>
</html>

<?php
/**
 * Backups.
 *
 * On the server: database backups (.sql.gz, admin accounts included) in
 * config/backups/, which the web cannot read. One is made before the first
 * change of each day (ve_backup_daily(), called by the API) and one before
 * every core update (admin/update.php). The newest few of each kind are kept.
 *
 * Off the server: ve_backup_stream() sends one zip with the database and the
 * uploads folder. It is written straight to the browser: no temporary copy on
 * the hosting, no zip extension needed.
 */

require_once __DIR__ . '/dbdump.php';

/** kind => how many are kept */
const VE_BACKUP_KEEP = ['daily' => 14, 'before' => 5];
/** Plain zip (without zip64) stops at 4 GB and 65535 files. */
const VE_BACKUP_MAX_BYTES = 0xFFFFFFFF;
const VE_BACKUP_MAX_FILES = 65000;

function ve_backup_dir(): string
{
    return dirname(__DIR__, 2) . '/config/backups';
}

/** Saved database backups of one kind (or all), newest first. */
function ve_backup_files(?string $kind = null): array
{
    $files = preg_grep('/-' . ($kind ?? '(daily|before)') . '-[^\/]*$/', glob(ve_backup_dir() . '/*.sql.gz') ?: []);
    usort($files, fn($a, $b) => [filemtime($b), $b] <=> [filemtime($a), $a]);
    return $files;
}

/**
 * Save a database backup on the server and drop the oldest of its kind.
 * $label goes into the file name after the kind. Returns the file name; throws when it cannot be written.
 */
function ve_backup_save(string $kind, string $label, string $note): string
{
    $db = preg_replace('/[^A-Za-z0-9_]/', '', (string) (ve_config()['db']['name'] ?? '')) ?: 'site';
    // The random part keeps the address unguessable should a server ignore config/.htaccess.
    $name = "$db-$kind-$label-" . bin2hex(random_bytes(6)) . '.sql.gz';
    // Written under another name first, so an interrupted backup never looks like a finished one.
    $tmp = ve_backup_dir() . '/unfinished-' . bin2hex(random_bytes(6)) . '.gz';
    ve_dump_file($tmp, ['users' => true, 'note' => $note]);
    if (!@rename($tmp, ve_backup_dir() . "/$name")) {
        @unlink($tmp);
        throw new RuntimeException("Cannot write $name");
    }
    foreach (array_slice(ve_backup_files($kind), VE_BACKUP_KEEP[$kind]) as $old) {
        @unlink($old);
    }
    return $name;
}

/** The day's automatic backup, before its first change. A failure never stops the editor. */
function ve_backup_daily(): void
{
    $day = date('Ymd');
    if (glob(ve_backup_dir() . "/*-daily-$day-*.sql.gz")) return;
    try {
        ve_backup_save('daily', $day, 'Automatic backup before the first change of ' . date('Y-m-d'));
    } catch (Throwable $ex) {
        error_log('[visualeditor] daily backup failed: ' . $ex->getMessage());
    }
}

/** Can PHP save backups on this server? */
function ve_backup_writable(): bool
{
    $dir = ve_backup_dir();
    return is_dir($dir) ? is_writable($dir) : is_writable(dirname($dir));
}

/** Files of the uploads folder: path in the zip => file on disk. Links are not followed. */
function ve_backup_uploads(): array
{
    $root = dirname(__DIR__, 2) . '/uploads';
    if (!is_dir($root)) return [];
    $out = [];
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::LEAVES_ONLY, RecursiveIteratorIterator::CATCH_GET_CHILD);
    foreach ($it as $f) {
        if ($f->isLink() || !$f->isFile() || $f->getFilename() === '.DS_Store') continue;
        $out['uploads/' . str_replace('\\', '/', substr($f->getPathname(), strlen($root) + 1))] = $f->getPathname();
    }
    ksort($out);
    return $out;
}

const VE_BACKUP_README = <<<'TXT'
Backup of a Visual Editor site

database.sql   the whole database, admin accounts included (passwords only as
               hashes). Keep this file private.
uploads/       images, videos, fonts and the logo.

Not included: config/config.php (it holds the database password) and the
site's code.

To restore:
1. Database: in phpMyAdmin choose the site's database, open Import and pick
   database.sql. It replaces the current content.
   On a developer's machine: php admin/tools/db.php import database.sql
2. Files: upload the uploads folder over the one on the server by FTP.
3. Log in. If the editor bar shows Update, run it.

More: docs/howto.md, "Backups".
TXT;

/**
 * Send the full backup as a zip download. Everything that can fail (dump,
 * unreadable files, too large) is checked before the first byte: throws
 * RuntimeException then. Returns true when the browser took it all.
 */
function ve_backup_stream(): bool
{
    @set_time_limit(0);
    $dump = fopen('php://temp', 'w+b');
    ve_dump_write($dump, ['users' => true, 'note' => 'Full backup, ' . date('Y-m-d H:i')]);
    $readme = fopen('php://temp', 'w+b');
    fwrite($readme, VE_BACKUP_README . "\n");

    // name => [stream or path, size, modified]
    $entries = [
        'README.txt'   => [$readme, fstat($readme)['size'], time()],
        'database.sql' => [$dump, fstat($dump)['size'], time()],
    ];
    foreach (ve_backup_uploads() as $name => $path) {
        if (!is_readable($path)) throw new RuntimeException("PHP cannot read $name.");
        $entries[$name] = [$path, (int) filesize($path), (int) filemtime($path)];
    }
    $total = 22;
    foreach ($entries as $name => [, $size]) $total += 30 + 46 + 2 * strlen($name) + $size;
    if ($total > VE_BACKUP_MAX_BYTES || count($entries) > VE_BACKUP_MAX_FILES) {
        throw new RuntimeException('The uploads folder is too large for one download (over 4 GB). Download it by FTP, and the database backup from the list below.');
    }

    @ini_set('zlib.output_compression', '0');
    while (ob_get_level()) ob_end_clean();
    $site = trim(preg_replace('/[^a-z0-9]+/', '-', strtolower((string) preg_replace('/:\d+$/', '', $_SERVER['HTTP_HOST'] ?? ''))), '-') ?: 'site';
    header('Content-Type: application/zip');
    header('Content-Disposition: attachment; filename="backup-' . $site . '-' . date('Y-m-d') . '.zip"');
    header('Content-Length: ' . $total); // a broken-off download is reported by the browser as failed
    header('X-Accel-Buffering: no');

    $offset = 0;
    $central = '';
    foreach ($entries as $name => [$src, $size, $mtime]) {
        $fh = is_string($src) ? @fopen($src, 'rb') : $src;
        if (!$fh) return false; // vanished since the check: the short download shows as failed
        rewind($fh);
        $hash = hash_init('crc32b');
        if (hash_update_stream($hash, $fh, $size) !== $size && $size > 0) return false;
        $crc = hexdec(hash_final($hash));
        $d = getdate($mtime);
        $year = max(1980, min(2107, $d['year']));
        // Shared by both headers: version, flags (UTF-8 names), stored, time, date, crc, sizes, name length, extra length.
        $common = pack('vvvvvVVVvv', 20, 0x0800, 0,
            $d['hours'] << 11 | $d['minutes'] << 5 | $d['seconds'] >> 1,
            ($year - 1980) << 9 | $d['mon'] << 5 | $d['mday'],
            $crc, $size, $size, strlen($name), 0);
        echo "PK\x03\x04", $common, $name;
        rewind($fh);
        for ($left = $size; $left > 0; $left -= strlen($chunk)) {
            $chunk = fread($fh, min(262144, $left));
            if ($chunk === false || $chunk === '') return false;
            echo $chunk;
            flush();
        }
        fclose($fh);
        $central .= "PK\x01\x02" . pack('v', 20) . $common . pack('vvvVV', 0, 0, 0, 0, $offset) . $name;
        $offset += 30 + strlen($name) + $size;
    }
    echo $central, "PK\x05\x06", pack('vvvvVVv', 0, 0, count($entries), count($entries), strlen($central), $offset, 0);
    flush();
    return connection_status() === CONNECTION_NORMAL;
}

/** "3.2 MB" */
function ve_backup_size(int $bytes): string
{
    return $bytes >= 1 << 30 ? sprintf('%.1f GB', $bytes / (1 << 30))
        : ($bytes >= 1 << 20 ? sprintf('%.1f MB', $bytes / (1 << 20)) : max(1, (int) round($bytes / 1024)) . ' KB');
}

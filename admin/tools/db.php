<?php
/**
 * Move the database between localhost and live (Phase 4). Command line only,
 * on the developer's machine (MAMP's PHP); the live side uses phpMyAdmin.
 *
 *   php admin/tools/db.php export [file] [--with-users] [--gz]
 *       Dump this project's tables to build/db/<database>-<date>.sql (or file).
 *       Admin accounts are left out unless --with-users: importing the dump
 *       on live then keeps the live passwords. First deploy: --with-users
 *       (or create the account with the installer). --gz writes .sql.gz,
 *       which phpMyAdmin imports too (smaller than its upload limit).
 *
 *   php admin/tools/db.php import <file.sql|file.sql.gz> [--keep-users] [--yes]
 *       Replace this database's project tables with the dump's, e.g. a
 *       phpMyAdmin export of the live database. A full backup of the current
 *       database is written to build/db/ first. --keep-users keeps this
 *       database's admin accounts. Asks for the database name to confirm,
 *       unless --yes.
 *
 * Content lives in the database AND in uploads/: move the uploads folder too
 * (docs/howto.md, "Moving content between local and live").
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Command line only.');
}

$root = dirname(__DIR__, 2);
require $root . '/site/lib/render.php';
require $root . '/admin/lib/dbdump.php';

function fail(string $msg): never
{
    fwrite(STDERR, "Error: $msg\n");
    exit(1);
}

$args = array_slice($argv, 1);
$flags = array_values(array_filter($args, fn($a) => str_starts_with($a, '--')));
$words = array_values(array_filter($args, fn($a) => !str_starts_with($a, '--')));
$command = $words[0] ?? 'help';
$known = ['export' => ['--with-users', '--gz'], 'import' => ['--keep-users', '--yes']];
if (!isset($known[$command])) {
    echo preg_replace('/^ ?\* ?/m', '', explode('*/', explode('/**', file_get_contents(__FILE__), 2)[1], 2)[0]), "\n";
    exit($command === 'help' || $command === '--help' ? 0 : 1);
}
foreach ($flags as $f) {
    if (!in_array($f, $known[$command], true)) fail("Unknown option $f for $command.");
}
$has = fn(string $f) => in_array($f, $flags, true);

try {
    $dbName = (string) db()->query('SELECT DATABASE()')->fetchColumn();
} catch (PDOException $ex) {
    fail('Cannot connect to the database: ' . $ex->getMessage() . "\nCheck config/config.php and that MySQL is running.");
}

/** Dump to a file (gzipped when the name ends in .gz). */
function dump_to(string $file, array $opts): array
{
    if (!is_dir(dirname($file)) && !mkdir(dirname($file), 0755, true)) fail('Cannot create ' . dirname($file));
    $gz = str_ends_with($file, '.gz');
    $fh = $gz ? gzopen($file, 'wb6') : fopen($file, 'wb');
    if (!$fh) fail("Cannot write $file");
    $r = ve_dump_write($fh, $opts);
    $gz ? gzclose($fh) : fclose($fh);
    return $r;
}

$rel = fn(string $f) => str_starts_with($f, $root . '/') ? substr($f, strlen($root) + 1) : $f;

if ($command === 'export') {
    $file = $words[1] ?? "$root/build/db/$dbName-" . date('Ymd-His') . '.sql' . ($has('--gz') ? '.gz' : '');
    if ($has('--gz') && !str_ends_with($file, '.gz')) $file .= '.gz';
    $r = dump_to($file, ['users' => $has('--with-users'), 'note' => "Database $dbName"]);
    echo 'Exported ', $rel($file), ' (', round(filesize($file) / 1024), " KB)\n";
    foreach ($r['tables'] as $t => $rows) printf("  %-18s %d rows\n", $t, $rows);
    echo $has('--with-users')
        ? "Admin accounts included: importing this replaces the target's accounts and passwords.\n"
        : "Admin accounts not included: the target keeps its own (first deploy: add --with-users).\n";
    if ($links = ve_dump_local_links()) {
        echo "\nWarning: the content links to a local address, which will not work on live:\n";
        foreach (array_slice($links, 0, 10, true) as $url => $table) echo "  $url  ($table)\n";
        if (count($links) > 10) echo '  … and ', count($links) - 10, " more\n";
        echo "Change them to page links (or site-relative /about) in the editor, then export again.\n";
    }
    echo "Move uploads/ too (except uploads/.htaccess).\n";
    exit(0);
}

// import
$file = $words[1] ?? fail('Which file? php admin/tools/db.php import <file.sql>');
if (!is_file($file)) fail("No such file: $file");
$sql = str_ends_with($file, '.gz') ? @gzdecode((string) file_get_contents($file)) : file_get_contents($file);
if (!is_string($sql) || $sql === '') fail("Cannot read $file (empty, or not gzip despite .gz).");
if (!preg_match('/CREATE\s+TABLE\s+(IF\s+NOT\s+EXISTS\s+)?`?(pages|items)`?/i', $sql)) {
    fail("$file has no pages/items tables: not a dump of a Visual Editor site.");
}
$hasUsers = (bool) preg_match('/CREATE\s+TABLE\s+(IF\s+NOT\s+EXISTS\s+)?`?users`?/i', $sql);

echo "Import $file into the database \"$dbName\".\n";
echo "Its pages, items, media, settings… are replaced by the file's.";
echo $hasUsers ? ($has('--keep-users') ? " Admin accounts: kept (--keep-users).\n" : " Admin accounts: replaced by the file's (use --keep-users to keep these).\n")
               : " Admin accounts: kept (not in the file).\n";
if (!$has('--yes')) {
    echo "Type the database name to go on: ";
    if (trim((string) fgets(STDIN)) !== $dbName) fail('Not confirmed. Nothing changed.');
}

$backup = "$root/build/db/$dbName-before-import-" . date('Ymd-His') . '.sql.gz';
dump_to($backup, ['users' => true, 'note' => "Backup before importing " . basename($file)]);
echo 'Backup of the current database: ', $rel($backup), "\n";

try {
    $r = ve_sql_import($sql, ['keep_users' => $has('--keep-users')]);
} catch (Throwable $ex) {
    fail($ex->getMessage() . "\nThe import stopped part way. Restore the backup: php admin/tools/db.php import " . $rel($backup) . ' --yes');
}
echo "Imported: {$r['statements']} statements, tables ", implode(', ', $r['tables']), "\n";
foreach ($r['skipped'] as $s) echo "  skipped: $s\n";

// Newer code than the dump: say which migrations to run.
$applied = [];
try { $applied = db()->query('SELECT version FROM schema_migrations')->fetchAll(PDO::FETCH_COLUMN); } catch (PDOException) {}
$pending = array_values(array_diff(array_map(fn($f) => basename($f, '.sql'), glob("$root/admin/migrations/*.sql") ?: []), $applied));
echo $pending
    ? 'Migrations the imported database does not have yet: ' . implode(', ', $pending) . "\nRun: php admin/install.php\n"
    : "The database is up to date with this code's migrations.\n";
echo "Copy the uploads folder from the same site too, if you have not.\n";

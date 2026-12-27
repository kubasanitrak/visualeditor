<?php
/**
 * Database dump and import (Phase 4): move content between localhost and live.
 *
 * Pure PHP over PDO, no mysqldump needed. A dump holds only this project's
 * tables (those the migrations create, plus schema_migrations), so a database
 * shared with other software on a host is never touched. It is plain SQL that
 * phpMyAdmin imports as it is (also gzipped), and that runs on MySQL 5.7+ and
 * MariaDB 10.5+: a MySQL 8 collation (utf8mb4_0900_*) is written as
 * utf8mb4_unicode_ci, which MariaDB knows.
 *
 * Admin accounts (the users table) are left out unless asked for, so sending
 * content to a live site never replaces its passwords.
 *
 * Used by the command line tool admin/tools/db.php.
 */

/** The project's tables: what the migrations create, plus schema_migrations. Order = dump order. */
function ve_dump_project_tables(): array
{
    $tables = ['schema_migrations'];
    foreach (glob(__DIR__ . '/../migrations/*.sql') ?: [] as $file) {
        preg_match_all('/CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?`?([A-Za-z0-9_]+)`?/i', (string) file_get_contents($file), $m);
        array_push($tables, ...$m[1]);
    }
    return array_values(array_unique($tables));
}

/**
 * Dump to a file, gzipped when the name ends in .gz; creates the folder.
 * Throws RuntimeException when the file cannot be written.
 */
function ve_dump_file(string $file, array $opts = []): array
{
    $dir = dirname($file);
    if (!is_dir($dir) && !@mkdir($dir, 0755, true)) {
        throw new RuntimeException("Cannot create $dir");
    }
    $gz = str_ends_with($file, '.gz');
    $fh = $gz ? @gzopen($file, 'wb6') : @fopen($file, 'wb');
    if (!$fh) {
        throw new RuntimeException("Cannot write $file");
    }
    try {
        $result = ve_dump_write($fh, $opts);
    } catch (Throwable $ex) {
        $gz ? gzclose($fh) : fclose($fh);
        @unlink($file); // half a dump is worse than none
        throw $ex;
    }
    if (!($gz ? gzclose($fh) : fclose($fh))) {
        @unlink($file);
        throw new RuntimeException("Cannot write $file");
    }
    return $result;
}

/**
 * Write a dump of the project's tables that exist in the current database.
 * $out: a stream (fopen'd file, gzopen'd file or php://output).
 * $opts: users (bool, include the users table), note (string, a header line).
 * Returns ['tables' => [name => rows], 'bytes' => n].
 */
function ve_dump_write($out, array $opts = []): array
{
    $pdo = db();
    $existing = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
    $tables = array_values(array_filter(ve_dump_project_tables(),
        fn($t) => in_array($t, $existing, true) && ($t !== 'users' || !empty($opts['users']))));

    $bytes = 0;
    $w = function (string $s) use ($out, &$bytes) {
        $bytes += strlen($s);
        if (fwrite($out, $s) !== strlen($s)) throw new RuntimeException('The dump could not be written (is the disk full?).');
    };
    $server = (string) $pdo->query('SELECT VERSION()')->fetchColumn();
    $w("-- Visual Editor database dump\n"
     . '-- ' . gmdate('Y-m-d H:i:s') . " UTC, from " . preg_replace('/[\r\n]/', ' ', $server) . "\n"
     . '-- Tables: ' . implode(', ', $tables) . (empty($opts['users']) ? " (admin accounts not included)\n" : "\n")
     . (!empty($opts['note']) ? '-- ' . preg_replace('/[\r\n]+/', ' ', $opts['note']) . "\n" : '')
     . "-- Import with phpMyAdmin (Import tab) or php admin/tools/db.php import <file>.\n\n"
     . "SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS = 0;\nSET SQL_MODE = 'NO_AUTO_VALUE_ON_ZERO';\nSET time_zone = '+00:00';\n\n");

    // Timestamps come out as stored, in UTC, whatever the server's own zone.
    $zone = $pdo->query('SELECT @@session.time_zone')->fetchColumn();
    $pdo->exec("SET time_zone = '+00:00'");
    $counts = [];
    foreach ($tables as $table) {
        $create = $pdo->query("SHOW CREATE TABLE `$table`")->fetch(PDO::FETCH_NUM)[1];
        $create = preg_replace('/utf8mb4_0900_[a-z_]+/', 'utf8mb4_unicode_ci', $create);
        $w("-- $table\nDROP TABLE IF EXISTS `$table`;\n$create;\n");

        // Failed-login counts are short-lived and belong to this server only: structure, no rows.
        $stmt = $pdo->query("SELECT * FROM `$table`" . ($table === 'login_attempts' ? ' WHERE 1 = 0' : ''));
        $rows = 0;
        $batch = [];
        $size = 0;
        $flush = function () use (&$batch, &$size, $w, $table) {
            if (!$batch) return;
            $w("INSERT INTO `$table` VALUES\n" . implode(",\n", $batch) . ";\n");
            $batch = [];
            $size = 0;
        };
        while ($row = $stmt->fetch(PDO::FETCH_NUM)) {
            $values = array_map(fn($v) => $v === null ? 'NULL' : $pdo->quote((string) $v), $row);
            $line = '(' . implode(',', $values) . ')';
            $batch[] = $line;
            $size += strlen($line);
            $rows++;
            if (count($batch) >= 200 || $size > 512 * 1024) $flush(); // phpMyAdmin-friendly statement size
        }
        $flush();
        $w("\n");
        $counts[$table] = $rows;
    }
    $w("SET FOREIGN_KEY_CHECKS = 1;\n");
    $pdo->exec('SET time_zone = ' . $pdo->quote($zone)); // the request may go on (daily backup)
    return ['tables' => $counts, 'bytes' => $bytes];
}

/**
 * Split SQL text into statements: semicolons outside quotes, backticks and
 * comments end one. Comments are dropped, except MySQL's executable
 * comments (/*!40101 … *\/), which stay in their statement.
 */
function ve_sql_statements(string $sql): array
{
    $out = [];
    $cur = '';
    $n = strlen($sql);
    for ($i = 0; $i < $n; $i++) {
        $c = $sql[$i];
        $next = $sql[$i + 1] ?? '';
        if ($c === "'" || $c === '"' || $c === '`') {
            $j = $i + 1;
            while ($j < $n) {
                if ($sql[$j] === '\\' && $c !== '`') { $j += 2; continue; }
                if ($sql[$j] === $c) {
                    if (($sql[$j + 1] ?? '') === $c) { $j += 2; continue; } // doubled quote
                    break;
                }
                $j++;
            }
            $cur .= substr($sql, $i, $j - $i + 1);
            $i = $j;
            continue;
        }
        if (($c === '-' && $next === '-' && in_array($sql[$i + 2] ?? "\n", [' ', "\t", "\n", "\r"], true)) || $c === '#') {
            $end = strpos($sql, "\n", $i);
            $i = $end === false ? $n : $end;
            $cur .= "\n";
            continue;
        }
        if ($c === '/' && $next === '*') {
            $end = strpos($sql, '*/', $i + 2);
            $end = $end === false ? $n : $end + 1;
            if (($sql[$i + 2] ?? '') === '!') $cur .= substr($sql, $i, $end - $i + 1); // executable comment
            $i = $end;
            continue;
        }
        if ($c === ';') {
            if (trim($cur) !== '') $out[] = trim($cur);
            $cur = '';
            continue;
        }
        $cur .= $c;
    }
    if (trim($cur) !== '') $out[] = trim($cur);
    return $out;
}

/** The table a statement works on (DROP/CREATE/INSERT/ALTER/LOCK/TRUNCATE…), or null. */
function ve_sql_table(string $statement): ?string
{
    $s = preg_replace('#^(/\*!\d+\s*)#', '', ltrim($statement));
    if (preg_match('/^(?:DROP\s+TABLE(?:\s+IF\s+EXISTS)?|CREATE\s+TABLE(?:\s+IF\s+NOT\s+EXISTS)?|INSERT\s+(?:IGNORE\s+)?INTO|REPLACE\s+INTO|ALTER\s+TABLE|TRUNCATE(?:\s+TABLE)?|LOCK\s+TABLES|DELETE\s+FROM|UPDATE)\s+`?([A-Za-z0-9_]+)`?/i', $s, $m)) {
        return $m[1];
    }
    return null;
}

/**
 * Run a dump into the current database. Statements that would switch or create
 * a database (USE, CREATE DATABASE) are skipped, so a phpMyAdmin export of the
 * live database lands in this one. With keep_users, anything touching the users
 * table is skipped too (this database keeps its own admin accounts).
 * Returns ['statements' => n, 'skipped' => [reason...], 'tables' => [names]].
 */
function ve_sql_import(string $sql, array $opts = []): array
{
    $pdo = db();
    $done = 0;
    $skipped = [];
    $tables = [];
    $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
    $statements = ve_sql_statements($sql);
    // Drop every table the dump creates before creating any: an old table's foreign key
    // to one being re-created (items -> pages) cannot get in the way then.
    foreach ($statements as $statement) {
        if (preg_match('/^CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?`?([A-Za-z0-9_]+)`?/i', $statement, $m)
            && !($m[1] === 'users' && !empty($opts['keep_users']))) {
            $pdo->exec("DROP TABLE IF EXISTS `{$m[1]}`");
        }
    }
    foreach ($statements as $statement) {
        if (preg_match('/^(USE\s|CREATE\s+DATABASE|DROP\s+DATABASE)/i', $statement)) {
            $skipped[] = strtok($statement, "\n");
            continue;
        }
        if (preg_match('/^DELIMITER\b/i', $statement)) {
            throw new RuntimeException('The file holds triggers or procedures (DELIMITER): not a Visual Editor dump.');
        }
        $table = ve_sql_table($statement);
        if ($table === 'users' && !empty($opts['keep_users'])) {
            $skipped['users'] = 'users table (kept this database’s admin accounts)';
            continue;
        }
        if ($table) $tables[$table] = true;
        $pdo->exec($statement);
        $done++;
    }
    $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
    return ['statements' => $done, 'skipped' => array_values($skipped), 'tables' => array_keys($tables)];
}

/** Absolute links to a local development address stored in the content (they break on live). */
function ve_dump_local_links(): array
{
    $found = [];
    foreach (['items' => 'content', 'settings' => 'value', 'pages' => 'settings'] as $table => $col) {
        try {
            foreach (q("SELECT `$col` AS v FROM `$table` WHERE `$col` REGEXP 'https?://(localhost|127\\\\.0\\\\.0\\\\.1)[:/]'")->fetchAll(PDO::FETCH_COLUMN) as $v) {
                preg_match_all('#https?://(?:localhost|127\.0\.0\.1)[^\s"\'<>\\\\]*#', (string) $v, $m);
                foreach ($m[0] as $url) $found[$url] = $table;
            }
        } catch (PDOException) {
            // table missing: nothing to check
        }
    }
    return $found;
}

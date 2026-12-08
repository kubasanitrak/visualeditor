<?php
/**
 * Migrations and core version, shared by the installer (admin/install.php,
 * localhost / CLI) and the Update page (admin/update.php, logged-in owner).
 *
 * Applied migrations are rows in schema_migrations. The core version that last
 * updated the database is the setting `core` = {version, updated_at}.
 */

require_once dirname(__DIR__) . '/version.php';

function ve_migrations_dir(): string
{
    return dirname(__DIR__) . '/migrations';
}

/** Migration names on disk (NNN_name), in order. */
function ve_migrations_all(): array
{
    $names = array_map(fn($f) => basename($f, '.sql'), glob(ve_migrations_dir() . '/*.sql') ?: []);
    sort($names);
    return $names;
}

function ve_migrations_table(): void
{
    db()->exec('CREATE TABLE IF NOT EXISTS schema_migrations (
        version    VARCHAR(191) NOT NULL PRIMARY KEY,
        applied_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
}

/** Applied migration names; [] when the table does not exist yet. */
function ve_migrations_applied(): array
{
    try {
        return db()->query('SELECT version FROM schema_migrations ORDER BY version')->fetchAll(PDO::FETCH_COLUMN);
    } catch (PDOException $ex) {
        return [];
    }
}

/**
 * What the database needs: pending = on disk, not applied; unknown = applied
 * but not on disk (the database was updated by a newer core than this code).
 */
function ve_migrations_status(): array
{
    $all = ve_migrations_all();
    $applied = ve_migrations_applied();
    return [
        'pending' => array_values(array_diff($all, $applied)),
        'unknown' => array_values(array_diff($applied, $all)),
    ];
}

/** SQL statements of one migration file: comment lines dropped, split on a semicolon at line end. */
function ve_migration_statements(string $name): array
{
    $sql = (string) file_get_contents(ve_migrations_dir() . "/$name.sql");
    $sql = preg_replace('/^\s*--.*$/m', '', $sql);
    return array_values(array_filter(array_map('trim', preg_split('/;\s*(\r?\n|$)/', $sql))));
}

/**
 * Apply every pending migration in order. $log gets one line per step.
 * Stops at the first failure: earlier migrations stay applied.
 * Returns ['applied' => [names], 'failed' => name|null, 'error' => message|null].
 */
function ve_migrations_run(callable $log): array
{
    ve_migrations_table();
    $done = [];
    foreach (ve_migrations_status()['pending'] as $name) {
        $statements = ve_migration_statements($name);
        try {
            foreach ($statements as $statement) {
                db()->exec($statement);
            }
            q('INSERT INTO schema_migrations (version) VALUES (?)', [$name]);
        } catch (PDOException $ex) {
            $log("FAILED $name: " . $ex->getMessage());
            return ['applied' => $done, 'failed' => $name, 'error' => $ex->getMessage()];
        }
        $log("apply $name (" . count($statements) . ' statements)');
        $done[] = $name;
    }
    ve_core_record();
    return ['applied' => $done, 'failed' => null, 'error' => null];
}

/** Core version that last updated the database, or null (never recorded / no settings table). */
function ve_core_db_version(): ?string
{
    try {
        $json = q("SELECT `value` FROM settings WHERE `key` = 'core'")->fetchColumn();
    } catch (PDOException $ex) {
        return null;
    }
    $value = $json === false ? null : json_decode($json, true);
    return is_array($value) && is_string($value['version'] ?? null) ? $value['version'] : null;
}

/** Record this code's version as the one that last updated the database (never lowers it). */
function ve_core_record(): void
{
    $db = ve_core_db_version();
    if ($db !== null && version_compare($db, VE_CORE_VERSION, '>')) {
        return;
    }
    try {
        q('INSERT INTO settings (`key`, `value`) VALUES (?, ?) ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)', [
            'core', json_encode(['version' => VE_CORE_VERSION, 'updated_at' => gmdate('c')]),
        ]);
    } catch (PDOException $ex) {
        // No settings table yet (a failed first install): nothing to record.
    }
}

/**
 * Does the database need the Update page? 'update' when migrations are
 * pending or the code is newer than the recorded version, 'newer-db' when the
 * database was updated by newer code (old files uploaded over new ones),
 * null when all is in step.
 */
function ve_core_state(): ?string
{
    $status = ve_migrations_status();
    $db = ve_core_db_version();
    if ($status['unknown'] || ($db !== null && version_compare($db, VE_CORE_VERSION, '>'))) {
        return 'newer-db';
    }
    if ($status['pending'] || $db === null || version_compare($db, VE_CORE_VERSION, '<')) {
        return 'update';
    }
    return null;
}

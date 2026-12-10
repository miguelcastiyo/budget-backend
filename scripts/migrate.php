<?php

declare(strict_types=1);

use App\Core\Config;
use App\Database\Connection;

require __DIR__ . '/../src/bootstrap.php';

const MIGRATIONS_TABLE = 'schema_migrations';

$mode = parseCliMode($argv);
if ($mode === 'help') {
    echo usage();
    exit(0);
}

$config = Config::load(dirname(__DIR__));
$pdo = Connection::make($config);

$state = inspectMigrationState($pdo);

if ($mode === 'status') {
    echo renderStatus($state);
    exit(0);
}

applyMigrations($pdo, $state);

/**
 * @return 'apply'|'status'|'help'
 */
function parseCliMode(array $argv): string
{
    $args = array_slice($argv, 1);
    if ($args === []) {
        return 'apply';
    }

    if (count($args) === 1 && ($args[0] === '--help' || $args[0] === '-h')) {
        return 'help';
    }
    if (count($args) === 1 && $args[0] === '--status') {
        return 'status';
    }

    fwrite(STDERR, 'Unknown argument(s): ' . implode(' ', $args) . PHP_EOL);
    fwrite(STDERR, usage());
    exit(2);
}

function usage(): string
{
    return <<<TXT
Usage:
  php scripts/migrate.php            Apply migrations (default)
  php scripts/migrate.php --status   Show migration status only (no changes)
  php scripts/migrate.php --help     Show this help

TXT;
}

/**
 * @return array{
 *   schema_exists: bool,
 *   migrations_table_exists: bool,
 *   migration_files: list<string>,
 *   applied_migrations: list<string>,
 *   pending_migrations: list<string>,
 *   action_summary: string
 * }
 */
function inspectMigrationState(PDO $pdo): array
{
    $schemaExists = applicationSchemaExists($pdo);
    $migrationsTableExists = migrationsTableExists($pdo);
    $migrationFiles = migrationFiles();
    $appliedMigrations = $migrationsTableExists ? appliedMigrations($pdo) : [];

    $pendingMigrations = pendingMigrations($migrationFiles, $appliedMigrations);

    if (!$schemaExists) {
        $actionSummary = 'would apply schema.sql and mark all migrations applied.';
    } elseif (!$migrationsTableExists) {
        $actionSummary = 'refusing: unversioned schema (no ' . MIGRATIONS_TABLE . ' table).';
    } elseif ($pendingMigrations !== []) {
        $actionSummary = 'would apply pending migrations in filename order.';
    } else {
        $actionSummary = 'no migration action needed.';
    }

    return [
        'schema_exists' => $schemaExists,
        'migrations_table_exists' => $migrationsTableExists,
        'migration_files' => $migrationFiles,
        'applied_migrations' => $appliedMigrations,
        'pending_migrations' => $pendingMigrations,
        'action_summary' => $actionSummary,
    ];
}

/**
 * @param array{
 *   schema_exists: bool,
 *   migrations_table_exists: bool,
 *   migration_files: list<string>,
 *   applied_migrations: list<string>,
 *   pending_migrations: list<string>,
 *   action_summary: string
 * } $state
 */
function renderStatus(array $state): string
{
    $lines = [];
    $lines[] = 'Application schema exists: ' . ($state['schema_exists'] ? 'yes' : 'no');
    $lines[] = 'schema_migrations exists: ' . ($state['migrations_table_exists'] ? 'yes' : 'no');
    $lines[] = 'Migration files found: ' . count($state['migration_files']);
    $lines[] = 'Applied migrations recorded: ' . count($state['applied_migrations']);
    $lines[] = 'Pending migrations: ' . count($state['pending_migrations']);
    $lines[] = '';
    $lines[] = 'Action summary: ' . $state['action_summary'];

    if ($state['pending_migrations'] !== []) {
        $lines[] = '';
        $lines[] = 'Pending migration filenames:';
        foreach ($state['pending_migrations'] as $path) {
            $lines[] = basename($path);
        }
    }

    return implode(PHP_EOL, $lines) . PHP_EOL;
}

/**
 * @param list<string> $migrationFiles
 * @param list<string> $appliedMigrations
 * @return list<string>
 */
function pendingMigrations(array $migrationFiles, array $appliedMigrations): array
{
    return array_values(array_filter(
        $migrationFiles,
        static fn(string $migration): bool => !in_array(basename($migration), $appliedMigrations, true)
    ));
}

/**
 * @param array{
 *   schema_exists: bool,
 *   migrations_table_exists: bool,
 *   migration_files: list<string>,
 *   applied_migrations: list<string>,
 *   pending_migrations: list<string>,
 *   action_summary: string
 * } $state
 */
function applyMigrations(PDO $pdo, array $state): void
{
    // schema.sql is the baseline: it already contains every migration file
    // present at the time it is applied, so those files are recorded, not run.
    if (!$state['schema_exists']) {
        applySqlFile($pdo, __DIR__ . '/../schema.sql');
        ensureMigrationsTable($pdo);
        markMigrationsApplied($pdo, $state['migration_files']);
        echo "Schema applied successfully.\n";
        exit(0);
    }

    // Baselining is decided by the ledger table existing, never by it being
    // empty: an empty ledger is normal when no migration files existed yet.
    if (!$state['migrations_table_exists']) {
        fwrite(STDERR, 'Refusing to migrate: the schema exists but ' . MIGRATIONS_TABLE . " is missing, so it cannot be told which migrations it already has.\n");
        exit(1);
    }

    if ($state['pending_migrations'] === []) {
        echo "No pending migrations.\n";
        exit(0);
    }

    foreach ($state['pending_migrations'] as $migrationFile) {
        applySqlFile($pdo, $migrationFile);
        recordMigration($pdo, basename($migrationFile));
        echo "Applied migration: " . basename($migrationFile) . "\n";
    }

    echo "All pending migrations applied successfully.\n";
    exit(0);
}

function ensureMigrationsTable(PDO $pdo): void
{
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS ' . MIGRATIONS_TABLE . ' (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            migration_name VARCHAR(255) NOT NULL,
            applied_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY uq_schema_migrations_name (migration_name)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );
}

/**
 * @return list<string>
 */
function migrationFiles(): array
{
    $files = glob(__DIR__ . '/../migrations/*.sql') ?: [];
    sort($files, SORT_STRING);

    return array_values($files);
}

/**
 * @return list<string>
 */
function appliedMigrations(PDO $pdo): array
{
    $stmt = $pdo->query('SELECT migration_name FROM ' . MIGRATIONS_TABLE . ' ORDER BY migration_name ASC');
    $rows = $stmt ? $stmt->fetchAll(PDO::FETCH_COLUMN) : [];

    return array_values(array_filter($rows, static fn(mixed $row): bool => is_string($row) && $row !== ''));
}

function migrationsTableExists(PDO $pdo): bool
{
    $stmt = $pdo->prepare(
        'SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table_name'
    );
    $stmt->execute([':table_name' => MIGRATIONS_TABLE]);

    return (int) $stmt->fetchColumn() > 0;
}

function applicationSchemaExists(PDO $pdo): bool
{
    $stmt = $pdo->prepare(
        'SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table_name'
    );
    $stmt->execute([':table_name' => 'users']);

    return (int) $stmt->fetchColumn() > 0;
}

function applySqlFile(PDO $pdo, string $path): void
{
    $sql = file_get_contents($path);
    if ($sql === false) {
        fwrite(STDERR, 'Failed to read SQL file: ' . $path . PHP_EOL);
        exit(1);
    }

    try {
        $pdo->exec($sql);
    } catch (Throwable $e) {
        fwrite(STDERR, 'Migration failed for ' . basename($path) . ': ' . $e->getMessage() . PHP_EOL);
        exit(1);
    }
}

/**
 * @param list<string> $migrationFiles
 */
function markMigrationsApplied(PDO $pdo, array $migrationFiles): void
{
    foreach ($migrationFiles as $migrationFile) {
        recordMigration($pdo, basename($migrationFile));
    }
}

function recordMigration(PDO $pdo, string $migrationName): void
{
    $stmt = $pdo->prepare(
        'INSERT IGNORE INTO ' . MIGRATIONS_TABLE . ' (migration_name) VALUES (:migration_name)'
    );
    $stmt->execute([':migration_name' => $migrationName]);
}

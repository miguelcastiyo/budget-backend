<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$schema = file_get_contents($root . '/schema.sql');
$migrate = file_get_contents($root . '/scripts/migrate.php');
if ($schema === false || $migrate === false) {
    throw new RuntimeException('Phase 4 schema contract could not read schema.sql or migrate.php');
}

$required = [
    'users', 'invitations', 'user_sessions', 'user_financial_vaults',
    'auth_identities', 'password_credentials',
    'vault_quick_unlock_credentials', 'webauthn_challenges', 'vault_unlock_grace_keys',
    'passkey_credentials', 'passkey_challenges', 'google_session_challenges',
    'encrypted_record_sync_state', 'encrypted_record_batches', 'encrypted_financial_records',
    'email_change_requests',
    'password_reset_requests', 'audit_logs',
];
$forbidden = [
    'financial_privacy_migrations', 'financial_privacy_cleanup_jobs',
    'encrypted_migration_manifests', 'encrypted_migration_records',
    'tags', 'cards', 'contexts', 'funds', 'monthly_savings_allocations',
    'recurring_expenses', 'budget_settings', 'budget_settings_versions',
    'monthly_closeouts', 'monthly_closeout_allocations', 'transactions',
    'recurring_expense_occurrences', 'fund_entries', 'csv_import_runs',
    'csv_export_runs', 'encrypted_record_changes',
];

preg_match_all('/^CREATE TABLE ([a-z0-9_]+)/m', $schema, $matches);
$actual = array_values(array_unique($matches[1] ?? []));
sort($actual);
$expected = $required;
sort($expected);
if ($actual !== $expected) {
    throw new RuntimeException('schema.sql table set is not the encrypted-only contract: ' . json_encode(['actual' => $actual, 'expected' => $expected], JSON_UNESCAPED_SLASHES));
}

foreach ($forbidden as $table) {
    if (preg_match('/^CREATE TABLE ' . preg_quote($table, '/') . '\b/m', $schema) === 1) {
        throw new RuntimeException("schema.sql reintroduces retired table: {$table}");
    }
}

foreach (['encrypted_record_sync_state', 'encrypted_financial_records', 'audit_logs'] as $table) {
    if (!str_contains($schema, 'CREATE TABLE ' . $table . ' (')) {
        throw new RuntimeException("encrypted-era table is missing: {$table}");
    }
}

if (!str_contains($schema, "financial_privacy_state IN ('vault_setup_required', 'encrypted')")) {
    throw new RuntimeException('schema.sql retains retired privacy states');
}
// schema.sql is the only baseline. The runner must decide baselining from the
// ledger table existing (an empty ledger is normal) and must not special-case
// historical migration files, which were squashed into schema.sql.
if (preg_match('/applied_migrations\'\]\s*===\s*\[\]/', $migrate) === 1) {
    throw new RuntimeException('migrate.php baselines on an empty ledger; a new migration would be recorded without running');
}
if (!str_contains($migrate, "if (!\$state['migrations_table_exists'])")) {
    throw new RuntimeException('migrate.php does not refuse an unversioned schema');
}
if (preg_match('/\b20\d{6}z?[_-][a-z0-9_]+\.sql/', $migrate) === 1) {
    throw new RuntimeException('migrate.php special-cases a historical migration file');
}

echo "Phase 4 schema contract passed: current schema has " . count($actual) . " tables and no retired financial tables\n";

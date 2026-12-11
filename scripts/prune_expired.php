<?php

declare(strict_types=1);

// Retention prune: deletes expired sessions, challenges, verification
// requests, batch idempotency results, audit logs past AUDIT_LOG_RETENTION_DAYS
// and idle rate-limit files. Safe to run at any time and repeatedly; schedule
// it daily from cron (see docs/operations.md). Prints one JSON summary line
// with counts only.

use App\Core\Config;
use App\Database\Connection;
use App\Maintenance\RetentionPruner;
use App\Security\RateLimiter;

require __DIR__ . '/../src/bootstrap.php';

$config = Config::load(dirname(__DIR__));

try {
    $pruner = new RetentionPruner(Connection::make($config), $config, (new RateLimiter($config))->storageDirectory());
    $removed = $pruner->run();
} catch (Throwable $e) {
    fwrite(STDERR, json_encode(['event' => 'retention_prune_failed', 'error_type' => $e::class, 'message' => $e->getMessage()], JSON_UNESCAPED_SLASHES) . PHP_EOL);
    exit(1);
}

echo json_encode(['event' => 'retention_prune_completed', 'removed' => $removed], JSON_UNESCAPED_SLASHES) . PHP_EOL;

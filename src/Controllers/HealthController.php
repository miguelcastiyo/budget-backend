<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Http\Response;
use App\Monitoring\StructuredLogger;
use Throwable;

/**
 * Health probe bodies. Wired only through App::probe(), which runs before the
 * app (and its database connection) is built and applies the shared headers.
 */
final class HealthController
{
    public function __construct(private readonly ?StructuredLogger $logger = null)
    {
    }

    public function liveness(): Response
    {
        return Response::json([
            'ok' => true,
            'service' => 'budget-api',
            'check' => 'health',
            'time' => gmdate('c'),
        ]);
    }

    public function readiness(callable $databaseCheck): Response
    {
        try {
            $databaseCheck();

            return Response::json([
                'ok' => true,
                'service' => 'budget-api',
                'check' => 'ready',
                'dependencies' => [
                    'database' => 'ok',
                ],
                'time' => gmdate('c'),
            ]);
        } catch (Throwable $e) {
            $this->logger?->error('readiness_check_failed', 'Database readiness check failed', [
                'exception' => [
                    'class' => $e::class,
                    'message' => $e->getMessage(),
                ],
            ]);

            return Response::json([
                'ok' => false,
                'service' => 'budget-api',
                'check' => 'ready',
                'dependencies' => [
                    'database' => 'error',
                ],
                'time' => gmdate('c'),
            ], 503);
        }
    }
}

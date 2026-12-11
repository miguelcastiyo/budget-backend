<?php

declare(strict_types=1);

namespace App\Monitoring;

use App\Core\Config;
use App\Http\Request;
use App\Http\RequestOrigin;
use App\Security\RateLimiter;

/**
 * Makes a broken frontend-proxy setup visible. When the proxy's secret is
 * rejected, RequestOrigin quietly falls back to REMOTE_ADDR (a Vercel egress
 * IP shared by every user), so all users share one rate-limit bucket and
 * sessions record the wrong IP. Nothing fails, so without this log line the
 * misconfiguration goes unnoticed.
 *
 * Logs `proxy_secret_rejected` at most once per LOG_INTERVAL_SECONDS per
 * reason, using a stamp file next to the rate-limit state. The presented value
 * is never logged. Requests without the header (iOS, monitors, direct calls)
 * are the normal case and are not reported.
 */
final class ProxyTrustMonitor
{
    public const EVENT = 'proxy_secret_rejected';
    public const LOG_INTERVAL_SECONDS = 300;

    private const MESSAGES = [
        RequestOrigin::PROXY_REJECTED_MISMATCH => 'Frontend proxy credential did not match; clients identified by REMOTE_ADDR',
        RequestOrigin::PROXY_REJECTED_BACKEND_UNSET => 'Frontend proxy credential sent but backend trust is not configured (unset or under 32 characters); clients identified by REMOTE_ADDR',
    ];

    public function __construct(
        private readonly RequestOrigin $requestOrigin,
        private readonly StructuredLogger $logger,
        private readonly string $stateDirectory
    ) {
    }

    public static function fromConfig(Config $config): self
    {
        return new self(new RequestOrigin($config), new StructuredLogger($config), (new RateLimiter($config))->storageDirectory());
    }

    public function check(Request $request): void
    {
        $status = $this->requestOrigin->proxySecretStatus($request);
        $message = self::MESSAGES[$status] ?? null;
        if ($message === null || !$this->claimLogSlot($status)) {
            return;
        }

        $this->logger->warning(self::EVENT, $message, [
            'result' => $status,
            'request_id' => $request->id(),
            'method' => $request->method,
            'path' => $request->path,
        ]);
    }

    /**
     * True when this request should log: no stamp yet, or the last log for this
     * reason is older than the interval. Fails open (logs) if the state can't
     * be read or written, since a missing warning is worse than a repeated one.
     */
    private function claimLogSlot(string $reason): bool
    {
        $dir = $this->stateDirectory;
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            return true;
        }

        $handle = @fopen($dir . '/proxy-secret-rejected-' . $reason . '.stamp', 'c+');
        if ($handle === false) {
            return true;
        }

        try {
            if (!flock($handle, LOCK_EX)) {
                return true;
            }

            $now = time();
            $last = (int) trim((string) stream_get_contents($handle));
            if ($last > 0 && $last <= $now && $now - $last < self::LOG_INTERVAL_SECONDS) {
                return false;
            }

            ftruncate($handle, 0);
            rewind($handle);
            fwrite($handle, (string) $now);
            fflush($handle);
            return true;
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }
}

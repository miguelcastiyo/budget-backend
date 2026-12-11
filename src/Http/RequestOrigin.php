<?php

declare(strict_types=1);

namespace App\Http;

use App\Core\Config;

/**
 * Single source of truth for where a request came from: the client IP used by
 * rate limiting, audit logs and sessions, and whether the client connection
 * was HTTPS.
 *
 * Forwarded values are honored only from a verified trusted proxy. The only
 * proxy in front of this API is the frontend's Next.js proxy on Vercel, whose
 * egress IPs are unpublished and shared by all Vercel tenants, so trust cannot
 * be established by source address. Instead the proxy presents a shared secret
 * (TRUSTED_PROXY_SECRET) in X-Budget-Proxy-Secret and passes the client IP it
 * observed in X-Budget-Client-IP. Every other request — direct browser calls,
 * native clients, monitors, attackers — is identified by REMOTE_ADDR alone,
 * and any forwarding headers it sends (including X-Forwarded-For and
 * X-Forwarded-Proto) are ignored.
 */
final class RequestOrigin
{
    public const SECRET_HEADER = 'X-Budget-Proxy-Secret';
    public const CLIENT_IP_HEADER = 'X-Budget-Client-IP';
    public const CLIENT_PROTO_HEADER = 'X-Budget-Client-Proto';
    public const PROXY_ABSENT = 'absent';
    public const PROXY_TRUSTED = 'trusted';
    public const PROXY_REJECTED_MISMATCH = 'mismatch';
    public const PROXY_REJECTED_BACKEND_UNSET = 'backend_secret_unset_or_weak';
    private const MIN_SECRET_LENGTH = 32;

    public function __construct(private readonly Config $config)
    {
    }

    public function clientIp(Request $request): string
    {
        $remote = trim((string) ($_SERVER['REMOTE_ADDR'] ?? ''));
        $remote = $remote !== '' ? $remote : 'unknown';

        if (!$this->isFromTrustedProxy($request)) {
            return $remote;
        }

        $forwarded = trim((string) ($request->header(self::CLIENT_IP_HEADER) ?? ''));
        return filter_var($forwarded, FILTER_VALIDATE_IP) !== false ? $forwarded : $remote;
    }

    public function isHttps(Request $request): bool
    {
        $https = strtolower((string) ($_SERVER['HTTPS'] ?? ''));
        if ($https === 'on' || $https === '1') {
            return true;
        }

        return $this->isFromTrustedProxy($request)
            && strtolower(trim((string) ($request->header(self::CLIENT_PROTO_HEADER) ?? ''))) === 'https';
    }

    public function isFromTrustedProxy(Request $request): bool
    {
        return $this->proxySecretStatus($request) === self::PROXY_TRUSTED;
    }

    /**
     * How the request's proxy secret was judged. Only PROXY_TRUSTED enables the
     * forwarded values; the two rejection results mean a proxy tried to identify
     * itself and failed, which is always a misconfiguration (or an attacker
     * guessing) and is reported by ProxyTrustMonitor.
     */
    public function proxySecretStatus(Request $request): string
    {
        $presented = (string) ($request->header(self::SECRET_HEADER) ?? '');
        if ($presented === '') {
            return self::PROXY_ABSENT;
        }

        $expected = (string) $this->config->get('TRUSTED_PROXY_SECRET', '');
        if (strlen($expected) < self::MIN_SECRET_LENGTH) {
            return self::PROXY_REJECTED_BACKEND_UNSET;
        }

        return hash_equals($expected, $presented) ? self::PROXY_TRUSTED : self::PROXY_REJECTED_MISMATCH;
    }
}

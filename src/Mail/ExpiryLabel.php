<?php

declare(strict_types=1);

namespace App\Mail;

/**
 * Describes when an emailed link expires without assuming the reader's time
 * zone: "in 30 minutes", "in 6 hours", "in 7 days, on December 17, 2026".
 * Long expiries also name the date, because the email may be read days later.
 */
final class ExpiryLabel
{
    public static function describe(string $expiresAtUtc, ?int $now = null): string
    {
        $now ??= time();
        $expires = strtotime($expiresAtUtc . (preg_match('/(Z|[+-]\d{2}:?\d{2}|UTC)$/i', trim($expiresAtUtc)) === 1 ? '' : ' UTC'));
        if ($expires === false) {
            return 'soon';
        }

        $seconds = $expires - $now;
        if ($seconds <= 60) {
            return 'in 1 minute';
        }
        if ($seconds < 3600) {
            return 'in ' . self::plural((int) ceil($seconds / 60), 'minute');
        }
        if ($seconds < 48 * 3600) {
            return 'in ' . self::plural((int) round($seconds / 3600), 'hour');
        }

        $date = (new \DateTimeImmutable('@' . $expires))->setTimezone(new \DateTimeZone('UTC'))->format('F j, Y');
        return 'in ' . self::plural((int) round($seconds / 86400), 'day') . ', on ' . $date;
    }

    private static function plural(int $count, string $unit): string
    {
        return $count . ' ' . $unit . ($count === 1 ? '' : 's');
    }
}

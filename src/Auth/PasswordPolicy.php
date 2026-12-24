<?php

declare(strict_types=1);

namespace App\Auth;

use App\Http\HttpException;

/**
 * The single rule for passwords a user sets: at invitation acceptance, reset
 * confirmation, and adding or changing the password sign-in method.
 *
 * Hashing uses bcrypt (PASSWORD_DEFAULT), which ignores every byte after the
 * 72nd. Longer passwords are rejected rather than silently truncated.
 *
 * Only applied when a password is set. Sign-in and reauthentication verify
 * against the stored hash without this check, so any password set before the
 * maximum existed keeps working.
 */
final class PasswordPolicy
{
    public const MIN_LENGTH = 8;
    public const MAX_BYTES = 72;

    public static function assertAcceptable(string $password, string $field = 'password'): void
    {
        if (str_contains($password, "\0") || !mb_check_encoding($password, 'UTF-8')) {
            throw self::invalid($field, 'must be valid UTF-8 without null characters');
        }

        if (mb_strlen($password, 'UTF-8') < self::MIN_LENGTH) {
            throw self::invalid($field, 'must be at least ' . self::MIN_LENGTH . ' characters');
        }

        if (strlen($password) > self::MAX_BYTES) {
            throw self::invalid($field, 'must be at most ' . self::MAX_BYTES . ' bytes');
        }
    }

    public static function hash(string $password, string $field = 'password'): string
    {
        self::assertAcceptable($password, $field);
        return password_hash($password, PASSWORD_DEFAULT);
    }

    private static function invalid(string $field, string $message): HttpException
    {
        return new HttpException(422, 'VALIDATION_ERROR', 'Request validation failed', [
            ['field' => $field, 'message' => $message],
        ]);
    }
}

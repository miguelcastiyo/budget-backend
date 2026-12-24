<?php

declare(strict_types=1);

namespace App\Support;

use App\Http\HttpException;

/**
 * Shared normalization rules for account profile fields returned by the auth
 * and profile endpoints: user preferences, avatar URLs and onboarding status.
 */
final class UserProfileRules
{
    private const THEMES = ['light', 'dark', 'system'];
    // Color themes.
    private const ACCENTS = ['sage', 'ocean', 'teal', 'plum', 'ink'];
    private const AVATAR_URL_MAX_LENGTH = 512;
    public const DISPLAY_NAME_MAX_LENGTH = 120;

    /** @return array{appearance: array{theme: string, accent: string}, onboarding: array{dismissed: bool}} */
    public static function defaultPreferences(): array
    {
        return [
            'appearance' => [
                'theme' => 'system',
                'accent' => 'sage',
            ],
            'onboarding' => [
                'dismissed' => false,
            ],
        ];
    }

    /**
     * Accepts the stored value (JSON string, decoded array or null) and always
     * returns a complete, valid preferences array.
     *
     * @return array{appearance: array{theme: string, accent: string}, onboarding: array{dismissed: bool}}
     */
    public static function normalizePreferences(mixed $raw): array
    {
        if (is_string($raw) && trim($raw) !== '') {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                return self::validatedPreferences($decoded);
            }
        }

        if (is_array($raw)) {
            return self::validatedPreferences($raw);
        }

        return self::defaultPreferences();
    }

    /**
     * @param array<string,mixed> $preferences
     * @return array{appearance: array{theme: string, accent: string}, onboarding: array{dismissed: bool}}
     */
    public static function validatedPreferences(array $preferences): array
    {
        $defaults = self::defaultPreferences();

        $appearance = is_array($preferences['appearance'] ?? null) ? $preferences['appearance'] : [];
        $theme = $appearance['theme'] ?? $defaults['appearance']['theme'];
        if (!in_array($theme, self::THEMES, true)) {
            $theme = $defaults['appearance']['theme'];
        }
        $accent = $appearance['accent'] ?? null;
        if (!self::isValidAccent($accent)) {
            $accent = $defaults['appearance']['accent'];
        }

        $onboarding = is_array($preferences['onboarding'] ?? null) ? $preferences['onboarding'] : [];
        $dismissed = is_bool($onboarding['dismissed'] ?? null)
            ? $onboarding['dismissed']
            : $defaults['onboarding']['dismissed'];

        return [
            'appearance' => [
                'theme' => $theme,
                'accent' => $accent,
            ],
            'onboarding' => [
                'dismissed' => $dismissed,
            ],
        ];
    }

    public static function isValidAccent(mixed $accent): bool
    {
        return in_array($accent, self::ACCENTS, true);
    }

    public static function validateDisplayName(mixed $value, string $field = 'display_name', bool $optional = false): string
    {
        $name = is_string($value) ? trim($value) : '';
        if ($optional && ($value === null || is_string($value)) && $name === '') {
            return '';
        }
        if ($name === '' || mb_strlen($name, 'UTF-8') > self::DISPLAY_NAME_MAX_LENGTH) {
            throw new HttpException(422, 'VALIDATION_ERROR', 'Request validation failed', [
                ['field' => $field, 'message' => 'is required and must be ' . self::DISPLAY_NAME_MAX_LENGTH . ' characters or fewer'],
            ]);
        }
        return $name;
    }

    /** Returns a trimmed http(s) URL of at most 512 characters, or null. */
    public static function normalizeAvatarUrl(?string $avatarUrl): ?string
    {
        if ($avatarUrl === null) {
            return null;
        }

        $candidate = trim($avatarUrl);
        if ($candidate === '' || strlen($candidate) > self::AVATAR_URL_MAX_LENGTH) {
            return null;
        }

        if (!filter_var($candidate, FILTER_VALIDATE_URL)) {
            return null;
        }

        $scheme = strtolower((string) parse_url($candidate, PHP_URL_SCHEME));
        if (!in_array($scheme, ['http', 'https'], true)) {
            return null;
        }

        return $candidate;
    }

    /**
     * Financial completion is encrypted-domain data and cannot be derived from
     * the account/profile endpoint, so onboarding only requires a display name.
     */
    public static function isOnboardingComplete(string $displayName): bool
    {
        return trim($displayName) !== '';
    }
}

<?php

declare(strict_types=1);

namespace App\Mail;

final class PasswordResetEmailTemplate
{
    public const SUBJECT = 'Reset your Budget password';
    public const FOOTNOTE = "If you didn't ask to reset your password, you can ignore this email. Your password won't change.";

    public static function html(string $resetUrl, string $expiresAt, string $displayName, ?int $now = null): string
    {
        $name = htmlspecialchars(self::greetingName($displayName), ENT_QUOTES, 'UTF-8');
        $bodyHtml = '<p style="margin: 0 0 12px 0;">Hi ' . $name . ',</p>'
            . '<p style="margin: 0;">Tap the button below to choose a new password for your Budget account.</p>';

        return EmailLayout::render(
            self::SUBJECT,
            'Use this link to choose a new Budget password.',
            'Reset your password',
            $bodyHtml,
            'Reset password',
            $resetUrl,
            'This link expires ' . ExpiryLabel::describe($expiresAt, $now) . '.',
            self::FOOTNOTE
        );
    }

    public static function text(string $resetUrl, string $expiresAt, string $displayName, ?int $now = null): string
    {
        return implode(PHP_EOL, [
            'Hi ' . self::greetingName($displayName) . ',',
            '',
            'Use this link to reset your Budget password:',
            $resetUrl,
            '',
            'This link expires ' . ExpiryLabel::describe($expiresAt, $now) . '.',
            '',
            self::FOOTNOTE,
        ]);
    }

    private static function greetingName(string $displayName): string
    {
        $name = trim($displayName);
        return $name !== '' ? $name : 'there';
    }
}

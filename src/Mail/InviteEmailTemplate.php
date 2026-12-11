<?php

declare(strict_types=1);

namespace App\Mail;

final class InviteEmailTemplate
{
    public const FOOTNOTE = 'If you were not expecting this invitation, you can ignore this email.';

    /** $body is the inviter's plain-text message. */
    public static function html(string $inviteUrl, string $expiresAt, string $body, ?int $now = null): string
    {
        $message = nl2br(htmlspecialchars($body, ENT_QUOTES, 'UTF-8'));
        $bodyHtml = '<div class="email-quote" style="padding: 16px; background-color: #f9fafb; border: 1px solid #e5e7eb; border-radius: 14px; font-size: 16px; line-height: 1.6; color: #374151;">' . $message . '</div>';

        return EmailLayout::render(
            "You're invited to Budget",
            "You've been invited to Budget. Accept to set up your account.",
            "You're invited to Budget",
            $bodyHtml,
            'Accept invitation',
            $inviteUrl,
            'This invitation expires ' . ExpiryLabel::describe($expiresAt, $now) . '.',
            self::FOOTNOTE
        );
    }

    public static function text(string $inviteUrl, string $expiresAt, string $body, ?int $now = null): string
    {
        return implode(PHP_EOL, [
            $body,
            '',
            'Accept invitation: ' . $inviteUrl,
            'This invitation expires ' . ExpiryLabel::describe($expiresAt, $now) . '.',
            '',
            self::FOOTNOTE,
        ]);
    }
}

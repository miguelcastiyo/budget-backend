<?php

declare(strict_types=1);

namespace App\Mail;

/**
 * Shared HTML layout for transactional emails, designed for phones first:
 * modest side padding so text keeps a readable width on a ~375px screen, a
 * full-width button that is easy to tap, the link repeated as plain text for
 * clients that block buttons, a preheader for the inbox preview line, and
 * light/dark colour schemes so iOS Mail does not invert the design.
 *
 * Every argument except $bodyHtml is plain text and is escaped here.
 * $bodyHtml must already be escaped by the caller.
 */
final class EmailLayout
{
    public static function render(
        string $title,
        string $preheader,
        string $heading,
        string $bodyHtml,
        string $buttonLabel,
        string $buttonUrl,
        string $expiryText,
        string $footnote
    ): string {
        $e = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
        $title = $e($title);
        $preheader = $e($preheader);
        $heading = $e($heading);
        $buttonLabel = $e($buttonLabel);
        $url = $e($buttonUrl);
        $expiryText = $e($expiryText);
        $footnote = $e($footnote);

        return <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <meta name="color-scheme" content="light dark">
  <meta name="supported-color-schemes" content="light dark">
  <meta name="format-detection" content="telephone=no, date=no, address=no, email=no">
  <title>{$title}</title>
  <style>
    :root { color-scheme: light dark; supported-color-schemes: light dark; }
    @media (prefers-color-scheme: dark) {
      .email-bg { background-color: #0f1113 !important; }
      .email-card { background-color: #1c1f23 !important; }
      .email-heading { color: #f3f4f6 !important; }
      .email-text { color: #d1d5db !important; }
      .email-muted { color: #9ca3af !important; }
      .email-quote { background-color: #24282d !important; border-color: #374151 !important; color: #e5e7eb !important; }
      .email-button { background-color: #f3f4f6 !important; color: #111827 !important; }
      .email-link { color: #93c5fd !important; }
    }
  </style>
</head>
<body class="email-bg" style="margin: 0; padding: 0; background-color: #f5f5f7; -webkit-text-size-adjust: 100%;">
  <div style="display: none; max-height: 0; overflow: hidden; opacity: 0; mso-hide: all;">{$preheader}</div>
  <table role="presentation" class="email-bg" cellpadding="0" cellspacing="0" border="0" style="width: 100%; background-color: #f5f5f7;">
    <tr>
      <td style="padding: 24px 12px;">
        <table role="presentation" class="email-card" cellpadding="0" cellspacing="0" border="0" style="width: 100%; max-width: 560px; margin: 0 auto; background-color: #ffffff; border-radius: 20px; font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif;">
          <tr>
            <td style="padding: 32px 24px 8px 24px; text-align: center;">
              <div style="width: 56px; height: 56px; line-height: 56px; margin: 0 auto 20px auto; background-color: #111827; border-radius: 16px; font-size: 28px; text-align: center;">&#128176;</div>
              <h1 class="email-heading" style="margin: 0 0 16px 0; font-size: 24px; line-height: 1.3; font-weight: 700; color: #111827;">{$heading}</h1>
            </td>
          </tr>
          <tr>
            <td class="email-text" style="padding: 0 24px 24px 24px; font-size: 16px; line-height: 1.6; color: #374151;">
              {$bodyHtml}
            </td>
          </tr>
          <tr>
            <td style="padding: 0 24px 16px 24px;">
              <a href="{$url}" class="email-button" style="display: block; padding: 16px 20px; background-color: #111827; color: #ffffff; border-radius: 14px; font-size: 17px; font-weight: 600; line-height: 1.2; text-align: center; text-decoration: none;">{$buttonLabel}</a>
            </td>
          </tr>
          <tr>
            <td class="email-muted" style="padding: 0 24px 24px 24px; font-size: 14px; line-height: 1.5; color: #6b7280; text-align: center;">{$expiryText}</td>
          </tr>
          <tr>
            <td class="email-muted" style="padding: 0 24px 16px 24px; font-size: 13px; line-height: 1.5; color: #6b7280;">
              If the button doesn't work, copy this link into your browser:<br>
              <a href="{$url}" class="email-link" style="color: #2563eb; word-break: break-all;">{$url}</a>
            </td>
          </tr>
          <tr>
            <td class="email-muted" style="padding: 0 24px 32px 24px; font-size: 13px; line-height: 1.5; color: #9ca3af;">{$footnote}</td>
          </tr>
        </table>
      </td>
    </tr>
  </table>
</body>
</html>
HTML;
    }
}

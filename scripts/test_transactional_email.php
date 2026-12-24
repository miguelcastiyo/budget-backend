<?php

declare(strict_types=1);

// Transactional email contract: phone-first layout, time-zone-free expiry
// wording, escaping of user-supplied text, and a plain-text link fallback.

use App\Core\Config;
use App\Http\HttpException;
use App\Mail\ExpiryLabel;
use App\Mail\Mailer;
use App\Mail\InviteEmailTemplate;
use App\Mail\PasswordResetEmailTemplate;

require __DIR__ . '/../src/bootstrap.php';

function check(bool $condition, string $message): void { if (!$condition) throw new RuntimeException($message); }

// Expiry wording, relative to a fixed "now".
$now = gmmktime(12, 0, 0, 12, 10, 2026);
$at = static fn(int $secondsFromNow): string => gmdate('Y-m-d H:i:s', $now + $secondsFromNow);
$cases = [
    [30, 'in 1 minute'],
    [30 * 60, 'in 30 minutes'],
    [30 * 60 - 1, 'in 30 minutes'],
    [61 * 60, 'in 1 hour'],
    [6 * 3600, 'in 6 hours'],
    [24 * 3600 - 5, 'in 24 hours'],
    [7 * 86400, 'in 7 days, on December 17, 2026'],
    [30 * 86400, 'in 30 days, on January 9, 2027'],
];
foreach ($cases as [$seconds, $expected]) {
    $actual = ExpiryLabel::describe($at($seconds), $now);
    check($actual === $expected, "expiry {$seconds}s: expected '{$expected}', got '{$actual}'");
}
check(ExpiryLabel::describe(gmdate('c', $now + 7200), $now) === 'in 2 hours', 'ISO-8601 expiry with offset is understood');
check(ExpiryLabel::describe('not a date', $now) === 'soon', 'unparseable expiry degrades gracefully');

/** Layout properties every transactional email must have. */
function checkLayout(string $html, string $url, string $label): void
{
    $escapedUrl = htmlspecialchars($url, ENT_QUOTES, 'UTF-8');
    check(str_contains($html, '<meta name="viewport" content="width=device-width, initial-scale=1.0">'), "{$label}: missing viewport meta");
    check(str_contains($html, '<meta name="color-scheme" content="light dark">') && str_contains($html, 'prefers-color-scheme: dark'), "{$label}: missing dark-mode support");
    check(substr_count($html, 'href="' . $escapedUrl . '"') === 2, "{$label}: button and plain-text fallback must both link to the URL");
    check(str_contains($html, '>' . $escapedUrl . '</a>'), "{$label}: URL is not shown as copyable text");
    check(preg_match('/class="email-button" style="display: block;/', $html) === 1, "{$label}: button is not full width");
    check(!str_contains($html, '48px'), "{$label}: wide desktop side padding is back");
    check(preg_match('/padding: 0 24px/', $html) === 1, "{$label}: phone-sized side padding missing");
    foreach (['PST', 'PDT', 'Pacific', 'America/Los_Angeles'] as $zone) check(!str_contains($html, $zone), "{$label}: expiry is tied to a time zone ({$zone})");
    check(str_contains($html, 'display: none; max-height: 0'), "{$label}: inbox preheader missing");
}

// Invitation: the inviter's message is escaped, line breaks are kept.
$inviteUrl = 'https://budget.example.test/invite/tok%2Fen?x=1&y=2';
$inviteBody = "Hey <b>friend</b> & family\nJoin me on Budget <script>alert(1)</script>";
$inviteHtml = InviteEmailTemplate::html($inviteUrl, $at(7 * 86400), $inviteBody, $now);
checkLayout($inviteHtml, $inviteUrl, 'invite');
check(!str_contains($inviteHtml, '<script>') && !str_contains($inviteHtml, '<b>friend</b>'), 'invite: inviter message is not escaped');
check(str_contains($inviteHtml, 'Hey &lt;b&gt;friend&lt;/b&gt; &amp; family<br />'), 'invite: inviter message lost escaping or line breaks');
check(str_contains($inviteHtml, 'This invitation expires in 7 days, on December 17, 2026.'), 'invite: expiry wording missing');
check(str_contains($inviteHtml, '>Accept invitation</a>'), 'invite: button label missing');
$inviteText = InviteEmailTemplate::text($inviteUrl, $at(7 * 86400), $inviteBody, $now);
check(str_contains($inviteText, 'Accept invitation: ' . $inviteUrl . PHP_EOL), 'invite text: link missing or not followed by a line break');
check(str_contains($inviteText, 'This invitation expires in 7 days, on December 17, 2026.'), 'invite text: expiry wording missing');

// Password reset: greeting is escaped, defaults to "there", expiry is relative.
$resetUrl = 'https://budget.example.test/password-reset/abc123';
$resetHtml = PasswordResetEmailTemplate::html($resetUrl, $at(30 * 60), 'Ana <img src=x>', $now);
checkLayout($resetHtml, $resetUrl, 'reset');
check(str_contains($resetHtml, 'Hi Ana &lt;img src=x&gt;,') && !str_contains($resetHtml, '<img'), 'reset: display name is not escaped');
check(str_contains($resetHtml, 'This link expires in 30 minutes.'), 'reset: expiry wording missing');
check(str_contains($resetHtml, '>Reset password</a>'), 'reset: button label missing');
check(str_contains(PasswordResetEmailTemplate::html($resetUrl, $at(1800), '   ', $now), 'Hi there,'), 'reset: blank name does not fall back to "there"');
$resetText = PasswordResetEmailTemplate::text($resetUrl, $at(30 * 60), 'Ana', $now);
check(str_contains($resetText, PHP_EOL . $resetUrl . PHP_EOL) && str_contains($resetText, 'This link expires in 30 minutes.'), 'reset text: link or expiry missing');

// Mail delivery coverage with a local destination and no provider credentials.
$mailDir = sys_get_temp_dir() . '/budget-mail-test-' . bin2hex(random_bytes(6));
mkdir($mailDir, 0700);
try {
    putenv('MAIL_TRANSPORT=log');
    putenv('MAIL_LOG_PATH=' . $mailDir . '/mail.jsonl');
    $mailer = new Mailer(Config::load($mailDir));
    $mailer->send('recipient@example.test', 'Test', 'Synthetic mail body');
    $entry = json_decode(file_get_contents($mailDir . '/mail.jsonl'), true, 512, JSON_THROW_ON_ERROR);
    check($entry['to'] === 'recipient@example.test' && $entry['text'] === 'Synthetic mail body', 'log transport did not append a valid entry');

    foreach ([['log', $mailDir, 'Could not write mail log'], ['invalid', $mailDir . '/mail.jsonl', 'MAIL_TRANSPORT must be log or resend']] as [$transport, $target, $message]) {
        putenv('MAIL_TRANSPORT=' . $transport);
        putenv('MAIL_LOG_PATH=' . $target);
        try {
            (new Mailer(Config::load($mailDir)))->send('recipient@example.test', 'Test', 'Synthetic mail body');
            throw new RuntimeException('invalid mail delivery reported success');
        } catch (HttpException $e) {
            check($e->status === 500 && $e->getMessage() === $message, 'unexpected mail delivery failure');
        }
    }
} finally {
    @unlink($mailDir . '/mail.jsonl');
    rmdir($mailDir);
}

echo "Transactional email contract passed\n";

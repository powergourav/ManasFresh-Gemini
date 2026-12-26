<?php

declare(strict_types=1);

namespace ManasFresh\Services;

use ManasFresh\Core\Database;
use ManasFresh\Core\Settings;
use ManasFresh\Core\Time;
use PHPMailer\PHPMailer\PHPMailer;
use Throwable;

/**
 * Transactional email outbox (Section 15) + PHPMailer SMTP dispatcher.
 */
final class Email
{
    public const MAX_ATTEMPTS = 5;

    /**
     * Queues an email inside the current DB transaction. Deduplicated by SHA-256(dedupeSource).
     */
    public static function queue(
        string $dedupeSource,
        string $toEmail,
        string $toName,
        string $template,
        string $subject,
        string $bodyHtml,
        string $bodyText,
        ?string $relatedType = null,
        ?string $relatedId = null,
        ?string $sendAfterSql = null
    ): bool {
        $toEmail = trim($toEmail);
        if ($toEmail === '' || filter_var($toEmail, FILTER_VALIDATE_EMAIL) === false) {
            return false;
        }
        $dedupeKey = hash('sha256', $dedupeSource);
        $affected = Database::execute(
            'INSERT IGNORE INTO email_outbox
             (dedupe_key, to_email, to_name, template, subject, body_html, body_text, related_type, related_id, status, send_after)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, \'queued\', ?)',
            [
                $dedupeKey,
                $toEmail,
                mb_substr(trim($toName), 0, 150),
                mb_substr($template, 0, 80),
                mb_substr($subject, 0, 255),
                $bodyHtml,
                $bodyText,
                $relatedType,
                $relatedId,
                $sendAfterSql ?? Time::nowUtcSql(),
            ]
        );
        return $affected > 0;
    }

    public static function wrapHtml(string $title, string $contentHtml): string
    {
        $siteName = htmlspecialchars(Settings::get('site_name', 'ManasFresh'), ENT_QUOTES, 'UTF-8');
        $safeTitle = htmlspecialchars($title, ENT_QUOTES, 'UTF-8');
        $footerAddr = htmlspecialchars(Settings::get('site_address', 'India'), ENT_QUOTES, 'UTF-8');

        return <<<HTML
<!doctype html>
<html lang="en">
<head><meta charset="utf-8"><title>{$safeTitle}</title></head>
<body style="margin:0;padding:24px;background:#f5f3ee;font-family:system-ui,-apple-system,Segoe UI,Roboto,sans-serif;color:#1e2923;">
  <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="max-width:600px;margin:0 auto;background:#ffffff;border-radius:12px;overflow:hidden;border:1px solid #e4e0d5;">
    <tr>
      <td style="background:#2d5039;color:#ffffff;padding:20px 28px;">
        <h1 style="margin:0;font-size:20px;letter-spacing:0.3px;">{$siteName}</h1>
      </td>
    </tr>
    <tr>
      <td style="padding:28px;line-height:1.6;font-size:15px;">
        <h2 style="margin:0 0 14px;font-size:18px;color:#1e2923;">{$safeTitle}</h2>
        {$contentHtml}
      </td>
    </tr>
    <tr>
      <td style="background:#f8f6f1;padding:16px 28px;font-size:12px;color:#5c6860;border-top:1px solid #e4e0d5;">
        {$siteName} &middot; {$footerAddr}<br>
        This is an automated notification email.
      </td>
    </tr>
  </table>
</body>
</html>
HTML;
    }

    public static function queueAdminAlert(string $eventKey, string $subject, string $bodyHtml, string $bodyText, ?string $relatedType = null, ?string $relatedId = null): void
    {
        $adminEmail = trim(Settings::get('admin_notification_email', ''));
        if ($adminEmail === '') {
            return;
        }
        self::queue(
            'admin:' . $eventKey,
            $adminEmail,
            'Store Admin',
            'admin_alert',
            $subject,
            self::wrapHtml($subject, $bodyHtml),
            $bodyText,
            $relatedType,
            $relatedId
        );
    }

    /**
     * Dispatches pending queued emails via PHPMailer. Respects smtp_enabled = 0.
     *
     * @return array{sent: int, failed: int, skipped: int}
     */
    public static function processQueue(int $batchSize = 25): array
    {
        if (!Settings::getBool('smtp_enabled', false)) {
            return ['sent' => 0, 'failed' => 0, 'skipped' => 1];
        }

        $host = trim(Settings::get('smtp_host', ''));
        $fromEmail = trim(Settings::get('smtp_from_email', ''));
        if ($host === '' || $fromEmail === '') {
            return ['sent' => 0, 'failed' => 0, 'skipped' => 1];
        }

        $nowSql = Time::nowUtcSql();
        $rows = Database::fetchAll(
            "SELECT * FROM email_outbox
             WHERE status = 'queued' AND send_after <= ? AND attempts < ?
             ORDER BY id ASC LIMIT " . max(1, min(100, $batchSize)),
            [$nowSql, self::MAX_ATTEMPTS]
        );

        $sent = 0;
        $failed = 0;

        foreach ($rows as $row) {
            $id = (int) $row['id'];
            $attempts = (int) $row['attempts'] + 1;
            try {
                $mailer = self::buildMailer();
                $mailer->addAddress((string) $row['to_email'], (string) ($row['to_name'] ?? ''));
                $mailer->Subject = (string) $row['subject'];
                $mailer->isHTML(true);
                $mailer->Body = (string) $row['body_html'];
                $mailer->AltBody = (string) $row['body_text'];
                $mailer->send();

                Database::execute(
                    "UPDATE email_outbox SET status = 'sent', attempts = ?, sent_at = ?, last_error = NULL WHERE id = ?",
                    [$attempts, Time::nowUtcSql(), $id]
                );
                $sent++;
            } catch (Throwable $e) {
                $err = mb_substr($e->getMessage(), 0, 490);
                if ($attempts >= self::MAX_ATTEMPTS) {
                    Database::execute(
                        "UPDATE email_outbox SET status = 'failed', attempts = ?, last_error = ? WHERE id = ?",
                        [$attempts, $err, $id]
                    );
                } else {
                    // Exponential backoff: 2m, 8m, 32m, 128m
                    $delaySeconds = 120 * (4 ** ($attempts - 1));
                    Database::execute(
                        "UPDATE email_outbox SET attempts = ?, last_error = ?, send_after = ? WHERE id = ?",
                        [$attempts, $err, Time::addSecondsSql($delaySeconds), $id]
                    );
                }
                $failed++;
            }
        }

        return ['sent' => $sent, 'failed' => $failed, 'skipped' => 0];
    }

    public static function retry(int $emailId): void
    {
        Database::execute(
            "UPDATE email_outbox
             SET status = 'queued', attempts = 0, last_error = NULL, send_after = ?
             WHERE id = ? AND status = 'failed'",
            [Time::nowUtcSql(), $emailId]
        );
    }

    private static function buildMailer(): PHPMailer
    {
        $mailer = new PHPMailer(true);
        $mailer->isSMTP();
        $mailer->CharSet = 'UTF-8';
        $mailer->Host = Settings::get('smtp_host', '');
        $mailer->Port = Settings::getInt('smtp_port', 587);
        $mailer->Timeout = 15;

        $username = Settings::get('smtp_username', '');
        $password = Settings::get('smtp_password', '');
        if ($username !== '') {
            $mailer->SMTPAuth = true;
            $mailer->Username = $username;
            $mailer->Password = $password;
        } else {
            $mailer->SMTPAuth = false;
        }

        $enc = strtolower(Settings::get('smtp_encryption', 'tls'));
        if ($enc === 'ssl') {
            $mailer->SMTPSecure = PHPMailer::ENCRYPTION_SMTPS;
        } elseif ($enc === 'tls') {
            $mailer->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
        } else {
            $mailer->SMTPSecure = '';
            $mailer->SMTPAutoTLS = false;
        }

        $mailer->setFrom(
            Settings::get('smtp_from_email', ''),
            Settings::get('smtp_from_name', Settings::get('site_name', 'ManasFresh'))
        );

        return $mailer;
    }
}

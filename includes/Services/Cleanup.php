<?php

declare(strict_types=1);

namespace ManasFresh\Services;

use ManasFresh\Core\Config;
use ManasFresh\Core\Database;
use ManasFresh\Core\RateLimiter;
use ManasFresh\Core\Settings;
use ManasFresh\Core\Time;

/**
 * Daily retention cleanup job run by bin/cleanup.php (Section 21).
 * Never touches orders, order_items, order_payments, wallet_transactions, or order_status_logs.
 */
final class Cleanup
{
    /**
     * @return array<string, int>
     */
    public static function run(): array
    {
        $stats = [];

        $otpDays = max(1, Settings::getInt('retention_otp_days', 30));
        $proofDays = max(365, Settings::getInt('retention_proof_days', 2190)); // 6 years GST statutory retention
        $payoutDays = max(30, Settings::getInt('retention_payout_details_days', 180));
        $emailDays = max(7, Settings::getInt('retention_email_days', 90));
        $auditDays = max(30, Settings::getInt('retention_audit_days', 365));
        $tempHours = max(1, Settings::getInt('retention_temp_upload_hours', 24));

        // Expired OTP attempts
        $stats['otp_deleted'] = Database::execute(
            'DELETE FROM otp_attempts WHERE expires_at < ?',
            [Time::addDaysSql(-$otpDays)]
        );

        // Expired idempotency keys
        $stats['idempotency_deleted'] = Database::execute(
            'DELETE FROM idempotency_keys WHERE expires_at < ?',
            [Time::nowUtcSql()]
        );

        // Queued emails older than 30 days -> failed
        $stats['stale_emails_failed'] = Database::execute(
            "UPDATE email_outbox SET status = 'failed', last_error = 'Aged out after 30 days in queue'
             WHERE status = 'queued' AND created_at < ?",
            [Time::addDaysSql(-30)]
        );

        // Sent / failed emails older than retention_email_days
        $stats['emails_deleted'] = Database::execute(
            "DELETE FROM email_outbox WHERE status IN ('sent', 'failed') AND created_at < ?",
            [Time::addDaysSql(-$emailDays)]
        );

        // Audit logs older than retention_audit_days
        $stats['audit_deleted'] = Database::execute(
            'DELETE FROM admin_audit_logs WHERE created_at < ?',
            [Time::addDaysSql(-$auditDays)]
        );

        // Clear payout_details on approved withdrawals older than retention_payout_details_days
        $stats['payout_details_cleared'] = Database::execute(
            "UPDATE wallet_requests
             SET payout_details = NULL
             WHERE request_type = 'withdrawal' AND status = 'approved'
               AND payout_details IS NOT NULL AND approved_at < ?",
            [Time::addDaysSql(-$payoutDays)]
        );

        // Clear proofs on cancelled top-ups (30d), rejected top-ups (180d), approved top-ups (proofDays)
        $stats['topup_proofs_deleted'] = 0;
        $proofRules = [
            ['status' => 'cancelled', 'col' => 'cancelled_at', 'days' => 30],
            ['status' => 'rejected', 'col' => 'rejected_at', 'days' => 180],
            ['status' => 'approved', 'col' => 'approved_at', 'days' => $proofDays],
        ];
        foreach ($proofRules as $rule) {
            $rows = Database::fetchAll(
                "SELECT id, payment_proof FROM wallet_requests
                 WHERE request_type = 'topup' AND status = ? AND payment_proof IS NOT NULL AND {$rule['col']} < ?
                 LIMIT 200",
                [$rule['status'], Time::addDaysSql(-$rule['days'])]
            );
            foreach ($rows as $row) {
                $path = Config::proofsDir() . '/' . basename((string) $row['payment_proof']);
                if (is_file($path)) {
                    @unlink($path);
                }
                Database::execute('UPDATE wallet_requests SET payment_proof = NULL WHERE id = ?', [(int) $row['id']]);
                $stats['topup_proofs_deleted']++;
            }
        }

        // Order payment proofs on terminal orders older than proofDays (6 years)
        $stats['order_proofs_deleted'] = 0;
        $ordProofs = Database::fetchAll(
            "SELECT op.id, op.proof_file
             FROM order_payments op
             INNER JOIN orders o ON o.id = op.order_id
             WHERE op.proof_file IS NOT NULL
               AND o.order_status IN ('delivered', 'returned', 'cancelled')
               AND COALESCE(o.delivered_at, o.returned_at, o.cancelled_at) < ?
             LIMIT 200",
            [Time::addDaysSql(-$proofDays)]
        );
        foreach ($ordProofs as $row) {
            $path = Config::proofsDir() . '/' . basename((string) $row['proof_file']);
            if (is_file($path)) {
                @unlink($path);
            }
            Database::execute('UPDATE order_payments SET proof_file = NULL WHERE id = ?', [(int) $row['id']]);
            $stats['order_proofs_deleted']++;
        }

        // Temp uploads > 24h
        $stats['temp_files_deleted'] = self::pruneOldFiles(MANASFRESH_ROOT . '/storage/temp', $tempHours * 3600);

        // Rate limit cache files > 2h
        $stats['ratelimit_files_deleted'] = self::pruneOldFiles(RateLimiter::dir(), 7200);

        // Expired Firebase cert cache
        $fbCache = Firebase::cacheFile();
        if (is_file($fbCache)) {
            $raw = @file_get_contents($fbCache);
            $decoded = is_string($raw) ? json_decode($raw, true) : null;
            if (is_array($decoded) && (int) ($decoded['expires_at'] ?? 0) < time()) {
                @unlink($fbCache);
                $stats['firebase_cache_cleared'] = 1;
            }
        }

        return $stats;
    }

    private static function pruneOldFiles(string $dir, int $maxAgeSeconds): int
    {
        if (!is_dir($dir)) {
            return 0;
        }
        $cutoff = time() - $maxAgeSeconds;
        $deleted = 0;
        foreach (glob($dir . '/*') ?: [] as $file) {
            if (!is_file($file) || str_ends_with($file, '.gitkeep') || str_ends_with($file, '.htaccess')) {
                continue;
            }
            if (@filemtime($file) < $cutoff) {
                if (@unlink($file)) {
                    $deleted++;
                }
            }
        }
        return $deleted;
    }
}

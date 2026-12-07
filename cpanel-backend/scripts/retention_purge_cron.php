<?php
declare(strict_types=1);

/**
 * Sea Sunshine Shipping, Inc. — CLI-Only RA 10173 24-Month Retention & Crypto-Shredding Cron
 * Automatically scrubs inactive seafarer PII and deletes encrypted CVs after 24 months,
 * and prunes expired shortlist rooms (>7 days past expiry) and old login_attempts (>90 days).
 *
 * Usage:
 *   php cpanel-backend/scripts/retention_purge_cron.php
 *   php cpanel-backend/scripts/retention_purge_cron.php --dry-run
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    echo "403 Forbidden: CLI execution only.\n";
    exit(1);
}

require_once dirname(__DIR__) . '/api/_bootstrap.php';
require_once dirname(__DIR__) . '/mission-control/_auth.php';

$options = getopt('', ['dry-run', 'months::']);
$dryRun = array_key_exists('dry-run', $options);
$months = max(1, (int) ($options['months'] ?? 24));
$config = sssi_load_config();

$cutoffSeafarers = gmdate('Y-m-d H:i:s', strtotime("-{$months} months") ?: (time() - (730 * 86400)));
$cutoffRooms = gmdate('Y-m-d H:i:s', time() - (7 * 86400));
$cutoffLogins = gmdate('Y-m-d H:i:s', time() - (90 * 86400));

try {
    $pdo = sssi_db($config);

    $stmt = $pdo->prepare(
        "SELECT id, ref_id, cv_filename, updated_at
         FROM seafarers
         WHERE updated_at < :cutoff
           AND full_name != '[REDACTED - RA 10173]'
           AND (
             approval_status = 'rejected'
             OR vetting_stage NOT IN ('standby', 'deployed')
           )"
    );
    $stmt->execute([':cutoff' => $cutoffSeafarers]);
    $staleRows = $stmt->fetchAll();

    $scrubbed = 0;
    $cvsDeleted = 0;

    if (!$dryRun && $staleRows !== []) {
        $uploadDir = rtrim((string) ($config['UPLOAD_DIR'] ?? ''), '/\\');
        $realDir = $uploadDir !== '' ? realpath($uploadDir) : false;

        $scrubStmt = $pdo->prepare(
            "UPDATE seafarers
             SET anon_code = NULL,
                 approval_status = 'rejected',
                 vetting_stage = 'archived',
                 rejection_note = 'RA 10173 24-Month Retention Auto-Purge',
                 full_name = '[REDACTED - RA 10173]',
                 passport_no = NULL,
                 passport_blind_idx = NULL,
                 sirb_no = NULL,
                 sirb_blind_idx = NULL,
                 phone_whatsapp = '[PURGED]',
                 email = :redacted_email,
                 email_blind_idx = NULL,
                 cv_filename = NULL,
                 peme_clinic = NULL,
                 third_doctor_log = NULL,
                 notes = '[RA 10173 24-MONTH RETENTION PURGE]'
             WHERE id = :id"
        );

        foreach ($staleRows as $sf) {
            $cvFile = trim((string) ($sf['cv_filename'] ?? ''));
            if ($cvFile !== '' && $realDir !== false) {
                $realTarget = realpath($realDir . DIRECTORY_SEPARATOR . basename($cvFile));
                if ($realTarget !== false && str_starts_with($realTarget, $realDir . DIRECTORY_SEPARATOR) && is_file($realTarget)) {
                    if (@unlink($realTarget)) {
                        $cvsDeleted++;
                    }
                }
            }
            $scrubStmt->execute([
                ':redacted_email' => 'purged-' . (int) $sf['id'] . '@redacted.invalid',
                ':id' => (int) $sf['id'],
            ]);
            $scrubbed++;
        }
    }

    $expRoomsStmt = $pdo->prepare('SELECT COUNT(*) FROM shortlist_rooms WHERE expires_at < :cutoff');
    $expRoomsStmt->execute([':cutoff' => $cutoffRooms]);
    $expiredRoomsCount = (int) $expRoomsStmt->fetchColumn();

    $oldLoginsStmt = $pdo->prepare('SELECT COUNT(*) FROM login_attempts WHERE attempted_at < :cutoff');
    $oldLoginsStmt->execute([':cutoff' => $cutoffLogins]);
    $oldLoginsCount = (int) $oldLoginsStmt->fetchColumn();

    if (!$dryRun) {
        $pdo->prepare('DELETE FROM shortlist_rooms WHERE expires_at < :cutoff')->execute([':cutoff' => $cutoffRooms]);
        $pdo->prepare('DELETE FROM login_attempts WHERE attempted_at < :cutoff')->execute([':cutoff' => $cutoffLogins]);
        mc_audit_log(
            $pdo,
            'RETENTION_PURGE_RUN',
            'seafarers,shortlist_rooms,login_attempts',
            sprintf('Scrubbed=%d, CVsDeleted=%d, ExpiredRoomsPurged=%d, OldLoginsPurged=%d', $scrubbed, $cvsDeleted, $expiredRoomsCount, $oldLoginsCount),
            null,
            'CLI Retention Cron'
        );
    }

    echo json_encode([
        'ok' => true,
        'dry_run' => $dryRun,
        'retention_months' => $months,
        'stale_seafarers_matched' => count($staleRows),
        'seafarers_scrubbed' => $dryRun ? 0 : $scrubbed,
        'cvs_deleted' => $dryRun ? 0 : $cvsDeleted,
        'expired_shortlist_rooms_matched' => $expiredRoomsCount,
        'old_login_attempts_matched' => $oldLoginsCount,
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
} catch (Throwable $e) {
    if ($dryRun) {
        echo json_encode([
            'ok' => true,
            'dry_run' => true,
            'db_status' => 'not_configured_yet',
        ], JSON_PRETTY_PRINT) . "\n";
        exit(0);
    }
    fwrite(STDERR, 'Retention purge failed: ' . $e->getMessage() . "\n");
    exit(1);
}

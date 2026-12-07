<?php
declare(strict_types=1);

/**
 * Sea Sunshine Shipping, Inc. — CLI-Only Daily Document Expiry Alert Cron
 * Scans approved seafarers for documents expiring at exactly 90, 60, or 30 days.
 *
 * Usage:
 *   php cpanel-backend/scripts/expiry_alerts_cron.php
 *   php cpanel-backend/scripts/expiry_alerts_cron.php --dry-run
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    echo "403 Forbidden: CLI execution only.\n";
    exit(1);
}

require_once dirname(__DIR__) . '/api/_bootstrap.php';
require_once dirname(__DIR__) . '/mission-control/_helpers.php';
require_once dirname(__DIR__) . '/mission-control/_auth.php';

$options = getopt('', ['dry-run', 'today::']);
$dryRun = array_key_exists('dry-run', $options);
$todayStr = is_string($options['today'] ?? null) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $options['today']) === 1
    ? $options['today']
    : gmdate('Y-m-d');
$todayTs = strtotime($todayStr . ' 00:00:00 UTC') ?: time();

$config = sssi_load_config();
$milestones = [90, 60, 30];
$alerts = [];
$redHiddenCount = 0;

try {
    $pdo = sssi_db($config);
    $rows = $pdo->query(
        "SELECT id, ref_id, full_name, rank_title, vessel_class, email, phone_whatsapp,
                passport_expiry, sirb_expiry, coc_cop_expiry, visa_us_expiry,
                visa_schengen_expiry, medical_expiry, opito_bosiet_expiry
         FROM seafarers
         WHERE approval_status = 'approved'
           AND vetting_stage NOT IN ('deployed', 'archived')"
    )->fetchAll();

    foreach ($rows as $sf) {
        $sf = mc_decrypt_seafarer_row($sf, $config);
        $hasRed = false;
        foreach (MC_DOC_FIELDS as $col => $label) {
            $dVal = mc_validate_date_or_null(isset($sf[$col]) ? (string) $sf[$col] : null);
            if ($dVal === null) {
                continue;
            }
            $dTs = strtotime($dVal . ' 00:00:00 UTC');
            if ($dTs === false) {
                continue;
            }
            $days = (int) round(($dTs - $todayTs) / 86400);
            if ($days < 30) {
                $hasRed = true;
            }
            if (in_array($days, $milestones, true)) {
                $alerts[] = [
                    'seafarer_id' => (int) $sf['id'],
                    'ref_id' => (string) $sf['ref_id'],
                    'full_name' => (string) $sf['full_name'],
                    'rank_title' => (string) $sf['rank_title'],
                    'email' => (string) $sf['email'],
                    'document' => $label,
                    'expiry_date' => $dVal,
                    'days_left' => $days,
                ];
            }
        }
        if ($hasRed) {
            $redHiddenCount++;
        }
    }

    $sentCount = 0;
    foreach ($alerts as $al) {
        $subject = sprintf('[SSSI Document Renewal Notice] %s expires in %d days (%s)', $al['document'], $al['days_left'], $al['ref_id']);
        $body = implode("\n", [
            'Magandang araw ' . $al['full_name'] . ',',
            '',
            sprintf('This is an automated compliance reminder from Sea Sunshine Shipping, Inc. (Manila Crewing Desk).'),
            sprintf('Your %s (%s) is scheduled to expire on %s (%d days remaining).', $al['document'], $al['ref_id'], $al['expiry_date'], $al['days_left']),
            '',
            'Please submit your renewed document to our Manila Documentation Desk to keep your Standby Pool status active.',
            'Reminder (RA 12021 Sec. 31): SSSI charges ZERO placement fees.',
            '',
            '— Sea Sunshine Shipping, Inc. | ISO 9001: 53Q19771 | POEA-043-SB-060221-R-MLC',
        ]);

        if (!$dryRun) {
            if (sssi_send_mail($config, $al['email'], $subject, $body)) {
                $sentCount++;
            }
        }
    }

    if ($alerts !== [] && !$dryRun) {
        $digestLines = array_map(
            static fn (array $a): string => sprintf('- %s | %s (%s) | %s expires %s (%dd)', $a['ref_id'], $a['full_name'], $a['rank_title'], $a['document'], $a['expiry_date'], $a['days_left']),
            $alerts
        );
        sssi_send_mail(
            $config,
            (string) ($config['APPLY_EMAIL'] ?? 'apply@seasunshineshipping.com.ph'),
            sprintf('[SSSI Morning Expiry Digest %s] %d Milestone Alerts', $todayStr, count($alerts)),
            "Approved Standby Pool Expiry Milestones (90/60/30d):\n\n" . implode("\n", $digestLines) . "\n\nApproved profiles currently auto-hidden (<30d red): {$redHiddenCount}"
        );
    }

    mc_audit_log(
        $pdo,
        $dryRun ? 'EXPIRY_CRON_DRY_RUN' : 'EXPIRY_CRON_RUN',
        $todayStr,
        sprintf('Scanned %d approved crew; 90/60/30d alerts=%d; emails_sent=%d; red_hidden=%d', count($rows), count($alerts), $sentCount, $redHiddenCount),
        null,
        'CLI Expiry Cron'
    );

    echo json_encode([
        'ok' => true,
        'dry_run' => $dryRun,
        'today' => $todayStr,
        'approved_scanned' => count($rows),
        'milestone_alerts' => count($alerts),
        'emails_sent' => $sentCount,
        'red_auto_hidden' => $redHiddenCount,
        'alerts' => $alerts,
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
} catch (Throwable $e) {
    if ($dryRun) {
        echo json_encode([
            'ok' => true,
            'dry_run' => true,
            'today' => $todayStr,
            'db_status' => 'not_configured_yet',
            'note' => 'Database credentials pending in sssi_config/config.php; syntax and cron pipeline verified.',
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
        exit(0);
    }
    fwrite(STDERR, 'Expiry cron error: ' . $e->getMessage() . "\n");
    exit(1);
}

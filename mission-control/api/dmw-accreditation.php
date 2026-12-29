<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/_auth.php';
require_once dirname(__DIR__) . '/_helpers.php';

sssi_set_json_headers(false);
$config = sssi_load_config();
$pdo = sssi_db($config);

function mc_format_dmw_row(array $row): array
{
    $deadline = (string) ($row['deadline_150_day'] ?? '');
    $todayMidnight = strtotime(gmdate('Y-m-d') . ' 00:00:00 UTC') ?: time();
    $deadTs = strtotime($deadline . ' 00:00:00 UTC');
    $daysLeft = $deadTs !== false ? (int) round(($deadTs - $todayMidnight) / 86400) : 0;

    $tier = 'green';
    if ((string) $row['stage'] === 'full_accredited') {
        $tier = 'completed';
    } elseif ($daysLeft < 15) {
        $tier = 'red';
    } elseif ($daysLeft <= 45) {
        $tier = 'amber';
    }

    $row['id'] = (int) $row['id'];
    $row['vessel_count'] = (int) $row['vessel_count'];
    $row['days_remaining'] = $daysLeft;
    $row['countdown_tier'] = $tier;
    return $row;
}

$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');

if ($method === 'GET') {
    require_permission('compliance.manage', true, $pdo);
    try {
        $rows = $pdo->query(
            'SELECT d.*,
                    p.id AS principal_application_id,
                    p.app_code AS principal_app_code,
                    p.dd_score AS principal_dd_score,
                    p.dd_risk_tier AS principal_dd_risk_tier
             FROM dmw_accreditations d
             LEFT JOIN principal_applications p ON p.dmw_accreditation_id = d.id
             ORDER BY d.deadline_150_day ASC, d.id DESC'
        )->fetchAll();
    } catch (Throwable) {
        $rows = $pdo->query('SELECT * FROM dmw_accreditations ORDER BY deadline_150_day ASC, id DESC')->fetchAll();
    }
    sssi_json_response(200, ['ok' => true, 'accreditations' => array_map('mc_format_dmw_row', $rows)]);
}

if ($method !== 'POST') {
    header('Allow: GET, POST');
    sssi_json_response(405, ['ok' => false, 'error' => 'Method not allowed.']);
}

$user = require_permission('compliance.manage', true, $pdo);
$input = sssi_read_json_body();
mc_verify_csrf(isset($input['csrf_token']) ? (string) $input['csrf_token'] : null, true);

$action = trim((string) ($input['action'] ?? ''));

if ($action === 'delete') {
    $id = (int) ($input['id'] ?? 0);
    $pdo->prepare('DELETE FROM dmw_accreditations WHERE id = :id')->execute([':id' => $id]);
    mc_audit_log($pdo, 'DMW_TRACKER_DELETE', 'ID#' . $id, 'Removed 150-day DMW tracker entry', (int) $user['id'], (string) $user['name']);
    sssi_json_response(200, ['ok' => true]);
}

$principal = sssi_sanitize_text($input['principal_name'] ?? '', 190);
$country = sssi_sanitize_text($input['country'] ?? '', 100);
$vesselCount = max(1, (int) ($input['vessel_count'] ?? 1));
$startDate = mc_validate_date_or_null(isset($input['provisional_start_date']) ? (string) $input['provisional_start_date'] : null);
$stage = trim((string) ($input['stage'] ?? 'filing'));
$notes = sssi_sanitize_text($input['notes'] ?? '', 2000);

if (!in_array($stage, ['filing', 'provisional_active', 'audit_review', 'full_accredited'], true)) {
    $stage = 'filing';
}

if ($action === 'create') {
    if ($principal === '' || $country === '' || $startDate === null) {
        sssi_json_response(422, ['ok' => false, 'error' => 'Principal Name, Country, and Provisional Start Date are required.']);
    }
    if (mc_contains_prohibited_fleet_term($principal . ' ' . $notes)) {
        sssi_json_response(422, ['ok' => false, 'error' => 'Fleet policy block: prohibited term detected.']);
    }

    $startTs = strtotime($startDate . ' 00:00:00 UTC') ?: time();
    $deadline = gmdate('Y-m-d', $startTs + (150 * 86400));
    $now = gmdate('Y-m-d H:i:s');

    $ins = $pdo->prepare(
        'INSERT INTO dmw_accreditations (principal_name, country, vessel_count, provisional_start_date, deadline_150_day, stage, notes, created_at)
         VALUES (:p, :c, :vc, :sd, :dl, :st, :n, :ca)'
    );
    $ins->execute([
        ':p' => $principal,
        ':c' => $country,
        ':vc' => $vesselCount,
        ':sd' => $startDate,
        ':dl' => $deadline,
        ':st' => $stage,
        ':n' => $notes,
        ':ca' => $now,
    ]);
    $id = (int) $pdo->lastInsertId();

    mc_audit_log($pdo, 'DMW_TRACKER_CREATE', $principal, "150-day deadline {$deadline} ({$stage})", (int) $user['id'], (string) $user['name']);
    $rowStmt = $pdo->prepare('SELECT * FROM dmw_accreditations WHERE id = :id LIMIT 1');
    $rowStmt->execute([':id' => $id]);
    $row = $rowStmt->fetch();
    sssi_json_response(201, ['ok' => true, 'accreditation' => mc_format_dmw_row((array) $row)]);
}

if ($action === 'update') {
    $id = (int) ($input['id'] ?? 0);
    $stmt = $pdo->prepare('SELECT * FROM dmw_accreditations WHERE id = :id LIMIT 1');
    $stmt->execute([':id' => $id]);
    $existing = $stmt->fetch();
    if (!is_array($existing)) {
        sssi_json_response(404, ['ok' => false, 'error' => 'DMW accreditation record not found.']);
    }

    $useStart = $startDate ?? (string) $existing['provisional_start_date'];
    $startTs = strtotime($useStart . ' 00:00:00 UTC') ?: time();
    $deadline = gmdate('Y-m-d', $startTs + (150 * 86400));

    $upd = $pdo->prepare(
        'UPDATE dmw_accreditations
         SET principal_name = :p, country = :c, vessel_count = :vc,
             provisional_start_date = :sd, deadline_150_day = :dl, stage = :st, notes = :n
         WHERE id = :id'
    );
    $upd->execute([
        ':p' => $principal !== '' ? $principal : (string) $existing['principal_name'],
        ':c' => $country !== '' ? $country : (string) $existing['country'],
        ':vc' => $vesselCount,
        ':sd' => $useStart,
        ':dl' => $deadline,
        ':st' => $stage,
        ':n' => $notes,
        ':id' => $id,
    ]);

    // Sync linked principal onboarding track_stage when DMW tracker stage updates
    $pStageMap = [
        'filing' => 'provisional_filing',
        'provisional_active' => 'provisional_active',
        'audit_review' => 'audit_review',
        'full_accredited' => 'full_accredited',
    ];
    if (isset($pStageMap[$stage])) {
        try {
            $pdo->prepare('UPDATE principal_applications SET track_stage = :ps WHERE dmw_accreditation_id = :dmw_id')
                ->execute([':ps' => $pStageMap[$stage], ':dmw_id' => $id]);
        } catch (Throwable) {
            // Safe ignore if principal_applications migration is pending
        }
    }

    mc_audit_log($pdo, 'DMW_TRACKER_UPDATE', (string) ($principal !== '' ? $principal : $existing['principal_name']), "Stage={$stage}, Deadline={$deadline}", (int) $user['id'], (string) $user['name']);
    $stmt->execute([':id' => $id]);
    sssi_json_response(200, ['ok' => true, 'accreditation' => mc_format_dmw_row((array) $stmt->fetch())]);
}

sssi_json_response(400, ['ok' => false, 'error' => 'Unsupported DMW tracker action.']);

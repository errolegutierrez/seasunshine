<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/_auth.php';
require_once dirname(__DIR__) . '/_helpers.php';

$config = sssi_load_config();
$pdo = sssi_db($config);
$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');

/**
 * Fetch strictly approved, standby, >30d valid candidates matching an RFQ.
 *
 * @param array<string, mixed> $rfq
 * @return array<int, array<string, mixed>>
 */
function mc_find_eligible_matches(PDO $pdo, array $rfq): array
{
    $stmt = $pdo->query(
        "SELECT id, anon_code, full_name, rank_title, department, vessel_class,
                availability_window, vetting_score, peme_status,
                passport_expiry, sirb_expiry, coc_cop_expiry, visa_us_expiry,
                visa_schengen_expiry, medical_expiry, opito_bosiet_expiry
         FROM seafarers
         WHERE approval_status = 'approved'
           AND vetting_stage = 'standby'
           AND anon_code IS NOT NULL
         ORDER BY vetting_score DESC, id DESC"
    );

    $targetVessel = (string) ($rfq['vessel_class'] ?? '');
    $targetWave = MC_VESSEL_WAVE_MAP[$targetVessel] ?? 1;
    $matches = [];

    foreach ($stmt->fetchAll() as $row) {
        $exp = mc_seafarer_expiry_summary($row);
        if ($exp['status'] === 'red') {
            continue;
        }
        $sfWave = MC_VESSEL_WAVE_MAP[(string) $row['vessel_class']] ?? 1;
        if ((string) $row['vessel_class'] !== $targetVessel && $sfWave !== $targetWave) {
            continue;
        }

        $fitPct = ((string) $row['vessel_class'] === $targetVessel) ? 98 : 91;
        $matches[] = [
            'id' => (int) $row['id'],
            'anon_code' => (string) $row['anon_code'],
            'rank_title' => (string) $row['rank_title'],
            'department' => (string) $row['department'],
            'vessel_class' => (string) $row['vessel_class'],
            'vetting_score' => (float) $row['vetting_score'],
            'peme_status' => (string) $row['peme_status'],
            'availability_window' => mc_map_public_availability((string) $row['availability_window']),
            'certs' => mc_build_public_certs_summary($row),
            'fit_pct' => $fitPct,
            'internal_name' => (string) $row['full_name'],
        ];
    }

    usort($matches, static function (array $a, array $b): int {
        return ($b['fit_pct'] <=> $a['fit_pct']) ?: ($b['vetting_score'] <=> $a['vetting_score']);
    });

    return $matches;
}

if ($method === 'GET') {
    sssi_set_json_headers(false);
    require_permission('rfq.view_match', true, $pdo);

    $rfqId = (int) ($_GET['rfq_id'] ?? 0);
    if ($rfqId <= 0) {
        $rfqs = $pdo->query('SELECT * FROM rfq_inquiries ORDER BY created_at DESC, id DESC')->fetchAll();
        sssi_json_response(200, ['ok' => true, 'rfqs' => $rfqs]);
    }

    $stmt = $pdo->prepare('SELECT * FROM rfq_inquiries WHERE id = :id LIMIT 1');
    $stmt->execute([':id' => $rfqId]);
    $rfq = $stmt->fetch();
    if (!is_array($rfq)) {
        sssi_json_response(404, ['ok' => false, 'error' => 'RFQ not found.']);
    }

    $matches = mc_find_eligible_matches($pdo, $rfq);
    $roomsStmt = $pdo->prepare('SELECT id, token_preview, seafarer_ids_json, principal_feedback_json, expires_at, created_at FROM shortlist_rooms WHERE rfq_id = :rid ORDER BY id DESC');
    $roomsStmt->execute([':rid' => $rfqId]);
    $rooms = $roomsStmt->fetchAll();

    sssi_json_response(200, [
        'ok' => true,
        'rfq' => $rfq,
        'matches' => $matches,
        'shortlist_rooms' => $rooms,
    ]);
}

if ($method !== 'POST') {
    sssi_set_json_headers(false);
    header('Allow: GET, POST');
    sssi_json_response(405, ['ok' => false, 'error' => 'Method not allowed.']);
}

$contentType = strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? ''));
$isJson = str_contains($contentType, 'application/json');
$input = $isJson ? sssi_read_json_body() : $_POST;
$action = trim((string) ($input['action'] ?? ''));

$user = require_permission('rfq.view_match', $action !== 'export_csv', $pdo);
mc_verify_csrf(isset($input['csrf_token']) ? (string) $input['csrf_token'] : null, $action !== 'export_csv');

if ($action === 'create_rfq') {
    sssi_set_json_headers(false);
    $principal = sssi_sanitize_text($input['principal_name'] ?? '', 160);
    $company = sssi_sanitize_text($input['company_name'] ?? '', 190);
    $fleetSize = sssi_sanitize_text($input['fleet_size'] ?? '', 64);
    $region = sssi_sanitize_text($input['country_region'] ?? '', 100);
    $channel = sssi_sanitize_text($input['preferred_channel'] ?? 'WhatsApp Business', 64);
    $vessel = sssi_sanitize_text($input['vessel_class'] ?? '', 64);
    $ranks = sssi_sanitize_text($input['requested_ranks'] ?? '', 500);
    $notes = sssi_sanitize_text($input['notes'] ?? '', 2000);

    if ($principal === '' || $company === '' || $ranks === '' || !in_array($vessel, MC_VESSEL_CLASSES, true)) {
        sssi_json_response(422, ['ok' => false, 'error' => 'Principal Name, Company, Requested Ranks, and approved Vessel Class are required.']);
    }
    if (mc_contains_prohibited_fleet_term($principal . ' ' . $company . ' ' . $ranks . ' ' . $notes . ' ' . $vessel)) {
        sssi_json_response(422, ['ok' => false, 'error' => 'Fleet policy block: prohibited vessel or rank term detected.']);
    }

    $rfqCode = sssi_generate_ref_id('RFQ');
    $nowUtc = gmdate('Y-m-d H:i:s');
    $ins = $pdo->prepare(
        "INSERT INTO rfq_inquiries (
            rfq_code, principal_name, company_name, fleet_size, country_region,
            preferred_channel, vessel_class, requested_ranks, notes, status, assigned_to, created_at
         ) VALUES (
            :rfq_code, :principal_name, :company_name, :fleet_size, :country_region,
            :preferred_channel, :vessel_class, :requested_ranks, :notes, 'new', :assigned_to, :created_at
         )"
    );
    $ins->execute([
        ':rfq_code' => $rfqCode,
        ':principal_name' => $principal,
        ':company_name' => $company,
        ':fleet_size' => $fleetSize !== '' ? $fleetSize : null,
        ':country_region' => $region !== '' ? $region : null,
        ':preferred_channel' => $channel !== '' ? $channel : 'WhatsApp Business',
        ':vessel_class' => $vessel,
        ':requested_ranks' => $ranks,
        ':notes' => $notes,
        ':assigned_to' => (int) $user['id'],
        ':created_at' => $nowUtc,
    ]);

    mc_audit_log($pdo, 'RFQ_CREATE', "{$rfqCode} ({$company})", "Logged B2B RFQ for {$vessel}", (int) $user['id'], (string) $user['name']);
    sssi_json_response(201, ['ok' => true, 'rfq_id' => (int) $pdo->lastInsertId(), 'rfq_code' => $rfqCode]);
}

$rfqId = (int) ($input['rfq_id'] ?? 0);
$rfqStmt = $pdo->prepare('SELECT * FROM rfq_inquiries WHERE id = :id LIMIT 1');
$rfqStmt->execute([':id' => $rfqId]);
$rfq = $rfqStmt->fetch();

if (!is_array($rfq)) {
    sssi_set_json_headers(false);
    sssi_json_response(404, ['ok' => false, 'error' => 'RFQ record not found.']);
}

if ($action === 'update_status') {
    sssi_set_json_headers(false);
    $newStatus = trim((string) ($input['status'] ?? ''));
    if (!in_array($newStatus, ['new', 'shortlisted', 'contacted', 'closed'], true)) {
        sssi_json_response(422, ['ok' => false, 'error' => 'Invalid RFQ status.']);
    }

    $upd = $pdo->prepare('UPDATE rfq_inquiries SET status = :status WHERE id = :id');
    $upd->execute([':status' => $newStatus, ':id' => $rfqId]);
    mc_audit_log($pdo, 'RFQ_STATUS_UPDATE', (string) $rfq['rfq_code'], "Status set to {$newStatus}", (int) $user['id'], (string) $user['name']);
    sssi_json_response(200, ['ok' => true, 'status' => $newStatus]);
}

if ($action === 'create_shortlist_room') {
    sssi_set_json_headers(false);
    $rawIds = $input['seafarer_ids'] ?? [];
    $ids = is_array($rawIds)
        ? array_values(array_unique(array_filter(array_map('intval', $rawIds), static fn (int $n): bool => $n > 0)))
        : [];
    if ($ids === []) {
        sssi_json_response(422, ['ok' => false, 'error' => 'Select at least one Pre-Vetted Standby officer to generate a 72-hour Shortlist Room.']);
    }

    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $chk = $pdo->prepare(
        "SELECT id, passport_expiry, sirb_expiry, coc_cop_expiry, visa_us_expiry, visa_schengen_expiry, medical_expiry, opito_bosiet_expiry
         FROM seafarers
         WHERE approval_status = 'approved'
           AND vetting_stage = 'standby'
           AND anon_code IS NOT NULL
           AND id IN ($placeholders)"
    );
    $chk->execute($ids);
    $eligibleIds = [];
    foreach ($chk->fetchAll() as $sf) {
        if (mc_seafarer_expiry_summary($sf)['status'] !== 'red') {
            $eligibleIds[] = (int) $sf['id'];
        }
    }
    if ($eligibleIds === []) {
        sssi_json_response(422, ['ok' => false, 'error' => 'Selected officers are not eligible for a Principal Shortlist Room.']);
    }

    $token = bin2hex(random_bytes(32));
    $tokenHash = sssi_hash_token_512($token);
    $tokenPreview = substr($token, 0, 8) . '...' . substr($token, -4);
    $nowUtc = gmdate('Y-m-d H:i:s');
    $expiresAt = gmdate('Y-m-d H:i:s', time() + (72 * 3600));

    $ins = $pdo->prepare(
        'INSERT INTO shortlist_rooms (token_hash, token_preview, rfq_id, seafarer_ids_json, principal_feedback_json, expires_at, created_by, created_at)
         VALUES (:token_hash, :token_preview, :rfq_id, :sf_json, :fb_json, :expires_at, :created_by, :created_at)'
    );
    $ins->execute([
        ':token_hash' => $tokenHash,
        ':token_preview' => $tokenPreview,
        ':rfq_id' => $rfqId,
        ':sf_json' => (string) json_encode($eligibleIds),
        ':fb_json' => '{}',
        ':expires_at' => $expiresAt,
        ':created_by' => (int) $user['id'],
        ':created_at' => $nowUtc,
    ]);

    if ((string) $rfq['status'] === 'new') {
        $pdo->prepare("UPDATE rfq_inquiries SET status = 'shortlisted' WHERE id = :id")->execute([':id' => $rfqId]);
    }

    mc_audit_log(
        $pdo,
        'SHORTLIST_ROOM_CREATED',
        sprintf('%s (%s)', $rfq['rfq_code'], $rfq['company_name']),
        sprintf('Generated 72h zero-PII shortlist room (%d officers, expires %s UTC)', count($eligibleIds), $expiresAt),
        (int) $user['id'],
        (string) $user['name']
    );

    sssi_json_response(201, [
        'ok' => true,
        'token' => $token,
        'url' => '/shortlist/?token=' . $token,
        'expires_at' => $expiresAt,
        'officer_count' => count($eligibleIds),
    ]);
}

if ($action === 'export_csv') {
    $rawIds = $input['seafarer_ids'] ?? '';
    $ids = is_array($rawIds)
        ? array_values(array_unique(array_filter(array_map('intval', $rawIds), static fn (int $n): bool => $n > 0)))
        : array_values(array_unique(array_filter(array_map('intval', explode(',', (string) $rawIds)), static fn (int $n): bool => $n > 0)));

    if ($ids === []) {
        sssi_set_json_headers(false);
        sssi_json_response(422, ['ok' => false, 'error' => 'Select at least one Pre-Vetted Standby officer to export.']);
    }

    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $sql = "SELECT id, anon_code, rank_title, department, vessel_class, vetting_score, peme_status, availability_window,
                   passport_expiry, sirb_expiry, coc_cop_expiry, visa_us_expiry, visa_schengen_expiry, medical_expiry, opito_bosiet_expiry
            FROM seafarers
            WHERE approval_status = 'approved'
              AND vetting_stage = 'standby'
              AND anon_code IS NOT NULL
              AND id IN ($placeholders)";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($ids);

    $exportRows = [];
    foreach ($stmt->fetchAll() as $row) {
        if (mc_seafarer_expiry_summary($row)['status'] === 'red') {
            continue;
        }
        $exportRows[] = [
            mc_sanitize_csv_cell((string) $row['anon_code']),
            mc_sanitize_csv_cell((string) $row['rank_title']),
            mc_sanitize_csv_cell((string) $row['department']),
            mc_sanitize_csv_cell((string) $row['vessel_class']),
            number_format((float) $row['vetting_score'], 1),
            mc_sanitize_csv_cell(strtoupper((string) $row['peme_status'])),
            mc_sanitize_csv_cell(mc_map_public_availability((string) $row['availability_window'])),
            mc_sanitize_csv_cell(mc_build_public_certs_summary($row)),
        ];
    }

    if ($exportRows === []) {
        sssi_set_json_headers(false);
        sssi_json_response(422, ['ok' => false, 'error' => 'Selected officers are not eligible for zero-PII export.']);
    }

    if ((string) $rfq['status'] === 'new') {
        $pdo->prepare("UPDATE rfq_inquiries SET status = 'shortlisted' WHERE id = :id")->execute([':id' => $rfqId]);
    }

    mc_audit_log(
        $pdo,
        'RFQ_SHORTLIST_CSV',
        sprintf('%s (%s)', $rfq['rfq_code'], $rfq['company_name']),
        sprintf('Exported %d anonymized officer rows (Zero PII)', count($exportRows)),
        (int) $user['id'],
        (string) $user['name']
    );

    $filename = preg_replace('/[^A-Za-z0-9_-]/', '_', (string) $rfq['rfq_code']) . '_Anonymized_Shortlist.csv';
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

    $out = fopen('php://output', 'wb');
    if ($out !== false) {
        fputcsv($out, ['Anon_Code', 'Rank', 'Department', 'Vessel_Class', 'Vetting_Score', 'PEME_Status', 'Availability', 'Certifications']);
        foreach ($exportRows as $er) {
            fputcsv($out, $er);
        }
        fclose($out);
    }
    exit;
}

sssi_set_json_headers(false);
sssi_json_response(400, ['ok' => false, 'error' => 'Unsupported action.']);

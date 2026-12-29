<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/_auth.php';
require_once dirname(__DIR__) . '/_helpers.php';

$config = sssi_load_config();
$pdo = sssi_db($config);
$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');

/**
 * Parse requested_ranks string (e.g. "1x Master, 2x Chief Engineer, 1x ETO")
 * into structured rank items for explicit matching against standby crew.
 *
 * @return array{full_crew: bool, items: list<array{raw: string, label: string, qty: int, aliases: list<string>}>}
 */
function mc_parse_requested_ranks(string $raw): array
{
    $cleaned = preg_replace('/\(Ref:\s*[^)]+\)/i', '', $raw) ?? $raw;
    $segments = preg_split('/[,|;]+/', $cleaned) ?: [];
    $fullCrew = false;
    $items = [];

    $aliasMap = [
        'master' => ['master', 'captain', 'capt', 'oim'],
        'captain' => ['master', 'captain', 'capt'],
        'oim' => ['oim', 'master', 'offshore installation'],
        'chief officer' => ['chief officer', 'c/o', 'chief mate'],
        '2nd officer' => ['2nd officer', '2/o', 'second officer', 'second mate'],
        '3rd officer' => ['3rd officer', '3/o', 'third officer', 'third mate'],
        'chief engineer' => ['chief engineer', 'c/e', 'chief eng'],
        '2nd engineer' => ['2nd engineer', '2/e', 'second engineer'],
        '3rd engineer' => ['3rd engineer', '3/e', 'third engineer'],
        'eto' => ['eto', 'electro-technical', 'electrical'],
        'bosun' => ['bosun', 'boatswain'],
        'ab' => ['ab', 'able seaman', 'able bodied'],
        'oiler' => ['oiler', 'motorman', 'wiper'],
        'fitter' => ['fitter', 'welder', 'machinist'],
        'cook' => ['cook', 'chief cook', 'galley'],
        'galley' => ['cook', 'chief cook', 'galley'],
        'steward' => ['steward', 'chief steward', 'messman'],
        'hotel director' => ['hotel director', 'hotel manager', 'purser'],
        'crane operator' => ['crane operator', 'crane'],
        'rigger' => ['rigger', 'roustabout', 'deck rating'],
        'deck ratings' => ['ab', 'os', 'bosun', 'rigger', 'deck'],
    ];

    foreach ($segments as $seg) {
        $part = trim($seg);
        if ($part === '') {
            continue;
        }
        $lower = strtolower($part);
        if (
            str_contains($lower, 'full crew') ||
            str_contains($lower, 'full rig') ||
            str_contains($lower, 'full vessel') ||
            str_contains($lower, 'multi-rank')
        ) {
            $fullCrew = true;
            continue;
        }

        $qty = 1;
        $label = $part;
        if (preg_match('/^(\d+)\s*[x×]\s*(.+)$/iu', $part, $m)) {
            $qty = max(1, (int) $m[1]);
            $label = trim($m[2]);
        }
        if ($label === '') {
            continue;
        }

        $subParts = array_map('trim', explode('/', strtolower($label)));
        $aliases = [];
        foreach ($subParts as $sp) {
            if ($sp === '') {
                continue;
            }
            $aliases[] = $sp;
            if (isset($aliasMap[$sp])) {
                foreach ($aliasMap[$sp] as $al) {
                    $aliases[] = $al;
                }
            }
        }
        $items[] = [
            'raw' => $qty > 1 || preg_match('/^\d+\s*[x×]/iu', $part) ? sprintf('%dx %s', $qty, $label) : $label,
            'label' => $label,
            'qty' => $qty,
            'aliases' => array_values(array_unique($aliases)),
        ];
    }

    if ($items === []) {
        $fullCrew = true;
    }

    return [
        'full_crew' => $fullCrew,
        'items' => $items,
    ];
}

function mc_rank_matches_item(string $seafarerRank, array $item): bool
{
    $sfLower = strtolower(trim($seafarerRank));
    if ($sfLower === '') {
        return false;
    }
    foreach ($item['aliases'] as $alias) {
        if ($alias === '') {
            continue;
        }
        if (strlen($alias) <= 3) {
            if (preg_match('/(?:^|[\s\/\-])' . preg_quote($alias, '/') . '(?:$|[\s\/\-])/i', $sfLower) === 1) {
                return true;
            }
        } elseif (str_contains($sfLower, $alias) || str_contains($alias, $sfLower)) {
            return true;
        }
    }
    return false;
}

/**
 * Fetch strictly approved, standby, >30d valid candidates matching an RFQ
 * by both Vessel Class/Wave and Requested Ranks.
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
    $parsedRanks = mc_parse_requested_ranks((string) ($rfq['requested_ranks'] ?? ''));
    $matches = [];

    foreach ($stmt->fetchAll() as $row) {
        $exp = mc_seafarer_expiry_summary($row);
        if ($exp['status'] === 'red') {
            continue;
        }
        $sfWave = MC_VESSEL_WAVE_MAP[(string) $row['vessel_class']] ?? 1;
        $exactVessel = ((string) $row['vessel_class'] === $targetVessel);
        if (!$exactVessel && $sfWave !== $targetWave) {
            continue;
        }

        $rankMatched = $parsedRanks['full_crew'];
        $matchedLabel = $parsedRanks['full_crew'] ? 'Full Crew Package' : '';
        if (!$parsedRanks['full_crew']) {
            foreach ($parsedRanks['items'] as $item) {
                if (mc_rank_matches_item((string) $row['rank_title'], $item)) {
                    $rankMatched = true;
                    $matchedLabel = $item['raw'];
                    break;
                }
            }
        }

        if ($parsedRanks['full_crew']) {
            $fitPct = $exactVessel ? 98 : 91;
        } elseif ($rankMatched) {
            $fitPct = $exactVessel ? 99 : 94;
        } else {
            $fitPct = $exactVessel ? 85 : 76;
        }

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
            'rank_matched' => $rankMatched,
            'matched_rank_label' => $matchedLabel,
            'internal_name' => (string) $row['full_name'],
        ];
    }

    usort($matches, static function (array $a, array $b): int {
        return ((int) $b['rank_matched'] <=> (int) $a['rank_matched'])
            ?: ($b['fit_pct'] <=> $a['fit_pct'])
            ?: ($b['vetting_score'] <=> $a['vetting_score']);
    });

    return $matches;
}

/**
 * Automatically allocate top-scoring standby officers against requested ranks & quantities.
 *
 * @param array{full_crew: bool, items: list<array{raw: string, label: string, qty: int, aliases: list<string>}>} $parsedRanks
 * @param array<int, array<string, mixed>> $matches
 * @return array{coverage: list<array<string, mixed>>, auto_selected_ids: list<int>, filled_slots: int, requested_slots: int}
 */
function mc_build_inventory_allocation(array $parsedRanks, array $matches): array
{
    $autoSelected = [];
    $usedIds = [];
    $coverage = [];
    $filledSlots = 0;
    $requestedSlots = 0;

    if (!empty($parsedRanks['full_crew'])) {
        $cap = min(6, count($matches));
        for ($i = 0; $i < $cap; $i++) {
            $id = (int) $matches[$i]['id'];
            $autoSelected[] = $id;
            $usedIds[$id] = true;
        }
        $coverage[] = [
            'raw' => 'Full Crew Package',
            'label' => 'Full Crew Package',
            'requested_qty' => max(1, $cap),
            'available_count' => count($matches),
            'allocated_count' => count($autoSelected),
            'status' => count($matches) > 0 ? 'covered' : 'gap',
        ];
        return [
            'coverage' => $coverage,
            'auto_selected_ids' => $autoSelected,
            'filled_slots' => count($autoSelected),
            'requested_slots' => max(1, $cap),
        ];
    }

    foreach ($parsedRanks['items'] as $item) {
        $qty = max(1, (int) ($item['qty'] ?? 1));
        $requestedSlots += $qty;
        $eligibleForItem = [];
        foreach ($matches as $m) {
            if (mc_rank_matches_item((string) $m['rank_title'], $item)) {
                $eligibleForItem[] = $m;
            }
        }

        $allocated = 0;
        foreach ($eligibleForItem as $cand) {
            $cid = (int) $cand['id'];
            if (isset($usedIds[$cid])) {
                continue;
            }
            $usedIds[$cid] = true;
            $autoSelected[] = $cid;
            $allocated++;
            if ($allocated >= $qty) {
                break;
            }
        }

        $filledSlots += $allocated;
        $status = $allocated >= $qty ? 'covered' : ($allocated > 0 ? 'partial' : 'gap');
        $coverage[] = [
            'raw' => (string) $item['raw'],
            'label' => (string) $item['label'],
            'requested_qty' => $qty,
            'available_count' => count($eligibleForItem),
            'allocated_count' => $allocated,
            'status' => $status,
        ];
    }

    return [
        'coverage' => $coverage,
        'auto_selected_ids' => $autoSelected,
        'filled_slots' => $filledSlots,
        'requested_slots' => $requestedSlots,
    ];
}

if ($method === 'GET') {
    sssi_set_json_headers(false);
    require_permission('rfq.view_match', true, $pdo);

    $getAction = trim((string) ($_GET['action'] ?? ''));
    if ($getAction === 'preview_matches') {
        $vessel = sssi_sanitize_text($_GET['vessel_class'] ?? 'Bulk Carrier', 64);
        if (!in_array($vessel, MC_VESSEL_CLASSES, true)) {
            $vessel = 'Bulk Carrier';
        }
        $ranks = sssi_sanitize_text($_GET['requested_ranks'] ?? 'Full Crew Package', 500);
        if ($ranks === '') {
            $ranks = 'Full Crew Package';
        }

        $syntheticRfq = [
            'vessel_class' => $vessel,
            'requested_ranks' => $ranks,
        ];
        $parsedRanks = mc_parse_requested_ranks($ranks);
        $matches = mc_find_eligible_matches($pdo, $syntheticRfq);
        $allocation = mc_build_inventory_allocation($parsedRanks, $matches);

        sssi_json_response(200, [
            'ok' => true,
            'vessel_class' => $vessel,
            'requested_ranks' => $ranks,
            'parsed_ranks' => $parsedRanks,
            'matches' => $matches,
            'coverage' => $allocation['coverage'],
            'auto_selected_ids' => $allocation['auto_selected_ids'],
            'filled_slots' => $allocation['filled_slots'],
            'requested_slots' => $allocation['requested_slots'],
        ]);
    }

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
    $parsedRanks = mc_parse_requested_ranks((string) ($rfq['requested_ranks'] ?? ''));
    $allocation = mc_build_inventory_allocation($parsedRanks, $matches);
    $roomsStmt = $pdo->prepare('SELECT id, token_preview, seafarer_ids_json, principal_feedback_json, expires_at, created_at FROM shortlist_rooms WHERE rfq_id = :rid ORDER BY id DESC');
    $roomsStmt->execute([':rid' => $rfqId]);
    $rooms = $roomsStmt->fetchAll();

    sssi_json_response(200, [
        'ok' => true,
        'rfq' => $rfq,
        'parsed_ranks' => $parsedRanks,
        'matches' => $matches,
        'coverage' => $allocation['coverage'],
        'auto_selected_ids' => $allocation['auto_selected_ids'],
        'filled_slots' => $allocation['filled_slots'],
        'requested_slots' => $allocation['requested_slots'],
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
    $email = sssi_validate_email($input['email'] ?? '');
    $contactNumber = sssi_sanitize_text($input['contact_number'] ?? '', 64);
    $channel = sssi_sanitize_text($input['preferred_channel'] ?? 'Direct Email', 64);
    $vessel = sssi_sanitize_text($input['vessel_class'] ?? '', 64);
    $ranks = sssi_sanitize_text($input['requested_ranks'] ?? '', 500);
    $notesInput = sssi_sanitize_text($input['notes'] ?? '', 2000);

    $noteParts = [];
    if ($email !== null) {
        $noteParts[] = 'Corporate Email: ' . $email;
    }
    if ($contactNumber !== '') {
        $noteParts[] = 'Contact Number: ' . $contactNumber;
    }
    if ($notesInput !== '') {
        $noteParts[] = $notesInput;
    }
    $notes = implode(' | ', $noteParts);

    if ($principal === '' || $company === '' || $ranks === '' || !in_array($vessel, MC_VESSEL_CLASSES, true)) {
        sssi_json_response(422, ['ok' => false, 'error' => 'Principal Name, Company, Requested Ranks, and approved Vessel Class are required.']);
    }
    if (mc_contains_prohibited_fleet_term($principal . ' ' . $company . ' ' . $fleetSize . ' ' . $ranks . ' ' . $notes . ' ' . $vessel)) {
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
        ':preferred_channel' => $channel !== '' ? $channel : 'Direct Email',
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
        'url' => mc_public_site_url() . '/shortlist/?token=' . $token,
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

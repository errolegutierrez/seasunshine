<?php
declare(strict_types=1);

/**
 * Sea Sunshine Shipping, Inc. — Mission Control Principal Onboarding & Due Diligence API
 * Access: require_any_permission(['rfq.view_match', 'compliance.manage'])
 * Launching / approving 150-day provisional or full accreditation strictly requires 'compliance.manage'.
 */

require_once dirname(__DIR__) . '/_auth.php';
require_once dirname(__DIR__) . '/_helpers.php';

sssi_set_json_headers(false);
$config = sssi_load_config();
$pdo = sssi_db($config);

/**
 * Hydrate a principal_applications row with decrypted contact PII, docs summary,
 * RFQ count, computed DD score/tier, and linked 150-day DMW countdown.
 *
 * @param array<string, mixed> $row
 * @param array<string, mixed> $config
 * @return array<string, mixed>
 */
function mc_format_principal_row(PDO $pdo, array $row, array $config, bool $includeDetails = false): array
{
    $app = mc_decrypt_principal_row($row, $config);
    $appId = (int) $app['id'];

    $docStmt = $pdo->prepare('SELECT * FROM principal_documents WHERE application_id = :id ORDER BY id ASC');
    $docStmt->execute([':id' => $appId]);
    $docs = $docStmt->fetchAll();

    $dd = mc_compute_principal_dd($app, $docs);
    $app['id'] = $appId;
    $app['dd_score'] = $dd['dd_score'];
    $app['dd_risk_tier'] = $dd['dd_risk_tier'];
    $app['dd_docs_status'] = $dd['effective_docs_status'];
    $app['dd_summary'] = $dd;
    $app['attestation_mlc'] = (int) ($app['attestation_mlc'] ?? 0) === 1;
    $app['attestation_ra12021'] = (int) ($app['attestation_ra12021'] ?? 0) === 1;
    $app['attestation_non_hazardous'] = (int) ($app['attestation_non_hazardous'] ?? 0) === 1;

    $vessels = json_decode((string) ($app['vessel_classes_json'] ?? '[]'), true);
    $app['vessel_classes'] = is_array($vessels) ? array_values(array_map('strval', $vessels)) : [];

    // Linked RFQs
    $rfqStmt = $pdo->prepare(
        'SELECT id, rfq_code, vessel_class, requested_ranks, status, created_at
         FROM rfq_inquiries
         WHERE principal_application_id = :id
         ORDER BY created_at DESC, id DESC'
    );
    $rfqStmt->execute([':id' => $appId]);
    $rfqs = $rfqStmt->fetchAll();
    $app['rfq_count'] = count($rfqs);

    // Linked 150-day DMW Accreditation
    $dmwAcc = null;
    if (!empty($app['dmw_accreditation_id'])) {
        $dmwStmt = $pdo->prepare('SELECT * FROM dmw_accreditations WHERE id = :id LIMIT 1');
        $dmwStmt->execute([':id' => (int) $app['dmw_accreditation_id']]);
        $dmwRow = $dmwStmt->fetch();
        if (is_array($dmwRow)) {
            $todayMid = strtotime(gmdate('Y-m-d') . ' 00:00:00 UTC') ?: time();
            $deadTs = strtotime((string) ($dmwRow['deadline_150_day'] ?? '') . ' 00:00:00 UTC');
            $daysLeft = $deadTs !== false ? (int) round(($deadTs - $todayMid) / 86400) : 0;
            $tier = 'green';
            if ((string) $dmwRow['stage'] === 'full_accredited') {
                $tier = 'completed';
            } elseif ($daysLeft < 15) {
                $tier = 'red';
            } elseif ($daysLeft <= 45) {
                $tier = 'amber';
            }
            $dmwRow['id'] = (int) $dmwRow['id'];
            $dmwRow['vessel_count'] = (int) $dmwRow['vessel_count'];
            $dmwRow['days_remaining'] = $daysLeft;
            $dmwRow['countdown_tier'] = $tier;
            $dmwAcc = $dmwRow;
        }
    }
    $app['dmw_accreditation'] = $dmwAcc;

    // Never leak access_token_hash to UI/API responses
    unset($app['access_token_hash']);

    if ($includeDetails) {
        $formattedDocs = array_map(static function (array $d): array {
            $d['id'] = (int) $d['id'];
            $d['application_id'] = (int) $d['application_id'];
            $d['file_bytes'] = (int) $d['file_bytes'];
            unset($d['stored_filename']);
            return $d;
        }, $docs);
        $app['documents'] = $formattedDocs;
        $app['rfqs'] = $rfqs;
    }

    return $app;
}

/**
 * Persist recalculated DD score/tier/docs status.
 *
 * @param array<string, mixed> $app
 * @return array<string, mixed>
 */
function mc_sync_principal_dd(PDO $pdo, array $app): array
{
    $docStmt = $pdo->prepare('SELECT doc_type, review_status FROM principal_documents WHERE application_id = :id');
    $docStmt->execute([':id' => (int) $app['id']]);
    $dd = mc_compute_principal_dd($app, $docStmt->fetchAll());
    $pdo->prepare(
        'UPDATE principal_applications
         SET dd_docs_status = :docs_st, dd_score = :score, dd_risk_tier = :tier
         WHERE id = :id'
    )->execute([
        ':docs_st' => $dd['effective_docs_status'],
        ':score' => $dd['dd_score'],
        ':tier' => $dd['dd_risk_tier'],
        ':id' => (int) $app['id'],
    ]);
    return $dd;
}

$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');

if ($method === 'GET') {
    require_any_permission(['rfq.view_match', 'compliance.manage'], true, $pdo);
    $id = (int) ($_GET['id'] ?? 0);
    if ($id > 0) {
        $stmt = $pdo->prepare('SELECT * FROM principal_applications WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch();
        if (!is_array($row)) {
            sssi_json_response(404, ['ok' => false, 'error' => 'Principal onboarding dossier not found.']);
        }
        sssi_json_response(200, ['ok' => true, 'principal' => mc_format_principal_row($pdo, $row, $config, true)]);
    }

    $rows = $pdo->query('SELECT * FROM principal_applications ORDER BY created_at DESC, id DESC')->fetchAll();
    $list = array_map(static fn (array $r): array => mc_format_principal_row($pdo, $r, $config, false), $rows);
    sssi_json_response(200, ['ok' => true, 'principals' => $list]);
}

if ($method !== 'POST') {
    header('Allow: GET, POST');
    sssi_json_response(405, ['ok' => false, 'error' => 'Method not allowed.']);
}

$user = require_any_permission(['rfq.view_match', 'compliance.manage'], true, $pdo);
$perms = is_array($user['permissions'] ?? null) ? $user['permissions'] : [];
$canCompliance = in_array('compliance.manage', $perms, true);

$contentType = strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? ''));
$isJson = str_contains($contentType, 'application/json');
$input = $isJson ? sssi_read_json_body() : $_POST;
mc_verify_csrf(isset($input['csrf_token']) ? (string) $input['csrf_token'] : null, true);

$action = trim((string) ($input['action'] ?? ''));

// ============================================================================
// CREATE / INVITE PRINCIPAL (Optionally Linked From Existing RFQ)
// ============================================================================
if ($action === 'create_invite') {
    $rfqId = (int) ($input['rfq_id'] ?? 0);
    $companyName = sssi_sanitize_text($input['company_name'] ?? '', 190);
    $principalName = sssi_sanitize_text($input['principal_name'] ?? '', 160);
    $country = sssi_sanitize_text($input['country_region'] ?? '', 100);
    $email = sssi_validate_email($input['contact_email'] ?? '');
    $phone = mc_normalize_nullable_str(isset($input['contact_phone']) ? (string) $input['contact_phone'] : null, 64);
    $imoNo = mc_normalize_nullable_str(isset($input['imo_company_no']) ? (string) $input['imo_company_no'] : null, 32);
    $fleetSize = mc_normalize_nullable_str(isset($input['fleet_size']) ? (string) $input['fleet_size'] : null, 64);
    $channel = sssi_sanitize_text($input['preferred_channel'] ?? 'Direct Email', 64);
    $track = trim((string) ($input['onboarding_track'] ?? 'provisional_150_day'));
    if (!in_array($track, ['provisional_150_day', 'existing_dmw_accredited'], true)) {
        $track = 'provisional_150_day';
    }

    $vesselList = [];
    if ($rfqId > 0) {
        $rfqStmt = $pdo->prepare('SELECT * FROM rfq_inquiries WHERE id = :id LIMIT 1');
        $rfqStmt->execute([':id' => $rfqId]);
        $rfq = $rfqStmt->fetch();
        if (!is_array($rfq)) {
            sssi_json_response(404, ['ok' => false, 'error' => 'Source RFQ not found.']);
        }
        if (!empty($rfq['principal_application_id'])) {
            $existingStmt = $pdo->prepare('SELECT * FROM principal_applications WHERE id = :id LIMIT 1');
            $existingStmt->execute([':id' => (int) $rfq['principal_application_id']]);
            $existingApp = $existingStmt->fetch();
            if (is_array($existingApp)) {
                sssi_json_response(200, [
                    'ok' => true,
                    'already_linked' => true,
                    'principal' => mc_format_principal_row($pdo, $existingApp, $config, true),
                ]);
            }
        }
        if ($companyName === '') {
            $companyName = (string) $rfq['company_name'];
        }
        if ($principalName === '') {
            $principalName = (string) $rfq['principal_name'];
        }
        if ($country === '') {
            $country = (string) ($rfq['country_region'] ?: 'International');
        }
        if ($fleetSize === null && !empty($rfq['fleet_size'])) {
            $fleetSize = (string) $rfq['fleet_size'];
        }
        if (!empty($rfq['preferred_channel'])) {
            $channel = (string) $rfq['preferred_channel'];
        }
        if ($email === null && preg_match('/Corporate Email:\s*([^\s|]+)/i', (string) ($rfq['notes'] ?? ''), $em)) {
            $email = sssi_validate_email($em[1]);
        }
        if (!empty($rfq['vessel_class']) && in_array((string) $rfq['vessel_class'], MC_VESSEL_CLASSES, true)) {
            $vesselList[] = (string) $rfq['vessel_class'];
        }
    }

    $rawVessels = $input['vessel_classes'] ?? [];
    if (is_array($rawVessels)) {
        foreach ($rawVessels as $vc) {
            $c = sssi_sanitize_text((string) $vc, 64);
            if (in_array($c, MC_VESSEL_CLASSES, true) && !in_array($c, $vesselList, true)) {
                $vesselList[] = $c;
            }
        }
    }
    if ($vesselList === []) {
        $vesselList = ['Bulk Carrier'];
    }

    if ($companyName === '' || $principalName === '' || $country === '') {
        sssi_json_response(422, ['ok' => false, 'error' => 'Company Name, Principal Contact Name, and Country are required.']);
    }
    if (mc_contains_prohibited_fleet_term($companyName . ' ' . $principalName . ' ' . implode(' ', $vesselList))) {
        sssi_json_response(422, ['ok' => false, 'error' => 'Fleet policy block: prohibited term detected.']);
    }
    if ($email === null) {
        $email = 'manning@seasunshineshipping.com.ph';
    }

    $appCode = sssi_generate_ref_id('PRN');
    $rawToken = bin2hex(random_bytes(32));
    $tokenHash = sssi_hash_token_512($rawToken);
    $tokenPreview = substr($rawToken, 0, 8) . '...' . substr($rawToken, -4);
    $nowUtc = gmdate('Y-m-d H:i:s');
    $expiresAt = gmdate('Y-m-d H:i:s', time() + (30 * 86400));

    $protected = mc_protect_principal_fields($appCode, [
        'contact_email' => $email,
        'contact_phone' => $phone,
        'contact_wechat' => null,
    ], $config);

    $pdo->prepare(
        "INSERT INTO principal_applications (
            app_code, access_token_hash, access_token_preview, token_expires_at,
            company_name, imo_company_no, country_region, principal_name,
            contact_email, email_blind_idx, contact_phone, preferred_channel,
            fleet_size, vessel_classes_json, onboarding_track, track_stage,
            dd_fleet_scope_status, dd_score, dd_risk_tier,
            dpa_consent_at, assigned_to, created_at
        ) VALUES (
            :app_code, :token_hash, :token_preview, :expires_at,
            :company, :imo, :country, :principal,
            :email, :email_idx, :phone, :channel,
            :fleet, :vessels, :track, 'intake_submitted',
            'pass', 15, 'high',
            :dpa, :assigned, :created
        )"
    )->execute([
        ':app_code' => $appCode,
        ':token_hash' => $tokenHash,
        ':token_preview' => $tokenPreview,
        ':expires_at' => $expiresAt,
        ':company' => $companyName,
        ':imo' => $imoNo,
        ':country' => $country,
        ':principal' => $principalName,
        ':email' => $protected['contact_email'],
        ':email_idx' => $protected['email_blind_idx'],
        ':phone' => $protected['contact_phone'],
        ':channel' => in_array($channel, ['Direct Email', 'WhatsApp Business', 'WeChat'], true) ? $channel : 'Direct Email',
        ':fleet' => $fleetSize,
        ':vessels' => (string) json_encode($vesselList, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ':track' => $track,
        ':dpa' => $nowUtc,
        ':assigned' => (int) $user['id'],
        ':created' => $nowUtc,
    ]);
    $newId = (int) $pdo->lastInsertId();

    if ($rfqId > 0) {
        $pdo->prepare('UPDATE rfq_inquiries SET principal_application_id = :app_id WHERE id = :rfq_id')
            ->execute([':app_id' => $newId, ':rfq_id' => $rfqId]);
    }

    mc_audit_log(
        $pdo,
        'PRINCIPAL_INVITE_CREATED',
        sprintf('%s (%s)', $appCode, $companyName),
        sprintf('Created onboarding invite%s', $rfqId > 0 ? ' from RFQ #' . $rfqId : ''),
        (int) $user['id'],
        (string) $user['name']
    );

    $rowStmt = $pdo->prepare('SELECT * FROM principal_applications WHERE id = :id LIMIT 1');
    $rowStmt->execute([':id' => $newId]);
    $portalUrl = mc_public_site_url() . '/principal-portal/?token=' . $rawToken;

    sssi_json_response(201, [
        'ok' => true,
        'token' => $rawToken,
        'portal_url' => $portalUrl,
        'principal' => mc_format_principal_row($pdo, (array) $rowStmt->fetch(), $config, true),
    ]);
}

$appId = (int) ($input['id'] ?? ($input['application_id'] ?? 0));
if ($appId <= 0) {
    sssi_json_response(422, ['ok' => false, 'error' => 'Valid principal application id is required.']);
}

$appStmt = $pdo->prepare('SELECT * FROM principal_applications WHERE id = :id LIMIT 1');
$appStmt->execute([':id' => $appId]);
$app = $appStmt->fetch();
if (!is_array($app)) {
    sssi_json_response(404, ['ok' => false, 'error' => 'Principal onboarding dossier not found.']);
}

// ============================================================================
// ROTATE PRIVATE WORKSPACE TOKEN (30 DAYS)
// ============================================================================
if ($action === 'rotate_token') {
    $rawToken = bin2hex(random_bytes(32));
    $tokenHash = sssi_hash_token_512($rawToken);
    $tokenPreview = substr($rawToken, 0, 8) . '...' . substr($rawToken, -4);
    $expiresAt = gmdate('Y-m-d H:i:s', time() + (30 * 86400));

    $pdo->prepare(
        'UPDATE principal_applications
         SET access_token_hash = :hash, access_token_preview = :prev, token_expires_at = :exp
         WHERE id = :id'
    )->execute([
        ':hash' => $tokenHash,
        ':prev' => $tokenPreview,
        ':exp' => $expiresAt,
        ':id' => $appId,
    ]);

    mc_audit_log(
        $pdo,
        'PRINCIPAL_TOKEN_ROTATED',
        sprintf('%s (%s)', $app['app_code'], $app['company_name']),
        "Rotated workspace link (expires {$expiresAt} UTC)",
        (int) $user['id'],
        (string) $user['name']
    );

    $portalUrl = mc_public_site_url() . '/principal-portal/?token=' . $rawToken;
    $appStmt->execute([':id' => $appId]);
    sssi_json_response(200, [
        'ok' => true,
        'token' => $rawToken,
        'portal_url' => $portalUrl,
        'expires_at' => $expiresAt,
        'principal' => mc_format_principal_row($pdo, (array) $appStmt->fetch(), $config, true),
    ]);
}

// ============================================================================
// UPDATE 6-GATE DUE DILIGENCE ASSESSMENT
// ============================================================================
if ($action === 'update_dd') {
    $allowedGateValues = ['pending', 'pass', 'flag', 'fail'];
    $updates = [];
    foreach (array_keys(MC_PRINCIPAL_DD_GATES) as $col) {
        $val = trim((string) ($input[$col] ?? ($app[$col] ?? 'pending')));
        if (!in_array($val, $allowedGateValues, true)) {
            $val = 'pending';
        }
        $updates[$col] = $val;
        $app[$col] = $val;
    }

    $nextStage = trim((string) ($input['track_stage'] ?? ($app['track_stage'] ?? 'due_diligence')));
    if (!isset(MC_PRINCIPAL_TRACK_STAGES[$nextStage])) {
        $nextStage = (string) $app['track_stage'];
    }
    if (
        in_array($nextStage, ['provisional_active', 'audit_review', 'full_accredited', 'rejected'], true) &&
        $nextStage !== (string) $app['track_stage'] &&
        !$canCompliance
    ) {
        sssi_json_response(403, ['ok' => false, 'error' => 'Only Compliance Officers (compliance.manage) can approve or decline accreditation stages.']);
    }

    $ddNotes = sssi_sanitize_text($input['dd_notes'] ?? ($app['dd_notes'] ?? ''), 4000);
    $app['track_stage'] = $nextStage;
    $app['dd_notes'] = $ddNotes;

    $docStmt = $pdo->prepare('SELECT doc_type, review_status FROM principal_documents WHERE application_id = :id');
    $docStmt->execute([':id' => $appId]);
    $dd = mc_compute_principal_dd($app, $docStmt->fetchAll());

    $pdo->prepare(
        'UPDATE principal_applications
         SET dd_corporate_status = :corp,
             dd_sanctions_status = :sanc,
             dd_fleet_scope_status = :fleet,
             dd_mlc_financial_status = :mlc,
             dd_wage_compliance_status = :wage,
             dd_docs_status = :docs,
             dd_score = :score,
             dd_risk_tier = :tier,
             dd_notes = :notes,
             dd_reviewer_id = :reviewer,
             dd_reviewed_at = :reviewed_at,
             track_stage = :stage
         WHERE id = :id'
    )->execute([
        ':corp' => $updates['dd_corporate_status'],
        ':sanc' => $updates['dd_sanctions_status'],
        ':fleet' => $updates['dd_fleet_scope_status'],
        ':mlc' => $updates['dd_mlc_financial_status'],
        ':wage' => $updates['dd_wage_compliance_status'],
        ':docs' => $dd['effective_docs_status'],
        ':score' => $dd['dd_score'],
        ':tier' => $dd['dd_risk_tier'],
        ':notes' => $ddNotes,
        ':reviewer' => (int) $user['id'],
        ':reviewed_at' => gmdate('Y-m-d H:i:s'),
        ':stage' => $nextStage,
        ':id' => $appId,
    ]);

    mc_audit_log(
        $pdo,
        'PRINCIPAL_DD_UPDATED',
        sprintf('%s (%s)', $app['app_code'], $app['company_name']),
        sprintf('Score=%d | Risk=%s | Stage=%s', $dd['dd_score'], $dd['dd_risk_tier'], $nextStage),
        (int) $user['id'],
        (string) $user['name']
    );

    $appStmt->execute([':id' => $appId]);
    sssi_json_response(200, ['ok' => true, 'principal' => mc_format_principal_row($pdo, (array) $appStmt->fetch(), $config, true)]);
}

// ============================================================================
// REVIEW UPLOADED DOCUMENT (VERIFY / REQUEST REVISION)
// ============================================================================
if ($action === 'review_doc') {
    $docId = (int) ($input['doc_id'] ?? 0);
    $status = trim((string) ($input['review_status'] ?? ''));
    $note = mc_normalize_nullable_str(isset($input['review_note']) ? (string) $input['review_note'] : null, 500);

    if (!in_array($status, ['verified', 'revision_requested', 'uploaded'], true)) {
        sssi_json_response(422, ['ok' => false, 'error' => 'Invalid document review status.']);
    }

    $docStmt = $pdo->prepare('SELECT * FROM principal_documents WHERE id = :doc_id AND application_id = :app_id LIMIT 1');
    $docStmt->execute([':doc_id' => $docId, ':app_id' => $appId]);
    $doc = $docStmt->fetch();
    if (!is_array($doc)) {
        sssi_json_response(404, ['ok' => false, 'error' => 'Onboarding document not found.']);
    }

    $pdo->prepare(
        'UPDATE principal_documents
         SET review_status = :st, review_note = :note, reviewed_by = :by, reviewed_at = :at
         WHERE id = :id'
    )->execute([
        ':st' => $status,
        ':note' => $note,
        ':by' => (int) $user['id'],
        ':at' => gmdate('Y-m-d H:i:s'),
        ':id' => $docId,
    ]);

    mc_sync_principal_dd($pdo, $app);

    mc_audit_log(
        $pdo,
        'PRINCIPAL_DOC_REVIEWED',
        sprintf('%s (%s)', $app['app_code'], $doc['doc_type']),
        sprintf('Marked %s%s', $status, $note !== null ? ' — ' . $note : ''),
        (int) $user['id'],
        (string) $user['name']
    );

    $appStmt->execute([':id' => $appId]);
    sssi_json_response(200, ['ok' => true, 'principal' => mc_format_principal_row($pdo, (array) $appStmt->fetch(), $config, true)]);
}

// ============================================================================
// STAFF FALLBACK DOCUMENT UPLOAD (FROM WHATSAPP / WECHAT / EMAIL)
// ============================================================================
if ($action === 'staff_upload_doc') {
    $docType = trim((string) ($input['doc_type'] ?? ''));
    if (!isset(MC_PRINCIPAL_DOC_TYPES[$docType])) {
        sssi_json_response(422, ['ok' => false, 'error' => 'Invalid document slot.']);
    }
    if (!isset($_FILES['document']) || !is_array($_FILES['document'])) {
        sssi_json_response(422, ['ok' => false, 'error' => 'Please attach a PDF, JPG, or PNG file (max 5MB).']);
    }

    try {
        $stored = mc_store_encrypted_principal_doc($_FILES['document'], (string) $app['app_code'], $docType, $config);
    } catch (InvalidArgumentException $e) {
        sssi_json_response(422, ['ok' => false, 'error' => $e->getMessage()]);
    } catch (Throwable $e) {
        sssi_json_response(500, ['ok' => false, 'error' => 'Unable to store encrypted document.']);
    }

    $prevStmt = $pdo->prepare('SELECT id, stored_filename FROM principal_documents WHERE application_id = :app_id AND doc_type = :dt LIMIT 1');
    $prevStmt->execute([':app_id' => $appId, ':dt' => $docType]);
    $prev = $prevStmt->fetch();
    $nowUtc = gmdate('Y-m-d H:i:s');

    if (is_array($prev)) {
        $oldPath = rtrim((string) ($config['UPLOAD_DIR'] ?? ''), '/\\') . DIRECTORY_SEPARATOR . basename((string) ($prev['stored_filename'] ?? ''));
        if (is_file($oldPath)) {
            @unlink($oldPath);
        }
        $pdo->prepare(
            "UPDATE principal_documents
             SET original_label = :label, stored_filename = :fname, mime_type = :mime, file_bytes = :bytes,
                 uploaded_by_actor = :actor, review_status = 'uploaded', updated_at = :now
             WHERE id = :id"
        )->execute([
            ':label' => $stored['original_label'],
            ':fname' => $stored['stored_filename'],
            ':mime' => $stored['mime_type'],
            ':bytes' => $stored['file_bytes'],
            ':actor' => 'Staff: ' . (string) $user['name'],
            ':now' => $nowUtc,
            ':id' => (int) $prev['id'],
        ]);
    } else {
        $pdo->prepare(
            "INSERT INTO principal_documents (
                application_id, doc_type, original_label, stored_filename, mime_type, file_bytes,
                uploaded_by_actor, review_status, created_at, updated_at
            ) VALUES (
                :app_id, :dt, :label, :fname, :mime, :bytes,
                :actor, 'uploaded', :now, :now2
            )"
        )->execute([
            ':app_id' => $appId,
            ':dt' => $docType,
            ':label' => $stored['original_label'],
            ':fname' => $stored['stored_filename'],
            ':mime' => $stored['mime_type'],
            ':bytes' => $stored['file_bytes'],
            ':actor' => 'Staff: ' . (string) $user['name'],
            ':now' => $nowUtc,
            ':now2' => $nowUtc,
        ]);
    }

    mc_sync_principal_dd($pdo, $app);
    mc_audit_log(
        $pdo,
        'PRINCIPAL_DOC_STAFF_UPLOAD',
        sprintf('%s (%s)', $app['app_code'], $docType),
        sprintf('Uploaded %s (%d bytes)', $stored['original_label'], $stored['file_bytes']),
        (int) $user['id'],
        (string) $user['name']
    );

    $appStmt->execute([':id' => $appId]);
    sssi_json_response(200, ['ok' => true, 'principal' => mc_format_principal_row($pdo, (array) $appStmt->fetch(), $config, true)]);
}

// ============================================================================
// LAUNCH 2026 DMW 150-DAY PROVISIONAL TRACK (compliance.manage ONLY)
// ============================================================================
if ($action === 'launch_provisional_track') {
    if (!$canCompliance) {
        sssi_json_response(403, ['ok' => false, 'error' => 'Only Compliance Officers (compliance.manage) may launch the 150-day DMW Provisional Track.']);
    }

    $docStmt = $pdo->prepare('SELECT doc_type, review_status FROM principal_documents WHERE application_id = :id');
    $docStmt->execute([':id' => $appId]);
    $dd = mc_compute_principal_dd($app, $docStmt->fetchAll());

    if ($dd['has_fail']) {
        sssi_json_response(422, [
            'ok' => false,
            'error' => 'Cannot launch 150-day Provisional Track while one or more Due Diligence gates are marked FAIL.',
        ]);
    }

    $startDate = mc_validate_date_or_null(isset($input['provisional_start_date']) ? (string) $input['provisional_start_date'] : null)
        ?? gmdate('Y-m-d');
    $vesselCount = max(1, (int) ($input['vessel_count'] ?? 1));
    $startTs = strtotime($startDate . ' 00:00:00 UTC') ?: time();
    $deadline = gmdate('Y-m-d', $startTs + (150 * 86400));
    $nowUtc = gmdate('Y-m-d H:i:s');
    $dmwNote = trim(sprintf('Linked from Principal Onboarding %s (DD Score %d/100)', (string) $app['app_code'], $dd['dd_score']));

    if (!empty($app['dmw_accreditation_id'])) {
        $dmwId = (int) $app['dmw_accreditation_id'];
        $pdo->prepare(
            "UPDATE dmw_accreditations
             SET principal_name = :p, country = :c, vessel_count = :vc,
                 provisional_start_date = :sd, deadline_150_day = :dl, stage = 'provisional_active', notes = :n
             WHERE id = :id"
        )->execute([
            ':p' => (string) $app['company_name'],
            ':c' => (string) $app['country_region'],
            ':vc' => $vesselCount,
            ':sd' => $startDate,
            ':dl' => $deadline,
            ':n' => $dmwNote,
            ':id' => $dmwId,
        ]);
    } else {
        $pdo->prepare(
            "INSERT INTO dmw_accreditations (
                principal_name, country, vessel_count, provisional_start_date, deadline_150_day, stage, notes, created_at
            ) VALUES (
                :p, :c, :vc, :sd, :dl, 'provisional_active', :n, :ca
            )"
        )->execute([
            ':p' => (string) $app['company_name'],
            ':c' => (string) $app['country_region'],
            ':vc' => $vesselCount,
            ':sd' => $startDate,
            ':dl' => $deadline,
            ':n' => $dmwNote,
            ':ca' => $nowUtc,
        ]);
        $dmwId = (int) $pdo->lastInsertId();
    }

    $pdo->prepare(
        "UPDATE principal_applications
         SET dmw_accreditation_id = :dmw_id, track_stage = 'provisional_active',
             dd_score = :score, dd_risk_tier = :tier
         WHERE id = :id"
    )->execute([
        ':dmw_id' => $dmwId,
        ':score' => $dd['dd_score'],
        ':tier' => $dd['dd_risk_tier'],
        ':id' => $appId,
    ]);

    mc_audit_log(
        $pdo,
        'PRINCIPAL_PROVISIONAL_LAUNCHED',
        sprintf('%s (%s)', $app['app_code'], $app['company_name']),
        sprintf('Launched 150-day DMW provisional track (ID#%d, Deadline %s)', $dmwId, $deadline),
        (int) $user['id'],
        (string) $user['name']
    );

    $appStmt->execute([':id' => $appId]);
    sssi_json_response(200, ['ok' => true, 'principal' => mc_format_principal_row($pdo, (array) $appStmt->fetch(), $config, true)]);
}

// ============================================================================
// ADVANCE / SYNC TRACK STAGE
// ============================================================================
if ($action === 'advance_stage') {
    $stage = trim((string) ($input['track_stage'] ?? ''));
    if (!isset(MC_PRINCIPAL_TRACK_STAGES[$stage])) {
        sssi_json_response(422, ['ok' => false, 'error' => 'Invalid onboarding track stage.']);
    }
    if (in_array($stage, ['provisional_active', 'audit_review', 'full_accredited', 'rejected'], true) && !$canCompliance) {
        sssi_json_response(403, ['ok' => false, 'error' => 'Compliance Officer permission (compliance.manage) is required for this transition.']);
    }

    $pdo->prepare('UPDATE principal_applications SET track_stage = :st WHERE id = :id')
        ->execute([':st' => $stage, ':id' => $appId]);

    if (!empty($app['dmw_accreditation_id'])) {
        $dmwMap = [
            'provisional_filing' => 'filing',
            'provisional_active' => 'provisional_active',
            'audit_review' => 'audit_review',
            'full_accredited' => 'full_accredited',
        ];
        if (isset($dmwMap[$stage])) {
            $pdo->prepare('UPDATE dmw_accreditations SET stage = :st WHERE id = :id')
                ->execute([':st' => $dmwMap[$stage], ':id' => (int) $app['dmw_accreditation_id']]);
        }
    }

    mc_audit_log(
        $pdo,
        'PRINCIPAL_STAGE_UPDATED',
        sprintf('%s (%s)', $app['app_code'], $app['company_name']),
        sprintf('Stage %s -> %s', (string) $app['track_stage'], $stage),
        (int) $user['id'],
        (string) $user['name']
    );

    $appStmt->execute([':id' => $appId]);
    sssi_json_response(200, ['ok' => true, 'principal' => mc_format_principal_row($pdo, (array) $appStmt->fetch(), $config, true)]);
}

sssi_json_response(400, ['ok' => false, 'error' => 'Unsupported principal onboarding action.']);

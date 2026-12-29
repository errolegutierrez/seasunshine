<?php
declare(strict_types=1);

/**
 * Sea Sunshine Shipping, Inc. — Principal Self-Registration, RFQ & Onboarding Portal API
 * Supports:
 *   - action=register       : Public self-registration + optional initial RFQ -> returns 1-time 64-hex workspace token
 *   - action=upload_doc     : Token-authenticated encrypted onboarding document upload (SSSIQCV1 outside webroot)
 *   - action=submit_rfq     : Token-authenticated additional crew RFQ linked to principal dossier
 *   - action=update_profile : Token-authenticated update of corporate / fleet details pre-accreditation
 */

require_once dirname(__DIR__) . '/api/_bootstrap.php';
require_once dirname(__DIR__) . '/mission-control/_helpers.php';
require_once dirname(__DIR__) . '/mission-control/_auth.php';

if (PHP_SAPI !== 'cli' && !headers_sent()) {
    header('X-Robots-Tag: noindex, nofollow, noarchive');
    header('Referrer-Policy: no-referrer');
}
sssi_set_json_headers(false);
sssi_require_method('POST');

$config = sssi_load_config();
sssi_assert_origin($config);
sssi_enforce_rate_limit($config, 'principal_portal');
sssi_start_secure_session();

$contentType = strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? ''));
$isJson = str_contains($contentType, 'application/json');
$input = $isJson ? sssi_read_json_body() : $_POST;

sssi_verify_csrf(isset($input['csrf_token']) ? (string) $input['csrf_token'] : null);

// Honeypot silently drops automated bot traffic
if (sssi_check_honeypot($input['website_trap'] ?? null)) {
    sssi_json_response(200, ['ok' => true, 'queued' => true]);
}

$action = trim((string) ($input['action'] ?? ''));
$pdo = sssi_db($config);

/**
 * Authenticate a tokenized Principal Onboarding Workspace session.
 *
 * @return array<string, mixed>
 */
function pp_load_authenticated_app(PDO $pdo, string $rawToken): array
{
    $token = strtolower(trim($rawToken));
    if (preg_match('/^[a-f0-9]{64}$/', $token) !== 1) {
        sssi_json_response(401, ['ok' => false, 'error' => 'Invalid workspace access token format.']);
    }

    $tokenHash = sssi_hash_token_512($token);
    $stmt = $pdo->prepare('SELECT * FROM principal_applications WHERE access_token_hash = :hash LIMIT 1');
    $stmt->execute([':hash' => $tokenHash]);
    $row = $stmt->fetch();
    if (!is_array($row)) {
        sssi_json_response(404, ['ok' => false, 'error' => 'Onboarding workspace not found or link has been rotated.']);
    }

    $expTs = strtotime((string) ($row['token_expires_at'] ?? '') . ' UTC');
    if ($expTs === false || $expTs <= time()) {
        sssi_json_response(401, ['ok' => false, 'error' => 'This onboarding workspace link has expired. Contact manning@seasunshineshipping.com.ph to reissue.']);
    }

    return $row;
}

/**
 * Recompute & persist Due Diligence score, docs status, and risk tier.
 *
 * @param array<string, mixed> $app
 * @return array<string, mixed>
 */
function pp_recalculate_and_persist_dd(PDO $pdo, array $app): array
{
    $docStmt = $pdo->prepare('SELECT doc_type, review_status FROM principal_documents WHERE application_id = :id');
    $docStmt->execute([':id' => (int) $app['id']]);
    $docs = $docStmt->fetchAll();

    $dd = mc_compute_principal_dd($app, $docs);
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

// ============================================================================
// ACTION 1: PUBLIC SELF-REGISTRATION (+ OPTIONAL INITIAL RFQ)
// ============================================================================
if ($action === 'register') {
    sssi_require_dpa_consent($input['dpa_consent'] ?? null);

    $attMlc = filter_var($input['attestation_mlc'] ?? false, FILTER_VALIDATE_BOOLEAN);
    $attRa = filter_var($input['attestation_ra12021'] ?? false, FILTER_VALIDATE_BOOLEAN);
    $attNonHaz = filter_var($input['attestation_non_hazardous'] ?? false, FILTER_VALIDATE_BOOLEAN);
    if (!$attMlc || !$attRa || !$attNonHaz) {
        sssi_json_response(422, [
            'ok' => false,
            'error' => 'Please confirm all three statutory attestations (MLC 2006, RA 12021 Sec. 31 Zero Fee, and Approved Non-Hazardous Fleet Scope).',
        ]);
    }

    $companyName = sssi_sanitize_text($input['company_name'] ?? '', 190);
    $imoNo = mc_normalize_nullable_str(isset($input['imo_company_no']) ? (string) $input['imo_company_no'] : null, 32);
    $country = sssi_sanitize_text($input['country_region'] ?? '', 100);
    $address = mc_normalize_nullable_str(isset($input['business_address']) ? (string) $input['business_address'] : null, 500);
    $website = mc_normalize_nullable_str(isset($input['website_url']) ? (string) $input['website_url'] : null, 255);
    $principalName = sssi_sanitize_text($input['principal_name'] ?? '', 160);
    $principalTitle = mc_normalize_nullable_str(isset($input['principal_title']) ? (string) $input['principal_title'] : null, 120);
    $email = sssi_validate_email($input['contact_email'] ?? '');
    $phone = mc_normalize_nullable_str(isset($input['contact_phone']) ? (string) $input['contact_phone'] : null, 64);
    $wechat = mc_normalize_nullable_str(isset($input['contact_wechat']) ? (string) $input['contact_wechat'] : null, 80);
    $channel = sssi_sanitize_text($input['preferred_channel'] ?? 'Direct Email', 64);
    $fleetSize = mc_normalize_nullable_str(isset($input['fleet_size']) ? (string) $input['fleet_size'] : null, 64);
    $flagStates = mc_normalize_nullable_str(isset($input['flag_states']) ? (string) $input['flag_states'] : null, 255);
    $piClub = mc_normalize_nullable_str(isset($input['pi_club_insurer']) ? (string) $input['pi_club_insurer'] : null, 190);
    $track = trim((string) ($input['onboarding_track'] ?? 'provisional_150_day'));

    if (!in_array($track, ['provisional_150_day', 'existing_dmw_accredited'], true)) {
        $track = 'provisional_150_day';
    }
    if (!in_array($channel, ['Direct Email', 'WhatsApp Business', 'WeChat'], true)) {
        $channel = 'Direct Email';
    }

    if ($website !== null && !preg_match('/^https?:\/\//i', $website)) {
        $website = 'https://' . ltrim($website, '/');
    }
    if ($website !== null && filter_var($website, FILTER_VALIDATE_URL) === false) {
        $website = null;
    }

    $rawVessels = $input['vessel_classes'] ?? [];
    if (is_string($rawVessels)) {
        $decoded = json_decode($rawVessels, true);
        $rawVessels = is_array($decoded) ? $decoded : array_filter(array_map('trim', explode(',', $rawVessels)));
    }
    $vesselClasses = [];
    if (is_array($rawVessels)) {
        foreach ($rawVessels as $vc) {
            $clean = sssi_sanitize_text((string) $vc, 64);
            if (in_array($clean, MC_VESSEL_CLASSES, true) && !in_array($clean, $vesselClasses, true)) {
                $vesselClasses[] = $clean;
            }
        }
    }

    if ($companyName === '' || $country === '' || $principalName === '' || $email === null || $vesselClasses === []) {
        sssi_json_response(422, [
            'ok' => false,
            'error' => 'Company Name, Country/Region, Principal Contact Name, valid Corporate Email, and at least one approved Vessel Class are required.',
        ]);
    }

    $includeRfq = filter_var($input['include_rfq'] ?? false, FILTER_VALIDATE_BOOLEAN);
    $rfqVessel = sssi_sanitize_text($input['rfq_vessel_class'] ?? ($vesselClasses[0] ?? 'Bulk Carrier'), 64);
    if (!in_array($rfqVessel, MC_VESSEL_CLASSES, true)) {
        $rfqVessel = $vesselClasses[0];
    }
    $rfqRanks = sssi_sanitize_text($input['rfq_requested_ranks'] ?? '', 500);
    $rfqNotes = sssi_sanitize_text($input['rfq_notes'] ?? '', 1200);
    $rfqWindow = sssi_sanitize_text($input['rfq_embarkation_window'] ?? 'Within 30 Days', 64);

    if ($includeRfq && $rfqRanks === '') {
        sssi_json_response(422, ['ok' => false, 'error' => 'Please specify at least one rank or select Full Crew Package for your RFQ.']);
    }

    $sweepText = implode(' ', [
        $companyName, $principalName, (string) $principalTitle, (string) $address,
        (string) $flagStates, (string) $piClub, implode(' ', $vesselClasses),
        $rfqVessel, $rfqRanks, $rfqNotes,
    ]);
    if (mc_contains_prohibited_fleet_term($sweepText)) {
        sssi_json_response(422, [
            'ok' => false,
            'error' => 'Fleet policy block: SSSI strictly serves Dry Cargo / Car Carriers, Offshore Rigs, and Cruise / Yacht fleets.',
        ]);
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
        'contact_wechat' => $wechat,
    ], $config);

    $initialApp = [
        'track_stage' => 'intake_submitted',
        'dd_corporate_status' => 'pending',
        'dd_sanctions_status' => 'pending',
        'dd_fleet_scope_status' => 'pass',
        'dd_mlc_financial_status' => 'pending',
        'dd_wage_compliance_status' => 'pending',
        'dd_docs_status' => 'pending',
    ];
    $ddInit = mc_compute_principal_dd($initialApp, []);

    $pdo->beginTransaction();
    try {
        $ins = $pdo->prepare(
            "INSERT INTO principal_applications (
                app_code, access_token_hash, access_token_preview, token_expires_at,
                company_name, imo_company_no, country_region, business_address, website_url,
                principal_name, principal_title, contact_email, email_blind_idx, contact_phone, contact_wechat,
                preferred_channel, fleet_size, flag_states, vessel_classes_json, pi_club_insurer,
                onboarding_track, track_stage,
                dd_fleet_scope_status, dd_score, dd_risk_tier,
                attestation_mlc, attestation_ra12021, attestation_non_hazardous,
                dpa_consent_at, created_at
            ) VALUES (
                :app_code, :token_hash, :token_preview, :expires_at,
                :company_name, :imo_no, :country, :address, :website,
                :principal_name, :principal_title, :contact_email, :email_blind_idx, :contact_phone, :contact_wechat,
                :channel, :fleet_size, :flag_states, :vessels_json, :pi_club,
                :track, 'intake_submitted',
                'pass', :dd_score, :dd_risk_tier,
                1, 1, 1,
                :dpa_consent_at, :created_at
            )"
        );
        $ins->execute([
            ':app_code' => $appCode,
            ':token_hash' => $tokenHash,
            ':token_preview' => $tokenPreview,
            ':expires_at' => $expiresAt,
            ':company_name' => $companyName,
            ':imo_no' => $imoNo,
            ':country' => $country,
            ':address' => $address,
            ':website' => $website,
            ':principal_name' => $principalName,
            ':principal_title' => $principalTitle,
            ':contact_email' => $protected['contact_email'],
            ':email_blind_idx' => $protected['email_blind_idx'],
            ':contact_phone' => $protected['contact_phone'],
            ':contact_wechat' => $protected['contact_wechat'],
            ':channel' => $channel,
            ':fleet_size' => $fleetSize,
            ':flag_states' => $flagStates,
            ':vessels_json' => (string) json_encode($vesselClasses, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ':pi_club' => $piClub,
            ':track' => $track,
            ':dd_score' => $ddInit['dd_score'],
            ':dd_risk_tier' => $ddInit['dd_risk_tier'],
            ':dpa_consent_at' => $nowUtc,
            ':created_at' => $nowUtc,
        ]);
        $appId = (int) $pdo->lastInsertId();

        $rfqCode = null;
        if ($includeRfq) {
            $rfqCode = sssi_generate_ref_id('RFQ');
            $combinedNotes = trim(implode(' | ', array_filter([
                'Principal Onboarding: ' . $appCode,
                'Embarkation: ' . $rfqWindow,
                $rfqNotes !== '' ? $rfqNotes : null,
            ])));
            $pdo->prepare(
                "INSERT INTO rfq_inquiries (
                    rfq_code, principal_name, company_name, fleet_size, country_region,
                    preferred_channel, vessel_class, requested_ranks, notes, status,
                    principal_application_id, created_at
                ) VALUES (
                    :rfq_code, :principal_name, :company_name, :fleet_size, :country,
                    :channel, :vessel_class, :requested_ranks, :notes, 'new',
                    :app_id, :created_at
                )"
            )->execute([
                ':rfq_code' => $rfqCode,
                ':principal_name' => $principalName,
                ':company_name' => $companyName,
                ':fleet_size' => $fleetSize,
                ':country' => $country,
                ':channel' => $channel,
                ':vessel_class' => $rfqVessel,
                ':requested_ranks' => $rfqRanks,
                ':notes' => $combinedNotes,
                ':app_id' => $appId,
                ':created_at' => $nowUtc,
            ]);
        }

        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        sssi_log_event($config, 'principal-portal', 'Registration transaction failed', ['error' => $e->getMessage()]);
        sssi_json_response(500, ['ok' => false, 'error' => 'Unable to save registration right now. Please try again.']);
    }

    mc_audit_log(
        $pdo,
        'PRINCIPAL_SELF_REGISTERED',
        sprintf('%s (%s)', $appCode, $companyName),
        sprintf('Track=%s | Country=%s | Vessels=%s%s', $track, $country, implode(', ', $vesselClasses), $rfqCode !== null ? ' | RFQ=' . $rfqCode : ''),
        null,
        'Principal Self-Registration: ' . $companyName
    );
    if ($rfqCode !== null) {
        mc_audit_log(
            $pdo,
            'PRINCIPAL_RFQ_LINKED',
            sprintf('%s (%s)', $rfqCode, $appCode),
            sprintf('%s — %s (%s)', $rfqVessel, $rfqRanks, $rfqWindow),
            null,
            'Principal Self-Registration: ' . $companyName
        );
    }

    $publicBase = rtrim((string) ($config['PUBLIC_SITE_URL'] ?? 'https://seasunshineshipping.com.ph'), '/');
    $portalUrl = $publicBase . '/principal-portal/?token=' . $rawToken;

    sssi_send_mail(
        $config,
        (string) ($config['MANNING_EMAIL'] ?? 'manning@seasunshineshipping.com.ph'),
        sprintf('[Principal Onboarding %s] %s (%s)', $appCode, $companyName, $country),
        implode("\n", [
            'New Ship Principal Self-Registration — Sea Sunshine Shipping, Inc.',
            'Application Code: ' . $appCode,
            'Company: ' . $companyName . ($imoNo !== null ? ' (IMO ' . $imoNo . ')' : ''),
            'Country / Region: ' . $country,
            'Contact: ' . $principalName . ($principalTitle !== null ? ' — ' . $principalTitle : ''),
            'Email: ' . $email,
            'Fleet Size: ' . ($fleetSize ?? 'Not specified'),
            'Approved Vessel Classes: ' . implode(', ', $vesselClasses),
            'Onboarding Track: ' . $track,
            'Linked RFQ: ' . ($rfqCode !== null ? $rfqCode . ' (' . $rfqVessel . ' — ' . $rfqRanks . ')' : 'None yet'),
            'RA 10173 / MLC / RA 12021 Attestations: Verified',
            'Review in Mission Control: principals.php',
        ]),
        $email
    );

    sssi_send_mail(
        $config,
        $email,
        sprintf('Your Private SSSI Onboarding Workspace (%s)', $appCode),
        implode("\n", [
            'Dear ' . $principalName . ',',
            '',
            'Thank you for registering ' . $companyName . ' with Sea Sunshine Shipping, Inc. (POEA-043-SB-060221-R-MLC | TQCSI ISO 9001:2015 PH187-QC).',
            'Use the private link below to upload your 2026 DMW 150-day provisional onboarding documents, track due diligence verification, and submit crew RFQs:',
            $portalUrl,
            '',
            'This encrypted link remains active for 30 days. Do not forward it outside your crewing/compliance team.',
            '',
            'Manila Operations Desk: manning@seasunshineshipping.com.ph | +63960-840-7698 (WhatsApp)',
        ])
    );

    sssi_json_response(201, [
        'ok' => true,
        'app_code' => $appCode,
        'rfq_code' => $rfqCode,
        'token' => $rawToken,
        'portal_url' => $portalUrl,
        'expires_at' => $expiresAt,
    ]);
}

// ============================================================================
// ACTION 2: TOKEN-AUTHENTICATED DOCUMENT UPLOAD (SSSIQCV1 ENCRYPTED VAULT)
// ============================================================================
if ($action === 'upload_doc') {
    $app = pp_load_authenticated_app($pdo, (string) ($input['token'] ?? ''));
    $appId = (int) $app['id'];
    $appCode = (string) $app['app_code'];

    if (in_array((string) $app['track_stage'], ['rejected'], true)) {
        sssi_json_response(403, ['ok' => false, 'error' => 'Document uploads are closed for this dossier. Contact manning@seasunshineshipping.com.ph.']);
    }

    $docType = trim((string) ($input['doc_type'] ?? ''));
    if (!isset(MC_PRINCIPAL_DOC_TYPES[$docType])) {
        sssi_json_response(422, ['ok' => false, 'error' => 'Invalid onboarding document slot.']);
    }

    if (!isset($_FILES['document']) || !is_array($_FILES['document'])) {
        sssi_json_response(422, ['ok' => false, 'error' => 'Please select a PDF, JPG, or PNG file to upload (max 5MB).']);
    }

    try {
        $stored = mc_store_encrypted_principal_doc($_FILES['document'], $appCode, $docType, $config);
    } catch (InvalidArgumentException $e) {
        sssi_json_response(422, ['ok' => false, 'error' => $e->getMessage()]);
    } catch (Throwable $e) {
        sssi_log_event($config, 'principal-portal', 'Encrypted document store failed', ['app_code' => $appCode, 'doc_type' => $docType, 'error' => $e->getMessage()]);
        sssi_json_response(500, ['ok' => false, 'error' => 'Unable to store encrypted document right now.']);
    }

    $prevStmt = $pdo->prepare('SELECT id, stored_filename FROM principal_documents WHERE application_id = :app_id AND doc_type = :dt LIMIT 1');
    $prevStmt->execute([':app_id' => $appId, ':dt' => $docType]);
    $prev = $prevStmt->fetch();
    $nowUtc = gmdate('Y-m-d H:i:s');

    if (is_array($prev)) {
        $oldFile = basename((string) ($prev['stored_filename'] ?? ''));
        if ($oldFile !== '') {
            $oldPath = rtrim((string) ($config['UPLOAD_DIR'] ?? ''), '/\\') . DIRECTORY_SEPARATOR . $oldFile;
            if (is_file($oldPath)) {
                @unlink($oldPath);
            }
        }
        $pdo->prepare(
            "UPDATE principal_documents
             SET original_label = :label, stored_filename = :fname, mime_type = :mime, file_bytes = :bytes,
                 uploaded_by_actor = :actor, review_status = 'uploaded', review_note = NULL,
                 reviewed_by = NULL, reviewed_at = NULL, updated_at = :now
             WHERE id = :id"
        )->execute([
            ':label' => $stored['original_label'],
            ':fname' => $stored['stored_filename'],
            ':mime' => $stored['mime_type'],
            ':bytes' => $stored['file_bytes'],
            ':actor' => 'Principal: ' . (string) $app['company_name'],
            ':now' => $nowUtc,
            ':id' => (int) $prev['id'],
        ]);
        $docId = (int) $prev['id'];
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
            ':actor' => 'Principal: ' . (string) $app['company_name'],
            ':now' => $nowUtc,
            ':now2' => $nowUtc,
        ]);
        $docId = (int) $pdo->lastInsertId();
    }

    if ((string) $app['track_stage'] === 'intake_submitted') {
        $pdo->prepare("UPDATE principal_applications SET track_stage = 'due_diligence' WHERE id = :id")->execute([':id' => $appId]);
        $app['track_stage'] = 'due_diligence';
    }

    $dd = pp_recalculate_and_persist_dd($pdo, $app);

    mc_audit_log(
        $pdo,
        'PRINCIPAL_DOC_UPLOADED',
        sprintf('%s (%s)', $appCode, $docType),
        sprintf('Encrypted upload %s (%d bytes, %s)', $stored['original_label'], $stored['file_bytes'], $stored['mime_type']),
        null,
        'Principal: ' . (string) $app['company_name']
    );

    sssi_json_response(200, [
        'ok' => true,
        'document' => [
            'id' => $docId,
            'doc_type' => $docType,
            'original_label' => $stored['original_label'],
            'mime_type' => $stored['mime_type'],
            'file_bytes' => $stored['file_bytes'],
            'review_status' => 'uploaded',
            'updated_at' => $nowUtc,
        ],
        'track_stage' => (string) $app['track_stage'],
        'dd' => $dd,
    ]);
}

// ============================================================================
// ACTION 3: TOKEN-AUTHENTICATED ADDITIONAL RFQ SUBMISSION
// ============================================================================
if ($action === 'submit_rfq') {
    $app = pp_load_authenticated_app($pdo, (string) ($input['token'] ?? ''));
    $appId = (int) $app['id'];
    $appCode = (string) $app['app_code'];

    $vessel = sssi_sanitize_text($input['vessel_class'] ?? '', 64);
    $ranks = sssi_sanitize_text($input['requested_ranks'] ?? '', 500);
    $embarkation = sssi_sanitize_text($input['embarkation_window'] ?? 'Within 30 Days', 64);
    $notes = sssi_sanitize_text($input['notes'] ?? '', 1200);

    if (!in_array($vessel, MC_VESSEL_CLASSES, true) || $ranks === '') {
        sssi_json_response(422, ['ok' => false, 'error' => 'Approved Vessel Class and Requested Ranks are required.']);
    }
    if (mc_contains_prohibited_fleet_term($vessel . ' ' . $ranks . ' ' . $notes)) {
        sssi_json_response(422, ['ok' => false, 'error' => 'Fleet policy block: prohibited vessel or rank term detected.']);
    }

    $rfqCode = sssi_generate_ref_id('RFQ');
    $nowUtc = gmdate('Y-m-d H:i:s');
    $combinedNotes = trim(implode(' | ', array_filter([
        'Principal Onboarding: ' . $appCode,
        'Embarkation: ' . $embarkation,
        $notes !== '' ? $notes : null,
    ])));

    $pdo->prepare(
        "INSERT INTO rfq_inquiries (
            rfq_code, principal_name, company_name, fleet_size, country_region,
            preferred_channel, vessel_class, requested_ranks, notes, status,
            principal_application_id, created_at
        ) VALUES (
            :rfq_code, :principal_name, :company_name, :fleet_size, :country,
            :channel, :vessel_class, :requested_ranks, :notes, 'new',
            :app_id, :created_at
        )"
    )->execute([
        ':rfq_code' => $rfqCode,
        ':principal_name' => (string) $app['principal_name'],
        ':company_name' => (string) $app['company_name'],
        ':fleet_size' => $app['fleet_size'],
        ':country' => (string) $app['country_region'],
        ':channel' => (string) $app['preferred_channel'],
        ':vessel_class' => $vessel,
        ':requested_ranks' => $ranks,
        ':notes' => $combinedNotes,
        ':app_id' => $appId,
        ':created_at' => $nowUtc,
    ]);
    $rfqId = (int) $pdo->lastInsertId();

    mc_audit_log(
        $pdo,
        'PRINCIPAL_PORTAL_RFQ',
        sprintf('%s (%s)', $rfqCode, $appCode),
        sprintf('%s — %s (%s)', $vessel, $ranks, $embarkation),
        null,
        'Principal: ' . (string) $app['company_name']
    );

    sssi_send_mail(
        $config,
        (string) ($config['MANNING_EMAIL'] ?? 'manning@seasunshineshipping.com.ph'),
        sprintf('[Portal RFQ %s] %s — %s', $rfqCode, $app['company_name'], $vessel),
        implode("\n", [
            'New Fleet Crew RFQ submitted via Principal Onboarding Workspace',
            'Application Code: ' . $appCode,
            'Company: ' . (string) $app['company_name'],
            'RFQ Code: ' . $rfqCode,
            'Vessel Class: ' . $vessel,
            'Requested Ranks: ' . $ranks,
            'Embarkation: ' . $embarkation,
            'Notes: ' . ($notes !== '' ? $notes : 'None'),
        ])
    );

    sssi_json_response(201, [
        'ok' => true,
        'rfq' => [
            'id' => $rfqId,
            'rfq_code' => $rfqCode,
            'vessel_class' => $vessel,
            'requested_ranks' => $ranks,
            'status' => 'new',
            'created_at' => $nowUtc,
        ],
    ]);
}

// ============================================================================
// ACTION 4: TOKEN-AUTHENTICATED CORPORATE PROFILE UPDATE
// ============================================================================
if ($action === 'update_profile') {
    $app = pp_load_authenticated_app($pdo, (string) ($input['token'] ?? ''));
    if (in_array((string) $app['track_stage'], ['full_accredited', 'rejected'], true)) {
        sssi_json_response(403, ['ok' => false, 'error' => 'Profile edits are locked after final accreditation decision.']);
    }

    $imoNo = mc_normalize_nullable_str(isset($input['imo_company_no']) ? (string) $input['imo_company_no'] : null, 32);
    $address = mc_normalize_nullable_str(isset($input['business_address']) ? (string) $input['business_address'] : null, 500);
    $website = mc_normalize_nullable_str(isset($input['website_url']) ? (string) $input['website_url'] : null, 255);
    $fleetSize = mc_normalize_nullable_str(isset($input['fleet_size']) ? (string) $input['fleet_size'] : null, 64);
    $flagStates = mc_normalize_nullable_str(isset($input['flag_states']) ? (string) $input['flag_states'] : null, 255);
    $piClub = mc_normalize_nullable_str(isset($input['pi_club_insurer']) ? (string) $input['pi_club_insurer'] : null, 190);

    if ($website !== null && !preg_match('/^https?:\/\//i', $website)) {
        $website = 'https://' . ltrim($website, '/');
    }
    if ($website !== null && filter_var($website, FILTER_VALIDATE_URL) === false) {
        $website = null;
    }

    $rawVessels = $input['vessel_classes'] ?? [];
    if (is_string($rawVessels)) {
        $dec = json_decode($rawVessels, true);
        $rawVessels = is_array($dec) ? $dec : array_filter(array_map('trim', explode(',', $rawVessels)));
    }
    $vesselClasses = [];
    if (is_array($rawVessels)) {
        foreach ($rawVessels as $vc) {
            $clean = sssi_sanitize_text((string) $vc, 64);
            if (in_array($clean, MC_VESSEL_CLASSES, true) && !in_array($clean, $vesselClasses, true)) {
                $vesselClasses[] = $clean;
            }
        }
    }
    if ($vesselClasses === []) {
        $existingV = json_decode((string) ($app['vessel_classes_json'] ?? '[]'), true);
        $vesselClasses = is_array($existingV) && $existingV !== [] ? $existingV : ['Bulk Carrier'];
    }

    if (mc_contains_prohibited_fleet_term(implode(' ', [(string) $address, (string) $flagStates, (string) $piClub, implode(' ', $vesselClasses)]))) {
        sssi_json_response(422, ['ok' => false, 'error' => 'Fleet policy block: prohibited term detected.']);
    }

    $pdo->prepare(
        'UPDATE principal_applications
         SET imo_company_no = :imo, business_address = :addr, website_url = :web,
             fleet_size = :fleet, flag_states = :flags, pi_club_insurer = :pi,
             vessel_classes_json = :vessels
         WHERE id = :id'
    )->execute([
        ':imo' => $imoNo,
        ':addr' => $address,
        ':web' => $website,
        ':fleet' => $fleetSize,
        ':flags' => $flagStates,
        ':pi' => $piClub,
        ':vessels' => (string) json_encode($vesselClasses, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ':id' => (int) $app['id'],
    ]);

    mc_audit_log(
        $pdo,
        'PRINCIPAL_PROFILE_UPDATED',
        (string) $app['app_code'],
        sprintf('Updated IMO/fleet metadata (IMO=%s, Flags=%s)', $imoNo ?? 'n/a', $flagStates ?? 'n/a'),
        null,
        'Principal: ' . (string) $app['company_name']
    );

    sssi_json_response(200, ['ok' => true]);
}

sssi_json_response(400, ['ok' => false, 'error' => 'Unsupported principal portal action.']);

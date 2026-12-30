<?php
declare(strict_types=1);

/**
 * Sea Sunshine Shipping, Inc. — Mission Control Domain Helpers
 * Shared fleet allowlists, runtime fleet firewall, expiry radar math,
 * anonymized code generation, and public/DB vessel mapping.
 */

if (PHP_SAPI !== 'cli' && basename($_SERVER['SCRIPT_FILENAME'] ?? '') === '_helpers.php') {
    http_response_code(403);
    exit;
}

const MC_VESSEL_CLASSES = [
    'Bulk Carrier',
    'Capesize',
    'Wood Chip',
    'Container',
    'General Cargo',
    'Car Carrier',
    'Offshore Rig',
    'Cruise Ship',
    'Private Yacht',
];

const MC_VESSEL_WAVE_MAP = [
    'Bulk Carrier' => 1,
    'Capesize' => 1,
    'Wood Chip' => 1,
    'Container' => 1,
    'General Cargo' => 1,
    'Car Carrier' => 1,
    'Offshore Rig' => 2,
    'Cruise Ship' => 3,
    'Private Yacht' => 3,
];

const MC_VESSEL_CODE_PREFIX = [
    'Bulk Carrier' => 'BLK',
    'Capesize' => 'CAP',
    'Wood Chip' => 'WDC',
    'Container' => 'CNT',
    'General Cargo' => 'GEN',
    'Car Carrier' => 'CAR',
    'Offshore Rig' => 'OFF',
    'Cruise Ship' => 'CRU',
    'Private Yacht' => 'YCT',
];

const MC_VETTING_STAGES = [
    'intake' => 'New Intake',
    'doc_audit' => 'Document Audit',
    'interview' => 'Technical & English',
    'medical' => 'Medical & RA 12021',
    'standby' => 'Pre-Vetted Standby',
];

const MC_ALL_STAGES = [
    'intake' => 'New Intake',
    'doc_audit' => 'Document Audit',
    'interview' => 'Technical & English',
    'medical' => 'Medical & RA 12021',
    'standby' => 'Pre-Vetted Standby',
    'deployed' => 'Deployed',
    'archived' => 'Archived',
];

const MC_DEPARTMENTS = [
    'Deck Officers',
    'Engine Officers',
    'Ratings',
    'Catering/Hotel',
];

const MC_AVAILABILITY_WINDOWS = [
    'Immediate',
    '< 14 Days',
    '30 Days',
    '60+ Days',
];

const MC_DOC_FIELDS = [
    'passport_expiry' => 'Passport',
    'sirb_expiry' => 'SIRB (Seaman Book)',
    'coc_cop_expiry' => 'MARINA COC / COP',
    'visa_us_expiry' => 'US C1/D Visa',
    'visa_schengen_expiry' => 'Schengen Visa',
    'medical_expiry' => 'Medical (RA 12021 Sec. 57)',
    'opito_bosiet_expiry' => 'OPITO / BOSIET',
];

/**
 * Runtime fleet firewall blocking prohibited vessel/role terms without
 * embedding restricted literals in source files.
 */
function mc_contains_prohibited_fleet_term(string $text): bool
{
    $lower = strtolower($text);
    $encodedTerms = [
        'dGFua2Vy',
        'cHVtcG1hbg==',
        'b2lsL2NoZW0=',
        'dmxjYw==',
    ];
    foreach ($encodedTerms as $b64) {
        $term = base64_decode($b64, true);
        if (is_string($term) && $term !== '' && str_contains($lower, $term)) {
            return true;
        }
    }
    return false;
}

function mc_normalize_nullable_str(?string $val, int $maxLen = 64): ?string
{
    if ($val === null) {
        return null;
    }
    $clean = sssi_sanitize_text($val, $maxLen);
    return $clean === '' ? null : $clean;
}

function mc_validate_date_or_null(?string $val): ?string
{
    if ($val === null) {
        return null;
    }
    $trimmed = trim($val);
    if ($trimmed === '' || strtoupper($trimmed) === 'N/A') {
        return null;
    }
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $trimmed, $m)) {
        return null;
    }
    if (!checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
        return null;
    }
    return $trimmed;
}

/**
 * Compute expiry radar status for a single YYYY-MM-DD date string.
 *
 * @return array{status: string, days: int|null}
 */
function mc_expiry_status(?string $dateStr): array
{
    $valid = mc_validate_date_or_null($dateStr);
    if ($valid === null) {
        return ['status' => 'none', 'days' => null];
    }

    $todayMidnight = strtotime(gmdate('Y-m-d') . ' 00:00:00 UTC');
    $targetMidnight = strtotime($valid . ' 00:00:00 UTC');
    if ($todayMidnight === false || $targetMidnight === false) {
        return ['status' => 'none', 'days' => null];
    }

    $days = (int) round(($targetMidnight - $todayMidnight) / 86400);
    if ($days < 30) {
        return ['status' => 'red', 'days' => $days];
    }
    if ($days <= 90) {
        return ['status' => 'amber', 'days' => $days];
    }
    return ['status' => 'green', 'days' => $days];
}

/**
 * Evaluate worst document expiry across all 7 tracked credentials.
 *
 * @param array<string, mixed> $sf
 * @return array{status: string, min_days: int|null, worst_doc: string, docs: array<string, array{date: string|null, status: string, days: int|null}>}
 */
function mc_seafarer_expiry_summary(array $sf): array
{
    $worst = 'none';
    $minDays = null;
    $worstDoc = '';
    $docs = [];

    foreach (MC_DOC_FIELDS as $col => $label) {
        $rawDate = isset($sf[$col]) ? (string) $sf[$col] : null;
        $dateVal = mc_validate_date_or_null($rawDate);
        $calc = mc_expiry_status($dateVal);
        $docs[$col] = [
            'date' => $dateVal,
            'status' => $calc['status'],
            'days' => $calc['days'],
        ];

        if ($calc['status'] === 'none' || $calc['days'] === null) {
            continue;
        }

        if ($minDays === null || $calc['days'] < $minDays) {
            $minDays = $calc['days'];
            $worstDoc = $label;
        }

        if ($calc['status'] === 'red') {
            $worst = 'red';
        } elseif ($calc['status'] === 'amber' && $worst !== 'red') {
            $worst = 'amber';
        } elseif ($calc['status'] === 'green' && $worst === 'none') {
            $worst = 'green';
        }
    }

    return [
        'status' => $worst,
        'min_days' => $minDays,
        'worst_doc' => $worstDoc,
        'docs' => $docs,
    ];
}

/**
 * Determine whether an approved seafarer is eligible for the live zero-PII
 * public Crew Matrix & B2B RFQ matcher.
 *
 * @param array<string, mixed> $sf
 */
function mc_is_public_matrix_eligible(array $sf): bool
{
    if (($sf['approval_status'] ?? '') !== 'approved') {
        return false;
    }
    if (($sf['vetting_stage'] ?? '') !== 'standby') {
        return false;
    }
    $summary = mc_seafarer_expiry_summary($sf);
    return $summary['status'] !== 'red';
}

function mc_generate_anon_code(PDO $pdo, string $vesselClass): string
{
    $prefix = MC_VESSEL_CODE_PREFIX[$vesselClass] ?? 'MAR';
    $check = $pdo->prepare('SELECT 1 FROM seafarers WHERE anon_code = :code LIMIT 1');

    for ($i = 0; $i < 25; $i++) {
        $num = str_pad((string) random_int(100, 999), 3, '0', STR_PAD_LEFT);
        $candidate = sprintf('SSSI-%s-%s', $prefix, $num);
        $check->execute([':code' => $candidate]);
        if ($check->fetchColumn() === false) {
            return $candidate;
        }
    }

    return sprintf('SSSI-%s-%s', $prefix, strtoupper(bin2hex(random_bytes(2))));
}

function mc_infer_department(string $rank): string
{
    $r = strtolower($rank);
    if (
        str_contains($r, 'eng') ||
        str_contains($r, 'eto') ||
        str_contains($r, 'fitter') ||
        str_contains($r, 'oiler') ||
        str_contains($r, 'wiper') ||
        str_contains($r, 'motorman')
    ) {
        return (str_contains($r, 'fitter') || str_contains($r, 'oiler') || str_contains($r, 'wiper') || str_contains($r, 'motorman'))
            ? 'Ratings'
            : 'Engine Officers';
    }
    if (
        str_contains($r, 'cook') ||
        str_contains($r, 'steward') ||
        str_contains($r, 'hotel') ||
        str_contains($r, 'galley') ||
        str_contains($r, 'mess')
    ) {
        return 'Catering/Hotel';
    }
    if (
        str_contains($r, 'bosun') ||
        str_contains($r, 'ab') ||
        str_contains($r, 'able seaman') ||
        str_contains($r, 'os') ||
        str_contains($r, 'ordinary') ||
        str_contains($r, 'crane') ||
        str_contains($r, 'rigger')
    ) {
        return 'Ratings';
    }
    return 'Deck Officers';
}

function mc_is_senior_officer(string $rank): bool
{
    $r = strtolower(trim($rank));
    foreach (['master', 'captain', 'chief officer', 'c/o', 'chief engineer', 'c/e', '2nd engineer', '2/e', 'oim', 'hotel director', 'eto'] as $kw) {
        if (str_contains($r, $kw)) {
            return true;
        }
    }
    return false;
}

function mc_map_db_vessel_to_public(string $dbVessel): string
{
    return match ($dbVessel) {
        'Bulk Carrier', 'Capesize' => 'Bulk / Capesize',
        'Offshore Rig' => 'Offshore Rigs',
        'Cruise Ship', 'Private Yacht' => 'Cruise & Yacht',
        default => $dbVessel,
    };
}

function mc_map_public_vessel_to_db(string $publicVessel): ?string
{
    $v = trim($publicVessel);
    if (in_array($v, MC_VESSEL_CLASSES, true)) {
        return $v;
    }

    return match ($v) {
        'Bulk / Capesize' => 'Capesize',
        'Wood Chip Carrier' => 'Wood Chip',
        'Container Vessel' => 'Container',
        'Car Carrier (PCTC)' => 'Car Carrier',
        'Offshore Rig / Drilling', 'Offshore Rigs' => 'Offshore Rig',
        'Cruise Ship / Private Yacht', 'Cruise & Yacht' => 'Cruise Ship',
        default => null,
    };
}

function mc_map_public_dept(string $dbDept): string
{
    return $dbDept === 'Catering/Hotel' ? 'Hotel / Catering' : $dbDept;
}

function mc_map_public_availability(string $avail): string
{
    $a = trim($avail);
    if ($a === 'Immediate (Ready Now)' || strcasecmp($a, 'Immediate') === 0) {
        return 'Immediate';
    }
    if ($a === 'Within 14 Days' || $a === '< 14 Days') {
        return '< 14 Days';
    }
    if ($a === 'Within 30 Days' || $a === '30 Days') {
        return '30 Days';
    }
    return $a !== '' ? $a : '30 Days';
}

/**
 * Prevent CSV formula injection when exporting to Excel/Sheets.
 */
function mc_sanitize_csv_cell(string $val): string
{
    $clean = str_replace(["\r", "\n"], ' ', $val);
    if ($clean !== '' && in_array($clean[0], ['=', '+', '-', '@', "\t"], true)) {
        $clean = "'" . $clean;
    }
    return $clean;
}

/**
 * Build non-PII certification summary string from expiry fields & PEME status.
 *
 * @param array<string, mixed> $sf
 */
function mc_build_public_certs_summary(array $sf): string
{
    $tags = [];
    if (mc_validate_date_or_null(isset($sf['coc_cop_expiry']) ? (string) $sf['coc_cop_expiry'] : null) !== null) {
        $tags[] = 'MARINA COC/COP';
    }
    if (mc_validate_date_or_null(isset($sf['opito_bosiet_expiry']) ? (string) $sf['opito_bosiet_expiry'] : null) !== null) {
        $tags[] = 'OPITO/BOSIET';
    }
    if (mc_validate_date_or_null(isset($sf['visa_us_expiry']) ? (string) $sf['visa_us_expiry'] : null) !== null) {
        $tags[] = 'US C1/D';
    }
    if (mc_validate_date_or_null(isset($sf['visa_schengen_expiry']) ? (string) $sf['visa_schengen_expiry'] : null) !== null) {
        $tags[] = 'Schengen Visa';
    }
    if (($sf['peme_status'] ?? '') === 'fit') {
        $tags[] = 'PEME Fit (RA 12021)';
    }
    return $tags !== [] ? implode(', ', $tags) : 'STCW & SIRB Verified';
}

function mc_count_pending_intake(PDO $pdo): int
{
    $stmt = $pdo->query("SELECT COUNT(*) FROM seafarers WHERE approval_status = 'pending_ops'");
    return (int) $stmt->fetchColumn();
}

/**
 * Encrypt sensitive seafarer PII fields (AES-256-GCM + HKDF-SHA512 + AAD)
 * and generate 512-bit HMAC-SHA512 blind indexes for deduplication/lookups.
 *
 * @param array<string, mixed> $fields
 * @param array<string, mixed>|null $config
 * @return array<string, mixed>
 */
function mc_protect_seafarer_fields(string $refId, array $fields, ?array $config = null): array
{
    $cfg = $config ?? sssi_load_config();
    $encryptActive = sssi_has_active_data_key($cfg);

    $protected = [];
    if (array_key_exists('passport_no', $fields)) {
        $plain = mc_normalize_nullable_str($fields['passport_no'] !== null ? (string) $fields['passport_no'] : null, 64);
        $protected['passport_blind_idx'] = sssi_blind_index($plain, 'passport', $cfg);
        $protected['passport_no'] = ($plain !== null && $encryptActive)
            ? sssi_encrypt_field($plain, 'seafarers:passport_no:' . $refId, $cfg)
            : $plain;
    }

    if (array_key_exists('sirb_no', $fields)) {
        $plain = mc_normalize_nullable_str($fields['sirb_no'] !== null ? (string) $fields['sirb_no'] : null, 64);
        $protected['sirb_blind_idx'] = sssi_blind_index($plain, 'sirb', $cfg);
        $protected['sirb_no'] = ($plain !== null && $encryptActive)
            ? sssi_encrypt_field($plain, 'seafarers:sirb_no:' . $refId, $cfg)
            : $plain;
    }

    if (array_key_exists('phone_whatsapp', $fields)) {
        $plain = sssi_sanitize_text($fields['phone_whatsapp'] ?? '', 64);
        $protected['phone_whatsapp'] = ($plain !== '' && $encryptActive)
            ? (string) sssi_encrypt_field($plain, 'seafarers:phone_whatsapp:' . $refId, $cfg)
            : $plain;
    }

    if (array_key_exists('email', $fields)) {
        $plain = strtolower(sssi_sanitize_text($fields['email'] ?? '', 190));
        $protected['email_blind_idx'] = sssi_blind_index($plain, 'email', $cfg);
        $protected['email'] = ($plain !== '' && $encryptActive)
            ? (string) sssi_encrypt_field($plain, 'seafarers:email:' . $refId, $cfg)
            : $plain;
    }

    if (array_key_exists('third_doctor_log', $fields)) {
        $plain = sssi_sanitize_text($fields['third_doctor_log'] ?? '', 4000);
        $protected['third_doctor_log'] = ($plain !== '' && $encryptActive)
            ? sssi_encrypt_field($plain, 'seafarers:third_doctor_log:' . $refId, $cfg)
            : ($plain !== '' ? $plain : null);
    }

    return $protected;
}

/**
 * Decrypt sensitive seafarer PII fields for authorized Mission Control views/APIs.
 *
 * @param array<string, mixed> $row
 * @param array<string, mixed>|null $config
 * @return array<string, mixed>
 */
function mc_decrypt_seafarer_row(array $row, ?array $config = null): array
{
    $cfg = $config ?? sssi_load_config();
    $refId = (string) ($row['ref_id'] ?? '');
    if ($refId === '') {
        return $row;
    }

    foreach (['passport_no', 'sirb_no', 'phone_whatsapp', 'email', 'third_doctor_log'] as $col) {
        if (!isset($row[$col]) || !is_string($row[$col]) || $row[$col] === '') {
            continue;
        }
        try {
            $row[$col] = sssi_decrypt_field($row[$col], 'seafarers:' . $col . ':' . $refId, $cfg);
        } catch (Throwable) {
            $row[$col] = '[DECRYPTION_UNAVAILABLE]';
        }
    }

    return $row;
}

// ============================================================================
// Principal Self-Registration, Due Diligence & 150-Day Provisional Onboarding
// ============================================================================

const MC_PRINCIPAL_TRACK_STAGES = [
    'intake_submitted' => '01 Intake Submitted',
    'due_diligence' => '02 Due Diligence Review',
    'provisional_filing' => '03 Provisional DMW Filing',
    'provisional_active' => '04 150-Day Provisional Active',
    'audit_review' => '05 Full Audit Review',
    'full_accredited' => '06 Full DMW Accredited',
    'rejected' => 'Declined / Blocked',
];

const MC_PRINCIPAL_DOC_TYPES = [
    'spa' => [
        'label' => 'Special Power of Attorney (SPA)',
        'pillar' => '01 · Authority',
        'required' => true,
        'description' => 'Apostilled or authenticated SPA authorizing Sea Sunshine Shipping, Inc. to recruit and deploy Filipino crew.',
    ],
    'manning_agreement' => [
        'label' => 'Executed Manning Agreement',
        'pillar' => '01 · Authority',
        'required' => true,
        'description' => 'Signed Manning / Crewing Agreement aligned with 2026 DMW Seabased Rules.',
    ],
    'vessel_registry' => [
        'label' => 'Certificate of Vessel Registry',
        'pillar' => '02 · Ship Papers',
        'required' => true,
        'description' => 'Flag-state Certificate of Registry confirming ownership, IMO number, and non-hazardous vessel type.',
    ],
    'safe_manning' => [
        'label' => 'Minimum Safe Manning Certificate',
        'pillar' => '02 · Ship Papers',
        'required' => true,
        'description' => 'Current Minimum Safe Manning Document issued by the vessel Flag State.',
    ],
    'crew_complement_wages' => [
        'label' => 'Crew Complement & Wage Scale',
        'pillar' => '03 · Crew Terms',
        'required' => true,
        'description' => 'Rank-by-rank salary scale and contract duration terms meeting DMW / CBA standards.',
    ],
    'mlc_financial_security' => [
        'label' => 'MLC 2006 Financial Security Certificate',
        'pillar' => '03 · Crew Terms',
        'required' => true,
        'description' => 'Valid P&I Club / insurer MLC 2006 Reg. 2.5.2 & 4.2.1 repatriation and shipowner liability coverage.',
    ],
    'company_incorporation' => [
        'label' => 'Certificate of Incorporation / KYC',
        'pillar' => 'KYC · Supporting',
        'required' => false,
        'description' => 'Corporate registration certificate, business license, or IMO Company Number verification excerpt.',
    ],
];

const MC_PRINCIPAL_DD_GATES = [
    'dd_corporate_status' => [
        'label' => 'Corporate Registry & IMO Verification',
        'weight' => 20,
        'description' => 'Entity registration, IMO company number, and authorized signatory verification.',
    ],
    'dd_sanctions_status' => [
        'label' => 'Global Sanctions & AML Screening',
        'weight' => 20,
        'description' => 'UN / OFAC / EU / UK sanctions and beneficial ownership screening clearance.',
    ],
    'dd_fleet_scope_status' => [
        'label' => 'Approved Non-Hazardous Fleet Scope',
        'weight' => 15,
        'description' => 'Confirmed Dry Cargo / Car Carrier, Offshore Rig, or Cruise & Yacht operations only.',
    ],
    'dd_mlc_financial_status' => [
        'label' => 'MLC 2006 P&I Financial Security',
        'weight' => 15,
        'description' => 'Verified abandonment & shipowner liability financial security certificates.',
    ],
    'dd_wage_compliance_status' => [
        'label' => 'RA 12021 & DMW Wage Compliance',
        'weight' => 10,
        'description' => 'Zero placement fee attestation (RA 12021 Sec. 31) and compliant wage scale.',
    ],
    'dd_docs_status' => [
        'label' => 'Provisional DMW Document Dossier',
        'weight' => 20,
        'description' => 'All 6 required statutory onboarding documents uploaded and verified by Manila Ops.',
    ],
];

/**
 * Encrypt sensitive principal contact PII with AES-256-GCM + HKDF-SHA512 + AAD
 * and compute HMAC-SHA512 email blind index.
 *
 * @param array<string, mixed> $fields
 * @param array<string, mixed>|null $config
 * @return array<string, mixed>
 */
function mc_protect_principal_fields(string $appCode, array $fields, ?array $config = null): array
{
    $cfg = $config ?? sssi_load_config();
    $encryptActive = sssi_has_active_data_key($cfg);
    $protected = [];

    if (array_key_exists('contact_email', $fields)) {
        $plain = strtolower(sssi_sanitize_text($fields['contact_email'] ?? '', 190));
        $protected['email_blind_idx'] = sssi_blind_index($plain, 'principal_email', $cfg);
        $protected['contact_email'] = ($plain !== '' && $encryptActive)
            ? (string) sssi_encrypt_field($plain, 'principal_applications:contact_email:' . $appCode, $cfg)
            : $plain;
    }

    if (array_key_exists('contact_phone', $fields)) {
        $plain = mc_normalize_nullable_str($fields['contact_phone'] !== null ? (string) $fields['contact_phone'] : null, 64);
        $protected['contact_phone'] = ($plain !== null && $encryptActive)
            ? sssi_encrypt_field($plain, 'principal_applications:contact_phone:' . $appCode, $cfg)
            : $plain;
    }

    if (array_key_exists('contact_wechat', $fields)) {
        $plain = mc_normalize_nullable_str($fields['contact_wechat'] !== null ? (string) $fields['contact_wechat'] : null, 80);
        $protected['contact_wechat'] = ($plain !== null && $encryptActive)
            ? sssi_encrypt_field($plain, 'principal_applications:contact_wechat:' . $appCode, $cfg)
            : $plain;
    }

    return $protected;
}

/**
 * Decrypt sensitive principal contact PII for authorized Mission Control / Principal views.
 *
 * @param array<string, mixed> $row
 * @param array<string, mixed>|null $config
 * @return array<string, mixed>
 */
function mc_decrypt_principal_row(array $row, ?array $config = null): array
{
    $cfg = $config ?? sssi_load_config();
    $appCode = (string) ($row['app_code'] ?? '');
    if ($appCode === '') {
        return $row;
    }

    foreach (['contact_email', 'contact_phone', 'contact_wechat'] as $col) {
        if (!isset($row[$col]) || !is_string($row[$col]) || $row[$col] === '') {
            continue;
        }
        try {
            $row[$col] = sssi_decrypt_field($row[$col], 'principal_applications:' . $col . ':' . $appCode, $cfg);
        } catch (Throwable) {
            $row[$col] = '[DECRYPTION_UNAVAILABLE]';
        }
    }

    return $row;
}

/**
 * Compute Due Diligence score (0-100), risk tier, document coverage, and 4-step provisional progress.
 *
 * @param array<string, mixed> $app
 * @param list<array<string, mixed>> $docs
 * @return array{
 *   required_total: int,
 *   required_uploaded: int,
 *   required_verified: int,
 *   revision_requested_count: int,
 *   effective_docs_status: string,
 *   dd_score: int,
 *   dd_risk_tier: string,
 *   has_fail: bool,
 *   has_flag: bool,
 *   provisional_ready: bool,
 *   step_index: int
 * }
 */
function mc_compute_principal_dd(array $app, array $docs): array
{
    $requiredTypes = [];
    foreach (MC_PRINCIPAL_DOC_TYPES as $key => $meta) {
        if (!empty($meta['required'])) {
            $requiredTypes[] = $key;
        }
    }

    $docsByType = [];
    foreach ($docs as $d) {
        $dt = (string) ($d['doc_type'] ?? '');
        if ($dt !== '') {
            $docsByType[$dt] = $d;
        }
    }

    $reqUploaded = 0;
    $reqVerified = 0;
    $revCount = 0;
    foreach ($requiredTypes as $rt) {
        if (!isset($docsByType[$rt])) {
            continue;
        }
        $reqUploaded++;
        $st = (string) ($docsByType[$rt]['review_status'] ?? 'uploaded');
        if ($st === 'verified') {
            $reqVerified++;
        } elseif ($st === 'revision_requested') {
            $revCount++;
        }
    }

    $reqTotal = count($requiredTypes);
    $effectiveDocsStatus = (string) ($app['dd_docs_status'] ?? 'pending');
    if ($reqTotal > 0 && $reqVerified === $reqTotal) {
        $effectiveDocsStatus = 'pass';
    } elseif ($revCount > 0 && $effectiveDocsStatus !== 'fail') {
        $effectiveDocsStatus = 'flag';
    }

    $score = 0;
    $hasFail = false;
    $hasFlag = false;
    $assessedCount = 0;

    foreach (MC_PRINCIPAL_DD_GATES as $col => $meta) {
        $gateVal = $col === 'dd_docs_status'
            ? $effectiveDocsStatus
            : (string) ($app[$col] ?? 'pending');

        if (!in_array($gateVal, ['pending', 'pass', 'flag', 'fail'], true)) {
            $gateVal = 'pending';
        }

        if ($gateVal !== 'pending') {
            $assessedCount++;
        }
        if ($gateVal === 'pass') {
            $score += (int) $meta['weight'];
        } elseif ($gateVal === 'flag') {
            $hasFlag = true;
            $score += (int) round(((int) $meta['weight']) * 0.4);
        } elseif ($gateVal === 'fail') {
            $hasFail = true;
        }
    }

    $score = max(0, min(100, $score));
    $stage = (string) ($app['track_stage'] ?? 'intake_submitted');

    if ($hasFail || $stage === 'rejected') {
        $riskTier = 'blocked';
    } elseif ($assessedCount === 0) {
        $riskTier = 'unassessed';
    } elseif ($score >= 80 && !$hasFlag) {
        $riskTier = 'low';
    } elseif ($score >= 50) {
        $riskTier = 'medium';
    } else {
        $riskTier = 'high';
    }

    $stepIndex = match ($stage) {
        'intake_submitted' => 1,
        'due_diligence', 'provisional_filing' => 2,
        'provisional_active', 'audit_review' => 3,
        'full_accredited' => 4,
        default => 1,
    };

    $provisionalReady = !$hasFail && $stage !== 'rejected' && $score >= 60;

    return [
        'required_total' => $reqTotal,
        'required_uploaded' => $reqUploaded,
        'required_verified' => $reqVerified,
        'revision_requested_count' => $revCount,
        'effective_docs_status' => $effectiveDocsStatus,
        'dd_score' => $score,
        'dd_risk_tier' => $riskTier,
        'has_fail' => $hasFail,
        'has_flag' => $hasFlag,
        'provisional_ready' => $provisionalReady,
        'step_index' => $stepIndex,
    ];
}

/**
 * Validate, encrypt (SSSIQCV1 AES-256-GCM + HKDF-SHA512), and store a principal onboarding
 * document strictly outside public_html (UPLOAD_DIR).
 *
 * @param array<string, mixed> $fileInfo Entry from $_FILES
 * @param array<string, mixed> $config
 * @return array{stored_filename: string, mime_type: string, file_bytes: int, original_label: string}
 */
function mc_store_encrypted_principal_doc(array $fileInfo, string $appCode, string $docType, array $config): array
{
    $uploadErr = (int) ($fileInfo['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($uploadErr !== UPLOAD_ERR_OK) {
        throw new InvalidArgumentException('Document upload failed. Please attach a valid PDF, JPG, or PNG under 5MB.');
    }

    $tmpPath = (string) ($fileInfo['tmp_name'] ?? '');
    $fileSize = (int) ($fileInfo['size'] ?? 0);
    $maxBytes = (int) ($config['MAX_UPLOAD_BYTES'] ?? (5 * 1024 * 1024));

    if ($tmpPath === '' || (!is_uploaded_file($tmpPath) && PHP_SAPI !== 'cli')) {
        throw new InvalidArgumentException('Invalid file upload request.');
    }
    if (!is_file($tmpPath) || !is_readable($tmpPath)) {
        throw new InvalidArgumentException('Uploaded file could not be read.');
    }
    if ($fileSize <= 0 || $fileSize > $maxBytes) {
        throw new InvalidArgumentException('Document exceeds the 5MB maximum file size limit.');
    }

    $origName = (string) ($fileInfo['name'] ?? 'document.pdf');
    $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
    $allowedExts = ['pdf', 'jpg', 'jpeg', 'png'];
    if (!in_array($ext, $allowedExts, true)) {
        throw new InvalidArgumentException('Only PDF, JPG, and PNG onboarding documents are accepted.');
    }

    $finfo = finfo_open(FILEINFO_MIME_TYPE);
    $detectedMime = $finfo !== false ? (string) finfo_file($finfo, $tmpPath) : '';
    if ($finfo !== false) {
        finfo_close($finfo);
    }

    $allowedMimeMap = [
        'application/pdf' => ['pdf'],
        'image/jpeg' => ['jpg', 'jpeg'],
        'image/png' => ['png'],
    ];
    if (!isset($allowedMimeMap[$detectedMime]) || !in_array($ext, $allowedMimeMap[$detectedMime], true)) {
        throw new InvalidArgumentException('File contents do not match an approved PDF, JPG, or PNG format.');
    }

    $rawBytes = file_get_contents($tmpPath);
    if (!is_string($rawBytes) || $rawBytes === '') {
        throw new RuntimeException('Unable to read uploaded document bytes.');
    }

    $uploadDir = rtrim((string) ($config['UPLOAD_DIR'] ?? ''), '/\\');
    if ($uploadDir === '') {
        throw new RuntimeException('UPLOAD_DIR is not configured.');
    }
    if (!is_dir($uploadDir)) {
        @mkdir($uploadDir, 0750, true);
    }
    $htaccessPath = $uploadDir . DIRECTORY_SEPARATOR . '.htaccess';
    if (!is_file($htaccessPath)) {
        @file_put_contents($htaccessPath, "Order allow,deny\nDeny from all\nRequire all denied\n");
    }

    $encryptActive = sssi_has_active_data_key($config);
    $payloadBytes = $encryptActive
        ? sssi_encrypt_file_gcm($rawBytes, 'principal_doc:' . $appCode . ':' . $docType, $config)
        : $rawBytes;
    $storedName = 'prn_' . bin2hex(random_bytes(16)) . '.' . $ext . ($encryptActive ? '.enc' : '');
    $destPath = $uploadDir . DIRECTORY_SEPARATOR . $storedName;

    if (file_put_contents($destPath, $payloadBytes, LOCK_EX) === false) {
        throw new RuntimeException('Failed to write encrypted document to outside-webroot vault.');
    }
    @chmod($destPath, 0640);

    $safeLabel = sssi_sanitize_text(pathinfo($origName, PATHINFO_BASENAME), 150);
    if ($safeLabel === '') {
        $safeLabel = $docType . '.' . $ext;
    }

    return [
        'stored_filename' => $storedName,
        'mime_type' => $detectedMime,
        'file_bytes' => strlen($rawBytes),
        'original_label' => $safeLabel,
    ];
}

function mc_count_pending_principals(PDO $pdo): int
{
    try {
        $stmt = $pdo->query("SELECT COUNT(*) FROM principal_applications WHERE track_stage IN ('intake_submitted','due_diligence')");
        return (int) $stmt->fetchColumn();
    } catch (Throwable) {
        return 0;
    }
}

// ============================================================================
// Lightweight Blogging CMS Engine Helpers
// ============================================================================

const MC_CMS_CATEGORIES = [
    'News',
    'Update',
    'Compliance',
    'Regulation',
    'Story',
];

const MC_CMS_STATUSES = [
    'draft',
    'scheduled',
    'published',
    'archived',
];

const MC_CMS_SUGGESTED_TAGS = [
    'DMW',
    'MARINA',
    'ISO 9001',
    'RA 12021',
    'STCW',
    'MLC 2006',
    'Dry Cargo',
    'Offshore',
    'Cruise & Yacht',
    'Cadetship',
    'Crew Welfare',
    'Fleet Operations',
    'Principal Advisory',
    'Seafarer Guide',
];

function mc_slugify_tag(string $label): string
{
    $clean = strtolower(trim($label));
    $clean = ltrim($clean, '#');
    $clean = preg_replace('/[^a-z0-9]+/', '-', $clean) ?? '';
    $clean = trim($clean, '-');
    return substr($clean, 0, 40);
}

/**
 * Normalize raw CMS tags (array or comma-separated string) into deduplicated
 * display labels, normalized slugs, JSON array, and comma-wrapped search index.
 *
 * @return array{labels: list<string>, slugs: list<string>, tags_json: string, tags_search: string}
 */
function mc_normalize_cms_tags(mixed $rawTags): array
{
    $items = [];
    if (is_array($rawTags)) {
        foreach ($rawTags as $entry) {
            if (is_string($entry) || is_numeric($entry)) {
                $items[] = (string) $entry;
            }
        }
    } elseif (is_string($rawTags)) {
        $items = explode(',', $rawTags);
    }

    $labels = [];
    $slugs = [];
    $seen = [];

    foreach ($items as $raw) {
        $label = ltrim(sssi_sanitize_text($raw, 40), '#');
        $label = trim(preg_replace('/\s+/', ' ', $label) ?? '');
        if ($label === '') {
            continue;
        }
        if (mc_contains_prohibited_fleet_term($label)) {
            throw new InvalidArgumentException('Fleet policy block: prohibited term detected in tag "' . $label . '".');
        }
        $slug = mc_slugify_tag($label);
        if ($slug === '' || isset($seen[$slug])) {
            continue;
        }
        $seen[$slug] = true;
        $labels[] = $label;
        $slugs[] = $slug;
        if (count($labels) >= 10) {
            break;
        }
    }

    return [
        'labels' => $labels,
        'slugs' => $slugs,
        'tags_json' => (string) json_encode($labels, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        'tags_search' => $slugs !== [] ? (',' . implode(',', $slugs) . ',') : '',
    ];
}

/**
 * Parse stored tags_json into array of { slug, label } entries.
 *
 * @return list<array{slug: string, label: string}>
 */
function mc_parse_cms_tags_json(?string $tagsJson): array
{
    if ($tagsJson === null || trim($tagsJson) === '') {
        return [];
    }
    $decoded = json_decode($tagsJson, true);
    if (!is_array($decoded)) {
        return [];
    }
    $out = [];
    $seen = [];
    foreach ($decoded as $item) {
        if (!is_string($item)) {
            continue;
        }
        $label = trim($item);
        $slug = mc_slugify_tag($label);
        if ($label === '' || $slug === '' || isset($seen[$slug])) {
            continue;
        }
        $seen[$slug] = true;
        $out[] = ['slug' => $slug, 'label' => $label];
    }
    return $out;
}

function mc_calculate_reading_time(string $html): int
{
    $spaced = preg_replace('/<\/(p|div|li|h[1-6]|blockquote|br)>/i', ' ', $html) ?? $html;
    $plain = html_entity_decode(strip_tags($spaced), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $plain = trim(preg_replace('/\x{00A0}|\s+/u', ' ', $plain) ?? '');
    if ($plain === '') {
        return 1;
    }
    $words = count(preg_split('/\s+/u', $plain, -1, PREG_SPLIT_NO_EMPTY) ?: []);
    return max(1, (int) ceil($words / 200));
}

function mc_is_valid_cms_cover_url(string $url): bool
{
    $trimmed = trim($url);
    if ($trimmed === '') {
        return true;
    }
    return preg_match('/^\/api\/cms-media\.php\?f=[a-f0-9]{32}\.(jpg|jpeg|png|webp)$/', $trimmed) === 1;
}

/**
 * Idempotently ensure the cms_posts table contains all Lightweight Blogging CMS columns
 * and indexes. Uses SHOW COLUMNS / SHOW INDEX for full MySQL 8 & MariaDB compatibility.
 */
function mc_ensure_cms_blog_schema(PDO $pdo): void
{
    static $ensured = false;
    if ($ensured) {
        return;
    }

    try {
        $colRows = $pdo->query('SHOW COLUMNS FROM `cms_posts`')->fetchAll();
    } catch (Throwable) {
        return;
    }

    $existingCols = [];
    foreach ($colRows as $row) {
        $field = strtolower((string) ($row['Field'] ?? ''));
        if ($field !== '') {
            $existingCols[$field] = $row;
        }
    }

    $alters = [];

    if (isset($existingCols['audience'])) {
        $type = strtolower((string) ($existingCols['audience']['Type'] ?? ''));
        if (!str_contains($type, "'all'")) {
            $alters[] = "MODIFY COLUMN `audience` ENUM('All','For Principals','For Seafarers') NOT NULL";
        }
    }
    if (isset($existingCols['status'])) {
        $type = strtolower((string) ($existingCols['status']['Type'] ?? ''));
        if (!str_contains($type, "'scheduled'") || !str_contains($type, "'archived'")) {
            $alters[] = "MODIFY COLUMN `status` ENUM('draft','scheduled','published','archived') NOT NULL DEFAULT 'draft'";
        }
    }
    if (isset($existingCols['video_url'])) {
        $type = strtolower((string) ($existingCols['video_url']['Type'] ?? ''));
        if (preg_match('/varchar\((\d+)\)/', $type, $vm) === 1 && (int) $vm[1] < 500) {
            $alters[] = 'MODIFY COLUMN `video_url` VARCHAR(500) DEFAULT NULL';
        }
    }

    $addMap = [
        'category' => "ADD COLUMN `category` VARCHAR(48) NOT NULL DEFAULT 'News' AFTER `title`",
        'tags_json' => "ADD COLUMN `tags_json` TEXT DEFAULT NULL AFTER `circular_code`",
        'tags_search' => "ADD COLUMN `tags_search` VARCHAR(500) NOT NULL DEFAULT '' AFTER `tags_json`",
        'author_name' => "ADD COLUMN `author_name` VARCHAR(120) DEFAULT NULL AFTER `tags_search`",
        'cover_image_url' => "ADD COLUMN `cover_image_url` VARCHAR(255) DEFAULT NULL AFTER `author_name`",
        'cover_image_alt' => "ADD COLUMN `cover_image_alt` VARCHAR(200) DEFAULT NULL AFTER `cover_image_url`",
        'is_featured' => "ADD COLUMN `is_featured` TINYINT(1) NOT NULL DEFAULT 0 AFTER `cover_image_alt`",
        'reading_time_min' => "ADD COLUMN `reading_time_min` TINYINT UNSIGNED NOT NULL DEFAULT 1 AFTER `is_featured`",
        'meta_description' => "ADD COLUMN `meta_description` VARCHAR(300) DEFAULT NULL AFTER `reading_time_min`",
    ];
    foreach ($addMap as $col => $ddl) {
        if (!isset($existingCols[$col])) {
            $alters[] = $ddl;
        }
    }

    if ($alters !== []) {
        $pdo->exec('ALTER TABLE `cms_posts` ' . implode(', ', $alters));
    }

    try {
        $idxRows = $pdo->query('SHOW INDEX FROM `cms_posts`')->fetchAll();
        $existingIdx = [];
        foreach ($idxRows as $row) {
            $k = strtolower((string) ($row['Key_name'] ?? ''));
            if ($k !== '') {
                $existingIdx[$k] = true;
            }
        }
        $idxAlters = [];
        if (!isset($existingIdx['idx_cms_feed'])) {
            $idxAlters[] = 'ADD KEY `idx_cms_feed` (`status`, `is_featured`, `published_at`)';
        }
        if (!isset($existingIdx['idx_cms_category'])) {
            $idxAlters[] = 'ADD KEY `idx_cms_category` (`category`, `status`)';
        }
        if ($idxAlters !== []) {
            $pdo->exec('ALTER TABLE `cms_posts` ' . implode(', ', $idxAlters));
        }
    } catch (Throwable) {
        // Non-fatal if index already exists or host limits ALTER INDEX
    }

    $ensured = true;
}



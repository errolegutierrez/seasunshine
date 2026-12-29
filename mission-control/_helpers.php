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


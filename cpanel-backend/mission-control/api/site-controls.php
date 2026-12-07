<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/_auth.php';
require_once dirname(__DIR__) . '/_helpers.php';

sssi_set_json_headers(false);
$config = sssi_load_config();
$pdo = sssi_db($config);

function mc_load_site_settings(PDO $pdo, array $config): array
{
    $rows = $pdo->query('SELECT setting_key, setting_value FROM site_settings')->fetchAll();
    $map = [];
    foreach ($rows as $r) {
        $map[(string) $r['setting_key']] = (string) $r['setting_value'];
    }
    $urgent = json_decode((string) ($map['urgent_ranks_json'] ?? '[]'), true);
    return [
        'desk_online' => (($map['desk_online'] ?? '1') === '1'),
        'active_wave' => (string) ($map['active_wave'] ?? 'Wave 1: Dry Cargo & Car Carriers'),
        'urgent_ranks' => is_array($urgent) ? $urgent : [],
        'whatsapp_b2b' => (string) ($map['whatsapp_b2b'] ?? ($config['B2B_WHATSAPP_NUMBER'] ?? '639608407698')),
        'wechat_b2b' => (string) ($map['wechat_b2b'] ?? ($config['WECHAT_OPS_ID'] ?? 'SSSI_Manila_Ops')),
        'whatsapp_seafarer' => (string) ($map['whatsapp_seafarer'] ?? ($config['B2C_WHATSAPP_NUMBER'] ?? '639063581761')),
        'youtube_vetting_id' => (string) ($map['youtube_vetting_id'] ?? ''),
        'youtube_hq_tour_id' => (string) ($map['youtube_hq_tour_id'] ?? ''),
        'youtube_dmw_fast_id' => (string) ($map['youtube_dmw_fast_id'] ?? ''),
        'capability_deck_filename' => (string) ($map['capability_deck_filename'] ?? ''),
        'capability_deck_version' => (string) ($map['capability_deck_version'] ?? ''),
    ];
}

function mc_upsert_site_setting(PDO $pdo, string $key, string $val, int $userId): void
{
    $chk = $pdo->prepare('SELECT 1 FROM site_settings WHERE setting_key = :k LIMIT 1');
    $chk->execute([':k' => $key]);
    $now = gmdate('Y-m-d H:i:s');
    if ($chk->fetchColumn() !== false) {
        $upd = $pdo->prepare('UPDATE site_settings SET setting_value = :v, updated_by = :u, updated_at = :t WHERE setting_key = :k');
        $upd->execute([':v' => $val, ':u' => $userId, ':t' => $now, ':k' => $key]);
    } else {
        $ins = $pdo->prepare('INSERT INTO site_settings (setting_key, setting_value, updated_by, updated_at) VALUES (:k, :v, :u, :t)');
        $ins->execute([':k' => $key, ':v' => $val, ':u' => $userId, ':t' => $now]);
    }
}

$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');

if ($method === 'GET') {
    require_permission('site.controls', true, $pdo);
    sssi_json_response(200, ['ok' => true, 'settings' => mc_load_site_settings($pdo, $config)]);
}

if ($method !== 'POST') {
    header('Allow: GET, POST');
    sssi_json_response(405, ['ok' => false, 'error' => 'Method not allowed.']);
}

$user = require_permission('site.controls', true, $pdo);
$contentType = strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? ''));
$isJson = str_contains($contentType, 'application/json');
$input = $isJson ? sssi_read_json_body() : $_POST;

mc_verify_csrf(isset($input['csrf_token']) ? (string) $input['csrf_token'] : null, true);

$action = trim((string) ($input['action'] ?? 'save_settings'));

if ($action === 'upload_deck') {
    if (!isset($_FILES['deck_pdf']) || !is_array($_FILES['deck_pdf']) || (int) ($_FILES['deck_pdf']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        sssi_json_response(422, ['ok' => false, 'error' => 'Please select a valid PDF Capability Deck.']);
    }
    $tmpPath = (string) ($_FILES['deck_pdf']['tmp_name'] ?? '');
    $fileSize = (int) ($_FILES['deck_pdf']['size'] ?? 0);
    $ext = strtolower((string) pathinfo((string) ($_FILES['deck_pdf']['name'] ?? ''), PATHINFO_EXTENSION));
    if ($tmpPath === '' || $ext !== 'pdf' || $fileSize <= 0 || $fileSize > (10 * 1024 * 1024)) {
        sssi_json_response(422, ['ok' => false, 'error' => 'Capability Deck must be a .pdf file under 10MB.']);
    }

    $finfo = finfo_open(FILEINFO_MIME_TYPE);
    $mime = $finfo !== false ? (string) finfo_file($finfo, $tmpPath) : '';
    if ($finfo !== false) {
        finfo_close($finfo);
    }
    if ($mime !== 'application/pdf') {
        sssi_json_response(422, ['ok' => false, 'error' => 'Uploaded file bytes must be a valid PDF document.']);
    }

    $uploadDir = (string) ($config['UPLOAD_DIR'] ?? '');
    if ($uploadDir === '' || !sssi_ensure_private_dir($uploadDir)) {
        sssi_json_response(500, ['ok' => false, 'error' => 'Private upload directory unavailable.']);
    }

    $version = sssi_sanitize_text($input['deck_version'] ?? gmdate('Y-m-d'), 40);
    $safeFilename = 'SSSI_Capability_Deck_' . gmdate('Ymd_His') . '_' . bin2hex(random_bytes(4)) . '.pdf';
    $dest = rtrim($uploadDir, '/\\') . '/' . $safeFilename;

    $moved = is_uploaded_file($tmpPath) ? move_uploaded_file($tmpPath, $dest) : copy($tmpPath, $dest);
    if (!$moved) {
        sssi_json_response(500, ['ok' => false, 'error' => 'Unable to store Capability Deck PDF.']);
    }
    @chmod($dest, 0640);

    mc_upsert_site_setting($pdo, 'capability_deck_filename', $safeFilename, (int) $user['id']);
    mc_upsert_site_setting($pdo, 'capability_deck_version', $version !== '' ? $version : gmdate('Y-m-d'), (int) $user['id']);
    mc_audit_log($pdo, 'SITE_DECK_UPLOAD', $safeFilename, 'Uploaded Capability Deck PDF (' . $version . ')', (int) $user['id'], (string) $user['name']);

    sssi_json_response(200, ['ok' => true, 'settings' => mc_load_site_settings($pdo, $config)]);
}

$deskOnline = !empty($input['desk_online']) && (string) $input['desk_online'] !== '0' && (string) $input['desk_online'] !== 'false' ? '1' : '0';
$activeWave = sssi_sanitize_text($input['active_wave'] ?? 'Wave 1: Dry Cargo & Car Carriers', 100);
$allowedWaves = [
    'Wave 1: Dry Cargo & Car Carriers',
    'Wave 2: Offshore Rigs',
    'Wave 3: Cruise & Yachts',
];
if (!in_array($activeWave, $allowedWaves, true)) {
    $activeWave = $allowedWaves[0];
}

$rawRanks = $input['urgent_ranks'] ?? [];
$urgentRanks = [];
if (is_array($rawRanks)) {
    foreach ($rawRanks as $rk) {
        $clean = sssi_sanitize_text($rk, 80);
        if ($clean === '') {
            continue;
        }
        if (mc_contains_prohibited_fleet_term($clean)) {
            sssi_json_response(422, ['ok' => false, 'error' => 'Fleet policy block: prohibited term in urgent rank.']);
        }
        $urgentRanks[] = $clean;
    }
}

$waB2b = preg_replace('/[^0-9+]/', '', (string) ($input['whatsapp_b2b'] ?? '639608407698')) ?: '639608407698';
$wechatB2b = sssi_sanitize_text($input['wechat_b2b'] ?? 'SSSI_Manila_Ops', 80);
$waB2c = preg_replace('/[^0-9+]/', '', (string) ($input['whatsapp_seafarer'] ?? '639063581761')) ?: '639063581761';

$ytValidate = static function (mixed $raw): string {
    $val = trim((string) $raw);
    if ($val === '') {
        return '';
    }
    if (preg_match('/^[A-Za-z0-9_-]{11}$/', $val) !== 1) {
        sssi_json_response(422, ['ok' => false, 'error' => 'YouTube Video ID must be 11 characters (or blank).']);
    }
    return $val;
};

$ytVetting = $ytValidate($input['youtube_vetting_id'] ?? '');
$ytHq = $ytValidate($input['youtube_hq_tour_id'] ?? '');
$ytDmw = $ytValidate($input['youtube_dmw_fast_id'] ?? '');

mc_upsert_site_setting($pdo, 'desk_online', $deskOnline, (int) $user['id']);
mc_upsert_site_setting($pdo, 'active_wave', $activeWave, (int) $user['id']);
mc_upsert_site_setting($pdo, 'urgent_ranks_json', (string) json_encode(array_values($urgentRanks), JSON_UNESCAPED_UNICODE), (int) $user['id']);
mc_upsert_site_setting($pdo, 'whatsapp_b2b', ltrim($waB2b, '+'), (int) $user['id']);
mc_upsert_site_setting($pdo, 'wechat_b2b', $wechatB2b !== '' ? $wechatB2b : 'SSSI_Manila_Ops', (int) $user['id']);
mc_upsert_site_setting($pdo, 'whatsapp_seafarer', ltrim($waB2c, '+'), (int) $user['id']);
mc_upsert_site_setting($pdo, 'youtube_vetting_id', $ytVetting, (int) $user['id']);
mc_upsert_site_setting($pdo, 'youtube_hq_tour_id', $ytHq, (int) $user['id']);
mc_upsert_site_setting($pdo, 'youtube_dmw_fast_id', $ytDmw, (int) $user['id']);

mc_audit_log(
    $pdo,
    'SITE_CONTROLS_SYNC',
    '/api/site-blocks.php',
    sprintf('Desk=%s | %s | UrgentRanks=%d', $deskOnline === '1' ? 'Online' : 'After-Hours', $activeWave, count($urgentRanks)),
    (int) $user['id'],
    (string) $user['name']
);

sssi_json_response(200, ['ok' => true, 'settings' => mc_load_site_settings($pdo, $config)]);

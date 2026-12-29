<?php
declare(strict_types=1);

require_once __DIR__ . '/_bootstrap.php';
require_once dirname(__DIR__) . '/mission-control/_helpers.php';

sssi_set_json_headers(true, 300);
sssi_require_method('GET');

$config = sssi_load_config();
$rows = [];
$source = 'uninitialized';
$dbConnected = false;

// Primary source: live MySQL Standby Pool (strictly approved, standby, >30d valid, zero PII)
try {
    $pdo = sssi_db($config);
    $stmt = $pdo->query(
        "SELECT anon_code, rank_title, department, vessel_class, availability_window,
                vetting_score, peme_status, passport_expiry, sirb_expiry, coc_cop_expiry,
                visa_us_expiry, visa_schengen_expiry, medical_expiry, opito_bosiet_expiry
         FROM seafarers
         WHERE approval_status = 'approved'
           AND vetting_stage = 'standby'
           AND anon_code IS NOT NULL
         ORDER BY vetting_score DESC, id DESC"
    );

    $candidateRows = [];
    foreach ($stmt->fetchAll() as $sf) {
        if (mc_seafarer_expiry_summary($sf)['status'] === 'red') {
            continue;
        }
        $scorePct = (int) round(min(100, max(0, ((float) ($sf['vetting_score'] ?? 0)) * 20)));
        $candidateRows[] = [
            'id' => (string) $sf['anon_code'],
            'rank' => (string) $sf['rank_title'],
            'dept' => mc_map_public_dept((string) $sf['department']),
            'senior' => mc_is_senior_officer((string) $sf['rank_title']),
            'vessel' => mc_map_db_vessel_to_public((string) $sf['vessel_class']),
            'exp' => (string) $sf['vessel_class'] . ' (' . strtoupper((string) ($sf['peme_status'] ?? 'pending')) . ' PEME)',
            'certs' => mc_build_public_certs_summary($sf),
            'score' => $scorePct,
            'avail' => mc_map_public_availability((string) $sf['availability_window']),
        ];
    }

    $dbConnected = true;
    $source = 'mysql_standby_pool';
    $filteredDbRows = sssi_filter_crew_matrix_rows($candidateRows);
    if ($filteredDbRows !== []) {
        $rows = $filteredDbRows;
    }
} catch (Throwable $e) {
    sssi_log_event($config, 'crew-matrix-db', 'Database standby query fallback to JSON', [
        'reason' => $e->getMessage(),
    ]);
}

// Safe fallback to synced flat JSON if DB is not initialized or empty
if ($rows === []) {
    $dataFile = (string) ($config['CREW_MATRIX_DATA_FILE'] ?? '');
    if ($dataFile !== '' && is_file($dataFile) && is_readable($dataFile)) {
        $raw = file_get_contents($dataFile);
        if (is_string($raw) && $raw !== '') {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                $candidateRows = isset($decoded['crew']) && is_array($decoded['crew'])
                    ? $decoded['crew']
                    : $decoded;
                $filteredJsonRows = sssi_filter_crew_matrix_rows($candidateRows);
                if ($filteredJsonRows !== []) {
                    $rows = $filteredJsonRows;
                    $source = 'crm_sync';
                }
            }
        }
    }
    if ($rows === [] && !$dbConnected) {
        $source = 'uninitialized';
    }
}

sssi_json_response(200, [
    'ok' => true,
    'source' => $source,
    'count' => count($rows),
    'crew' => $rows,
]);

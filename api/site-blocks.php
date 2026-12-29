<?php
declare(strict_types=1);

require_once __DIR__ . '/_bootstrap.php';

sssi_set_json_headers(true, 300);
sssi_require_method('GET');

$config = sssi_load_config();
$blocks = [
    'desk_online' => true,
    'active_wave' => 'Wave 1: Dry Cargo & Car Carriers',
    'urgent_ranks' => [],
    'whatsapp_b2b' => (string) ($config['B2B_WHATSAPP_NUMBER'] ?? '639608407698'),
    'wechat_b2b' => (string) ($config['WECHAT_OPS_ID'] ?? 'SSSI_Manila_Ops'),
    'whatsapp_seafarer' => (string) ($config['B2C_WHATSAPP_NUMBER'] ?? '639063581761'),
    'youtube_vetting_id' => '',
    'youtube_hq_tour_id' => '',
    'youtube_dmw_fast_id' => '',
];
$source = 'static_fallback';

try {
    $pdo = sssi_db($config);
    $rows = $pdo->query('SELECT setting_key, setting_value FROM site_settings')->fetchAll();
    if ($rows !== []) {
        $map = [];
        foreach ($rows as $r) {
            $map[(string) $r['setting_key']] = (string) $r['setting_value'];
        }
        $urgent = json_decode((string) ($map['urgent_ranks_json'] ?? '[]'), true);
        $blocks['desk_online'] = (($map['desk_online'] ?? '1') === '1');
        $blocks['active_wave'] = (string) ($map['active_wave'] ?? $blocks['active_wave']);
        $blocks['urgent_ranks'] = is_array($urgent) ? array_values(array_map('strval', $urgent)) : [];
        if (!empty($map['whatsapp_b2b'])) {
            $blocks['whatsapp_b2b'] = preg_replace('/\D+/', '', (string) $map['whatsapp_b2b']) ?: $blocks['whatsapp_b2b'];
        }
        if (!empty($map['wechat_b2b'])) {
            $blocks['wechat_b2b'] = (string) $map['wechat_b2b'];
        }
        if (!empty($map['whatsapp_seafarer'])) {
            $blocks['whatsapp_seafarer'] = preg_replace('/\D+/', '', (string) $map['whatsapp_seafarer']) ?: $blocks['whatsapp_seafarer'];
        }
        $blocks['youtube_vetting_id'] = (string) ($map['youtube_vetting_id'] ?? '');
        $blocks['youtube_hq_tour_id'] = (string) ($map['youtube_hq_tour_id'] ?? '');
        $blocks['youtube_dmw_fast_id'] = (string) ($map['youtube_dmw_fast_id'] ?? '');
        $source = 'mysql_site_controls';
    }
} catch (Throwable $e) {
    sssi_log_event($config, 'site-blocks-db', 'Database site_settings fallback', [
        'reason' => $e->getMessage(),
    ]);
}

sssi_json_response(200, [
    'ok' => true,
    'source' => $source,
    'blocks' => $blocks,
]);

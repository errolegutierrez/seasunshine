<?php
declare(strict_types=1);

require_once __DIR__ . '/_bootstrap.php';

sssi_set_json_headers(true, 300);
sssi_require_method('GET');

$config = sssi_load_config();
$posts = [];
$source = 'static_fallback';

try {
    $pdo = sssi_db($config);
    $stmt = $pdo->query(
        "SELECT id, slug, title, audience, circular_code, summary, body_html, video_url, published_at, updated_at
         FROM cms_posts
         WHERE status = 'published'
         ORDER BY COALESCE(published_at, updated_at) DESC, id DESC
         LIMIT 24"
    );
    $rows = $stmt->fetchAll();
    $source = 'mysql_cms';
    foreach ($rows as $r) {
        $posts[] = [
            'id' => (string) $r['slug'],
            'title' => (string) $r['title'],
            'audience' => match ((string) $r['audience']) {
                'All' => 'All',
                'For Principals' => 'Principals',
                default => 'Seafarers',
            },
            'category' => (string) $r['circular_code'],
            'summary' => (string) $r['summary'],
            'bodyHtml' => (string) $r['body_html'],
            'sourceUrl' => (string) ($r['video_url'] ?? ''),
            'videoUrl' => (string) ($r['video_url'] ?? ''),
            'badgeDate' => substr((string) ($r['published_at'] ?: $r['updated_at']), 0, 10),
        ];
    }
} catch (Throwable $e) {
    sssi_log_event($config, 'insights-db', 'Database insights query fallback', [
        'reason' => $e->getMessage(),
    ]);
}

sssi_json_response(200, [
    'ok' => true,
    'source' => $source,
    'count' => count($posts),
    'posts' => $posts,
]);

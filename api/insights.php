<?php
declare(strict_types=1);

/**
 * Sea Sunshine Shipping, Inc. — Public Lightweight Blogging CMS API
 * Supports:
 *  - Mode A: Single article lookup via ?slug=<slug> (returns post + up to 3 related articles)
 *  - Mode B: Paginated 3x3 feed (default per_page=9) with audience, category, tag, and search filters
 *  - Defensive MySQL 8 / MariaDB schema detection so legacy cms_posts tables never throw 500s
 */

require_once __DIR__ . '/_bootstrap.php';

sssi_set_json_headers(true, 180);
sssi_require_method('GET');

const SSSI_PUBLIC_CMS_CATEGORIES = ['News', 'Update', 'Compliance', 'Regulation', 'Story'];

function sssi_cms_slugify_tag(string $label): string
{
    $clean = strtolower(trim($label));
    $clean = ltrim($clean, '#');
    $clean = preg_replace('/[^a-z0-9]+/', '-', $clean) ?? '';
    return substr(trim($clean, '-'), 0, 40);
}

/**
 * @return list<array{slug: string, label: string}>
 */
function sssi_cms_parse_tags(?string $tagsJson): array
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
        $slug = sssi_cms_slugify_tag($label);
        if ($label === '' || $slug === '' || isset($seen[$slug])) {
            continue;
        }
        $seen[$slug] = true;
        $out[] = ['slug' => $slug, 'label' => $label];
    }
    return $out;
}

function sssi_cms_reading_time(string $html): int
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

function sssi_cms_build_excerpt(string $summary, string $bodyHtml, int $maxChars = 190): string
{
    $sum = trim($summary);
    if ($sum !== '') {
        return $sum;
    }
    $spaced = preg_replace('/<\/(p|div|li|h[1-6]|blockquote|br)>/i', ' ', $bodyHtml) ?? $bodyHtml;
    $plain = html_entity_decode(strip_tags($spaced), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $plain = trim(preg_replace('/\x{00A0}|\s+/u', ' ', $plain) ?? '');
    if (mb_strlen($plain, 'UTF-8') <= $maxChars) {
        return $plain;
    }
    return rtrim(mb_substr($plain, 0, $maxChars, 'UTF-8')) . '...';
}

/**
 * @param array<string, mixed> $r
 * @return array<string, mixed>
 */
function sssi_format_public_post(array $r, bool $includeBody = true): array
{
    $slug = (string) ($r['slug'] ?? '');
    $rawAudience = (string) ($r['audience'] ?? 'All');
    $audience = match ($rawAudience) {
        'All' => 'All',
        'For Principals' => 'Principals',
        default => 'Seafarers',
    };
    $cat = (string) ($r['category'] ?? 'News');
    if (!in_array($cat, SSSI_PUBLIC_CMS_CATEGORIES, true)) {
        $cat = 'News';
    }
    $bodyHtml = (string) ($r['body_html'] ?? '');
    $summary = (string) ($r['summary'] ?? '');
    $tags = sssi_cms_parse_tags(isset($r['tags_json']) ? (string) $r['tags_json'] : null);
    $coverUrl = trim((string) ($r['cover_image_url'] ?? ''));
    if (preg_match('/^\/api\/cms-media\.php\?f=[a-f0-9]{32}\.(jpg|jpeg|png|webp)$/', $coverUrl) !== 1) {
        $coverUrl = '';
    }
    $pubAt = (string) ($r['published_at'] ?: ($r['updated_at'] ?? ''));
    $readingTime = (int) ($r['reading_time_min'] ?? 0);
    if ($readingTime <= 0) {
        $readingTime = sssi_cms_reading_time($bodyHtml);
    }

    $post = [
        'id' => $slug,
        'slug' => $slug,
        'title' => (string) ($r['title'] ?? ''),
        'audience' => $audience,
        'category' => $cat,
        'circularCode' => (string) ($r['circular_code'] ?? ''),
        'refCode' => (string) ($r['circular_code'] ?? ''),
        'summary' => $summary,
        'excerpt' => sssi_cms_build_excerpt($summary, $bodyHtml),
        'tags' => $tags,
        'authorName' => trim((string) ($r['author_name'] ?? '')) ?: 'Manila Editorial Desk',
        'coverImageUrl' => $coverUrl,
        'coverImageAlt' => (string) ($r['cover_image_alt'] ?? ''),
        'isFeatured' => (bool) ((int) ($r['is_featured'] ?? 0)),
        'readingTimeMin' => $readingTime,
        'metaDescription' => (string) ($r['meta_description'] ?? ''),
        'resourceUrl' => (string) ($r['video_url'] ?? ''),
        'sourceUrl' => (string) ($r['video_url'] ?? ''),
        'videoUrl' => (string) ($r['video_url'] ?? ''),
        'publishedAt' => $pubAt,
        'updatedAt' => (string) ($r['updated_at'] ?? ''),
        'badgeDate' => substr($pubAt, 0, 10),
    ];

    if ($includeBody) {
        $post['bodyHtml'] = $bodyHtml;
    }

    return $post;
}

$config = sssi_load_config();
$source = 'static_fallback';

try {
    $pdo = sssi_db($config);

    // Inspect available columns defensively (supports pre-migration and upgraded schemas)
    $colRows = $pdo->query('SHOW COLUMNS FROM `cms_posts`')->fetchAll();
    $cols = [];
    $statusType = '';
    foreach ($colRows as $cr) {
        $name = strtolower((string) ($cr['Field'] ?? ''));
        $cols[$name] = true;
        if ($name === 'status') {
            $statusType = strtolower((string) ($cr['Type'] ?? ''));
        }
    }
    $hasUpgraded = isset($cols['category'], $cols['tags_json'], $cols['tags_search'], $cols['is_featured']);
    $hasScheduled = str_contains($statusType, "'scheduled'");

    $selectCols = [
        'id', 'slug', 'title', 'audience', 'circular_code', 'summary', 'body_html', 'video_url', 'published_at', 'updated_at',
        isset($cols['category']) ? 'category' : "'News' AS category",
        isset($cols['tags_json']) ? 'tags_json' : 'NULL AS tags_json',
        isset($cols['tags_search']) ? 'tags_search' : "'' AS tags_search",
        isset($cols['author_name']) ? 'author_name' : 'NULL AS author_name',
        isset($cols['cover_image_url']) ? 'cover_image_url' : 'NULL AS cover_image_url',
        isset($cols['cover_image_alt']) ? 'cover_image_alt' : 'NULL AS cover_image_alt',
        isset($cols['is_featured']) ? 'is_featured' : '0 AS is_featured',
        isset($cols['reading_time_min']) ? 'reading_time_min' : '0 AS reading_time_min',
        isset($cols['meta_description']) ? 'meta_description' : 'NULL AS meta_description',
    ];
    $selectSql = implode(', ', $selectCols);
    $visWhere = $hasScheduled
        ? "(status = 'published' OR (status = 'scheduled' AND published_at IS NOT NULL AND published_at <= UTC_TIMESTAMP()))"
        : "status = 'published'";
    $orderSql = isset($cols['is_featured'])
        ? 'ORDER BY is_featured DESC, COALESCE(published_at, updated_at) DESC, id DESC'
        : 'ORDER BY COALESCE(published_at, updated_at) DESC, id DESC';

    $source = 'mysql_cms';

    // ------------------------------------------------------------------------
    // MODE A: Single Full-Page Article (?slug=<slug>)
    // ------------------------------------------------------------------------
    $slugParam = isset($_GET['slug']) ? trim((string) $_GET['slug']) : '';
    if ($slugParam !== '') {
        $cleanSlug = preg_replace('/[^a-z0-9-]+/', '', strtolower($slugParam)) ?? '';
        if ($cleanSlug === '' || strlen($cleanSlug) > 160) {
            sssi_json_response(404, ['ok' => false, 'error' => 'Article not found.']);
        }

        $stmt = $pdo->prepare("SELECT {$selectSql} FROM cms_posts WHERE slug = :slug AND {$visWhere} LIMIT 1");
        $stmt->execute([':slug' => $cleanSlug]);
        $row = $stmt->fetch();
        if (!is_array($row)) {
            sssi_json_response(404, ['ok' => false, 'error' => 'Article not found or no longer published.']);
        }

        $post = sssi_format_public_post($row, true);
        $postId = (int) $row['id'];
        $postTagSlugs = array_map(static fn (array $t): string => $t['slug'], $post['tags']);

        $relStmt = $pdo->prepare("SELECT {$selectSql} FROM cms_posts WHERE id != :id AND {$visWhere} {$orderSql} LIMIT 30");
        $relStmt->execute([':id' => $postId]);
        $candidates = $relStmt->fetchAll();

        $scored = [];
        foreach ($candidates as $cand) {
            $candTags = sssi_cms_parse_tags(isset($cand['tags_json']) ? (string) $cand['tags_json'] : null);
            $candTagSlugs = array_map(static fn (array $t): string => $t['slug'], $candTags);
            $shared = count(array_intersect($postTagSlugs, $candTagSlugs));
            $score = ($shared * 3);
            if (($cand['category'] ?? 'News') === $post['category']) {
                $score += 2;
            }
            $candAud = match ((string) $cand['audience']) {
                'All' => 'All',
                'For Principals' => 'Principals',
                default => 'Seafarers',
            };
            if ($candAud === $post['audience']) {
                $score += 1;
            }
            $scored[] = ['score' => $score, 'row' => $cand];
        }
        usort($scored, static fn (array $a, array $b): int => $b['score'] <=> $a['score']);
        $related = array_map(
            static fn (array $entry): array => sssi_format_public_post($entry['row'], false),
            array_slice($scored, 0, 3)
        );

        sssi_json_response(200, [
            'ok' => true,
            'source' => $source,
            'post' => $post,
            'related' => $related,
        ]);
    }

    // ------------------------------------------------------------------------
    // MODE B: Paginated 3x3 Preview Feed
    // ------------------------------------------------------------------------
    $page = max(1, (int) ($_GET['page'] ?? 1));
    $perPage = max(1, min(24, (int) ($_GET['per_page'] ?? 9)));
    $audienceFilter = trim((string) ($_GET['audience'] ?? 'All'));
    $categoryFilter = trim((string) ($_GET['category'] ?? 'All'));
    $tagFilter = sssi_cms_slugify_tag((string) ($_GET['tag'] ?? ''));
    $queryFilter = mb_substr(trim((string) ($_GET['q'] ?? '')), 0, 100, 'UTF-8');

    // Global metadata counts across all visible posts for accurate filter tabs & tag cloud
    $metaRows = $pdo->query(
        'SELECT audience, ' .
        (isset($cols['category']) ? 'category' : "'News' AS category") . ', ' .
        (isset($cols['tags_json']) ? 'tags_json' : 'NULL AS tags_json') .
        " FROM cms_posts WHERE {$visWhere}"
    )->fetchAll();

    $counts = [
        'all' => count($metaRows),
        'principals' => 0,
        'seafarers' => 0,
        'categories' => array_fill_keys(SSSI_PUBLIC_CMS_CATEGORIES, 0),
    ];
    $tagCounts = [];

    foreach ($metaRows as $mr) {
        $aud = (string) ($mr['audience'] ?? 'All');
        if ($aud === 'All' || $aud === 'For Principals') {
            $counts['principals']++;
        }
        if ($aud === 'All' || $aud === 'For Seafarers') {
            $counts['seafarers']++;
        }
        $cat = (string) ($mr['category'] ?? 'News');
        if (!isset($counts['categories'][$cat])) {
            $cat = 'News';
        }
        $counts['categories'][$cat]++;

        foreach (sssi_cms_parse_tags(isset($mr['tags_json']) ? (string) $mr['tags_json'] : null) as $t) {
            $s = $t['slug'];
            if (!isset($tagCounts[$s])) {
                $tagCounts[$s] = ['slug' => $s, 'label' => $t['label'], 'count' => 0];
            }
            $tagCounts[$s]['count']++;
        }
    }

    $topTags = array_values($tagCounts);
    usort($topTags, static function (array $a, array $b): int {
        if ($a['count'] !== $b['count']) {
            return $b['count'] <=> $a['count'];
        }
        return strcasecmp($a['label'], $b['label']);
    });

    // Build filtered WHERE clause using prepared statements only
    $whereParts = [$visWhere];
    $params = [];

    if ($audienceFilter === 'Principals') {
        $whereParts[] = "audience IN ('All', 'For Principals')";
    } elseif ($audienceFilter === 'Seafarers') {
        $whereParts[] = "audience IN ('All', 'For Seafarers')";
    }

    if ($hasUpgraded && $categoryFilter !== '' && $categoryFilter !== 'All' && in_array($categoryFilter, SSSI_PUBLIC_CMS_CATEGORIES, true)) {
        $whereParts[] = 'category = :category';
        $params[':category'] = $categoryFilter;
    }

    if ($hasUpgraded && $tagFilter !== '') {
        $whereParts[] = 'tags_search LIKE :tagPattern';
        $params[':tagPattern'] = '%,' . $tagFilter . ',%';
    }

    if ($queryFilter !== '') {
        $like = '%' . $queryFilter . '%';
        $qSlug = sssi_cms_slugify_tag($queryFilter);
        if ($hasUpgraded && $qSlug !== '') {
            $whereParts[] = '(title LIKE :q1 OR summary LIKE :q2 OR circular_code LIKE :q3 OR tags_search LIKE :q4 OR body_html LIKE :q5)';
            $params[':q1'] = $like;
            $params[':q2'] = $like;
            $params[':q3'] = $like;
            $params[':q4'] = '%' . $qSlug . '%';
            $params[':q5'] = $like;
        } else {
            $whereParts[] = '(title LIKE :q1 OR summary LIKE :q2 OR circular_code LIKE :q3 OR body_html LIKE :q4)';
            $params[':q1'] = $like;
            $params[':q2'] = $like;
            $params[':q3'] = $like;
            $params[':q4'] = $like;
        }
    }

    $whereSql = implode(' AND ', $whereParts);

    $countStmt = $pdo->prepare("SELECT COUNT(*) FROM cms_posts WHERE {$whereSql}");
    $countStmt->execute($params);
    $total = (int) $countStmt->fetchColumn();
    $totalPages = max(1, (int) ceil($total / $perPage));
    if ($page > $totalPages) {
        $page = $totalPages;
    }
    $offset = ($page - 1) * $perPage;

    $stmt = $pdo->prepare("SELECT {$selectSql} FROM cms_posts WHERE {$whereSql} {$orderSql} LIMIT :lim OFFSET :off");
    foreach ($params as $k => $v) {
        $stmt->bindValue($k, $v, PDO::PARAM_STR);
    }
    $stmt->bindValue(':lim', $perPage, PDO::PARAM_INT);
    $stmt->bindValue(':off', $offset, PDO::PARAM_INT);
    $stmt->execute();
    $rows = $stmt->fetchAll();

    $posts = array_map(static fn (array $r): array => sssi_format_public_post($r, true), $rows);

    sssi_json_response(200, [
        'ok' => true,
        'source' => $source,
        'page' => $page,
        'perPage' => $perPage,
        'total' => $total,
        'totalPages' => $totalPages,
        'hasMore' => $page < $totalPages,
        'count' => count($posts),
        'counts' => $counts,
        'tags' => array_slice($topTags, 0, 20),
        'posts' => $posts,
    ]);
} catch (Throwable $e) {
    sssi_log_event($config, 'insights-db', 'Database insights query fallback', [
        'reason' => $e->getMessage(),
    ]);

    sssi_json_response(200, [
        'ok' => true,
        'source' => $source,
        'page' => 1,
        'perPage' => 9,
        'total' => 0,
        'totalPages' => 1,
        'hasMore' => false,
        'count' => 0,
        'counts' => [
            'all' => 0,
            'principals' => 0,
            'seafarers' => 0,
            'categories' => array_fill_keys(SSSI_PUBLIC_CMS_CATEGORIES, 0),
        ],
        'tags' => [],
        'posts' => [],
    ]);
}

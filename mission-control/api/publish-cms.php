<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/_auth.php';
require_once dirname(__DIR__) . '/_helpers.php';

sssi_set_json_headers(false);
$config = sssi_load_config();
$pdo = sssi_db($config);
mc_ensure_cms_blog_schema($pdo);

/**
 * Server-side DOMDocument allowlist HTML sanitizer for the Lightweight Blogging CMS.
 * Permits ONLY p, h2, h3, h4, strong, b, em, i, u, blockquote, code, ul, ol, li, a, br, hr.
 */
function mc_sanitize_cms_html(string $dirtyHtml): string
{
    $trimmed = trim($dirtyHtml);
    if ($trimmed === '') {
        return '<p></p>';
    }

    $allowedTags = ['p', 'h2', 'h3', 'h4', 'strong', 'b', 'em', 'i', 'u', 'blockquote', 'code', 'ul', 'ol', 'li', 'a', 'br', 'hr'];
    $dropCompletely = ['script', 'style', 'iframe', 'object', 'embed', 'svg', 'math'];

    $dom = new DOMDocument('1.0', 'UTF-8');
    $prevErrors = libxml_use_internal_errors(true);
    $wrapped = '<!DOCTYPE html><html><head><meta charset="UTF-8"></head><body><div id="mc-cms-root">' . $trimmed . '</div></body></html>';
    $dom->loadHTML($wrapped, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
    libxml_clear_errors();
    libxml_use_internal_errors($prevErrors);

    $root = $dom->getElementById('mc-cms-root');
    if (!$root instanceof DOMElement) {
        return '<p>' . htmlspecialchars(strip_tags($trimmed), ENT_QUOTES, 'UTF-8') . '</p>';
    }

    $sanitizeNode = static function (DOMNode $node) use (&$sanitizeNode, $allowedTags, $dropCompletely): void {
        $children = [];
        foreach ($node->childNodes as $child) {
            $children[] = $child;
        }

        foreach ($children as $child) {
            if ($child instanceof DOMComment) {
                $node->removeChild($child);
                continue;
            }
            if (!$child instanceof DOMElement) {
                continue;
            }

            $tag = strtolower($child->tagName);
            if (in_array($tag, $dropCompletely, true)) {
                $node->removeChild($child);
                continue;
            }

            $sanitizeNode($child);

            if (!in_array($tag, $allowedTags, true)) {
                while ($child->firstChild !== null) {
                    $node->insertBefore($child->firstChild, $child);
                }
                $node->removeChild($child);
                continue;
            }

            $attrsToRemove = [];
            foreach ($child->attributes as $attr) {
                $attrsToRemove[] = $attr->nodeName;
            }
            $safeHref = null;
            if ($tag === 'a') {
                $rawHref = trim($child->getAttribute('href'));
                if (preg_match('/^(https?:\/\/|mailto:|\/)/i', $rawHref) === 1) {
                    $safeHref = $rawHref;
                }
            }
            foreach ($attrsToRemove as $attrName) {
                $child->removeAttribute($attrName);
            }
            if ($tag === 'a' && $safeHref !== null) {
                $child->setAttribute('href', $safeHref);
                if (str_starts_with(strtolower($safeHref), 'http')) {
                    $child->setAttribute('target', '_blank');
                    $child->setAttribute('rel', 'noopener noreferrer');
                }
            }
        }
    };

    $sanitizeNode($root);

    $clean = '';
    foreach ($root->childNodes as $child) {
        $clean .= $dom->saveHTML($child);
    }
    // Clean empty spacer paragraphs left over from pasted rich text
    $clean = preg_replace('/<p>(?:\s|&nbsp;|\x{00A0}|<br\s*\/?>)*<\/p>/iu', '', $clean) ?? $clean;
    $clean = trim($clean);
    return $clean !== '' ? $clean : '<p></p>';
}

function mc_normalize_source_article_url(string $url): string
{
    $trimmed = trim($url);
    if ($trimmed === '') {
        return '';
    }
    if (preg_match('/^(?:javascript|data|vbscript):/i', $trimmed) === 1) {
        return $trimmed; // Let validator reject explicitly
    }
    if (preg_match('/^https?:\/\//i', $trimmed) !== 1 && preg_match('/^(?:www\.)?[a-z0-9-]+(?:\.[a-z0-9-]+)+(?:[\/?#].*)?$/i', $trimmed) === 1) {
        return 'https://' . $trimmed;
    }
    return $trimmed;
}

function mc_is_valid_source_article_url(string $url): bool
{
    $trimmed = trim($url);
    if ($trimmed === '') {
        return true;
    }
    if (filter_var($trimmed, FILTER_VALIDATE_URL) === false) {
        return false;
    }
    $parsed = parse_url($trimmed);
    if (!is_array($parsed) || !isset($parsed['scheme'], $parsed['host'])) {
        return false;
    }
    $scheme = strtolower((string) $parsed['scheme']);
    return ($scheme === 'http' || $scheme === 'https') && trim((string) $parsed['host']) !== '';
}

function mc_slugify_post(string $title): string
{
    $slug = strtolower(trim($title));
    $slug = preg_replace('/[^a-z0-9]+/', '-', $slug) ?? '';
    $slug = trim($slug, '-');
    return $slug !== '' ? substr($slug, 0, 120) : ('article-' . bin2hex(random_bytes(3)));
}

function mc_make_unique_slug(PDO $pdo, string $baseSlug, int $excludeId = 0): string
{
    $base = mc_slugify_post($baseSlug);
    $slug = $base;
    $checkStmt = $excludeId > 0
        ? $pdo->prepare('SELECT 1 FROM cms_posts WHERE slug = :slug AND id != :id LIMIT 1')
        : $pdo->prepare('SELECT 1 FROM cms_posts WHERE slug = :slug LIMIT 1');

    $suffix = 1;
    while (true) {
        $params = [':slug' => $slug];
        if ($excludeId > 0) {
            $params[':id'] = $excludeId;
        }
        $checkStmt->execute($params);
        if ($checkStmt->fetchColumn() === false) {
            return $slug;
        }
        $slug = substr($base, 0, 110) . '-' . (++$suffix);
    }
}

function mc_generate_cms_reference_code(PDO $pdo, string $audience, ?string $createdAt = null): string
{
    $prefix = match ($audience) {
        'For Principals' => 'PRIN',
        'For Seafarers' => 'SEAF',
        default => 'NEWS',
    };

    try {
        $tz = new DateTimeZone('Asia/Manila');
        if ($createdAt !== null && trim($createdAt) !== '') {
            $dt = new DateTimeImmutable($createdAt, new DateTimeZone('UTC'));
            $stamp = $dt->setTimezone($tz)->format('Ymd');
        } else {
            $stamp = (new DateTimeImmutable('now', $tz))->format('Ymd');
        }
    } catch (Throwable) {
        $stamp = gmdate('Ymd');
    }

    $checkStmt = $pdo->prepare('SELECT 1 FROM cms_posts WHERE circular_code = :code LIMIT 1');
    for ($i = 0; $i < 12; $i++) {
        $suffix = str_pad((string) random_int(0, 999), 3, '0', STR_PAD_LEFT);
        $candidate = sprintf('%s-%s-%s', $prefix, $stamp, $suffix);
        $checkStmt->execute([':code' => $candidate]);
        if ($checkStmt->fetchColumn() === false) {
            return $candidate;
        }
    }

    return sprintf('%s-%s-%03d', $prefix, $stamp, random_int(0, 999));
}

function mc_parse_manila_publish_datetime(?string $raw): ?string
{
    if ($raw === null) {
        return null;
    }
    $val = trim($raw);
    if ($val === '') {
        return null;
    }
    $val = str_replace('T', ' ', $val);
    try {
        $tzManila = new DateTimeZone('Asia/Manila');
        $tzUtc = new DateTimeZone('UTC');
        if (preg_match('/(Z|[+-]\d{2}:\d{2})$/i', $val) === 1) {
            $dt = new DateTimeImmutable($val);
        } else {
            $dt = new DateTimeImmutable($val, $tzManila);
        }
        return $dt->setTimezone($tzUtc)->format('Y-m-d H:i:s');
    } catch (Throwable) {
        return null;
    }
}

/**
 * Enrich raw DB row with parsed tags array & Manila datetime display string.
 *
 * @param array<string, mixed> $row
 * @return array<string, mixed>
 */
function mc_decorate_cms_post_row(array $row): array
{
    $parsedTags = mc_parse_cms_tags_json(isset($row['tags_json']) ? (string) $row['tags_json'] : null);
    $row['tags'] = array_map(static fn (array $t): string => $t['label'], $parsedTags);
    $row['category'] = (string) ($row['category'] ?? 'News');
    if (!in_array($row['category'], MC_CMS_CATEGORIES, true)) {
        $row['category'] = 'News';
    }
    $row['is_featured'] = (int) ($row['is_featured'] ?? 0);
    $row['reading_time_min'] = max(1, (int) ($row['reading_time_min'] ?? mc_calculate_reading_time((string) ($row['body_html'] ?? ''))));
    $row['author_name'] = (string) ($row['author_name'] ?? '');
    $row['cover_image_url'] = (string) ($row['cover_image_url'] ?? '');
    $row['cover_image_alt'] = (string) ($row['cover_image_alt'] ?? '');
    $row['meta_description'] = (string) ($row['meta_description'] ?? '');

    $pubLocal = '';
    if (!empty($row['published_at'])) {
        try {
            $dt = new DateTimeImmutable((string) $row['published_at'], new DateTimeZone('UTC'));
            $pubLocal = $dt->setTimezone(new DateTimeZone('Asia/Manila'))->format('Y-m-d\TH:i');
        } catch (Throwable) {
            $pubLocal = '';
        }
    }
    $row['published_at_manila'] = $pubLocal;
    return $row;
}

/**
 * Aggregate existing tags and usage counts across all posts.
 *
 * @param list<array<string, mixed>> $posts
 * @return list<array{slug: string, label: string, count: int}>
 */
function mc_aggregate_cms_tags(array $posts): array
{
    $map = [];
    foreach ($posts as $p) {
        $parsed = mc_parse_cms_tags_json(isset($p['tags_json']) ? (string) $p['tags_json'] : null);
        foreach ($parsed as $t) {
            $slug = $t['slug'];
            if (!isset($map[$slug])) {
                $map[$slug] = ['slug' => $slug, 'label' => $t['label'], 'count' => 0];
            }
            $map[$slug]['count']++;
        }
    }
    $list = array_values($map);
    usort($list, static function (array $a, array $b): int {
        if ($a['count'] !== $b['count']) {
            return $b['count'] <=> $a['count'];
        }
        return strcasecmp($a['label'], $b['label']);
    });
    return $list;
}

$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');

if ($method === 'GET') {
    require_permission('cms.publish', true, $pdo);
    $rawPosts = $pdo->query('SELECT * FROM cms_posts ORDER BY is_featured DESC, COALESCE(published_at, updated_at) DESC, id DESC')->fetchAll();
    $posts = array_map('mc_decorate_cms_post_row', $rawPosts);
    sssi_json_response(200, [
        'ok' => true,
        'posts' => $posts,
        'tags' => mc_aggregate_cms_tags($rawPosts),
    ]);
}

if ($method !== 'POST') {
    header('Allow: GET, POST');
    sssi_json_response(405, ['ok' => false, 'error' => 'Method not allowed.']);
}

$user = require_permission('cms.publish', true, $pdo);
$contentType = strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? ''));
$isJson = str_contains($contentType, 'application/json');
$input = $isJson ? sssi_read_json_body(262144) : $_POST;

mc_verify_csrf(isset($input['csrf_token']) ? (string) $input['csrf_token'] : null, true);

$action = trim((string) ($input['action'] ?? 'save'));
$postId = (int) ($input['id'] ?? 0);

// ----------------------------------------------------------------------------
// Cover Image Upload (outside webroot, finfo MIME + getimagesize verified)
// ----------------------------------------------------------------------------
if ($action === 'upload_cover') {
    if (!isset($_FILES['cover_image']) || !is_array($_FILES['cover_image']) || (int) ($_FILES['cover_image']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        sssi_json_response(422, ['ok' => false, 'error' => 'Please choose a valid JPG, PNG, or WebP cover image under 2 MB.']);
    }

    $tmpPath = (string) ($_FILES['cover_image']['tmp_name'] ?? '');
    $fileSize = (int) ($_FILES['cover_image']['size'] ?? 0);
    $origName = (string) ($_FILES['cover_image']['name'] ?? 'cover.jpg');
    $ext = strtolower((string) pathinfo($origName, PATHINFO_EXTENSION));
    $maxBytes = 2 * 1024 * 1024;

    if ($tmpPath === '' || (!is_uploaded_file($tmpPath) && PHP_SAPI !== 'cli')) {
        sssi_json_response(422, ['ok' => false, 'error' => 'Invalid file upload request.']);
    }
    if ($fileSize <= 0 || $fileSize > $maxBytes) {
        sssi_json_response(422, ['ok' => false, 'error' => 'Cover image must be 2 MB or smaller.']);
    }

    $allowedExtMap = [
        'image/jpeg' => ['jpg', 'jpeg'],
        'image/png' => ['png'],
        'image/webp' => ['webp'],
    ];

    $finfo = finfo_open(FILEINFO_MIME_TYPE);
    $mime = $finfo !== false ? (string) finfo_file($finfo, $tmpPath) : '';
    if ($finfo !== false) {
        finfo_close($finfo);
    }
    if (!isset($allowedExtMap[$mime]) || !in_array($ext, $allowedExtMap[$mime], true)) {
        sssi_json_response(422, ['ok' => false, 'error' => 'Cover image bytes must be a valid JPG, PNG, or WebP file.']);
    }

    $imgInfo = @getimagesize($tmpPath);
    if (!is_array($imgInfo) || ($imgInfo[0] ?? 0) <= 0 || ($imgInfo[1] ?? 0) <= 0 || $imgInfo[0] > 4000 || $imgInfo[1] > 4000) {
        sssi_json_response(422, ['ok' => false, 'error' => 'Cover image dimensions must be valid and no larger than 4000 x 4000 px.']);
    }

    $uploadDir = rtrim((string) ($config['UPLOAD_DIR'] ?? ''), '/\\');
    $mediaDir = $uploadDir . DIRECTORY_SEPARATOR . 'cms_media';
    if ($uploadDir === '' || !sssi_ensure_private_dir($mediaDir)) {
        sssi_json_response(500, ['ok' => false, 'error' => 'Private CMS media vault is unavailable.']);
    }

    $normalizedExt = $mime === 'image/jpeg' ? 'jpg' : ($mime === 'image/png' ? 'png' : 'webp');
    $safeFilename = bin2hex(random_bytes(16)) . '.' . $normalizedExt;
    $dest = $mediaDir . DIRECTORY_SEPARATOR . $safeFilename;

    $moved = is_uploaded_file($tmpPath) ? move_uploaded_file($tmpPath, $dest) : copy($tmpPath, $dest);
    if (!$moved) {
        sssi_json_response(500, ['ok' => false, 'error' => 'Unable to store cover image.']);
    }
    @chmod($dest, 0640);

    $canonicalUrl = '/api/cms-media.php?f=' . $safeFilename;
    mc_audit_log(
        $pdo,
        'CMS_MEDIA_UPLOAD',
        $safeFilename,
        sprintf('Uploaded CMS cover image (%dx%d, %d bytes)', (int) $imgInfo[0], (int) $imgInfo[1], $fileSize),
        (int) $user['id'],
        (string) $user['name']
    );

    sssi_json_response(200, [
        'ok' => true,
        'filename' => $safeFilename,
        'cover_image_url' => $canonicalUrl,
        'preview_url' => 'api/cms-media.php?f=' . $safeFilename,
        'width' => (int) $imgInfo[0],
        'height' => (int) $imgInfo[1],
    ]);
}

// ----------------------------------------------------------------------------
// Delete Article
// ----------------------------------------------------------------------------
if ($action === 'delete') {
    if ($postId <= 0) {
        sssi_json_response(422, ['ok' => false, 'error' => 'Valid article id is required.']);
    }
    $stmt = $pdo->prepare('SELECT title, circular_code FROM cms_posts WHERE id = :id LIMIT 1');
    $stmt->execute([':id' => $postId]);
    $existing = $stmt->fetch();
    if (!is_array($existing)) {
        sssi_json_response(404, ['ok' => false, 'error' => 'CMS article not found.']);
    }
    $pdo->prepare('DELETE FROM cms_posts WHERE id = :id')->execute([':id' => $postId]);
    mc_audit_log($pdo, 'CMS_DELETE', sprintf('%s (%s)', $existing['circular_code'], $existing['title']), 'Deleted CMS article', (int) $user['id'], (string) $user['name']);
    sssi_json_response(200, ['ok' => true]);
}

// ----------------------------------------------------------------------------
// Duplicate Article as Draft
// ----------------------------------------------------------------------------
if ($action === 'duplicate') {
    if ($postId <= 0) {
        sssi_json_response(422, ['ok' => false, 'error' => 'Valid article id is required.']);
    }
    $stmt = $pdo->prepare('SELECT * FROM cms_posts WHERE id = :id LIMIT 1');
    $stmt->execute([':id' => $postId]);
    $orig = $stmt->fetch();
    if (!is_array($orig)) {
        sssi_json_response(404, ['ok' => false, 'error' => 'CMS article not found.']);
    }

    $copyTitle = mb_substr(trim((string) $orig['title']) . ' (Copy)', 0, 220, 'UTF-8');
    $copySlug = mc_make_unique_slug($pdo, (string) $orig['slug'] . '-copy');
    $copyCode = mc_generate_cms_reference_code($pdo, (string) $orig['audience'], null);
    $nowUtc = gmdate('Y-m-d H:i:s');

    $ins = $pdo->prepare(
        'INSERT INTO cms_posts (
            slug, title, category, audience, circular_code, tags_json, tags_search,
            author_name, cover_image_url, cover_image_alt, is_featured, reading_time_min,
            meta_description, summary, body_html, video_url, status, author_id, published_at, created_at
         ) VALUES (
            :slug, :title, :category, :audience, :circular_code, :tags_json, :tags_search,
            :author_name, :cover_image_url, :cover_image_alt, 0, :reading_time_min,
            :meta_description, :summary, :body_html, :video_url, :status, :author_id, NULL, :created_at
         )'
    );
    $ins->execute([
        ':slug' => $copySlug,
        ':title' => $copyTitle,
        ':category' => (string) ($orig['category'] ?? 'News'),
        ':audience' => (string) $orig['audience'],
        ':circular_code' => $copyCode,
        ':tags_json' => $orig['tags_json'] ?? null,
        ':tags_search' => (string) ($orig['tags_search'] ?? ''),
        ':author_name' => (string) ($orig['author_name'] ?? $user['name']),
        ':cover_image_url' => $orig['cover_image_url'] ?? null,
        ':cover_image_alt' => $orig['cover_image_alt'] ?? null,
        ':reading_time_min' => max(1, (int) ($orig['reading_time_min'] ?? 1)),
        ':meta_description' => $orig['meta_description'] ?? null,
        ':summary' => (string) $orig['summary'],
        ':body_html' => (string) $orig['body_html'],
        ':video_url' => $orig['video_url'] ?? null,
        ':status' => 'draft',
        ':author_id' => (int) $user['id'],
        ':created_at' => $nowUtc,
    ]);
    $newId = (int) $pdo->lastInsertId();
    mc_audit_log($pdo, 'CMS_DUPLICATE', sprintf('%s -> %s', $orig['circular_code'], $copyCode), 'Duplicated CMS article as draft', (int) $user['id'], (string) $user['name']);

    $savedStmt = $pdo->prepare('SELECT * FROM cms_posts WHERE id = :id LIMIT 1');
    $savedStmt->execute([':id' => $newId]);
    $saved = mc_decorate_cms_post_row((array) $savedStmt->fetch());
    sssi_json_response(200, ['ok' => true, 'post' => $saved]);
}

// ----------------------------------------------------------------------------
// Save / Publish / Schedule / Archive Article
// ----------------------------------------------------------------------------
$title = sssi_sanitize_text($input['title'] ?? '', 220);
$rawSlug = trim((string) ($input['slug'] ?? ''));
$category = sssi_sanitize_text($input['category'] ?? 'News', 48);
$audience = trim((string) ($input['audience'] ?? 'All'));
$circularCode = sssi_sanitize_text($input['circular_code'] ?? '', 80);
$summary = sssi_sanitize_text($input['summary'] ?? '', 500);
$metaDescription = sssi_sanitize_text($input['meta_description'] ?? '', 300);
$authorName = sssi_sanitize_text($input['author_name'] ?? '', 120);
if ($authorName === '') {
    $authorName = sssi_sanitize_text((string) ($user['name'] ?? 'Manila Editorial Desk'), 120) ?: 'Manila Editorial Desk';
}
$coverImageUrl = trim((string) ($input['cover_image_url'] ?? ''));
$coverImageAlt = sssi_sanitize_text($input['cover_image_alt'] ?? '', 200);
$isFeatured = !empty($input['is_featured']) && (string) $input['is_featured'] !== '0' && (string) $input['is_featured'] !== 'false' ? 1 : 0;
$rawSourceInput = sssi_sanitize_text($input['source_url'] ?? ($input['resource_url'] ?? ($input['video_url'] ?? '')), 500);
$sourceUrl = mc_normalize_source_article_url($rawSourceInput);
$rawBody = (string) ($input['body_html'] ?? '');
$status = trim((string) ($input['status'] ?? 'draft'));
$rawPublishedAt = isset($input['published_at']) ? (string) $input['published_at'] : null;

if (!in_array($category, MC_CMS_CATEGORIES, true)) {
    $category = 'News';
}
if (!in_array($audience, ['All', 'For Principals', 'For Seafarers'], true)) {
    sssi_json_response(422, ['ok' => false, 'error' => 'Audience must be All, For Principals, or For Seafarers.']);
}
if (!in_array($status, MC_CMS_STATUSES, true)) {
    $status = 'draft';
}
if (!mc_is_valid_cms_cover_url($coverImageUrl)) {
    sssi_json_response(422, ['ok' => false, 'error' => 'Cover image must be uploaded through the Mission Control uploader.']);
}

try {
    $tagData = mc_normalize_cms_tags($input['tags'] ?? []);
} catch (InvalidArgumentException $e) {
    sssi_json_response(422, ['ok' => false, 'error' => $e->getMessage()]);
}

$cleanHtml = mc_sanitize_cms_html($rawBody);
$readingTimeMin = mc_calculate_reading_time($cleanHtml);
$plainBody = html_entity_decode(strip_tags($cleanHtml), ENT_QUOTES | ENT_HTML5, 'UTF-8');
$plainBody = trim(preg_replace('/\x{00A0}|\s+/u', ' ', $plainBody) ?? '');

$missing = [];
if ($title === '') {
    $missing[] = 'Headline';
}
if ($circularCode === '') {
    $missing[] = 'Reference Code';
}
if ($plainBody === '') {
    $missing[] = 'Article Body';
}
if ($missing !== []) {
    sssi_json_response(422, [
        'ok' => false,
        'error' => implode(', ', $missing) . (count($missing) === 1 ? ' is required.' : ' are required.'),
    ]);
}

$sweepText = implode(' ', [
    $title,
    $rawSlug,
    $category,
    $circularCode,
    $summary,
    $metaDescription,
    $authorName,
    $coverImageAlt,
    $sourceUrl,
    $tagData['tags_search'],
    $rawBody,
]);
if (mc_contains_prohibited_fleet_term($sweepText)) {
    sssi_json_response(422, ['ok' => false, 'error' => 'Fleet policy block: prohibited term detected in article.']);
}
if (!mc_is_valid_source_article_url($sourceUrl)) {
    sssi_json_response(422, [
        'ok' => false,
        'error' => 'Source Article must be a valid http:// or https:// URL.',
    ]);
}

$nowUtc = gmdate('Y-m-d H:i:s');
$parsedPubAt = mc_parse_manila_publish_datetime($rawPublishedAt);

if ($status === 'scheduled' && $parsedPubAt === null) {
    sssi_json_response(422, [
        'ok' => false,
        'error' => 'Choose a valid Publish / Schedule date & time (Manila PHT) before scheduling.',
    ]);
}

if ($postId > 0) {
    $stmt = $pdo->prepare('SELECT id, slug, published_at, created_at FROM cms_posts WHERE id = :id LIMIT 1');
    $stmt->execute([':id' => $postId]);
    $existing = $stmt->fetch();
    if (!is_array($existing)) {
        sssi_json_response(404, ['ok' => false, 'error' => 'CMS article not found.']);
    }

    if ($circularCode === '') {
        $circularCode = mc_generate_cms_reference_code($pdo, $audience, (string) ($existing['created_at'] ?? ''));
    }

    $slugCandidate = $rawSlug !== '' ? $rawSlug : (string) $existing['slug'];
    $finalSlug = mc_make_unique_slug($pdo, $slugCandidate, $postId);

    $publishedAt = match ($status) {
        'published' => $parsedPubAt ?? ($existing['published_at'] ?: $nowUtc),
        'scheduled' => $parsedPubAt,
        default => $parsedPubAt ?? ($existing['published_at'] ?: null),
    };

    $upd = $pdo->prepare(
        'UPDATE cms_posts
         SET slug = :slug,
             title = :title,
             category = :category,
             audience = :audience,
             circular_code = :circular_code,
             tags_json = :tags_json,
             tags_search = :tags_search,
             author_name = :author_name,
             cover_image_url = :cover_image_url,
             cover_image_alt = :cover_image_alt,
             is_featured = :is_featured,
             reading_time_min = :reading_time_min,
             meta_description = :meta_description,
             summary = :summary,
             body_html = :body_html,
             video_url = :video_url,
             status = :status,
             author_id = :author_id,
             published_at = :published_at
         WHERE id = :id'
    );
    $upd->execute([
        ':slug' => $finalSlug,
        ':title' => $title,
        ':category' => $category,
        ':audience' => $audience,
        ':circular_code' => $circularCode,
        ':tags_json' => $tagData['tags_json'],
        ':tags_search' => $tagData['tags_search'],
        ':author_name' => $authorName,
        ':cover_image_url' => $coverImageUrl !== '' ? $coverImageUrl : null,
        ':cover_image_alt' => $coverImageAlt !== '' ? $coverImageAlt : null,
        ':is_featured' => $isFeatured,
        ':reading_time_min' => $readingTimeMin,
        ':meta_description' => $metaDescription !== '' ? $metaDescription : null,
        ':summary' => $summary,
        ':body_html' => $cleanHtml,
        ':video_url' => $sourceUrl !== '' ? $sourceUrl : null,
        ':status' => $status,
        ':author_id' => (int) $user['id'],
        ':published_at' => $publishedAt,
        ':id' => $postId,
    ]);
    $targetId = $postId;
} else {
    if ($circularCode === '') {
        $circularCode = mc_generate_cms_reference_code($pdo, $audience, null);
    }

    $slugCandidate = $rawSlug !== '' ? $rawSlug : $title;
    $finalSlug = mc_make_unique_slug($pdo, $slugCandidate, 0);
    $publishedAt = match ($status) {
        'published' => $parsedPubAt ?? $nowUtc,
        'scheduled' => $parsedPubAt,
        default => $parsedPubAt,
    };

    $ins = $pdo->prepare(
        'INSERT INTO cms_posts (
            slug, title, category, audience, circular_code, tags_json, tags_search,
            author_name, cover_image_url, cover_image_alt, is_featured, reading_time_min,
            meta_description, summary, body_html, video_url, status, author_id, published_at, created_at
         ) VALUES (
            :slug, :title, :category, :audience, :circular_code, :tags_json, :tags_search,
            :author_name, :cover_image_url, :cover_image_alt, :is_featured, :reading_time_min,
            :meta_description, :summary, :body_html, :video_url, :status, :author_id, :published_at, :created_at
         )'
    );
    $ins->execute([
        ':slug' => $finalSlug,
        ':title' => $title,
        ':category' => $category,
        ':audience' => $audience,
        ':circular_code' => $circularCode,
        ':tags_json' => $tagData['tags_json'],
        ':tags_search' => $tagData['tags_search'],
        ':author_name' => $authorName,
        ':cover_image_url' => $coverImageUrl !== '' ? $coverImageUrl : null,
        ':cover_image_alt' => $coverImageAlt !== '' ? $coverImageAlt : null,
        ':is_featured' => $isFeatured,
        ':reading_time_min' => $readingTimeMin,
        ':meta_description' => $metaDescription !== '' ? $metaDescription : null,
        ':summary' => $summary,
        ':body_html' => $cleanHtml,
        ':video_url' => $sourceUrl !== '' ? $sourceUrl : null,
        ':status' => $status,
        ':author_id' => (int) $user['id'],
        ':published_at' => $publishedAt,
        ':created_at' => $nowUtc,
    ]);
    $targetId = (int) $pdo->lastInsertId();
}

$auditAction = match ($status) {
    'published' => 'CMS_PUBLISH',
    'scheduled' => 'CMS_SCHEDULE',
    'archived' => 'CMS_ARCHIVE',
    default => 'CMS_DRAFT',
};
mc_audit_log(
    $pdo,
    $auditAction,
    sprintf('%s (%s)', $circularCode, $title),
    sprintf('Saved CMS %s article (%s) for %s | tags=%d', $category, $status, $audience, count($tagData['labels'])),
    (int) $user['id'],
    (string) $user['name']
);

$savedStmt = $pdo->prepare('SELECT * FROM cms_posts WHERE id = :id LIMIT 1');
$savedStmt->execute([':id' => $targetId]);
$saved = mc_decorate_cms_post_row((array) $savedStmt->fetch());

$allRows = $pdo->query('SELECT tags_json FROM cms_posts')->fetchAll();

sssi_json_response(200, [
    'ok' => true,
    'post' => $saved,
    'tags' => mc_aggregate_cms_tags($allRows),
]);

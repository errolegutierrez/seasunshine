<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/_auth.php';
require_once dirname(__DIR__) . '/_helpers.php';

sssi_set_json_headers(false);
$config = sssi_load_config();
$pdo = sssi_db($config);

/**
 * Server-side DOMDocument allowlist HTML sanitizer for Light CMS briefs.
 * Permits ONLY p, h2, h3, strong, b, em, i, ul, ol, li, a, br.
 */
function mc_sanitize_cms_html(string $dirtyHtml): string
{
    $trimmed = trim($dirtyHtml);
    if ($trimmed === '') {
        return '<p></p>';
    }

    $allowedTags = ['p', 'h2', 'h3', 'strong', 'b', 'em', 'i', 'ul', 'ol', 'li', 'a', 'br'];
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

    $sanitizeNode = static function (DOMNode $node) use (&$sanitizeNode, $dom, $allowedTags, $dropCompletely): void {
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
                // Unwrap disallowed formatting tags while keeping safe inner text/elements
                while ($child->firstChild !== null) {
                    $node->insertBefore($child->firstChild, $child);
                }
                $node->removeChild($child);
                continue;
            }

            // Strip all attributes except safe href on <a>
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
    return trim($clean) !== '' ? trim($clean) : '<p></p>';
}

function mc_is_official_sssi_video_url(string $url): bool
{
    $trimmed = trim($url);
    if ($trimmed === '') {
        return true;
    }
    $parsed = parse_url($trimmed);
    if (!is_array($parsed) || !isset($parsed['scheme'], $parsed['host'])) {
        return false;
    }
    if (strtolower((string) $parsed['scheme']) !== 'https') {
        return false;
    }
    $host = strtolower((string) $parsed['host']);
    $path = strtolower((string) ($parsed['path'] ?? ''));

    if (in_array($host, ['www.youtube.com', 'youtube.com'], true)) {
        return str_starts_with($path, '/@seasunshineshipping');
    }
    if (in_array($host, ['www.tiktok.com', 'tiktok.com'], true)) {
        return str_starts_with($path, '/@seasunshineshipping');
    }
    return false;
}

function mc_slugify_post(string $title): string
{
    $slug = strtolower(trim($title));
    $slug = preg_replace('/[^a-z0-9]+/', '-', $slug) ?? '';
    $slug = trim($slug, '-');
    return $slug !== '' ? substr($slug, 0, 120) : ('brief-' . bin2hex(random_bytes(3)));
}

$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');

if ($method === 'GET') {
    require_permission('cms.publish', true, $pdo);
    $posts = $pdo->query('SELECT * FROM cms_posts ORDER BY updated_at DESC, id DESC')->fetchAll();
    sssi_json_response(200, ['ok' => true, 'posts' => $posts]);
}

if ($method !== 'POST') {
    header('Allow: GET, POST');
    sssi_json_response(405, ['ok' => false, 'error' => 'Method not allowed.']);
}

$user = require_permission('cms.publish', true, $pdo);
$input = sssi_read_json_body();
mc_verify_csrf(isset($input['csrf_token']) ? (string) $input['csrf_token'] : null, true);

$action = trim((string) ($input['action'] ?? 'save'));
$postId = (int) ($input['id'] ?? 0);

if ($action === 'delete') {
    if ($postId <= 0) {
        sssi_json_response(422, ['ok' => false, 'error' => 'Valid post id is required.']);
    }
    $stmt = $pdo->prepare('SELECT title, circular_code FROM cms_posts WHERE id = :id LIMIT 1');
    $stmt->execute([':id' => $postId]);
    $existing = $stmt->fetch();
    if (!is_array($existing)) {
        sssi_json_response(404, ['ok' => false, 'error' => 'CMS post not found.']);
    }
    $pdo->prepare('DELETE FROM cms_posts WHERE id = :id')->execute([':id' => $postId]);
    mc_audit_log($pdo, 'CMS_DELETE', sprintf('%s (%s)', $existing['circular_code'], $existing['title']), 'Deleted CMS post', (int) $user['id'], (string) $user['name']);
    sssi_json_response(200, ['ok' => true]);
}

$title = sssi_sanitize_text($input['title'] ?? '', 220);
$audience = trim((string) ($input['audience'] ?? 'For Seafarers'));
$circularCode = sssi_sanitize_text($input['circular_code'] ?? '', 80);
$summary = sssi_sanitize_text($input['summary'] ?? '', 500);
$videoUrl = sssi_sanitize_text($input['video_url'] ?? '', 255);
$rawBody = (string) ($input['body_html'] ?? '');
$status = trim((string) ($input['status'] ?? 'draft'));

if (!in_array($audience, ['For Principals', 'For Seafarers'], true)) {
    sssi_json_response(422, ['ok' => false, 'error' => 'Audience must be For Principals or For Seafarers.']);
}
if (!in_array($status, ['draft', 'published'], true)) {
    $status = 'draft';
}
if ($title === '' || $circularCode === '' || $summary === '') {
    sssi_json_response(422, ['ok' => false, 'error' => 'Title, Circular Code, and Summary are required.']);
}
if (mc_contains_prohibited_fleet_term($title . ' ' . $circularCode . ' ' . $summary . ' ' . $rawBody)) {
    sssi_json_response(422, ['ok' => false, 'error' => 'Fleet policy block: prohibited term detected in CMS brief.']);
}
if (!mc_is_official_sssi_video_url($videoUrl)) {
    sssi_json_response(422, [
        'ok' => false,
        'error' => '2026 DMW In-House Media Rule: Video URL must be under https://youtube.com/@seasunshineshipping or https://tiktok.com/@seasunshineshipping.',
    ]);
}

$cleanHtml = mc_sanitize_cms_html($rawBody);
$nowUtc = gmdate('Y-m-d H:i:s');

if ($postId > 0) {
    $stmt = $pdo->prepare('SELECT id, slug, published_at FROM cms_posts WHERE id = :id LIMIT 1');
    $stmt->execute([':id' => $postId]);
    $existing = $stmt->fetch();
    if (!is_array($existing)) {
        sssi_json_response(404, ['ok' => false, 'error' => 'CMS post not found.']);
    }

    $publishedAt = $status === 'published'
        ? ($existing['published_at'] ?: $nowUtc)
        : $existing['published_at'];

    $upd = $pdo->prepare(
        'UPDATE cms_posts
         SET title = :title, audience = :audience, circular_code = :circular_code,
             summary = :summary, body_html = :body_html, video_url = :video_url,
             status = :status, author_id = :author_id, published_at = :published_at
         WHERE id = :id'
    );
    $upd->execute([
        ':title' => $title,
        ':audience' => $audience,
        ':circular_code' => $circularCode,
        ':summary' => $summary,
        ':body_html' => $cleanHtml,
        ':video_url' => $videoUrl !== '' ? $videoUrl : null,
        ':status' => $status,
        ':author_id' => (int) $user['id'],
        ':published_at' => $publishedAt,
        ':id' => $postId,
    ]);
    $targetId = $postId;
} else {
    $baseSlug = mc_slugify_post($title);
    $slug = $baseSlug;
    $checkSlug = $pdo->prepare('SELECT 1 FROM cms_posts WHERE slug = :slug LIMIT 1');
    $suffix = 1;
    while (true) {
        $checkSlug->execute([':slug' => $slug]);
        if ($checkSlug->fetchColumn() === false) {
            break;
        }
        $slug = substr($baseSlug, 0, 110) . '-' . (++$suffix);
    }

    $ins = $pdo->prepare(
        'INSERT INTO cms_posts (slug, title, audience, circular_code, summary, body_html, video_url, status, author_id, published_at, created_at)
         VALUES (:slug, :title, :audience, :circular_code, :summary, :body_html, :video_url, :status, :author_id, :published_at, :created_at)'
    );
    $ins->execute([
        ':slug' => $slug,
        ':title' => $title,
        ':audience' => $audience,
        ':circular_code' => $circularCode,
        ':summary' => $summary,
        ':body_html' => $cleanHtml,
        ':video_url' => $videoUrl !== '' ? $videoUrl : null,
        ':status' => $status,
        ':author_id' => (int) $user['id'],
        ':published_at' => $status === 'published' ? $nowUtc : null,
        ':created_at' => $nowUtc,
    ]);
    $targetId = (int) $pdo->lastInsertId();
}

mc_audit_log(
    $pdo,
    $status === 'published' ? 'CMS_PUBLISH' : 'CMS_DRAFT',
    sprintf('%s (%s)', $circularCode, $title),
    sprintf('Saved CMS brief (%s) for %s', $status, $audience),
    (int) $user['id'],
    (string) $user['name']
);

$savedStmt = $pdo->prepare('SELECT * FROM cms_posts WHERE id = :id LIMIT 1');
$savedStmt->execute([':id' => $targetId]);
$saved = $savedStmt->fetch();

sssi_json_response(200, ['ok' => true, 'post' => $saved]);

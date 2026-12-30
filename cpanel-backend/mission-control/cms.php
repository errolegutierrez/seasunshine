<?php
declare(strict_types=1);

require_once __DIR__ . '/_auth.php';
require_once __DIR__ . '/_helpers.php';
require_once __DIR__ . '/_layout.php';

$user = require_permission('cms.publish', false);
$pdo = sssi_db();
mc_ensure_cms_blog_schema($pdo);

$perms = is_array($user['permissions'] ?? null) ? $user['permissions'] : [];
$pendingOpsCount = in_array('intake.review_approve', $perms, true) ? mc_count_pending_intake($pdo) : 0;

$rawPosts = $pdo->query('SELECT * FROM cms_posts ORDER BY is_featured DESC, COALESCE(published_at, updated_at) DESC, id DESC')->fetchAll();
$posts = [];
$tagMap = [];
foreach ($rawPosts as $row) {
    $parsedTags = mc_parse_cms_tags_json(isset($row['tags_json']) ? (string) $row['tags_json'] : null);
    foreach ($parsedTags as $t) {
        if (!isset($tagMap[$t['slug']])) {
            $tagMap[$t['slug']] = ['slug' => $t['slug'], 'label' => $t['label'], 'count' => 0];
        }
        $tagMap[$t['slug']]['count']++;
    }
    $pubLocal = '';
    if (!empty($row['published_at'])) {
        try {
            $dt = new DateTimeImmutable((string) $row['published_at'], new DateTimeZone('UTC'));
            $pubLocal = $dt->setTimezone(new DateTimeZone('Asia/Manila'))->format('Y-m-d\TH:i');
        } catch (Throwable) {
            $pubLocal = '';
        }
    }
    $row['tags'] = array_map(static fn (array $t): string => $t['label'], $parsedTags);
    $row['category'] = (string) ($row['category'] ?? 'News');
    $row['is_featured'] = (int) ($row['is_featured'] ?? 0);
    $row['reading_time_min'] = max(1, (int) ($row['reading_time_min'] ?? mc_calculate_reading_time((string) ($row['body_html'] ?? ''))));
    $row['author_name'] = (string) ($row['author_name'] ?? '');
    $row['cover_image_url'] = (string) ($row['cover_image_url'] ?? '');
    $row['cover_image_alt'] = (string) ($row['cover_image_alt'] ?? '');
    $row['meta_description'] = (string) ($row['meta_description'] ?? '');
    $row['published_at_manila'] = $pubLocal;
    $posts[] = $row;
}

$existingTags = array_values($tagMap);
usort($existingTags, static fn (array $a, array $b): int => $b['count'] <=> $a['count'] ?: strcasecmp($a['label'], $b['label']));

$publicSiteUrl = mc_public_site_url();
$defaultAuthor = (string) ($user['name'] ?? 'Manila Editorial Desk');

mc_render_header($user, 'cms', 'News & Blog CMS', $pendingOpsCount);
?>
<link rel="stylesheet" href="assets/quill/quill.snow.css?v=<?= (int) @filemtime(__DIR__ . '/assets/quill/quill.snow.css') ?>" />
<script src="assets/quill/quill.min.js?v=<?= (int) @filemtime(__DIR__ . '/assets/quill/quill.min.js') ?>"></script>

<style>
  .cms-status-strip { display:grid; grid-template-columns:repeat(4, minmax(0, 1fr)); gap:6px; }
  .cms-stat-tile { background:var(--surface); border:1px solid var(--hairline); border-radius:8px; padding:7px 8px; text-align:center; cursor:pointer; transition:all .12s ease; }
  .cms-stat-tile:hover { border-color:var(--crimson-border); }
  .cms-stat-tile.is-active { background:var(--crimson-tint); border-color:var(--crimson); }
  .cms-stat-num { font-family:'Plus Jakarta Sans',sans-serif; font-weight:800; font-size:15px; line-height:1.1; }
  .cms-stat-lbl { font-family:'JetBrains Mono',monospace; font-size:9px; text-transform:uppercase; color:var(--muted); margin-top:2px; }
  .cms-chip { display:inline-flex; align-items:center; gap:5px; padding:3px 9px; border-radius:999px; font-family:'JetBrains Mono',monospace; font-size:10px; font-weight:600; background:var(--stone); border:1px solid var(--hairline); color:var(--ink); }
  .cms-chip button { border:none; background:none; padding:0; color:var(--crimson); font-weight:800; cursor:pointer; font-size:12px; line-height:1; }
  .cms-suggest-chip { display:inline-flex; align-items:center; gap:3px; padding:2px 8px; border-radius:999px; font-family:'JetBrains Mono',monospace; font-size:10px; font-weight:600; background:var(--surface); border:1px dashed var(--hairline); color:var(--muted); cursor:pointer; transition:all .12s ease; }
  .cms-suggest-chip:hover { border-color:var(--crimson); color:var(--crimson); background:var(--crimson-tint); }
  .cms-cover-box { display:flex; flex-wrap:wrap; align-items:center; gap:12px; padding:12px; border:1px solid var(--hairline); border-radius:10px; background:var(--canvas); }
  .cms-cover-thumb { width:136px; height:78px; border-radius:8px; border:1px solid var(--hairline); background:var(--surface); object-fit:cover; display:block; flex-shrink:0; }
  .cms-cover-placeholder { width:136px; height:78px; border-radius:8px; border:1px dashed var(--hairline); background:var(--surface); display:flex; align-items:center; justify-content:center; font-family:'JetBrains Mono',monospace; font-size:9px; color:var(--subtle); text-align:center; padding:6px; flex-shrink:0; }
  .cms-meta-row-3 { display:grid; grid-template-columns:repeat(3, minmax(0, 1fr)); gap:10px; }
  .cms-pv-tabs { display:inline-flex; background:var(--stone); padding:3px; border-radius:8px; border:1px solid var(--hairline); gap:2px; margin-bottom:14px; }
  .cms-pv-tab { border:none; background:transparent; padding:5px 12px; border-radius:6px; font-size:11px; font-weight:700; color:var(--muted); cursor:pointer; }
  .cms-pv-tab.is-active { background:var(--surface); color:var(--crimson); box-shadow:0 1px 2px rgba(0,0,0,0.06); }
  .cms-dirty-dot { display:none; width:8px; height:8px; border-radius:999px; background:var(--amber); }
  .cms-dirty-dot.is-dirty { display:inline-block; }
  .cms-prose-pv h2 { font-family:'Plus Jakarta Sans',sans-serif; font-size:1.3rem; font-weight:700; margin:1.1rem 0 0.45rem; }
  .cms-prose-pv h3 { font-family:'Plus Jakarta Sans',sans-serif; font-size:1.05rem; font-weight:700; margin:0.9rem 0 0.35rem; }
  .cms-prose-pv p { margin:0 0 0.7rem; line-height:1.7; font-size:14px; color:#334155; }
  .cms-prose-pv ul, .cms-prose-pv ol { margin:0 0 0.75rem; padding-left:1.4rem; font-size:14px; color:#334155; }
  .cms-prose-pv ul { list-style:disc; }
  .cms-prose-pv ol { list-style:decimal; }
  .cms-prose-pv blockquote { margin:0.85rem 0; padding:10px 14px; border-left:3px solid var(--crimson); background:var(--canvas); color:var(--muted); font-style:italic; border-radius:0 8px 8px 0; }
  .cms-prose-pv code { font-family:'JetBrains Mono',monospace; font-size:12px; background:var(--stone); border:1px solid var(--hairline); padding:1px 6px; border-radius:5px; }
  .cms-prose-pv hr { border:0; border-top:1px solid var(--hairline); margin:1.1rem 0; }
  .cms-prose-pv a { color:var(--crimson); text-decoration:underline; }
  .cms-filter-pill { padding:4px 9px; border-radius:6px; border:1px solid var(--hairline); background:var(--surface); font-size:10px; font-weight:700; color:var(--muted); cursor:pointer; }
  .cms-filter-pill.is-active { background:var(--crimson-tint); border-color:var(--crimson-border); color:var(--crimson); }
  .cms-list-scroll { max-height:calc(100vh - 340px); overflow-y:auto; display:flex; flex-direction:column; gap:8px; padding-right:2px; }
  @media (max-width: 900px) { .cms-meta-row-3 { grid-template-columns:1fr; } .cms-list-scroll { max-height:360px; } }
</style>

<div class="mc-grid-12">
  <!-- LEFT COLUMN: Article Library -->
  <div class="mc-col-4" style="display:flex;flex-direction:column;gap:10px;">
    <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;">
      <h2 style="margin:0;font-size:14px;">Article Library (<span id="cms-total"><?= count($posts) ?></span>)</h2>
      <button type="button" class="mc-btn mc-btn-primary mc-btn-sm" onclick="newCmsPost()">+ New Article</button>
    </div>

    <div class="cms-status-strip" id="cms-status-strip"></div>

    <div class="mc-card" style="padding:10px;display:flex;flex-direction:column;gap:8px;">
      <input id="cms-search" class="mc-input" placeholder="Search headline, #tag, ref code, slug..." oninput="renderCmsList()" />
      <div style="display:flex;gap:6px;align-items:center;">
        <select id="cms-filter-category" class="mc-select" onchange="renderCmsList()" aria-label="Filter by category">
          <option value="All">All Categories</option>
          <?php foreach (MC_CMS_CATEGORIES as $cat): ?>
            <option value="<?= htmlspecialchars($cat, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($cat, ENT_QUOTES, 'UTF-8') ?></option>
          <?php endforeach; ?>
        </select>
        <button type="button" class="mc-btn mc-btn-sm" onclick="clearCmsFilters()" title="Reset library filters">Reset</button>
      </div>
      <div id="cms-status-pills" style="display:flex;flex-wrap:wrap;gap:4px;"></div>
    </div>

    <div id="cms-list" class="cms-list-scroll"></div>
  </div>

  <!-- RIGHT COLUMN: Blogging Composer -->
  <div class="mc-col-8">
    <div class="mc-card">
      <div class="mc-card-head">
        <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
          <h3 id="cms-form-heading">Compose Article</h3>
          <span id="cms-status-badge" class="mc-badge">DRAFT</span>
          <span id="cms-dirty-dot" class="cms-dirty-dot" title="Unsaved changes"></span>
        </div>
        <div style="display:flex;gap:6px;flex-wrap:wrap;">
          <button type="button" id="cms-preview-btn" class="mc-btn mc-btn-sm" onclick="toggleCmsPreview()">Preview</button>
          <a id="cms-view-live-link" href="#" target="_blank" rel="noopener noreferrer" class="mc-btn mc-btn-emerald mc-btn-sm" style="display:none;">View Live &nearr;</a>
          <button type="button" id="cms-dup-btn" class="mc-btn mc-btn-sm" style="display:none;" onclick="duplicateCmsPost()">Duplicate</button>
          <button type="button" id="cms-delete-btn" class="mc-btn mc-btn-danger mc-btn-sm" style="display:none;" onclick="deleteCmsPost()">Delete</button>
        </div>
      </div>

      <div id="cms-editor-wrap" class="mc-card-pad" style="display:flex;flex-direction:column;gap:14px;">
        <div id="cms-err-box" style="display:none;padding:10px 12px;border-radius:8px;background:var(--crimson-tint);border:1px solid var(--crimson-border);color:var(--crimson);font-size:12px;font-weight:700;"></div>

        <!-- Headline -->
        <div>
          <label class="mc-label" for="cms-title">Headline *</label>
          <input id="cms-title" class="mc-input" placeholder="e.g., 2026 DMW 150-Day Provisional Accreditation Checklist for Principals" oninput="onCmsTitleInput()" style="font-size:14px;font-weight:600;" />
        </div>

        <!-- URL Slug -->
        <div>
          <label class="mc-label" for="cms-slug">Article URL Slug</label>
          <div style="display:flex;gap:6px;align-items:center;">
            <span class="font-mono-data" style="font-size:10px;color:var(--subtle);white-space:nowrap;">/insights/?article=</span>
            <input id="cms-slug" class="mc-input font-mono-data" placeholder="auto-generated-from-headline" oninput="onCmsSlugInput()" />
            <button type="button" class="mc-btn mc-btn-sm" onclick="copyCmsArticleUrl()" title="Copy public article link">Copy URL</button>
          </div>
        </div>

        <!-- Row 1: Category | Audience | Reference Code -->
        <div class="cms-meta-row-3">
          <div>
            <label class="mc-label" for="cms-category">Category *</label>
            <select id="cms-category" class="mc-select" onchange="markCmsDirty()">
              <?php foreach (MC_CMS_CATEGORIES as $cat): ?>
                <option value="<?= htmlspecialchars($cat, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($cat, ENT_QUOTES, 'UTF-8') ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div>
            <label class="mc-label" for="cms-audience">Target Audience *</label>
            <select id="cms-audience" class="mc-select" onchange="onCmsAudienceChange(); markCmsDirty();">
              <option value="All">All Audiences</option>
              <option value="For Seafarers">For Seafarers</option>
              <option value="For Principals">For Principals</option>
            </select>
          </div>
          <div>
            <label class="mc-label" for="cms-code">Reference Code *</label>
            <div style="display:flex;gap:6px;">
              <input id="cms-code" class="mc-input font-mono-data" placeholder="NEWS-20261230-482" oninput="markCmsDirty()" />
              <button type="button" class="mc-btn mc-btn-sm" onclick="regenerateCmsCode()" title="Generate new reference code" aria-label="Generate new reference code">&#8635;</button>
            </div>
          </div>
        </div>

        <!-- Row 2: Author Byline | Publish / Schedule Date | Featured -->
        <div class="cms-meta-row-3" style="align-items:end;">
          <div>
            <label class="mc-label" for="cms-author">Author Byline</label>
            <input id="cms-author" class="mc-input" placeholder="Manila Editorial Desk" oninput="markCmsDirty()" />
          </div>
          <div>
            <label class="mc-label" for="cms-publish-date">Publish / Schedule (Manila PHT)</label>
            <input id="cms-publish-date" type="datetime-local" class="mc-input font-mono-data" onchange="markCmsDirty()" />
          </div>
          <label style="display:flex;align-items:center;gap:8px;padding:9px 11px;border-radius:8px;border:1px solid var(--hairline);background:var(--canvas);cursor:pointer;font-size:12px;font-weight:600;height:36px;">
            <input id="cms-featured" type="checkbox" style="width:15px;height:15px;accent-color:var(--crimson);" onchange="markCmsDirty()" />
            <span>Pin as Featured</span>
          </label>
        </div>

        <!-- Keyword Tagging -->
        <div>
          <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:4px;">
            <label class="mc-label" for="cms-tag-input" style="margin:0;">Keyword Tags (for search &amp; filtering)</label>
            <span id="cms-tag-count" class="font-mono-data" style="font-size:10px;color:var(--subtle);">0 / 10 tags</span>
          </div>
          <div id="cms-tags-active" style="display:flex;flex-wrap:wrap;gap:6px;margin-bottom:8px;"></div>
          <div style="display:flex;gap:6px;">
            <input id="cms-tag-input" class="mc-input" placeholder="Type keyword (e.g., DMW, MARINA, RA 12021) and press Enter or comma" onkeydown="onCmsTagKeydown(event)" />
            <button type="button" class="mc-btn mc-btn-sm" onclick="addCmsTagFromInput()">+ Add</button>
          </div>
          <div id="cms-tag-suggestions" style="display:flex;flex-wrap:wrap;gap:5px;margin-top:8px;"></div>
        </div>

        <!-- Optional Cover Image -->
        <div>
          <label class="mc-label">Cover Image (optional &bull; JPG, PNG, WebP &le; 2 MB)</label>
          <div class="cms-cover-box">
            <div id="cms-cover-preview-slot">
              <div class="cms-cover-placeholder">No Cover<br />(Editorial Card)</div>
            </div>
            <div style="flex:1;min-width:200px;display:flex;flex-direction:column;gap:8px;">
              <div style="display:flex;flex-wrap:wrap;gap:6px;align-items:center;">
                <input id="cms-cover-file" type="file" accept="image/jpeg,image/png,image/webp,.jpg,.jpeg,.png,.webp" class="mc-input" style="max-width:260px;" onchange="uploadCmsCoverImage()" />
                <button type="button" id="cms-cover-remove" class="mc-btn mc-btn-danger mc-btn-sm" style="display:none;" onclick="removeCmsCoverImage()">Remove</button>
              </div>
              <input id="cms-cover-alt" class="mc-input" placeholder="Image alt text (for accessibility &amp; SEO)" oninput="markCmsDirty()" />
            </div>
          </div>
        </div>

        <!-- Short Summary / Card Excerpt -->
        <div>
          <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:4px;">
            <label class="mc-label" for="cms-summary" style="margin:0;">Card Excerpt / Short Summary</label>
            <span id="cms-summary-count" class="font-mono-data" style="font-size:10px;color:var(--subtle);">0 / 500</span>
          </div>
          <textarea id="cms-summary" class="mc-textarea" rows="2" maxlength="500" placeholder="Concise teaser shown on the 3x3 preview grid. Leave blank to auto-excerpt from the article body." oninput="updateCmsCounters(); markCmsDirty();"></textarea>
        </div>

        <!-- Resource / Source Article URL -->
        <div>
          <label class="mc-label" for="cms-source-url">Resource / Source Article URL (optional)</label>
          <input id="cms-source-url" type="url" maxlength="500" class="mc-input font-mono-data" placeholder="https://dmw.gov.ph/... or https://marina.gov.ph/..." oninput="checkCmsSourceUrl(); markCmsDirty();" />
          <div style="font-size:10px;color:var(--subtle);margin-top:4px;">
            Displayed as a clickable <strong>Resource</strong> link at the bottom of the full article and quick-read modal.
          </div>
          <div id="cms-source-warn" style="display:none;font-size:11px;color:var(--crimson);font-weight:700;margin-top:4px;">
            Enter a valid http:// or https:// Resource URL (e.g., https://dmw.gov.ph/news).
          </div>
        </div>

        <!-- Rich Text Body -->
        <div>
          <label class="mc-label">Full Article Body *</label>
          <div id="quill-host"></div>
        </div>

        <!-- Collapsible SEO Panel -->
        <details style="border:1px solid var(--hairline);border-radius:10px;background:var(--canvas);padding:10px 12px;">
          <summary style="cursor:pointer;font-size:12px;font-weight:700;color:var(--ink);">SEO Settings (Optional Meta Description)</summary>
          <div style="margin-top:10px;">
            <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:4px;">
              <label class="mc-label" for="cms-meta-desc" style="margin:0;">Meta Description (for full-page article view &amp; search engines)</label>
              <span id="cms-meta-count" class="font-mono-data" style="font-size:10px;color:var(--subtle);">0 / 300</span>
            </div>
            <textarea id="cms-meta-desc" class="mc-textarea" rows="2" maxlength="300" placeholder="Optional override for search snippet description (120–160 characters recommended)." oninput="updateCmsCounters(); markCmsDirty();"></textarea>
          </div>
        </details>
      </div>

      <!-- Dual Preview Mode -->
      <div id="cms-preview-wrap" class="mc-card-pad" style="display:none;"></div>

      <!-- Workflow Footer -->
      <div style="padding:12px 20px;border-top:1px solid var(--hairline);background:var(--canvas);display:flex;flex-wrap:wrap;justify-content:space-between;align-items:center;gap:8px;">
        <div>
          <button type="button" id="cms-archive-btn" class="mc-btn mc-btn-sm" style="display:none;" onclick="saveCms('archived')">Archive</button>
        </div>
        <div style="display:flex;flex-wrap:wrap;gap:8px;">
          <button type="button" class="mc-btn" onclick="saveCms('draft')">Save Draft</button>
          <button type="button" class="mc-btn" onclick="saveCms('scheduled')" title="Requires a Publish / Schedule date &amp; time above">Schedule</button>
          <button type="button" class="mc-btn mc-btn-primary" onclick="saveCms('published')">Publish Live</button>
        </div>
      </div>
    </div>
  </div>
</div>

<script>
const CMS_PROHIBITED = ['dGFua2Vy', 'cHVtcG1hbg==', 'b2lsL2NoZW0=', 'dmxjYw=='];
const CMS_CURATED_TAGS = <?= json_encode(MC_CMS_SUGGESTED_TAGS, JSON_UNESCAPED_UNICODE) ?>;
const CMS_PUBLIC_BASE = <?= json_encode($publicSiteUrl, JSON_UNESCAPED_SLASHES) ?>;
const CMS_DEFAULT_AUTHOR = <?= json_encode($defaultAuthor, JSON_UNESCAPED_UNICODE) ?>;

const CMS_STATE = {
  posts: <?= json_encode($posts, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?>,
  existingTags: <?= json_encode($existingTags, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?>,
  selectedId: <?= isset($posts[0]['id']) ? (int) $posts[0]['id'] : 0 ?>,
  filterStatus: 'All',
  preview: false,
  previewTab: 'full',
  slugTouched: false,
  dirty: false,
  tags: [],
  coverImageUrl: '',
};

const quill = new Quill('#quill-host', {
  theme: 'snow',
  placeholder: 'Write news, updates, compliance advisories, regulations, or relevant maritime stories...'
});
quill.on('text-change', () => {
  if (!CMS_STATE.loadingForm) markCmsDirty();
});

function cmsSlugify(str) {
  return String(str || '').toLowerCase().trim().replace(/^#+/, '').replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '').slice(0, 120);
}

function cmsHasProhibited(text) {
  const low = String(text || '').toLowerCase();
  return CMS_PROHIBITED.some((b) => low.includes(atob(b)));
}

function cmsPublicArticleUrl(slug) {
  const s = String(slug || '').trim();
  const path = s ? `/insights/?article=${encodeURIComponent(s)}` : '/insights/';
  return CMS_PUBLIC_BASE ? `${CMS_PUBLIC_BASE}${path}` : path;
}

function cmsAdminMediaUrl(canonicalUrl) {
  const m = String(canonicalUrl || '').match(/^\/api\/cms-media\.php\?f=([a-f0-9]{32}\.(?:jpg|jpeg|png|webp))$/);
  return m ? `api/cms-media.php?f=${m[1]}` : '';
}

function markCmsDirty(flag = true) {
  CMS_STATE.dirty = flag;
  const dot = document.getElementById('cms-dirty-dot');
  if (dot) dot.classList.toggle('is-dirty', flag);
}

function updateCmsCounters() {
  const sumLen = (document.getElementById('cms-summary').value || '').length;
  const metaLen = (document.getElementById('cms-meta-desc').value || '').length;
  document.getElementById('cms-summary-count').textContent = `${sumLen} / 500`;
  document.getElementById('cms-meta-count').textContent = `${metaLen} / 300`;
}

function cmsStatusBadgeClass(status) {
  if (status === 'published') return 'mc-badge mc-badge-green';
  if (status === 'scheduled') return 'mc-badge mc-badge-amber';
  if (status === 'archived') return 'mc-badge mc-badge-dark';
  return 'mc-badge';
}

function cmsCategoryBadgeStyle(cat) {
  switch (cat) {
    case 'Compliance': return 'background:#ECFDF5;color:#0F766E;border-color:#A7F3D0;';
    case 'Regulation': return 'background:#FDF2F2;color:#A80000;border-color:#F0D4D4;';
    case 'Story': return 'background:#FFFBEB;color:#B45309;border-color:#FDE68A;';
    case 'Update': return 'background:#F1F5F9;color:#0F1C26;border-color:#CBD5E1;';
    default: return 'background:#F2F0EC;color:#0F1C26;border-color:#E5E2DC;';
  }
}

function renderStatusSummary() {
  const counts = { published: 0, scheduled: 0, draft: 0, archived: 0 };
  CMS_STATE.posts.forEach((p) => {
    const s = p.status || 'draft';
    if (counts[s] !== undefined) counts[s]++;
  });
  const strip = document.getElementById('cms-status-strip');
  const tiles = [
    ['published', 'Live', counts.published, 'var(--emerald)'],
    ['scheduled', 'Sched', counts.scheduled, 'var(--amber)'],
    ['draft', 'Draft', counts.draft, 'var(--ink)'],
    ['archived', 'Arch', counts.archived, 'var(--subtle)'],
  ];
  strip.innerHTML = tiles.map(([key, lbl, num, color]) => `
    <div class="cms-stat-tile ${CMS_STATE.filterStatus === key ? 'is-active' : ''}" onclick="setCmsStatusFilter('${key}')">
      <div class="cms-stat-num" style="color:${color};">${num}</div>
      <div class="cms-stat-lbl">${lbl}</div>
    </div>
  `).join('');

  const pills = document.getElementById('cms-status-pills');
  pills.innerHTML = ['All', 'published', 'scheduled', 'draft', 'archived'].map((st) => `
    <button type="button" class="cms-filter-pill ${CMS_STATE.filterStatus === st ? 'is-active' : ''}" onclick="setCmsStatusFilter('${st}')">${st === 'All' ? 'All' : st.charAt(0).toUpperCase() + st.slice(1)}</button>
  `).join('');
}

function setCmsStatusFilter(st) {
  CMS_STATE.filterStatus = CMS_STATE.filterStatus === st && st !== 'All' ? 'All' : st;
  renderCmsList();
}

function clearCmsFilters() {
  CMS_STATE.filterStatus = 'All';
  document.getElementById('cms-search').value = '';
  document.getElementById('cms-filter-category').value = 'All';
  renderCmsList();
}

function renderCmsList() {
  renderStatusSummary();
  document.getElementById('cms-total').textContent = String(CMS_STATE.posts.length);

  const q = (document.getElementById('cms-search').value || '').trim().toLowerCase();
  const cat = document.getElementById('cms-filter-category').value || 'All';

  const filtered = CMS_STATE.posts.filter((p) => {
    if (CMS_STATE.filterStatus !== 'All' && (p.status || 'draft') !== CMS_STATE.filterStatus) return false;
    if (cat !== 'All' && (p.category || 'News') !== cat) return false;
    if (q) {
      const hay = [p.title, p.circular_code, p.slug, p.category, (p.tags || []).join(' ')].join(' ').toLowerCase();
      if (!hay.includes(q)) return false;
    }
    return true;
  });

  const list = document.getElementById('cms-list');
  if (filtered.length === 0) {
    list.innerHTML = '<div class="mc-card mc-card-pad" style="text-align:center;color:var(--muted);font-size:12px;">No matching articles. Try clearing filters or click + New Article.</div>';
    return;
  }

  list.innerHTML = filtered.map((p) => {
    const active = Number(p.id) === Number(CMS_STATE.selectedId);
    const st = String(p.status || 'draft');
    const tags = Array.isArray(p.tags) ? p.tags : [];
    const tagChips = tags.slice(0, 2).map((t) => `<span class="font-mono-data" style="font-size:9px;padding:1px 5px;border-radius:4px;background:var(--stone);color:var(--muted);">#${mcEscapeHtml(t)}</span>`).join('');
    const moreTags = tags.length > 2 ? `<span class="font-mono-data" style="font-size:9px;color:var(--subtle);">+${tags.length - 2}</span>` : '';
    const dateStr = (p.published_at || p.updated_at || '').slice(0, 10);
    return `
      <div class="mc-card mc-card-pad" style="padding:12px 13px;cursor:pointer;${active ? 'border-color:var(--crimson);box-shadow:0 0 0 1px var(--crimson);' : ''}" onclick="selectCmsPost(${p.id})">
        <div style="display:flex;justify-content:space-between;align-items:center;gap:6px;margin-bottom:5px;flex-wrap:wrap;">
          <div style="display:flex;align-items:center;gap:4px;">
            <span class="mc-badge" style="${cmsCategoryBadgeStyle(p.category || 'News')}">${mcEscapeHtml(p.category || 'News')}</span>
            ${Number(p.is_featured) === 1 ? '<span class="mc-badge mc-badge-red" title="Featured / Pinned">★</span>' : ''}
          </div>
          <span class="${cmsStatusBadgeClass(st)}">${st.toUpperCase()}</span>
        </div>
        <div style="font-weight:700;font-size:12px;line-height:1.35;">${mcEscapeHtml(p.title)}</div>
        <div style="display:flex;justify-content:space-between;align-items:center;margin-top:6px;font-size:10px;color:var(--muted);gap:6px;flex-wrap:wrap;">
          <span class="font-mono-data">${mcEscapeHtml(p.circular_code)} &bull; ${p.reading_time_min || 1} min</span>
          <span class="font-mono-data">${mcEscapeHtml(dateStr)}</span>
        </div>
        <div style="display:flex;justify-content:space-between;align-items:center;margin-top:6px;gap:4px;flex-wrap:wrap;">
          <div style="display:flex;gap:4px;align-items:center;flex-wrap:wrap;">${tagChips}${moreTags}</div>
          <span class="mc-badge" style="font-size:9px;padding:1px 6px;">${mcEscapeHtml(p.audience)}</span>
        </div>
      </div>
    `;
  }).join('');
}

function renderCmsTags() {
  const wrap = document.getElementById('cms-tags-active');
  document.getElementById('cms-tag-count').textContent = `${CMS_STATE.tags.length} / 10 tags`;
  wrap.innerHTML = CMS_STATE.tags.length
    ? CMS_STATE.tags.map((t, i) => `
        <span class="cms-chip">
          #${mcEscapeHtml(t)}
          <button type="button" onclick="removeCmsTag(${i})" aria-label="Remove tag ${mcEscapeHtml(t)}">&times;</button>
        </span>
      `).join('')
    : '<span style="font-size:11px;color:var(--subtle);">No tags yet. Add keywords below so readers can discover this article.</span>';

  const activeSlugs = new Set(CMS_STATE.tags.map(cmsSlugify));
  const pool = [];
  const seen = new Set();
  [...CMS_STATE.existingTags.map((t) => t.label), ...CMS_CURATED_TAGS].forEach((lbl) => {
    const slug = cmsSlugify(lbl);
    if (slug && !seen.has(slug) && !activeSlugs.has(slug)) {
      seen.add(slug);
      pool.push(lbl);
    }
  });
  document.getElementById('cms-tag-suggestions').innerHTML = pool.slice(0, 12).map((lbl) => `
    <button type="button" class="cms-suggest-chip" onclick="addCmsTag(${JSON.stringify(lbl).replace(/"/g, '&quot;')})">+ ${mcEscapeHtml(lbl)}</button>
  `).join('');
}

function addCmsTag(raw) {
  const clean = String(raw || '').trim().replace(/^#+/, '').replace(/\s+/g, ' ').slice(0, 40);
  if (!clean) return;
  if (cmsHasProhibited(clean)) {
    mcShowToast('Blocked: prohibited fleet term detected in tag.', 'error');
    return;
  }
  if (CMS_STATE.tags.length >= 10) {
    mcShowToast('Maximum of 10 keyword tags per article.', 'amber');
    return;
  }
  const slug = cmsSlugify(clean);
  if (!slug || CMS_STATE.tags.some((t) => cmsSlugify(t) === slug)) return;
  CMS_STATE.tags.push(clean);
  renderCmsTags();
  markCmsDirty();
}

function addCmsTagFromInput() {
  const inp = document.getElementById('cms-tag-input');
  const raw = inp.value || '';
  raw.split(',').forEach((part) => addCmsTag(part));
  inp.value = '';
}

function onCmsTagKeydown(e) {
  if (e.key === 'Enter' || e.key === ',') {
    e.preventDefault();
    addCmsTagFromInput();
  }
}

function removeCmsTag(index) {
  CMS_STATE.tags.splice(index, 1);
  renderCmsTags();
  markCmsDirty();
}

function renderCmsCoverSlot() {
  const slot = document.getElementById('cms-cover-preview-slot');
  const removeBtn = document.getElementById('cms-cover-remove');
  const previewSrc = cmsAdminMediaUrl(CMS_STATE.coverImageUrl);
  if (previewSrc) {
    slot.innerHTML = `<img src="${mcEscapeHtml(previewSrc)}" alt="Cover preview" class="cms-cover-thumb" />`;
    removeBtn.style.display = 'inline-flex';
  } else {
    slot.innerHTML = '<div class="cms-cover-placeholder">No Cover<br />(Editorial Card)</div>';
    removeBtn.style.display = 'none';
  }
}

async function uploadCmsCoverImage() {
  const fileInput = document.getElementById('cms-cover-file');
  const file = fileInput?.files?.[0];
  if (!file) return;
  if (file.size > 2 * 1024 * 1024) {
    mcShowToast('Cover image must be 2 MB or smaller.', 'error');
    fileInput.value = '';
    return;
  }
  const fd = new FormData();
  fd.append('csrf_token', window.MC_CSRF);
  fd.append('action', 'upload_cover');
  fd.append('cover_image', file);
  mcShowToast('Uploading cover image...', 'amber');
  const res = await fetch('api/publish-cms.php', { method: 'POST', body: fd, headers: { 'Accept': 'application/json' } });
  const data = await res.json().catch(() => null);
  fileInput.value = '';
  if (!res.ok || !data?.ok) {
    mcShowToast(data?.error || 'Cover upload failed.', 'error');
    return;
  }
  CMS_STATE.coverImageUrl = data.cover_image_url;
  renderCmsCoverSlot();
  markCmsDirty();
  mcShowToast('Cover image uploaded. Save or publish to apply.');
}

function removeCmsCoverImage() {
  CMS_STATE.coverImageUrl = '';
  renderCmsCoverSlot();
  markCmsDirty();
}

function cmsAudiencePrefix(aud) {
  if (aud === 'For Principals') return 'PRIN';
  if (aud === 'For Seafarers') return 'SEAF';
  return 'NEWS';
}

function cmsManilaDateStamp(isoStr = null) {
  let d = new Date();
  if (isoStr) {
    const parsed = new Date(String(isoStr).replace(' ', 'T') + (String(isoStr).includes('Z') || String(isoStr).includes('+') ? '' : 'Z'));
    if (!Number.isNaN(parsed.getTime())) d = parsed;
  }
  const parts = new Intl.DateTimeFormat('en-CA', {
    timeZone: 'Asia/Manila', year: 'numeric', month: '2-digit', day: '2-digit'
  }).formatToParts(d);
  const y = parts.find((p) => p.type === 'year')?.value || '2026';
  const m = parts.find((p) => p.type === 'month')?.value || '01';
  const day = parts.find((p) => p.type === 'day')?.value || '01';
  return `${y}${m}${day}`;
}

function generateCmsReferenceCode(audience, isoStr = null) {
  return `${cmsAudiencePrefix(audience)}-${cmsManilaDateStamp(isoStr)}-${String(Math.floor(Math.random() * 1000)).padStart(3, '0')}`;
}

function onCmsTitleInput() {
  if (!CMS_STATE.slugTouched && Number(CMS_STATE.selectedId) === 0) {
    document.getElementById('cms-slug').value = cmsSlugify(document.getElementById('cms-title').value);
  }
  markCmsDirty();
}

function onCmsSlugInput() {
  CMS_STATE.slugTouched = true;
  markCmsDirty();
}

function onCmsAudienceChange() {
  const aud = document.getElementById('cms-audience').value;
  const codeEl = document.getElementById('cms-code');
  const current = (codeEl.value || '').trim();
  const match = current.match(/^(NEWS|PRIN|SEAF)-(\d{8})-(\d{3})$/);
  if (match) {
    codeEl.value = `${cmsAudiencePrefix(aud)}-${match[2]}-${match[3]}`;
  } else if (current === '') {
    const post = CMS_STATE.posts.find((p) => Number(p.id) === Number(CMS_STATE.selectedId));
    codeEl.value = generateCmsReferenceCode(aud, post ? post.created_at : null);
  }
}

function regenerateCmsCode() {
  const aud = document.getElementById('cms-audience').value;
  const post = CMS_STATE.posts.find((p) => Number(p.id) === Number(CMS_STATE.selectedId));
  document.getElementById('cms-code').value = generateCmsReferenceCode(aud, post ? post.created_at : null);
  markCmsDirty();
}

function copyCmsArticleUrl() {
  const slug = cmsSlugify(document.getElementById('cms-slug').value || document.getElementById('cms-title').value);
  const url = cmsPublicArticleUrl(slug);
  if (navigator.clipboard?.writeText) {
    navigator.clipboard.writeText(url).then(() => mcShowToast('Article link copied!')).catch(() => mcShowToast(url, 'amber'));
  } else {
    mcShowToast(url, 'amber');
  }
}

function loadSelectedPostIntoForm() {
  CMS_STATE.loadingForm = true;
  const post = CMS_STATE.posts.find((p) => Number(p.id) === Number(CMS_STATE.selectedId));
  document.getElementById('cms-err-box').style.display = 'none';
  const liveLink = document.getElementById('cms-view-live-link');
  const dupBtn = document.getElementById('cms-dup-btn');
  const delBtn = document.getElementById('cms-delete-btn');
  const archBtn = document.getElementById('cms-archive-btn');

  if (!post) {
    CMS_STATE.slugTouched = false;
    CMS_STATE.tags = [];
    CMS_STATE.coverImageUrl = '';
    document.getElementById('cms-form-heading').textContent = 'Create New Article';
    document.getElementById('cms-status-badge').textContent = 'NEW DRAFT';
    document.getElementById('cms-status-badge').className = 'mc-badge';
    liveLink.style.display = 'none';
    dupBtn.style.display = 'none';
    delBtn.style.display = 'none';
    archBtn.style.display = 'none';
    document.getElementById('cms-title').value = '';
    document.getElementById('cms-slug').value = '';
    document.getElementById('cms-category').value = 'News';
    document.getElementById('cms-audience').value = 'All';
    document.getElementById('cms-code').value = generateCmsReferenceCode('All');
    document.getElementById('cms-author').value = CMS_DEFAULT_AUTHOR;
    document.getElementById('cms-publish-date').value = '';
    document.getElementById('cms-featured').checked = false;
    document.getElementById('cms-cover-alt').value = '';
    document.getElementById('cms-summary').value = '';
    document.getElementById('cms-meta-desc').value = '';
    document.getElementById('cms-source-url').value = '';
    document.getElementById('cms-source-warn').style.display = 'none';
    quill.clipboard.dangerouslyPasteHTML('<p></p>');
  } else {
    CMS_STATE.slugTouched = true;
    CMS_STATE.tags = Array.isArray(post.tags) ? [...post.tags] : [];
    CMS_STATE.coverImageUrl = post.cover_image_url || '';
    const st = String(post.status || 'draft');
    document.getElementById('cms-form-heading').textContent = 'Edit Article';
    document.getElementById('cms-status-badge').textContent = st.toUpperCase();
    document.getElementById('cms-status-badge').className = cmsStatusBadgeClass(st);
    dupBtn.style.display = 'inline-flex';
    delBtn.style.display = 'inline-flex';
    archBtn.style.display = st !== 'archived' ? 'inline-flex' : 'none';
    if (st === 'published' && post.slug) {
      liveLink.href = cmsPublicArticleUrl(post.slug);
      liveLink.style.display = 'inline-flex';
    } else {
      liveLink.style.display = 'none';
    }
    document.getElementById('cms-title').value = post.title || '';
    document.getElementById('cms-slug').value = post.slug || '';
    document.getElementById('cms-category').value = post.category || 'News';
    document.getElementById('cms-audience').value = post.audience || 'All';
    document.getElementById('cms-code').value = post.circular_code || generateCmsReferenceCode(post.audience || 'All', post.created_at);
    document.getElementById('cms-author').value = post.author_name || CMS_DEFAULT_AUTHOR;
    document.getElementById('cms-publish-date').value = post.published_at_manila || '';
    document.getElementById('cms-featured').checked = Number(post.is_featured) === 1;
    document.getElementById('cms-cover-alt').value = post.cover_image_alt || '';
    document.getElementById('cms-summary').value = post.summary || '';
    document.getElementById('cms-meta-desc').value = post.meta_description || '';
    document.getElementById('cms-source-url').value = post.video_url || '';
    quill.clipboard.dangerouslyPasteHTML(post.body_html || '<p></p>');
    checkCmsSourceUrl();
  }

  renderCmsTags();
  renderCmsCoverSlot();
  updateCmsCounters();
  markCmsDirty(false);
  CMS_STATE.loadingForm = false;
}

function selectCmsPost(id) {
  if (CMS_STATE.dirty && !confirm('You have unsaved changes. Switch articles anyway?')) return;
  CMS_STATE.selectedId = id;
  CMS_STATE.preview = false;
  document.getElementById('cms-editor-wrap').style.display = 'flex';
  document.getElementById('cms-preview-wrap').style.display = 'none';
  document.getElementById('cms-preview-btn').textContent = 'Preview';
  renderCmsList();
  loadSelectedPostIntoForm();
}

function newCmsPost() {
  if (CMS_STATE.dirty && !confirm('You have unsaved changes. Start a new article?')) return;
  CMS_STATE.selectedId = 0;
  CMS_STATE.preview = false;
  document.getElementById('cms-editor-wrap').style.display = 'flex';
  document.getElementById('cms-preview-wrap').style.display = 'none';
  document.getElementById('cms-preview-btn').textContent = 'Preview';
  renderCmsList();
  loadSelectedPostIntoForm();
}

function normalizeCmsResourceUrl(raw) {
  const val = String(raw || '').trim();
  if (!val) return '';
  if (/^(javascript|data|vbscript):/i.test(val)) return val;
  if (!/^https?:\/\//i.test(val) && /^(?:www\.)?[a-z0-9-]+(?:\.[a-z0-9-]+)+(?:[\/?#].*)?$/i.test(val)) {
    return `https://${val}`;
  }
  return val;
}

function checkCmsSourceUrl() {
  const raw = (document.getElementById('cms-source-url').value || '').trim();
  const val = normalizeCmsResourceUrl(raw);
  let ok = val === '';
  if (!ok) {
    try {
      const parsed = new URL(val);
      ok = (parsed.protocol === 'http:' || parsed.protocol === 'https:') && Boolean(parsed.hostname);
    } catch {
      ok = false;
    }
  }
  document.getElementById('cms-source-warn').style.display = ok ? 'none' : 'block';
  return ok;
}

function setCmsPreviewTab(tab) {
  CMS_STATE.previewTab = tab;
  renderCmsPreviewContent();
}

function renderCmsPreviewContent() {
  const pv = document.getElementById('cms-preview-wrap');
  const title = document.getElementById('cms-title').value.trim() || 'Untitled Article';
  const cat = document.getElementById('cms-category').value || 'News';
  const aud = document.getElementById('cms-audience').value || 'All';
  const code = document.getElementById('cms-code').value.trim() || 'NEWS-REF';
  const author = document.getElementById('cms-author').value.trim() || CMS_DEFAULT_AUTHOR;
  const featured = document.getElementById('cms-featured').checked;
  const summary = document.getElementById('cms-summary').value.trim();
  const excerpt = summary || String(quill.root.innerText || '').trim().slice(0, 190);
  const { readingMinutes } = quill.getWordCount();
  const coverSrc = cmsAdminMediaUrl(CMS_STATE.coverImageUrl);
  const sourceUrl = document.getElementById('cms-source-url').value.trim();

  const tabsHtml = `
    <div class="cms-pv-tabs">
      <button type="button" class="cms-pv-tab ${CMS_STATE.previewTab === 'card' ? 'is-active' : ''}" onclick="setCmsPreviewTab('card')">3&times;3 Card Preview</button>
      <button type="button" class="cms-pv-tab ${CMS_STATE.previewTab === 'full' ? 'is-active' : ''}" onclick="setCmsPreviewTab('full')">Full Article Preview</button>
    </div>
  `;

  const tagsHtml = CMS_STATE.tags.slice(0, 4).map((t) => `<span class="cms-chip">#${mcEscapeHtml(t)}</span>`).join(' ');

  if (CMS_STATE.previewTab === 'card') {
    pv.innerHTML = `${tabsHtml}
      <div style="max-width:380px;border:1px solid var(--hairline);${featured ? 'border-top:3px solid var(--crimson);' : ''}border-radius:16px;background:var(--surface);overflow:hidden;box-shadow:0 4px 14px rgba(15,28,38,0.06);">
        ${coverSrc ? `<img src="${mcEscapeHtml(coverSrc)}" alt="" style="width:100%;aspect-ratio:16/9;object-fit:cover;display:block;" />` : ''}
        <div style="padding:20px;">
          <div style="display:flex;gap:6px;flex-wrap:wrap;margin-bottom:8px;">
            <span class="mc-badge" style="${cmsCategoryBadgeStyle(cat)}">${mcEscapeHtml(cat)}</span>
            <span class="mc-badge">${mcEscapeHtml(aud)}</span>
            ${featured ? '<span class="mc-badge mc-badge-red">Featured</span>' : ''}
          </div>
          <div class="font-mono-data" style="font-size:10px;color:var(--subtle);margin-bottom:6px;">${mcEscapeHtml(code)} &bull; ${readingMinutes} min read</div>
          <h3 style="margin:0 0 8px;font-size:17px;line-height:1.3;">${mcEscapeHtml(title)}</h3>
          <p style="margin:0 0 12px;font-size:12px;color:var(--muted);line-height:1.55;">${mcEscapeHtml(excerpt)}</p>
          <div style="display:flex;gap:4px;flex-wrap:wrap;margin-bottom:14px;">${tagsHtml}</div>
          <div style="padding-top:12px;border-top:1px solid var(--hairline);display:flex;justify-content:space-between;align-items:center;">
            <span style="padding:6px 12px;border-radius:8px;background:var(--crimson);color:#fff;font-size:11px;font-weight:700;">Read More</span>
            <span style="font-size:11px;font-weight:600;color:var(--muted);">Full Page &nearr;</span>
          </div>
        </div>
      </div>`;
    return;
  }

  let sourceBlock = '';
  const normalizedSource = normalizeCmsResourceUrl(sourceUrl);
  if (normalizedSource) {
    try {
      const parsed = new URL(normalizedSource);
      if (parsed.protocol === 'http:' || parsed.protocol === 'https:') {
        const host = parsed.hostname.replace(/^www\./, '');
        sourceBlock = `<div style="margin-top:18px;padding:14px 16px;border:1px solid var(--hairline);border-left:3px solid var(--crimson);border-radius:10px;background:var(--canvas);display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:12px;">
          <div style="min-width:0;flex:1;">
            <div class="font-mono-data" style="font-size:10px;text-transform:uppercase;letter-spacing:0.06em;color:var(--crimson);font-weight:700;">Resource Link &bull; Original Source</div>
            <div style="font-size:11px;color:var(--muted);margin-top:2px;">Reference source where this article was taken from</div>
            <div class="font-mono-data" style="font-size:11px;color:var(--ink);margin-top:4px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;">${mcEscapeHtml(host)} &mdash; ${mcEscapeHtml(parsed.href)}</div>
          </div>
          <a href="${mcEscapeHtml(parsed.href)}" target="_blank" rel="noopener noreferrer" class="mc-btn mc-btn-primary mc-btn-sm">Open Resource &nearr;</a>
        </div>`;
      }
    } catch {}
  }

  pv.innerHTML = `${tabsHtml}
    <div style="max-width:740px;">
      <div style="display:flex;gap:6px;flex-wrap:wrap;margin-bottom:10px;">
        <span class="mc-badge" style="${cmsCategoryBadgeStyle(cat)}">${mcEscapeHtml(cat)}</span>
        <span class="mc-badge mc-badge-red">${mcEscapeHtml(aud)}</span>
        <span class="mc-badge">${mcEscapeHtml(code)}</span>
        ${featured ? '<span class="mc-badge mc-badge-red">★ Featured</span>' : ''}
      </div>
      <h2 style="margin:0 0 8px;font-size:24px;line-height:1.22;">${mcEscapeHtml(title)}</h2>
      <div class="font-mono-data" style="font-size:11px;color:var(--subtle);margin-bottom:14px;">By ${mcEscapeHtml(author)} &bull; ${readingMinutes} min read</div>
      ${coverSrc ? `<img src="${mcEscapeHtml(coverSrc)}" alt="" style="width:100%;max-height:360px;object-fit:cover;border-radius:12px;border:1px solid var(--hairline);margin-bottom:16px;" />` : ''}
      ${summary ? `<p style="border-left:3px solid var(--crimson);padding:8px 14px;background:var(--canvas);color:var(--muted);font-size:14px;border-radius:0 8px 8px 0;margin:0 0 16px;">${mcEscapeHtml(summary)}</p>` : ''}
      <div class="cms-prose-pv" style="border-top:1px solid var(--hairline);padding-top:14px;">${quill.root.innerHTML}</div>
      ${tagsHtml ? `<div style="margin-top:16px;display:flex;gap:6px;flex-wrap:wrap;">${tagsHtml}</div>` : ''}
      ${sourceBlock}
    </div>
  `;
}

function toggleCmsPreview() {
  CMS_STATE.preview = !CMS_STATE.preview;
  const ed = document.getElementById('cms-editor-wrap');
  const pv = document.getElementById('cms-preview-wrap');
  const btn = document.getElementById('cms-preview-btn');
  if (!CMS_STATE.preview) {
    ed.style.display = 'flex';
    pv.style.display = 'none';
    btn.textContent = 'Preview';
    return;
  }
  ed.style.display = 'none';
  pv.style.display = 'block';
  btn.textContent = 'Back to Editor';
  renderCmsPreviewContent();
}

async function saveCms(status) {
  if (!checkCmsSourceUrl()) {
    mcShowToast('Enter a valid http:// or https:// Resource URL.', 'error');
    return;
  }
  // Flush any tag text left in input box
  const pendingTag = (document.getElementById('cms-tag-input').value || '').trim();
  if (pendingTag) {
    addCmsTagFromInput();
  }

  const errBox = document.getElementById('cms-err-box');
  errBox.style.display = 'none';

  const titleVal = document.getElementById('cms-title').value.trim();
  const audienceVal = document.getElementById('cms-audience').value.trim();
  const codeVal = document.getElementById('cms-code').value.trim();
  const pubDateVal = document.getElementById('cms-publish-date').value.trim();
  const bodyPlain = String(quill.root.textContent || '').replace(/\u00A0/g, ' ').trim();

  const missing = [];
  if (!titleVal) missing.push('Headline');
  if (!audienceVal) missing.push('Target Audience');
  if (!codeVal) missing.push('Reference Code');
  if (!bodyPlain) missing.push('Article Body');
  if (missing.length > 0) {
    const msg = `${missing.join(', ')} ${missing.length === 1 ? 'is' : 'are'} required.`;
    errBox.textContent = msg;
    errBox.style.display = 'block';
    mcShowToast(msg, 'error');
    return;
  }
  if (status === 'scheduled' && !pubDateVal) {
    const msg = 'Set a Publish / Schedule date & time (Manila PHT) to schedule this article.';
    errBox.textContent = msg;
    errBox.style.display = 'block';
    mcShowToast(msg, 'amber');
    document.getElementById('cms-publish-date').focus();
    return;
  }

  const res = await fetch('api/publish-cms.php', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
    body: JSON.stringify({
      csrf_token: window.MC_CSRF,
      action: 'save',
      id: CMS_STATE.selectedId,
      title: titleVal,
      slug: document.getElementById('cms-slug').value.trim(),
      category: document.getElementById('cms-category').value,
      audience: audienceVal,
      circular_code: codeVal,
      author_name: document.getElementById('cms-author').value.trim(),
      published_at: pubDateVal,
      is_featured: document.getElementById('cms-featured').checked,
      tags: CMS_STATE.tags,
      cover_image_url: CMS_STATE.coverImageUrl,
      cover_image_alt: document.getElementById('cms-cover-alt').value.trim(),
      summary: document.getElementById('cms-summary').value.trim(),
      meta_description: document.getElementById('cms-meta-desc').value.trim(),
      source_url: normalizeCmsResourceUrl(document.getElementById('cms-source-url').value.trim()),
      resource_url: normalizeCmsResourceUrl(document.getElementById('cms-source-url').value.trim()),
      video_url: normalizeCmsResourceUrl(document.getElementById('cms-source-url').value.trim()),
      body_html: quill.root.innerHTML,
      status
    })
  });
  const data = await res.json().catch(() => null);
  if (!res.ok || !data?.ok) {
    const msg = data?.error || 'Save failed.';
    errBox.textContent = msg;
    errBox.style.display = 'block';
    mcShowToast(msg, 'error');
    return;
  }

  const idx = CMS_STATE.posts.findIndex((p) => Number(p.id) === Number(data.post.id));
  if (idx >= 0) CMS_STATE.posts[idx] = data.post;
  else CMS_STATE.posts.unshift(data.post);
  if (Array.isArray(data.tags)) CMS_STATE.existingTags = data.tags;
  CMS_STATE.selectedId = Number(data.post.id);
  renderCmsList();
  loadSelectedPostIntoForm();

  const msgs = {
    published: 'Article published live to /insights/!',
    scheduled: 'Article scheduled for publication.',
    archived: 'Article archived.',
    draft: 'Draft saved.'
  };
  mcShowToast(msgs[status] || 'Article saved.');
}

async function duplicateCmsPost() {
  if (!CMS_STATE.selectedId) return;
  const res = await fetch('api/publish-cms.php', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
    body: JSON.stringify({ csrf_token: window.MC_CSRF, action: 'duplicate', id: CMS_STATE.selectedId })
  });
  const data = await res.json().catch(() => null);
  if (!res.ok || !data?.ok) {
    mcShowToast(data?.error || 'Duplicate failed.', 'error');
    return;
  }
  CMS_STATE.posts.unshift(data.post);
  CMS_STATE.selectedId = Number(data.post.id);
  renderCmsList();
  loadSelectedPostIntoForm();
  mcShowToast('Duplicated article as a new draft.');
}

async function deleteCmsPost() {
  if (!CMS_STATE.selectedId || !confirm('Delete this article permanently?')) return;
  const res = await fetch('api/publish-cms.php', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
    body: JSON.stringify({ csrf_token: window.MC_CSRF, action: 'delete', id: CMS_STATE.selectedId })
  });
  const data = await res.json().catch(() => null);
  if (!res.ok || !data?.ok) {
    mcShowToast(data?.error || 'Delete failed.', 'error');
    return;
  }
  CMS_STATE.posts = CMS_STATE.posts.filter((p) => Number(p.id) !== Number(CMS_STATE.selectedId));
  CMS_STATE.selectedId = CMS_STATE.posts[0] ? Number(CMS_STATE.posts[0].id) : 0;
  renderCmsList();
  loadSelectedPostIntoForm();
  mcShowToast('Article deleted.', 'amber');
}

renderCmsList();
loadSelectedPostIntoForm();
</script>

<?php mc_render_footer(); ?>

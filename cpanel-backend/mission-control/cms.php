<?php
declare(strict_types=1);

require_once __DIR__ . '/_auth.php';
require_once __DIR__ . '/_helpers.php';
require_once __DIR__ . '/_layout.php';

$user = require_permission('cms.publish', false);
$pdo = sssi_db();
$perms = is_array($user['permissions'] ?? null) ? $user['permissions'] : [];
$pendingOpsCount = in_array('intake.review_approve', $perms, true) ? mc_count_pending_intake($pdo) : 0;

$posts = $pdo->query('SELECT * FROM cms_posts ORDER BY updated_at DESC, id DESC')->fetchAll();

mc_render_header($user, 'cms', 'News & Updates', $pendingOpsCount);
?>
<link rel="stylesheet" href="assets/quill/quill.snow.css" />
<script src="assets/quill/quill.min.js"></script>

<div class="mc-grid-12">
  <div class="mc-col-4" style="display:flex;flex-direction:column;gap:12px;">
    <div style="display:flex;justify-content:space-between;align-items:center;">
      <h2 style="margin:0;font-size:14px;">Published &amp; Draft Articles (<span id="cms-total"><?= count($posts) ?></span>)</h2>
      <button type="button" class="mc-btn mc-btn-primary mc-btn-sm" onclick="newCmsPost()">+ New Article</button>
    </div>
    <div id="cms-list" style="display:flex;flex-direction:column;gap:8px;"></div>
  </div>

  <div class="mc-col-8">
    <div class="mc-card">
      <div class="mc-card-head">
        <div style="display:flex;align-items:center;gap:8px;">
          <h3 id="cms-form-heading">Compose Article</h3>
          <span id="cms-status-badge" class="mc-badge">DRAFT</span>
        </div>
        <div style="display:flex;gap:8px;">
          <button type="button" class="mc-btn mc-btn-sm" onclick="toggleCmsPreview()">Live Preview</button>
          <button type="button" id="cms-delete-btn" class="mc-btn mc-btn-danger mc-btn-sm" style="display:none;" onclick="deleteCmsPost()">Delete</button>
        </div>
      </div>

      <div id="cms-editor-wrap" class="mc-card-pad" style="display:flex;flex-direction:column;gap:12px;">
        <div id="cms-err-box" style="display:none;padding:10px;border-radius:8px;background:var(--crimson-tint);border:1px solid var(--crimson-border);color:var(--crimson);font-size:12px;font-weight:700;"></div>
        <div>
          <label class="mc-label" for="cms-title">Headline *</label>
          <input id="cms-title" class="mc-input" placeholder="e.g., MARINA MC DS-2020-02: COC/COP Renewal Guide" />
        </div>
        <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;">
          <div>
            <label class="mc-label" for="cms-audience">Target Audience *</label>
            <select id="cms-audience" class="mc-select" onchange="onCmsAudienceChange()">
              <option value="All">All</option>
              <option value="For Seafarers">For Seafarers</option>
              <option value="For Principals">For Principals</option>
            </select>
          </div>
          <div>
            <label class="mc-label" for="cms-code">Reference Code *</label>
            <div style="display:flex;gap:6px;">
              <input id="cms-code" class="mc-input font-mono-data" placeholder="e.g., NEWS-20261230-482" />
              <button type="button" class="mc-btn mc-btn-sm" onclick="regenerateCmsCode()" title="Generate new reference code" aria-label="Generate new reference code">&#8635;</button>
            </div>
          </div>
        </div>
        <div>
          <label class="mc-label" for="cms-summary">Short Summary</label>
          <input id="cms-summary" class="mc-input" placeholder="Short excerpt shown on News &amp; Updates (/insights/)..." />
        </div>
        <div>
          <label class="mc-label" for="cms-source-url">Source Article</label>
          <input id="cms-source-url" type="url" class="mc-input font-mono-data" placeholder="https://dmw.gov.ph/... or official source article URL" oninput="checkCmsSourceUrl()" />
          <div id="cms-source-warn" style="display:none;font-size:11px;color:var(--crimson);font-weight:700;margin-top:4px;">
            Enter a valid http:// or https:// source article URL.
          </div>
        </div>
        <div>
          <label class="mc-label">Article Body *</label>
          <div id="quill-host"></div>
        </div>
      </div>

      <div id="cms-preview-wrap" class="mc-card-pad" style="display:none;"></div>

      <div style="padding:12px 20px;border-top:1px solid var(--hairline);background:var(--canvas);display:flex;justify-content:flex-end;gap:8px;">
        <button type="button" class="mc-btn" onclick="saveCms('draft')">Save Draft</button>
        <button type="button" class="mc-btn mc-btn-primary" onclick="saveCms('published')">Publish Live</button>
      </div>
    </div>
  </div>
</div>

<script>
const CMS_STATE = {
  posts: <?= json_encode($posts, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?>,
  selectedId: <?= isset($posts[0]['id']) ? (int) $posts[0]['id'] : 0 ?>,
  preview: false
};

const quill = new Quill('#quill-host', {
  theme: 'snow',
  placeholder: 'Compose News & Updates article or regulatory briefing...'
});

function renderCmsList() {
  document.getElementById('cms-total').textContent = String(CMS_STATE.posts.length);
  const list = document.getElementById('cms-list');
  if (CMS_STATE.posts.length === 0) {
    list.innerHTML = '<div class="mc-card mc-card-pad" style="text-align:center;color:var(--muted);font-size:12px;">No briefs created yet. Click + New Brief to compose one.</div>';
    return;
  }
  list.innerHTML = CMS_STATE.posts.map((p) => {
    const active = Number(p.id) === Number(CMS_STATE.selectedId);
    const pub = p.status === 'published';
    return `
      <div class="mc-card mc-card-pad" style="cursor:pointer;${active ? 'border-color:var(--crimson);box-shadow:0 0 0 1px var(--crimson);' : ''}" onclick="selectCmsPost(${p.id})">
        <div style="display:flex;justify-content:space-between;align-items:center;gap:6px;margin-bottom:4px;">
          <span class="font-mono-data" style="font-size:10px;color:var(--muted);">${mcEscapeHtml(p.circular_code)}</span>
          <span class="mc-badge ${pub ? 'mc-badge-green' : ''}">${pub ? 'PUBLISHED' : 'DRAFT'}</span>
        </div>
        <div style="font-weight:700;font-size:12px;">${mcEscapeHtml(p.title)}</div>
        <div style="display:flex;justify-content:space-between;margin-top:6px;font-size:10px;color:var(--muted);">
          <span class="mc-badge">${mcEscapeHtml(p.audience)}</span>
          <span class="font-mono-data">${mcEscapeHtml((p.updated_at || '').slice(0, 10))}</span>
        </div>
      </div>
    `;
  }).join('');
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
    timeZone: 'Asia/Manila',
    year: 'numeric',
    month: '2-digit',
    day: '2-digit'
  }).formatToParts(d);
  const y = parts.find((p) => p.type === 'year')?.value || '2026';
  const m = parts.find((p) => p.type === 'month')?.value || '01';
  const day = parts.find((p) => p.type === 'day')?.value || '01';
  return `${y}${m}${day}`;
}

function generateCmsReferenceCode(audience, isoStr = null) {
  const prefix = cmsAudiencePrefix(audience);
  const stamp = cmsManilaDateStamp(isoStr);
  const rand = String(Math.floor(Math.random() * 1000)).padStart(3, '0');
  return `${prefix}-${stamp}-${rand}`;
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
}

function loadSelectedPostIntoForm() {
  const post = CMS_STATE.posts.find((p) => Number(p.id) === Number(CMS_STATE.selectedId));
  document.getElementById('cms-err-box').style.display = 'none';
  if (!post) {
    document.getElementById('cms-form-heading').textContent = 'Create New Content';
    document.getElementById('cms-status-badge').textContent = 'NEW DRAFT';
    document.getElementById('cms-status-badge').className = 'mc-badge';
    document.getElementById('cms-delete-btn').style.display = 'none';
    document.getElementById('cms-title').value = '';
    document.getElementById('cms-audience').value = 'All';
    document.getElementById('cms-code').value = generateCmsReferenceCode('All');
    document.getElementById('cms-summary').value = '';
    document.getElementById('cms-source-url').value = '';
    document.getElementById('cms-source-warn').style.display = 'none';
    quill.clipboard.dangerouslyPasteHTML('<p></p>');
    return;
  }
  document.getElementById('cms-form-heading').textContent = 'Edit Regulatory Brief';
  const pub = post.status === 'published';
  document.getElementById('cms-status-badge').textContent = pub ? 'PUBLISHED' : 'DRAFT';
  document.getElementById('cms-status-badge').className = 'mc-badge ' + (pub ? 'mc-badge-green' : '');
  document.getElementById('cms-delete-btn').style.display = 'inline-flex';
  document.getElementById('cms-title').value = post.title || '';
  document.getElementById('cms-audience').value = post.audience || 'All';
  document.getElementById('cms-code').value = post.circular_code || generateCmsReferenceCode(post.audience || 'All', post.created_at);
  document.getElementById('cms-summary').value = post.summary || '';
  document.getElementById('cms-source-url').value = post.video_url || '';
  quill.clipboard.dangerouslyPasteHTML(post.body_html || '<p></p>');
  checkCmsSourceUrl();
}

function selectCmsPost(id) {
  CMS_STATE.selectedId = id;
  CMS_STATE.preview = false;
  document.getElementById('cms-editor-wrap').style.display = 'flex';
  document.getElementById('cms-preview-wrap').style.display = 'none';
  renderCmsList();
  loadSelectedPostIntoForm();
}

function newCmsPost() {
  CMS_STATE.selectedId = 0;
  CMS_STATE.preview = false;
  document.getElementById('cms-editor-wrap').style.display = 'flex';
  document.getElementById('cms-preview-wrap').style.display = 'none';
  renderCmsList();
  loadSelectedPostIntoForm();
}

function checkCmsSourceUrl() {
  const val = (document.getElementById('cms-source-url').value || '').trim();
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

function toggleCmsPreview() {
  CMS_STATE.preview = !CMS_STATE.preview;
  const ed = document.getElementById('cms-editor-wrap');
  const pv = document.getElementById('cms-preview-wrap');
  if (!CMS_STATE.preview) {
    ed.style.display = 'flex';
    pv.style.display = 'none';
    return;
  }
  ed.style.display = 'none';
  pv.style.display = 'block';
  const previewSummary = document.getElementById('cms-summary').value.trim();
  const previewSource = document.getElementById('cms-source-url').value.trim();
  let sourceBlock = '';
  if (previewSource) {
    try {
      const parsed = new URL(previewSource);
      if (parsed.protocol === 'http:' || parsed.protocol === 'https:') {
        const host = parsed.hostname.replace(/^www\./, '');
        sourceBlock = `<div style="margin-top:12px;padding:10px 12px;border:1px solid var(--hairline);border-radius:8px;background:var(--canvas);font-size:11px;display:flex;align-items:center;justify-content:space-between;gap:8px;"><span class="font-mono-data" style="text-transform:uppercase;color:var(--muted);font-weight:700;">Cited Source</span><a href="${mcEscapeHtml(parsed.href)}" target="_blank" rel="noopener noreferrer" style="color:var(--crimson);font-weight:600;text-decoration:none;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;">${mcEscapeHtml(host)} &nearr;</a></div>`;
      }
    } catch {}
  }
  pv.innerHTML = `
    <div style="display:flex;gap:8px;margin-bottom:8px;">
      <span class="mc-badge mc-badge-red">${mcEscapeHtml(document.getElementById('cms-audience').value)}</span>
      <span class="mc-badge">${mcEscapeHtml(document.getElementById('cms-code').value)}</span>
    </div>
    <h2 style="margin:0 0 8px;font-size:20px;">${mcEscapeHtml(document.getElementById('cms-title').value)}</h2>
    ${previewSummary ? `<p style="border-left:3px solid var(--crimson);padding-left:12px;color:var(--muted);font-size:13px;">${mcEscapeHtml(previewSummary)}</p>` : ''}
    <div class="ql-editor" style="padding:12px 0 0;min-height:auto;border-top:1px solid var(--hairline);">${quill.root.innerHTML}</div>
    ${sourceBlock}
  `;
}

async function saveCms(status) {
  if (!checkCmsSourceUrl()) {
    mcShowToast('Enter a valid http:// or https:// Source Article URL.', 'error');
    return;
  }
  const errBox = document.getElementById('cms-err-box');
  errBox.style.display = 'none';

  const titleVal = document.getElementById('cms-title').value.trim();
  const audienceVal = document.getElementById('cms-audience').value.trim();
  const codeVal = document.getElementById('cms-code').value.trim();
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

  const res = await fetch('api/publish-cms.php', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
    body: JSON.stringify({
      csrf_token: window.MC_CSRF,
      action: 'save',
      id: CMS_STATE.selectedId,
      title: titleVal,
      audience: audienceVal,
      circular_code: codeVal,
      summary: document.getElementById('cms-summary').value.trim(),
      source_url: document.getElementById('cms-source-url').value.trim(),
      video_url: document.getElementById('cms-source-url').value.trim(),
      body_html: quill.root.innerHTML,
      status
    })
  });
  const data = await res.json();
  if (!res.ok || !data.ok) {
    errBox.textContent = data.error || 'Save failed.';
    errBox.style.display = 'block';
    mcShowToast(data.error || 'Save failed.', 'error');
    return;
  }
  const idx = CMS_STATE.posts.findIndex((p) => Number(p.id) === Number(data.post.id));
  if (idx >= 0) CMS_STATE.posts[idx] = data.post;
  else CMS_STATE.posts.unshift(data.post);
  CMS_STATE.selectedId = Number(data.post.id);
  renderCmsList();
  loadSelectedPostIntoForm();
  mcShowToast(status === 'published' ? 'Published live to News & Updates!' : 'Saved article as draft.');
}

async function deleteCmsPost() {
  if (!CMS_STATE.selectedId || !confirm('Delete this CMS brief permanently?')) return;
  const res = await fetch('api/publish-cms.php', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
    body: JSON.stringify({ csrf_token: window.MC_CSRF, action: 'delete', id: CMS_STATE.selectedId })
  });
  const data = await res.json();
  if (!res.ok || !data.ok) { mcShowToast(data.error || 'Delete failed.', 'error'); return; }
  CMS_STATE.posts = CMS_STATE.posts.filter((p) => Number(p.id) !== Number(CMS_STATE.selectedId));
  CMS_STATE.selectedId = CMS_STATE.posts[0] ? Number(CMS_STATE.posts[0].id) : 0;
  renderCmsList();
  loadSelectedPostIntoForm();
  mcShowToast('CMS brief deleted.', 'amber');
}

renderCmsList();
loadSelectedPostIntoForm();
</script>

<?php mc_render_footer(); ?>

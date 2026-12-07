<?php
declare(strict_types=1);

require_once __DIR__ . '/_auth.php';
require_once __DIR__ . '/_helpers.php';
require_once __DIR__ . '/_layout.php';

$user = require_permission('rfq.view_match', false);
$pdo = sssi_db();
$perms = is_array($user['permissions'] ?? null) ? $user['permissions'] : [];
$pendingOpsCount = in_array('intake.review_approve', $perms, true) ? mc_count_pending_intake($pdo) : 0;

$rfqs = $pdo->query('SELECT * FROM rfq_inquiries ORDER BY created_at DESC, id DESC')->fetchAll();
$selectedRfqId = (int) ($_GET['rfq_id'] ?? ($rfqs[0]['id'] ?? 0));

$wechatSetting = $pdo->query("SELECT setting_value FROM site_settings WHERE setting_key = 'wechat_b2b' LIMIT 1")->fetchColumn();
$wechatId = is_string($wechatSetting) && $wechatSetting !== '' ? $wechatSetting : 'SSSI_Manila_Ops';

mc_render_header($user, 'rfqs', 'B2B Principal RFQs & Zero-PII Crew Matcher', $pendingOpsCount);
?>

<div style="display:flex;justify-content:space-between;align-items:center;gap:12px;margin-bottom:16px;flex-wrap:wrap;">
  <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;">
    <button type="button" id="rfq-tab-btn-match" class="mc-btn mc-btn-primary" onclick="switchRfqTab('match')">1. B2B RFQ Matcher &amp; Shortlist Rooms</button>
    <button type="button" id="rfq-tab-btn-dmw" class="mc-btn" onclick="switchRfqTab('dmw')">2. 150-Day DMW Provisional Tracker</button>
  </div>
  <button type="button" class="mc-btn mc-btn-primary" onclick="openNewRfqModal()">+ Log Manual Principal RFQ</button>
</div>

<div id="rfq-tab-match">
<div class="mc-grid-12">
  <div class="mc-col-5" style="display:flex;flex-direction:column;gap:10px;">
    <?php if ($rfqs === []): ?>
      <div class="mc-card mc-card-pad" style="text-align:center;color:var(--muted);font-size:12px;">
        No Principal RFQs logged yet. Inquiries from the public RFQ modal appear here automatically.
      </div>
    <?php else: foreach ($rfqs as $r):
      $isSel = ((int) $r['id'] === $selectedRfqId);
      $createdTs = strtotime((string) $r['created_at'] . ' UTC') ?: time();
      $elapsed = max(0, time() - $createdTs);
      $mins = (int) floor($elapsed / 60);
      $slaCls = $mins >= 50 ? 'mc-badge-red' : ($mins >= 30 ? 'mc-badge-amber' : 'mc-badge-green');
    ?>
      <div class="mc-card mc-card-pad" style="cursor:pointer;<?= $isSel ? 'border-color:var(--crimson);box-shadow:0 0 0 1px var(--crimson);' : '' ?>" onclick="selectRfq(<?= (int) $r['id'] ?>)">
        <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;margin-bottom:6px;">
          <span class="font-mono-data" style="font-size:11px;font-weight:700;color:var(--muted);"><?= htmlspecialchars((string) $r['rfq_code'], ENT_QUOTES, 'UTF-8') ?></span>
          <div style="display:flex;gap:6px;align-items:center;">
            <span class="mc-badge <?= $slaCls ?>" data-sla-start="<?= (int) $createdTs ?>" data-rfq-status="<?= htmlspecialchars((string) $r['status'], ENT_QUOTES, 'UTF-8') ?>">SLA <?= $mins ?>m</span>
            <span class="mc-badge"><?= htmlspecialchars(strtoupper((string) $r['status']), ENT_QUOTES, 'UTF-8') ?></span>
          </div>
        </div>
        <div style="font-weight:800;font-size:14px;"><?= htmlspecialchars((string) $r['company_name'], ENT_QUOTES, 'UTF-8') ?></div>
        <div style="font-size:12px;color:var(--muted);margin-top:2px;">
          <?= htmlspecialchars((string) $r['principal_name'], ENT_QUOTES, 'UTF-8') ?> &bull;
          <?= htmlspecialchars((string) ($r['country_region'] ?? 'International'), ENT_QUOTES, 'UTF-8') ?>
        </div>
        <div style="margin-top:8px;padding-top:8px;border-top:1px solid var(--hairline);font-size:12px;font-weight:600;">
          <?= htmlspecialchars((string) $r['vessel_class'], ENT_QUOTES, 'UTF-8') ?> &mdash; <?= htmlspecialchars((string) $r['requested_ranks'], ENT_QUOTES, 'UTF-8') ?>
        </div>
      </div>
    <?php endforeach; endif; ?>
  </div>

  <div class="mc-col-7">
    <div id="matcher-panel" class="mc-card">
      <div class="mc-card-pad" style="text-align:center;color:var(--muted);font-size:12px;">
        Select an RFQ on the left to match Pre-Vetted Standby officers.
      </div>
    </div>
  </div>
</div>
</div>

<div id="rfq-tab-dmw" style="display:none;">
  <div class="mc-card">
    <div class="mc-card-head">
      <div>
        <h3>150-Day Discretionary Provisional Principal Accreditation Tracker (2026 DMW Rules)</h3>
        <div style="font-size:11px;color:var(--muted);">Live countdown alerts: Green &gt;45d &bull; Amber 15&ndash;45d &bull; Red &lt;15d before provisional window expires.</div>
      </div>
      <button type="button" class="mc-btn mc-btn-primary mc-btn-sm" onclick="openDmwModal()">+ Track New Principal</button>
    </div>
    <div id="dmw-table-wrap" class="mc-table-wrap"></div>
  </div>
</div>

<form id="csv-export-form" method="post" action="api/match-rfq.php" style="display:none;">
  <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(mc_csrf_token(), ENT_QUOTES, 'UTF-8') ?>" />
  <input type="hidden" name="action" value="export_csv" />
  <input type="hidden" name="rfq_id" id="csv-rfq-id" value="" />
  <input type="hidden" name="seafarer_ids" id="csv-sf-ids" value="" />
</form>

<script>
const RFQ_STATE = {
  rfqs: <?= json_encode($rfqs, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?>,
  selectedId: <?= (int) $selectedRfqId ?>,
  matches: [],
  shortlistRooms: [],
  selectedMatchIds: [],
  dmwRows: [],
  wechatId: <?= json_encode($wechatId) ?>,
  vesselClasses: <?= json_encode(MC_VESSEL_CLASSES) ?>
};

function switchRfqTab(tab) {
  document.getElementById('rfq-tab-match').style.display = tab === 'match' ? 'block' : 'none';
  document.getElementById('rfq-tab-dmw').style.display = tab === 'dmw' ? 'block' : 'none';
  document.getElementById('rfq-tab-btn-match').className = 'mc-btn ' + (tab === 'match' ? 'mc-btn-primary' : '');
  document.getElementById('rfq-tab-btn-dmw').className = 'mc-btn ' + (tab === 'dmw' ? 'mc-btn-primary' : '');
  if (tab === 'dmw') loadDmwTracker();
}

function formatSla(sec) {
  const m = Math.floor(sec / 60);
  const s = sec % 60;
  return `SLA ${String(m).padStart(2, '0')}m ${String(s).padStart(2, '0')}s`;
}

function tickSlaClocks() {
  const nowSec = Math.floor(Date.now() / 1000);
  document.querySelectorAll('[data-sla-start]').forEach((el) => {
    if (el.getAttribute('data-rfq-status') === 'closed') return;
    const start = parseInt(el.getAttribute('data-sla-start') || '0', 10);
    if (!start) return;
    const diff = Math.max(0, nowSec - start);
    el.textContent = formatSla(diff);
    const mins = Math.floor(diff / 60);
    el.className = 'mc-badge ' + (mins >= 50 ? 'mc-badge-red' : mins >= 30 ? 'mc-badge-amber' : 'mc-badge-green');
  });
}
tickSlaClocks();
setInterval(tickSlaClocks, 1000);

async function selectRfq(id) {
  RFQ_STATE.selectedId = id;
  RFQ_STATE.selectedMatchIds = [];
  const res = await fetch(`api/match-rfq.php?rfq_id=${id}`, { headers: { 'Accept': 'application/json' } });
  const data = await res.json();
  if (!res.ok || !data.ok) { mcShowToast(data.error || 'Failed to load matches.', 'error'); return; }
  RFQ_STATE.matches = data.matches || [];
  RFQ_STATE.shortlistRooms = data.shortlist_rooms || [];
  renderMatcherPanel(data.rfq);
}

function toggleMatch(sfId) {
  const idx = RFQ_STATE.selectedMatchIds.indexOf(sfId);
  if (idx >= 0) RFQ_STATE.selectedMatchIds.splice(idx, 1);
  else RFQ_STATE.selectedMatchIds.push(sfId);
  const rfq = RFQ_STATE.rfqs.find((r) => Number(r.id) === Number(RFQ_STATE.selectedId));
  if (rfq) renderMatcherPanel(rfq);
}

function renderMatcherPanel(rfq) {
  const panel = document.getElementById('matcher-panel');
  if (!rfq) return;
  const matches = RFQ_STATE.matches;
  panel.innerHTML = `
    <div class="mc-card-head">
      <div>
        <span class="font-mono-data" style="font-size:11px;font-weight:700;color:var(--crimson);">${mcEscapeHtml(rfq.rfq_code)} &bull; ${mcEscapeHtml(rfq.vessel_class)}</span>
        <h2 style="margin:2px 0 0;font-size:16px;">${mcEscapeHtml(rfq.company_name)}</h2>
      </div>
      <div style="display:flex;gap:8px;align-items:center;">
        <select onchange="updateRfqStatus(${rfq.id}, this.value)" class="mc-select" style="width:auto;">
          ${['new','shortlisted','contacted','closed'].map((st) => `<option value="${st}" ${rfq.status === st ? 'selected' : ''}>${st.toUpperCase()}</option>`).join('')}
        </select>
        <span class="mc-badge">Matches: ${matches.length}</span>
      </div>
    </div>
    <div class="mc-card-pad" style="display:flex;flex-direction:column;gap:10px;">
      <div style="font-size:12px;color:var(--muted);">${mcEscapeHtml(rfq.notes || rfq.requested_ranks)}</div>
      <div style="font-size:12px;font-weight:700;">Approved Pre-Vetted Standby Officers (&gt;30d Valid Docs):</div>
      ${matches.length === 0 ? `
        <div style="padding:24px;border:1px dashed var(--hairline);border-radius:10px;text-align:center;font-size:12px;color:var(--muted);">
          No approved Pre-Vetted Standby officers currently match ${mcEscapeHtml(rfq.vessel_class)} with valid &gt;30d documents.
        </div>
      ` : matches.map((m) => {
        const checked = RFQ_STATE.selectedMatchIds.includes(m.id);
        return `
          <label style="display:flex;align-items:flex-start;gap:10px;padding:12px;border-radius:10px;border:1px solid ${checked ? 'var(--crimson-border)' : 'var(--hairline)'};background:${checked ? 'var(--crimson-tint)' : 'var(--canvas)'};cursor:pointer;">
            <input type="checkbox" ${checked ? 'checked' : ''} onchange="toggleMatch(${m.id})" style="margin-top:3px;" />
            <div style="flex:1;">
              <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;flex-wrap:wrap;">
                <div style="display:flex;gap:6px;align-items:center;">
                  <strong class="font-mono-data" style="color:var(--crimson);">${mcEscapeHtml(m.anon_code)}</strong>
                  <span class="mc-badge">${m.fit_pct}% FIT</span>
                </div>
                <span class="mc-badge mc-badge-green">Vetting ${m.vetting_score}/5.0 &bull; ${mcEscapeHtml(m.availability_window)}</span>
              </div>
              <div style="font-size:12px;font-weight:700;margin-top:4px;">${mcEscapeHtml(m.rank_title)} &bull; ${mcEscapeHtml(m.vessel_class)}</div>
              <div style="font-size:11px;color:var(--muted);margin-top:2px;">${mcEscapeHtml(m.certs)} &bull; Internal Ref: ${mcEscapeHtml(m.internal_name)} (Stripped on export)</div>
            </div>
          </label>
        `;
      }).join('')}
    </div>
    <div style="padding:14px 20px;border-top:1px solid var(--hairline);background:var(--canvas);display:flex;flex-wrap:wrap;justify-content:space-between;align-items:center;gap:10px;">
      <div style="font-size:12px;color:var(--muted);">Shortlisted: <strong class="font-mono-data">${RFQ_STATE.selectedMatchIds.length}</strong></div>
      <div style="display:flex;flex-wrap:wrap;gap:8px;">
        <button type="button" class="mc-btn mc-btn-emerald" onclick="createShortlistRoom(${rfq.id})">Generate 72h Shortlist Link</button>
        <button type="button" class="mc-btn" onclick="openPrintableDossier(${rfq.id})">Printable Zero-PII Dossier</button>
        <button type="button" class="mc-btn" onclick="exportZeroPiiCsv(${rfq.id})">Export Zero-PII CSV</button>
        <button type="button" class="mc-btn mc-btn-primary" onclick="openHandoffModal(${rfq.id})">WhatsApp / WeChat Handoff</button>
      </div>
    </div>
    ${(RFQ_STATE.shortlistRooms || []).length > 0 ? `
      <div style="padding:14px 20px;border-top:1px solid var(--hairline);background:var(--surface);">
        <div style="font-size:11px;font-weight:700;text-transform:uppercase;color:var(--muted);margin-bottom:8px;">Active 72-Hour Principal Shortlist Rooms</div>
        <div style="display:flex;flex-direction:column;gap:8px;">
          ${RFQ_STATE.shortlistRooms.map((rm) => {
            let fbObj = {};
            try { fbObj = JSON.parse(rm.principal_feedback_json || '{}') || {}; } catch {}
            const fbCount = Object.keys(fbObj).length;
            return `
              <div style="padding:10px 12px;border:1px solid var(--hairline);border-radius:8px;background:var(--canvas);display:flex;flex-wrap:wrap;justify-content:space-between;align-items:center;gap:8px;font-size:11px;">
                <div>
                  <span class="mc-badge" style="margin-right:6px;">Token: ${mcEscapeHtml(rm.token_preview || 'SHA-512 Hashed')}</span>
                  <span class="font-mono-data" style="font-weight:700;color:var(--crimson);">Expires: ${mcEscapeHtml(rm.expires_at)} UTC</span>
                  <span class="mc-badge ${fbCount > 0 ? 'mc-badge-green' : ''}" style="margin-left:6px;">${fbCount} Principal Selection(s)</span>
                </div>
                <span class="font-mono-data" style="font-size:10px;color:var(--muted);">Raw link shown once at creation (SHA-512 hashed at rest)</span>
              </div>
            `;
          }).join('')}
        </div>
      </div>
    ` : ''}
  `;
}

async function createShortlistRoom(rfqId) {
  if (RFQ_STATE.selectedMatchIds.length === 0) { mcShowToast('Select at least one officer first.', 'amber'); return; }
  const res = await fetch('api/match-rfq.php', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
    body: JSON.stringify({ csrf_token: window.MC_CSRF, action: 'create_shortlist_room', rfq_id: rfqId, seafarer_ids: RFQ_STATE.selectedMatchIds })
  });
  const data = await res.json();
  if (!res.ok || !data.ok) { mcShowToast(data.error || 'Failed to generate room.', 'error'); return; }
  const fullUrl = `${window.location.origin}${data.url}`;
  await navigator.clipboard?.writeText(fullUrl).catch(() => {});
  mcOpenModal(`
    <div class="mc-card-head">
      <h3>72-Hour Zero-PII Shortlist Link Ready</h3>
      <button type="button" class="mc-btn mc-btn-sm" onclick="mcCloseModal()">&times;</button>
    </div>
    <div style="padding:18px;font-size:12px;">
      <p style="margin:0 0 10px;color:var(--muted);">Copy and share this one-time-displayed link with the Ship Principal. Only its SHA-512 hash is stored in the database:</p>
      <div class="font-mono-data" style="padding:10px;border:1px solid var(--hairline);border-radius:8px;background:var(--canvas);word-break:break-all;margin-bottom:10px;">${mcEscapeHtml(fullUrl)}</div>
      <div style="display:flex;gap:8px;justify-content:flex-end;">
        <button type="button" class="mc-btn" onclick="navigator.clipboard?.writeText(${JSON.stringify(fullUrl)}); mcShowToast('Copied 72h Shortlist Room URL.');">Copy URL</button>
        <a href="${mcEscapeHtml(data.url)}" target="_blank" rel="noopener noreferrer" class="mc-btn mc-btn-primary">Open Room &nearr;</a>
      </div>
    </div>
  `, '580px');
  selectRfq(rfqId);
}

async function loadDmwTracker() {
  const res = await fetch('api/dmw-accreditation.php', { headers: { 'Accept': 'application/json' } });
  const data = await res.json();
  if (!res.ok || !data.ok) return;
  RFQ_STATE.dmwRows = data.accreditations || [];
  const wrap = document.getElementById('dmw-table-wrap');
  wrap.innerHTML = `
    <table class="mc-table">
      <thead><tr><th>Principal &amp; Country</th><th>Vessels</th><th>Provisional Start</th><th>150-Day Deadline</th><th>Countdown</th><th>Stage</th><th style="text-align:right;">Action</th></tr></thead>
      <tbody>
        ${RFQ_STATE.dmwRows.length === 0 ? `<tr><td colspan="7" style="text-align:center;padding:24px;color:var(--muted);">No principals currently tracked under the 150-day DMW provisional window.</td></tr>` : RFQ_STATE.dmwRows.map((d) => {
          const badgeCls = d.countdown_tier === 'completed' ? 'mc-badge-green' : d.countdown_tier === 'red' ? 'mc-badge-red' : d.countdown_tier === 'amber' ? 'mc-badge-amber' : 'mc-badge-green';
          const badgeTxt = d.countdown_tier === 'completed' ? 'ACCREDITED' : `${d.days_remaining}d LEFT`;
          return `
            <tr>
              <td><strong>${mcEscapeHtml(d.principal_name)}</strong><div style="font-size:11px;color:var(--muted);">${mcEscapeHtml(d.country)}</div></td>
              <td class="font-mono-data">${d.vessel_count}</td>
              <td class="font-mono-data">${mcEscapeHtml(d.provisional_start_date)}</td>
              <td class="font-mono-data">${mcEscapeHtml(d.deadline_150_day)}</td>
              <td><span class="mc-badge ${badgeCls}">${badgeTxt}</span></td>
              <td>
                <select class="mc-select" style="width:auto;" onchange="updateDmwStage(${d.id}, this.value)">
                  ${['filing','provisional_active','audit_review','full_accredited'].map((st) => `<option value="${st}" ${d.stage === st ? 'selected' : ''}>${st.toUpperCase()}</option>`).join('')}
                </select>
              </td>
              <td style="text-align:right;"><button type="button" class="mc-btn mc-btn-danger mc-btn-sm" onclick="deleteDmwRow(${d.id})">Remove</button></td>
            </tr>
          `;
        }).join('')}
      </tbody>
    </table>
  `;
}

function openDmwModal() {
  mcOpenModal(`
    <div class="mc-card-head"><h3>Track 150-Day Provisional Principal</h3><button type="button" class="mc-btn mc-btn-sm" onclick="mcCloseModal()">&times;</button></div>
    <div style="padding:18px;display:grid;grid-template-columns:1fr 1fr;gap:10px;">
      <div><label class="mc-label">Principal Company *</label><input id="dmw-p" class="mc-input" /></div>
      <div><label class="mc-label">Country *</label><input id="dmw-c" class="mc-input" placeholder="e.g., Greece" /></div>
      <div><label class="mc-label">Vessel Count</label><input id="dmw-v" type="number" min="1" value="1" class="mc-input" /></div>
      <div><label class="mc-label">Provisional Filing Date *</label><input id="dmw-sd" type="date" value="${new Date().toISOString().slice(0,10)}" class="mc-input font-mono-data" /></div>
      <div style="grid-column:span 2;"><label class="mc-label">Stage</label><select id="dmw-st" class="mc-select"><option value="filing">FILING</option><option value="provisional_active">PROVISIONAL ACTIVE</option><option value="audit_review">AUDIT REVIEW</option><option value="full_accredited">FULL ACCREDITED</option></select></div>
      <div style="grid-column:span 2;"><label class="mc-label">Notes</label><textarea id="dmw-n" class="mc-textarea" rows="2"></textarea></div>
    </div>
    <div style="padding:12px 18px;border-top:1px solid var(--hairline);background:var(--canvas);display:flex;justify-content:flex-end;gap:8px;">
      <button type="button" class="mc-btn" onclick="mcCloseModal()">Cancel</button>
      <button type="button" class="mc-btn mc-btn-primary" onclick="submitDmwModal()">Start 150-Day Tracker</button>
    </div>
  `, '540px');
}

async function submitDmwModal() {
  const res = await fetch('api/dmw-accreditation.php', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
    body: JSON.stringify({
      csrf_token: window.MC_CSRF, action: 'create',
      principal_name: document.getElementById('dmw-p').value.trim(),
      country: document.getElementById('dmw-c').value.trim(),
      vessel_count: Number(document.getElementById('dmw-v').value || 1),
      provisional_start_date: document.getElementById('dmw-sd').value,
      stage: document.getElementById('dmw-st').value,
      notes: document.getElementById('dmw-n').value.trim()
    })
  });
  const data = await res.json();
  if (!res.ok || !data.ok) { mcShowToast(data.error || 'Failed to save.', 'error'); return; }
  mcCloseModal();
  loadDmwTracker();
  mcShowToast('150-day DMW provisional tracker created.');
}

async function updateDmwStage(id, stage) {
  const res = await fetch('api/dmw-accreditation.php', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
    body: JSON.stringify({ csrf_token: window.MC_CSRF, action: 'update', id, stage })
  });
  const data = await res.json();
  if (res.ok && data.ok) { loadDmwTracker(); mcShowToast('DMW accreditation stage updated.'); }
}

async function deleteDmwRow(id) {
  if (!confirm('Remove this DMW tracker entry?')) return;
  const res = await fetch('api/dmw-accreditation.php', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
    body: JSON.stringify({ csrf_token: window.MC_CSRF, action: 'delete', id })
  });
  if (res.ok) { loadDmwTracker(); mcShowToast('Removed DMW tracker entry.', 'amber'); }
}

async function updateRfqStatus(rfqId, status) {
  const res = await fetch('api/match-rfq.php', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
    body: JSON.stringify({ csrf_token: window.MC_CSRF, action: 'update_status', rfq_id: rfqId, status })
  });
  const data = await res.json();
  if (!res.ok || !data.ok) { mcShowToast(data.error || 'Status update failed.', 'error'); return; }
  const target = RFQ_STATE.rfqs.find((r) => Number(r.id) === Number(rfqId));
  if (target) target.status = status;
  mcShowToast(`RFQ status updated to ${status.toUpperCase()}.`);
}

function getSelectedMatches() {
  return RFQ_STATE.matches.filter((m) => RFQ_STATE.selectedMatchIds.includes(m.id));
}

function exportZeroPiiCsv(rfqId) {
  if (RFQ_STATE.selectedMatchIds.length === 0) { mcShowToast('Select at least one officer first.', 'amber'); return; }
  document.getElementById('csv-rfq-id').value = String(rfqId);
  document.getElementById('csv-sf-ids').value = RFQ_STATE.selectedMatchIds.join(',');
  document.getElementById('csv-export-form').submit();
  mcShowToast('Downloading zero-PII anonymized CSV shortlist...');
}

function openPrintableDossier(rfqId) {
  const rfq = RFQ_STATE.rfqs.find((r) => Number(r.id) === Number(rfqId));
  const selected = getSelectedMatches();
  if (!rfq || selected.length === 0) { mcShowToast('Select at least one officer first.', 'amber'); return; }
  mcOpenModal(`
    <div class="mc-card-head">
      <h3>Executive Zero-PII Principal Shortlist</h3>
      <div style="display:flex;gap:8px;">
        <button type="button" class="mc-btn mc-btn-primary mc-btn-sm" onclick="window.print()">Print / Save PDF</button>
        <button type="button" class="mc-btn mc-btn-sm" onclick="mcCloseModal()">&times;</button>
      </div>
    </div>
    <div id="printable-dossier-area" style="padding:24px;overflow-y:auto;">
      <div style="display:flex;justify-content:space-between;align-items:center;border-bottom:2px solid var(--crimson);padding-bottom:14px;margin-bottom:16px;">
        <div>
          <div class="font-display" style="font-size:17px;font-weight:800;">SEA SUNSHINE SHIPPING, INC.</div>
          <div class="font-mono-data" style="font-size:10px;color:var(--muted);">ISO 9001: 53Q19771 | UKAS 5965 | POEA-043-SB-060221-R-MLC</div>
        </div>
        <div class="font-mono-data" style="text-align:right;font-size:11px;">
          <strong style="color:var(--crimson);">${mcEscapeHtml(rfq.rfq_code)}</strong><br/>
          <span style="color:var(--muted);">Zero-PII RA 10173 Shortlist</span>
        </div>
      </div>
      <div style="font-size:12px;margin-bottom:14px;">
        <strong>Prepared For:</strong> ${mcEscapeHtml(rfq.company_name)} (${mcEscapeHtml(rfq.principal_name)})
      </div>
      <table class="mc-table" style="border:1px solid var(--hairline);">
        <thead><tr><th>Anon Code</th><th>Rank</th><th>Vessel Class</th><th>Score</th><th>PEME</th><th>Availability</th><th>Credentials</th></tr></thead>
        <tbody>
          ${selected.map((s) => `
            <tr>
              <td class="font-mono-data" style="font-weight:700;color:var(--crimson);">${mcEscapeHtml(s.anon_code)}</td>
              <td><strong>${mcEscapeHtml(s.rank_title)}</strong></td>
              <td>${mcEscapeHtml(s.vessel_class)}</td>
              <td class="font-mono-data">${s.vetting_score}/5.0</td>
              <td class="font-mono-data">${mcEscapeHtml(String(s.peme_status).toUpperCase())}</td>
              <td class="font-mono-data">${mcEscapeHtml(s.availability_window)}</td>
              <td>${mcEscapeHtml(s.certs)}</td>
            </tr>
          `).join('')}
        </tbody>
      </table>
    </div>
  `, '780px');
}

function openHandoffModal(rfqId) {
  const rfq = RFQ_STATE.rfqs.find((r) => Number(r.id) === Number(rfqId));
  const selected = getSelectedMatches();
  if (!rfq || selected.length === 0) { mcShowToast('Select at least one officer first.', 'amber'); return; }
  const lines = selected.map((s) => `- ${s.anon_code} | ${s.rank_title} (${s.vessel_class}) | Vetting: ${s.vetting_score}/5.0 | PEME: ${s.peme_status.toUpperCase()} | Ready: ${s.availability_window}`).join('\n');
  const msg = `Dear ${rfq.principal_name} (${rfq.company_name}),\n\nFollowing ${rfq.rfq_code}, Sea Sunshine Shipping Manila Operations has matched ${selected.length} ISO 9001 pre-vetted officers:\n\n${lines}\n\nAll STCW, MARINA COC/COP & medical credentials are verified >30 days. Reply to request full CVs.\n— SSSI Manila Crewing Desk (ISO 9001: 53Q19771)`;

  mcOpenModal(`
    <div class="mc-card-head">
      <h3>Geo-Smart Principal Handoff (${mcEscapeHtml(rfq.preferred_channel)})</h3>
      <button type="button" class="mc-btn mc-btn-sm" onclick="mcCloseModal()">&times;</button>
    </div>
    <div style="padding:18px;display:flex;flex-direction:column;gap:12px;">
      <div style="font-size:12px;color:var(--muted);">WeChat ID: <strong class="font-mono-data" style="color:var(--crimson);">${mcEscapeHtml(RFQ_STATE.wechatId)}</strong> &bull; Zero PII included.</div>
      <textarea id="rfq-handoff-msg" class="mc-textarea font-mono-data" rows="8">${mcEscapeHtml(msg)}</textarea>
    </div>
    <div style="padding:12px 18px;border-top:1px solid var(--hairline);background:var(--canvas);display:flex;justify-content:flex-end;gap:8px;">
      <button type="button" class="mc-btn" onclick="mcCloseModal()">Close</button>
      <button type="button" class="mc-btn mc-btn-primary" onclick="copyHandoffAndMarkContacted(${rfq.id})">Copy &amp; Mark Contacted</button>
    </div>
  `, '620px');
}

async function copyHandoffAndMarkContacted(rfqId) {
  const txt = document.getElementById('rfq-handoff-msg')?.value || '';
  await navigator.clipboard?.writeText(txt);
  await updateRfqStatus(rfqId, 'contacted');
  mcCloseModal();
  mcShowToast('Zero-PII shortlist copied and RFQ marked Contacted.');
}

function openNewRfqModal() {
  mcOpenModal(`
    <div class="mc-card-head">
      <h3>Log Manual B2B Principal RFQ</h3>
      <button type="button" class="mc-btn mc-btn-sm" onclick="mcCloseModal()">&times;</button>
    </div>
    <div style="padding:18px;display:grid;grid-template-columns:1fr 1fr;gap:10px;">
      <div><label class="mc-label">Principal Name *</label><input id="nr-principal" class="mc-input" /></div>
      <div><label class="mc-label">Company Name *</label><input id="nr-company" class="mc-input" /></div>
      <div><label class="mc-label">Country / Region</label><input id="nr-region" class="mc-input" placeholder="e.g., Piraeus, Greece" /></div>
      <div><label class="mc-label">Fleet Size</label><input id="nr-fleet" class="mc-input" placeholder="e.g., 14 Vessels" /></div>
      <div><label class="mc-label">Vessel Class *</label><select id="nr-vessel" class="mc-select">${RFQ_STATE.vesselClasses.map((v) => `<option value="${mcEscapeHtml(v)}">${mcEscapeHtml(v)}</option>`).join('')}</select></div>
      <div><label class="mc-label">Preferred Channel</label><select id="nr-channel" class="mc-select"><option>WhatsApp Business</option><option>WeChat</option><option>Direct Email</option></select></div>
      <div style="grid-column:span 2;"><label class="mc-label">Requested Ranks *</label><input id="nr-ranks" class="mc-input" placeholder="e.g., 1x Master, 1x Chief Engineer" /></div>
      <div style="grid-column:span 2;"><label class="mc-label">Operational Notes</label><textarea id="nr-notes" class="mc-textarea" rows="2"></textarea></div>
    </div>
    <div style="padding:12px 18px;border-top:1px solid var(--hairline);background:var(--canvas);display:flex;justify-content:flex-end;gap:8px;">
      <button type="button" class="mc-btn" onclick="mcCloseModal()">Cancel</button>
      <button type="button" class="mc-btn mc-btn-primary" onclick="submitNewRfq()">Create RFQ</button>
    </div>
  `, '620px');
}

async function submitNewRfq() {
  const res = await fetch('api/match-rfq.php', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
    body: JSON.stringify({
      csrf_token: window.MC_CSRF,
      action: 'create_rfq',
      principal_name: document.getElementById('nr-principal').value.trim(),
      company_name: document.getElementById('nr-company').value.trim(),
      country_region: document.getElementById('nr-region').value.trim(),
      fleet_size: document.getElementById('nr-fleet').value.trim(),
      vessel_class: document.getElementById('nr-vessel').value,
      preferred_channel: document.getElementById('nr-channel').value,
      requested_ranks: document.getElementById('nr-ranks').value.trim(),
      notes: document.getElementById('nr-notes').value.trim(),
    })
  });
  const data = await res.json();
  if (!res.ok || !data.ok) { mcShowToast(data.error || 'Unable to create RFQ.', 'error'); return; }
  window.location.href = `rfqs.php?rfq_id=${data.rfq_id}`;
}

if (RFQ_STATE.selectedId > 0) {
  selectRfq(RFQ_STATE.selectedId);
}
</script>

<?php mc_render_footer(); ?>

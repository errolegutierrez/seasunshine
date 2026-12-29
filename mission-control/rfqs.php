<?php
declare(strict_types=1);

/**
 * Sea Sunshine Shipping, Inc. — Principal RFQs & Crew Matcher
 * Core function: manage ship principal crew requests, match ready standby officers,
 * generate principal shortlist links, and send WhatsApp/WeChat handoffs.
 * (150-Day DMW regulatory accreditation tracking lives exclusively in compliance.php.)
 */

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

mc_render_header($user, 'rfqs', 'Principal RFQs & Crew Matcher', $pendingOpsCount);
?>

<div style="display:flex;justify-content:space-between;align-items:center;gap:12px;margin-bottom:16px;flex-wrap:wrap;">
  <div>
    <div style="font-size:13px;font-weight:700;">Active Ship Principal Requests (<?= count($rfqs) ?>)</div>
    <div style="font-size:11.5px;color:var(--muted);">Select an inquiry to match ready standby officers and share anonymized shortlists.</div>
  </div>
  <button type="button" class="mc-btn mc-btn-primary" onclick="openNewRfqModal()">+ Log Principal RFQ</button>
</div>

<div class="mc-grid-12">
  <div class="mc-col-5" style="display:flex;flex-direction:column;gap:10px;">
    <?php if ($rfqs === []): ?>
      <div class="mc-card mc-card-pad" style="text-align:center;color:var(--muted);font-size:12px;">
        No principal RFQs logged yet. Inquiries submitted from the website appear here automatically.
      </div>
    <?php else: foreach ($rfqs as $r):
      $isSel = ((int) $r['id'] === $selectedRfqId);
      $createdTs = strtotime((string) $r['created_at'] . ' UTC') ?: time();
      $elapsed = max(0, time() - $createdTs);
      $mins = (int) floor($elapsed / 60);
      $slaCls = $mins >= 50 ? 'mc-badge-red' : ($mins >= 30 ? 'mc-badge-amber' : 'mc-badge-green');
    ?>
      <div class="mc-card mc-card-pad" data-rfq-card="<?= (int) $r['id'] ?>" style="cursor:pointer;<?= $isSel ? 'border-color:var(--crimson);box-shadow:0 0 0 1px var(--crimson);' : '' ?>" onclick="selectRfq(<?= (int) $r['id'] ?>)">
        <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;margin-bottom:6px;">
          <span class="font-mono-data" style="font-size:11px;font-weight:700;color:var(--muted);"><?= htmlspecialchars((string) $r['rfq_code'], ENT_QUOTES, 'UTF-8') ?></span>
          <div style="display:flex;gap:6px;align-items:center;">
            <span class="mc-badge <?= $slaCls ?>" data-sla-start="<?= (int) $createdTs ?>" data-rfq-status="<?= htmlspecialchars((string) $r['status'], ENT_QUOTES, 'UTF-8') ?>">SLA <?= $mins ?>m</span>
            <span class="mc-badge"><?= htmlspecialchars(strtoupper((string) $r['status']), ENT_QUOTES, 'UTF-8') ?></span>
          </div>
        </div>
        <div style="font-weight:800;font-size:14px;"><?= htmlspecialchars((string) $r['company_name'], ENT_QUOTES, 'UTF-8') ?></div>
        <div style="font-size:12px;color:var(--muted);margin-top:2px;">
          <?= htmlspecialchars((string) $r['principal_name'], ENT_QUOTES, 'UTF-8') ?>
          <?php if (!empty($r['fleet_size'])): ?>
            &bull; <strong style="color:var(--ink);"><?= htmlspecialchars((string) $r['fleet_size'], ENT_QUOTES, 'UTF-8') ?></strong>
          <?php endif; ?>
          <?php if (!empty($r['country_region'])): ?>
            &bull; <?= htmlspecialchars((string) $r['country_region'], ENT_QUOTES, 'UTF-8') ?>
          <?php endif; ?>
        </div>
        <div style="margin-top:8px;padding-top:8px;border-top:1px solid var(--hairline);display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:6px;font-size:12px;">
          <span style="font-weight:600;"><?= htmlspecialchars((string) $r['vessel_class'], ENT_QUOTES, 'UTF-8') ?> &mdash; <?= htmlspecialchars((string) $r['requested_ranks'], ENT_QUOTES, 'UTF-8') ?></span>
          <span class="mc-badge"><?= htmlspecialchars((string) ($r['preferred_channel'] ?? 'WhatsApp Business'), ENT_QUOTES, 'UTF-8') ?></span>
        </div>
      </div>
    <?php endforeach; endif; ?>
  </div>

  <div class="mc-col-7">
    <div id="matcher-panel" class="mc-card">
      <div class="mc-card-pad" style="text-align:center;color:var(--muted);font-size:12px;">
        Select an RFQ on the left to match ready standby officers.
      </div>
    </div>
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
  parsedRanks: { full_crew: true, items: [] },
  coverage: [],
  autoSelectedIds: [],
  filledSlots: 0,
  requestedSlots: 0,
  rankFilterOnly: false,
  shortlistRooms: [],
  selectedMatchIds: [],
  wechatId: <?= json_encode($wechatId) ?>,
  vesselClasses: <?= json_encode(MC_VESSEL_CLASSES) ?>
};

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
  document.querySelectorAll('[data-rfq-card]').forEach((el) => {
    const active = Number(el.getAttribute('data-rfq-card')) === Number(id);
    el.style.borderColor = active ? 'var(--crimson)' : '';
    el.style.boxShadow = active ? '0 0 0 1px var(--crimson)' : '';
  });
  const res = await fetch(`api/match-rfq.php?rfq_id=${id}`, { headers: { 'Accept': 'application/json' } });
  const data = await res.json();
  if (!res.ok || !data.ok) { mcShowToast(data.error || 'Failed to load matches.', 'error'); return; }
  RFQ_STATE.matches = data.matches || [];
  RFQ_STATE.parsedRanks = data.parsed_ranks || { full_crew: true, items: [] };
  RFQ_STATE.coverage = data.coverage || [];
  RFQ_STATE.autoSelectedIds = data.auto_selected_ids || [];
  RFQ_STATE.filledSlots = Number(data.filled_slots || 0);
  RFQ_STATE.requestedSlots = Number(data.requested_slots || 0);
  RFQ_STATE.selectedMatchIds = [...RFQ_STATE.autoSelectedIds];
  RFQ_STATE.rankFilterOnly = false;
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

function applyAutoInventoryMatch() {
  RFQ_STATE.selectedMatchIds = [...(RFQ_STATE.autoSelectedIds || [])];
  const rfq = RFQ_STATE.rfqs.find((r) => Number(r.id) === Number(RFQ_STATE.selectedId));
  if (rfq) renderMatcherPanel(rfq);
  mcShowToast(`Auto-matched ${RFQ_STATE.selectedMatchIds.length} standby officer(s) from inventory.`);
}

function toggleRankFilterOnly() {
  RFQ_STATE.rankFilterOnly = !RFQ_STATE.rankFilterOnly;
  const rfq = RFQ_STATE.rfqs.find((r) => Number(r.id) === Number(RFQ_STATE.selectedId));
  if (rfq) renderMatcherPanel(rfq);
}

function renderMatcherPanel(rfq) {
  const panel = document.getElementById('matcher-panel');
  if (!rfq) return;
  const allMatches = RFQ_STATE.matches || [];
  const exactRankMatches = allMatches.filter((m) => !!m.rank_matched);
  const matches = RFQ_STATE.rankFilterOnly ? exactRankMatches : allMatches;
  const coverage = RFQ_STATE.coverage || [];
  const isFullCrew = !!(RFQ_STATE.parsedRanks && RFQ_STATE.parsedRanks.full_crew);

  panel.innerHTML = `
    <div class="mc-card-head">
      <div>
        <span class="font-mono-data" style="font-size:11px;font-weight:700;color:var(--crimson);">${mcEscapeHtml(rfq.rfq_code)} &bull; ${mcEscapeHtml(rfq.vessel_class)}</span>
        <h2 style="margin:2px 0 0;font-size:16px;">${mcEscapeHtml(rfq.company_name)}</h2>
      </div>
      <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;">
        ${rfq.principal_application_id
          ? `<a href="principals.php?id=${rfq.principal_application_id}" class="mc-btn mc-btn-sm">View Onboarding Dossier &rarr;</a>`
          : `<button type="button" class="mc-btn mc-btn-sm" onclick="startPrincipalOnboarding(${rfq.id})">Start Principal Onboarding</button>`}
        <select onchange="updateRfqStatus(${rfq.id}, this.value)" class="mc-select" style="width:auto;">
          ${['new','shortlisted','contacted','closed'].map((st) => `<option value="${st}" ${rfq.status === st ? 'selected' : ''}>${st.toUpperCase()}</option>`).join('')}
        </select>
        <span class="mc-badge ${RFQ_STATE.filledSlots >= RFQ_STATE.requestedSlots && RFQ_STATE.requestedSlots > 0 ? 'mc-badge-green' : 'mc-badge-amber'}">
          Auto-Fill: ${RFQ_STATE.filledSlots}/${RFQ_STATE.requestedSlots}
        </span>
      </div>
    </div>
    <div class="mc-card-pad" style="display:flex;flex-direction:column;gap:10px;">
      <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(130px,1fr));gap:8px;padding:10px 12px;border-radius:10px;background:var(--stone);border:1px solid var(--hairline);font-size:11.5px;">
        <div><span style="display:block;color:var(--muted);font-size:10px;text-transform:uppercase;font-weight:700;">Type of Vessel</span><strong>${mcEscapeHtml(rfq.vessel_class)}</strong></div>
        <div><span style="display:block;color:var(--muted);font-size:10px;text-transform:uppercase;font-weight:700;">Fleet Size</span><strong>${mcEscapeHtml(rfq.fleet_size || 'Not specified')}</strong></div>
        <div><span style="display:block;color:var(--muted);font-size:10px;text-transform:uppercase;font-weight:700;">Delivery Method</span><strong>${mcEscapeHtml(rfq.preferred_channel || 'Direct Email')}</strong></div>
        <div><span style="display:block;color:var(--muted);font-size:10px;text-transform:uppercase;font-weight:700;">Principal</span><strong>${mcEscapeHtml(rfq.principal_name)}</strong></div>
      </div>

      <div style="display:flex;flex-wrap:wrap;align-items:center;gap:6px;font-size:11px;">
        <span style="font-weight:700;color:var(--muted);text-transform:uppercase;font-size:10px;">Inventory Coverage:</span>
        ${coverage.map((c) => {
          const cls = c.status === 'covered' ? 'mc-badge-green' : (c.status === 'partial' ? 'mc-badge-amber' : 'mc-badge-red');
          const tag = c.status === 'covered'
            ? `${c.raw} · ${c.available_count} ready`
            : (c.status === 'partial'
              ? `${c.raw} · ${c.allocated_count}/${c.requested_qty} ready`
              : `${c.raw} · 0 ready`);
          return `<span class="mc-badge ${cls}">${mcEscapeHtml(tag)}</span>`;
        }).join('')}
      </div>

      ${rfq.notes ? `<div style="font-size:12px;color:var(--muted);">${mcEscapeHtml(rfq.notes)}</div>` : ''}

      <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;flex-wrap:wrap;margin-top:2px;">
        <div style="font-size:12px;font-weight:700;">Matched Standby Inventory (${matches.length}):</div>
        <div style="display:flex;gap:6px;flex-wrap:wrap;">
          <button type="button" class="mc-btn mc-btn-sm" onclick="applyAutoInventoryMatch()">Auto-Match Inventory</button>
          ${!isFullCrew ? `
            <button type="button" class="mc-btn mc-btn-sm ${RFQ_STATE.rankFilterOnly ? 'mc-btn-primary' : ''}" onclick="toggleRankFilterOnly()">
              ${RFQ_STATE.rankFilterOnly ? 'Showing Exact Rank Matches' : `Filter Rank Matches (${exactRankMatches.length})`}
            </button>
          ` : ''}
        </div>
      </div>

      ${matches.length === 0 ? `
        <div style="padding:24px;border:1px dashed var(--hairline);border-radius:10px;text-align:center;font-size:12px;color:var(--muted);">
          No ready standby officers currently match ${mcEscapeHtml(rfq.vessel_class)}${RFQ_STATE.rankFilterOnly ? ' for the selected ranks' : ''}.
        </div>
      ` : matches.map((m) => {
        const checked = RFQ_STATE.selectedMatchIds.includes(m.id);
        return `
          <label style="display:flex;align-items:flex-start;gap:10px;padding:12px;border-radius:10px;border:1px solid ${checked ? 'var(--crimson-border)' : 'var(--hairline)'};background:${checked ? 'var(--crimson-tint)' : 'var(--canvas)'};cursor:pointer;">
            <input type="checkbox" ${checked ? 'checked' : ''} onchange="toggleMatch(${m.id})" style="margin-top:3px;" />
            <div style="flex:1;">
              <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;flex-wrap:wrap;">
                <div style="display:flex;gap:6px;align-items:center;flex-wrap:wrap;">
                  <strong class="font-mono-data" style="color:var(--crimson);">${mcEscapeHtml(m.anon_code)}</strong>
                  <span class="mc-badge">${m.fit_pct}% FIT</span>
                  ${m.rank_matched ? `<span class="mc-badge mc-badge-green">RANK MATCH${m.matched_rank_label && m.matched_rank_label !== 'Full Crew Package' ? ' · ' + mcEscapeHtml(m.matched_rank_label) : ''}</span>` : ''}
                </div>
                <span class="mc-badge">Score ${m.vetting_score}/5.0 &bull; ${mcEscapeHtml(m.availability_window)}</span>
              </div>
              <div style="font-size:12px;font-weight:700;margin-top:4px;">${mcEscapeHtml(m.rank_title)} &bull; ${mcEscapeHtml(m.vessel_class)}</div>
              <div style="font-size:11px;color:var(--muted);margin-top:2px;">${mcEscapeHtml(m.certs)} &bull; Crew Ref: ${mcEscapeHtml(m.internal_name)}</div>
            </div>
          </label>
        `;
      }).join('')}
    </div>
    <div style="padding:14px 20px;border-top:1px solid var(--hairline);background:var(--canvas);display:flex;flex-wrap:wrap;justify-content:space-between;align-items:center;gap:10px;">
      <div style="font-size:12px;color:var(--muted);">Selected: <strong class="font-mono-data">${RFQ_STATE.selectedMatchIds.length}</strong></div>
      <div style="display:flex;flex-wrap:wrap;gap:8px;">
        <button type="button" class="mc-btn mc-btn-emerald" onclick="createShortlistRoom(${rfq.id})">Create 72h Shortlist Link</button>
        <button type="button" class="mc-btn" onclick="openPrintableDossier(${rfq.id})">Print Shortlist</button>
        <button type="button" class="mc-btn" onclick="exportZeroPiiCsv(${rfq.id})">Export CSV</button>
        <button type="button" class="mc-btn mc-btn-primary" onclick="openHandoffModal(${rfq.id})">WhatsApp / WeChat Handoff</button>
      </div>
    </div>
    ${(RFQ_STATE.shortlistRooms || []).length > 0 ? `
      <div style="padding:14px 20px;border-top:1px solid var(--hairline);background:var(--surface);">
        <div style="font-size:11px;font-weight:700;text-transform:uppercase;color:var(--muted);margin-bottom:8px;">Active 72-Hour Shortlist Links</div>
        <div style="display:flex;flex-direction:column;gap:8px;">
          ${RFQ_STATE.shortlistRooms.map((rm) => {
            let fbObj = {};
            try { fbObj = JSON.parse(rm.principal_feedback_json || '{}') || {}; } catch {}
            const fbCount = Object.keys(fbObj).length;
            return `
              <div style="padding:10px 12px;border:1px solid var(--hairline);border-radius:8px;background:var(--canvas);display:flex;flex-wrap:wrap;justify-content:space-between;align-items:center;gap:8px;font-size:11px;">
                <div>
                  <span class="mc-badge" style="margin-right:6px;">Link: ${mcEscapeHtml(rm.token_preview || 'Active')}</span>
                  <span class="font-mono-data" style="font-weight:700;color:var(--crimson);">Expires: ${mcEscapeHtml(rm.expires_at)} UTC</span>
                  <span class="mc-badge ${fbCount > 0 ? 'mc-badge-green' : ''}" style="margin-left:6px;">${fbCount} Principal Pick(s)</span>
                </div>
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
  if (!res.ok || !data.ok) { mcShowToast(data.error || 'Failed to generate shortlist link.', 'error'); return; }
  const fullUrl = /^https?:\/\//i.test(data.url) ? data.url : `${window.location.origin}${data.url}`;
  await navigator.clipboard?.writeText(fullUrl).catch(() => {});
  mcOpenModal(`
    <div class="mc-card-head">
      <h3>72-Hour Principal Shortlist Link Ready</h3>
      <button type="button" class="mc-btn mc-btn-sm" onclick="mcCloseModal()">&times;</button>
    </div>
    <div style="padding:18px;font-size:12px;">
      <p style="margin:0 0 10px;color:var(--muted);">Copy and share this 72-hour shortlist room link with the Ship Principal:</p>
      <div class="font-mono-data" style="padding:10px;border:1px solid var(--hairline);border-radius:8px;background:var(--canvas);word-break:break-all;margin-bottom:10px;">${mcEscapeHtml(fullUrl)}</div>
      <div style="display:flex;gap:8px;justify-content:flex-end;">
        <button type="button" class="mc-btn" onclick="navigator.clipboard?.writeText(${JSON.stringify(fullUrl)}); mcShowToast('Copied shortlist link.');">Copy URL</button>
        <a href="${mcEscapeHtml(fullUrl)}" target="_blank" rel="noopener noreferrer" class="mc-btn mc-btn-primary">Open Room &nearr;</a>
      </div>
    </div>
  `, '580px');
  selectRfq(rfqId);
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
  mcShowToast('Downloading anonymized crew shortlist CSV...');
}

function openPrintableDossier(rfqId) {
  const rfq = RFQ_STATE.rfqs.find((r) => Number(r.id) === Number(rfqId));
  const selected = getSelectedMatches();
  if (!rfq || selected.length === 0) { mcShowToast('Select at least one officer first.', 'amber'); return; }
  mcOpenModal(`
    <div class="mc-card-head">
      <h3>Principal Crew Shortlist</h3>
      <div style="display:flex;gap:8px;">
        <button type="button" class="mc-btn mc-btn-primary mc-btn-sm" onclick="window.print()">Print / Save PDF</button>
        <button type="button" class="mc-btn mc-btn-sm" onclick="mcCloseModal()">&times;</button>
      </div>
    </div>
    <div id="printable-dossier-area" style="padding:24px;overflow-y:auto;">
      <div style="display:flex;justify-content:space-between;align-items:center;border-bottom:2px solid var(--crimson);padding-bottom:14px;margin-bottom:16px;">
        <div>
          <div class="font-display" style="font-size:17px;font-weight:800;">SEA SUNSHINE SHIPPING, INC.</div>
          <div class="font-mono-data" style="font-size:10px;color:var(--muted);">Manila Crewing Operations</div>
        </div>
        <div class="font-mono-data" style="text-align:right;font-size:11px;">
          <strong style="color:var(--crimson);">${mcEscapeHtml(rfq.rfq_code)}</strong><br/>
          <span style="color:var(--muted);">Anonymized Crew Shortlist</span>
        </div>
      </div>
      <div style="font-size:12px;margin-bottom:14px;">
        <strong>Prepared For:</strong> ${mcEscapeHtml(rfq.company_name)} (${mcEscapeHtml(rfq.principal_name)})
      </div>
      <table class="mc-table" style="border:1px solid var(--hairline);">
        <thead><tr><th>Code</th><th>Rank</th><th>Vessel Class</th><th>Score</th><th>Availability</th><th>Credentials</th></tr></thead>
        <tbody>
          ${selected.map((s) => `
            <tr>
              <td class="font-mono-data" style="font-weight:700;color:var(--crimson);">${mcEscapeHtml(s.anon_code)}</td>
              <td><strong>${mcEscapeHtml(s.rank_title)}</strong></td>
              <td>${mcEscapeHtml(s.vessel_class)}</td>
              <td class="font-mono-data">${s.vetting_score}/5.0</td>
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
  const lines = selected.map((s) => `- ${s.anon_code} | ${s.rank_title} (${s.vessel_class}) | Score: ${s.vetting_score}/5.0 | Ready: ${s.availability_window}`).join('\n');
  const msg = `Dear ${rfq.principal_name} (${rfq.company_name}),\n\nFollowing ${rfq.rfq_code}, Sea Sunshine Shipping Manila Operations has matched ${selected.length} standby officers:\n\n${lines}\n\nReply to request full crew CVs and interview scheduling.\n— SSSI Manila Crewing Desk`;

  mcOpenModal(`
    <div class="mc-card-head">
      <h3>Principal Handoff (${mcEscapeHtml(rfq.preferred_channel)})</h3>
      <button type="button" class="mc-btn mc-btn-sm" onclick="mcCloseModal()">&times;</button>
    </div>
    <div style="padding:18px;display:flex;flex-direction:column;gap:12px;">
      <div style="font-size:12px;color:var(--muted);">WeChat ID: <strong class="font-mono-data" style="color:var(--crimson);">${mcEscapeHtml(RFQ_STATE.wechatId)}</strong></div>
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
  mcShowToast('Shortlist message copied and RFQ marked Contacted.');
}

const NR_FLEET_OPTIONS = ['1–5 Vessels', '6–15 Vessels', '16–30 Vessels', '31+ Vessels', 'Other'];
const NR_RANK_CATALOG = {
  dry: ['Full Crew Package', 'Master', 'Chief Officer', '2nd Officer', '3rd Officer', 'Chief Engineer', '2nd Engineer', '3rd Engineer', 'ETO', 'Bosun / AB', 'Oiler / Fitter', 'Chief Cook', 'Other'],
  offshore: ['Full Rig Crew', 'OIM / Master', 'Chief Engineer', '2nd Engineer', 'ETO', 'Crane Operator', 'Rigger / Deck Ratings', 'Chief Cook', 'Other'],
  cruise: ['Full Crew Package', 'Master / Captain', 'Chief Officer', 'Chief Engineer', 'ETO', 'Hotel Director', 'Chief Steward', 'Galley / Cook', 'Other']
};
let nrWave = 'dry';
let nrSelectedRanks = new Map([['Full Crew Package', 1]]);
let nrOtherRankOn = false;

function nrWaveKey(vessel) {
  if (vessel === 'Offshore Rig') return 'offshore';
  if (vessel === 'Cruise Ship' || vessel === 'Private Yacht') return 'cruise';
  return 'dry';
}
function nrIsFull(label) { return label === 'Full Crew Package' || label === 'Full Rig Crew'; }

function nrSerializeRanks() {
  const parts = [];
  nrSelectedRanks.forEach((qty, label) => {
    parts.push(nrIsFull(label) ? label : `${qty}x ${label}`);
  });
  if (nrOtherRankOn) {
    const custom = (document.getElementById('nr-ranks-other')?.value || '').trim();
    if (custom) parts.push(custom);
  }
  return parts.join(', ');
}

let nrPreviewTimer = null;
function nrScheduleInventoryPreview() {
  if (nrPreviewTimer) clearTimeout(nrPreviewTimer);
  nrPreviewTimer = setTimeout(nrFetchInventoryPreview, 140);
}

async function nrFetchInventoryPreview() {
  const box = document.getElementById('nr-live-inventory');
  if (!box) return;
  const vessel = (document.getElementById('nr-vessel')?.value || 'Bulk Carrier').trim();
  const ranks = nrSerializeRanks();
  if (!ranks) {
    box.innerHTML = '<div style="font-size:11.5px;color:var(--muted);">Select at least one rank to preview standby inventory matches.</div>';
    return;
  }

  try {
    const url = `api/match-rfq.php?action=preview_matches&vessel_class=${encodeURIComponent(vessel)}&requested_ranks=${encodeURIComponent(ranks)}`;
    const res = await fetch(url, { headers: { 'Accept': 'application/json' } });
    const data = await res.json();
    if (!res.ok || !data.ok) {
      box.innerHTML = '<div style="font-size:11.5px;color:var(--crimson);">Unable to query live standby inventory.</div>';
      return;
    }

    const cov = data.coverage || [];
    const allM = data.matches || [];
    const autoIds = new Set(data.auto_selected_ids || []);
    const autoCrew = allM.filter((m) => autoIds.has(m.id));
    const filled = Number(data.filled_slots || 0);
    const needed = Number(data.requested_slots || 0);
    const badgeCls = filled >= needed && needed > 0 ? 'mc-badge-green' : (filled > 0 ? 'mc-badge-amber' : 'mc-badge-red');

    box.innerHTML = `
      <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;flex-wrap:wrap;margin-bottom:8px;">
        <div style="font-size:11px;font-weight:800;text-transform:uppercase;letter-spacing:0.05em;color:var(--ink);">Live Standby Inventory Match</div>
        <span class="mc-badge ${badgeCls}">${filled}/${needed} Auto-Matched &bull; ${allM.length} in Wave</span>
      </div>
      <div style="display:flex;flex-wrap:wrap;gap:6px;margin-bottom:${autoCrew.length > 0 ? '8px' : '0'};">
        ${cov.map((c) => {
          const cls = c.status === 'covered' ? 'mc-badge-green' : (c.status === 'partial' ? 'mc-badge-amber' : 'mc-badge-red');
          const txt = c.status === 'covered'
            ? `${c.raw} ✓ (${c.available_count} ready)`
            : (c.status === 'partial'
              ? `${c.raw} · ${c.allocated_count}/${c.requested_qty} ready`
              : `${c.raw} · 0 ready`);
          return `<span class="mc-badge ${cls}">${mcEscapeHtml(txt)}</span>`;
        }).join('')}
      </div>
      ${autoCrew.length > 0 ? `
        <div style="display:flex;flex-direction:column;gap:5px;">
          ${autoCrew.slice(0, 5).map((m) => `
            <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;padding:6px 9px;border-radius:7px;background:var(--surface);border:1px solid var(--hairline);font-size:11px;">
              <div>
                <strong class="font-mono-data" style="color:var(--crimson);">${mcEscapeHtml(m.anon_code)}</strong>
                <span style="font-weight:700;margin-left:6px;">${mcEscapeHtml(m.rank_title)}</span>
                <span style="color:var(--muted);">(${mcEscapeHtml(m.vessel_class)})</span>
              </div>
              <span class="mc-badge mc-badge-green">${m.fit_pct}% FIT &bull; ${mcEscapeHtml(m.availability_window)}</span>
            </div>
          `).join('')}
        </div>
      ` : '<div style="font-size:11.5px;color:var(--muted);">No exact standby officers currently available for this combination.</div>'}
    `;
  } catch {
    box.innerHTML = '<div style="font-size:11.5px;color:var(--muted);">Live inventory preview unavailable.</div>';
  }
}

function nrSyncRanksPreview() {
  const txt = nrSerializeRanks();
  const prev = document.getElementById('nr-ranks-preview');
  const hid = document.getElementById('nr-ranks');
  if (prev) prev.textContent = txt || 'Select at least 1 rank';
  if (hid) hid.value = txt;
  nrScheduleInventoryPreview();
}

function nrToggleRank(label) {
  if (label === 'Other') {
    nrOtherRankOn = !nrOtherRankOn;
    if (nrOtherRankOn) {
      nrSelectedRanks.forEach((_q, k) => { if (nrIsFull(k)) nrSelectedRanks.delete(k); });
    } else {
      const inp = document.getElementById('nr-ranks-other');
      if (inp) inp.value = '';
    }
    nrRenderRanks(nrOtherRankOn);
    return;
  }
  const active = (nrSelectedRanks.get(label) || 0) > 0;
  if (nrIsFull(label)) {
    if (active) nrSelectedRanks.delete(label);
    else {
      nrSelectedRanks.clear();
      nrOtherRankOn = false;
      const inp = document.getElementById('nr-ranks-other');
      if (inp) inp.value = '';
      nrSelectedRanks.set(label, 1);
    }
  } else if (active) {
    nrSelectedRanks.delete(label);
  } else {
    nrSelectedRanks.forEach((_q, k) => { if (nrIsFull(k)) nrSelectedRanks.delete(k); });
    nrSelectedRanks.set(label, 1);
  }
  nrRenderRanks(false);
}

function nrStepRank(label, delta) {
  const next = (nrSelectedRanks.get(label) || 1) + delta;
  if (next <= 0) nrSelectedRanks.delete(label);
  else nrSelectedRanks.set(label, Math.min(20, next));
  nrRenderRanks(false);
}

function nrRenderRanks(focusOther = false) {
  const wrap = document.getElementById('nr-ranks-chips');
  if (!wrap) return;
  const catalog = NR_RANK_CATALOG[nrWave] || NR_RANK_CATALOG.dry;
  wrap.innerHTML = catalog.map((label) => {
    if (label === 'Other') {
      return `<button type="button" class="mc-btn ${nrOtherRankOn ? 'mc-btn-primary ' : ''}mc-btn-sm" onclick="nrToggleRank('Other')">Other</button>`;
    }
    const qty = nrSelectedRanks.get(label) || 0;
    if (nrIsFull(label) || qty === 0) {
      return `<button type="button" class="mc-btn ${qty > 0 ? 'mc-btn-primary ' : ''}mc-btn-sm" onclick="nrToggleRank(${JSON.stringify(label)})">${mcEscapeHtml(label)}</button>`;
    }
    return `
      <span style="display:inline-flex;align-items:center;gap:5px;padding:3px 6px 3px 10px;border-radius:8px;background:var(--crimson);color:#fff;font-size:11px;font-weight:700;">
        <button type="button" onclick="nrToggleRank(${JSON.stringify(label)})" style="border:none;background:none;color:#fff;font-weight:700;font-size:11px;cursor:pointer;padding:0;">${mcEscapeHtml(label)}</button>
        <button type="button" onclick="nrStepRank(${JSON.stringify(label)}, -1)" style="width:20px;height:20px;border:none;border-radius:5px;background:rgba(255,255,255,0.18);color:#fff;font-weight:700;cursor:pointer;line-height:1;">&minus;</button>
        <span class="font-mono-data" style="min-width:14px;text-align:center;">${qty}</span>
        <button type="button" onclick="nrStepRank(${JSON.stringify(label)}, 1)" style="width:20px;height:20px;border:none;border-radius:5px;background:rgba(255,255,255,0.18);color:#fff;font-weight:700;cursor:pointer;line-height:1;">+</button>
      </span>
    `;
  }).join('');

  const otherWrap = document.getElementById('nr-ranks-other-wrap');
  const otherInp = document.getElementById('nr-ranks-other');
  if (otherWrap) otherWrap.style.display = nrOtherRankOn ? 'block' : 'none';
  if (otherInp && nrOtherRankOn && focusOther) otherInp.focus();
  nrSyncRanksPreview();
}

function selectNrChip(group, value) {
  document.querySelectorAll(`[data-nr-group="${group}"]`).forEach((btn) => {
    const active = btn.getAttribute('data-nr-val') === value;
    btn.className = active ? 'mc-btn mc-btn-primary mc-btn-sm' : 'mc-btn mc-btn-sm';
  });
  if (group === 'vessel') {
    document.getElementById('nr-vessel').value = value;
    const nextWave = nrWaveKey(value);
    if (nextWave !== nrWave) {
      nrWave = nextWave;
      const cat = NR_RANK_CATALOG[nrWave] || NR_RANK_CATALOG.dry;
      const kept = new Map();
      nrSelectedRanks.forEach((q, k) => { if (cat.includes(k)) kept.set(k, q); });
      nrSelectedRanks = kept.size > 0 ? kept : (nrOtherRankOn ? new Map() : new Map([[cat[0], 1]]));
      nrRenderRanks(false);
    } else {
      nrScheduleInventoryPreview();
    }
  } else if (group === 'fleet') {
    const isOther = value === 'Other';
    document.getElementById('nr-fleet').value = isOther ? '' : value;
    const otherWrap = document.getElementById('nr-fleet-other-wrap');
    const otherInp = document.getElementById('nr-fleet-other');
    if (otherWrap) otherWrap.style.display = isOther ? 'block' : 'none';
    if (otherInp) {
      if (isOther) otherInp.focus();
      else otherInp.value = '';
    }
  }
}

function openNewRfqModal() {
  nrWave = nrWaveKey(RFQ_STATE.vesselClasses[0] || 'Bulk Carrier');
  nrSelectedRanks = new Map([[(NR_RANK_CATALOG[nrWave] || NR_RANK_CATALOG.dry)[0], 1]]);
  nrOtherRankOn = false;

  mcOpenModal(`
    <div class="mc-card-head">
      <h3>Log Principal RFQ</h3>
      <button type="button" class="mc-btn mc-btn-sm" onclick="mcCloseModal()">&times;</button>
    </div>
    <div style="padding:18px;display:grid;grid-template-columns:1fr 1fr;gap:12px;overflow-y:auto;">
      <div><label class="mc-label">Principal Name *</label><input id="nr-principal" class="mc-input" placeholder="e.g., Fleet Manager" /></div>
      <div><label class="mc-label">Company Name *</label><input id="nr-company" class="mc-input" placeholder="e.g., Ship Management Co." /></div>
      <div><label class="mc-label">Corporate Email</label><input id="nr-email" type="email" class="mc-input" placeholder="crewing@shipmanagement.com" /></div>
      <div><label class="mc-label">Contact Number</label><input id="nr-phone" type="tel" class="mc-input" placeholder="e.g., +30 210 123 4567" /></div>
      <div style="grid-column:span 2;">
        <label class="mc-label">Type of Vessel *</label>
        <input id="nr-vessel" type="hidden" value="${mcEscapeHtml(RFQ_STATE.vesselClasses[0] || 'Bulk Carrier')}" />
        <div style="display:flex;flex-wrap:wrap;gap:6px;">
          ${RFQ_STATE.vesselClasses.map((v, i) => `<button type="button" data-nr-group="vessel" data-nr-val="${mcEscapeHtml(v)}" class="mc-btn ${i === 0 ? 'mc-btn-primary ' : ''}mc-btn-sm" onclick="selectNrChip('vessel', ${JSON.stringify(v)})">${mcEscapeHtml(v)}</button>`).join('')}
        </div>
      </div>
      <div style="grid-column:span 2;">
        <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;margin-bottom:4px;">
          <label class="mc-label" style="margin:0;">Requested Ranks (Multi-Select &amp; Qty) *</label>
          <span id="nr-ranks-preview" class="font-mono-data" style="font-size:10px;font-weight:700;color:var(--crimson);">Full Crew Package</span>
        </div>
        <input id="nr-ranks" type="hidden" value="Full Crew Package" />
        <div id="nr-ranks-chips" style="display:flex;flex-wrap:wrap;gap:6px;"></div>
        <div id="nr-ranks-other-wrap" style="display:none;margin-top:8px;">
          <input id="nr-ranks-other" class="mc-input" maxlength="160" placeholder="Specify additional ranks (e.g., 2x Welder, 1x Messman)" oninput="nrSyncRanksPreview()" />
        </div>
      </div>
      <div id="nr-live-inventory" style="grid-column:span 2;padding:12px;border-radius:10px;background:var(--canvas);border:1px solid var(--hairline);">
        <div style="font-size:11.5px;color:var(--muted);">Checking standby inventory...</div>
      </div>
      <div style="grid-column:span 2;">
        <label class="mc-label">Fleet Size *</label>
        <input id="nr-fleet" type="hidden" value="1–5 Vessels" />
        <div style="display:flex;flex-wrap:wrap;gap:6px;">
          ${NR_FLEET_OPTIONS.map((opt, i) => `<button type="button" data-nr-group="fleet" data-nr-val="${mcEscapeHtml(opt)}" class="mc-btn ${i === 0 ? 'mc-btn-primary ' : ''}mc-btn-sm" onclick="selectNrChip('fleet', ${JSON.stringify(opt)})">${mcEscapeHtml(opt)}</button>`).join('')}
        </div>
        <div id="nr-fleet-other-wrap" style="display:none;margin-top:8px;">
          <input id="nr-fleet-other" class="mc-input" maxlength="64" placeholder="Specify fleet size (e.g., 45 vessels)" />
        </div>
      </div>
      <div><label class="mc-label">Country / Region</label><input id="nr-region" class="mc-input" placeholder="e.g., Piraeus, Greece" /></div>
      <div><label class="mc-label">Delivery Method</label><select id="nr-channel" class="mc-select"><option value="Direct Email" selected>Direct Email</option><option value="WhatsApp Business">WhatsApp Business</option><option value="WeChat">WeChat</option></select></div>
      <div style="grid-column:span 2;"><label class="mc-label">Operational Notes</label><textarea id="nr-notes" class="mc-textarea" rows="2"></textarea></div>
    </div>
    <div style="padding:12px 18px;border-top:1px solid var(--hairline);background:var(--canvas);display:flex;justify-content:flex-end;gap:8px;">
      <button type="button" class="mc-btn" onclick="mcCloseModal()">Cancel</button>
      <button type="button" class="mc-btn mc-btn-primary" onclick="submitNewRfq()">Create RFQ</button>
    </div>
  `, '680px');
  nrRenderRanks(false);
}

async function submitNewRfq() {
  const otherWrap = document.getElementById('nr-fleet-other-wrap');
  const isOther = otherWrap && otherWrap.style.display !== 'none';
  const fleetSizeVal = isOther
    ? (document.getElementById('nr-fleet-other')?.value || '').trim()
    : (document.getElementById('nr-fleet')?.value || '').trim();
  const ranksVal = nrSerializeRanks();
  if (!ranksVal) { mcShowToast('Select at least one requested rank.', 'error'); return; }
  const res = await fetch('api/match-rfq.php', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
    body: JSON.stringify({
      csrf_token: window.MC_CSRF,
      action: 'create_rfq',
      principal_name: document.getElementById('nr-principal').value.trim(),
      company_name: document.getElementById('nr-company').value.trim(),
      email: document.getElementById('nr-email').value.trim(),
      contact_number: document.getElementById('nr-phone').value.trim(),
      country_region: document.getElementById('nr-region').value.trim(),
      fleet_size: fleetSizeVal,
      vessel_class: document.getElementById('nr-vessel').value,
      preferred_channel: document.getElementById('nr-channel').value,
      requested_ranks: ranksVal,
      notes: document.getElementById('nr-notes').value.trim(),
    })
  });
  const data = await res.json();
  if (!res.ok || !data.ok) { mcShowToast(data.error || 'Unable to create RFQ.', 'error'); return; }
  window.location.href = `rfqs.php?rfq_id=${data.rfq_id}`;
}

async function startPrincipalOnboarding(rfqId) {
  const res = await fetch('api/principals.php', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
    body: JSON.stringify({ csrf_token: window.MC_CSRF, action: 'create_invite', rfq_id: rfqId })
  });
  const data = await res.json();
  if (!res.ok || !data.ok) { mcShowToast(data.error || 'Could not start principal onboarding.', 'error'); return; }
  const rfq = RFQ_STATE.rfqs.find((r) => Number(r.id) === Number(rfqId));
  if (rfq && data.principal) {
    rfq.principal_application_id = data.principal.id;
    renderMatcherPanel(rfq);
  }
  if (data.already_linked) {
    window.location.href = `principals.php?id=${data.principal.id}`;
    return;
  }
  const url = data.portal_url || '';
  await navigator.clipboard?.writeText(url).catch(() => {});
  mcOpenModal(`
    <div class="mc-card-head">
      <h3>Principal Onboarding Link Created</h3>
      <button type="button" class="mc-btn mc-btn-sm" onclick="mcCloseModal()">&times;</button>
    </div>
    <div style="padding:18px;font-size:12px;">
      <p style="margin:0 0 10px;color:var(--muted);">Share this private 30-day onboarding link with the Ship Principal so they can upload SPA, Manning Agreement, Registry, Safe Manning, Wage Scale, and MLC certificates:</p>
      <div class="font-mono-data" style="padding:10px;border:1px solid var(--hairline);border-radius:8px;background:var(--canvas);word-break:break-all;margin-bottom:12px;">${mcEscapeHtml(url)}</div>
      <div style="display:flex;justify-content:space-between;gap:8px;flex-wrap:wrap;">
        <a href="principals.php?id=${data.principal.id}" class="mc-btn">Open Due Diligence Dossier &rarr;</a>
        <button type="button" class="mc-btn mc-btn-primary" onclick="navigator.clipboard?.writeText(${JSON.stringify(url)});mcShowToast('Copied!')">Copy Link</button>
      </div>
    </div>
  `, '580px');
}

if (RFQ_STATE.selectedId > 0) {
  selectRfq(RFQ_STATE.selectedId);
}
</script>

<?php mc_render_footer(); ?>

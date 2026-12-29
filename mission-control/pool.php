<?php
declare(strict_types=1);

/**
 * Sea Sunshine Shipping, Inc. — Seafarer Standby Pool
 * Core function: browse, filter, and advance approved crew across vessel classes, ranks, and mobilization stages.
 * Compliance-specific medical audits and document expiry radars live in compliance.php.
 */

require_once __DIR__ . '/_auth.php';
require_once __DIR__ . '/_helpers.php';
require_once __DIR__ . '/_layout.php';

$user = require_permission('pool.view', false);
$config = sssi_load_config();
$pdo = sssi_db($config);
$perms = is_array($user['permissions'] ?? null) ? $user['permissions'] : [];
$can = static fn (string $k): bool => in_array($k, $perms, true);

$pendingOpsCount = $can('intake.review_approve') ? mc_count_pending_intake($pdo) : 0;

$stmt = $pdo->query("SELECT * FROM seafarers WHERE approval_status = 'approved' ORDER BY updated_at DESC, id DESC");
$rows = [];
foreach ($stmt->fetchAll() as $row) {
    $row = mc_decrypt_seafarer_row($row, $config);
    $row['id'] = (int) $row['id'];
    $row['vetting_score'] = (float) ($row['vetting_score'] ?? 0);
    $row['expiry_summary'] = mc_seafarer_expiry_summary($row);
    $row['matrix_eligible'] = mc_is_public_matrix_eligible($row);
    $rows[] = $row;
}

$initialStageFilter = (string) ($_GET['stage'] ?? 'All');
$initialOpenId = (int) ($_GET['open'] ?? 0);

$stageDisplay = [
    'intake' => 'New Intake',
    'doc_audit' => 'Document Check',
    'interview' => 'Technical & English',
    'medical' => 'Medical Clearance',
    'standby' => 'Ready to Deploy',
];
$allStageDisplay = array_merge($stageDisplay, [
    'deployed' => 'Onboard / Deployed',
    'archived' => 'Archived',
]);

mc_render_header($user, 'pool', 'Seafarer Standby Pool', $pendingOpsCount);
?>

<div style="display:flex;flex-wrap:wrap;justify-content:space-between;align-items:center;gap:12px;margin-bottom:14px;">
  <div style="display:inline-flex;background:var(--surface);border:1px solid var(--hairline);border-radius:10px;padding:4px;gap:4px;">
    <button type="button" id="btn-mode-table" class="mc-btn mc-btn-sm" onclick="setPoolViewMode('table')" style="background:var(--ink);color:#fff;border-color:var(--ink);">Roster Table</button>
    <button type="button" id="btn-mode-kanban" class="mc-btn mc-btn-sm" onclick="setPoolViewMode('kanban')">Pipeline Board</button>
  </div>
  <div style="display:flex;flex-wrap:wrap;gap:8px;">
    <?php if ($can('pool.bulk_import')): ?>
      <button type="button" class="mc-btn" onclick="openCsvImportModal()">Import Crew CSV</button>
    <?php endif; ?>
    <?php if ($can('pool.edit_vetting')): ?>
      <button type="button" class="mc-btn mc-btn-primary" onclick="openAddSeafarerModal()">+ Add Seafarer</button>
    <?php endif; ?>
  </div>
</div>

<!-- Roster Filters -->
<div class="mc-card mc-card-pad" style="margin-bottom:18px;">
  <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(175px,1fr));gap:10px;margin-bottom:10px;">
    <input id="f-search" type="text" class="mc-input" placeholder="Search Name, Ref ID, Code, Rank..." oninput="renderPool()" />
    <select id="f-vessel" class="mc-select" onchange="renderPool()">
      <option value="All">All Vessel Classes</option>
      <?php foreach (MC_VESSEL_CLASSES as $vc): ?>
        <option value="<?= htmlspecialchars($vc, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($vc, ENT_QUOTES, 'UTF-8') ?></option>
      <?php endforeach; ?>
    </select>
    <select id="f-dept" class="mc-select" onchange="renderPool()">
      <option value="All">All Departments</option>
      <?php foreach (MC_DEPARTMENTS as $dept): ?>
        <option value="<?= htmlspecialchars($dept, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($dept, ENT_QUOTES, 'UTF-8') ?></option>
      <?php endforeach; ?>
    </select>
    <select id="f-stage" class="mc-select" onchange="renderPool()">
      <option value="All">All Pipeline Stages</option>
      <?php foreach ($allStageDisplay as $stKey => $stLabel): ?>
        <option value="<?= htmlspecialchars($stKey, ENT_QUOTES, 'UTF-8') ?>" <?= $initialStageFilter === $stKey ? 'selected' : '' ?>><?= htmlspecialchars($stLabel, ENT_QUOTES, 'UTF-8') ?></option>
      <?php endforeach; ?>
    </select>
    <select id="f-avail" class="mc-select" onchange="renderPool()">
      <option value="All">All Availability</option>
      <?php foreach (MC_AVAILABILITY_WINDOWS as $aw): ?>
        <option value="<?= htmlspecialchars($aw, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($aw, ENT_QUOTES, 'UTF-8') ?></option>
      <?php endforeach; ?>
    </select>
  </div>
  <div id="pool-count-label" class="font-mono-data" style="font-size:11px;color:var(--muted);"></div>
</div>

<div id="pool-container"></div>

<script>
const POOL_STATE = {
  mode: 'table',
  seafarers: <?= json_encode($rows, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?>,
  canEdit: <?= json_encode($can('pool.edit_vetting')) ?>,
  canDownloadCv: <?= json_encode($can('pool.download_cv')) ?>,
  canBulkImport: <?= json_encode($can('pool.bulk_import')) ?>,
  stages: <?= json_encode($stageDisplay) ?>,
  allStages: <?= json_encode($allStageDisplay) ?>,
  vesselClasses: <?= json_encode(MC_VESSEL_CLASSES) ?>,
  departments: <?= json_encode(MC_DEPARTMENTS) ?>,
  docFields: {
    passport_expiry: 'Passport Expiry',
    sirb_expiry: 'SIRB (Seaman Book)',
    coc_cop_expiry: 'COC / COP Certificate',
    visa_us_expiry: 'US C1/D Visa',
    visa_schengen_expiry: 'Schengen Visa',
    medical_expiry: 'Medical Certificate',
    opito_bosiet_expiry: 'OPITO / BOSIET'
  }
};

const PROHIBITED_B64 = ['dGFua2Vy', 'cHVtcG1hbg==', 'b2lsL2NoZW0=', 'dmxjYw=='];
function hasProhibitedFleetTerm(text) {
  const lower = String(text || '').toLowerCase();
  return PROHIBITED_B64.some((b64) => lower.includes(atob(b64)));
}

function setPoolViewMode(mode) {
  POOL_STATE.mode = mode;
  document.getElementById('btn-mode-table').style.background = mode === 'table' ? 'var(--ink)' : 'var(--surface)';
  document.getElementById('btn-mode-table').style.color = mode === 'table' ? '#fff' : 'var(--ink)';
  document.getElementById('btn-mode-kanban').style.background = mode === 'kanban' ? 'var(--ink)' : 'var(--surface)';
  document.getElementById('btn-mode-kanban').style.color = mode === 'kanban' ? '#fff' : 'var(--ink)';
  renderPool();
}

function getFilteredPool() {
  const q = (document.getElementById('f-search').value || '').toLowerCase().trim();
  const vessel = document.getElementById('f-vessel').value;
  const dept = document.getElementById('f-dept').value;
  const stage = document.getElementById('f-stage').value;
  const avail = document.getElementById('f-avail').value;

  return POOL_STATE.seafarers.filter((sf) => {
    if (vessel !== 'All' && sf.vessel_class !== vessel) return false;
    if (dept !== 'All' && sf.department !== dept) return false;
    if (stage !== 'All' && sf.vetting_stage !== stage) return false;
    if (avail !== 'All' && sf.availability_window !== avail) return false;
    if (q) {
      const hay = `${sf.full_name} ${sf.ref_id} ${sf.anon_code || ''} ${sf.rank_title} ${sf.vessel_class} ${sf.passport_no || ''} ${sf.sirb_no || ''}`.toLowerCase();
      if (!hay.includes(q)) return false;
    }
    return true;
  });
}

function renderPool() {
  const filtered = getFilteredPool();
  document.getElementById('pool-count-label').textContent = `Showing ${filtered.length} of ${POOL_STATE.seafarers.length} crew members`;
  const container = document.getElementById('pool-container');

  if (POOL_STATE.mode === 'kanban') {
    const stageKeys = Object.keys(POOL_STATE.stages);
    container.innerHTML = `<div class="mc-kanban">` + stageKeys.map((stKey, idx) => {
      const items = filtered.filter((s) => s.vetting_stage === stKey);
      return `
        <div class="mc-kanban-col">
          <div style="display:flex;justify-content:space-between;align-items:center;padding:2px 4px;">
            <strong style="font-size:12px;">${mcEscapeHtml(POOL_STATE.stages[stKey])}</strong>
            <span class="mc-badge">${items.length}</span>
          </div>
          ${items.map((sf) => `
            <div class="mc-kanban-card" onclick="openSeafarerDossier(${sf.id})">
              <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:4px;">
                <span class="font-mono-data" style="font-size:10px;color:var(--muted);">${mcEscapeHtml(sf.anon_code || sf.ref_id)}</span>
                <span class="font-mono-data" style="font-size:10px;font-weight:700;color:var(--ink);">${mcEscapeHtml(sf.availability_window)}</span>
              </div>
              <div style="font-weight:700;font-size:12px;">${mcEscapeHtml(sf.full_name)}</div>
              <div style="font-size:11px;color:var(--muted);margin-top:2px;">${mcEscapeHtml(sf.rank_title)} &bull; ${mcEscapeHtml(sf.vessel_class)}</div>
              ${(POOL_STATE.canEdit && idx < stageKeys.length - 1) ? `
                <button type="button" class="mc-btn mc-btn-sm" style="width:100%;margin-top:8px;" onclick="event.stopPropagation(); advanceSeafarer(${sf.id})">
                  Move to ${mcEscapeHtml(POOL_STATE.stages[stageKeys[idx + 1]])} &rarr;
                </button>
              ` : (stKey === 'standby' ? `
                <div class="font-mono-data" style="font-size:10px;font-weight:700;margin-top:8px;color:${sf.matrix_eligible ? 'var(--emerald)' : 'var(--muted)'};">
                  ${sf.matrix_eligible ? '&#10003; READY FOR DEPLOYMENT' : 'DOCS RENEWAL NEEDED'}
                </div>
              ` : '')}
            </div>
          `).join('')}
        </div>
      `;
    }).join('') + `</div>`;
    return;
  }

  container.innerHTML = `
    <div class="mc-card">
      <div class="mc-table-wrap">
        <table class="mc-table">
          <thead>
            <tr>
              <th>Ref ID / Code</th>
              <th>Seafarer &amp; Rank</th>
              <th>Vessel Class</th>
              <th>Pipeline Stage</th>
              <th>Vetting Score</th>
              <th>Availability</th>
              <th style="text-align:right;">Profile</th>
            </tr>
          </thead>
          <tbody>
            ${filtered.length === 0 ? `<tr><td colspan="7" style="text-align:center;padding:30px;color:var(--muted);">No seafarers match your current filters.</td></tr>` : filtered.map((sf) => `
              <tr style="cursor:pointer;" onclick="openSeafarerDossier(${sf.id})">
                <td class="font-mono-data">
                  <div style="font-weight:700;">${mcEscapeHtml(sf.ref_id)}</div>
                  <div style="font-size:10px;color:${sf.matrix_eligible ? 'var(--emerald)' : 'var(--muted)'};">${mcEscapeHtml(sf.anon_code || 'Unassigned')}</div>
                </td>
                <td>
                  <div style="font-weight:700;">${mcEscapeHtml(sf.full_name)}</div>
                  <div style="font-size:11px;color:var(--muted);">${mcEscapeHtml(sf.rank_title)} &bull; ${mcEscapeHtml(sf.department)}</div>
                </td>
                <td style="font-weight:600;">${mcEscapeHtml(sf.vessel_class)}</td>
                <td><span class="mc-badge ${sf.vetting_stage === 'standby' ? 'mc-badge-green' : ''}">${mcEscapeHtml(POOL_STATE.allStages[sf.vetting_stage] || sf.vetting_stage)}</span></td>
                <td class="font-mono-data" style="font-weight:700;">${Number(sf.vetting_score || 0).toFixed(1)} / 5.0</td>
                <td class="font-mono-data">${mcEscapeHtml(sf.availability_window)}</td>
                <td style="text-align:right;">
                  <button type="button" class="mc-btn mc-btn-sm" onclick="event.stopPropagation(); openSeafarerDossier(${sf.id})">Open Profile</button>
                </td>
              </tr>
            `).join('')}
          </tbody>
        </table>
      </div>
    </div>
  `;
}

function upsertSeafarerInState(updated) {
  const idx = POOL_STATE.seafarers.findIndex((s) => s.id === updated.id);
  if (idx >= 0) POOL_STATE.seafarers[idx] = updated;
  else POOL_STATE.seafarers.unshift(updated);
}

async function advanceSeafarer(id) {
  const res = await fetch('api/seafarers.php', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
    body: JSON.stringify({ csrf_token: window.MC_CSRF, action: 'advance_stage', seafarer_id: id })
  });
  const data = await res.json();
  if (!res.ok || !data.ok) { mcShowToast(data.error || 'Update failed.', 'error'); return; }
  upsertSeafarerInState(data.seafarer);
  renderPool();
  mcShowToast(`Moved ${data.seafarer.full_name} to ${POOL_STATE.allStages[data.seafarer.vetting_stage] || data.seafarer.vetting_stage}.`);
}

function openSeafarerDossier(id) {
  const sf = POOL_STATE.seafarers.find((s) => s.id === id);
  if (!sf) return;
  const stageKeys = Object.keys(POOL_STATE.stages);
  const currentIdx = stageKeys.indexOf(sf.vetting_stage);
  const docs = sf.expiry_summary?.docs || {};
  const ro = POOL_STATE.canEdit ? '' : 'disabled';

  mcOpenDrawer(`
    <div style="padding:16px 20px;border-bottom:1px solid var(--hairline);background:var(--canvas);display:flex;justify-content:space-between;align-items:flex-start;gap:12px;">
      <div>
        <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
          <span class="font-mono-data" style="font-weight:700;font-size:12px;color:var(--crimson);">${mcEscapeHtml(sf.ref_id)}</span>
          <span class="mc-badge ${sf.matrix_eligible ? 'mc-badge-green' : ''}">${sf.anon_code ? mcEscapeHtml(sf.anon_code) : 'UNASSIGNED'}</span>
        </div>
        <h2 style="margin:4px 0 2px;font-size:18px;">${mcEscapeHtml(sf.full_name)}</h2>
        <div style="font-size:12px;color:var(--muted);">${mcEscapeHtml(sf.rank_title)} &bull; ${mcEscapeHtml(sf.vessel_class)} &bull; ${mcEscapeHtml(sf.availability_window)}</div>
      </div>
      <button type="button" class="mc-btn mc-btn-sm" onclick="mcCloseDrawer()">&times;</button>
    </div>

    <div style="padding:18px 20px;overflow-y:auto;flex:1;">
      <div style="margin-bottom:16px;">
        <div style="display:flex;justify-content:space-between;margin-bottom:6px;font-size:11px;font-weight:700;color:var(--muted);">
          <span>MOBILIZATION PIPELINE STAGE</span>
          <span class="font-mono-data">${mcEscapeHtml(POOL_STATE.allStages[sf.vetting_stage] || sf.vetting_stage)}</span>
        </div>
        <div style="display:grid;grid-template-columns:repeat(5,1fr);gap:6px;">
          ${stageKeys.map((k, idx) => {
            const isCur = idx === currentIdx;
            const active = idx <= currentIdx && currentIdx >= 0;
            return `
              <button type="button" ${ro} onclick="document.getElementById('d-stage').value='${k}'; saveDossier(${sf.id})"
                style="padding:7px 4px;border-radius:8px;border:1px solid ${isCur ? 'var(--crimson)' : active ? 'var(--emerald-border)' : 'var(--hairline)'};background:${isCur ? 'var(--crimson)' : active ? 'var(--emerald-bg)' : 'var(--canvas)'};color:${isCur ? '#fff' : active ? 'var(--emerald)' : 'var(--muted)'};cursor:pointer;font-size:10px;font-weight:700;">
                0${idx + 1} ${mcEscapeHtml(POOL_STATE.stages[k].split(' ')[0])}
              </button>
            `;
          }).join('')}
        </div>
      </div>

      <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;padding:12px;border-radius:10px;background:var(--stone);border:1px solid var(--hairline);font-size:12px;margin-bottom:14px;">
        <div><span style="color:var(--muted);display:block;font-size:11px;">WhatsApp / Mobile</span><strong class="font-mono-data">${mcEscapeHtml(sf.phone_whatsapp)}</strong></div>
        <div><span style="color:var(--muted);display:block;font-size:11px;">Email</span><strong>${mcEscapeHtml(sf.email)}</strong></div>
        <div><span style="color:var(--muted);display:block;font-size:11px;">Passport No.</span><input id="d-passport-no" class="mc-input" ${ro} value="${mcEscapeHtml(sf.passport_no || '')}" placeholder="Enter Passport No." /></div>
        <div><span style="color:var(--muted);display:block;font-size:11px;">SIRB No.</span><input id="d-sirb-no" class="mc-input" ${ro} value="${mcEscapeHtml(sf.sirb_no || '')}" placeholder="Enter SIRB No." /></div>
      </div>

      <div style="display:grid;grid-template-columns:1fr 1fr 1fr;gap:10px;margin-bottom:14px;">
        <div>
          <label class="mc-label">Pipeline Stage</label>
          <select id="d-stage" class="mc-select" ${ro}>
            ${Object.entries(POOL_STATE.allStages).map(([k, l]) => `<option value="${k}" ${sf.vetting_stage === k ? 'selected' : ''}>${mcEscapeHtml(l)}</option>`).join('')}
          </select>
        </div>
        <div>
          <label class="mc-label">Vetting Score (0.0–5.0)</label>
          <input id="d-score" type="number" step="0.1" min="0" max="5" class="mc-input font-mono-data" ${ro} value="${sf.vetting_score}" />
        </div>
        <div>
          <label class="mc-label">Availability</label>
          <select id="d-avail" class="mc-select" ${ro}>
            ${['Immediate', '< 14 Days', '30 Days', '60+ Days'].map((a) => `<option value="${a}" ${sf.availability_window === a ? 'selected' : ''}>${mcEscapeHtml(a)}</option>`).join('')}
          </select>
        </div>
      </div>

      <div style="margin-bottom:14px;">
        <label class="mc-label">Crewing &amp; Technical Notes</label>
        <textarea id="d-notes" class="mc-textarea" rows="2" ${ro}>${mcEscapeHtml(sf.notes || '')}</textarea>
      </div>

      <div style="margin-bottom:14px;">
        <label class="mc-label">Seafarer Credential Dates</label>
        <div class="mc-card">
          ${Object.entries(POOL_STATE.docFields).map(([col, label]) => {
            const info = docs[col] || { date: null };
            return `
              <div style="display:flex;align-items:center;justify-content:space-between;gap:10px;padding:8px 12px;border-bottom:1px solid var(--hairline);font-size:12px;">
                <span style="font-weight:600;flex:1;">${mcEscapeHtml(label)}</span>
                <input type="date" data-doc-col="${col}" value="${mcEscapeHtml(info.date || '')}" ${ro} class="mc-input font-mono-data" style="width:160px;padding:5px 8px;" />
              </div>
            `;
          }).join('')}
        </div>
      </div>

      <div style="display:flex;gap:8px;flex-wrap:wrap;">
        ${(POOL_STATE.canDownloadCv && sf.cv_filename) ? `<a href="api/download-cv.php?id=${sf.id}" target="_blank" rel="noopener noreferrer" class="mc-btn" style="flex:1;">Download CV &nearr;</a>` : `<span class="mc-badge">No Uploaded CV</span>`}
        <button type="button" class="mc-btn mc-btn-emerald" style="flex:1;" onclick="openWhatsappReminder(${sf.id})">Message via WhatsApp</button>
      </div>
    </div>

    <div style="padding:12px 20px;border-top:1px solid var(--hairline);background:var(--canvas);display:flex;justify-content:space-between;align-items:center;">
      <button type="button" class="mc-btn" onclick="mcCloseDrawer()">Close</button>
      ${POOL_STATE.canEdit ? `<button type="button" class="mc-btn mc-btn-primary" onclick="saveDossier(${sf.id})">Save Profile</button>` : ''}
    </div>
  `);
}

async function saveDossier(id) {
  const sf = POOL_STATE.seafarers.find((s) => s.id === id);
  if (!sf) return;
  const payload = {
    csrf_token: window.MC_CSRF,
    action: 'update',
    seafarer_id: id,
    vetting_stage: document.getElementById('d-stage')?.value || sf.vetting_stage,
    vetting_score: parseFloat(document.getElementById('d-score')?.value || sf.vetting_score) || 0,
    availability_window: document.getElementById('d-avail')?.value || sf.availability_window,
    passport_no: document.getElementById('d-passport-no')?.value || '',
    sirb_no: document.getElementById('d-sirb-no')?.value || '',
    notes: document.getElementById('d-notes')?.value || '',
    peme_clinic: sf.peme_clinic || '',
    peme_status: sf.peme_status || 'pending',
    peme_date: sf.peme_date || '',
    third_doctor_log: sf.third_doctor_log || '',
  };
  document.querySelectorAll('[data-doc-col]').forEach((inp) => {
    payload[inp.getAttribute('data-doc-col')] = inp.value;
  });

  if (hasProhibitedFleetTerm(payload.notes)) {
    mcShowToast('Blocked: unsupported vessel or rank term detected.', 'error');
    return;
  }

  const res = await fetch('api/seafarers.php', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
    body: JSON.stringify(payload)
  });
  const data = await res.json();
  if (!res.ok || !data.ok) { mcShowToast(data.error || 'Save failed.', 'error'); return; }
  upsertSeafarerInState(data.seafarer);
  renderPool();
  openSeafarerDossier(id);
  mcShowToast(`Saved ${data.seafarer.full_name}.`);
}

function openWhatsappReminder(id) {
  const sf = POOL_STATE.seafarers.find((s) => s.id === id);
  if (!sf) return;
  const msg = `Magandang araw ${sf.full_name} (Ref: ${sf.ref_id}). Sea Sunshine Shipping Manila Crewing Desk here. Checking in on your availability (${sf.availability_window}) for upcoming ${sf.vessel_class} deployments. Please reply with any updated documents.`;
  const digits = String(sf.phone_whatsapp || '').replace(/\D+/g, '');
  const waHref = digits ? `https://wa.me/${digits}?text=${encodeURIComponent(msg)}` : '';
  mcOpenModal(`
    <div class="mc-card-head">
      <h3>WhatsApp Crew Message</h3>
      <button type="button" class="mc-btn mc-btn-sm" onclick="mcCloseModal()">&times;</button>
    </div>
    <div style="padding:18px;display:flex;flex-direction:column;gap:10px;font-size:12px;">
      <div>Recipient: <strong class="font-mono-data">${mcEscapeHtml(sf.phone_whatsapp)}</strong> (${mcEscapeHtml(sf.full_name)})</div>
      <textarea id="wa-msg-box" class="mc-textarea" rows="5">${mcEscapeHtml(msg)}</textarea>
    </div>
    <div style="padding:12px 18px;border-top:1px solid var(--hairline);background:var(--canvas);display:flex;justify-content:flex-end;gap:8px;">
      <button type="button" class="mc-btn" onclick="navigator.clipboard?.writeText(document.getElementById('wa-msg-box').value); mcShowToast('Message copied.');">Copy Text</button>
      ${waHref ? `<a href="${waHref}" target="_blank" rel="noopener noreferrer" class="mc-btn mc-btn-emerald">Open WhatsApp &nearr;</a>` : ''}
    </div>
  `, '540px');
}

function openAddSeafarerModal() {
  mcOpenModal(`
    <div class="mc-card-head">
      <h3>Add Seafarer to Standby Pool</h3>
      <button type="button" class="mc-btn mc-btn-sm" onclick="mcCloseModal()">&times;</button>
    </div>
    <div style="padding:18px;display:flex;flex-direction:column;gap:12px;">
      <div id="add-sf-err" style="display:none;padding:10px;border-radius:8px;background:var(--crimson-tint);border:1px solid var(--crimson-border);color:var(--crimson);font-size:12px;font-weight:700;"></div>
      <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;">
        <div><label class="mc-label">Full Name *</label><input id="new-name" class="mc-input" oninput="checkAddFirewall()" /></div>
        <div><label class="mc-label">Rank *</label><input id="new-rank" class="mc-input" oninput="checkAddFirewall()" placeholder="e.g., Chief Officer" /></div>
        <div><label class="mc-label">Vessel Class *</label><select id="new-vessel" class="mc-select">${POOL_STATE.vesselClasses.map((v) => `<option value="${mcEscapeHtml(v)}">${mcEscapeHtml(v)}</option>`).join('')}</select></div>
        <div><label class="mc-label">Availability</label><select id="new-avail" class="mc-select"><option value="Immediate">Immediate</option><option value="< 14 Days">&lt; 14 Days</option><option value="30 Days">30 Days</option></select></div>
        <div><label class="mc-label">WhatsApp / Mobile</label><input id="new-phone" class="mc-input" placeholder="+63 9XX XXX XXXX" /></div>
        <div><label class="mc-label">Email</label><input id="new-email" type="email" class="mc-input" placeholder="seafarer@email.com" /></div>
        <div><label class="mc-label">Passport No.</label><input id="new-passport" class="mc-input" /></div>
        <div><label class="mc-label">SIRB No.</label><input id="new-sirb" class="mc-input" /></div>
      </div>
      <div><label class="mc-label">Crewing Notes</label><textarea id="new-notes" class="mc-textarea" rows="2" oninput="checkAddFirewall()"></textarea></div>
    </div>
    <div style="padding:12px 18px;border-top:1px solid var(--hairline);background:var(--canvas);display:flex;justify-content:flex-end;gap:8px;">
      <button type="button" class="mc-btn" onclick="mcCloseModal()">Cancel</button>
      <button type="button" id="add-sf-btn" class="mc-btn mc-btn-primary" onclick="submitAddSeafarer()">Save Seafarer</button>
    </div>
  `, '640px');
}

function checkAddFirewall() {
  const combined = `${document.getElementById('new-name')?.value || ''} ${document.getElementById('new-rank')?.value || ''} ${document.getElementById('new-notes')?.value || ''}`;
  const err = document.getElementById('add-sf-err');
  const btn = document.getElementById('add-sf-btn');
  if (hasProhibitedFleetTerm(combined)) {
    err.textContent = 'Unsupported vessel segment or rank. SSSI rosters Dry Cargo, Offshore Rigs, and Cruise/Yachts only.';
    err.style.display = 'block';
    btn.disabled = true;
    return false;
  }
  err.style.display = 'none';
  btn.disabled = false;
  return true;
}

async function submitAddSeafarer() {
  if (!checkAddFirewall()) return;
  const res = await fetch('api/seafarers.php', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
    body: JSON.stringify({
      csrf_token: window.MC_CSRF,
      action: 'create',
      full_name: document.getElementById('new-name').value.trim(),
      rank_title: document.getElementById('new-rank').value.trim(),
      vessel_class: document.getElementById('new-vessel').value,
      availability_window: document.getElementById('new-avail').value,
      phone_whatsapp: document.getElementById('new-phone').value.trim(),
      email: document.getElementById('new-email').value.trim(),
      passport_no: document.getElementById('new-passport').value.trim(),
      sirb_no: document.getElementById('new-sirb').value.trim(),
      notes: document.getElementById('new-notes').value.trim(),
    })
  });
  const data = await res.json();
  if (!res.ok || !data.ok) { mcShowToast(data.error || 'Create failed.', 'error'); return; }
  upsertSeafarerInState(data.seafarer);
  mcCloseModal();
  renderPool();
  mcShowToast(`Added ${data.seafarer.full_name} (${data.seafarer.ref_id}).`);
}

function downloadCsvTemplate() {
  const sample = 'full_name,rank_title,vessel_class,department,availability_window,phone_whatsapp,email,passport_no,sirb_no,passport_expiry,sirb_expiry,coc_cop_expiry,medical_expiry,peme_status,notes\n';
  const blob = new Blob([sample], { type: 'text/csv;charset=utf-8;' });
  const a = document.createElement('a');
  a.href = URL.createObjectURL(blob);
  a.download = 'SSSI_Standby_Pool_Import_Template.csv';
  a.click();
}

function openCsvImportModal() {
  mcOpenModal(`
    <div class="mc-card-head">
      <h3>Import Crew CSV</h3>
      <button type="button" class="mc-btn mc-btn-sm" onclick="mcCloseModal()">&times;</button>
    </div>
    <div style="padding:18px;display:flex;flex-direction:column;gap:12px;font-size:12px;">
      <p style="margin:0;color:var(--muted);">
        Upload a crew spreadsheet to add records in bulk. Duplicate Passport or SIRB numbers are skipped automatically.
      </p>
      <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;">
        <input id="csv-file-input" type="file" accept=".csv,text/csv" onchange="previewCsvFile()" class="mc-input" style="flex:1;" />
        <button type="button" class="mc-btn" onclick="downloadCsvTemplate()">Download Template</button>
      </div>
      <div id="csv-preview-box" style="max-height:180px;overflow:auto;border:1px solid var(--hairline);border-radius:8px;padding:10px;background:var(--canvas);font-family:'JetBrains Mono',monospace;font-size:11px;color:var(--muted);">Select a .csv file to preview the first 5 rows.</div>
      <div id="csv-result-box" style="display:none;padding:10px;border-radius:8px;background:var(--stone);border:1px solid var(--hairline);"></div>
    </div>
    <div style="padding:12px 18px;border-top:1px solid var(--hairline);background:var(--canvas);display:flex;justify-content:flex-end;gap:8px;">
      <button type="button" class="mc-btn" onclick="mcCloseModal()">Close</button>
      <button type="button" class="mc-btn mc-btn-primary" onclick="submitCsvImport()">Run Import</button>
    </div>
  `, '680px');
}

function previewCsvFile() {
  const file = document.getElementById('csv-file-input')?.files?.[0];
  const box = document.getElementById('csv-preview-box');
  if (!file || !box) return;
  const reader = new FileReader();
  reader.onload = () => {
    const lines = String(reader.result || '').split(/\r?\n/).filter(Boolean).slice(0, 6);
    box.textContent = lines.join('\n') || 'Empty file';
  };
  reader.readAsText(file.slice(0, 16384));
}

async function submitCsvImport() {
  const file = document.getElementById('csv-file-input')?.files?.[0];
  if (!file) { mcShowToast('Choose a .csv file first.', 'error'); return; }
  const fd = new FormData();
  fd.append('csrf_token', window.MC_CSRF);
  fd.append('csv_file', file);
  const res = await fetch('api/import-csv.php', { method: 'POST', body: fd, headers: { 'Accept': 'application/json' } });
  const data = await res.json();
  if (!res.ok || !data.ok) { mcShowToast(data.error || 'Import failed.', 'error'); return; }
  const box = document.getElementById('csv-result-box');
  box.style.display = 'block';
  box.innerHTML = `<strong>Import Complete:</strong> Imported ${data.imported} &bull; Duplicates Skipped ${data.duplicates_skipped} &bull; Rejected ${data.rejected_count}`;
  mcShowToast(`CSV import: ${data.imported} imported, ${data.duplicates_skipped} skipped.`);
  const refresh = await fetch('api/seafarers.php', { headers: { 'Accept': 'application/json' } });
  const refData = await refresh.json();
  if (refData.ok) { POOL_STATE.seafarers = refData.seafarers; renderPool(); }
}

renderPool();
<?php if ($initialOpenId > 0): ?>
openSeafarerDossier(<?= $initialOpenId ?>);
<?php endif; ?>
</script>

<?php mc_render_footer(); ?>

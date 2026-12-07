<?php
declare(strict_types=1);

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
$initialExpiryFilter = (string) ($_GET['expiry'] ?? 'All');
$initialOpenId = (int) ($_GET['open'] ?? 0);

mc_render_header($user, 'pool', 'Seafarer Standby Pool Power Tool', $pendingOpsCount);
?>

<div style="display:flex;flex-wrap:wrap;justify-content:space-between;align-items:center;gap:12px;margin-bottom:14px;">
  <div style="display:inline-flex;background:var(--surface);border:1px solid var(--hairline);border-radius:10px;padding:4px;gap:4px;">
    <button type="button" id="btn-mode-table" class="mc-btn mc-btn-sm" onclick="setPoolViewMode('table')" style="background:var(--ink);color:#fff;border-color:var(--ink);">Table View</button>
    <button type="button" id="btn-mode-kanban" class="mc-btn mc-btn-sm" onclick="setPoolViewMode('kanban')">5-Stage ISO Kanban</button>
  </div>
  <div style="display:flex;flex-wrap:wrap;gap:8px;">
    <?php if ($can('pool.bulk_import')): ?>
      <button type="button" class="mc-btn" onclick="openCsvImportModal()">Bulk CSV Importer</button>
    <?php endif; ?>
    <?php if ($can('pool.edit_vetting')): ?>
      <button type="button" class="mc-btn mc-btn-primary" onclick="openAddSeafarerModal()">+ Add Approved Seafarer</button>
    <?php endif; ?>
  </div>
</div>

<!-- Filters -->
<div class="mc-card mc-card-pad" style="margin-bottom:18px;">
  <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(175px,1fr));gap:10px;margin-bottom:10px;">
    <input id="f-search" type="text" class="mc-input" placeholder="Search Name, Ref ID, Anon Code, Rank..." oninput="renderPool()" />
    <select id="f-vessel" class="mc-select" onchange="renderPool()">
      <option value="All">All Approved Vessel Classes</option>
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
      <option value="All">All Vetting Stages</option>
      <?php foreach (MC_ALL_STAGES as $stKey => $stLabel): ?>
        <option value="<?= htmlspecialchars($stKey, ENT_QUOTES, 'UTF-8') ?>" <?= $initialStageFilter === $stKey ? 'selected' : '' ?>><?= htmlspecialchars($stLabel, ENT_QUOTES, 'UTF-8') ?></option>
      <?php endforeach; ?>
    </select>
  </div>
  <div style="display:flex;flex-wrap:wrap;justify-content:space-between;align-items:center;gap:10px;">
    <div style="display:flex;flex-wrap:wrap;align-items:center;gap:6px;">
      <span style="font-size:11px;font-weight:700;text-transform:uppercase;color:var(--muted);">Expiry Radar:</span>
      <?php foreach (['All' => 'All', 'red' => 'Red <30d', 'amber' => 'Amber 31-90d', 'green' => 'Green >90d'] as $ek => $el): ?>
        <button type="button" data-expiry-btn="<?= $ek ?>" onclick="setExpiryFilter('<?= $ek ?>')" class="mc-btn mc-btn-sm <?= $initialExpiryFilter === $ek ? 'mc-badge-dark' : '' ?>"><?= $el ?></button>
      <?php endforeach; ?>
    </div>
    <div id="pool-count-label" class="font-mono-data" style="font-size:11px;color:var(--muted);"></div>
  </div>
</div>

<div id="pool-container"></div>

<script>
const POOL_STATE = {
  mode: 'table',
  expiry: <?= json_encode($initialExpiryFilter) ?>,
  seafarers: <?= json_encode($rows, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?>,
  canEdit: <?= json_encode($can('pool.edit_vetting')) ?>,
  canDownloadCv: <?= json_encode($can('pool.download_cv')) ?>,
  canBulkImport: <?= json_encode($can('pool.bulk_import')) ?>,
  stages: <?= json_encode(MC_VETTING_STAGES) ?>,
  allStages: <?= json_encode(MC_ALL_STAGES) ?>,
  vesselClasses: <?= json_encode(MC_VESSEL_CLASSES) ?>,
  departments: <?= json_encode(MC_DEPARTMENTS) ?>,
  docFields: <?= json_encode(MC_DOC_FIELDS) ?>,
  drawerTab: 'vetting'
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

function setExpiryFilter(val) {
  POOL_STATE.expiry = val;
  document.querySelectorAll('[data-expiry-btn]').forEach((b) => {
    const active = b.getAttribute('data-expiry-btn') === val;
    b.classList.toggle('mc-badge-dark', active);
  });
  renderPool();
}

function getFilteredPool() {
  const q = (document.getElementById('f-search').value || '').toLowerCase().trim();
  const vessel = document.getElementById('f-vessel').value;
  const dept = document.getElementById('f-dept').value;
  const stage = document.getElementById('f-stage').value;

  return POOL_STATE.seafarers.filter((sf) => {
    if (vessel !== 'All' && sf.vessel_class !== vessel) return false;
    if (dept !== 'All' && sf.department !== dept) return false;
    if (stage !== 'All' && sf.vetting_stage !== stage) return false;
    if (POOL_STATE.expiry !== 'All' && (sf.expiry_summary?.status || 'none') !== POOL_STATE.expiry) return false;
    if (q) {
      const hay = `${sf.full_name} ${sf.ref_id} ${sf.anon_code || ''} ${sf.rank_title} ${sf.vessel_class} ${sf.passport_no || ''} ${sf.sirb_no || ''}`.toLowerCase();
      if (!hay.includes(q)) return false;
    }
    return true;
  });
}

function expiryBadgeHtml(exp) {
  if (!exp || exp.status === 'none') return '<span class="mc-badge">No Expiry Dates</span>';
  if (exp.status === 'red') return `<span class="mc-badge mc-badge-red">RED &bull; ${mcEscapeHtml(exp.worst_doc)} (${exp.min_days}d)</span>`;
  if (exp.status === 'amber') return `<span class="mc-badge mc-badge-amber">AMBER &bull; ${mcEscapeHtml(exp.worst_doc)} (${exp.min_days}d)</span>`;
  return '<span class="mc-badge mc-badge-green">GREEN &bull; All Valid</span>';
}

function renderPool() {
  const filtered = getFilteredPool();
  document.getElementById('pool-count-label').textContent = `Showing ${filtered.length} of ${POOL_STATE.seafarers.length} approved seafarers`;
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
          ${items.map((sf) => {
            const st = sf.expiry_summary?.status || 'none';
            const dotCls = st === 'red' ? 'mc-dot-red' : st === 'amber' ? 'mc-dot-amber' : 'mc-dot-green';
            return `
              <div class="mc-kanban-card" onclick="openSeafarerDossier(${sf.id})">
                <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:4px;">
                  <span class="font-mono-data" style="font-size:10px;color:var(--muted);">${mcEscapeHtml(sf.anon_code || sf.ref_id)}</span>
                  <span class="mc-dot ${dotCls}"></span>
                </div>
                <div style="font-weight:700;font-size:12px;">${mcEscapeHtml(sf.full_name)}</div>
                <div style="font-size:11px;color:var(--muted);margin-top:2px;">${mcEscapeHtml(sf.rank_title)} &bull; ${mcEscapeHtml(sf.vessel_class)}</div>
                ${(POOL_STATE.canEdit && idx < stageKeys.length - 1) ? `
                  <button type="button" class="mc-btn mc-btn-sm" style="width:100%;margin-top:8px;" onclick="event.stopPropagation(); advanceSeafarer(${sf.id})">
                    Advance &rarr; ${mcEscapeHtml(POOL_STATE.stages[stageKeys[idx + 1]].split(' ')[0])}
                  </button>
                ` : (stKey === 'standby' ? `
                  <div class="font-mono-data" style="font-size:10px;font-weight:700;margin-top:8px;color:${sf.matrix_eligible ? 'var(--emerald)' : 'var(--crimson)'};">
                    ${sf.matrix_eligible ? '&#10003; LIVE ON MATRIX' : '&#9888; HIDDEN (RED DOC)'}
                  </div>
                ` : '')}
              </div>
            `;
          }).join('')}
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
              <th>Ref ID / Anon</th>
              <th>Seafarer &amp; Rank</th>
              <th>Vessel Class</th>
              <th>ISO Stage</th>
              <th>Expiry Radar</th>
              <th>PEME (RA 12021)</th>
              <th>Availability</th>
              <th style="text-align:right;">Action</th>
            </tr>
          </thead>
          <tbody>
            ${filtered.length === 0 ? `<tr><td colspan="8" style="text-align:center;padding:30px;color:var(--muted);">No approved seafarers match your filters.</td></tr>` : filtered.map((sf) => `
              <tr style="cursor:pointer;" onclick="openSeafarerDossier(${sf.id})">
                <td class="font-mono-data">
                  <div style="font-weight:700;">${mcEscapeHtml(sf.ref_id)}</div>
                  <div style="font-size:10px;color:${sf.matrix_eligible ? 'var(--emerald)' : 'var(--muted)'};">${mcEscapeHtml(sf.anon_code || 'Pending Standby')}</div>
                </td>
                <td>
                  <div style="font-weight:700;">${mcEscapeHtml(sf.full_name)}</div>
                  <div style="font-size:11px;color:var(--muted);">${mcEscapeHtml(sf.rank_title)} &bull; ${mcEscapeHtml(sf.department)}</div>
                </td>
                <td style="font-weight:600;">${mcEscapeHtml(sf.vessel_class)}</td>
                <td><span class="mc-badge ${sf.vetting_stage === 'standby' ? 'mc-badge-green' : ''}">${mcEscapeHtml(POOL_STATE.allStages[sf.vetting_stage] || sf.vetting_stage)}</span></td>
                <td>${expiryBadgeHtml(sf.expiry_summary)}</td>
                <td><span class="mc-badge ${sf.peme_status === 'fit' ? 'mc-badge-green' : sf.peme_status === 'unfit' ? 'mc-badge-red' : sf.peme_status === 'third_doctor' ? 'mc-badge-amber' : ''}">${mcEscapeHtml((sf.peme_status || 'pending').toUpperCase())}</span></td>
                <td class="font-mono-data">${mcEscapeHtml(sf.availability_window)}</td>
                <td style="text-align:right;">
                  <button type="button" class="mc-btn mc-btn-sm" onclick="event.stopPropagation(); openSeafarerDossier(${sf.id})">Dossier</button>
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
  mcShowToast(`Promoted ${data.seafarer.full_name} to ${POOL_STATE.allStages[data.seafarer.vetting_stage]}.`);
}

function openSeafarerDossier(id, tab = POOL_STATE.drawerTab || 'vetting') {
  const sf = POOL_STATE.seafarers.find((s) => s.id === id);
  if (!sf) return;
  POOL_STATE.drawerTab = tab;
  const stageKeys = Object.keys(POOL_STATE.stages);
  const currentIdx = stageKeys.indexOf(sf.vetting_stage);
  const docs = sf.expiry_summary?.docs || {};
  const ro = POOL_STATE.canEdit ? '' : 'disabled';

  const vettingTabHtml = `
    <div style="margin-bottom:16px;">
      <div style="display:flex;justify-content:space-between;margin-bottom:6px;font-size:11px;font-weight:700;color:var(--muted);">
        <span>ISO 9001 VETTING STAGE</span>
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
      <div style="grid-column:span 2;display:flex;justify-content:space-between;padding-top:6px;border-top:1px solid var(--hairline);font-size:11px;">
        <span style="color:var(--muted);">RA 10173 Consent Timestamp</span>
        <strong class="font-mono-data" style="color:var(--emerald);">${mcEscapeHtml(sf.dpa_consent_at)}</strong>
      </div>
    </div>

    <div style="display:grid;grid-template-columns:1fr 1fr 1fr;gap:10px;margin-bottom:14px;">
      <div>
        <label class="mc-label">Vetting Stage</label>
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
      <label class="mc-label">Recruiter &amp; Technical Notes</label>
      <textarea id="d-notes" class="mc-textarea" rows="2" ${ro}>${mcEscapeHtml(sf.notes || '')}</textarea>
    </div>

    <div style="margin-bottom:14px;">
      <label class="mc-label">Document Expiry Radar (All 7 Tracked Credentials)</label>
      <div class="mc-card">
        ${Object.entries(POOL_STATE.docFields).map(([col, label]) => {
          const info = docs[col] || { date: null, status: 'none', days: null };
          const badge = info.status === 'red' ? `<span class="mc-badge mc-badge-red">RED (${info.days}d)</span>`
                      : info.status === 'amber' ? `<span class="mc-badge mc-badge-amber">AMBER (${info.days}d)</span>`
                      : info.status === 'green' ? `<span class="mc-badge mc-badge-green">GREEN (${info.days}d)</span>`
                      : `<span class="mc-badge">N/A</span>`;
          return `
            <div style="display:flex;align-items:center;justify-content:space-between;gap:10px;padding:8px 12px;border-bottom:1px solid var(--hairline);font-size:12px;">
              <span style="font-weight:600;flex:1;">${mcEscapeHtml(label)}</span>
              <input type="date" data-doc-col="${col}" value="${mcEscapeHtml(info.date || '')}" ${ro} class="mc-input font-mono-data" style="width:150px;padding:5px 8px;" />
              <div style="width:105px;text-align:right;">${badge}</div>
            </div>
          `;
        }).join('')}
      </div>
    </div>

    <div style="display:flex;gap:8px;flex-wrap:wrap;">
      ${(POOL_STATE.canDownloadCv && sf.cv_filename) ? `<a href="api/download-cv.php?id=${sf.id}" target="_blank" rel="noopener noreferrer" class="mc-btn" style="flex:1;">Audited Download CV &nearr;</a>` : `<span class="mc-badge">No Uploaded CV</span>`}
      <button type="button" class="mc-btn mc-btn-emerald" style="flex:1;" onclick="openWhatsappReminder(${sf.id})">1-Click WhatsApp Renewal</button>
    </div>
  `;

  const medicalTabHtml = `
    <div style="padding:14px;border-radius:10px;background:var(--stone);border:1px solid var(--hairline);margin-bottom:14px;font-size:12px;">
      <strong>RA 12021 Sec. 57 PEME &amp; Third-Doctor Referral Audit Trail</strong>
      <p style="margin:4px 0 0;color:var(--muted);">Document accredited DOH clinic clearances and third-doctor disability dispute logs for P&amp;I protection.</p>
    </div>
    <div style="display:grid;grid-template-columns:1fr 1fr;gap:12px;margin-bottom:14px;">
      <div>
        <label class="mc-label">DOH-Accredited PEME Clinic</label>
        <input id="d-peme-clinic" class="mc-input" ${ro} value="${mcEscapeHtml(sf.peme_clinic || '')}" placeholder="e.g., Maritime Medical Clinic Manila" />
      </div>
      <div>
        <label class="mc-label">PEME Fitness Status</label>
        <select id="d-peme-status" class="mc-select" ${ro}>
          ${['pending', 'fit', 'unfit', 'third_doctor'].map((st) => `<option value="${st}" ${(sf.peme_status || 'pending') === st ? 'selected' : ''}>${st.toUpperCase()}</option>`).join('')}
        </select>
      </div>
      <div style="grid-column:span 2;">
        <label class="mc-label">PEME Clearance Date</label>
        <input id="d-peme-date" type="date" class="mc-input font-mono-data" ${ro} value="${mcEscapeHtml(sf.peme_date || '')}" />
      </div>
    </div>
    <div>
      <label class="mc-label">Third-Doctor Referral &amp; Clinical Notes (RA 12021 Sec. 57)</label>
      <textarea id="d-third-doc" class="mc-textarea" rows="6" ${ro} placeholder="Record specialist referral dates, joint third-doctor findings, or medical waiver clearances...">${mcEscapeHtml(sf.third_doctor_log || '')}</textarea>
    </div>
  `;

  mcOpenDrawer(`
    <div style="padding:16px 20px;border-bottom:1px solid var(--hairline);background:var(--canvas);display:flex;justify-content:space-between;align-items:flex-start;gap:12px;">
      <div>
        <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
          <span class="font-mono-data" style="font-weight:700;font-size:12px;color:var(--crimson);">${mcEscapeHtml(sf.ref_id)}</span>
          <span class="mc-badge ${sf.matrix_eligible ? 'mc-badge-green' : ''}">${sf.anon_code ? mcEscapeHtml(sf.anon_code) + (sf.matrix_eligible ? ' · LIVE ON MATRIX' : ' · AUTO-HIDDEN') : 'PENDING STANDBY'}</span>
        </div>
        <h2 style="margin:4px 0 2px;font-size:18px;">${mcEscapeHtml(sf.full_name)}</h2>
        <div style="font-size:12px;color:var(--muted);">${mcEscapeHtml(sf.rank_title)} &bull; ${mcEscapeHtml(sf.vessel_class)} &bull; ${mcEscapeHtml(sf.availability_window)}</div>
      </div>
      <button type="button" class="mc-btn mc-btn-sm" onclick="mcCloseDrawer()">&times;</button>
    </div>
    <div class="mc-tabs">
      <button type="button" class="mc-tab-btn ${tab === 'vetting' ? 'is-active' : ''}" onclick="openSeafarerDossier(${sf.id}, 'vetting')">Vetting &amp; Expiry Radar</button>
      <button type="button" class="mc-tab-btn ${tab === 'medical' ? 'is-active' : ''}" onclick="openSeafarerDossier(${sf.id}, 'medical')">Medical Audit (RA 12021 Sec. 57)</button>
    </div>
    <div style="padding:18px 20px;overflow-y:auto;flex:1;">
      <div style="display:${tab === 'vetting' ? 'block' : 'none'};">${vettingTabHtml}</div>
      <div style="display:${tab === 'medical' ? 'block' : 'none'};">${medicalTabHtml}</div>
    </div>
    <div style="padding:12px 20px;border-top:1px solid var(--hairline);background:var(--canvas);display:flex;justify-content:space-between;align-items:center;">
      <button type="button" class="mc-btn" onclick="mcCloseDrawer()">Close</button>
      ${POOL_STATE.canEdit ? `<button type="button" class="mc-btn mc-btn-primary" onclick="saveDossier(${sf.id})">Save &amp; Sync Dossier</button>` : ''}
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
    peme_clinic: document.getElementById('d-peme-clinic')?.value || '',
    peme_status: document.getElementById('d-peme-status')?.value || 'pending',
    peme_date: document.getElementById('d-peme-date')?.value || '',
    third_doctor_log: document.getElementById('d-third-doc')?.value || '',
  };
  document.querySelectorAll('[data-doc-col]').forEach((inp) => {
    payload[inp.getAttribute('data-doc-col')] = inp.value;
  });

  if (hasProhibitedFleetTerm(payload.notes)) {
    mcShowToast('Blocked: prohibited fleet term detected in notes.', 'error');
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
  openSeafarerDossier(id, POOL_STATE.drawerTab);
  mcShowToast(`Saved ${data.seafarer.full_name}. Matrix eligibility updated.`);
}

function openWhatsappReminder(id) {
  const sf = POOL_STATE.seafarers.find((s) => s.id === id);
  if (!sf) return;
  const w = sf.expiry_summary || {};
  const msg = `Magandang araw ${sf.full_name} (Ref: ${sf.ref_id}). Sea Sunshine Shipping Manila Crewing Desk here. Your ${w.worst_doc || 'STCW credential'} is due for renewal (${w.min_days !== null ? w.min_days + ' days remaining' : 'upcoming'}). Please send your renewed copy so we keep your Pre-Vetted Standby status active. Zero placement fee (RA 12021 Sec. 31).`;
  const digits = String(sf.phone_whatsapp || '').replace(/\D+/g, '');
  const waHref = digits ? `https://wa.me/${digits}?text=${encodeURIComponent(msg)}` : '';
  mcOpenModal(`
    <div class="mc-card-head">
      <h3>1-Click WhatsApp Renewal Reminder</h3>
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
      <h3>Add Walk-In / Verified Seafarer</h3>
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
        <div><label class="mc-label">Passport No. (Dedup Key)</label><input id="new-passport" class="mc-input" /></div>
        <div><label class="mc-label">SIRB No. (Dedup Key)</label><input id="new-sirb" class="mc-input" /></div>
      </div>
      <div><label class="mc-label">Screening Notes</label><textarea id="new-notes" class="mc-textarea" rows="2" oninput="checkAddFirewall()"></textarea></div>
    </div>
    <div style="padding:12px 18px;border-top:1px solid var(--hairline);background:var(--canvas);display:flex;justify-content:flex-end;gap:8px;">
      <button type="button" class="mc-btn" onclick="mcCloseModal()">Cancel</button>
      <button type="button" id="add-sf-btn" class="mc-btn mc-btn-primary" onclick="submitAddSeafarer()">Create Approved Record</button>
    </div>
  `, '640px');
}

function checkAddFirewall() {
  const combined = `${document.getElementById('new-name')?.value || ''} ${document.getElementById('new-rank')?.value || ''} ${document.getElementById('new-notes')?.value || ''}`;
  const err = document.getElementById('add-sf-err');
  const btn = document.getElementById('add-sf-btn');
  if (hasProhibitedFleetTerm(combined)) {
    err.textContent = 'Fleet policy firewall blocked: SSSI strictly pools Dry Cargo, Offshore Rigs, and Cruise/Yachts.';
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
  const sample = 'full_name,rank_title,vessel_class,department,availability_window,phone_whatsapp,email,passport_no,sirb_no,passport_expiry,sirb_expiry,coc_cop_expiry,medical_expiry,peme_status,notes\n'
    + 'Juan Dela Cruz,Chief Officer,Capesize,Deck Officers,Immediate,+639171234567,juan@example.com,P1234567A,S9876543,2029-05-01,2028-08-01,2028-06-01,2027-11-01,fit,Capesize grain & RightShip vetted\n';
  const blob = new Blob([sample], { type: 'text/csv;charset=utf-8;' });
  const a = document.createElement('a');
  a.href = URL.createObjectURL(blob);
  a.download = 'SSSI_Standby_Pool_Import_Template.csv';
  a.click();
}

function openCsvImportModal() {
  mcOpenModal(`
    <div class="mc-card-head">
      <h3>Bulk CSV Importer (Dedup &amp; Fleet Firewall Active)</h3>
      <button type="button" class="mc-btn mc-btn-sm" onclick="mcCloseModal()">&times;</button>
    </div>
    <div style="padding:18px;display:flex;flex-direction:column;gap:12px;font-size:12px;">
      <p style="margin:0;color:var(--muted);">
        Deduplicates automatically on <span class="font-mono-data">passport_no</span> and <span class="font-mono-data">sirb_no</span>, and rejects any row with unapproved vessel classes or prohibited fleet terms.
      </p>
      <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;">
        <input id="csv-file-input" type="file" accept=".csv,text/csv" onchange="previewCsvFile()" class="mc-input" style="flex:1;" />
        <button type="button" class="mc-btn" onclick="downloadCsvTemplate()">Download CSV Template</button>
      </div>
      <div id="csv-preview-box" style="max-height:180px;overflow:auto;border:1px solid var(--hairline);border-radius:8px;padding:10px;background:var(--canvas);font-family:'JetBrains Mono',monospace;font-size:11px;color:var(--muted);">Select a .csv file to preview first 5 rows.</div>
      <div id="csv-result-box" style="display:none;padding:10px;border-radius:8px;background:var(--stone);border:1px solid var(--hairline);"></div>
    </div>
    <div style="padding:12px 18px;border-top:1px solid var(--hairline);background:var(--canvas);display:flex;justify-content:flex-end;gap:8px;">
      <button type="button" class="mc-btn" onclick="mcCloseModal()">Close</button>
      <button type="button" class="mc-btn mc-btn-primary" onclick="submitCsvImport()">Run Deduplicated Import</button>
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
  mcShowToast(`CSV import: ${data.imported} imported, ${data.duplicates_skipped} duplicates skipped, ${data.rejected_count} rejected.`);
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

<?php
declare(strict_types=1);

/**
 * Sea Sunshine Shipping, Inc. — Mission Control Principal Onboarding & Due Diligence Engine
 * Manages self-registered Ship Principals, 6-gate ISO 9001 due diligence scoring,
 * encrypted onboarding document verification, and 2026 DMW 150-day provisional launches.
 */

require_once __DIR__ . '/_auth.php';
require_once __DIR__ . '/_helpers.php';
require_once __DIR__ . '/_layout.php';

$user = require_any_permission(['rfq.view_match', 'compliance.manage'], false);
$config = sssi_load_config();
$pdo = sssi_db($config);
$perms = is_array($user['permissions'] ?? null) ? $user['permissions'] : [];
$canCompliance = in_array('compliance.manage', $perms, true);
$pendingOpsCount = in_array('intake.review_approve', $perms, true) ? mc_count_pending_intake($pdo) : 0;

$rawApps = [];
try {
    $rawApps = $pdo->query('SELECT * FROM principal_applications ORDER BY created_at DESC, id DESC')->fetchAll();
} catch (Throwable) {
    $rawApps = [];
}

$kpiPending = 0;
$kpiDd = 0;
$kpiProvActive = 0;
$kpiFull = 0;
$principalsList = [];
foreach ($rawApps as $row) {
    $stage = (string) ($row['track_stage'] ?? 'intake_submitted');
    if ($stage === 'intake_submitted') {
        $kpiPending++;
    } elseif ($stage === 'due_diligence' || $stage === 'provisional_filing') {
        $kpiDd++;
    } elseif ($stage === 'provisional_active' || $stage === 'audit_review') {
        $kpiProvActive++;
    } elseif ($stage === 'full_accredited') {
        $kpiFull++;
    }
    $dec = mc_decrypt_principal_row($row, $config);
    unset($dec['access_token_hash']);
    $principalsList[] = $dec;
}

$selectedId = (int) ($_GET['id'] ?? ($principalsList[0]['id'] ?? 0));

mc_render_header($user, 'principals', 'Principal Onboarding & Due Diligence', $pendingOpsCount);
?>

<div class="mc-grid-4" style="margin-bottom:18px;">
  <div class="mc-card mc-card-pad" style="border-top:2px solid var(--crimson);">
    <div style="font-size:10px;font-weight:700;text-transform:uppercase;color:var(--muted);">New Applications</div>
    <div class="font-mono-data" style="font-size:26px;font-weight:800;margin-top:4px;"><?= $kpiPending ?></div>
    <div style="font-size:11px;color:var(--muted);">Awaiting document intake</div>
  </div>
  <div class="mc-card mc-card-pad">
    <div style="font-size:10px;font-weight:700;text-transform:uppercase;color:var(--muted);">Due Diligence &amp; Filing</div>
    <div class="font-mono-data" style="font-size:26px;font-weight:800;margin-top:4px;"><?= $kpiDd ?></div>
    <div style="font-size:11px;color:var(--muted);">Active ISO 9001 review</div>
  </div>
  <div class="mc-card mc-card-pad">
    <div style="font-size:10px;font-weight:700;text-transform:uppercase;color:var(--muted);">150-Day Provisional Active</div>
    <div class="font-mono-data" style="font-size:26px;font-weight:800;color:var(--emerald);margin-top:4px;"><?= $kpiProvActive ?></div>
    <div style="font-size:11px;color:var(--muted);">Synced with DMW Tracker</div>
  </div>
  <div class="mc-card mc-card-pad">
    <div style="font-size:10px;font-weight:700;text-transform:uppercase;color:var(--muted);">Full DMW Accredited</div>
    <div class="font-mono-data" style="font-size:26px;font-weight:800;margin-top:4px;"><?= $kpiFull ?></div>
    <div style="font-size:11px;color:var(--muted);">Long-term fleet principals</div>
  </div>
</div>

<div style="display:flex;justify-content:space-between;align-items:center;gap:12px;margin-bottom:14px;flex-wrap:wrap;">
  <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;">
    <input id="prn-search" class="mc-input" style="width:220px;" placeholder="Search company, code, IMO..." oninput="renderPrincipalList()" />
    <select id="prn-stage-filter" class="mc-select" style="width:auto;" onchange="renderPrincipalList()">
      <option value="all">All Stages (<?= count($principalsList) ?>)</option>
      <?php foreach (MC_PRINCIPAL_TRACK_STAGES as $sk => $sl): ?>
        <option value="<?= htmlspecialchars($sk, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($sl, ENT_QUOTES, 'UTF-8') ?></option>
      <?php endforeach; ?>
    </select>
    <select id="prn-risk-filter" class="mc-select" style="width:auto;" onchange="renderPrincipalList()">
      <option value="all">All Risk Tiers</option>
      <option value="low">LOW RISK</option>
      <option value="medium">MEDIUM RISK</option>
      <option value="high">HIGH RISK</option>
      <option value="blocked">BLOCKED / FAIL</option>
      <option value="unassessed">UNASSESSED</option>
    </select>
  </div>
  <div style="display:flex;gap:8px;flex-wrap:wrap;">
    <a href="<?= htmlspecialchars(mc_public_site_url() . '/principal-portal/', ENT_QUOTES, 'UTF-8') ?>" target="_blank" rel="noopener noreferrer" class="mc-btn mc-btn-sm">Public Self-Registration &nearr;</a>
    <button type="button" class="mc-btn mc-btn-primary mc-btn-sm" onclick="openInvitePrincipalModal()">+ Invite / Register Principal</button>
  </div>
</div>

<div class="mc-grid-12">
  <div class="mc-col-5" id="prn-list-col" style="display:flex;flex-direction:column;gap:10px;"></div>
  <div class="mc-col-7">
    <div id="prn-detail-panel" class="mc-card">
      <div class="mc-card-pad" style="text-align:center;color:var(--muted);font-size:12px;">
        Select a ship principal on the left to review Due Diligence gates, encrypted documents, and launch the 150-day DMW provisional track.
      </div>
    </div>
  </div>
</div>

<script>
const PRN_STATE = {
  list: <?= json_encode($principalsList, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?>,
  selectedId: <?= (int) $selectedId ?>,
  detail: null,
  activeTab: 'dd',
  canCompliance: <?= $canCompliance ? 'true' : 'false' ?>,
  stages: <?= json_encode(MC_PRINCIPAL_TRACK_STAGES) ?>,
  docTypes: <?= json_encode(MC_PRINCIPAL_DOC_TYPES) ?>,
  ddGates: <?= json_encode(MC_PRINCIPAL_DD_GATES) ?>,
  vesselClasses: <?= json_encode(MC_VESSEL_CLASSES) ?>
};

function riskBadgeClass(tier) {
  if (tier === 'low') return 'mc-badge-green';
  if (tier === 'medium') return 'mc-badge-amber';
  if (tier === 'high' || tier === 'blocked') return 'mc-badge-red';
  return '';
}

function renderPrincipalList() {
  const wrap = document.getElementById('prn-list-col');
  const q = (document.getElementById('prn-search')?.value || '').toLowerCase().trim();
  const sf = document.getElementById('prn-stage-filter')?.value || 'all';
  const rf = document.getElementById('prn-risk-filter')?.value || 'all';

  const filtered = PRN_STATE.list.filter((p) => {
    if (sf !== 'all' && p.track_stage !== sf) return false;
    if (rf !== 'all' && p.dd_risk_tier !== rf) return false;
    if (q) {
      const hay = `${p.app_code} ${p.company_name} ${p.country_region} ${p.imo_company_no || ''} ${p.principal_name}`.toLowerCase();
      if (!hay.includes(q)) return false;
    }
    return true;
  });

  if (filtered.length === 0) {
    wrap.innerHTML = `<div class="mc-card mc-card-pad" style="text-align:center;color:var(--muted);font-size:12px;">No principal applications match the current filter.</div>`;
    return;
  }

  wrap.innerHTML = filtered.map((p) => {
    const active = Number(p.id) === Number(PRN_STATE.selectedId);
    const stageLabel = PRN_STATE.stages[p.track_stage] || p.track_stage;
    return `
      <div class="mc-card mc-card-pad" style="cursor:pointer;${active ? 'border-color:var(--crimson);box-shadow:0 0 0 1px var(--crimson);' : ''}" onclick="selectPrincipal(${p.id})">
        <div style="display:flex;justify-content:space-between;align-items:center;gap:6px;margin-bottom:5px;flex-wrap:wrap;">
          <span class="font-mono-data" style="font-size:11px;font-weight:700;color:var(--muted);">${mcEscapeHtml(p.app_code)}</span>
          <div style="display:flex;gap:5px;align-items:center;">
            <span class="mc-badge ${riskBadgeClass(p.dd_risk_tier)}">DD ${p.dd_score || 0}/100</span>
            <span class="mc-badge">${mcEscapeHtml((p.dd_risk_tier || 'unassessed').toUpperCase())}</span>
          </div>
        </div>
        <div style="font-weight:800;font-size:14px;">${mcEscapeHtml(p.company_name)}</div>
        <div style="font-size:12px;color:var(--muted);margin-top:2px;">
          ${mcEscapeHtml(p.principal_name)} &bull; ${mcEscapeHtml(p.country_region)}
          ${p.imo_company_no ? ` &bull; IMO ${mcEscapeHtml(p.imo_company_no)}` : ''}
        </div>
        <div style="margin-top:8px;padding-top:8px;border-top:1px solid var(--hairline);display:flex;justify-content:space-between;align-items:center;gap:6px;font-size:11px;flex-wrap:wrap;">
          <span style="font-weight:600;color:var(--ink);">${mcEscapeHtml(stageLabel)}</span>
          <span class="font-mono-data" style="color:var(--muted);">${mcEscapeHtml(p.onboarding_track === 'provisional_150_day' ? '150-Day Track' : 'Existing DMW')}</span>
        </div>
      </div>
    `;
  }).join('');
}

async function selectPrincipal(id) {
  PRN_STATE.selectedId = id;
  renderPrincipalList();
  const res = await fetch(`api/principals.php?id=${id}`, { headers: { 'Accept': 'application/json' } });
  const data = await res.json();
  if (!res.ok || !data.ok) { mcShowToast(data.error || 'Unable to load principal dossier.', 'error'); return; }
  PRN_STATE.detail = data.principal;
  // Keep summary list in sync
  const idx = PRN_STATE.list.findIndex((x) => Number(x.id) === Number(id));
  if (idx >= 0) PRN_STATE.list[idx] = { ...PRN_STATE.list[idx], ...data.principal };
  renderPrincipalList();
  renderPrincipalDetail();
}

function setPrnTab(tab) {
  PRN_STATE.activeTab = tab;
  renderPrincipalDetail();
}

function renderPrincipalDetail() {
  const panel = document.getElementById('prn-detail-panel');
  const p = PRN_STATE.detail;
  if (!p) return;
  const dd = p.dd_summary || {};
  const docs = p.documents || [];
  const docMap = {};
  docs.forEach((d) => { docMap[d.doc_type] = d; });
  const rfqs = p.rfqs || [];
  const dmw = p.dmw_accreditation || null;

  panel.innerHTML = `
    <div class="mc-card-head" style="border-top:3px solid var(--crimson);">
      <div>
        <span class="font-mono-data" style="font-size:11px;font-weight:700;color:var(--crimson);">${mcEscapeHtml(p.app_code)} &bull; ${mcEscapeHtml(p.country_region)}</span>
        <h2 style="margin:2px 0 0;font-size:17px;">${mcEscapeHtml(p.company_name)}</h2>
      </div>
      <div style="display:flex;gap:6px;flex-wrap:wrap;align-items:center;">
        <span class="mc-badge ${riskBadgeClass(p.dd_risk_tier)}">SCORE ${dd.dd_score || 0}/100 &bull; ${mcEscapeHtml((dd.dd_risk_tier || 'unassessed').toUpperCase())}</span>
        <button type="button" class="mc-btn mc-btn-sm" onclick="rotatePrincipalToken(${p.id})">Rotate &amp; Copy Portal Link</button>
      </div>
    </div>

    <div style="padding:10px 18px;border-bottom:1px solid var(--hairline);background:var(--canvas);display:flex;gap:6px;flex-wrap:wrap;">
      <button type="button" class="mc-btn mc-btn-sm ${PRN_STATE.activeTab === 'dd' ? 'mc-btn-primary' : ''}" onclick="setPrnTab('dd')">Due Diligence &amp; 150-Day Track</button>
      <button type="button" class="mc-btn mc-btn-sm ${PRN_STATE.activeTab === 'docs' ? 'mc-btn-primary' : ''}" onclick="setPrnTab('docs')">Document Vault (${dd.required_uploaded || 0}/${dd.required_total || 6})</button>
      <button type="button" class="mc-btn mc-btn-sm ${PRN_STATE.activeTab === 'kyc' ? 'mc-btn-primary' : ''}" onclick="setPrnTab('kyc')">Corporate KYC &amp; RFQs (${rfqs.length})</button>
    </div>

    <div class="mc-card-pad">
      ${PRN_STATE.activeTab === 'dd' ? `
        ${dmw ? `
          <div style="padding:12px 14px;border-radius:10px;background:var(--emerald-bg);border:1px solid var(--emerald-border);margin-bottom:14px;display:flex;flex-wrap:wrap;justify-content:space-between;align-items:center;gap:8px;font-size:12px;">
            <div>
              <strong style="color:var(--emerald);">150-Day DMW Provisional Tracker Linked (ID #${dmw.id})</strong>
              <div>Start: <span class="font-mono-data">${mcEscapeHtml(dmw.provisional_start_date)}</span> &bull; Deadline: <span class="font-mono-data">${mcEscapeHtml(dmw.deadline_150_day)}</span> &bull; Stage: <strong>${mcEscapeHtml(dmw.stage)}</strong></div>
            </div>
            <span class="mc-badge ${dmw.countdown_tier === 'red' ? 'mc-badge-red' : (dmw.countdown_tier === 'amber' ? 'mc-badge-amber' : 'mc-badge-green')}">${dmw.stage === 'full_accredited' ? 'FULL ACCREDITED' : `${dmw.days_remaining}d remaining`}</span>
          </div>
        ` : ''}

        <div style="display:grid;grid-template-columns:1fr;gap:10px;margin-bottom:14px;">
          ${Object.entries(PRN_STATE.ddGates).map(([key, meta]) => {
            const val = key === 'dd_docs_status' ? (dd.effective_docs_status || p[key]) : (p[key] || 'pending');
            return `
              <div style="padding:10px 12px;border:1px solid var(--hairline);border-radius:10px;background:var(--canvas);display:flex;flex-wrap:wrap;justify-content:space-between;align-items:center;gap:10px;">
                <div style="flex:1;min-width:200px;">
                  <div style="font-weight:700;font-size:12.5px;">${mcEscapeHtml(meta.label)} <span class="font-mono-data" style="font-size:10px;color:var(--muted);">(${meta.weight} pts)</span></div>
                  <div style="font-size:11px;color:var(--muted);">${mcEscapeHtml(meta.description)}</div>
                </div>
                <select id="dd-sel-${key}" class="mc-select" style="width:140px;">
                  ${['pending', 'pass', 'flag', 'fail'].map((opt) => `<option value="${opt}" ${val === opt ? 'selected' : ''}>${opt.toUpperCase()}</option>`).join('')}
                </select>
              </div>
            `;
          }).join('')}
        </div>

        <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;margin-bottom:12px;">
          <div>
            <label class="mc-label">Onboarding Track Stage</label>
            <select id="dd-stage-sel" class="mc-select">
              ${Object.entries(PRN_STATE.stages).map(([sk, sl]) => `<option value="${sk}" ${p.track_stage === sk ? 'selected' : ''}>${mcEscapeHtml(sl)}</option>`).join('')}
            </select>
          </div>
          <div>
            <label class="mc-label">Provisional Start Date (for launch)</label>
            <input id="dd-prov-start" type="date" class="mc-input" value="${dmw ? mcEscapeHtml(dmw.provisional_start_date) : new Date().toISOString().slice(0, 10)}" />
          </div>
          <div style="grid-column:span 2;">
            <label class="mc-label">Internal Due Diligence Reviewer Notes (Never shown on public/principal portal)</label>
            <textarea id="dd-notes-inp" class="mc-textarea" rows="3" placeholder="Sanctions check log, P&amp;I verification reference, SPA apostille status...">${mcEscapeHtml(p.dd_notes || '')}</textarea>
          </div>
        </div>

        <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;flex-wrap:wrap;padding-top:12px;border-top:1px solid var(--hairline);">
          <button type="button" class="mc-btn mc-btn-primary" onclick="saveDueDiligence(${p.id})">Save Due Diligence Assessment</button>
          ${PRN_STATE.canCompliance ? `
            <button type="button" class="mc-btn mc-btn-emerald" ${dd.has_fail ? 'disabled title="Resolve FAIL gates before launching provisional track"' : ''} onclick="launchProvisionalTrack(${p.id})">
              ${dmw ? 'Sync 150-Day Provisional Track' : 'Launch 150-Day Provisional Track'}
            </button>
          ` : `<span style="font-size:11px;color:var(--muted);">Compliance Officer permission required to launch DMW provisional track.</span>`}
        </div>
      ` : ''}

      ${PRN_STATE.activeTab === 'docs' ? `
        <div style="display:flex;flex-direction:column;gap:10px;">
          ${Object.entries(PRN_STATE.docTypes).map(([dtKey, meta]) => {
            const doc = docMap[dtKey] || null;
            const st = doc ? doc.review_status : 'missing';
            const bCls = st === 'verified' ? 'mc-badge-green' : (st === 'revision_requested' ? 'mc-badge-red' : (st === 'uploaded' ? 'mc-badge-amber' : ''));
            return `
              <div style="padding:12px;border:1px solid var(--hairline);border-radius:10px;background:var(--canvas);display:flex;flex-wrap:wrap;justify-content:space-between;align-items:flex-start;gap:10px;">
                <div style="flex:1;min-width:210px;">
                  <div style="display:flex;gap:6px;align-items:center;flex-wrap:wrap;margin-bottom:3px;">
                    <span class="font-mono-data" style="font-size:10px;font-weight:700;color:var(--crimson);">${mcEscapeHtml(meta.pillar)}</span>
                    <span class="mc-badge ${bCls}">${mcEscapeHtml(st.toUpperCase().replace('_', ' '))}</span>
                  </div>
                  <div style="font-weight:700;font-size:12.5px;">${mcEscapeHtml(meta.label)}</div>
                  ${doc ? `<div class="font-mono-data" style="font-size:10.5px;color:var(--muted);margin-top:2px;">${mcEscapeHtml(doc.original_label)} &bull; ${(doc.file_bytes / 1024).toFixed(1)} KB &bull; By ${mcEscapeHtml(doc.uploaded_by_actor)}</div>` : `<div style="font-size:11px;color:var(--muted);">Awaiting upload</div>`}
                  ${doc && doc.review_note ? `<div style="font-size:11px;color:var(--crimson);margin-top:4px;">Note: ${mcEscapeHtml(doc.review_note)}</div>` : ''}
                </div>
                <div style="display:flex;gap:6px;flex-wrap:wrap;align-items:center;">
                  ${doc ? `
                    <a href="api/download-principal-doc.php?id=${doc.id}" target="_blank" rel="noopener noreferrer" class="mc-btn mc-btn-sm">View Decrypted</a>
                    <button type="button" class="mc-btn mc-btn-emerald mc-btn-sm" onclick="reviewPrincipalDoc(${p.id}, ${doc.id}, 'verified')">Verify</button>
                    <button type="button" class="mc-btn mc-btn-sm" onclick="requestDocRevision(${p.id}, ${doc.id})">Request Revision</button>
                  ` : ''}
                  <input type="file" accept=".pdf,.jpg,.jpeg,.png" id="staff-up-${dtKey}" style="display:none;" onchange="staffUploadDoc(${p.id}, '${dtKey}', this)" />
                  <button type="button" class="mc-btn mc-btn-sm" onclick="document.getElementById('staff-up-${dtKey}').click()">${doc ? 'Replace' : 'Staff Upload'}</button>
                </div>
              </div>
            `;
          }).join('')}
        </div>
      ` : ''}

      ${PRN_STATE.activeTab === 'kyc' ? `
        <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;padding:12px;border-radius:10px;background:var(--stone);border:1px solid var(--hairline);font-size:12px;margin-bottom:16px;">
          <div><span class="mc-label">Authorized Contact</span><strong>${mcEscapeHtml(p.principal_name)}</strong>${p.principal_title ? ` (${mcEscapeHtml(p.principal_title)})` : ''}</div>
          <div><span class="mc-label">Corporate Email (Decrypted)</span><span class="font-mono-data">${mcEscapeHtml(p.contact_email || '—')}</span></div>
          <div><span class="mc-label">Phone / WhatsApp</span><span class="font-mono-data">${mcEscapeHtml(p.contact_phone || '—')}</span></div>
          <div><span class="mc-label">WeChat ID</span><span class="font-mono-data">${mcEscapeHtml(p.contact_wechat || '—')}</span></div>
          <div><span class="mc-label">IMO Company No.</span><span class="font-mono-data">${mcEscapeHtml(p.imo_company_no || 'Pending')}</span></div>
          <div><span class="mc-label">Fleet Size / Flags</span>${mcEscapeHtml(p.fleet_size || '—')} &bull; ${mcEscapeHtml(p.flag_states || '—')}</div>
          <div style="grid-column:span 2;"><span class="mc-label">P&amp;I Club / MLC Insurer</span>${mcEscapeHtml(p.pi_club_insurer || 'Pending')}</div>
          <div style="grid-column:span 2;"><span class="mc-label">Approved Vessel Classes</span>${(p.vessel_classes || []).map((v) => `<span class="mc-badge" style="margin-right:4px;">${mcEscapeHtml(v)}</span>`).join('')}</div>
          <div style="grid-column:span 2;display:flex;gap:6px;flex-wrap:wrap;padding-top:6px;border-top:1px solid var(--hairline);">
            <span class="mc-badge ${p.attestation_mlc ? 'mc-badge-green' : ''}">MLC 2006: ${p.attestation_mlc ? 'YES' : 'NO'}</span>
            <span class="mc-badge ${p.attestation_ra12021 ? 'mc-badge-green' : ''}">RA 12021 Sec. 31: ${p.attestation_ra12021 ? 'YES' : 'NO'}</span>
            <span class="mc-badge ${p.attestation_non_hazardous ? 'mc-badge-green' : ''}">Non-Hazardous Scope: ${p.attestation_non_hazardous ? 'YES' : 'NO'}</span>
          </div>
        </div>

        <div style="font-size:12px;font-weight:700;margin-bottom:8px;">Linked Fleet RFQs (${rfqs.length})</div>
        ${rfqs.length === 0 ? `<div style="font-size:12px;color:var(--muted);">No linked RFQs yet.</div>` : rfqs.map((r) => `
          <div style="padding:10px 12px;border:1px solid var(--hairline);border-radius:10px;background:var(--canvas);display:flex;justify-content:space-between;align-items:center;gap:8px;margin-bottom:8px;font-size:12px;">
            <div>
              <strong class="font-mono-data" style="color:var(--crimson);">${mcEscapeHtml(r.rfq_code)}</strong> &bull; ${mcEscapeHtml(r.vessel_class)}
              <div style="font-weight:600;">${mcEscapeHtml(r.requested_ranks)}</div>
            </div>
            <a href="rfqs.php?rfq_id=${r.id}" class="mc-btn mc-btn-sm">Open in Crew Matcher &rarr;</a>
          </div>
        `).join('')}
      ` : ''}
    </div>
  `;
}

async function saveDueDiligence(appId) {
  const payload = {
    csrf_token: window.MC_CSRF,
    action: 'update_dd',
    id: appId,
    track_stage: document.getElementById('dd-stage-sel').value,
    dd_notes: document.getElementById('dd-notes-inp').value.trim()
  };
  Object.keys(PRN_STATE.ddGates).forEach((k) => {
    payload[k] = document.getElementById(`dd-sel-${k}`).value;
  });
  const res = await fetch('api/principals.php', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
    body: JSON.stringify(payload)
  });
  const data = await res.json();
  if (!res.ok || !data.ok) { mcShowToast(data.error || 'Failed to save Due Diligence.', 'error'); return; }
  PRN_STATE.detail = data.principal;
  const idx = PRN_STATE.list.findIndex((x) => Number(x.id) === Number(appId));
  if (idx >= 0) PRN_STATE.list[idx] = { ...PRN_STATE.list[idx], ...data.principal };
  renderPrincipalList();
  renderPrincipalDetail();
  mcShowToast(`Saved DD Assessment (${data.principal.dd_score}/100 · ${data.principal.dd_risk_tier.toUpperCase()}).`);
}

async function launchProvisionalTrack(appId) {
  const startDate = document.getElementById('dd-prov-start')?.value || '';
  const res = await fetch('api/principals.php', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
    body: JSON.stringify({
      csrf_token: window.MC_CSRF,
      action: 'launch_provisional_track',
      id: appId,
      provisional_start_date: startDate
    })
  });
  const data = await res.json();
  if (!res.ok || !data.ok) { mcShowToast(data.error || 'Could not launch provisional track.', 'error'); return; }
  PRN_STATE.detail = data.principal;
  const idx = PRN_STATE.list.findIndex((x) => Number(x.id) === Number(appId));
  if (idx >= 0) PRN_STATE.list[idx] = { ...PRN_STATE.list[idx], ...data.principal };
  renderPrincipalList();
  renderPrincipalDetail();
  mcShowToast('150-day DMW Provisional Track launched and synced!');
}

async function reviewPrincipalDoc(appId, docId, status, note = '') {
  const res = await fetch('api/principals.php', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
    body: JSON.stringify({ csrf_token: window.MC_CSRF, action: 'review_doc', id: appId, doc_id: docId, review_status: status, review_note: note })
  });
  const data = await res.json();
  if (!res.ok || !data.ok) { mcShowToast(data.error || 'Review update failed.', 'error'); return; }
  PRN_STATE.detail = data.principal;
  const idx = PRN_STATE.list.findIndex((x) => Number(x.id) === Number(appId));
  if (idx >= 0) PRN_STATE.list[idx] = { ...PRN_STATE.list[idx], ...data.principal };
  renderPrincipalList();
  renderPrincipalDetail();
  mcShowToast(`Document marked ${status.replace('_', ' ')}.`);
}

function requestDocRevision(appId, docId) {
  const note = window.prompt('Enter revision instruction for the Ship Principal (visible inside their portal):', 'Please upload an apostilled / legible copy.');
  if (note === null) return;
  reviewPrincipalDoc(appId, docId, 'revision_requested', note.trim());
}

async function staffUploadDoc(appId, docType, inputEl) {
  const file = inputEl.files && inputEl.files[0];
  if (!file) return;
  const fd = new FormData();
  fd.append('csrf_token', window.MC_CSRF);
  fd.append('action', 'staff_upload_doc');
  fd.append('id', String(appId));
  fd.append('doc_type', docType);
  fd.append('document', file);
  const res = await fetch('api/principals.php', { method: 'POST', body: fd });
  const data = await res.json();
  inputEl.value = '';
  if (!res.ok || !data.ok) { mcShowToast(data.error || 'Upload failed.', 'error'); return; }
  PRN_STATE.detail = data.principal;
  renderPrincipalDetail();
  mcShowToast('Document encrypted and stored.');
}

async function rotatePrincipalToken(appId) {
  const res = await fetch('api/principals.php', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
    body: JSON.stringify({ csrf_token: window.MC_CSRF, action: 'rotate_token', id: appId })
  });
  const data = await res.json();
  if (!res.ok || !data.ok) { mcShowToast(data.error || 'Token rotation failed.', 'error'); return; }
  await navigator.clipboard?.writeText(data.portal_url).catch(() => {});
  mcOpenModal(`
    <div class="mc-card-head">
      <h3>Private Principal Onboarding Link Ready</h3>
      <button type="button" class="mc-btn mc-btn-sm" onclick="mcCloseModal()">&times;</button>
    </div>
    <div style="padding:18px;font-size:12px;">
      <p style="margin:0 0 10px;color:var(--muted);">Shown <strong>once</strong> (only a SHA-512 hash is stored). Share this 30-day workspace link directly with the Principal:</p>
      <div class="font-mono-data" style="padding:10px;border:1px solid var(--hairline);border-radius:8px;background:var(--canvas);word-break:break-all;margin-bottom:12px;">${mcEscapeHtml(data.portal_url)}</div>
      <div style="display:flex;justify-content:flex-end;gap:8px;">
        <button type="button" class="mc-btn mc-btn-primary" onclick="navigator.clipboard?.writeText(${JSON.stringify(data.portal_url)});mcShowToast('Copied!')">Copy Link</button>
      </div>
    </div>
  `, '560px');
}

function openInvitePrincipalModal() {
  mcOpenModal(`
    <div class="mc-card-head">
      <h3>Invite / Register Ship Principal</h3>
      <button type="button" class="mc-btn mc-btn-sm" onclick="mcCloseModal()">&times;</button>
    </div>
    <div style="padding:18px;display:grid;grid-template-columns:1fr 1fr;gap:10px;">
      <div><label class="mc-label">Company Name *</label><input id="inv-company" class="mc-input" placeholder="Ship Management Co." /></div>
      <div><label class="mc-label">Country / Region *</label><input id="inv-country" class="mc-input" placeholder="e.g., Greece / Singapore" /></div>
      <div><label class="mc-label">Authorized Representative *</label><input id="inv-name" class="mc-input" placeholder="Fleet Manager" /></div>
      <div><label class="mc-label">Corporate Email</label><input id="inv-email" type="email" class="mc-input" placeholder="crewing@company.com" /></div>
      <div><label class="mc-label">IMO Company No.</label><input id="inv-imo" class="mc-input font-mono-data" placeholder="1234567" /></div>
      <div><label class="mc-label">Fleet Size</label><input id="inv-fleet" class="mc-input" placeholder="e.g., 6–15 Vessels" /></div>
    </div>
    <div style="padding:12px 18px;border-top:1px solid var(--hairline);background:var(--canvas);display:flex;justify-content:flex-end;gap:8px;">
      <button type="button" class="mc-btn" onclick="mcCloseModal()">Cancel</button>
      <button type="button" class="mc-btn mc-btn-primary" onclick="submitInvitePrincipal()">Create Dossier &amp; Generate Link</button>
    </div>
  `, '600px');
}

async function submitInvitePrincipal() {
  const res = await fetch('api/principals.php', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
    body: JSON.stringify({
      csrf_token: window.MC_CSRF,
      action: 'create_invite',
      company_name: document.getElementById('inv-company').value.trim(),
      country_region: document.getElementById('inv-country').value.trim(),
      principal_name: document.getElementById('inv-name').value.trim(),
      contact_email: document.getElementById('inv-email').value.trim(),
      imo_company_no: document.getElementById('inv-imo').value.trim(),
      fleet_size: document.getElementById('inv-fleet').value.trim(),
    })
  });
  const data = await res.json();
  if (!res.ok || !data.ok) { mcShowToast(data.error || 'Could not create invite.', 'error'); return; }
  PRN_STATE.list.unshift(data.principal);
  PRN_STATE.selectedId = data.principal.id;
  PRN_STATE.detail = data.principal;
  renderPrincipalList();
  renderPrincipalDetail();
  mcOpenModal(`
    <div class="mc-card-head">
      <h3>Principal Onboarding Link Created</h3>
      <button type="button" class="mc-btn mc-btn-sm" onclick="mcCloseModal()">&times;</button>
    </div>
    <div style="padding:18px;font-size:12px;">
      <div class="font-mono-data" style="padding:10px;border:1px solid var(--hairline);border-radius:8px;background:var(--canvas);word-break:break-all;margin-bottom:12px;">${mcEscapeHtml(data.portal_url)}</div>
      <div style="display:flex;justify-content:flex-end;gap:8px;">
        <button type="button" class="mc-btn mc-btn-primary" onclick="navigator.clipboard?.writeText(${JSON.stringify(data.portal_url)});mcShowToast('Copied!')">Copy Private Link</button>
      </div>
    </div>
  `, '560px');
}

renderPrincipalList();
if (PRN_STATE.selectedId > 0) {
  selectPrincipal(PRN_STATE.selectedId);
}
</script>

<?php mc_render_footer(); ?>

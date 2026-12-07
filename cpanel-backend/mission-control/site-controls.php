<?php
declare(strict_types=1);

require_once __DIR__ . '/_auth.php';
require_once __DIR__ . '/_helpers.php';
require_once __DIR__ . '/_layout.php';

$user = require_permission('site.controls', false);
$config = sssi_load_config();
$pdo = sssi_db($config);
$perms = is_array($user['permissions'] ?? null) ? $user['permissions'] : [];
$pendingOpsCount = in_array('intake.review_approve', $perms, true) ? mc_count_pending_intake($pdo) : 0;

$rows = $pdo->query('SELECT setting_key, setting_value FROM site_settings')->fetchAll();
$map = [];
foreach ($rows as $r) {
    $map[(string) $r['setting_key']] = (string) $r['setting_value'];
}
$urgentRanks = json_decode((string) ($map['urgent_ranks_json'] ?? '[]'), true);
$settings = [
    'desk_online' => (($map['desk_online'] ?? '1') === '1'),
    'active_wave' => (string) ($map['active_wave'] ?? 'Wave 1: Dry Cargo & Car Carriers'),
    'urgent_ranks' => is_array($urgentRanks) ? $urgentRanks : [],
    'whatsapp_b2b' => (string) ($map['whatsapp_b2b'] ?? '639608407698'),
    'wechat_b2b' => (string) ($map['wechat_b2b'] ?? 'SSSI_Manila_Ops'),
    'whatsapp_seafarer' => (string) ($map['whatsapp_seafarer'] ?? '639063581761'),
    'youtube_vetting_id' => (string) ($map['youtube_vetting_id'] ?? ''),
    'youtube_hq_tour_id' => (string) ($map['youtube_hq_tour_id'] ?? ''),
    'youtube_dmw_fast_id' => (string) ($map['youtube_dmw_fast_id'] ?? ''),
    'capability_deck_filename' => (string) ($map['capability_deck_filename'] ?? ''),
    'capability_deck_version' => (string) ($map['capability_deck_version'] ?? ''),
];

mc_render_header($user, 'controls', 'Website Controls & Official Assets', $pendingOpsCount);
?>

<div class="mc-grid-2">
  <div class="mc-card mc-card-pad" style="display:flex;flex-direction:column;gap:14px;">
    <div>
      <h2 style="margin:0;font-size:15px;">Manila Crewing Desk Status</h2>
      <p style="margin:4px 0 0;font-size:12px;color:var(--muted);">Hydrates the floating Crewing Desk widget across all 12 public routes via <span class="font-mono-data">/api/site-blocks.php</span>.</p>
    </div>
    <label style="display:flex;justify-content:space-between;align-items:center;padding:14px;border-radius:10px;background:var(--canvas);border:1px solid var(--hairline);cursor:pointer;">
      <div>
        <div id="sc-desk-label" style="font-weight:700;font-size:13px;"><?= $settings['desk_online'] ? 'Online (Replies under 1 hour)' : 'After-Hours (Next-Morning Queue)' ?></div>
        <div style="font-size:11px;color:var(--muted);">Toggle live Manila Operations status</div>
      </div>
      <input id="sc-desk-online" type="checkbox" <?= $settings['desk_online'] ? 'checked' : '' ?> onchange="document.getElementById('sc-desk-label').textContent = this.checked ? 'Online (Replies under 1 hour)' : 'After-Hours (Next-Morning Queue)'" style="width:18px;height:18px;accent-color:var(--emerald);" />
    </label>

    <div>
      <label class="mc-label" for="sc-wave">Active Growth Wave Priority</label>
      <select id="sc-wave" class="mc-select">
        <?php foreach (['Wave 1: Dry Cargo & Car Carriers', 'Wave 2: Offshore Rigs', 'Wave 3: Cruise & Yachts'] as $w): ?>
          <option value="<?= htmlspecialchars($w, ENT_QUOTES, 'UTF-8') ?>" <?= $settings['active_wave'] === $w ? 'selected' : '' ?>><?= htmlspecialchars($w, ENT_QUOTES, 'UTF-8') ?></option>
        <?php endforeach; ?>
      </select>
    </div>

    <div>
      <label class="mc-label">Urgent Hiring Ranks (Zero Prohibited Fleet Terms)</label>
      <div id="sc-ranks-wrap" style="display:flex;flex-wrap:wrap;gap:6px;margin-bottom:8px;"></div>
      <div style="display:flex;gap:8px;">
        <input id="sc-new-rank" class="mc-input" placeholder="Add urgent rank (e.g., ETO Offshore Rig)" />
        <button type="button" class="mc-btn" onclick="addUrgentRank()">Add Rank</button>
      </div>
    </div>
  </div>

  <div class="mc-card mc-card-pad" style="display:flex;flex-direction:column;gap:12px;">
    <h2 style="margin:0;font-size:15px;">Dark Social &amp; In-House YouTube IDs (2026 DMW)</h2>
    <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;">
      <div><label class="mc-label">B2B WhatsApp (Digits)</label><input id="sc-wa-b2b" class="mc-input font-mono-data" value="<?= htmlspecialchars($settings['whatsapp_b2b'], ENT_QUOTES, 'UTF-8') ?>" /></div>
      <div><label class="mc-label">B2B WeChat ID</label><input id="sc-wechat" class="mc-input font-mono-data" value="<?= htmlspecialchars($settings['wechat_b2b'], ENT_QUOTES, 'UTF-8') ?>" /></div>
      <div><label class="mc-label">Seafarer WhatsApp (Digits)</label><input id="sc-wa-b2c" class="mc-input font-mono-data" value="<?= htmlspecialchars($settings['whatsapp_seafarer'], ENT_QUOTES, 'UTF-8') ?>" /></div>
      <div><label class="mc-label">ISO Vetting YouTube ID (11 chars)</label><input id="sc-yt-vetting" class="mc-input font-mono-data" maxlength="11" value="<?= htmlspecialchars($settings['youtube_vetting_id'], ENT_QUOTES, 'UTF-8') ?>" placeholder="11-char ID" /></div>
      <div><label class="mc-label">Manila HQ Tour YouTube ID</label><input id="sc-yt-hq" class="mc-input font-mono-data" maxlength="11" value="<?= htmlspecialchars($settings['youtube_hq_tour_id'], ENT_QUOTES, 'UTF-8') ?>" placeholder="11-char ID" /></div>
      <div><label class="mc-label">150-Day DMW YouTube ID</label><input id="sc-yt-dmw" class="mc-input font-mono-data" maxlength="11" value="<?= htmlspecialchars($settings['youtube_dmw_fast_id'], ENT_QUOTES, 'UTF-8') ?>" placeholder="11-char ID" /></div>
    </div>
    <div style="display:flex;justify-content:flex-end;margin-top:auto;">
      <button type="button" class="mc-btn mc-btn-primary" onclick="saveSiteControls()">Save &amp; Sync Public Site</button>
    </div>
  </div>
</div>

<div class="mc-card mc-card-pad" style="margin-top:18px;">
  <h2 style="margin:0 0 6px;font-size:15px;">B2B Principal Capability Deck (PDF &le; 10MB, Outside Webroot)</h2>
  <div style="display:flex;flex-wrap:wrap;align-items:center;gap:10px;margin-top:10px;">
    <div style="flex:1;min-width:220px;padding:10px 12px;border-radius:8px;background:var(--canvas);border:1px solid var(--hairline);font-size:12px;">
      Current File: <strong id="sc-deck-file" class="font-mono-data"><?= htmlspecialchars($settings['capability_deck_filename'] ?: 'None uploaded yet', ENT_QUOTES, 'UTF-8') ?></strong>
      <span id="sc-deck-ver" class="font-mono-data" style="color:var(--muted);margin-left:8px;"><?= htmlspecialchars($settings['capability_deck_version'], ENT_QUOTES, 'UTF-8') ?></span>
    </div>
    <input id="sc-deck-ver-in" class="mc-input" style="width:140px;" placeholder="Version (e.g. v2.5)" />
    <input id="sc-deck-pdf" type="file" accept="application/pdf,.pdf" class="mc-input" style="width:240px;" />
    <button type="button" class="mc-btn" onclick="uploadDeckPdf()">Upload Deck PDF</button>
  </div>
</div>

<script>
const SC_STATE = <?= json_encode($settings, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?>;
const SC_PROHIBITED = ['dGFua2Vy', 'cHVtcG1hbg==', 'b2lsL2NoZW0=', 'dmxjYw=='];

function renderRanks() {
  const wrap = document.getElementById('sc-ranks-wrap');
  wrap.innerHTML = SC_STATE.urgent_ranks.map((r, i) => `
    <span class="mc-badge" style="gap:6px;">
      ${mcEscapeHtml(r)}
      <button type="button" onclick="SC_STATE.urgent_ranks.splice(${i},1); renderRanks();" style="border:none;background:none;color:var(--crimson);font-weight:800;cursor:pointer;">&times;</button>
    </span>
  `).join('');
}

function addUrgentRank() {
  const inp = document.getElementById('sc-new-rank');
  const val = (inp.value || '').trim();
  if (!val) return;
  if (SC_PROHIBITED.some((b) => val.toLowerCase().includes(atob(b)))) {
    mcShowToast('Blocked: prohibited fleet term detected.', 'error');
    return;
  }
  SC_STATE.urgent_ranks.push(val);
  inp.value = '';
  renderRanks();
}

async function saveSiteControls() {
  const res = await fetch('api/site-controls.php', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
    body: JSON.stringify({
      csrf_token: window.MC_CSRF,
      action: 'save_settings',
      desk_online: document.getElementById('sc-desk-online').checked,
      active_wave: document.getElementById('sc-wave').value,
      urgent_ranks: SC_STATE.urgent_ranks,
      whatsapp_b2b: document.getElementById('sc-wa-b2b').value.trim(),
      wechat_b2b: document.getElementById('sc-wechat').value.trim(),
      whatsapp_seafarer: document.getElementById('sc-wa-b2c').value.trim(),
      youtube_vetting_id: document.getElementById('sc-yt-vetting').value.trim(),
      youtube_hq_tour_id: document.getElementById('sc-yt-hq').value.trim(),
      youtube_dmw_fast_id: document.getElementById('sc-yt-dmw').value.trim(),
    })
  });
  const data = await res.json();
  if (!res.ok || !data.ok) { mcShowToast(data.error || 'Sync failed.', 'error'); return; }
  mcShowToast('Site Controls synced to /api/site-blocks.php.');
}

async function uploadDeckPdf() {
  const file = document.getElementById('sc-deck-pdf')?.files?.[0];
  if (!file) { mcShowToast('Select a PDF file first.', 'amber'); return; }
  const fd = new FormData();
  fd.append('csrf_token', window.MC_CSRF);
  fd.append('action', 'upload_deck');
  fd.append('deck_version', document.getElementById('sc-deck-ver-in').value.trim() || 'v1.0');
  fd.append('deck_pdf', file);
  const res = await fetch('api/site-controls.php', { method: 'POST', body: fd, headers: { 'Accept': 'application/json' } });
  const data = await res.json();
  if (!res.ok || !data.ok) { mcShowToast(data.error || 'Upload failed.', 'error'); return; }
  document.getElementById('sc-deck-file').textContent = data.settings.capability_deck_filename;
  document.getElementById('sc-deck-ver').textContent = data.settings.capability_deck_version;
  mcShowToast('Capability Deck PDF stored outside webroot.');
}

renderRanks();
</script>

<?php mc_render_footer(); ?>

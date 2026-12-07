<?php
declare(strict_types=1);

require_once __DIR__ . '/_auth.php';
require_once __DIR__ . '/_helpers.php';
require_once __DIR__ . '/_layout.php';

$user = require_permission('compliance.manage', false);
$pdo = sssi_db();
$perms = is_array($user['permissions'] ?? null) ? $user['permissions'] : [];
$pendingOpsCount = in_array('intake.review_approve', $perms, true) ? mc_count_pending_intake($pdo) : 0;

$reqs = $pdo->query('SELECT * FROM privacy_requests ORDER BY created_at DESC, id DESC')->fetchAll();
$logs = $pdo->query('SELECT * FROM audit_logs ORDER BY id DESC LIMIT 250')->fetchAll();

mc_render_header($user, 'compliance', 'RA 10173 DPO Queue & Audit Vault', $pendingOpsCount);
?>

<div class="mc-card" style="margin-bottom:20px;">
  <div class="mc-card-head">
    <div>
      <h3>RA 10173 Data Privacy Request Queue (DPO Portal)</h3>
      <div style="font-size:11px;color:var(--muted);">Executing deletion scrubs PII, deletes CVs from <span class="font-mono-data">sssi_uploads/</span>, and removes the profile from the Public Matrix.</div>
    </div>
    <span class="mc-badge mc-badge-red">DPO CONTROLLED</span>
  </div>
  <div id="dpo-list">
    <?php if ($reqs === []): ?>
      <div style="padding:24px;text-align:center;font-size:12px;color:var(--muted);">No RA 10173 privacy requests in queue.</div>
    <?php else: foreach ($reqs as $r): $isRes = ($r['status'] === 'resolved'); ?>
      <div id="dpo-row-<?= (int) $r['id'] ?>" style="padding:14px 20px;border-bottom:1px solid var(--hairline);display:flex;flex-wrap:wrap;justify-content:space-between;align-items:center;gap:12px;font-size:12px;">
        <div style="max-width:720px;">
          <div style="display:flex;gap:6px;align-items:center;flex-wrap:wrap;">
            <strong class="font-mono-data"><?= htmlspecialchars((string) $r['ref_code'], ENT_QUOTES, 'UTF-8') ?></strong>
            <span class="mc-badge <?= $r['request_type'] === 'deletion' ? 'mc-badge-red' : '' ?>"><?= htmlspecialchars(strtoupper((string) $r['request_type']), ENT_QUOTES, 'UTF-8') ?></span>
            <span id="dpo-status-<?= (int) $r['id'] ?>" class="mc-badge <?= $isRes ? 'mc-badge-green' : 'mc-badge-amber' ?>"><?= htmlspecialchars(strtoupper((string) $r['status']), ENT_QUOTES, 'UTF-8') ?></span>
            <span class="font-mono-data" style="font-size:10px;color:var(--muted);"><?= htmlspecialchars((string) $r['created_at'], ENT_QUOTES, 'UTF-8') ?></span>
          </div>
          <div style="font-weight:700;margin-top:4px;"><?= htmlspecialchars((string) $r['requester_name'], ENT_QUOTES, 'UTF-8') ?> (<?= htmlspecialchars((string) $r['requester_email'], ENT_QUOTES, 'UTF-8') ?>)</div>
          <div style="color:var(--muted);margin-top:2px;"><?= htmlspecialchars((string) $r['details'], ENT_QUOTES, 'UTF-8') ?></div>
        </div>
        <div id="dpo-actions-<?= (int) $r['id'] ?>">
          <?php if ($isRes): ?>
            <span style="color:var(--emerald);font-weight:700;">&#10003; Resolved</span>
          <?php elseif ($r['request_type'] === 'deletion'): ?>
            <button type="button" class="mc-btn mc-btn-primary mc-btn-sm" onclick="executeDpoDeletion(<?= (int) $r['id'] ?>)">Execute RA 10173 Deletion &amp; CV Purge</button>
          <?php else: ?>
            <button type="button" class="mc-btn mc-btn-sm" onclick="resolveDpoTicket(<?= (int) $r['id'] ?>)">Mark Resolved</button>
          <?php endif; ?>
        </div>
      </div>
    <?php endforeach; endif; ?>
  </div>
</div>

<div class="mc-card">
  <div class="mc-card-head">
    <div>
      <h3>Immutable Security &amp; Access Audit Vault</h3>
      <div style="font-size:11px;color:var(--muted);">Records logins, intake decisions, CV downloads, CSV exports, CMS updates, RBAC edits, and DPO erasures.</div>
    </div>
    <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;">
      <input id="audit-search" class="mc-input" style="width:200px;" placeholder="Filter logs..." oninput="filterAuditRows()" />
      <form method="post" action="api/compliance.php" style="margin:0;">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(mc_csrf_token(), ENT_QUOTES, 'UTF-8') ?>" />
        <input type="hidden" name="action" value="export_audit_csv" />
        <button type="submit" class="mc-btn mc-btn-sm">Export Audit CSV</button>
      </form>
    </div>
  </div>
  <div class="mc-table-wrap">
    <table class="mc-table">
      <thead><tr><th>Timestamp (UTC)</th><th>Staff Actor</th><th>Action</th><th>Target</th><th>Details</th><th>IP</th></tr></thead>
      <tbody id="audit-tbody">
        <?php foreach ($logs as $l): ?>
          <tr class="audit-row" data-hay="<?= htmlspecialchars(strtolower($l['actor_label'] . ' ' . $l['action'] . ' ' . $l['target'] . ' ' . ($l['details'] ?? '')), ENT_QUOTES, 'UTF-8') ?>">
            <td class="font-mono-data" style="font-size:11px;color:var(--muted);white-space:nowrap;"><?= htmlspecialchars((string) $l['created_at'], ENT_QUOTES, 'UTF-8') ?></td>
            <td style="font-weight:600;white-space:nowrap;"><?= htmlspecialchars((string) $l['actor_label'], ENT_QUOTES, 'UTF-8') ?></td>
            <td><span class="mc-badge"><?= htmlspecialchars((string) $l['action'], ENT_QUOTES, 'UTF-8') ?></span></td>
            <td class="font-mono-data" style="font-size:11px;"><?= htmlspecialchars((string) $l['target'], ENT_QUOTES, 'UTF-8') ?></td>
            <td style="color:var(--muted);"><?= htmlspecialchars((string) ($l['details'] ?? ''), ENT_QUOTES, 'UTF-8') ?></td>
            <td class="font-mono-data" style="font-size:10px;color:var(--muted);"><?= htmlspecialchars((string) ($l['ip_address'] ?? ''), ENT_QUOTES, 'UTF-8') ?></td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>

<script>
function filterAuditRows() {
  const q = (document.getElementById('audit-search').value || '').toLowerCase().trim();
  document.querySelectorAll('.audit-row').forEach((tr) => {
    tr.style.display = (!q || (tr.getAttribute('data-hay') || '').includes(q)) ? '' : 'none';
  });
}

async function executeDpoDeletion(id) {
  if (!confirm('Permanently scrub PII and purge uploaded CV from sssi_uploads/ under RA 10173?')) return;
  const res = await fetch('api/compliance.php', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
    body: JSON.stringify({ csrf_token: window.MC_CSRF, action: 'execute_deletion', request_id: id })
  });
  const data = await res.json();
  if (!res.ok || !data.ok) { mcShowToast(data.error || 'Deletion failed.', 'error'); return; }
  document.getElementById('dpo-status-' + id).textContent = 'RESOLVED';
  document.getElementById('dpo-status-' + id).className = 'mc-badge mc-badge-green';
  document.getElementById('dpo-actions-' + id).innerHTML = '<span style="color:var(--emerald);font-weight:700;">&#10003; Resolved</span>';
  mcShowToast('Executed RA 10173 PII scrub & CV purge.');
}

async function resolveDpoTicket(id) {
  const res = await fetch('api/compliance.php', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
    body: JSON.stringify({ csrf_token: window.MC_CSRF, action: 'resolve_ticket', request_id: id })
  });
  const data = await res.json();
  if (!res.ok || !data.ok) { mcShowToast(data.error || 'Resolve failed.', 'error'); return; }
  document.getElementById('dpo-status-' + id).textContent = 'RESOLVED';
  document.getElementById('dpo-status-' + id).className = 'mc-badge mc-badge-green';
  document.getElementById('dpo-actions-' + id).innerHTML = '<span style="color:var(--emerald);font-weight:700;">&#10003; Resolved</span>';
  mcShowToast('Privacy ticket marked resolved.');
}
</script>

<?php mc_render_footer(); ?>

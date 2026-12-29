<?php
declare(strict_types=1);

/**
 * Sea Sunshine Shipping, Inc. — Seafarer Intake Queue
 * Core function: review incoming seafarer applications and approve or reject them into the Standby Pool.
 */

require_once __DIR__ . '/_auth.php';
require_once __DIR__ . '/_helpers.php';
require_once __DIR__ . '/_layout.php';

$user = require_permission('intake.review_approve', false);
$config = sssi_load_config();
$pdo = sssi_db($config);

$rows = array_map(
    static fn (array $r): array => mc_decrypt_seafarer_row($r, $config),
    $pdo->query(
        "SELECT id, ref_id, full_name, rank_title, department, vessel_class, availability_window,
                phone_whatsapp, email, cv_filename, notes, created_at
         FROM seafarers
         WHERE approval_status = 'pending_ops'
         ORDER BY created_at DESC, id DESC"
    )->fetchAll()
);

mc_render_header($user, 'intake', 'Intake Queue', count($rows));
?>

<div class="mc-card">
  <div class="mc-card-head">
    <div>
      <h3>Incoming Seafarer Applications (<?= count($rows) ?>)</h3>
      <div style="font-size:11px;color:var(--muted);">Review new applicants and release qualified seafarers into Stage 1 of the Standby Pool.</div>
    </div>
    <span class="mc-badge <?= count($rows) > 0 ? 'mc-badge-red' : 'mc-badge-green' ?>"><?= count($rows) ?> PENDING</span>
  </div>
  <div class="mc-table-wrap">
    <table class="mc-table">
      <thead>
        <tr>
          <th>Ref ID &amp; Submitted</th>
          <th>Applicant</th>
          <th>Rank &amp; Vessel Class</th>
          <th>Availability</th>
          <th>Resume / CV</th>
          <th style="text-align:right;">Decision</th>
        </tr>
      </thead>
      <tbody id="intake-tbody">
        <?php if ($rows === []): ?>
          <tr>
            <td colspan="6" style="text-align:center;padding:34px;color:var(--muted);">
              No pending seafarer applications in queue.
            </td>
          </tr>
        <?php else: foreach ($rows as $r): ?>
          <tr id="intake-row-<?= (int) $r['id'] ?>">
            <td class="font-mono-data">
              <div style="font-weight:700;color:var(--crimson);"><?= htmlspecialchars((string) $r['ref_id'], ENT_QUOTES, 'UTF-8') ?></div>
              <div style="font-size:10px;color:var(--muted);"><?= htmlspecialchars((string) $r['created_at'], ENT_QUOTES, 'UTF-8') ?></div>
            </td>
            <td>
              <div style="font-weight:700;"><?= htmlspecialchars((string) $r['full_name'], ENT_QUOTES, 'UTF-8') ?></div>
              <div style="font-size:11px;color:var(--muted);"><?= htmlspecialchars((string) $r['phone_whatsapp'], ENT_QUOTES, 'UTF-8') ?> &bull; <?= htmlspecialchars((string) $r['email'], ENT_QUOTES, 'UTF-8') ?></div>
            </td>
            <td>
              <div style="font-weight:700;"><?= htmlspecialchars((string) $r['rank_title'], ENT_QUOTES, 'UTF-8') ?></div>
              <div style="font-size:11px;color:var(--muted);"><?= htmlspecialchars((string) $r['vessel_class'], ENT_QUOTES, 'UTF-8') ?> &bull; <?= htmlspecialchars((string) $r['department'], ENT_QUOTES, 'UTF-8') ?></div>
            </td>
            <td class="font-mono-data"><?= htmlspecialchars((string) $r['availability_window'], ENT_QUOTES, 'UTF-8') ?></td>
            <td>
              <?php if (!empty($r['cv_filename'])): ?>
                <a href="api/download-cv.php?id=<?= (int) $r['id'] ?>&quarantine=1" target="_blank" rel="noopener noreferrer" class="mc-btn mc-btn-sm">View CV &nearr;</a>
              <?php else: ?>
                <span class="mc-badge">No CV</span>
              <?php endif; ?>
            </td>
            <td style="text-align:right;white-space:nowrap;">
              <button type="button" class="mc-btn mc-btn-emerald mc-btn-sm" onclick="approveIntake(<?= (int) $r['id'] ?>, <?= htmlspecialchars(json_encode((string) $r['full_name']), ENT_QUOTES, 'UTF-8') ?>)">Approve</button>
              <button type="button" class="mc-btn mc-btn-danger mc-btn-sm" onclick="openRejectModal(<?= (int) $r['id'] ?>, <?= htmlspecialchars(json_encode((string) $r['full_name']), ENT_QUOTES, 'UTF-8') ?>)">Reject</button>
            </td>
          </tr>
        <?php endforeach; endif; ?>
      </tbody>
    </table>
  </div>
</div>

<script>
async function approveIntake(id, name) {
  if (!confirm(`Approve ${name} and move them into Stage 1 of the Standby Pool?`)) return;
  const res = await fetch('api/approve-intake.php', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
    body: JSON.stringify({ csrf_token: window.MC_CSRF, action: 'approve', seafarer_id: id })
  });
  const data = await res.json();
  if (!res.ok || !data.ok) {
    mcShowToast(data.error || 'Approval failed.', 'error');
    return;
  }
  const row = document.getElementById('intake-row-' + id);
  if (row) row.remove();
  mcShowToast(`Approved ${name} into Standby Pool.`);
}

function openRejectModal(id, name) {
  mcOpenModal(`
    <div class="mc-card-head">
      <h3>Reject Application — ${mcEscapeHtml(name)}</h3>
      <button type="button" class="mc-btn mc-btn-sm" onclick="mcCloseModal()">&times;</button>
    </div>
    <div style="padding:18px;">
      <p style="margin:0 0 12px;font-size:12px;color:var(--muted);">
        Provide a brief reason for declining this application. Any uploaded CV file will be permanently removed.
      </p>
      <label class="mc-label" for="reject-reason-input">Rejection Reason *</label>
      <textarea id="reject-reason-input" class="mc-textarea" rows="3" placeholder="e.g., Duplicate profile, incomplete sea service, or rank mismatch"></textarea>
    </div>
    <div style="padding:12px 18px;border-top:1px solid var(--hairline);background:var(--canvas);display:flex;justify-content:flex-end;gap:8px;">
      <button type="button" class="mc-btn" onclick="mcCloseModal()">Cancel</button>
      <button type="button" class="mc-btn mc-btn-primary" onclick="submitRejectIntake(${id}, ${JSON.stringify(name)})">Confirm Rejection</button>
    </div>
  `, '520px');
}

async function submitRejectIntake(id, name) {
  const reason = (document.getElementById('reject-reason-input')?.value || '').trim();
  if (!reason) {
    mcShowToast('A rejection reason is required.', 'error');
    return;
  }
  const res = await fetch('api/approve-intake.php', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
    body: JSON.stringify({ csrf_token: window.MC_CSRF, action: 'reject', seafarer_id: id, rejection_note: reason })
  });
  const data = await res.json();
  if (!res.ok || !data.ok) {
    mcShowToast(data.error || 'Rejection failed.', 'error');
    return;
  }
  mcCloseModal();
  const row = document.getElementById('intake-row-' + id);
  if (row) row.remove();
  mcShowToast(`Rejected ${name}.`, 'amber');
}
</script>

<?php mc_render_footer(); ?>

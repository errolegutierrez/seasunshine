<?php
declare(strict_types=1);

require_once __DIR__ . '/_auth.php';
require_once __DIR__ . '/_helpers.php';
require_once __DIR__ . '/_layout.php';

$user = require_permission('rbac.manage', false);
$pdo = sssi_db();
$perms = is_array($user['permissions'] ?? null) ? $user['permissions'] : [];
$pendingOpsCount = in_array('intake.review_approve', $perms, true) ? mc_count_pending_intake($pdo) : 0;

mc_render_header($user, 'rbac', 'Staff Directory & Dynamic RBAC Matrix', $pendingOpsCount);
?>

<div style="display:flex;gap:8px;margin-bottom:16px;">
  <button type="button" id="tab-btn-staff" class="mc-btn mc-btn-primary" onclick="switchRbacTab('staff')">1. Staff Directory (Argon2id + 2FA)</button>
  <button type="button" id="tab-btn-matrix" class="mc-btn" onclick="switchRbacTab('matrix')">2. Live Role-Permission Matrix</button>
</div>

<div id="rbac-tab-staff">
  <div class="mc-card">
    <div class="mc-card-head">
      <h3>SSSI Staff Accounts</h3>
      <button type="button" class="mc-btn mc-btn-primary mc-btn-sm" onclick="openCreateStaffModal()">+ Add Staff Member</button>
    </div>
    <div class="mc-table-wrap">
      <table class="mc-table">
        <thead><tr><th>Staff Member</th><th>Role</th><th>2FA Status</th><th>Account Status</th><th>Last Login</th><th style="text-align:right;">Actions</th></tr></thead>
        <tbody id="staff-tbody"></tbody>
      </table>
    </div>
  </div>
</div>

<div id="rbac-tab-matrix" style="display:none;">
  <div class="mc-card">
    <div class="mc-card-head">
      <div>
        <h3>Dynamic Role-Permission Matrix (Enforced Live via <span class="font-mono-data">require_permission()</span>)</h3>
        <div style="font-size:11px;color:var(--muted);">System roles and admin self-management (<span class="font-mono-data">rbac.manage</span>) are anti-lockout protected.</div>
      </div>
      <button type="button" class="mc-btn mc-btn-primary mc-btn-sm" onclick="openCreateRoleModal()">+ Create Custom Role</button>
    </div>
    <div id="matrix-wrap" class="mc-table-wrap"></div>
  </div>
</div>

<script>
const RBAC_STATE = { users: [], roles: [], catalog: {}, currentUserId: <?= (int) $user['id'] ?> };

function switchRbacTab(tab) {
  document.getElementById('rbac-tab-staff').style.display = tab === 'staff' ? 'block' : 'none';
  document.getElementById('rbac-tab-matrix').style.display = tab === 'matrix' ? 'block' : 'none';
  document.getElementById('tab-btn-staff').className = 'mc-btn ' + (tab === 'staff' ? 'mc-btn-primary' : '');
  document.getElementById('tab-btn-matrix').className = 'mc-btn ' + (tab === 'matrix' ? 'mc-btn-primary' : '');
}

async function loadRbac() {
  const res = await fetch('api/rbac.php', { headers: { 'Accept': 'application/json' } });
  const data = await res.json();
  if (!res.ok || !data.ok) { mcShowToast(data.error || 'Failed to load RBAC.', 'error'); return; }
  RBAC_STATE.users = data.users;
  RBAC_STATE.roles = data.roles;
  RBAC_STATE.catalog = data.permission_catalog;
  renderStaff();
  renderMatrix();
}

function renderStaff() {
  const tb = document.getElementById('staff-tbody');
  tb.innerHTML = RBAC_STATE.users.map((u) => `
    <tr>
      <td>
        <div style="font-weight:700;">${mcEscapeHtml(u.name)}</div>
        <div class="font-mono-data" style="font-size:11px;color:var(--muted);">${mcEscapeHtml(u.email)}</div>
      </td>
      <td>
        <select class="mc-select" style="width:auto;" onchange="updateStaffQuick(${u.id}, {role_id: Number(this.value), is_active: ${u.is_active}})">
          ${RBAC_STATE.roles.map((r) => `<option value="${r.id}" ${Number(r.id) === Number(u.role_id) ? 'selected' : ''}>${mcEscapeHtml(r.label)}</option>`).join('')}
        </select>
      </td>
      <td><span class="mc-badge ${u.totp_enabled ? 'mc-badge-green' : 'mc-badge-amber'}">${u.totp_enabled ? 'TOTP ACTIVE' : 'ENROLLING'}</span></td>
      <td><span class="mc-badge ${u.is_active ? 'mc-badge-green' : 'mc-badge-red'}">${u.is_active ? 'ACTIVE' : 'SUSPENDED'}</span></td>
      <td class="font-mono-data" style="font-size:11px;color:var(--muted);">${mcEscapeHtml(u.last_login || 'Never')}</td>
      <td style="text-align:right;white-space:nowrap;">
        <button type="button" class="mc-btn mc-btn-sm" onclick="updateStaffQuick(${u.id}, {role_id: ${u.role_id}, is_active: ${u.is_active}, reset_2fa: true})">Reset 2FA</button>
        <button type="button" class="mc-btn mc-btn-sm ${u.is_active ? 'mc-btn-danger' : 'mc-btn-emerald'}" onclick="updateStaffQuick(${u.id}, {role_id: ${u.role_id}, is_active: ${!u.is_active}})">
          ${u.is_active ? 'Suspend' : 'Activate'}
        </button>
      </td>
    </tr>
  `).join('');
}

function renderMatrix() {
  const roles = RBAC_STATE.roles;
  const keys = Object.keys(RBAC_STATE.catalog);
  document.getElementById('matrix-wrap').innerHTML = `
    <table class="mc-table">
      <thead>
        <tr>
          <th>Permission Key &amp; Description</th>
          ${roles.map((r) => `
            <th style="text-align:center;">
              <div>${mcEscapeHtml(r.label)}</div>
              <div class="font-mono-data" style="font-size:9px;color:var(--muted);">${mcEscapeHtml(r.slug)}${r.is_system ? ' (SYSTEM)' : ''}</div>
              ${!r.is_system ? `<button type="button" onclick="deleteCustomRole(${r.id})" style="margin-top:4px;border:none;background:none;color:var(--crimson);font-size:10px;cursor:pointer;font-weight:700;">Delete Role</button>` : ''}
            </th>
          `).join('')}
        </tr>
      </thead>
      <tbody>
        ${keys.map((pk) => `
          <tr>
            <td>
              <div class="font-mono-data" style="font-weight:700;font-size:11px;color:var(--crimson);">${mcEscapeHtml(pk)}</div>
              <div style="font-size:11px;color:var(--muted);">${mcEscapeHtml(RBAC_STATE.catalog[pk])}</div>
            </td>
            ${roles.map((r) => {
              const has = (r.permissions || []).includes(pk);
              return `
                <td style="text-align:center;">
                  <input type="checkbox" ${has ? 'checked' : ''} onchange="togglePerm(${r.id}, '${pk}', this.checked, this)" style="width:16px;height:16px;accent-color:var(--crimson);cursor:pointer;" />
                </td>
              `;
            }).join('')}
          </tr>
        `).join('')}
      </tbody>
    </table>
  `;
}

async function togglePerm(roleId, permKey, enabled, cb) {
  const res = await fetch('api/rbac.php', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
    body: JSON.stringify({ csrf_token: window.MC_CSRF, action: 'toggle_permission', role_id: roleId, permission_key: permKey, enabled })
  });
  const data = await res.json();
  if (!res.ok || !data.ok) {
    cb.checked = !enabled;
    mcShowToast(data.error || 'Permission change blocked.', 'error');
    return;
  }
  RBAC_STATE.roles = data.roles;
  mcShowToast(`Updated ${permKey}.`);
}

async function updateStaffQuick(userId, opts) {
  const res = await fetch('api/rbac.php', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
    body: JSON.stringify({ csrf_token: window.MC_CSRF, action: 'update_user', user_id: userId, ...opts })
  });
  const data = await res.json();
  if (!res.ok || !data.ok) { mcShowToast(data.error || 'Update blocked.', 'error'); renderStaff(); return; }
  RBAC_STATE.users = data.users;
  renderStaff();
  if (data.totp_provisioning) {
    showTotpModal(data.totp_provisioning);
  } else {
    mcShowToast('Staff account updated.');
  }
}

function showTotpModal(prov) {
  mcOpenModal(`
    <div class="mc-card-head"><h3>2FA Provisioning Credentials</h3><button type="button" class="mc-btn mc-btn-sm" onclick="mcCloseModal()">&times;</button></div>
    <div style="padding:18px;font-size:12px;">
      <p style="margin:0 0 10px;color:var(--muted);">Share this Base32 key or otpauth URI with the staff member to enroll their authenticator app on first login:</p>
      <div class="font-mono-data" style="padding:10px;border:1px solid var(--hairline);border-radius:8px;background:var(--canvas);word-break:break-all;margin-bottom:8px;">Secret: ${mcEscapeHtml(prov.secret)}</div>
      <div class="font-mono-data" style="padding:10px;border:1px solid var(--hairline);border-radius:8px;background:var(--canvas);word-break:break-all;">URI: ${mcEscapeHtml(prov.uri)}</div>
    </div>
  `, '560px');
}

function openCreateStaffModal() {
  mcOpenModal(`
    <div class="mc-card-head"><h3>Add Staff Account</h3><button type="button" class="mc-btn mc-btn-sm" onclick="mcCloseModal()">&times;</button></div>
    <div style="padding:18px;display:flex;flex-direction:column;gap:10px;">
      <div><label class="mc-label">Full Name *</label><input id="cu-name" class="mc-input" /></div>
      <div><label class="mc-label">SSSI Email *</label><input id="cu-email" type="email" class="mc-input" /></div>
      <div><label class="mc-label">Assign Role *</label><select id="cu-role" class="mc-select">${RBAC_STATE.roles.map((r) => `<option value="${r.id}">${mcEscapeHtml(r.label)}</option>`).join('')}</select></div>
      <div><label class="mc-label">Initial Password (min 10 chars) *</label><input id="cu-pass" type="password" class="mc-input" /></div>
    </div>
    <div style="padding:12px 18px;border-top:1px solid var(--hairline);background:var(--canvas);display:flex;justify-content:flex-end;gap:8px;">
      <button type="button" class="mc-btn" onclick="mcCloseModal()">Cancel</button>
      <button type="button" class="mc-btn mc-btn-primary" onclick="submitCreateStaff()">Create Staff Account</button>
    </div>
  `, '500px');
}

async function submitCreateStaff() {
  const res = await fetch('api/rbac.php', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
    body: JSON.stringify({
      csrf_token: window.MC_CSRF, action: 'create_user',
      name: document.getElementById('cu-name').value.trim(),
      email: document.getElementById('cu-email').value.trim(),
      role_id: Number(document.getElementById('cu-role').value),
      password: document.getElementById('cu-pass').value
    })
  });
  const data = await res.json();
  if (!res.ok || !data.ok) { mcShowToast(data.error || 'Create failed.', 'error'); return; }
  RBAC_STATE.users = data.users;
  renderStaff();
  mcCloseModal();
  if (data.totp_provisioning) showTotpModal(data.totp_provisioning);
  mcShowToast('Staff member created.');
}

function openCreateRoleModal() {
  mcOpenModal(`
    <div class="mc-card-head"><h3>Create Custom Role</h3><button type="button" class="mc-btn mc-btn-sm" onclick="mcCloseModal()">&times;</button></div>
    <div style="padding:18px;display:flex;flex-direction:column;gap:10px;">
      <div><label class="mc-label">Role Slug (lowercase a-z, 0-9, _)</label><input id="cr-slug" class="mc-input font-mono-data" placeholder="e.g., docs_officer" /></div>
      <div><label class="mc-label">Display Label</label><input id="cr-label" class="mc-input" placeholder="e.g., Documentation Officer" /></div>
    </div>
    <div style="padding:12px 18px;border-top:1px solid var(--hairline);background:var(--canvas);display:flex;justify-content:flex-end;gap:8px;">
      <button type="button" class="mc-btn" onclick="mcCloseModal()">Cancel</button>
      <button type="button" class="mc-btn mc-btn-primary" onclick="submitCreateRole()">Create Role</button>
    </div>
  `, '460px');
}

async function submitCreateRole() {
  const res = await fetch('api/rbac.php', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
    body: JSON.stringify({
      csrf_token: window.MC_CSRF, action: 'create_role',
      slug: document.getElementById('cr-slug').value.trim(),
      label: document.getElementById('cr-label').value.trim(),
      permissions: []
    })
  });
  const data = await res.json();
  if (!res.ok || !data.ok) { mcShowToast(data.error || 'Failed to create role.', 'error'); return; }
  RBAC_STATE.roles = data.roles;
  renderMatrix();
  renderStaff();
  mcCloseModal();
  mcShowToast('Custom role created.');
}

async function deleteCustomRole(roleId) {
  if (!confirm('Delete this custom role?')) return;
  const res = await fetch('api/rbac.php', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
    body: JSON.stringify({ csrf_token: window.MC_CSRF, action: 'delete_role', role_id: roleId })
  });
  const data = await res.json();
  if (!res.ok || !data.ok) { mcShowToast(data.error || 'Delete blocked.', 'error'); return; }
  RBAC_STATE.roles = data.roles;
  renderMatrix();
  mcShowToast('Custom role deleted.', 'amber');
}

loadRbac();
</script>

<?php mc_render_footer(); ?>

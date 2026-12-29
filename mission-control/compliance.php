<?php
declare(strict_types=1);

/**
 * Sea Sunshine Shipping, Inc. — Unified Compliance Dashboard
 * Strictly controlled by live RBAC permission: compliance.manage
 *
 * Consolidates:
 * 1. Regulatory Overview & Verified Statutory Registry (DMW, ISO 9001, MARINA, MLC 2006)
 * 2. RA 10173 Data Privacy Act & GDPR DPO Queue (Deletions, Retention, Consent Audit)
 * 3. RA 12021 Magna Carta of Filipino Seafarers (Sec. 31 Zero Fee, Sec. 57 PEME / Third-Doctor Audit & STCW Expiry Radar)
 * 4. 2026 DMW 150-Day Discretionary Provisional Principal Accreditation Tracker
 * 5. Security Posture, Encryption, 2FA Coverage, Login Lockouts, RBAC Denials & 72h Shortlist Tokens
 * 6. Immutable HMAC-SHA512 Security & Compliance Audit Vault
 */

require_once __DIR__ . '/_auth.php';
require_once __DIR__ . '/_helpers.php';
require_once __DIR__ . '/_layout.php';

$user = require_permission('compliance.manage', false);
$config = sssi_load_config();
$pdo = sssi_db($config);
$perms = is_array($user['permissions'] ?? null) ? $user['permissions'] : [];
$canRbac = in_array('rbac.manage', $perms, true);
$pendingOpsCount = in_array('intake.review_approve', $perms, true) ? mc_count_pending_intake($pdo) : 0;

$csrfToken = mc_csrf_token();
$nowUtc = time();
$todayMidnight = strtotime(gmdate('Y-m-d') . ' 00:00:00 UTC') ?: $nowUtc;
$since24h = gmdate('Y-m-d H:i:s', $nowUtc - 86400);
$retentionCutoff = gmdate('Y-m-d H:i:s', $nowUtc - (730 * 86400));

// 1. RA 10173 Privacy Requests (DPO Queue)
$privacyReqs = $pdo->query('SELECT * FROM privacy_requests ORDER BY created_at DESC, id DESC')->fetchAll();
$openDpoCount = 0;
$openDeletionCount = 0;
$resolvedDpoCount = 0;
foreach ($privacyReqs as $req) {
    if (($req['status'] ?? '') === 'resolved') {
        $resolvedDpoCount++;
    } else {
        $openDpoCount++;
        if (($req['request_type'] ?? '') === 'deletion') {
            $openDeletionCount++;
        }
    }
}

// 2. Approved Seafarers for RA 12021 Medical Audit, Consent Audit & 7-Doc Expiry Radar
// Quarantine invariant: strictly approval_status = 'approved'
$approvedSeafarers = $pdo->query(
    "SELECT id, ref_id, anon_code, full_name, rank_title, department, vessel_class,
            vetting_stage, peme_clinic, peme_status, peme_date, third_doctor_log,
            dpa_consent_at, created_at,
            passport_expiry, sirb_expiry, coc_cop_expiry, visa_us_expiry,
            visa_schengen_expiry, medical_expiry, opito_bosiet_expiry
     FROM seafarers
     WHERE approval_status = 'approved'
     ORDER BY id DESC"
)->fetchAll();

$quarantineCount = mc_count_pending_intake($pdo);
$totalApproved = count($approvedSeafarers);
$consentRecordedCount = 0;
$retentionReviewCount = 0;
$pemeCounts = ['fit' => 0, 'pending' => 0, 'unfit' => 0, 'third_doctor' => 0];
$medicalAlerts = [];
$docExpiryRows = [];
$redDocsCount = 0;
$amberDocsCount = 0;
$matrixEligibleCount = 0;

$medicalTableRows = [];
foreach ($approvedSeafarers as $rawSf) {
    $sf = mc_decrypt_seafarer_row($rawSf, $config);
    if (trim((string) ($sf['dpa_consent_at'] ?? '')) !== '') {
        $consentRecordedCount++;
    }
    if ((string) ($sf['created_at'] ?? '') !== '' && (string) $sf['created_at'] < $retentionCutoff) {
        $retentionReviewCount++;
    }

    $peme = (string) ($sf['peme_status'] ?? 'pending');
    if (isset($pemeCounts[$peme])) {
        $pemeCounts[$peme]++;
    }

    $medCalc = mc_expiry_status(isset($sf['medical_expiry']) ? (string) $sf['medical_expiry'] : null);
    if ($peme !== 'fit' || $medCalc['status'] === 'red') {
        $medicalAlerts[] = $sf;
    }

    $expSummary = mc_seafarer_expiry_summary($sf);
    if ($expSummary['status'] === 'red') {
        $redDocsCount++;
    } elseif ($expSummary['status'] === 'amber') {
        $amberDocsCount++;
    }

    if (in_array($expSummary['status'], ['red', 'amber'], true)) {
        $docExpiryRows[] = [
            'id' => (int) $sf['id'],
            'code' => (string) ($sf['anon_code'] ?: $sf['ref_id']),
            'name' => (string) $sf['full_name'],
            'rank' => (string) $sf['rank_title'],
            'vessel' => (string) $sf['vessel_class'],
            'status' => $expSummary['status'],
            'worst_doc' => $expSummary['worst_doc'],
            'min_days' => $expSummary['min_days'],
            'suppressed' => $expSummary['status'] === 'red',
        ];
    }

    if (($sf['vetting_stage'] ?? '') === 'standby' && $expSummary['status'] !== 'red') {
        $matrixEligibleCount++;
    }

    $medicalTableRows[] = [
        'id' => (int) $sf['id'],
        'ref_id' => (string) $sf['ref_id'],
        'anon_code' => (string) ($sf['anon_code'] ?: $sf['ref_id']),
        'full_name' => (string) $sf['full_name'],
        'rank_title' => (string) $sf['rank_title'],
        'vessel_class' => (string) $sf['vessel_class'],
        'peme_status' => $peme,
        'peme_clinic' => (string) ($sf['peme_clinic'] ?? ''),
        'peme_date' => (string) ($sf['peme_date'] ?? ''),
        'medical_expiry' => (string) ($sf['medical_expiry'] ?? ''),
        'medical_exp_status' => $medCalc['status'],
        'medical_exp_days' => $medCalc['days'],
        'third_doctor_log' => (string) ($sf['third_doctor_log'] ?? ''),
    ];
}

usort($docExpiryRows, static fn (array $a, array $b): int => ($a['min_days'] ?? 9999) <=> ($b['min_days'] ?? 9999));

// 3. 2026 DMW 150-Day Provisional Accreditations
try {
    $dmwRaw = $pdo->query(
        'SELECT d.*,
                p.id AS principal_application_id,
                p.app_code AS principal_app_code,
                p.dd_score AS principal_dd_score,
                p.dd_risk_tier AS principal_dd_risk_tier
         FROM dmw_accreditations d
         LEFT JOIN principal_applications p ON p.dmw_accreditation_id = d.id
         ORDER BY d.deadline_150_day ASC, d.id DESC'
    )->fetchAll();
} catch (Throwable) {
    $dmwRaw = $pdo->query('SELECT * FROM dmw_accreditations ORDER BY deadline_150_day ASC, id DESC')->fetchAll();
}
$dmwRows = [];
$dmwActiveCount = 0;
$dmwCriticalCount = 0;
$dmwAmberCount = 0;
foreach ($dmwRaw as $row) {
    $deadline = (string) ($row['deadline_150_day'] ?? '');
    $deadTs = strtotime($deadline . ' 00:00:00 UTC');
    $daysLeft = $deadTs !== false ? (int) round(($deadTs - $todayMidnight) / 86400) : 0;
    $tier = 'green';
    if ((string) $row['stage'] === 'full_accredited') {
        $tier = 'completed';
    } else {
        $dmwActiveCount++;
        if ($daysLeft < 15) {
            $tier = 'red';
            $dmwCriticalCount++;
        } elseif ($daysLeft <= 45) {
            $tier = 'amber';
            $dmwAmberCount++;
        }
    }
    $row['id'] = (int) $row['id'];
    $row['vessel_count'] = (int) $row['vessel_count'];
    $row['days_remaining'] = $daysLeft;
    $row['countdown_tier'] = $tier;
    $dmwRows[] = $row;
}

// 4. Security Posture, Staff 2FA, Login Attempts, RBAC Denials & Tokenized Shortlists
$staffUsers = $pdo->query(
    'SELECT u.id, u.name, u.email, u.totp_enabled, u.is_active, u.last_login, r.slug AS role_slug, r.label AS role_label
     FROM users u
     INNER JOIN roles r ON r.id = u.role_id
     ORDER BY u.id ASC'
)->fetchAll();
$activeStaffCount = 0;
$active2faCount = 0;
foreach ($staffUsers as $su) {
    if ((int) ($su['is_active'] ?? 0) === 1) {
        $activeStaffCount++;
        if ((int) ($su['totp_enabled'] ?? 0) === 1) {
            $active2faCount++;
        }
    }
}

$loginAttempts = $pdo->query('SELECT * FROM login_attempts ORDER BY attempted_at DESC, id DESC LIMIT 100')->fetchAll();
$failed24hStmt = $pdo->prepare('SELECT COUNT(*) FROM login_attempts WHERE was_success = 0 AND attempted_at >= :since');
$failed24hStmt->execute([':since' => $since24h]);
$failedLogins24h = (int) $failed24hStmt->fetchColumn();

$rbacDeniedRows = $pdo->query("SELECT * FROM audit_logs WHERE action = 'RBAC_DENIED' ORDER BY id DESC LIMIT 50")->fetchAll();
$rbacDeniedCount = count($rbacDeniedRows);

$shortlistRows = $pdo->query(
    'SELECT sr.id, sr.token_preview, sr.seafarer_ids_json, sr.expires_at, sr.created_at,
            r.rfq_code, r.company_name, r.vessel_class
     FROM shortlist_rooms sr
     LEFT JOIN rfq_inquiries r ON r.id = sr.rfq_id
     ORDER BY sr.created_at DESC, sr.id DESC
     LIMIT 30'
)->fetchAll();
$activeShortlistsCount = 0;
$nowStr = gmdate('Y-m-d H:i:s');
foreach ($shortlistRows as &$sr) {
    $isExpired = ((string) ($sr['expires_at'] ?? '') <= $nowStr);
    $sr['is_expired'] = $isExpired;
    if (!$isExpired) {
        $activeShortlistsCount++;
    }
    $decodedIds = json_decode((string) ($sr['seafarer_ids_json'] ?? '[]'), true);
    $sr['crew_count'] = is_array($decodedIds) ? count($decodedIds) : 0;
}
unset($sr);

// Cryptographic & cPanel outside-webroot posture checks (never exposes secrets)
$docRootReal = realpath((string) ($_SERVER['DOCUMENT_ROOT'] ?? '')) ?: '';
$uploadDirReal = realpath((string) ($config['UPLOAD_DIR'] ?? '')) ?: (string) ($config['UPLOAD_DIR'] ?? '');
$logDirReal = realpath((string) ($config['LOG_DIR'] ?? '')) ?: (string) ($config['LOG_DIR'] ?? '');
$uploadsIsolated = ($docRootReal === '' || !str_starts_with($uploadDirReal, $docRootReal));
$logsIsolated = ($docRootReal === '' || !str_starts_with($logDirReal, $docRootReal));
$dataKeyActive = sssi_has_active_data_key($config);
$blindKeyActive = !sssi_is_placeholder($config['BLIND_INDEX_KEY'] ?? '');
$auditKeyActive = !sssi_is_placeholder($config['AUDIT_CHAIN_KEY'] ?? '');
$idleMinutes = max(1, (int) round(((int) ($config['MC_IDLE_TIMEOUT_SECONDS'] ?? 1800)) / 60));
$maxAttempts = max(1, (int) ($config['MC_MAX_LOGIN_ATTEMPTS'] ?? 5));
$lockoutMins = max(1, (int) round(((int) ($config['MC_LOCKOUT_SECONDS'] ?? 900)) / 60));

// 5. Immutable Audit Vault & HMAC-SHA512 Chain Integrity
$auditLogs = $pdo->query('SELECT * FROM audit_logs ORDER BY id DESC LIMIT 300')->fetchAll();
$chainStatus = mc_verify_audit_chain($pdo, $config);

mc_render_header($user, 'compliance', 'Compliance, Audits & Security Dashboard', $pendingOpsCount);
?>

<style>
  .comp-hero-bar {
    display: flex;
    flex-wrap: wrap;
    justify-content: space-between;
    align-items: center;
    gap: 12px;
    margin-bottom: 18px;
    padding: 14px 18px;
    background: var(--surface);
    border: 1px solid var(--hairline);
    border-top: 3px solid var(--crimson);
    border-radius: 12px;
  }
  .comp-tab-bar {
    display: flex;
    flex-wrap: wrap;
    gap: 6px;
    margin-bottom: 18px;
    padding: 6px;
    background: var(--surface);
    border: 1px solid var(--hairline);
    border-radius: 12px;
  }
  .comp-tab-btn {
    display: inline-flex;
    align-items: center;
    gap: 7px;
    padding: 8px 13px;
    border-radius: 8px;
    border: 1px solid transparent;
    background: transparent;
    color: var(--muted);
    font-size: 12px;
    font-weight: 700;
    cursor: pointer;
    transition: all 0.14s ease;
  }
  .comp-tab-btn:hover {
    background: var(--stone);
    color: var(--ink);
  }
  .comp-tab-btn.is-active {
    background: var(--crimson-tint);
    border-color: var(--crimson-border);
    color: var(--crimson);
  }
  .comp-panel { display: none; }
  .comp-panel.is-active { display: block; }
  .comp-check-row {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 12px;
    padding: 11px 0;
    border-bottom: 1px solid var(--hairline);
    font-size: 12.5px;
  }
  .comp-check-row:last-child { border-bottom: none; }
  .comp-stat-pill {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    padding: 4px 10px;
    border-radius: 999px;
    font-family: 'JetBrains Mono', monospace;
    font-size: 10px;
    font-weight: 700;
    background: var(--stone);
    border: 1px solid var(--hairline);
    color: var(--ink);
  }
</style>

<!-- Top Role Governance & Quick Export Command Strip -->
<div class="comp-hero-bar">
  <div>
    <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
      <span class="mc-badge mc-badge-red">COMPLIANCE ROLE CONTROLLED</span>
      <span class="font-mono-data" style="font-size:11px;color:var(--muted);">Permission: compliance.manage</span>
      <span class="mc-badge <?= $chainStatus['verified'] ? 'mc-badge-green' : 'mc-badge-red' ?>" id="hero-chain-badge">
        <?= $chainStatus['verified'] ? 'HMAC-SHA512 AUDIT CHAIN VERIFIED' : 'AUDIT CHAIN ALERT' ?>
      </span>
    </div>
    <div style="font-size:12.5px;color:var(--muted);margin-top:6px;">
      Unified oversight for <strong>RA 10173 (DPA/GDPR)</strong>, <strong>RA 12021 (Sec. 31 &amp; 57)</strong>, <strong>2026 DMW 150-Day Rules</strong>, <strong>ISO 9001 (PH187-QC / TQCSI &bull; JAS-ANZ)</strong>, <strong>MARINA MC DS-2020-02</strong>, and system security.
    </div>
  </div>
  <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;">
    <button type="button" class="mc-btn" onclick="verifyAuditChain()">
      <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/><path d="m9 12 2 2 4-4"/></svg>
      <span>Verify Audit Chain</span>
    </button>
    <form method="post" action="api/compliance.php" style="margin:0;">
      <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>" />
      <input type="hidden" name="action" value="export_compliance_report_csv" />
      <button type="submit" class="mc-btn mc-btn-primary">
        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
        <span>Export Compliance Report</span>
      </button>
    </form>
  </div>
</div>

<!-- 5 Consolidated Compliance KPIs -->
<div class="mc-grid-5" style="margin-bottom:18px;">
  <div class="mc-card mc-card-pad">
    <div class="mc-kpi-label">RA 10173 Open DPO</div>
    <div class="mc-kpi-val" style="color:<?= $openDpoCount > 0 ? 'var(--crimson)' : 'var(--emerald)' ?>;" id="kpi-open-dpo"><?= $openDpoCount ?></div>
    <div style="font-size:11px;color:var(--muted);margin-top:6px;">
      <?= $openDeletionCount ?> erasure(s) &bull; <?= $resolvedDpoCount ?> resolved
    </div>
  </div>

  <div class="mc-card mc-card-pad">
    <div class="mc-kpi-label">RA 12021 Medical Flags</div>
    <div class="mc-kpi-val" style="color:<?= count($medicalAlerts) > 0 ? 'var(--amber)' : 'var(--emerald)' ?>;"><?= count($medicalAlerts) ?></div>
    <div style="font-size:11px;color:var(--muted);margin-top:6px;">
      <?= $pemeCounts['fit'] ?> Fit &bull; <?= $pemeCounts['third_doctor'] ?> Third-Doctor &bull; <?= $pemeCounts['unfit'] ?> Unfit
    </div>
  </div>

  <div class="mc-card mc-card-pad">
    <div class="mc-kpi-label">2026 DMW 150-Day</div>
    <div class="mc-kpi-val" style="color:<?= $dmwCriticalCount > 0 ? 'var(--crimson)' : 'var(--ink)' ?>;"><?= $dmwActiveCount ?></div>
    <div style="font-size:11px;color:var(--muted);margin-top:6px;">
      <?= $dmwCriticalCount ?> critical (&lt;15d) &bull; <?= $dmwAmberCount ?> amber
    </div>
  </div>

  <div class="mc-card mc-card-pad">
    <div class="mc-kpi-label">STCW / Doc Expiry</div>
    <div class="mc-kpi-val" style="color:<?= $redDocsCount > 0 ? 'var(--crimson)' : ($amberDocsCount > 0 ? 'var(--amber)' : 'var(--emerald)') ?>;"><?= $redDocsCount ?> <span style="font-size:14px;color:var(--amber);">/ <?= $amberDocsCount ?></span></div>
    <div style="font-size:11px;color:var(--muted);margin-top:6px;">
      Red (&lt;30d hidden) / Amber (30&ndash;90d)
    </div>
  </div>

  <div class="mc-card mc-card-pad">
    <div class="mc-kpi-label">Security &amp; 2FA</div>
    <div class="mc-kpi-val" style="color:<?= ($failedLogins24h >= 5 || $rbacDeniedCount > 0) ? 'var(--amber)' : 'var(--emerald)' ?>;"><?= $active2faCount ?>/<?= $activeStaffCount ?></div>
    <div style="font-size:11px;color:var(--muted);margin-top:6px;">
      2FA active &bull; <?= $failedLogins24h ?> failed (24h) &bull; <?= $rbacDeniedCount ?> RBAC blocks
    </div>
  </div>
</div>

<!-- 6-Domain Tab Switcher -->
<div class="comp-tab-bar" role="tablist" aria-label="Compliance Dashboard Sections">
  <button type="button" class="comp-tab-btn is-active" data-comp-tab="overview" onclick="switchCompTab('overview')">
    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="3" width="7" height="7"/><rect x="14" y="3" width="7" height="7"/><rect x="14" y="14" width="7" height="7"/><rect x="3" y="14" width="7" height="7"/></svg>
    <span>1. Regulatory Overview</span>
  </button>
  <button type="button" class="comp-tab-btn" data-comp-tab="ra10173" onclick="switchCompTab('ra10173')">
    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="11" width="18" height="11" rx="2" ry="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>
    <span>2. RA 10173 DPO Queue</span>
    <?php if ($openDpoCount > 0): ?><span class="mc-badge mc-badge-red"><?= $openDpoCount ?></span><?php endif; ?>
  </button>
  <button type="button" class="comp-tab-btn" data-comp-tab="ra12021" onclick="switchCompTab('ra12021')">
    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M22 12h-4l-3 9L9 3l-3 9H2"/></svg>
    <span>3. RA 12021 &amp; Expiry Radar</span>
    <?php if ($redDocsCount > 0): ?><span class="mc-badge mc-badge-red"><?= $redDocsCount ?></span><?php endif; ?>
  </button>
  <button type="button" class="comp-tab-btn" data-comp-tab="dmw" onclick="switchCompTab('dmw')">
    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>
    <span>4. 2026 DMW 150-Day</span>
    <?php if ($dmwActiveCount > 0): ?><span class="mc-badge"><?= $dmwActiveCount ?></span><?php endif; ?>
  </button>
  <button type="button" class="comp-tab-btn" data-comp-tab="security" onclick="switchCompTab('security')">
    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/></svg>
    <span>5. Security &amp; Access</span>
  </button>
  <button type="button" class="comp-tab-btn" data-comp-tab="audit" onclick="switchCompTab('audit')">
    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="16" y1="13" x2="8" y2="13"/><line x1="16" y1="17" x2="8" y2="17"/></svg>
    <span>6. Audit Vault</span>
    <span class="mc-badge"><?= count($auditLogs) ?></span>
  </button>
</div>

<!-- ====================================================================== -->
<!-- TAB 1: REGULATORY OVERVIEW & VERIFIED STATUTORY REGISTRY               -->
<!-- ====================================================================== -->
<section id="comp-panel-overview" class="comp-panel is-active">
  <div class="mc-grid-12" style="margin-bottom:20px;">
    <div class="mc-col-7">
      <div class="mc-card">
        <div class="mc-card-head">
          <div>
            <h3>Philippine Statutory &amp; International Compliance Matrix</h3>
            <div style="font-size:11px;color:var(--muted);">Live control status across Republic Acts, DMW 2026 rules, MARINA, MLC 2006, and ISO 9001.</div>
          </div>
          <span class="mc-badge mc-badge-green">AUDIT READY</span>
        </div>
        <div class="mc-card-pad" style="padding-top:6px;padding-bottom:6px;">
          <div class="comp-check-row">
            <div>
              <strong>RA 10173 (Philippine Data Privacy Act) &amp; EU/UK GDPR</strong>
              <div style="font-size:11.5px;color:var(--muted);">
                Consent verified on <strong><?= $consentRecordedCount ?>/<?= $totalApproved ?></strong> approved crew &bull;
                <?= $openDpoCount ?> open DPO ticket(s) &bull;
                <?= $retentionReviewCount ?> record(s) &gt;24m retention review.
              </div>
            </div>
            <button type="button" class="mc-btn mc-btn-sm" onclick="switchCompTab('ra10173')">Open DPO Queue &rarr;</button>
          </div>

          <div class="comp-check-row">
            <div>
              <strong>RA 12021 Sec. 31 — Zero Placement Fee Mandate</strong>
              <div style="font-size:11.5px;color:var(--muted);">
                Statutory notice published across public footer, Career Portal, Wizard, and Legal Hub. Zero payment gateways or fee collection code.
              </div>
            </div>
            <span class="mc-badge mc-badge-green">ENFORCED</span>
          </div>

          <div class="comp-check-row">
            <div>
              <strong>RA 12021 Sec. 57 — PEME &amp; Third-Doctor Medical Resolution</strong>
              <div style="font-size:11.5px;color:var(--muted);">
                <strong><?= $pemeCounts['fit'] ?></strong> Fit &bull; <strong><?= $pemeCounts['pending'] ?></strong> Pending &bull; <strong><?= $pemeCounts['third_doctor'] ?></strong> Third-Doctor Dispute &bull; <strong><?= $pemeCounts['unfit'] ?></strong> Unfit.
              </div>
            </div>
            <button type="button" class="mc-btn mc-btn-sm" onclick="switchCompTab('ra12021')">Audit Medicals &rarr;</button>
          </div>

          <div class="comp-check-row">
            <div>
              <strong>2026 DMW Seabased Rules — 150-Day Provisional Accreditation</strong>
              <div style="font-size:11.5px;color:var(--muted);">
                <strong><?= $dmwActiveCount ?></strong> active principal filing(s) tracked &bull; In-house media only &bull; B2B/B2C channels isolated &bull; Non-hazardous fleet policy locked.
              </div>
            </div>
            <button type="button" class="mc-btn mc-btn-sm" onclick="switchCompTab('dmw')">Track Filings &rarr;</button>
          </div>

          <div class="comp-check-row">
            <div>
              <strong>ISO 9001:2015 (PH187-QC / TQCSI &bull; JAS-ANZ) &amp; MARINA MC DS-2020-02</strong>
              <div style="font-size:11.5px;color:var(--muted);">
                Ops Quarantine isolates <strong><?= $quarantineCount ?></strong> unapproved intake record(s). Public Matrix exposes <strong><?= $matrixEligibleCount ?></strong> zero-PII verified standby crew; <strong><?= $redDocsCount ?></strong> crew auto-hidden for &lt;30d expiring docs.
              </div>
            </div>
            <span class="mc-badge mc-badge-green">ACTIVE</span>
          </div>

          <div class="comp-check-row">
            <div>
              <strong>Cryptographic Audit Chain &amp; Outside-Webroot Storage</strong>
              <div style="font-size:11.5px;color:var(--muted);">
                HMAC-SHA512 chain: <strong><?= $chainStatus['checked_rows'] ?>/<?= $chainStatus['total_rows'] ?></strong> rows verified &bull;
                Uploads isolated: <strong><?= $uploadsIsolated ? 'YES' : 'CHECK' ?></strong> &bull;
                Active 2FA: <strong><?= $active2faCount ?>/<?= $activeStaffCount ?></strong> staff.
              </div>
            </div>
            <button type="button" class="mc-btn mc-btn-sm" onclick="switchCompTab('security')">Review Security &rarr;</button>
          </div>
        </div>
      </div>
    </div>

    <div class="mc-col-5">
      <div class="mc-card" style="margin-bottom:16px;">
        <div class="mc-card-head">
          <h3>Verified Statutory Registry (Verbatim)</h3>
          <span class="mc-badge">LOCKED FACTS</span>
        </div>
        <div class="mc-card-pad" style="font-size:12px;display:flex;flex-direction:column;gap:10px;">
          <div style="padding:10px 12px;background:var(--canvas);border:1px solid var(--hairline);border-radius:8px;">
            <div class="mc-kpi-label" style="font-size:10px;">DMW / POEA License</div>
            <div class="font-mono-data" style="font-weight:700;margin-top:2px;">POEA-043-SB-060221-R-MLC</div>
            <div style="font-size:11px;color:var(--muted);">MLC 2006 &amp; IMO STCW Convention Compliant SRPS</div>
          </div>
          <div style="padding:10px 12px;background:var(--canvas);border:1px solid var(--hairline);border-radius:8px;">
            <div class="mc-kpi-label" style="font-size:10px;">ISO 9001:2015 Quality Management</div>
            <div class="font-mono-data" style="font-weight:700;margin-top:2px;">TQCSI Reg. No. PH187-QC</div>
            <div style="font-size:11px;color:var(--muted);">JAS-ANZ &amp; IAF Accredited &bull; Valid 23 Oct 2026 &ndash; 23 Oct 2029</div>
          </div>
          <div style="padding:10px 12px;background:var(--canvas);border:1px solid var(--hairline);border-radius:8px;">
            <div class="mc-kpi-label" style="font-size:10px;">MARINA Regulatory Tracking</div>
            <div class="font-mono-data" style="font-weight:700;margin-top:2px;">MARINA MC DS-2020-02</div>
            <div style="font-size:11px;color:var(--muted);">Manila HQ: 3rd Floor Delgado Building, 637 Bonifacio Drive, Port Area, Manila 1018</div>
          </div>
          <div style="padding:10px 12px;background:var(--crimson-tint);border:1px solid var(--crimson-border);border-radius:8px;">
            <div class="mc-kpi-label" style="font-size:10px;color:var(--crimson);">Data Protection Officer (RA 10173)</div>
            <div class="font-mono-data" style="font-weight:700;margin-top:2px;color:var(--ink);">dpo@seasunshineshipping.com.ph</div>
            <div style="font-size:11px;color:var(--muted);">Retention limit: active crew pooling or purge within 24 months / on DPO erasure request.</div>
          </div>
        </div>
      </div>

      <div class="mc-card">
        <div class="mc-card-head">
          <h3>Immediate Attention Queue</h3>
          <span class="mc-badge <?= ($openDpoCount + $dmwCriticalCount + $redDocsCount) > 0 ? 'mc-badge-amber' : 'mc-badge-green' ?>">
            <?= $openDpoCount + $dmwCriticalCount + $redDocsCount ?> PRIORITY
          </span>
        </div>
        <div class="mc-card-pad" style="font-size:12px;display:flex;flex-direction:column;gap:8px;">
          <?php if ($openDpoCount === 0 && $dmwCriticalCount === 0 && $redDocsCount === 0 && $pemeCounts['third_doctor'] === 0 && $rbacDeniedCount === 0): ?>
            <div style="color:var(--emerald);font-weight:600;">All statutory queues, document radars, and security checks are clear.</div>
          <?php else: ?>
            <?php if ($openDpoCount > 0): ?>
              <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;">
                <span><strong><?= $openDpoCount ?></strong> open RA 10173 DPO ticket(s)</span>
                <button type="button" class="mc-btn mc-btn-danger mc-btn-sm" onclick="switchCompTab('ra10173')">Resolve</button>
              </div>
            <?php endif; ?>
            <?php if ($dmwCriticalCount > 0): ?>
              <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;">
                <span><strong><?= $dmwCriticalCount ?></strong> DMW 150-day filing(s) under 15 days</span>
                <button type="button" class="mc-btn mc-btn-danger mc-btn-sm" onclick="switchCompTab('dmw')">Inspect</button>
              </div>
            <?php endif; ?>
            <?php if ($redDocsCount > 0): ?>
              <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;">
                <span><strong><?= $redDocsCount ?></strong> crew hidden from matrix (&lt;30d docs)</span>
                <button type="button" class="mc-btn mc-btn-sm" onclick="switchCompTab('ra12021')">View Radar</button>
              </div>
            <?php endif; ?>
            <?php if ($pemeCounts['third_doctor'] > 0): ?>
              <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;">
                <span><strong><?= $pemeCounts['third_doctor'] ?></strong> RA 12021 Third-Doctor dispute(s)</span>
                <button type="button" class="mc-btn mc-btn-sm" onclick="switchCompTab('ra12021')">Audit</button>
              </div>
            <?php endif; ?>
            <?php if ($rbacDeniedCount > 0): ?>
              <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;">
                <span><strong><?= $rbacDeniedCount ?></strong> blocked RBAC attempt(s) logged</span>
                <button type="button" class="mc-btn mc-btn-sm" onclick="switchCompTab('security')">Review</button>
              </div>
            <?php endif; ?>
          <?php endif; ?>
        </div>
      </div>
    </div>
  </div>
</section>

<!-- ====================================================================== -->
<!-- TAB 2: RA 10173 DATA PRIVACY & DPO QUEUE                               -->
<!-- ====================================================================== -->
<section id="comp-panel-ra10173" class="comp-panel">
  <div class="mc-grid-3" style="margin-bottom:16px;">
    <div class="mc-card mc-card-pad">
      <div class="mc-kpi-label">Explicit Consent Rate</div>
      <div class="mc-kpi-val" style="color:var(--emerald);"><?= $totalApproved > 0 ? round(($consentRecordedCount / $totalApproved) * 100) : 100 ?>%</div>
      <div style="font-size:11px;color:var(--muted);margin-top:4px;"><?= $consentRecordedCount ?> of <?= $totalApproved ?> approved crew have timestamped RA 10173 consent.</div>
    </div>
    <div class="mc-card mc-card-pad">
      <div class="mc-kpi-label">24-Month Retention Watch</div>
      <div class="mc-kpi-val" style="color:<?= $retentionReviewCount > 0 ? 'var(--amber)' : 'var(--emerald)' ?>;"><?= $retentionReviewCount ?></div>
      <div style="font-size:11px;color:var(--muted);margin-top:4px;">Records older than 24 months requiring retention review or purge.</div>
    </div>
    <div class="mc-card mc-card-pad">
      <div class="mc-kpi-label">Zero-PII Matrix &amp; Shortlists</div>
      <div class="mc-kpi-val"><?= $matrixEligibleCount ?> <span style="font-size:14px;color:var(--muted);">/ <?= $activeShortlistsCount ?></span></div>
      <div style="font-size:11px;color:var(--muted);margin-top:4px;">Anonymized crew live / active 72-hour principal shortlist rooms.</div>
    </div>
  </div>

  <div class="mc-card">
    <div class="mc-card-head">
      <div>
        <h3>RA 10173 Data Privacy Request Queue (DPO Portal)</h3>
        <div style="font-size:11px;color:var(--muted);">Executing deletion scrubs PII, deletes CVs from <span class="font-mono-data">sssi_uploads/</span>, removes the profile from the Public Matrix, and logs <span class="font-mono-data">DPO_DELETION</span>.</div>
      </div>
      <div style="display:flex;gap:6px;align-items:center;">
        <select id="dpo-status-filter" class="mc-select" style="width:auto;" onchange="filterDpoRows()">
          <option value="all">All Tickets (<?= count($privacyReqs) ?>)</option>
          <option value="open">Open / In Review (<?= $openDpoCount ?>)</option>
          <option value="resolved">Resolved (<?= $resolvedDpoCount ?>)</option>
        </select>
        <span class="mc-badge mc-badge-red">DPO CONTROLLED</span>
      </div>
    </div>
    <div id="dpo-list">
      <?php if ($privacyReqs === []): ?>
        <div style="padding:28px;text-align:center;font-size:12px;color:var(--muted);">No RA 10173 privacy requests in queue. Requests submitted via <span class="font-mono-data">/legal/#privacy-policy</span> appear here automatically.</div>
      <?php else: foreach ($privacyReqs as $r): $isRes = (($r['status'] ?? '') === 'resolved'); ?>
        <div id="dpo-row-<?= (int) $r['id'] ?>" class="dpo-ticket-row" data-dpo-state="<?= $isRes ? 'resolved' : 'open' ?>" style="padding:14px 20px;border-bottom:1px solid var(--hairline);display:flex;flex-wrap:wrap;justify-content:space-between;align-items:center;gap:12px;font-size:12px;">
          <div style="max-width:740px;">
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
              <button type="button" class="mc-btn mc-btn-primary mc-btn-sm" onclick="executeDpoDeletion(<?= (int) $r['id'] ?>)">
                <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="3 6 5 6 21 6"/><path d="M19 6l-1 14a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2L5 6"/></svg>
                <span>Execute RA 10173 Erasure &amp; CV Purge</span>
              </button>
            <?php else: ?>
              <button type="button" class="mc-btn mc-btn-emerald mc-btn-sm" onclick="resolveDpoTicket(<?= (int) $r['id'] ?>)">
                <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="20 6 9 17 4 12"/></svg>
                <span>Mark Resolved</span>
              </button>
            <?php endif; ?>
          </div>
        </div>
      <?php endforeach; endif; ?>
    </div>
  </div>
</section>

<!-- ====================================================================== -->
<!-- TAB 3: RA 12021 MEDICAL AUDIT & STCW/MARINA DOCUMENT EXPIRY RADAR      -->
<!-- ====================================================================== -->
<section id="comp-panel-ra12021" class="comp-panel">
  <div style="padding:13px 18px;border-radius:12px;background:var(--emerald-bg);border:1px solid var(--emerald-border);margin-bottom:16px;display:flex;flex-wrap:wrap;justify-content:space-between;align-items:center;gap:10px;font-size:12.5px;">
    <div>
      <strong style="color:var(--emerald);">RA 12021 Sec. 31 Statutory Attestation:</strong>
      <span style="color:var(--ink);">"No placement fee shall be charged to any Filipino seafarer." Zero fee collection workflows or payment endpoints exist on this platform.</span>
    </div>
    <span class="mc-badge mc-badge-green">SEC. 31 VERIFIED</span>
  </div>

  <div class="mc-card" style="margin-bottom:18px;">
    <div class="mc-card-head">
      <div>
        <h3>RA 12021 Sec. 57 — PEME &amp; Third-Doctor Medical Audit Log</h3>
        <div style="font-size:11px;color:var(--muted);">Covers approved standby crew only. Update PEME status, accredited clinic, expiry date, or third-doctor resolution notes directly.</div>
      </div>
      <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;">
        <select id="med-status-filter" class="mc-select" style="width:auto;" onchange="filterMedicalRows()">
          <option value="all">All PEME Statuses (<?= count($medicalTableRows) ?>)</option>
          <option value="flagged">Flagged Only (Pending / Unfit / Third-Doctor)</option>
          <option value="fit">Fit (<?= $pemeCounts['fit'] ?>)</option>
          <option value="pending">Pending (<?= $pemeCounts['pending'] ?>)</option>
          <option value="third_doctor">Third-Doctor (<?= $pemeCounts['third_doctor'] ?>)</option>
          <option value="unfit">Unfit (<?= $pemeCounts['unfit'] ?>)</option>
        </select>
      </div>
    </div>
    <div class="mc-table-wrap">
      <table class="mc-table">
        <thead>
          <tr>
            <th>Seafarer / Code</th>
            <th>Rank &amp; Vessel</th>
            <th>PEME Status</th>
            <th>DOH-Accredited Clinic</th>
            <th>Medical Expiry</th>
            <th>Third-Doctor Log</th>
            <th style="text-align:right;">Action</th>
          </tr>
        </thead>
        <tbody id="medical-audit-tbody">
          <?php if ($medicalTableRows === []): ?>
            <tr><td colspan="7" style="text-align:center;color:var(--muted);padding:24px;">No approved seafarer records found.</td></tr>
          <?php else: foreach ($medicalTableRows as $m):
            $pBadge = match ($m['peme_status']) {
                'fit' => 'mc-badge-green',
                'third_doctor' => 'mc-badge-amber',
                'unfit' => 'mc-badge-red',
                default => '',
            };
            $mExpBadge = match ($m['medical_exp_status']) {
                'red' => 'mc-badge-red',
                'amber' => 'mc-badge-amber',
                'green' => 'mc-badge-green',
                default => '',
            };
          ?>
            <tr class="med-audit-row" data-peme="<?= htmlspecialchars($m['peme_status'], ENT_QUOTES, 'UTF-8') ?>" data-med-id="<?= $m['id'] ?>">
              <td>
                <div style="font-weight:700;"><?= htmlspecialchars($m['full_name'], ENT_QUOTES, 'UTF-8') ?></div>
                <div class="font-mono-data" style="font-size:10px;color:var(--muted);"><?= htmlspecialchars($m['anon_code'], ENT_QUOTES, 'UTF-8') ?></div>
              </td>
              <td>
                <div style="font-weight:600;"><?= htmlspecialchars($m['rank_title'], ENT_QUOTES, 'UTF-8') ?></div>
                <div style="font-size:11px;color:var(--muted);"><?= htmlspecialchars($m['vessel_class'], ENT_QUOTES, 'UTF-8') ?></div>
              </td>
              <td><span class="mc-badge <?= $pBadge ?>" id="med-badge-<?= $m['id'] ?>"><?= htmlspecialchars(strtoupper(str_replace('_', ' ', $m['peme_status'])), ENT_QUOTES, 'UTF-8') ?></span></td>
              <td id="med-clinic-<?= $m['id'] ?>" style="color:var(--muted);"><?= htmlspecialchars($m['peme_clinic'] !== '' ? $m['peme_clinic'] : '—', ENT_QUOTES, 'UTF-8') ?></td>
              <td id="med-expiry-<?= $m['id'] ?>">
                <?php if ($m['medical_expiry'] !== ''): ?>
                  <span class="mc-badge <?= $mExpBadge ?>"><?= htmlspecialchars($m['medical_expiry'], ENT_QUOTES, 'UTF-8') ?><?= $m['medical_exp_days'] !== null ? ' (' . $m['medical_exp_days'] . 'd)' : '' ?></span>
                <?php else: ?>
                  <span style="color:var(--muted);">Not logged</span>
                <?php endif; ?>
              </td>
              <td style="max-width:220px;color:var(--muted);font-size:11.5px;" id="med-tdlog-<?= $m['id'] ?>">
                <?= htmlspecialchars($m['third_doctor_log'] !== '' ? mb_substr($m['third_doctor_log'], 0, 90) : '—', ENT_QUOTES, 'UTF-8') ?>
              </td>
              <td style="text-align:right;white-space:nowrap;">
                <button type="button" class="mc-btn mc-btn-sm" onclick="openMedicalAuditModal(<?= $m['id'] ?>)">
                  <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"/><path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"/></svg>
                  <span>Update Audit</span>
                </button>
              </td>
            </tr>
          <?php endforeach; endif; ?>
        </tbody>
      </table>
    </div>
  </div>

  <div class="mc-card">
    <div class="mc-card-head">
      <div>
        <h3>STCW / MARINA / Visa 7-Document Expiry Radar</h3>
        <div style="font-size:11px;color:var(--muted);">Approved crew with any credential expiring within 90 days. Red (&lt;30d) profiles are automatically suppressed from the Public Crew Matrix.</div>
      </div>
      <div style="display:flex;gap:6px;">
        <span class="mc-badge mc-badge-red">RED &lt;30d: <?= $redDocsCount ?></span>
        <span class="mc-badge mc-badge-amber">AMBER 30&ndash;90d: <?= $amberDocsCount ?></span>
      </div>
    </div>
    <div class="mc-table-wrap">
      <table class="mc-table">
        <thead>
          <tr>
            <th>Seafarer / Code</th>
            <th>Rank &amp; Vessel</th>
            <th>Nearest Expiring Credential</th>
            <th>Days Remaining</th>
            <th>Public Matrix Rule</th>
          </tr>
        </thead>
        <tbody>
          <?php if ($docExpiryRows === []): ?>
            <tr><td colspan="5" style="text-align:center;color:var(--emerald);padding:24px;font-weight:600;">Zero Red or Amber expiring credentials across the approved standby pool.</td></tr>
          <?php else: foreach ($docExpiryRows as $er): ?>
            <tr>
              <td>
                <div style="font-weight:700;"><?= htmlspecialchars($er['name'], ENT_QUOTES, 'UTF-8') ?></div>
                <div class="font-mono-data" style="font-size:10px;color:var(--muted);"><?= htmlspecialchars($er['code'], ENT_QUOTES, 'UTF-8') ?></div>
              </td>
              <td><?= htmlspecialchars($er['rank'] . ' — ' . $er['vessel'], ENT_QUOTES, 'UTF-8') ?></td>
              <td style="font-weight:600;"><?= htmlspecialchars($er['worst_doc'], ENT_QUOTES, 'UTF-8') ?></td>
              <td>
                <span class="mc-badge <?= $er['status'] === 'red' ? 'mc-badge-red' : 'mc-badge-amber' ?>">
                  <?= $er['min_days'] !== null ? ($er['min_days'] < 0 ? 'EXPIRED ' . abs($er['min_days']) . 'd ago' : $er['min_days'] . ' days') : 'N/A' ?>
                </span>
              </td>
              <td>
                <?php if ($er['suppressed']): ?>
                  <span class="mc-badge mc-badge-red">AUTO-HIDDEN (&lt;30d)</span>
                <?php else: ?>
                  <span class="mc-badge mc-badge-amber">RENEWAL ALERT</span>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; endif; ?>
        </tbody>
      </table>
    </div>
  </div>
</section>

<!-- ====================================================================== -->
<!-- TAB 4: 2026 DMW 150-DAY PROVISIONAL ACCREDITATION TRACKER              -->
<!-- ====================================================================== -->
<section id="comp-panel-dmw" class="comp-panel">
  <div class="mc-card">
    <div class="mc-card-head">
      <div>
        <h3>2026 DMW 150-Day Discretionary Provisional Principal Accreditation Tracker</h3>
        <div style="font-size:11px;color:var(--muted);">Live statutory countdown: Green &gt;45d &bull; Amber 15&ndash;45d &bull; Red &lt;15d before provisional authority expires.</div>
      </div>
      <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;">
        <a href="principals.php" class="mc-btn mc-btn-sm">Open Principal Onboarding &rarr;</a>
        <button type="button" class="mc-btn mc-btn-primary mc-btn-sm" onclick="openCompDmwModal()">
          <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
          <span>Track New Principal</span>
        </button>
      </div>
    </div>
    <div id="comp-dmw-table-wrap" class="mc-table-wrap"></div>
  </div>
</section>

<!-- ====================================================================== -->
<!-- TAB 5: SECURITY POSTURE, ACCESS & ENCRYPTION MONITOR                   -->
<!-- ====================================================================== -->
<section id="comp-panel-security" class="comp-panel">
  <div class="mc-grid-12" style="margin-bottom:18px;">
    <div class="mc-col-5">
      <div class="mc-card">
        <div class="mc-card-head">
          <h3>Cryptographic &amp; cPanel Hardening Posture</h3>
          <span class="mc-badge mc-badge-dark">ZERO SECRETS EXPOSED</span>
        </div>
        <div class="mc-card-pad" style="padding-top:6px;padding-bottom:6px;">
          <div class="comp-check-row">
            <div>
              <strong>AES-256-GCM + HKDF-SHA512 Vault</strong>
              <div style="font-size:11px;color:var(--muted);">Encrypts passport, SIRB, phone, email, TOTP &amp; CVs at rest</div>
            </div>
            <span class="mc-badge <?= $dataKeyActive ? 'mc-badge-green' : 'mc-badge-amber' ?>"><?= $dataKeyActive ? 'ACTIVE' : 'FALLBACK' ?></span>
          </div>
          <div class="comp-check-row">
            <div>
              <strong>HMAC-SHA512 Blind Indexes</strong>
              <div style="font-size:11px;color:var(--muted);">Encrypted deduplication without plaintext scanning</div>
            </div>
            <span class="mc-badge <?= $blindKeyActive ? 'mc-badge-green' : 'mc-badge-amber' ?>"><?= $blindKeyActive ? 'KEYED' : 'DERIVED' ?></span>
          </div>
          <div class="comp-check-row">
            <div>
              <strong>HMAC-SHA512 Audit Log Chain</strong>
              <div style="font-size:11px;color:var(--muted);">Tamper-evident sequential log verification</div>
            </div>
            <span class="mc-badge <?= $chainStatus['verified'] ? 'mc-badge-green' : 'mc-badge-red' ?>" id="sec-chain-badge">
              <?= $chainStatus['verified'] ? 'VERIFIED (' . $chainStatus['checked_rows'] . ')' : 'BROKEN' ?>
            </span>
          </div>
          <div class="comp-check-row">
            <div>
              <strong>Outside-Webroot CV &amp; Log Isolation</strong>
              <div style="font-size:11px;color:var(--muted);">Uploads &amp; operational logs kept outside <span class="font-mono-data">public_html/</span></div>
            </div>
            <span class="mc-badge <?= ($uploadsIsolated && $logsIsolated) ? 'mc-badge-green' : 'mc-badge-red' ?>"><?= ($uploadsIsolated && $logsIsolated) ? 'ISOLATED' : 'CHECK PATH' ?></span>
          </div>
          <div class="comp-check-row">
            <div>
              <strong>Session Idle Timeout &amp; Brute-Force Lockout</strong>
              <div style="font-size:11px;color:var(--muted);">SameSite=Strict HttpOnly cookie &bull; CSRF verified</div>
            </div>
            <span class="mc-badge"><?= $idleMinutes ?>m / <?= $maxAttempts ?> tries (<?= $lockoutMins ?>m)</span>
          </div>
        </div>
      </div>
    </div>

    <div class="mc-col-7">
      <div class="mc-card">
        <div class="mc-card-head">
          <div>
            <h3>Staff 2FA &amp; Account Security Coverage</h3>
            <div style="font-size:11px;color:var(--muted);">Read-only compliance audit of Mission Control accounts and RFC 6238 TOTP enrollment.</div>
          </div>
          <?php if ($canRbac): ?>
            <a href="users-rbac.php" class="mc-btn mc-btn-sm">Manage Staff &amp; RBAC &rarr;</a>
          <?php endif; ?>
        </div>
        <div class="mc-table-wrap">
          <table class="mc-table">
            <thead>
              <tr><th>Staff Account</th><th>Role</th><th>2FA Status</th><th>State</th><th>Last Login (UTC)</th></tr>
            </thead>
            <tbody>
              <?php foreach ($staffUsers as $su): ?>
                <tr>
                  <td>
                    <div style="font-weight:700;"><?= htmlspecialchars((string) $su['name'], ENT_QUOTES, 'UTF-8') ?></div>
                    <div class="font-mono-data" style="font-size:10px;color:var(--muted);"><?= htmlspecialchars((string) $su['email'], ENT_QUOTES, 'UTF-8') ?></div>
                  </td>
                  <td><span class="mc-badge"><?= htmlspecialchars((string) $su['role_label'], ENT_QUOTES, 'UTF-8') ?></span></td>
                  <td><span class="mc-badge <?= (int) $su['totp_enabled'] === 1 ? 'mc-badge-green' : 'mc-badge-amber' ?>"><?= (int) $su['totp_enabled'] === 1 ? 'TOTP ACTIVE' : 'ENROLLING' ?></span></td>
                  <td><span class="mc-badge <?= (int) $su['is_active'] === 1 ? 'mc-badge-green' : 'mc-badge-red' ?>"><?= (int) $su['is_active'] === 1 ? 'ACTIVE' : 'SUSPENDED' ?></span></td>
                  <td class="font-mono-data" style="font-size:11px;color:var(--muted);"><?= htmlspecialchars((string) ($su['last_login'] ?: 'Never'), ENT_QUOTES, 'UTF-8') ?></td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      </div>
    </div>
  </div>

  <div class="mc-grid-12" style="margin-bottom:18px;">
    <div class="mc-col-7">
      <div class="mc-card">
        <div class="mc-card-head">
          <div>
            <h3>Authentication &amp; Lockout Monitor (<span class="font-mono-data">login_attempts</span>)</h3>
            <div style="font-size:11px;color:var(--muted);">Last 100 login events. Brute-force lock activates after <?= $maxAttempts ?> consecutive failures within <?= $lockoutMins ?> minutes.</div>
          </div>
          <select id="login-filter" class="mc-select" style="width:auto;" onchange="filterLoginRows()">
            <option value="all">All Attempts (<?= count($loginAttempts) ?>)</option>
            <option value="failed">Failed Only</option>
          </select>
        </div>
        <div class="mc-table-wrap" style="max-height:340px;overflow-y:auto;">
          <table class="mc-table">
            <thead><tr><th>Timestamp (UTC)</th><th>Account Email</th><th>IP Address</th><th>Result</th></tr></thead>
            <tbody>
              <?php if ($loginAttempts === []): ?>
                <tr><td colspan="4" style="text-align:center;color:var(--muted);padding:20px;">No authentication attempts recorded yet.</td></tr>
              <?php else: foreach ($loginAttempts as $la): $ok = ((int) ($la['was_success'] ?? 0) === 1); ?>
                <tr class="login-attempt-row" data-login-ok="<?= $ok ? '1' : '0' ?>">
                  <td class="font-mono-data" style="font-size:11px;color:var(--muted);white-space:nowrap;"><?= htmlspecialchars((string) $la['attempted_at'], ENT_QUOTES, 'UTF-8') ?></td>
                  <td style="font-weight:600;"><?= htmlspecialchars((string) $la['email'], ENT_QUOTES, 'UTF-8') ?></td>
                  <td class="font-mono-data" style="font-size:11px;color:var(--muted);"><?= htmlspecialchars((string) $la['ip_address'], ENT_QUOTES, 'UTF-8') ?></td>
                  <td><span class="mc-badge <?= $ok ? 'mc-badge-green' : 'mc-badge-red' ?>"><?= $ok ? 'SUCCESS' : 'FAILED' ?></span></td>
                </tr>
              <?php endforeach; endif; ?>
            </tbody>
          </table>
        </div>
      </div>
    </div>

    <div class="mc-col-5">
      <div class="mc-card">
        <div class="mc-card-head">
          <div>
            <h3>RBAC Access Denials (<span class="font-mono-data">RBAC_DENIED</span>)</h3>
            <div style="font-size:11px;color:var(--muted);">Blocked unauthorized route or API permission attempts.</div>
          </div>
          <span class="mc-badge <?= $rbacDeniedCount > 0 ? 'mc-badge-red' : 'mc-badge-green' ?>"><?= $rbacDeniedCount ?></span>
        </div>
        <div class="mc-table-wrap" style="max-height:340px;overflow-y:auto;">
          <table class="mc-table">
            <thead><tr><th>Time (UTC)</th><th>Actor</th><th>Missing Permission</th></tr></thead>
            <tbody>
              <?php if ($rbacDeniedRows === []): ?>
                <tr><td colspan="3" style="text-align:center;color:var(--emerald);padding:20px;font-weight:600;">Zero unauthorized RBAC attempts recorded.</td></tr>
              <?php else: foreach ($rbacDeniedRows as $rd): ?>
                <tr>
                  <td class="font-mono-data" style="font-size:10.5px;color:var(--muted);white-space:nowrap;"><?= htmlspecialchars((string) $rd['created_at'], ENT_QUOTES, 'UTF-8') ?></td>
                  <td style="font-weight:600;"><?= htmlspecialchars((string) $rd['actor_label'], ENT_QUOTES, 'UTF-8') ?></td>
                  <td><span class="mc-badge mc-badge-red"><?= htmlspecialchars((string) $rd['target'], ENT_QUOTES, 'UTF-8') ?></span></td>
                </tr>
              <?php endforeach; endif; ?>
            </tbody>
          </table>
        </div>
      </div>
    </div>
  </div>

  <div class="mc-card">
    <div class="mc-card-head">
      <div>
        <h3>72-Hour Zero-PII Tokenized Principal Shortlist Rooms</h3>
        <div style="font-size:11px;color:var(--muted);">Audits external tokenized principal access windows. Raw tokens are SHA-512 hashed and never stored in plaintext.</div>
      </div>
      <span class="mc-badge"><?= $activeShortlistsCount ?> ACTIVE</span>
    </div>
    <div class="mc-table-wrap">
      <table class="mc-table">
        <thead><tr><th>Token Preview</th><th>Linked RFQ / Principal</th><th>Vessel Class</th><th>Crew Shared</th><th>Expires (UTC)</th><th>Status</th></tr></thead>
        <tbody>
          <?php if ($shortlistRows === []): ?>
            <tr><td colspan="6" style="text-align:center;color:var(--muted);padding:20px;">No tokenized shortlist rooms generated yet.</td></tr>
          <?php else: foreach ($shortlistRows as $sr): ?>
            <tr>
              <td class="font-mono-data" style="font-weight:700;"><?= htmlspecialchars((string) ($sr['token_preview'] ?: 'SHA-512'), ENT_QUOTES, 'UTF-8') ?>&hellip;</td>
              <td>
                <div style="font-weight:700;"><?= htmlspecialchars((string) ($sr['company_name'] ?? 'Principal'), ENT_QUOTES, 'UTF-8') ?></div>
                <div class="font-mono-data" style="font-size:10px;color:var(--muted);"><?= htmlspecialchars((string) ($sr['rfq_code'] ?? ''), ENT_QUOTES, 'UTF-8') ?></div>
              </td>
              <td><?= htmlspecialchars((string) ($sr['vessel_class'] ?? '—'), ENT_QUOTES, 'UTF-8') ?></td>
              <td class="font-mono-data"><?= (int) $sr['crew_count'] ?> anonymized</td>
              <td class="font-mono-data" style="font-size:11px;color:var(--muted);"><?= htmlspecialchars((string) $sr['expires_at'], ENT_QUOTES, 'UTF-8') ?></td>
              <td><span class="mc-badge <?= $sr['is_expired'] ? '' : 'mc-badge-green' ?>"><?= $sr['is_expired'] ? 'EXPIRED' : 'ACTIVE' ?></span></td>
            </tr>
          <?php endforeach; endif; ?>
        </tbody>
      </table>
    </div>
  </div>
</section>

<!-- ====================================================================== -->
<!-- TAB 6: IMMUTABLE SECURITY & COMPLIANCE AUDIT VAULT                     -->
<!-- ====================================================================== -->
<section id="comp-panel-audit" class="comp-panel">
  <div class="mc-card">
    <div class="mc-card-head">
      <div>
        <h3>Immutable HMAC-SHA512 Security &amp; Compliance Audit Vault</h3>
        <div style="font-size:11px;color:var(--muted);" id="audit-chain-summary">
          Chain Status: <strong><?= $chainStatus['verified'] ? 'VERIFIED' : 'ALERT' ?></strong>
          (<?= $chainStatus['checked_rows'] ?>/<?= $chainStatus['total_rows'] ?> rows cryptographically chained<?= $chainStatus['legacy_unhashed'] > 0 ? ', ' . $chainStatus['legacy_unhashed'] . ' legacy pre-chain' : '' ?>).
        </div>
      </div>
      <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;">
        <select id="audit-category" class="mc-select" style="width:auto;" onchange="filterAuditRows()">
          <option value="all">All Categories</option>
          <option value="auth">Auth &amp; Logins</option>
          <option value="rbac">RBAC &amp; Permissions</option>
          <option value="dpo">RA 10173 DPO</option>
          <option value="medical">RA 12021 Medical</option>
          <option value="dmw">2026 DMW Tracker</option>
          <option value="crew">Crew, Intake &amp; CV</option>
        </select>
        <input id="audit-search" class="mc-input" style="width:200px;" placeholder="Search actor, target, IP..." oninput="filterAuditRows()" />
        <button type="button" class="mc-btn mc-btn-sm" onclick="verifyAuditChain()">
          <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/><path d="m9 12 2 2 4-4"/></svg>
          <span>Verify Chain</span>
        </button>
        <form method="post" action="api/compliance.php" style="margin:0;">
          <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>" />
          <input type="hidden" name="action" value="export_audit_csv" />
          <button type="submit" class="mc-btn mc-btn-primary mc-btn-sm">
            <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
            <span>Export Audit CSV</span>
          </button>
        </form>
      </div>
    </div>
    <div class="mc-table-wrap">
      <table class="mc-table">
        <thead>
          <tr>
            <th>Timestamp (UTC)</th>
            <th>Staff Actor</th>
            <th>Action</th>
            <th>Target</th>
            <th>Details</th>
            <th>IP</th>
            <th>HMAC</th>
          </tr>
        </thead>
        <tbody id="audit-tbody">
          <?php foreach ($auditLogs as $l):
            $act = strtoupper((string) $l['action']);
            $cat = 'other';
            if (str_starts_with($act, 'LOGIN') || str_starts_with($act, 'LOGOUT') || str_starts_with($act, 'ADMIN_') || str_starts_with($act, 'AUDIT_')) {
                $cat = 'auth';
            } elseif (str_starts_with($act, 'RBAC_')) {
                $cat = 'rbac';
            } elseif (str_starts_with($act, 'DPO_') || str_starts_with($act, 'COMPLIANCE_')) {
                $cat = 'dpo';
            } elseif (str_starts_with($act, 'RA12021_')) {
                $cat = 'medical';
            } elseif (str_starts_with($act, 'DMW_') || str_starts_with($act, 'PRINCIPAL_')) {
                $cat = 'dmw';
            } elseif (str_contains($act, 'INTAKE') || str_contains($act, 'SEAFARER') || str_contains($act, 'CV') || str_contains($act, 'SHORTLIST')) {
                $cat = 'crew';
            }
            $actBadge = str_contains($act, 'DENIED') || str_contains($act, 'FAILED') || str_contains($act, 'DELETION')
                ? 'mc-badge-red'
                : (str_contains($act, 'SUCCESS') || str_contains($act, 'VERIFY') || str_contains($act, 'RESOLVE') ? 'mc-badge-green' : '');
            $hmacPrefix = (string) ($l['row_hmac'] ?? '') !== '' ? substr((string) $l['row_hmac'], 0, 10) : 'legacy';
          ?>
            <tr class="audit-row"
                data-cat="<?= htmlspecialchars($cat, ENT_QUOTES, 'UTF-8') ?>"
                data-hay="<?= htmlspecialchars(strtolower($l['actor_label'] . ' ' . $l['action'] . ' ' . $l['target'] . ' ' . ($l['details'] ?? '') . ' ' . ($l['ip_address'] ?? '')), ENT_QUOTES, 'UTF-8') ?>">
              <td class="font-mono-data" style="font-size:11px;color:var(--muted);white-space:nowrap;"><?= htmlspecialchars((string) $l['created_at'], ENT_QUOTES, 'UTF-8') ?></td>
              <td style="font-weight:600;white-space:nowrap;"><?= htmlspecialchars((string) $l['actor_label'], ENT_QUOTES, 'UTF-8') ?></td>
              <td><span class="mc-badge <?= $actBadge ?>"><?= htmlspecialchars($act, ENT_QUOTES, 'UTF-8') ?></span></td>
              <td class="font-mono-data" style="font-size:11px;"><?= htmlspecialchars((string) $l['target'], ENT_QUOTES, 'UTF-8') ?></td>
              <td style="color:var(--muted);"><?= htmlspecialchars((string) ($l['details'] ?? ''), ENT_QUOTES, 'UTF-8') ?></td>
              <td class="font-mono-data" style="font-size:10px;color:var(--muted);"><?= htmlspecialchars((string) ($l['ip_address'] ?? ''), ENT_QUOTES, 'UTF-8') ?></td>
              <td class="font-mono-data" style="font-size:10px;color:var(--muted);"><?= htmlspecialchars($hmacPrefix, ENT_QUOTES, 'UTF-8') ?></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>
</section>

<script>
const COMP_STATE = {
  medicalRows: <?= json_encode($medicalTableRows, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?>,
  dmwRows: <?= json_encode($dmwRows, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?>
};

function switchCompTab(tab) {
  document.querySelectorAll('.comp-panel').forEach((el) => el.classList.remove('is-active'));
  document.querySelectorAll('.comp-tab-btn').forEach((btn) => {
    btn.classList.toggle('is-active', btn.getAttribute('data-comp-tab') === tab);
  });
  const panel = document.getElementById('comp-panel-' + tab);
  if (panel) panel.classList.add('is-active');
  if (tab === 'dmw') renderCompDmwTable();
}

function filterDpoRows() {
  const f = document.getElementById('dpo-status-filter').value;
  document.querySelectorAll('.dpo-ticket-row').forEach((el) => {
    const st = el.getAttribute('data-dpo-state');
    el.style.display = (f === 'all' || st === f) ? 'flex' : 'none';
  });
}

function filterMedicalRows() {
  const f = document.getElementById('med-status-filter').value;
  document.querySelectorAll('.med-audit-row').forEach((tr) => {
    const st = tr.getAttribute('data-peme');
    const show = (f === 'all') || (f === 'flagged' ? st !== 'fit' : st === f);
    tr.style.display = show ? '' : 'none';
  });
}

function filterLoginRows() {
  const f = document.getElementById('login-filter').value;
  document.querySelectorAll('.login-attempt-row').forEach((tr) => {
    const ok = tr.getAttribute('data-login-ok');
    tr.style.display = (f === 'all' || ok === '0') ? '' : 'none';
  });
}

function filterAuditRows() {
  const q = (document.getElementById('audit-search').value || '').toLowerCase().trim();
  const cat = document.getElementById('audit-category').value;
  document.querySelectorAll('.audit-row').forEach((tr) => {
    const matchText = !q || (tr.getAttribute('data-hay') || '').includes(q);
    const matchCat = cat === 'all' || tr.getAttribute('data-cat') === cat;
    tr.style.display = (matchText && matchCat) ? '' : 'none';
  });
}

async function verifyAuditChain() {
  const res = await fetch('api/compliance.php', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
    body: JSON.stringify({ csrf_token: window.MC_CSRF, action: 'verify_audit_chain' })
  });
  const data = await res.json();
  if (!res.ok || !data.ok) {
    mcShowToast(data.error || 'Audit chain verification failed.', 'error');
    return;
  }
  const c = data.chain;
  const heroBadge = document.getElementById('hero-chain-badge');
  const secBadge = document.getElementById('sec-chain-badge');
  const summary = document.getElementById('audit-chain-summary');
  if (c.verified) {
    if (heroBadge) { heroBadge.className = 'mc-badge mc-badge-green'; heroBadge.textContent = 'HMAC-SHA512 AUDIT CHAIN VERIFIED'; }
    if (secBadge) { secBadge.className = 'mc-badge mc-badge-green'; secBadge.textContent = `VERIFIED (${c.checked_rows})`; }
    if (summary) summary.innerHTML = `Chain Status: <strong>VERIFIED</strong> (${c.checked_rows}/${c.total_rows} rows cryptographically checked, 0 tamper alerts).`;
    mcShowToast(`HMAC-SHA512 chain verified (${c.checked_rows}/${c.total_rows} rows intact).`);
  } else {
    if (heroBadge) { heroBadge.className = 'mc-badge mc-badge-red'; heroBadge.textContent = 'AUDIT CHAIN TAMPER ALERT'; }
    if (secBadge) { secBadge.className = 'mc-badge mc-badge-red'; secBadge.textContent = `ALERT (${c.broken_ids.length})`; }
    if (summary) summary.innerHTML = `Chain Status: <strong style="color:var(--crimson);">TAMPER ALERT</strong> — Broken row IDs: ${mcEscapeHtml(c.broken_ids.join(', '))}`;
    mcShowToast(`Audit chain break detected at row ID(s): ${c.broken_ids.join(', ')}`, 'error');
  }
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
  const row = document.getElementById('dpo-row-' + id);
  if (row) row.setAttribute('data-dpo-state', 'resolved');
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
  const row = document.getElementById('dpo-row-' + id);
  if (row) row.setAttribute('data-dpo-state', 'resolved');
  mcShowToast('Privacy ticket marked resolved.');
}

function openMedicalAuditModal(sfId) {
  const m = COMP_STATE.medicalRows.find((r) => Number(r.id) === Number(sfId));
  if (!m) return;
  mcOpenModal(`
    <div class="mc-card-head">
      <h3>RA 12021 Sec. 57 Medical Audit — ${mcEscapeHtml(m.full_name)}</h3>
      <button type="button" class="mc-btn mc-btn-sm" onclick="mcCloseModal()">Close</button>
    </div>
    <form onsubmit="saveMedicalAudit(event, ${m.id})" style="padding:18px;display:flex;flex-direction:column;gap:12px;overflow-y:auto;">
      <div style="font-size:12px;color:var(--muted);">
        <strong class="font-mono-data">${mcEscapeHtml(m.anon_code)}</strong> &bull; ${mcEscapeHtml(m.rank_title)} (${mcEscapeHtml(m.vessel_class)})
      </div>
      <div class="mc-grid-2">
        <div>
          <label class="mc-label">PEME Status (RA 12021 Sec. 57)</label>
          <select id="med-f-status" class="mc-select">
            ${['pending','fit','unfit','third_doctor'].map((st) => `<option value="${st}" ${m.peme_status === st ? 'selected' : ''}>${st.replace('_',' ').toUpperCase()}</option>`).join('')}
          </select>
        </div>
        <div>
          <label class="mc-label">DOH-Accredited PEME Clinic</label>
          <input id="med-f-clinic" class="mc-input" value="${mcEscapeHtml(m.peme_clinic)}" placeholder="e.g., Maritime Medical Clinic Manila" />
        </div>
      </div>
      <div class="mc-grid-2">
        <div>
          <label class="mc-label">PEME Examination Date</label>
          <input id="med-f-date" type="date" class="mc-input" value="${mcEscapeHtml(m.peme_date)}" />
        </div>
        <div>
          <label class="mc-label">Medical Certificate Expiry</label>
          <input id="med-f-expiry" type="date" class="mc-input" value="${mcEscapeHtml(m.medical_expiry)}" />
        </div>
      </div>
      <div>
        <label class="mc-label">Third-Doctor Conflict Resolution Log (Encrypted at Rest)</label>
        <textarea id="med-f-tdlog" rows="3" class="mc-textarea" placeholder="Record independent third-doctor medical determination notes under RA 12021 Sec. 57...">${mcEscapeHtml(m.third_doctor_log)}</textarea>
      </div>
      <div style="display:flex;justify-content:flex-end;gap:8px;margin-top:6px;">
        <button type="button" class="mc-btn" onclick="mcCloseModal()">Cancel</button>
        <button type="submit" class="mc-btn mc-btn-primary">Save Medical Audit</button>
      </div>
    </form>
  `, '600px');
}

async function saveMedicalAudit(e, sfId) {
  e.preventDefault();
  const payload = {
    csrf_token: window.MC_CSRF,
    action: 'update_medical_audit',
    seafarer_id: sfId,
    peme_status: document.getElementById('med-f-status').value,
    peme_clinic: document.getElementById('med-f-clinic').value.trim(),
    peme_date: document.getElementById('med-f-date').value,
    medical_expiry: document.getElementById('med-f-expiry').value,
    third_doctor_log: document.getElementById('med-f-tdlog').value.trim()
  };
  const res = await fetch('api/compliance.php', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
    body: JSON.stringify(payload)
  });
  const data = await res.json();
  if (!res.ok || !data.ok) { mcShowToast(data.error || 'Failed to save medical audit.', 'error'); return; }

  const item = COMP_STATE.medicalRows.find((r) => Number(r.id) === Number(sfId));
  if (item) {
    item.peme_status = payload.peme_status;
    item.peme_clinic = payload.peme_clinic;
    item.peme_date = payload.peme_date;
    item.medical_expiry = payload.medical_expiry;
    item.third_doctor_log = payload.third_doctor_log;
  }

  const badgeEl = document.getElementById('med-badge-' + sfId);
  if (badgeEl) {
    badgeEl.textContent = payload.peme_status.replace('_', ' ').toUpperCase();
    badgeEl.className = 'mc-badge ' + (payload.peme_status === 'fit' ? 'mc-badge-green' : payload.peme_status === 'third_doctor' ? 'mc-badge-amber' : payload.peme_status === 'unfit' ? 'mc-badge-red' : '');
  }
  const clinicEl = document.getElementById('med-clinic-' + sfId);
  if (clinicEl) clinicEl.textContent = payload.peme_clinic || '—';
  const expEl = document.getElementById('med-expiry-' + sfId);
  if (expEl) expEl.innerHTML = payload.medical_expiry ? `<span class="mc-badge">${mcEscapeHtml(payload.medical_expiry)}</span>` : '<span style="color:var(--muted);">Not logged</span>';
  const logEl = document.getElementById('med-tdlog-' + sfId);
  if (logEl) logEl.textContent = payload.third_doctor_log ? payload.third_doctor_log.slice(0, 90) : '—';
  const rowEl = document.querySelector(`.med-audit-row[data-med-id="${sfId}"]`);
  if (rowEl) rowEl.setAttribute('data-peme', payload.peme_status);

  mcCloseModal();
  mcShowToast('RA 12021 Sec. 57 medical audit saved and logged.');
}

function renderCompDmwTable() {
  const wrap = document.getElementById('comp-dmw-table-wrap');
  if (!wrap) return;
  const rows = COMP_STATE.dmwRows || [];
  if (!rows.length) {
    wrap.innerHTML = '<div style="padding:28px;text-align:center;font-size:12px;color:var(--muted);">No 150-day DMW provisional accreditations logged yet.</div>';
    return;
  }
  wrap.innerHTML = `
    <table class="mc-table">
      <thead>
        <tr>
          <th>Ship Principal</th>
          <th>Country</th>
          <th>Vessels</th>
          <th>Provisional Start</th>
          <th>150-Day Deadline</th>
          <th>Countdown</th>
          <th>Stage</th>
          <th style="text-align:right;">Action</th>
        </tr>
      </thead>
      <tbody>
        ${rows.map((r) => {
          const tierBadge = r.countdown_tier === 'completed'
            ? '<span class="mc-badge mc-badge-green">FULL ACCREDITED</span>'
            : r.countdown_tier === 'red'
              ? `<span class="mc-badge mc-badge-red">${r.days_remaining}d LEFT (CRITICAL)</span>`
              : r.countdown_tier === 'amber'
                ? `<span class="mc-badge mc-badge-amber">${r.days_remaining}d LEFT</span>`
                : `<span class="mc-badge mc-badge-green">${r.days_remaining}d LEFT</span>`;
          return `
            <tr>
              <td>
                <div style="font-weight:700;">${mcEscapeHtml(r.principal_name)}</div>
                <div style="font-size:11px;color:var(--muted);">${mcEscapeHtml(r.notes || '')}</div>
              </td>
              <td>${mcEscapeHtml(r.country)}</td>
              <td class="font-mono-data">${Number(r.vessel_count)}</td>
              <td class="font-mono-data">${mcEscapeHtml(r.provisional_start_date)}</td>
              <td class="font-mono-data" style="font-weight:700;">${mcEscapeHtml(r.deadline_150_day)}</td>
              <td>${tierBadge}</td>
              <td><span class="mc-badge">${mcEscapeHtml(String(r.stage || '').replace('_', ' ').toUpperCase())}</span></td>
              <td style="text-align:right;white-space:nowrap;">
                ${r.principal_application_id ? `<a href="principals.php?id=${Number(r.principal_application_id)}" class="mc-btn mc-btn-sm" style="margin-right:4px;">DD Dossier (${mcEscapeHtml(r.principal_app_code || 'Open')})</a>` : ''}
                <button type="button" class="mc-btn mc-btn-sm" onclick="openCompDmwModal(${Number(r.id)})">Update Stage</button>
              </td>
            </tr>
          `;
        }).join('')}
      </tbody>
    </table>
  `;
}

function openCompDmwModal(editId = 0) {
  const existing = COMP_STATE.dmwRows.find((r) => Number(r.id) === Number(editId)) || null;
  const todayStr = new Date().toISOString().slice(0, 10);
  mcOpenModal(`
    <div class="mc-card-head">
      <h3>${existing ? 'Update 150-Day DMW Filing' : 'Track New 150-Day DMW Provisional Filing'}</h3>
      <button type="button" class="mc-btn mc-btn-sm" onclick="mcCloseModal()">Close</button>
    </div>
    <form onsubmit="saveCompDmw(event, ${existing ? Number(existing.id) : 0})" style="padding:18px;display:flex;flex-direction:column;gap:12px;">
      <div class="mc-grid-2">
        <div>
          <label class="mc-label">Principal Company Name *</label>
          <input id="cdmw-principal" class="mc-input" required value="${mcEscapeHtml(existing ? existing.principal_name : '')}" placeholder="e.g., Ship Management Co." />
        </div>
        <div>
          <label class="mc-label">Country / Flag Region *</label>
          <input id="cdmw-country" class="mc-input" required value="${mcEscapeHtml(existing ? existing.country : '')}" placeholder="e.g., Greece" />
        </div>
      </div>
      <div class="mc-grid-3">
        <div>
          <label class="mc-label">Vessel Count</label>
          <input id="cdmw-vessels" type="number" min="1" class="mc-input" value="${existing ? Number(existing.vessel_count) : 1}" />
        </div>
        <div>
          <label class="mc-label">Provisional Start Date *</label>
          <input id="cdmw-start" type="date" class="mc-input" required value="${mcEscapeHtml(existing ? existing.provisional_start_date : todayStr)}" />
        </div>
        <div>
          <label class="mc-label">DMW Stage</label>
          <select id="cdmw-stage" class="mc-select">
            ${['filing','provisional_active','audit_review','full_accredited'].map((st) => `<option value="${st}" ${(existing && existing.stage === st) ? 'selected' : ''}>${st.replace('_',' ').toUpperCase()}</option>`).join('')}
          </select>
        </div>
      </div>
      <div>
        <label class="mc-label">Filing &amp; Audit Notes</label>
        <textarea id="cdmw-notes" rows="2" class="mc-textarea" placeholder="2026 DMW documentary checklist status, apostille/embassy verification notes...">${mcEscapeHtml(existing ? (existing.notes || '') : '')}</textarea>
      </div>
      <div style="display:flex;justify-content:flex-end;gap:8px;">
        <button type="button" class="mc-btn" onclick="mcCloseModal()">Cancel</button>
        <button type="submit" class="mc-btn mc-btn-primary">${existing ? 'Save Filing Update' : 'Create 150-Day Tracker'}</button>
      </div>
    </form>
  `, '600px');
}

async function saveCompDmw(e, editId) {
  e.preventDefault();
  const payload = {
    csrf_token: window.MC_CSRF,
    action: editId ? 'update' : 'create',
    id: editId,
    principal_name: document.getElementById('cdmw-principal').value.trim(),
    country: document.getElementById('cdmw-country').value.trim(),
    vessel_count: Number(document.getElementById('cdmw-vessels').value || 1),
    provisional_start_date: document.getElementById('cdmw-start').value,
    stage: document.getElementById('cdmw-stage').value,
    notes: document.getElementById('cdmw-notes').value.trim()
  };
  const res = await fetch('api/dmw-accreditation.php', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
    body: JSON.stringify(payload)
  });
  const data = await res.json();
  if (!res.ok || !data.ok) { mcShowToast(data.error || 'Failed to save DMW tracker.', 'error'); return; }
  const reload = await fetch('api/dmw-accreditation.php', { headers: { 'Accept': 'application/json' } });
  const rData = await reload.json();
  if (reload.ok && rData.ok) {
    COMP_STATE.dmwRows = rData.accreditations || [];
  }
  mcCloseModal();
  renderCompDmwTable();
  mcShowToast(editId ? 'Updated 150-day DMW filing.' : 'Added 150-day DMW provisional filing.');
}
</script>

<?php mc_render_footer(); ?>

<?php
declare(strict_types=1);

/**
 * Sea Sunshine Shipping, Inc. — Executive Overview (Maritime Operations Only)
 * Strictly focused on fleet waves, crew readiness, officer bench, and B2B principal demand.
 * All regulatory, RA, security, and audit data is consolidated in compliance.php.
 */

require_once __DIR__ . '/_auth.php';
require_once __DIR__ . '/_helpers.php';
require_once __DIR__ . '/_layout.php';

$user = require_auth(false);
$config = sssi_load_config();
$pdo = sssi_db($config);
$perms = is_array($user['permissions'] ?? null) ? $user['permissions'] : [];
$can = static fn (string $k): bool => in_array($k, $perms, true);

// Non-operational roles (e.g., Compliance Officer, Content Editor) land in their dedicated module
if (!$can('pool.view') && !$can('rfq.view_match') && !$can('intake.review_approve')) {
    header('Location: ' . mc_default_landing_page($user), true, 302);
    exit;
}

$pendingOpsCount = $can('intake.review_approve') ? mc_count_pending_intake($pdo) : 0;

// Strictly query approved seafarers for maritime readiness KPIs, pipeline, and fleet coverage
$approvedStmt = $pdo->query(
    "SELECT id, ref_id, anon_code, approval_status, full_name, rank_title, department,
            vessel_class, availability_window, vetting_stage, vetting_score,
            passport_expiry, sirb_expiry, coc_cop_expiry, visa_us_expiry,
            visa_schengen_expiry, medical_expiry, opito_bosiet_expiry
     FROM seafarers
     WHERE approval_status = 'approved'
     ORDER BY id DESC"
);
$approvedRows = $approvedStmt->fetchAll();

$standbyEligible = [];
$ready14 = 0;
$seniorStandby = 0;
$deployedCount = 0;
$stageCounts = array_fill_keys(array_keys(MC_VETTING_STAGES), 0);
$waveCounts = [1 => 0, 2 => 0, 3 => 0];
$deptCounts = array_fill_keys(MC_DEPARTMENTS, 0);
$vesselBench = [];
foreach (MC_VESSEL_CLASSES as $vc) {
    $vesselBench[$vc] = ['total' => 0, 'standby' => 0, 'immediate' => 0];
}

foreach ($approvedRows as $sf) {
    $stage = (string) ($sf['vetting_stage'] ?? 'intake');
    if (isset($stageCounts[$stage])) {
        $stageCounts[$stage]++;
    }
    if ($stage === 'deployed') {
        $deployedCount++;
    }

    $vc = (string) ($sf['vessel_class'] ?? '');
    $wave = MC_VESSEL_WAVE_MAP[$vc] ?? 1;
    $waveCounts[$wave] = ($waveCounts[$wave] ?? 0) + 1;

    $dept = (string) ($sf['department'] ?? '');
    if (isset($deptCounts[$dept])) {
        $deptCounts[$dept]++;
    }

    if (isset($vesselBench[$vc])) {
        $vesselBench[$vc]['total']++;
    }

    if (mc_is_public_matrix_eligible($sf)) {
        $standbyEligible[] = $sf;
        if (isset($vesselBench[$vc])) {
            $vesselBench[$vc]['standby']++;
        }
        $avail = mc_map_public_availability((string) ($sf['availability_window'] ?? ''));
        if ($avail === 'Immediate' || $avail === '< 14 Days') {
            $ready14++;
            if (isset($vesselBench[$vc])) {
                $vesselBench[$vc]['immediate']++;
            }
        }
        if (mc_is_senior_officer((string) ($sf['rank_title'] ?? ''))) {
            $seniorStandby++;
        }
    }
}

$openRfqs = [];
if ($can('rfq.view_match')) {
    $rfqStmt = $pdo->query(
        "SELECT id, rfq_code, principal_name, company_name, fleet_size, country_region, preferred_channel,
                vessel_class, requested_ranks, status, created_at
         FROM rfq_inquiries
         WHERE status != 'closed'
         ORDER BY created_at ASC
         LIMIT 6"
    );
    $openRfqs = $rfqStmt->fetchAll();
} else {
    $openRfqCount = (int) $pdo->query("SELECT COUNT(*) FROM rfq_inquiries WHERE status != 'closed'")->fetchColumn();
}

$openRfqTotal = $can('rfq.view_match') ? count($openRfqs) : ($openRfqCount ?? 0);

$canPrincipals = $can('rfq.view_match') || $can('compliance.manage');
$prnStageStats = ['intake' => 0, 'dd' => 0, 'provisional' => 0, 'full' => 0];
$recentPrincipals = [];
if ($canPrincipals) {
    try {
        $pAll = $pdo->query(
            'SELECT id, app_code, company_name, country_region, onboarding_track, track_stage, dd_score, dd_risk_tier, created_at
             FROM principal_applications
             ORDER BY created_at DESC, id DESC'
        )->fetchAll();
        foreach ($pAll as $pa) {
            $ps = (string) ($pa['track_stage'] ?? 'intake_submitted');
            if ($ps === 'intake_submitted') {
                $prnStageStats['intake']++;
            } elseif ($ps === 'due_diligence' || $ps === 'provisional_filing') {
                $prnStageStats['dd']++;
            } elseif ($ps === 'provisional_active' || $ps === 'audit_review') {
                $prnStageStats['provisional']++;
            } elseif ($ps === 'full_accredited') {
                $prnStageStats['full']++;
            }
        }
        $recentPrincipals = array_slice($pAll, 0, 5);
    } catch (Throwable) {
        $recentPrincipals = [];
    }
}

$stageDisplayLabels = [
    'intake' => 'New Intake',
    'doc_audit' => 'Document Check',
    'interview' => 'Technical & English',
    'medical' => 'Medical Clearance',
    'standby' => 'Ready to Deploy',
];

mc_render_header($user, 'overview', 'Executive Overview', $pendingOpsCount);
?>

<div class="mc-grid-5" style="margin-bottom:20px;">
  <div class="mc-card mc-card-pad">
    <div class="mc-kpi-label">Standby Bench Ready</div>
    <div class="mc-kpi-val"><?= count($standbyEligible) ?></div>
    <div class="mc-progress"><div class="mc-progress-bar" style="width:<?= count($approvedRows) > 0 ? (int) round((count($standbyEligible) / count($approvedRows)) * 100) : 0 ?>%;background:var(--emerald-bright);"></div></div>
    <div style="font-size:11px;color:var(--emerald);font-weight:600;margin-top:8px;">Cleared for mobilization</div>
  </div>

  <div class="mc-card mc-card-pad">
    <div class="mc-kpi-label">Ready &lt; 14 Days</div>
    <div class="mc-kpi-val"><?= $ready14 ?></div>
    <div class="mc-progress"><div class="mc-progress-bar" style="width:<?= count($standbyEligible) > 0 ? (int) round(($ready14 / count($standbyEligible)) * 100) : 0 ?>%;background:var(--ink);"></div></div>
    <div style="font-size:11px;color:var(--muted);margin-top:8px;">Immediate embarkation pool</div>
  </div>

  <div class="mc-card mc-card-pad">
    <div class="mc-kpi-label">Senior Officers</div>
    <div class="mc-kpi-val"><?= $seniorStandby ?></div>
    <div class="mc-progress"><div class="mc-progress-bar" style="width:<?= count($standbyEligible) > 0 ? (int) round(($seniorStandby / count($standbyEligible)) * 100) : 0 ?>%;background:var(--crimson);"></div></div>
    <div style="font-size:11px;color:var(--muted);margin-top:8px;">Master, C/O, C/E, 2/E, ETO</div>
  </div>

  <div class="mc-card mc-card-pad">
    <div class="mc-kpi-label">Total Active Roster</div>
    <div class="mc-kpi-val"><?= count($approvedRows) ?></div>
    <div style="font-size:11px;color:var(--muted);margin-top:14px;"><?= $deployedCount ?> onboard &bull; <?= max(0, count($approvedRows) - $deployedCount) ?> ashore</div>
  </div>

  <div class="mc-card mc-card-pad">
    <div class="mc-kpi-label">Open Principal RFQs</div>
    <div class="mc-kpi-val" style="color:<?= $openRfqTotal > 0 ? 'var(--crimson)' : 'var(--ink)' ?>;"><?= $openRfqTotal ?></div>
    <div class="font-mono-data" style="font-size:11px;color:var(--crimson);font-weight:700;margin-top:14px;">1-Hour Response Target</div>
    <div style="font-size:11px;color:var(--muted);margin-top:2px;">Active fleet manning orders</div>
  </div>
</div>

<!-- Crew Readiness Pipeline -->
<div class="mc-card mc-card-pad" style="margin-bottom:20px;">
  <div style="display:flex;flex-wrap:wrap;justify-content:space-between;align-items:center;gap:10px;margin-bottom:14px;">
    <div>
      <h2 style="margin:0;font-size:14px;font-weight:700;">Crew Mobilization Pipeline</h2>
      <div style="font-size:12px;color:var(--muted);margin-top:2px;">Approved seafarers by screening and readiness stage.</div>
    </div>
    <?php if ($can('pool.view')): ?>
      <a href="pool.php" class="mc-btn mc-btn-sm">Open Standby Pool &rarr;</a>
    <?php endif; ?>
  </div>
  <div class="mc-grid-5">
    <?php $i = 1; foreach ($stageDisplayLabels as $stKey => $stLabel): $isFinal = ($stKey === 'standby'); ?>
      <a href="<?= $can('pool.view') ? 'pool.php?stage=' . urlencode($stKey) : '#' ?>"
         style="display:block;padding:14px;border-radius:10px;text-decoration:none;color:var(--ink);border:1px solid <?= $isFinal ? 'var(--emerald-border)' : 'var(--hairline)' ?>;background:<?= $isFinal ? 'var(--emerald-bg)' : 'var(--canvas)' ?>;">
        <div class="font-mono-data" style="font-size:10px;font-weight:700;color:<?= $isFinal ? 'var(--emerald)' : 'var(--muted)' ?>;">STAGE 0<?= $i ?></div>
        <div style="font-size:12px;font-weight:700;margin-top:4px;"><?= htmlspecialchars($stLabel, ENT_QUOTES, 'UTF-8') ?></div>
        <div class="font-display" style="font-size:24px;font-weight:800;margin-top:8px;color:<?= $isFinal ? 'var(--emerald)' : 'var(--ink)' ?>;"><?= $stageCounts[$stKey] ?? 0 ?></div>
      </a>
    <?php $i++; endforeach; ?>
  </div>
</div>

<div class="mc-grid-12">
  <div class="mc-col-5" style="display:flex;flex-direction:column;gap:18px;">
    <div class="mc-card mc-card-pad">
      <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:14px;">
        <h2 style="margin:0;font-size:14px;font-weight:700;">Fleet Segment Distribution</h2>
        <span class="mc-badge">3 VESSEL WAVES</span>
      </div>
      <?php $totalApproved = max(1, count($approvedRows)); ?>
      <div style="display:flex;flex-direction:column;gap:14px;font-size:12px;">
        <div>
          <div style="display:flex;justify-content:space-between;margin-bottom:4px;"><strong>Wave 1: Dry Cargo &amp; Car Carriers</strong><span class="font-mono-data"><?= $waveCounts[1] ?> crew</span></div>
          <div class="mc-progress"><div class="mc-progress-bar" style="width:<?= (int) round(($waveCounts[1] / $totalApproved) * 100) ?>%;background:var(--ink);"></div></div>
        </div>
        <div>
          <div style="display:flex;justify-content:space-between;margin-bottom:4px;"><strong>Wave 2: Offshore Rigs</strong><span class="font-mono-data"><?= $waveCounts[2] ?> crew</span></div>
          <div class="mc-progress"><div class="mc-progress-bar" style="width:<?= (int) round(($waveCounts[2] / $totalApproved) * 100) ?>%;background:var(--crimson);"></div></div>
        </div>
        <div>
          <div style="display:flex;justify-content:space-between;margin-bottom:4px;"><strong>Wave 3: Cruise &amp; Private Yachts</strong><span class="font-mono-data"><?= $waveCounts[3] ?> crew</span></div>
          <div class="mc-progress"><div class="mc-progress-bar" style="width:<?= (int) round(($waveCounts[3] / $totalApproved) * 100) ?>%;background:var(--emerald-bright);"></div></div>
        </div>
      </div>
    </div>

    <div class="mc-card mc-card-pad">
      <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:14px;">
        <h2 style="margin:0;font-size:14px;font-weight:700;">Department Mix</h2>
        <span class="font-mono-data" style="font-size:10px;color:var(--muted);"><?= count($approvedRows) ?> TOTAL</span>
      </div>
      <div style="display:flex;flex-direction:column;gap:12px;font-size:12px;">
        <?php foreach ($deptCounts as $deptName => $deptCount): ?>
          <div>
            <div style="display:flex;justify-content:space-between;margin-bottom:4px;">
              <strong><?= htmlspecialchars($deptName, ENT_QUOTES, 'UTF-8') ?></strong>
              <span class="font-mono-data"><?= $deptCount ?> crew</span>
            </div>
            <div class="mc-progress">
              <div class="mc-progress-bar" style="width:<?= (int) round(($deptCount / $totalApproved) * 100) ?>%;background:var(--ink);"></div>
            </div>
          </div>
        <?php endforeach; ?>
      </div>
    </div>
  </div>

  <div class="mc-col-7" style="display:flex;flex-direction:column;gap:18px;">
    <?php if ($can('rfq.view_match')): ?>
      <div class="mc-card">
        <div class="mc-card-head">
          <div>
            <h3>Active Principal RFQs</h3>
            <div style="font-size:11px;color:var(--muted);">Open ship principal crew requests awaiting shortlist matching.</div>
          </div>
          <a href="rfqs.php" class="mc-btn mc-btn-sm">Open RFQ Matcher &rarr;</a>
        </div>
        <div>
          <?php if ($openRfqs === []): ?>
            <div style="padding:20px;font-size:12px;color:var(--muted);text-align:center;">No open principal RFQs in queue.</div>
          <?php else: foreach ($openRfqs as $rfq):
            $createdTs = strtotime((string) $rfq['created_at'] . ' UTC') ?: time();
            $elapsedSec = max(0, time() - $createdTs);
            $mins = (int) floor($elapsedSec / 60);
            $slaClass = $mins >= 50 ? 'mc-badge-red' : ($mins >= 30 ? 'mc-badge-amber' : 'mc-badge-green');
          ?>
            <div style="padding:12px 18px;border-bottom:1px solid var(--hairline);display:flex;justify-content:space-between;align-items:center;gap:12px;">
              <div>
                <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
                  <strong style="font-size:13px;"><?= htmlspecialchars((string) $rfq['company_name'], ENT_QUOTES, 'UTF-8') ?></strong>
                  <span class="mc-badge <?= $slaClass ?>" data-sla-start="<?= (int) $createdTs ?>">SLA <?= $mins ?>m</span>
                </div>
                <div style="font-size:11px;color:var(--muted);margin-top:3px;">
                  <?php if (!empty($rfq['fleet_size'])): ?>
                    <strong style="color:var(--ink);"><?= htmlspecialchars((string) $rfq['fleet_size'], ENT_QUOTES, 'UTF-8') ?></strong> &bull;
                  <?php endif; ?>
                  <?= htmlspecialchars((string) $rfq['vessel_class'], ENT_QUOTES, 'UTF-8') ?> &bull;
                  <?= htmlspecialchars((string) ($rfq['preferred_channel'] ?? 'WhatsApp Business'), ENT_QUOTES, 'UTF-8') ?> &bull;
                  <?= htmlspecialchars((string) $rfq['requested_ranks'], ENT_QUOTES, 'UTF-8') ?>
                </div>
              </div>
              <a href="rfqs.php?rfq_id=<?= (int) $rfq['id'] ?>" class="mc-btn mc-btn-primary mc-btn-sm">Match Crew</a>
            </div>
          <?php endforeach; endif; ?>
        </div>
      </div>
    <?php endif; ?>

    <?php if ($canPrincipals): ?>
      <div class="mc-card">
        <div class="mc-card-head">
          <div>
            <h3>Principal Onboarding &amp; 150-Day Provisional Track</h3>
            <div style="font-size:11px;color:var(--muted);">Self-registered ship principals in ISO 9001 due diligence and 2026 DMW filing.</div>
          </div>
          <div style="display:flex;gap:6px;flex-wrap:wrap;">
            <a href="<?= htmlspecialchars(mc_public_site_url() . '/principal-portal/', ENT_QUOTES, 'UTF-8') ?>" target="_blank" rel="noopener noreferrer" class="mc-btn mc-btn-sm">Public Portal &nearr;</a>
            <a href="principals.php" class="mc-btn mc-btn-sm">Open Principal Onboarding &rarr;</a>
          </div>
        </div>
        <div style="padding:12px 18px;border-bottom:1px solid var(--hairline);background:var(--canvas);display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:10px;text-align:center;">
          <div>
            <div class="font-mono-data" style="font-size:18px;font-weight:800;"><?= $prnStageStats['intake'] ?></div>
            <div style="font-size:10px;font-weight:700;color:var(--muted);text-transform:uppercase;">New Intake</div>
          </div>
          <div>
            <div class="font-mono-data" style="font-size:18px;font-weight:800;"><?= $prnStageStats['dd'] ?></div>
            <div style="font-size:10px;font-weight:700;color:var(--muted);text-transform:uppercase;">Due Diligence</div>
          </div>
          <div>
            <div class="font-mono-data" style="font-size:18px;font-weight:800;color:var(--emerald);"><?= $prnStageStats['provisional'] ?></div>
            <div style="font-size:10px;font-weight:700;color:var(--muted);text-transform:uppercase;">150d Active</div>
          </div>
          <div>
            <div class="font-mono-data" style="font-size:18px;font-weight:800;"><?= $prnStageStats['full'] ?></div>
            <div style="font-size:10px;font-weight:700;color:var(--muted);text-transform:uppercase;">Accredited</div>
          </div>
        </div>
        <div>
          <?php if ($recentPrincipals === []): ?>
            <div style="padding:18px;font-size:12px;color:var(--muted);text-align:center;">No principal onboarding dossiers yet.</div>
          <?php else: foreach ($recentPrincipals as $rp):
            $rpTier = (string) ($rp['dd_risk_tier'] ?? 'unassessed');
            $rpBadge = $rpTier === 'low' ? 'mc-badge-green' : ($rpTier === 'medium' ? 'mc-badge-amber' : (in_array($rpTier, ['high', 'blocked'], true) ? 'mc-badge-red' : ''));
          ?>
            <div style="padding:11px 18px;border-bottom:1px solid var(--hairline);display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap;">
              <div>
                <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;">
                  <strong style="font-size:13px;"><?= htmlspecialchars((string) $rp['company_name'], ENT_QUOTES, 'UTF-8') ?></strong>
                  <span class="mc-badge <?= $rpBadge ?>">DD <?= (int) ($rp['dd_score'] ?? 0) ?>/100</span>
                </div>
                <div class="font-mono-data" style="font-size:10.5px;color:var(--muted);margin-top:2px;">
                  <?= htmlspecialchars((string) $rp['app_code'], ENT_QUOTES, 'UTF-8') ?> &bull;
                  <?= htmlspecialchars((string) $rp['country_region'], ENT_QUOTES, 'UTF-8') ?> &bull;
                  <?= htmlspecialchars(strtoupper(str_replace('_', ' ', (string) $rp['track_stage'])), ENT_QUOTES, 'UTF-8') ?>
                </div>
              </div>
              <a href="principals.php?id=<?= (int) $rp['id'] ?>" class="mc-btn mc-btn-sm">Review Dossier</a>
            </div>
          <?php endforeach; endif; ?>
        </div>
      </div>
    <?php endif; ?>

    <div class="mc-card">
      <div class="mc-card-head">
        <div>
          <h3>Vessel Class Standby Bench</h3>
          <div style="font-size:11px;color:var(--muted);">Crew availability across active vessel types.</div>
        </div>
        <?php if ($can('pool.view')): ?>
          <a href="pool.php" class="mc-btn mc-btn-sm">View Full Roster</a>
        <?php endif; ?>
      </div>
      <div class="mc-table-wrap">
        <table class="mc-table">
          <thead>
            <tr>
              <th>Vessel Class</th>
              <th>Total Roster</th>
              <th>Standby Ready</th>
              <th>Ready &lt; 14d</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($vesselBench as $vName => $stats): ?>
              <tr>
                <td style="font-weight:700;"><?= htmlspecialchars($vName, ENT_QUOTES, 'UTF-8') ?></td>
                <td class="font-mono-data"><?= $stats['total'] ?></td>
                <td><span class="mc-badge <?= $stats['standby'] > 0 ? 'mc-badge-green' : '' ?>"><?= $stats['standby'] ?> ready</span></td>
                <td class="font-mono-data" style="color:var(--muted);"><?= $stats['immediate'] ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>
  </div>
</div>

<?php mc_render_footer(); ?>

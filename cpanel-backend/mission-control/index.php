<?php
declare(strict_types=1);

require_once __DIR__ . '/_auth.php';
require_once __DIR__ . '/_helpers.php';
require_once __DIR__ . '/_layout.php';

$user = require_auth(false);
$config = sssi_load_config();
$pdo = sssi_db($config);
$perms = is_array($user['permissions'] ?? null) ? $user['permissions'] : [];
$can = static fn (string $k): bool => in_array($k, $perms, true);

$pendingOpsCount = $can('intake.review_approve') ? mc_count_pending_intake($pdo) : 0;

// Strictly query ONLY approved seafarers for all pool KPIs, Funnel, Waves & Expiry Radar
$approvedStmt = $pdo->query(
    "SELECT id, ref_id, anon_code, approval_status, full_name, rank_title, department,
            vessel_class, availability_window, vetting_stage, vetting_score, phone_whatsapp,
            passport_expiry, sirb_expiry, coc_cop_expiry, visa_us_expiry, visa_schengen_expiry,
            medical_expiry, opito_bosiet_expiry, peme_status
     FROM seafarers
     WHERE approval_status = 'approved'
     ORDER BY id DESC"
);
$approvedRows = $approvedStmt->fetchAll();

$standbyEligible = [];
$ready14 = 0;
$seniorStandby = 0;
$redDocs = [];
$amberDocs = [];
$stageCounts = array_fill_keys(array_keys(MC_VETTING_STAGES), 0);
$waveCounts = [1 => 0, 2 => 0, 3 => 0];

foreach ($approvedRows as $sf) {
    $sf = mc_decrypt_seafarer_row($sf, $config);
    $stage = (string) ($sf['vetting_stage'] ?? 'intake');
    if (isset($stageCounts[$stage])) {
        $stageCounts[$stage]++;
    }

    $wave = MC_VESSEL_WAVE_MAP[(string) ($sf['vessel_class'] ?? '')] ?? 1;
    $waveCounts[$wave] = ($waveCounts[$wave] ?? 0) + 1;

    $exp = mc_seafarer_expiry_summary($sf);
    if ($exp['status'] === 'red') {
        $sf['_expiry'] = $exp;
        $redDocs[] = $sf;
    } elseif ($exp['status'] === 'amber') {
        $sf['_expiry'] = $exp;
        $amberDocs[] = $sf;
    }

    if (mc_is_public_matrix_eligible($sf)) {
        $standbyEligible[] = $sf;
        $avail = mc_map_public_availability((string) ($sf['availability_window'] ?? ''));
        if ($avail === 'Immediate' || $avail === '< 14 Days') {
            $ready14++;
        }
        if (mc_is_senior_officer((string) ($sf['rank_title'] ?? ''))) {
            $seniorStandby++;
        }
    }
}

$openRfqs = [];
if ($can('rfq.view_match')) {
    $rfqStmt = $pdo->query(
        "SELECT id, rfq_code, principal_name, company_name, country_region, preferred_channel,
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
$recentLogs = $pdo->query(
    'SELECT actor_label, action, target, details, created_at FROM audit_logs ORDER BY id DESC LIMIT 6'
)->fetchAll();

mc_render_header($user, 'overview', 'Executive Overview', $pendingOpsCount);
?>

<?php if ($can('intake.review_approve') && $pendingOpsCount > 0): ?>
  <div class="mc-card" style="margin-bottom:18px;border-left:4px solid var(--crimson);background:var(--crimson-tint);">
    <div class="mc-card-pad" style="display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:12px;">
      <div>
        <div class="font-mono-data" style="font-size:10px;font-weight:700;color:var(--crimson);text-transform:uppercase;letter-spacing:0.08em;">Ops Intake Quarantine Alert</div>
        <div style="font-size:14px;font-weight:700;margin-top:2px;">
          <?= $pendingOpsCount ?> self-registered seafarer<?= $pendingOpsCount === 1 ? '' : 's' ?> awaiting manual Ops verification
        </div>
        <div style="font-size:12px;color:var(--muted);">Quarantined applications remain excluded from Standby Pool, KPIs, and Public Matrix until approved.</div>
      </div>
      <a href="intake-queue.php" class="mc-btn mc-btn-primary">Review Quarantine Gate &rarr;</a>
    </div>
  </div>
<?php endif; ?>

<div class="mc-grid-5" style="margin-bottom:20px;">
  <div class="mc-card mc-card-pad">
    <div class="mc-kpi-label">Pre-Vetted Standby</div>
    <div class="mc-kpi-val"><?= count($standbyEligible) ?></div>
    <div class="mc-progress"><div class="mc-progress-bar" style="width:<?= min(100, count($standbyEligible) * 4) ?>%;background:var(--emerald-bright);"></div></div>
    <div style="font-size:11px;color:var(--emerald);font-weight:600;margin-top:8px;">Live on /api/crew-matrix.php</div>
  </div>

  <div class="mc-card mc-card-pad">
    <div class="mc-kpi-label">Ready &lt; 14 Days</div>
    <div class="mc-kpi-val"><?= $ready14 ?></div>
    <div class="mc-progress"><div class="mc-progress-bar" style="width:<?= count($standbyEligible) > 0 ? (int) round(($ready14 / count($standbyEligible)) * 100) : 0 ?>%;background:var(--ink);"></div></div>
    <div style="font-size:11px;color:var(--muted);margin-top:8px;">Immediate deployment bench</div>
  </div>

  <div class="mc-card mc-card-pad">
    <div class="mc-kpi-label">Senior Officers</div>
    <div class="mc-kpi-val"><?= $seniorStandby ?></div>
    <div class="mc-progress"><div class="mc-progress-bar" style="width:<?= count($standbyEligible) > 0 ? (int) round(($seniorStandby / count($standbyEligible)) * 100) : 0 ?>%;background:var(--crimson);"></div></div>
    <div style="font-size:11px;color:var(--muted);margin-top:8px;">Master, C/O, C/E, 2/E, ETO</div>
  </div>

  <div class="mc-card mc-card-pad">
    <div class="mc-kpi-label">Expiry Radar (Approved)</div>
    <div style="display:flex;align-items:baseline;gap:8px;margin-top:6px;">
      <span class="mc-kpi-val" style="margin:0;color:var(--crimson);"><?= count($redDocs) ?></span>
      <span class="font-mono-data" style="font-size:11px;color:var(--crimson);">Red &lt;30d</span>
      <span style="color:var(--hairline);">/</span>
      <span class="font-display" style="font-size:20px;font-weight:800;color:var(--amber);"><?= count($amberDocs) ?></span>
      <span class="font-mono-data" style="font-size:11px;color:var(--amber);">Amber</span>
    </div>
    <div style="font-size:11px;color:var(--muted);margin-top:12px;">Red docs auto-hidden from matrix</div>
  </div>

  <div class="mc-card mc-card-pad">
    <div class="mc-kpi-label">Open B2B RFQs</div>
    <div class="mc-kpi-val"><?= $openRfqTotal ?></div>
    <div class="font-mono-data" style="font-size:11px;color:var(--crimson);font-weight:700;margin-top:14px;">Sub-1-Hour SLA Active</div>
    <div style="font-size:11px;color:var(--muted);margin-top:2px;">Approved pool matching only</div>
  </div>
</div>

<!-- 5-Stage ISO 9001 Pipeline Funnel -->
<div class="mc-card mc-card-pad" style="margin-bottom:20px;">
  <div style="display:flex;flex-wrap:wrap;justify-content:space-between;align-items:center;gap:10px;margin-bottom:14px;">
    <div>
      <h2 style="margin:0;font-size:14px;font-weight:700;">ISO 9001 Vetting Pipeline Funnel (Approved Crew Only)</h2>
      <div style="font-size:12px;color:var(--muted);margin-top:2px;">Aligned with ISO 9001 Reg. 53Q19771 &amp; RA 12021 Sec. 57.</div>
    </div>
    <?php if ($can('pool.view')): ?>
      <a href="pool.php" class="mc-btn mc-btn-sm">Open Standby Pool &rarr;</a>
    <?php endif; ?>
  </div>
  <div class="mc-grid-5">
    <?php $i = 1; foreach (MC_VETTING_STAGES as $stKey => $stLabel): $isFinal = ($stKey === 'standby'); ?>
      <a href="<?= $can('pool.view') ? 'pool.php?stage=' . urlencode($stKey) : '#' ?>"
         style="display:block;padding:14px;border-radius:10px;text-decoration:none;color:var(--ink);border:1px solid <?= $isFinal ? 'var(--emerald-border)' : 'var(--hairline)' ?>;background:<?= $isFinal ? 'var(--emerald-bg)' : 'var(--canvas)' ?>;">
        <div class="font-mono-data" style="font-size:10px;font-weight:700;color:<?= $isFinal ? 'var(--emerald)' : 'var(--muted)' ?>;">STAGE 0<?= $i ?></div>
        <div style="font-size:12px;font-weight:700;margin-top:4px;"><?= htmlspecialchars($stLabel, ENT_QUOTES, 'UTF-8') ?></div>
        <div class="font-display" style="font-size:24px;font-weight:800;margin-top:8px;color:<?= $isFinal ? 'var(--emerald)' : 'var(--ink)' ?>;"><?= $stageCounts[$stKey] ?></div>
      </a>
    <?php $i++; endforeach; ?>
  </div>
</div>

<div class="mc-grid-12">
  <div class="mc-col-5" style="display:flex;flex-direction:column;gap:18px;">
    <div class="mc-card mc-card-pad">
      <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:14px;">
        <h2 style="margin:0;font-size:14px;font-weight:700;">Fleet Wave Distribution</h2>
        <span class="mc-badge mc-badge-red">ZERO HAZARDOUS CARGO</span>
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

    <div class="mc-card">
      <div class="mc-card-head">
        <h3>Recent Security &amp; Ops Audit Log</h3>
        <span class="font-mono-data" style="font-size:10px;color:var(--muted);">IMMUTABLE</span>
      </div>
      <div>
        <?php if ($recentLogs === []): ?>
          <div style="padding:18px;font-size:12px;color:var(--muted);text-align:center;">No audit events recorded yet.</div>
        <?php else: foreach ($recentLogs as $log): ?>
          <div style="padding:11px 16px;border-bottom:1px solid var(--hairline);font-size:12px;">
            <div style="display:flex;justify-content:space-between;gap:8px;align-items:center;">
              <span class="mc-badge"><?= htmlspecialchars((string) $log['action'], ENT_QUOTES, 'UTF-8') ?></span>
              <span class="font-mono-data" style="font-size:10px;color:var(--muted);"><?= htmlspecialchars((string) $log['created_at'], ENT_QUOTES, 'UTF-8') ?></span>
            </div>
            <div style="font-weight:700;margin-top:4px;"><?= htmlspecialchars((string) $log['target'], ENT_QUOTES, 'UTF-8') ?></div>
            <div style="font-size:11px;color:var(--muted);"><?= htmlspecialchars((string) ($log['details'] ?? ''), ENT_QUOTES, 'UTF-8') ?></div>
          </div>
        <?php endforeach; endif; ?>
      </div>
    </div>
  </div>

  <div class="mc-col-7" style="display:flex;flex-direction:column;gap:18px;">
    <?php if ($can('rfq.view_match')): ?>
      <div class="mc-card">
        <div class="mc-card-head">
          <div>
            <h3>Priority B2B RFQs (Sub-1-Hour SLA)</h3>
            <div style="font-size:11px;color:var(--muted);">Match against Pre-Vetted Standby officers only.</div>
          </div>
          <a href="rfqs.php" class="mc-btn mc-btn-sm">Open RFQ Matcher &rarr;</a>
        </div>
        <div>
          <?php if ($openRfqs === []): ?>
            <div style="padding:20px;font-size:12px;color:var(--muted);text-align:center;">No open B2B RFQs in queue.</div>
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
                  <?= htmlspecialchars((string) ($rfq['country_region'] ?? ''), ENT_QUOTES, 'UTF-8') ?> &bull;
                  <?= htmlspecialchars((string) $rfq['vessel_class'], ENT_QUOTES, 'UTF-8') ?> &bull;
                  <?= htmlspecialchars((string) $rfq['requested_ranks'], ENT_QUOTES, 'UTF-8') ?>
                </div>
              </div>
              <a href="rfqs.php?rfq_id=<?= (int) $rfq['id'] ?>" class="mc-btn mc-btn-primary mc-btn-sm">Match Crew</a>
            </div>
          <?php endforeach; endif; ?>
        </div>
      </div>
    <?php endif; ?>

    <?php if ($can('pool.view')): ?>
      <div class="mc-card">
        <div class="mc-card-head">
          <div>
            <h3>Document Expiry Action Queue (&le; 90 Days)</h3>
            <div style="font-size:11px;color:var(--muted);">Approved crew only. Red (&lt;30d) rows are hidden from the Public Matrix.</div>
          </div>
          <a href="pool.php?expiry=red" class="mc-btn mc-btn-sm">Filter Red Docs</a>
        </div>
        <div>
          <?php $expQueue = array_slice(array_merge($redDocs, $amberDocs), 0, 8); ?>
          <?php if ($expQueue === []): ?>
            <div style="padding:20px;font-size:12px;color:var(--muted);text-align:center;">All approved crew documents are valid &gt; 90 days.</div>
          <?php else: foreach ($expQueue as $sf):
            $w = $sf['_expiry'];
            $isRed = ($w['status'] === 'red');
            $waNum = preg_replace('/\D+/', '', (string) ($sf['phone_whatsapp'] ?? ''));
            $waText = rawurlencode(sprintf(
              'Magandang araw %s (Ref: %s). Sea Sunshine Shipping Manila Crewing Desk here. Your %s is due for renewal (%d days remaining). Please send your renewed copy so we keep your standby profile active. Zero placement fee (RA 12021 Sec. 31).',
              (string) $sf['full_name'],
              (string) $sf['ref_id'],
              (string) $w['worst_doc'],
              (int) ($w['min_days'] ?? 0)
            ));
          ?>
            <div style="padding:11px 18px;border-bottom:1px solid var(--hairline);display:flex;flex-wrap:wrap;justify-content:space-between;align-items:center;gap:10px;font-size:12px;">
              <div>
                <div style="display:flex;align-items:center;gap:8px;">
                  <strong><?= htmlspecialchars((string) $sf['full_name'], ENT_QUOTES, 'UTF-8') ?></strong>
                  <span class="mc-badge <?= $isRed ? 'mc-badge-red' : 'mc-badge-amber' ?>"><?= $isRed ? 'RED' : 'AMBER' ?> &bull; <?= (int) $w['min_days'] ?>d</span>
                </div>
                <div style="font-size:11px;color:var(--muted);margin-top:2px;">
                  <?= htmlspecialchars((string) $sf['rank_title'], ENT_QUOTES, 'UTF-8') ?> (<?= htmlspecialchars((string) $sf['vessel_class'], ENT_QUOTES, 'UTF-8') ?>) &bull;
                  <strong><?= htmlspecialchars((string) $w['worst_doc'], ENT_QUOTES, 'UTF-8') ?></strong>
                </div>
              </div>
              <div style="display:flex;gap:6px;">
                <?php if ($waNum !== ''): ?>
                  <a href="https://wa.me/<?= htmlspecialchars($waNum, ENT_QUOTES, 'UTF-8') ?>?text=<?= $waText ?>" target="_blank" rel="noopener noreferrer" class="mc-btn mc-btn-emerald mc-btn-sm">WhatsApp</a>
                <?php endif; ?>
                <a href="pool.php?open=<?= (int) $sf['id'] ?>" class="mc-btn mc-btn-sm">Dossier</a>
              </div>
            </div>
          <?php endforeach; endif; ?>
        </div>
      </div>
    <?php endif; ?>
  </div>
</div>

<?php mc_render_footer(); ?>

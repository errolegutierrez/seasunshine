<?php
declare(strict_types=1);

/**
 * Sea Sunshine Shipping, Inc. — 72-Hour Tokenized Zero-PII Principal Shortlist Room
 * No login required; authenticated strictly by 64-char cryptographic token + expiry.
 * ZERO PII: Never queries or renders full_name, email, phone_whatsapp, passport_no, sirb_no, or cv_filename.
 */

require_once dirname(__DIR__) . '/api/_bootstrap.php';
require_once dirname(__DIR__) . '/mission-control/_helpers.php';
require_once dirname(__DIR__) . '/mission-control/_auth.php';

if (PHP_SAPI !== 'cli' && !headers_sent()) {
    header('X-Robots-Tag: noindex, nofollow, noarchive');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Referrer-Policy: no-referrer');
}

mc_enforce_https();
sssi_start_secure_session();

$config = sssi_load_config();
$pdo = sssi_db($config);

$token = strtolower(trim((string) ($_GET['token'] ?? ($_POST['token'] ?? ''))));
$room = null;
$rfq = null;
$officers = [];
$feedback = [];
$notice = '';
$error = '';

if (preg_match('/^[a-f0-9]{64}$/', $token) === 1) {
    $tokenHash = sssi_hash_token_512($token);
    $stmt = $pdo->prepare(
        'SELECT sr.*, r.rfq_code, r.company_name, r.principal_name, r.vessel_class AS rfq_vessel_class, r.requested_ranks
         FROM shortlist_rooms sr
         INNER JOIN rfq_inquiries r ON r.id = sr.rfq_id
         WHERE sr.token_hash = :token_hash
         LIMIT 1'
    );
    $stmt->execute([':token_hash' => $tokenHash]);
    $candidate = $stmt->fetch();
    if (is_array($candidate)) {
        $expTs = strtotime((string) $candidate['expires_at'] . ' UTC');
        if ($expTs !== false && $expTs > time()) {
            $room = $candidate;
        }
    }
}

if ($room === null) {
    http_response_code(404);
    ?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <meta name="robots" content="noindex, nofollow" />
  <title>Shortlist Room Unavailable — Sea Sunshine Shipping, Inc.</title>
</head>
<body style="margin:0;background:#FAF9F6;color:#0F1C26;font-family:Inter,system-ui,sans-serif;min-height:100vh;display:flex;align-items:center;justify-content:center;padding:24px;">
  <div style="max-width:480px;width:100%;background:#FFFFFF;border:1px solid #E5E2DC;border-top:3px solid #A80000;border-radius:14px;padding:28px;">
    <div style="font-family:'JetBrains Mono',monospace;font-size:11px;font-weight:700;color:#A80000;text-transform:uppercase;">72-Hour Shortlist Room Expired or Invalid</div>
    <h1 style="margin:8px 0 10px;font-size:20px;">This Private Shortlist Link Is No Longer Active</h1>
    <p style="margin:0 0 16px;font-size:13px;line-height:1.6;color:#4A5568;">For RA 10173 &amp; GDPR data protection, Principal Shortlist Rooms expire automatically after 72 hours. Contact SSSI Operations (<a href="mailto:manning@seasunshineshipping.com.ph" style="color:#A80000;">manning@seasunshineshipping.com.ph</a>) for a fresh shortlist link.</p>
    <a href="/" style="display:inline-block;padding:10px 16px;border-radius:8px;background:#A80000;color:#FFFFFF;text-decoration:none;font-size:12px;font-weight:600;">Visit seasunshineshipping.com.ph</a>
  </div>
</body>
</html>
    <?php
    exit;
}

$seafarerIds = json_decode((string) ($room['seafarer_ids_json'] ?? '[]'), true);
$seafarerIds = is_array($seafarerIds)
    ? array_values(array_unique(array_filter(array_map('intval', $seafarerIds), static fn (int $n): bool => $n > 0)))
    : [];

$feedback = json_decode((string) ($room['principal_feedback_json'] ?? '{}'), true);
if (!is_array($feedback)) {
    $feedback = [];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    sssi_enforce_rate_limit($config, 'shortlist_feedback');
    $submittedCsrf = isset($_POST['csrf_token']) ? (string) $_POST['csrf_token'] : null;
    $expectedCsrf = $_SESSION['sssi_csrf_token'] ?? null;
    if (!is_string($expectedCsrf) || !is_string($submittedCsrf) || !hash_equals($expectedCsrf, $submittedCsrf)) {
        $error = 'Security token expired. Please refresh the page and submit again.';
    } else {
        $sfId = (int) ($_POST['seafarer_id'] ?? 0);
        $decision = trim((string) ($_POST['decision'] ?? ''));
        $note = sssi_sanitize_text($_POST['principal_note'] ?? '', 400);

        if (!in_array($sfId, $seafarerIds, true) || !in_array($decision, ['interview', 'select'], true)) {
            $error = 'Invalid officer selection or decision.';
        } else {
            $anonStmt = $pdo->prepare("SELECT anon_code, rank_title, vessel_class FROM seafarers WHERE id = :id AND approval_status = 'approved' LIMIT 1");
            $anonStmt->execute([':id' => $sfId]);
            $anonRow = $anonStmt->fetch();

            $feedback[(string) $sfId] = [
                'decision' => $decision,
                'note' => $note,
                'updated_at' => gmdate('Y-m-d H:i:s') . ' UTC',
            ];

            $upd = $pdo->prepare('UPDATE shortlist_rooms SET principal_feedback_json = :fb WHERE id = :id');
            $upd->execute([
                ':fb' => (string) json_encode($feedback, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                ':id' => (int) $room['id'],
            ]);

            $anonCode = is_array($anonRow) ? (string) $anonRow['anon_code'] : ('ID#' . $sfId);
            $actionLabel = $decision === 'interview' ? 'Request Interview' : 'Select for Vessel';
            mc_audit_log(
                $pdo,
                'PRINCIPAL_SHORTLIST_ACTION',
                sprintf('%s (%s)', $room['rfq_code'], $anonCode),
                sprintf('Principal %s clicked "%s" (%s)', $room['company_name'], $actionLabel, $note !== '' ? $note : 'No note'),
                null,
                'Principal: ' . (string) $room['company_name']
            );

            sssi_send_mail(
                $config,
                (string) ($config['MANNING_EMAIL'] ?? 'manning@seasunshineshipping.com.ph'),
                sprintf('[Shortlist %s] %s — %s (%s)', $room['rfq_code'], $room['company_name'], $actionLabel, $anonCode),
                implode("\n", [
                    'Principal Action in 72-Hour Shortlist Room',
                    'RFQ: ' . $room['rfq_code'] . ' (' . $room['company_name'] . ')',
                    'Officer Anon Code: ' . $anonCode,
                    'Decision: ' . $actionLabel,
                    'Principal Note: ' . ($note !== '' ? $note : 'None'),
                    'Timestamp (UTC): ' . gmdate('c'),
                ])
            );

            $notice = sprintf('Recorded "%s" for %s. Manila Operations has been notified.', $actionLabel, $anonCode);
        }
    }
}

if ($seafarerIds !== []) {
    $placeholders = implode(',', array_fill(0, count($seafarerIds), '?'));
    // STRICT ZERO-PII QUERY: only anonymized attributes
    $sql = "SELECT id, anon_code, rank_title, department, vessel_class, availability_window,
                   vetting_score, peme_status, passport_expiry, sirb_expiry, coc_cop_expiry,
                   visa_us_expiry, visa_schengen_expiry, medical_expiry, opito_bosiet_expiry
            FROM seafarers
            WHERE approval_status = 'approved'
              AND vetting_stage = 'standby'
              AND anon_code IS NOT NULL
              AND id IN ($placeholders)
            ORDER BY vetting_score DESC, id DESC";
    $qStmt = $pdo->prepare($sql);
    $qStmt->execute($seafarerIds);
    foreach ($qStmt->fetchAll() as $sf) {
        if (mc_seafarer_expiry_summary($sf)['status'] === 'red') {
            continue;
        }
        $officers[] = [
            'id' => (int) $sf['id'],
            'anon_code' => (string) $sf['anon_code'],
            'rank_title' => (string) $sf['rank_title'],
            'department' => mc_map_public_dept((string) $sf['department']),
            'vessel_class' => (string) $sf['vessel_class'],
            'availability' => mc_map_public_availability((string) $sf['availability_window']),
            'vetting_score' => (float) $sf['vetting_score'],
            'peme_status' => strtoupper((string) $sf['peme_status']),
            'certs' => mc_build_public_certs_summary($sf),
        ];
    }
}

$csrfToken = sssi_get_or_create_csrf_token();
$hoursLeft = max(1, (int) ceil(((strtotime((string) $room['expires_at'] . ' UTC') ?: time()) - time()) / 3600));
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <meta name="robots" content="noindex, nofollow" />
  <title>Zero-PII Shortlist Room <?= htmlspecialchars((string) $room['rfq_code'], ENT_QUOTES, 'UTF-8') ?> — Sea Sunshine Shipping, Inc.</title>
  <link rel="preconnect" href="https://fonts.googleapis.com" />
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin />
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=JetBrains+Mono:wght@500;600;700&family=Plus+Jakarta+Sans:wght@600;700;800&display=swap" rel="stylesheet" />
  <style>
    * { box-sizing: border-box; }
    body { margin: 0; background: #FAF9F6; color: #0F1C26; font-family: 'Inter', system-ui, sans-serif; line-height: 1.5; }
    .wrap { max-width: 1020px; margin: 0 auto; padding: 28px 20px 56px; }
    .header { background: #FFFFFF; border: 1px solid #E5E2DC; border-top: 3px solid #A80000; border-radius: 14px; padding: 22px 24px; display: flex; flex-wrap: wrap; justify-content: space-between; align-items: center; gap: 14px; margin-bottom: 20px; }
    .grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(300px, 1fr)); gap: 16px; }
    .card { background: #FFFFFF; border: 1px solid #E5E2DC; border-radius: 14px; padding: 20px; display: flex; flex-direction: column; justify-content: space-between; gap: 14px; }
    .mono { font-family: 'JetBrains Mono', monospace; }
    .badge { display: inline-block; padding: 3px 8px; border-radius: 6px; font-family: 'JetBrains Mono', monospace; font-size: 10px; font-weight: 700; border: 1px solid #E5E2DC; background: #F2F0EC; }
    .badge-red { background: #FDF2F2; border-color: #F0D4D4; color: #A80000; }
    .badge-green { background: #ECFDF5; border-color: #A7F3D0; color: #0F766E; }
    .btn { padding: 9px 13px; border-radius: 8px; border: 1px solid #E5E2DC; background: #FAF9F6; color: #0F1C26; font-size: 12px; font-weight: 700; cursor: pointer; }
    .btn-primary { background: #A80000; border-color: #A80000; color: #FFFFFF; }
    .btn-emerald { background: #0F766E; border-color: #0F766E; color: #FFFFFF; }
    .input { width: 100%; padding: 8px 10px; border-radius: 8px; border: 1px solid #E5E2DC; background: #FAF9F6; font-size: 12px; font-family: inherit; }
  </style>
</head>
<body>
  <div class="wrap">
    <header class="header">
      <div style="display:flex;align-items:center;gap:14px;">
        <svg width="56" height="28" viewBox="0 0 116 56" fill="none" xmlns="http://www.w3.org/2000/svg" aria-hidden="true">
          <circle cx="62" cy="14" r="10.5" fill="#A80000" />
          <path d="M6 37 L18 37 L18 22 L23 22 L25 19 L31 19 L31 40 L98 40 L101 37 L112 37 L101 49 L16 49 Z" stroke="#0F1C26" stroke-width="2.4" stroke-linejoin="round" stroke-linecap="round" />
          <rect x="37" y="30" width="11.5" height="10" stroke="#0F1C26" stroke-width="2.2" stroke-linejoin="round" />
          <rect x="52" y="30" width="11.5" height="10" stroke="#0F1C26" stroke-width="2.2" stroke-linejoin="round" />
          <rect x="67" y="30" width="11.5" height="10" stroke="#0F1C26" stroke-width="2.2" stroke-linejoin="round" />
          <rect x="82" y="30" width="11.5" height="10" stroke="#0F1C26" stroke-width="2.2" stroke-linejoin="round" />
        </svg>
        <div>
          <div style="font-family:'Plus Jakarta Sans',sans-serif;font-weight:800;font-size:17px;">Sea Sunshine Shipping, Inc. — Private Shortlist Room</div>
          <div class="mono" style="font-size:11px;color:#4A5568;">Prepared for <strong><?= htmlspecialchars((string) $room['company_name'], ENT_QUOTES, 'UTF-8') ?></strong> &bull; <?= htmlspecialchars((string) $room['rfq_code'], ENT_QUOTES, 'UTF-8') ?></div>
        </div>
      </div>
      <div style="text-align:right;">
        <span class="badge badge-red">ZERO PII EXPOSED (RA 10173 / GDPR)</span>
        <div class="mono" style="font-size:11px;color:#64748B;margin-top:4px;">Link expires in ~<?= $hoursLeft ?>h &bull; ISO 9001: PH187-QC</div>
      </div>
    </header>

    <?php if ($notice !== ''): ?>
      <div style="padding:12px 16px;border-radius:10px;background:#ECFDF5;border:1px solid #A7F3D0;color:#0F766E;font-size:13px;font-weight:600;margin-bottom:16px;"><?= htmlspecialchars($notice, ENT_QUOTES, 'UTF-8') ?></div>
    <?php endif; ?>
    <?php if ($error !== ''): ?>
      <div style="padding:12px 16px;border-radius:10px;background:#FDF2F2;border:1px solid #F0D4D4;color:#A80000;font-size:13px;font-weight:600;margin-bottom:16px;"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></div>
    <?php endif; ?>

    <div class="grid">
      <?php if ($officers === []): ?>
        <div class="card" style="grid-column:1 / -1;text-align:center;color:#4A5568;font-size:13px;">
          No eligible standby officers remain in this shortlist. Contact Manila Operations for updated candidates.
        </div>
      <?php else: foreach ($officers as $off):
        $fb = $feedback[(string) $off['id']] ?? null;
      ?>
        <article class="card">
          <div>
            <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;margin-bottom:8px;">
              <span class="badge badge-red"><?= htmlspecialchars($off['anon_code'], ENT_QUOTES, 'UTF-8') ?></span>
              <span class="badge badge-green">Vetting <?= number_format($off['vetting_score'], 1) ?>/5.0</span>
            </div>
            <h2 style="margin:0 0 4px;font-family:'Plus Jakarta Sans',sans-serif;font-size:18px;"><?= htmlspecialchars($off['rank_title'], ENT_QUOTES, 'UTF-8') ?></h2>
            <div style="font-size:12px;color:#4A5568;margin-bottom:10px;"><?= htmlspecialchars($off['vessel_class'], ENT_QUOTES, 'UTF-8') ?> &bull; <?= htmlspecialchars($off['department'], ENT_QUOTES, 'UTF-8') ?></div>
            <div style="display:flex;flex-wrap:wrap;gap:6px;margin-bottom:10px;">
              <span class="badge">PEME: <?= htmlspecialchars($off['peme_status'], ENT_QUOTES, 'UTF-8') ?></span>
              <span class="badge">Ready: <?= htmlspecialchars($off['availability'], ENT_QUOTES, 'UTF-8') ?></span>
            </div>
            <div style="font-size:12px;color:#4A5568;"><strong>Verified Credentials:</strong> <?= htmlspecialchars($off['certs'], ENT_QUOTES, 'UTF-8') ?></div>
            <?php if (is_array($fb)): ?>
              <div style="margin-top:10px;padding:8px 10px;border-radius:8px;background:#ECFDF5;border:1px solid #A7F3D0;font-size:11px;color:#0F766E;">
                <strong>Your Selection:</strong> <?= $fb['decision'] === 'select' ? 'Selected for Vessel' : 'Interview Requested' ?>
                <?php if (!empty($fb['note'])): ?> &mdash; <?= htmlspecialchars((string) $fb['note'], ENT_QUOTES, 'UTF-8') ?><?php endif; ?>
              </div>
            <?php endif; ?>
          </div>

          <form method="post" action="?token=<?= urlencode($token) ?>" style="display:flex;flex-direction:column;gap:8px;padding-top:10px;border-top:1px solid #E5E2DC;">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>" />
            <input type="hidden" name="token" value="<?= htmlspecialchars($token, ENT_QUOTES, 'UTF-8') ?>" />
            <input type="hidden" name="seafarer_id" value="<?= (int) $off['id'] ?>" />
            <input type="text" name="principal_note" class="input" placeholder="Optional note (e.g., preferred interview time UTC)..." />
            <div style="display:flex;gap:8px;">
              <button type="submit" name="decision" value="interview" class="btn btn-primary" style="flex:1;">Request Interview</button>
              <button type="submit" name="decision" value="select" class="btn btn-emerald" style="flex:1;">Select for Vessel</button>
            </div>
          </form>
        </article>
      <?php endforeach; endif; ?>
    </div>

    <footer class="mono" style="margin-top:28px;padding-top:16px;border-top:1px solid #E5E2DC;font-size:11px;color:#64748B;text-align:center;">
      Sea Sunshine Shipping, Inc. &bull; ISO 9001: PH187-QC &bull; TQCSI / JAS-ANZ &bull; POEA-043-SB-060221-R-MLC &bull; 3rd Floor Delgado Building, Port Area, Manila 1018
    </footer>
  </div>
</body>
</html>

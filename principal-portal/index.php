<?php
declare(strict_types=1);

/**
 * Sea Sunshine Shipping, Inc. — Principal Self-Registration, RFQ &
 * 2026 DMW 150-Day Provisional Onboarding Portal (noindex, nofollow)
 *
 * Mode A (no ?token=): 3-Step Self-Registration & RFQ Application Wizard
 * Mode B (valid ?token=): Tokenized Due Diligence & Provisional Track Workspace
 * Mode C (invalid/expired ?token=): HTTP 404 branded renewal notice
 */

require_once dirname(__DIR__) . '/api/_bootstrap.php';
require_once dirname(__DIR__) . '/mission-control/_helpers.php';
require_once dirname(__DIR__) . '/mission-control/_auth.php';

if (PHP_SAPI !== 'cli' && !headers_sent()) {
    header('X-Robots-Tag: noindex, nofollow, noarchive');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
    header('Referrer-Policy: no-referrer');
}

mc_enforce_https();
sssi_start_secure_session();

$config = sssi_load_config();
$pdo = sssi_db($config);
$csrfToken = sssi_get_or_create_csrf_token();

$rawToken = strtolower(trim((string) ($_GET['token'] ?? '')));
$hasTokenParam = isset($_GET['token']) && $rawToken !== '';
$isWelcome = ((string) ($_GET['welcome'] ?? '')) === '1';

$mode = 'register';
$app = null;
$docsByType = [];
$linkedRfqs = [];
$dmwAcc = null;
$ddSummary = null;
$vesselList = [];
$daysRemaining = null;
$portalLink = '';

if ($hasTokenParam) {
    $valid = false;
    if (preg_match('/^[a-f0-9]{64}$/', $rawToken) === 1) {
        $tokenHash = sssi_hash_token_512($rawToken);
        $stmt = $pdo->prepare('SELECT * FROM principal_applications WHERE access_token_hash = :hash LIMIT 1');
        $stmt->execute([':hash' => $tokenHash]);
        $candidate = $stmt->fetch();
        if (is_array($candidate)) {
            $expTs = strtotime((string) ($candidate['token_expires_at'] ?? '') . ' UTC');
            if ($expTs !== false && $expTs > time()) {
                $app = mc_decrypt_principal_row($candidate, $config);
                $valid = true;
            }
        }
    }

    if (!$valid || $app === null) {
        $mode = 'invalid';
        http_response_code(404);
    } else {
        $mode = 'workspace';
        $appId = (int) $app['id'];
        $docStmt = $pdo->prepare('SELECT * FROM principal_documents WHERE application_id = :id ORDER BY id ASC');
        $docStmt->execute([':id' => $appId]);
        $docs = $docStmt->fetchAll();
        foreach ($docs as $d) {
            $docsByType[(string) $d['doc_type']] = $d;
        }
        $ddSummary = mc_compute_principal_dd($app, $docs);

        $rfqStmt = $pdo->prepare(
            'SELECT id, rfq_code, vessel_class, requested_ranks, status, created_at,
                    (SELECT COUNT(*) FROM shortlist_rooms sr WHERE sr.rfq_id = rfq_inquiries.id AND sr.expires_at > :now) AS active_shortlists
             FROM rfq_inquiries
             WHERE principal_application_id = :id
             ORDER BY created_at DESC, id DESC'
        );
        $rfqStmt->execute([':id' => $appId, ':now' => gmdate('Y-m-d H:i:s')]);
        $linkedRfqs = $rfqStmt->fetchAll();

        if (!empty($app['dmw_accreditation_id'])) {
            $dmwStmt = $pdo->prepare('SELECT * FROM dmw_accreditations WHERE id = :id LIMIT 1');
            $dmwStmt->execute([':id' => (int) $app['dmw_accreditation_id']]);
            $dmwRow = $dmwStmt->fetch();
            if (is_array($dmwRow)) {
                $dmwAcc = $dmwRow;
                $todayMid = strtotime(gmdate('Y-m-d') . ' 00:00:00 UTC') ?: time();
                $deadTs = strtotime((string) ($dmwRow['deadline_150_day'] ?? '') . ' 00:00:00 UTC');
                if ($deadTs !== false) {
                    $daysRemaining = (int) round(($deadTs - $todayMid) / 86400);
                }
            }
        }

        $decodedVessels = json_decode((string) ($app['vessel_classes_json'] ?? '[]'), true);
        $vesselList = is_array($decodedVessels) ? array_values(array_map('strval', $decodedVessels)) : [];
        $publicBase = rtrim((string) ($config['PUBLIC_SITE_URL'] ?? 'https://seasunshineshipping.com.ph'), '/');
        $portalLink = $publicBase . '/principal-portal/?token=' . $rawToken;
    }
}

$b2bWaNumber = preg_replace('/\D+/', '', (string) ($config['B2B_WHATSAPP_NUMBER'] ?? '639608407698'));
$wechatId = (string) ($config['WECHAT_OPS_ID'] ?? 'SSSI_Manila_Ops');
$manningEmail = (string) ($config['MANNING_EMAIL'] ?? 'manning@seasunshineshipping.com.ph');
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <meta name="robots" content="noindex, nofollow" />
  <title>Principal Onboarding &amp; RFQ Engine — Sea Sunshine Shipping, Inc.</title>
  <link rel="preconnect" href="https://fonts.googleapis.com" />
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin />
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=JetBrains+Mono:wght@500;600;700&family=Plus+Jakarta+Sans:wght@600;700;800&display=swap" rel="stylesheet" />
  <style>
    :root {
      --canvas: #FAF9F6;
      --stone: #F2F0EC;
      --surface: #FFFFFF;
      --hairline: #E5E2DC;
      --ink: #0F1C26;
      --muted: #4A5568;
      --subtle: #64748B;
      --crimson: #A80000;
      --crimson-hover: #850000;
      --crimson-tint: #FDF2F2;
      --crimson-border: #F0D4D4;
      --emerald: #0F766E;
      --emerald-bg: #ECFDF5;
      --emerald-border: #A7F3D0;
      --amber: #B45309;
      --amber-bg: #FFFBEB;
      --amber-border: #FDE68A;
    }
    * { box-sizing: border-box; }
    body {
      margin: 0;
      background: var(--canvas);
      color: var(--ink);
      font-family: 'Inter', system-ui, -apple-system, sans-serif;
      font-size: 14px;
      line-height: 1.5;
      -webkit-font-smoothing: antialiased;
    }
    h1, h2, h3, h4 { font-family: 'Plus Jakarta Sans', sans-serif; margin: 0; letter-spacing: -0.02em; }
    .mono { font-family: 'JetBrains Mono', monospace; }
    .topbar {
      position: sticky; top: 0; z-index: 30;
      background: rgba(250, 249, 246, 0.96);
      backdrop-filter: blur(8px);
      border-bottom: 1px solid var(--hairline);
    }
    .topbar-inner {
      max-width: 1120px; margin: 0 auto; padding: 12px 20px;
      display: flex; align-items: center; justify-content: space-between; gap: 16px; flex-wrap: wrap;
    }
    .brand { display: flex; align-items: center; gap: 12px; text-decoration: none; color: inherit; }
    .brand-title { font-family: 'Plus Jakarta Sans', sans-serif; font-weight: 800; font-size: 14px; color: var(--crimson); }
    .brand-sub { font-family: 'JetBrains Mono', monospace; font-size: 10px; color: var(--subtle); text-transform: uppercase; letter-spacing: 0.05em; }
    .cred-strip { display: flex; gap: 8px; flex-wrap: wrap; align-items: center; }
    .pill {
      display: inline-flex; align-items: center; gap: 5px;
      padding: 4px 10px; border-radius: 999px;
      font-family: 'JetBrains Mono', monospace; font-size: 10px; font-weight: 700; text-transform: uppercase;
      border: 1px solid var(--hairline); background: var(--stone); color: var(--ink);
    }
    .pill-red { background: var(--crimson-tint); border-color: var(--crimson-border); color: var(--crimson); }
    .pill-green { background: var(--emerald-bg); border-color: var(--emerald-border); color: var(--emerald); }
    .pill-amber { background: var(--amber-bg); border-color: var(--amber-border); color: var(--amber); }
    .container { max-width: 1120px; margin: 0 auto; padding: 28px 20px 64px; }
    .card {
      background: var(--surface); border: 1px solid var(--hairline);
      border-radius: 16px; overflow: hidden;
    }
    .card-top-red { border-top: 3px solid var(--crimson); }
    .card-head {
      padding: 16px 22px; border-bottom: 1px solid var(--hairline);
      display: flex; align-items: center; justify-content: space-between; gap: 12px; flex-wrap: wrap;
    }
    .card-body { padding: 22px; }
    .grid-2 { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 14px; }
    .grid-3 { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 14px; }
    .grid-4 { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 12px; }
    @media (max-width: 820px) {
      .grid-2, .grid-3, .grid-4 { grid-template-columns: 1fr; }
    }
    .label {
      display: block; font-size: 11px; font-weight: 700; text-transform: uppercase;
      letter-spacing: 0.04em; color: var(--muted); margin-bottom: 6px;
    }
    .input, .select, .textarea {
      width: 100%; min-height: 42px; padding: 9px 12px;
      border-radius: 10px; border: 1px solid var(--hairline); background-color: var(--canvas);
      color: var(--ink); font-family: inherit; font-size: 13px;
    }
    .textarea { min-height: 76px; resize: vertical; }
    .input:focus, .select:focus, .textarea:focus { outline: 2px solid var(--crimson-border); border-color: var(--crimson); background-color: #fff; }
    .select,
    select:not([multiple]):not([size]) {
      appearance: none; -webkit-appearance: none; -moz-appearance: none;
      padding-right: 2.5rem;
      background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='16' height='16' viewBox='0 0 24 24' fill='none' stroke='%234A5568' stroke-width='2.2' stroke-linecap='round' stroke-linejoin='round'%3E%3Cpath d='m6 9 6 6 6-6'/%3E%3C/svg%3E");
      background-repeat: no-repeat;
      background-position: right 0.85rem center;
      background-size: 1rem 1rem;
      cursor: pointer;
    }
    .btn {
      min-height: 42px; padding: 0 18px; border-radius: 10px;
      border: 1px solid var(--hairline); background: var(--surface); color: var(--ink);
      font-family: inherit; font-size: 13px; font-weight: 600;
      display: inline-flex; align-items: center; justify-content: center; gap: 8px;
      cursor: pointer; text-decoration: none; transition: all 0.15s ease;
    }
    .btn:hover { background: var(--stone); }
    .btn-sm { min-height: 34px; padding: 0 12px; font-size: 12px; border-radius: 8px; }
    .btn-primary { background: var(--crimson); border-color: var(--crimson); color: #FFFFFF; }
    .btn-primary:hover { background: var(--crimson-hover); border-color: var(--crimson-hover); }
    .btn-emerald { background: var(--emerald); border-color: var(--emerald); color: #FFFFFF; }
    .btn-emerald:hover { opacity: 0.92; }
    .chip {
      min-height: 36px; padding: 0 12px; border-radius: 9px;
      border: 1px solid var(--hairline); background: var(--canvas); color: var(--ink);
      font-size: 12px; font-weight: 600; cursor: pointer; display: inline-flex; align-items: center; gap: 6px;
    }
    .chip.is-active { background: var(--crimson); border-color: var(--crimson); color: #fff; }
    .alert {
      padding: 12px 16px; border-radius: 10px; font-size: 12.5px; margin-bottom: 16px; border: 1px solid;
    }
    .alert-err { background: var(--crimson-tint); border-color: var(--crimson-border); color: var(--crimson); }
    .alert-ok { background: var(--emerald-bg); border-color: var(--emerald-border); color: var(--emerald); }
    .alert-info { background: var(--stone); border-color: var(--hairline); color: var(--ink); }
    .wizard-steps { display: grid; grid-template-columns: repeat(3, 1fr); gap: 10px; margin-bottom: 20px; }
    .wstep {
      padding: 12px 14px; border-radius: 12px; border: 1px solid var(--hairline); background: var(--surface);
      font-size: 12px; color: var(--muted);
    }
    .wstep.is-active { border-color: var(--crimson); background: var(--crimson-tint); color: var(--ink); }
    .wstep.is-done { border-color: var(--emerald-border); background: var(--emerald-bg); color: var(--emerald); }
    .stepper-4 { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 10px; }
    @media (max-width: 820px) { .wizard-steps, .stepper-4 { grid-template-columns: 1fr; } }
    .step-box {
      padding: 14px; border-radius: 12px; border: 1px solid var(--hairline); background: var(--canvas);
    }
    .step-box.is-done { border-color: var(--emerald-border); background: var(--emerald-bg); }
    .step-box.is-current { border-color: var(--crimson); border-top: 3px solid var(--crimson); background: var(--surface); }
    .doc-row {
      padding: 14px 16px; border: 1px solid var(--hairline); border-radius: 12px; background: var(--canvas);
      display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 12px;
    }
    .progress-track { height: 8px; border-radius: 999px; background: var(--stone); overflow: hidden; border: 1px solid var(--hairline); }
    .progress-fill { height: 100%; background: var(--emerald); transition: width 0.25s ease; }
    .hp-trap { position: absolute; left: -9999px; width: 1px; height: 1px; opacity: 0; }
    .toast {
      position: fixed; right: 20px; bottom: 20px; z-index: 60;
      padding: 12px 18px; border-radius: 10px; background: var(--ink); color: #fff;
      font-size: 12.5px; font-weight: 600; display: none; box-shadow: 0 12px 30px rgba(15,28,38,0.22);
    }
    .footer-note {
      margin-top: 36px; padding-top: 18px; border-top: 1px solid var(--hairline);
      font-size: 11px; color: var(--subtle); display: flex; flex-wrap: wrap; justify-content: space-between; gap: 10px;
    }
  </style>
</head>
<body>
  <header class="topbar">
    <div class="topbar-inner">
      <a href="/principals/" class="brand">
        <svg width="52" height="26" viewBox="0 0 116 56" fill="none" xmlns="http://www.w3.org/2000/svg" aria-hidden="true">
          <circle cx="62" cy="14" r="10.5" fill="#A80000" />
          <path d="M6 37 L18 37 L18 22 L23 22 L25 19 L31 19 L31 40 L98 40 L101 37 L112 37 L101 49 L16 49 Z" stroke="#0F1C26" stroke-width="2.4" stroke-linejoin="round" stroke-linecap="round" />
          <rect x="37" y="30" width="11.5" height="10" stroke="#0F1C26" stroke-width="2.2" stroke-linejoin="round" />
          <rect x="52" y="30" width="11.5" height="10" stroke="#0F1C26" stroke-width="2.2" stroke-linejoin="round" />
          <rect x="67" y="30" width="11.5" height="10" stroke="#0F1C26" stroke-width="2.2" stroke-linejoin="round" />
          <rect x="82" y="30" width="11.5" height="10" stroke="#0F1C26" stroke-width="2.2" stroke-linejoin="round" />
        </svg>
        <div>
          <div class="brand-title">Sea Sunshine Shipping Inc.</div>
          <div class="brand-sub">Principal Onboarding &amp; RFQ Engine</div>
        </div>
      </a>
      <div class="cred-strip">
        <span class="pill">DMW: POEA-043-SB-060221-R-MLC</span>
        <span class="pill pill-green">TQCSI ISO 9001:2015 PH187-QC</span>
        <a href="/principals/" class="btn btn-sm">&larr; Principals Hub</a>
      </div>
    </div>
  </header>

  <main class="container">
    <?php if ($mode === 'invalid'): ?>
      <div class="card card-top-red" style="max-width:560px;margin:48px auto;">
        <div class="card-body">
          <div class="mono" style="font-size:11px;font-weight:700;color:var(--crimson);text-transform:uppercase;margin-bottom:8px;">Workspace Link Unavailable</div>
          <h1 style="font-size:22px;margin-bottom:10px;">This Private Onboarding Link Is Expired or Invalid</h1>
          <p style="color:var(--muted);font-size:13px;margin:0 0 18px;">
            For RA 10173 &amp; GDPR security, Principal Onboarding Workspace links expire automatically after 30 days or when rotated by Manila Operations. Start a new registration or email <a href="mailto:<?= htmlspecialchars($manningEmail, ENT_QUOTES, 'UTF-8') ?>" style="color:var(--crimson);font-weight:600;"><?= htmlspecialchars($manningEmail, ENT_QUOTES, 'UTF-8') ?></a> for a fresh link.
          </p>
          <div style="display:flex;gap:10px;flex-wrap:wrap;">
            <a href="./" class="btn btn-primary">Start New Registration</a>
            <a href="/principals/" class="btn">Back to For Principals</a>
          </div>
        </div>
      </div>

    <?php elseif ($mode === 'register'): ?>
      <div style="display:flex;flex-wrap:wrap;justify-content:space-between;align-items:flex-end;gap:16px;margin-bottom:20px;">
        <div style="max-width:680px;">
          <div class="pill pill-red" style="margin-bottom:10px;">2026 DMW 150-Day Provisional Track</div>
          <h1 style="font-size:30px;line-height:1.15;">Principal Self-Registration, RFQ &amp; Due Diligence Onboarding</h1>
          <p style="color:var(--muted);margin:8px 0 0;font-size:14px;">
            Register your ship management company, submit an immediate crew RFQ, and receive a private encrypted workspace to complete your DMW provisional accreditation dossier in parallel.
          </p>
        </div>
        <div class="card" style="padding:12px 14px;min-width:270px;background:var(--stone);">
          <div class="mono" style="font-size:10px;font-weight:700;text-transform:uppercase;color:var(--muted);margin-bottom:6px;">Already Have an Onboarding Link?</div>
          <form onsubmit="resumeWorkspace(event)" style="display:flex;gap:6px;">
            <input id="resume-token-input" class="input" style="min-height:36px;background:#fff;font-size:12px;" placeholder="Paste 64-char token or link" />
            <button type="submit" class="btn btn-sm btn-primary" style="min-height:36px;">Resume</button>
          </form>
        </div>
      </div>

      <div class="wizard-steps">
        <div id="wstep-ind-1" class="wstep is-active">
          <div class="mono" style="font-size:10px;font-weight:700;">STEP 01</div>
          <div style="font-weight:700;color:var(--ink);">Company &amp; Fleet Profile</div>
        </div>
        <div id="wstep-ind-2" class="wstep">
          <div class="mono" style="font-size:10px;font-weight:700;">STEP 02</div>
          <div style="font-weight:700;color:var(--ink);">Initial Crew RFQ (Optional)</div>
        </div>
        <div id="wstep-ind-3" class="wstep">
          <div class="mono" style="font-size:10px;font-weight:700;">STEP 03</div>
          <div style="font-weight:700;color:var(--ink);">Provisional Track &amp; Attestations</div>
        </div>
      </div>

      <div id="reg-alert" class="alert alert-err" style="display:none;" role="alert"></div>

      <form id="principal-reg-form" class="card card-top-red" onsubmit="submitPrincipalRegistration(event)">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>" />
        <input type="text" name="website_trap" class="hp-trap" tabindex="-1" autocomplete="off" aria-hidden="true" />

        <!-- STEP 1 -->
        <div id="reg-step-1" class="card-body">
          <h2 style="font-size:18px;margin-bottom:4px;">01. Corporate Identity &amp; Fleet Scope</h2>
          <p style="font-size:12.5px;color:var(--muted);margin:0 0 18px;">Used strictly for TQCSI ISO 9001:2015 due diligence and 2026 DMW accreditation filing. Contact details are encrypted at rest with AES-256-GCM.</p>

          <div class="grid-2">
            <div>
              <label class="label" for="r-company">Legal Company Name *</label>
              <input id="r-company" class="input" required maxlength="190" placeholder="e.g., Aegean Bulk Shipping S.A." />
            </div>
            <div>
              <label class="label" for="r-imo">IMO Company Number (7 digits)</label>
              <input id="r-imo" class="input mono" maxlength="32" placeholder="e.g., 1234567" />
            </div>
            <div>
              <label class="label" for="r-country">Country / Maritime Hub *</label>
              <input id="r-country" class="input" required maxlength="100" placeholder="e.g., Piraeus, Greece / Singapore" />
            </div>
            <div>
              <label class="label" for="r-website">Corporate Website</label>
              <input id="r-website" class="input" maxlength="255" placeholder="https://company.com" />
            </div>
            <div style="grid-column: 1 / -1;">
              <label class="label" for="r-address">Registered Business Address</label>
              <input id="r-address" class="input" maxlength="500" placeholder="Street, District, City, Postal Code" />
            </div>
            <div>
              <label class="label" for="r-name">Authorized Representative Name *</label>
              <input id="r-name" class="input" required maxlength="160" placeholder="Full Name" />
            </div>
            <div>
              <label class="label" for="r-title">Role / Title</label>
              <input id="r-title" class="input" maxlength="120" placeholder="e.g., Fleet Crew Manager / Director" />
            </div>
            <div>
              <label class="label" for="r-email">Corporate Email *</label>
              <input id="r-email" type="email" class="input" required maxlength="190" placeholder="crewing@shipmanagement.com" />
            </div>
            <div>
              <label class="label" for="r-phone">WhatsApp / Direct Phone</label>
              <input id="r-phone" type="tel" class="input" maxlength="64" placeholder="+30 210 123 4567" />
            </div>
            <div>
              <label class="label" for="r-wechat">WeChat ID (Optional — China / SG)</label>
              <input id="r-wechat" class="input" maxlength="80" placeholder="WeChat ID" />
            </div>
            <div>
              <label class="label" for="r-channel">Preferred Desk Channel</label>
              <select id="r-channel" class="select">
                <option value="Direct Email">Direct Email</option>
                <option value="WhatsApp Business">WhatsApp Business (EU/UK/GR)</option>
                <option value="WeChat">WeChat (China/SG)</option>
              </select>
            </div>
            <div>
              <label class="label" for="r-fleet">Fleet Size</label>
              <select id="r-fleet" class="select">
                <option value="1–5 Vessels">1–5 Vessels</option>
                <option value="6–15 Vessels">6–15 Vessels</option>
                <option value="16–30 Vessels">16–30 Vessels</option>
                <option value="31+ Vessels">31+ Vessels</option>
              </select>
            </div>
            <div>
              <label class="label" for="r-flags">Flag State(s)</label>
              <input id="r-flags" class="input" maxlength="255" placeholder="e.g., Panama, Marshall Islands, Liberia" />
            </div>
            <div style="grid-column: 1 / -1;">
              <label class="label" for="r-pi">P&amp;I Club / MLC Financial Security Provider</label>
              <input id="r-pi" class="input" maxlength="190" placeholder="e.g., Gard, NorthStandard, UK P&amp;I, Steamship Mutual" />
            </div>
            <div style="grid-column: 1 / -1;">
              <label class="label">Approved Vessel Classes in Your Fleet * (Select all that apply)</label>
              <div id="reg-vessel-chips" style="display:flex;flex-wrap:wrap;gap:8px;">
                <?php foreach (MC_VESSEL_CLASSES as $idx => $vc): ?>
                  <button type="button" class="chip <?= $idx === 0 ? 'is-active' : '' ?>" data-vessel-chip="<?= htmlspecialchars($vc, ENT_QUOTES, 'UTF-8') ?>" onclick="toggleRegVessel(this)">
                    <?= htmlspecialchars($vc, ENT_QUOTES, 'UTF-8') ?>
                  </button>
                <?php endforeach; ?>
              </div>
              <div style="font-size:11px;color:var(--subtle);margin-top:6px;">Scope lock: Dry Cargo &amp; Car Carriers (Wave 1), Offshore Rigs (Wave 2), and Cruise &amp; Private Yachts (Wave 3) only.</div>
            </div>
          </div>

          <div style="margin-top:22px;padding-top:16px;border-top:1px solid var(--hairline);display:flex;justify-content:flex-end;">
            <button type="button" class="btn btn-primary" onclick="goRegStep(2)">Continue to Crew RFQ &rarr;</button>
          </div>
        </div>

        <!-- STEP 2 -->
        <div id="reg-step-2" class="card-body" style="display:none;">
          <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;margin-bottom:14px;">
            <div>
              <h2 style="font-size:18px;margin-bottom:4px;">02. Register an Initial Crew RFQ (Optional)</h2>
              <p style="font-size:12.5px;color:var(--muted);margin:0;">Attach a crew request directly to your onboarding dossier so Manila Operations starts matching pre-vetted standby officers immediately.</p>
            </div>
            <label style="display:inline-flex;align-items:center;gap:8px;font-size:12.5px;font-weight:700;cursor:pointer;">
              <input id="r-include-rfq" type="checkbox" checked onchange="toggleRfqFields()" />
              <span>Include Initial Crew RFQ</span>
            </label>
          </div>

          <div id="rfq-fields-wrap" class="grid-2">
            <div>
              <label class="label" for="r-rfq-vessel">Primary Vessel Type for RFQ *</label>
              <select id="r-rfq-vessel" class="select" onchange="renderRegRankChips()">
                <?php foreach (MC_VESSEL_CLASSES as $vc): ?>
                  <option value="<?= htmlspecialchars($vc, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($vc, ENT_QUOTES, 'UTF-8') ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <div>
              <label class="label" for="r-rfq-window">Target Embarkation Window</label>
              <select id="r-rfq-window" class="select">
                <option value="Urgent (< 14 Days)">Urgent (&lt; 14 Days)</option>
                <option value="Within 30 Days" selected>Within 30 Days</option>
                <option value="30–60 Days">30–60 Days</option>
                <option value="60+ Days Planning">60+ Days Planning</option>
              </select>
            </div>
            <div style="grid-column: 1 / -1;">
              <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:6px;gap:8px;flex-wrap:wrap;">
                <label class="label" style="margin:0;">Requested Ranks &amp; Headcount *</label>
                <span id="r-rfq-preview" class="mono" style="font-size:11px;font-weight:700;color:var(--crimson);">1x Master</span>
              </div>
              <div id="reg-rank-chips" style="display:flex;flex-wrap:wrap;gap:6px;"></div>
              <input id="r-rfq-custom" class="input" style="margin-top:10px;" maxlength="160" placeholder="Optional extra ranks (e.g., 2x Welder, 1x Bosun)" oninput="syncRegRanks()" />
            </div>
            <div style="grid-column: 1 / -1;">
              <label class="label" for="r-rfq-notes">Rotation, Trading Area &amp; Visa Notes</label>
              <textarea id="r-rfq-notes" class="textarea" maxlength="1200" placeholder="e.g., Worldwide trading, US C1/D preferred, 6±1 months contract"></textarea>
            </div>
          </div>

          <div style="margin-top:22px;padding-top:16px;border-top:1px solid var(--hairline);display:flex;justify-content:space-between;gap:10px;">
            <button type="button" class="btn" onclick="goRegStep(1)">&larr; Back</button>
            <button type="button" class="btn btn-primary" onclick="goRegStep(3)">Continue to Provisional Track &rarr;</button>
          </div>
        </div>

        <!-- STEP 3 -->
        <div id="reg-step-3" class="card-body" style="display:none;">
          <h2 style="font-size:18px;margin-bottom:4px;">03. Select Onboarding Track &amp; Compliance Attestations</h2>
          <p style="font-size:12.5px;color:var(--muted);margin:0 0 16px;">After submission, you enter your encrypted Onboarding Workspace to upload SPA, Manning Agreement, Registry, Safe Manning, Wage Scale, and MLC 2006 certificates.</p>

          <div class="grid-2" style="margin-bottom:18px;">
            <label style="padding:14px;border-radius:12px;border:2px solid var(--crimson);background:var(--crimson-tint);cursor:pointer;display:flex;gap:10px;align-items:flex-start;">
              <input type="radio" name="onboarding_track" value="provisional_150_day" checked style="margin-top:3px;" />
              <div>
                <div class="mono" style="font-size:10px;font-weight:700;color:var(--crimson);">RECOMMENDED &bull; 2026 DMW RULES</div>
                <div style="font-weight:800;font-size:14px;">150-Day Provisional Accreditation Track</div>
                <div style="font-size:12px;color:var(--muted);margin-top:3px;">New principal to SSSI. Deploy trial crew while full DMW principal accreditation completes within the 150-day discretionary window.</div>
              </div>
            </label>
            <label style="padding:14px;border-radius:12px;border:1px solid var(--hairline);background:var(--canvas);cursor:pointer;display:flex;gap:10px;align-items:flex-start;">
              <input type="radio" name="onboarding_track" value="existing_dmw_accredited" style="margin-top:3px;" />
              <div>
                <div class="mono" style="font-size:10px;font-weight:700;color:var(--muted);">RENEWAL / TRANSFER</div>
                <div style="font-weight:800;font-size:14px;">Existing DMW Accredited Principal</div>
                <div style="font-size:12px;color:var(--muted);margin-top:3px;">Already holding active DMW accreditation and completing SSSI ISO 9001 due diligence &amp; vessel additions.</div>
              </div>
            </label>
          </div>

          <div style="display:flex;flex-direction:column;gap:10px;padding:16px;border-radius:12px;border:1px solid var(--hairline);background:var(--canvas);">
            <label style="display:flex;gap:10px;align-items:flex-start;font-size:12.5px;cursor:pointer;">
              <input id="att-mlc" type="checkbox" style="margin-top:3px;" />
              <span><strong>MLC 2006 Financial Security:</strong> Our fleet maintains valid P&amp;I / insurer MLC 2006 Reg. 2.5.2 &amp; 4.2.1 financial security certificates covering repatriation and shipowner liability.</span>
            </label>
            <label style="display:flex;gap:10px;align-items:flex-start;font-size:12.5px;cursor:pointer;">
              <input id="att-ra12021" type="checkbox" style="margin-top:3px;" />
              <span><strong>RA 12021 Sec. 31 Zero Placement Fee:</strong> We acknowledge that <em>no placement fee shall be charged to any Filipino seafarer</em> and manning fees are strictly principal-paid.</span>
            </label>
            <label style="display:flex;gap:10px;align-items:flex-start;font-size:12.5px;cursor:pointer;">
              <input id="att-nonhaz" type="checkbox" style="margin-top:3px;" />
              <span><strong>Approved Non-Hazardous Fleet Scope:</strong> All requested vessels belong strictly to Dry Cargo / Car Carriers, Offshore Drilling / Rigs, or Cruise Ships / Private Yachts.</span>
            </label>
            <label style="display:flex;gap:10px;align-items:flex-start;font-size:12.5px;cursor:pointer;padding-top:8px;border-top:1px solid var(--hairline);">
              <input id="att-dpa" type="checkbox" style="margin-top:3px;" />
              <span><strong>RA 10173 &amp; GDPR Explicit Consent:</strong> I consent to Sea Sunshine Shipping, Inc. encrypting and processing these corporate onboarding details and RFQ records for due diligence and DMW filing. See <a href="/legal/#privacy-policy" target="_blank" style="color:var(--crimson);font-weight:600;">Privacy Policy</a> &bull; DPO: <span class="mono">dpo@seasunshineshipping.com.ph</span>.</span>
            </label>
          </div>

          <div style="margin-top:22px;padding-top:16px;border-top:1px solid var(--hairline);display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap;">
            <button type="button" class="btn" onclick="goRegStep(2)">&larr; Back</button>
            <button id="reg-submit-btn" type="submit" class="btn btn-primary">Submit Registration &amp; Open Onboarding Workspace &rarr;</button>
          </div>
        </div>
      </form>

    <?php elseif ($mode === 'workspace' && $app !== null && $ddSummary !== null): ?>
      <?php
        $stageLabel = MC_PRINCIPAL_TRACK_STAGES[(string) $app['track_stage']] ?? strtoupper((string) $app['track_stage']);
        $riskBadge = match ($ddSummary['dd_risk_tier']) {
            'low' => 'pill-green',
            'medium' => 'pill-amber',
            'high', 'blocked' => 'pill-red',
            default => '',
        };
      ?>

      <?php if ($isWelcome): ?>
        <div class="alert alert-ok" style="display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:12px;">
          <div>
            <strong>Registration received — Welcome to your Private Onboarding Workspace!</strong>
            Save this private bookmark link to resume uploading documents and tracking DMW provisional filing anytime:
            <div class="mono" style="margin-top:6px;padding:6px 10px;background:#fff;border:1px solid var(--emerald-border);border-radius:8px;word-break:break-all;color:var(--ink);font-size:11px;"><?= htmlspecialchars($portalLink, ENT_QUOTES, 'UTF-8') ?></div>
          </div>
          <button type="button" class="btn btn-sm btn-emerald" onclick="copyText(<?= htmlspecialchars(json_encode($portalLink), ENT_QUOTES, 'UTF-8') ?>, 'Workspace link copied')">Copy Private Link</button>
        </div>
      <?php endif; ?>

      <div style="display:flex;flex-wrap:wrap;justify-content:space-between;align-items:flex-start;gap:16px;margin-bottom:20px;">
        <div>
          <div style="display:flex;flex-wrap:wrap;gap:8px;margin-bottom:8px;">
            <span class="pill pill-red"><?= htmlspecialchars((string) $app['app_code'], ENT_QUOTES, 'UTF-8') ?></span>
            <span class="pill"><?= htmlspecialchars($stageLabel, ENT_QUOTES, 'UTF-8') ?></span>
            <span class="pill <?= $riskBadge ?>">DD SCORE: <?= (int) $ddSummary['dd_score'] ?>/100</span>
          </div>
          <h1 style="font-size:28px;"><?= htmlspecialchars((string) $app['company_name'], ENT_QUOTES, 'UTF-8') ?></h1>
          <p style="color:var(--muted);margin:4px 0 0;font-size:13px;">
            <?= htmlspecialchars((string) $app['country_region'], ENT_QUOTES, 'UTF-8') ?>
            <?php if (!empty($app['imo_company_no'])): ?> &bull; <span class="mono">IMO <?= htmlspecialchars((string) $app['imo_company_no'], ENT_QUOTES, 'UTF-8') ?></span><?php endif; ?>
            &bull; Authorized Rep: <?= htmlspecialchars((string) $app['principal_name'], ENT_QUOTES, 'UTF-8') ?>
            &bull; Track: <strong><?= $app['onboarding_track'] === 'provisional_150_day' ? '150-Day Provisional' : 'Existing DMW Accredited' ?></strong>
          </p>
        </div>
        <div style="display:flex;gap:8px;flex-wrap:wrap;">
          <button type="button" class="btn btn-sm" onclick="copyText(<?= htmlspecialchars(json_encode($portalLink), ENT_QUOTES, 'UTF-8') ?>, 'Private workspace link copied')">Copy Resume Link</button>
          <a href="https://wa.me/<?= htmlspecialchars($b2bWaNumber, ENT_QUOTES, 'UTF-8') ?>?text=<?= rawurlencode('Hi SSSI Operations, updating Principal Onboarding ' . (string) $app['app_code'] . ' (' . (string) $app['company_name'] . ').') ?>" target="_blank" rel="noopener noreferrer" class="btn btn-sm btn-emerald">WhatsApp Ops Desk</a>
        </div>
      </div>

      <!-- 4-Step Provisional Track Stepper -->
      <div class="card card-top-red" style="margin-bottom:20px;">
        <div class="card-head">
          <div>
            <h2 style="font-size:16px;">2026 DMW 150-Day Provisional Onboarding Roadmap</h2>
            <div style="font-size:12px;color:var(--muted);">Real-time status synchronized with SSSI Manila Operations &amp; Compliance.</div>
          </div>
          <?php if ($dmwAcc !== null && $daysRemaining !== null): ?>
            <div class="pill <?= $daysRemaining < 15 ? 'pill-red' : ($daysRemaining <= 45 ? 'pill-amber' : 'pill-green') ?>">
              <?= $dmwAcc['stage'] === 'full_accredited' ? 'FULL ACCREDITED' : 'PROVISIONAL: ' . $daysRemaining . ' DAYS LEFT (DUE ' . htmlspecialchars((string) $dmwAcc['deadline_150_day'], ENT_QUOTES, 'UTF-8') . ')' ?>
            </div>
          <?php else: ?>
            <span class="pill">Awaiting Provisional DMW Filing</span>
          <?php endif; ?>
        </div>
        <div class="card-body">
          <?php
            $stepIdx = (int) $ddSummary['step_index'];
            $stepsMeta = [
                1 => ['DAY 1–3', '01 · Fleet & RFQ Intake', 'Corporate profile & crew requirements logged with Manila Ops.'],
                2 => ['DAY 4–10', '02 · Due Diligence & DMW Filing', 'Upload 6 statutory docs; SSSI runs ISO 9001 DD & prepares provisional filing.'],
                3 => ['DAY 11–21', '03 · Interviews & 150-Day Active', 'Shortlist interviews, MARINA checks, visas & PEME while provisional runs.'],
                4 => ['DAY 22+', '04 · Deployment & Full DMW', 'Crew deployment underway & regular principal accreditation completed.'],
            ];
          ?>
          <div class="stepper-4">
            <?php foreach ($stepsMeta as $num => [$days, $sTitle, $sDesc]):
              $cls = $num < $stepIdx ? 'is-done' : ($num === $stepIdx ? 'is-current' : '');
            ?>
              <div class="step-box <?= $cls ?>">
                <div class="mono" style="font-size:10px;font-weight:700;color:<?= $num < $stepIdx ? 'var(--emerald)' : ($num === $stepIdx ? 'var(--crimson)' : 'var(--subtle)') ?>;"><?= $days ?><?= $num < $stepIdx ? ' ✓' : '' ?></div>
                <div style="font-weight:700;font-size:13px;margin-top:4px;"><?= $sTitle ?></div>
                <div style="font-size:11.5px;color:var(--muted);margin-top:4px;"><?= $sDesc ?></div>
              </div>
            <?php endforeach; ?>
          </div>
        </div>
      </div>

      <div class="grid-3" style="align-items:start;">
        <!-- Document Uploader (spans 2 columns on desktop) -->
        <div style="grid-column: span 2; display:flex; flex-direction:column; gap:20px;">
          <div class="card">
            <div class="card-head">
              <div>
                <h2 style="font-size:16px;">Encrypted Onboarding Document Dossier</h2>
                <div style="font-size:12px;color:var(--muted);">PDF, JPG, or PNG (max 5MB). Files are encrypted with AES-256-GCM outside the webroot immediately upon upload.</div>
              </div>
              <span class="pill <?= $ddSummary['required_verified'] === $ddSummary['required_total'] ? 'pill-green' : 'pill-amber' ?>" id="ws-doc-counter">
                <?= (int) $ddSummary['required_uploaded'] ?>/<?= (int) $ddSummary['required_total'] ?> Uploaded &bull; <?= (int) $ddSummary['required_verified'] ?> Verified
              </span>
            </div>
            <div class="card-body" style="display:flex;flex-direction:column;gap:12px;">
              <div>
                <div style="display:flex;justify-content:space-between;font-size:11px;font-weight:700;color:var(--muted);margin-bottom:6px;">
                  <span>Due Diligence Dossier Completeness</span>
                  <span class="mono" id="ws-dd-score-label"><?= (int) $ddSummary['dd_score'] ?> / 100</span>
                </div>
                <div class="progress-track">
                  <div class="progress-fill" id="ws-progress-fill" style="width:<?= (int) $ddSummary['dd_score'] ?>%;"></div>
                </div>
              </div>

              <?php foreach (MC_PRINCIPAL_DOC_TYPES as $dtKey => $dtMeta):
                $existingDoc = $docsByType[$dtKey] ?? null;
                $st = is_array($existingDoc) ? (string) ($existingDoc['review_status'] ?? 'uploaded') : 'missing';
                $badgeCls = match ($st) {
                    'verified' => 'pill-green',
                    'revision_requested' => 'pill-red',
                    'uploaded' => 'pill-amber',
                    default => '',
                };
                $badgeText = match ($st) {
                    'verified' => 'VERIFIED',
                    'revision_requested' => 'REVISION REQUESTED',
                    'uploaded' => 'UPLOADED · UNDER REVIEW',
                    default => !empty($dtMeta['required']) ? 'REQUIRED' : 'OPTIONAL',
                };
              ?>
                <div class="doc-row" id="doc-row-<?= htmlspecialchars($dtKey, ENT_QUOTES, 'UTF-8') ?>">
                  <div style="flex:1;min-width:220px;">
                    <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;margin-bottom:3px;">
                      <span class="mono" style="font-size:10px;font-weight:700;color:var(--crimson);"><?= htmlspecialchars($dtMeta['pillar'], ENT_QUOTES, 'UTF-8') ?></span>
                      <span class="pill <?= $badgeCls ?>" id="doc-badge-<?= htmlspecialchars($dtKey, ENT_QUOTES, 'UTF-8') ?>"><?= $badgeText ?></span>
                    </div>
                    <div style="font-weight:700;font-size:13px;"><?= htmlspecialchars($dtMeta['label'], ENT_QUOTES, 'UTF-8') ?></div>
                    <div style="font-size:11.5px;color:var(--muted);"><?= htmlspecialchars($dtMeta['description'], ENT_QUOTES, 'UTF-8') ?></div>
                    <?php if (is_array($existingDoc)): ?>
                      <div class="mono" style="font-size:10.5px;color:var(--subtle);margin-top:4px;" id="doc-meta-<?= htmlspecialchars($dtKey, ENT_QUOTES, 'UTF-8') ?>">
                        File: <?= htmlspecialchars((string) $existingDoc['original_label'], ENT_QUOTES, 'UTF-8') ?> (<?= number_format(((int) $existingDoc['file_bytes']) / 1024, 1) ?> KB)
                      </div>
                      <?php if (!empty($existingDoc['review_note'])): ?>
                        <div style="margin-top:5px;padding:6px 10px;border-radius:8px;background:var(--crimson-tint);border:1px solid var(--crimson-border);font-size:11.5px;color:var(--crimson);">
                          <strong>SSSI Review Note:</strong> <?= htmlspecialchars((string) $existingDoc['review_note'], ENT_QUOTES, 'UTF-8') ?>
                        </div>
                      <?php endif; ?>
                    <?php else: ?>
                      <div class="mono" style="font-size:10.5px;color:var(--subtle);margin-top:4px;" id="doc-meta-<?= htmlspecialchars($dtKey, ENT_QUOTES, 'UTF-8') ?>">No file uploaded yet.</div>
                    <?php endif; ?>
                  </div>
                  <div>
                    <input type="file" accept=".pdf,.jpg,.jpeg,.png" id="file-<?= htmlspecialchars($dtKey, ENT_QUOTES, 'UTF-8') ?>" style="display:none;" onchange="uploadPrincipalDoc('<?= htmlspecialchars($dtKey, ENT_QUOTES, 'UTF-8') ?>', this)" />
                    <button type="button" class="btn btn-sm <?= $existingDoc === null ? 'btn-primary' : '' ?>" onclick="document.getElementById('file-<?= htmlspecialchars($dtKey, ENT_QUOTES, 'UTF-8') ?>').click()">
                      <?= $existingDoc === null ? 'Upload Encrypted File' : 'Replace File' ?>
                    </button>
                  </div>
                </div>
              <?php endforeach; ?>
            </div>
          </div>

          <!-- Linked RFQs -->
          <div class="card">
            <div class="card-head">
              <div>
                <h2 style="font-size:16px;">Linked Fleet RFQs (<?= count($linkedRfqs) ?>)</h2>
                <div style="font-size:12px;color:var(--muted);">Submit additional crew requests directly under your accredited principal dossier.</div>
              </div>
              <button type="button" class="btn btn-sm btn-primary" onclick="toggleNewRfqDrawer()">+ Register New RFQ</button>
            </div>
            <div class="card-body">
              <form id="ws-rfq-form" onsubmit="submitWorkspaceRfq(event)" style="display:none;margin-bottom:16px;padding:16px;border:1px solid var(--hairline);border-radius:12px;background:var(--canvas);">
                <div class="grid-2">
                  <div>
                    <label class="label">Vessel Class *</label>
                    <select id="ws-rfq-vessel" class="select">
                      <?php foreach (MC_VESSEL_CLASSES as $vc): ?>
                        <option value="<?= htmlspecialchars($vc, ENT_QUOTES, 'UTF-8') ?>" <?= ($vesselList[0] ?? '') === $vc ? 'selected' : '' ?>><?= htmlspecialchars($vc, ENT_QUOTES, 'UTF-8') ?></option>
                      <?php endforeach; ?>
                    </select>
                  </div>
                  <div>
                    <label class="label">Embarkation Window</label>
                    <select id="ws-rfq-window" class="select">
                      <option value="Urgent (< 14 Days)">Urgent (&lt; 14 Days)</option>
                      <option value="Within 30 Days" selected>Within 30 Days</option>
                      <option value="30–60 Days">30–60 Days</option>
                      <option value="60+ Days Planning">60+ Days Planning</option>
                    </select>
                  </div>
                  <div style="grid-column: 1 / -1;">
                    <label class="label">Requested Ranks &amp; Quantities *</label>
                    <input id="ws-rfq-ranks" class="input" required maxlength="500" placeholder="e.g., 1x Master, 1x Chief Engineer, 2x AB" />
                  </div>
                  <div style="grid-column: 1 / -1;">
                    <label class="label">Notes</label>
                    <input id="ws-rfq-notes" class="input" maxlength="1200" placeholder="Trading area, visa requirements, contract length" />
                  </div>
                </div>
                <div style="margin-top:12px;display:flex;justify-content:flex-end;gap:8px;">
                  <button type="button" class="btn btn-sm" onclick="toggleNewRfqDrawer()">Cancel</button>
                  <button type="submit" class="btn btn-sm btn-primary">Submit Fleet RFQ</button>
                </div>
              </form>

              <div id="ws-rfq-list" style="display:flex;flex-direction:column;gap:10px;">
                <?php if ($linkedRfqs === []): ?>
                  <div style="padding:18px;border:1px dashed var(--hairline);border-radius:10px;text-align:center;color:var(--muted);font-size:12.5px;">
                    No RFQs submitted yet. Click <strong>+ Register New RFQ</strong> above to request pre-vetted officers.
                  </div>
                <?php else: foreach ($linkedRfqs as $rq): ?>
                  <div style="padding:12px 14px;border:1px solid var(--hairline);border-radius:10px;background:var(--canvas);display:flex;flex-wrap:wrap;justify-content:space-between;align-items:center;gap:8px;">
                    <div>
                      <div class="mono" style="font-size:10.5px;font-weight:700;color:var(--crimson);"><?= htmlspecialchars((string) $rq['rfq_code'], ENT_QUOTES, 'UTF-8') ?> &bull; <?= htmlspecialchars((string) $rq['vessel_class'], ENT_QUOTES, 'UTF-8') ?></div>
                      <div style="font-weight:700;font-size:13px;"><?= htmlspecialchars((string) $rq['requested_ranks'], ENT_QUOTES, 'UTF-8') ?></div>
                    </div>
                    <div style="display:flex;gap:6px;align-items:center;">
                      <?php if ((int) ($rq['active_shortlists'] ?? 0) > 0): ?>
                        <span class="pill pill-green"><?= (int) $rq['active_shortlists'] ?> Shortlist Ready</span>
                      <?php endif; ?>
                      <span class="pill"><?= htmlspecialchars(strtoupper((string) $rq['status']), ENT_QUOTES, 'UTF-8') ?></span>
                    </div>
                  </div>
                <?php endforeach; endif; ?>
              </div>
            </div>
          </div>
        </div>

        <!-- Right Sidebar: Due Diligence Gate Matrix + Direct Desk -->
        <div style="display:flex;flex-direction:column;gap:16px;">
          <div class="card">
            <div class="card-head">
              <h3 style="font-size:14px;">Due Diligence Verification Matrix</h3>
            </div>
            <div class="card-body" style="display:flex;flex-direction:column;gap:10px;">
              <?php foreach (MC_PRINCIPAL_DD_GATES as $gKey => $gMeta):
                $gVal = $gKey === 'dd_docs_status' ? (string) $ddSummary['effective_docs_status'] : (string) ($app[$gKey] ?? 'pending');
                $gCls = match ($gVal) {
                    'pass' => 'pill-green',
                    'flag' => 'pill-amber',
                    'fail' => 'pill-red',
                    default => '',
                };
              ?>
                <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;padding-bottom:8px;border-bottom:1px solid var(--hairline);font-size:12px;">
                  <div>
                    <div style="font-weight:700;"><?= htmlspecialchars($gMeta['label'], ENT_QUOTES, 'UTF-8') ?></div>
                    <div style="font-size:10.5px;color:var(--subtle);">Weight: <?= (int) $gMeta['weight'] ?> pts</div>
                  </div>
                  <span class="pill <?= $gCls ?>" id="gate-pill-<?= htmlspecialchars($gKey, ENT_QUOTES, 'UTF-8') ?>"><?= strtoupper($gVal) ?></span>
                </div>
              <?php endforeach; ?>
              <div style="font-size:11px;color:var(--muted);">
                Reviewed under TQCSI ISO 9001:2015 (<span class="mono">PH187-QC</span>) &amp; 2026 DMW Rules. Provisional track can launch once all required checks pass.
              </div>
            </div>
          </div>

          <div class="card" style="background:var(--stone);">
            <div class="card-body" style="font-size:12px;">
              <div class="mono" style="font-size:10px;font-weight:700;color:var(--crimson);text-transform:uppercase;margin-bottom:6px;">Manila Operations Desk</div>
              <div style="font-weight:700;margin-bottom:8px;">3rd Floor Delgado Bldg, Port Area, Manila 1018</div>
              <div style="display:flex;flex-direction:column;gap:6px;">
                <div>Email: <a href="mailto:<?= htmlspecialchars($manningEmail, ENT_QUOTES, 'UTF-8') ?>" class="mono" style="color:var(--crimson);font-weight:600;"><?= htmlspecialchars($manningEmail, ENT_QUOTES, 'UTF-8') ?></a></div>
                <div>WhatsApp (Smart): <span class="mono" style="font-weight:700;">+63960-840-7698</span></div>
                <div>WeChat Ops ID: <span class="mono" style="font-weight:700;"><?= htmlspecialchars($wechatId, ENT_QUOTES, 'UTF-8') ?></span></div>
                <div style="color:var(--subtle);font-size:10.5px;margin-top:4px;">Workspace expires: <span class="mono"><?= htmlspecialchars((string) $app['token_expires_at'], ENT_QUOTES, 'UTF-8') ?> UTC</span></div>
              </div>
            </div>
          </div>
        </div>
      </div>
    <?php endif; ?>

    <footer class="footer-note">
      <div><strong>Sea Sunshine Shipping, Inc.</strong> &bull; DMW License: <span class="mono">POEA-043-SB-060221-R-MLC</span> &bull; TQCSI ISO 9001:2015: <span class="mono">PH187-QC</span></div>
      <div>RA 12021 Sec. 31 Zero Placement Fee &bull; RA 10173 &amp; GDPR Encrypted Portal</div>
    </footer>
  </main>

  <div id="pp-toast" class="toast"></div>

  <script>
    const PP_CSRF = <?= json_encode($csrfToken) ?>;
    const PP_TOKEN = <?= json_encode($mode === 'workspace' ? $rawToken : '') ?>;
    const PP_VESSEL_WAVES = <?= json_encode(MC_VESSEL_WAVE_MAP) ?>;
    const PP_RANK_CATALOG = {
      1: ['Full Crew Package', 'Master', 'Chief Officer', '2nd Officer', '3rd Officer', 'Chief Engineer', '2nd Engineer', '3rd Engineer', 'ETO', 'Bosun', 'AB', 'Oiler', 'Fitter', 'Chief Cook'],
      2: ['Full Rig Crew', 'OIM', 'Master', 'Chief Engineer', '2nd Engineer', 'ETO', 'Crane Operator', 'Rigger', 'Fitter', 'Medic', 'Galley'],
      3: ['Full Crew Package', 'Master', 'Chief Officer', 'Chief Engineer', 'ETO', 'Hotel Director', 'Chief Steward', 'Galley', 'Deck Ratings']
    };
    let ppSelectedRanks = new Map([['Master', 1]]);

    function ppToast(msg, isErr = false) {
      const el = document.getElementById('pp-toast');
      el.textContent = msg;
      el.style.background = isErr ? '#A80000' : '#0F1C26';
      el.style.display = 'block';
      clearTimeout(window.__ppTimer);
      window.__ppTimer = setTimeout(() => { el.style.display = 'none'; }, 3500);
    }

    function copyText(text, label) {
      navigator.clipboard?.writeText(text).then(() => ppToast(label || 'Copied')).catch(() => ppToast('Select and copy manually'));
    }

    function resumeWorkspace(e) {
      e.preventDefault();
      const raw = (document.getElementById('resume-token-input')?.value || '').trim();
      const match = raw.match(/[a-f0-9]{64}/i);
      if (!match) { ppToast('Enter a valid 64-character workspace token.', true); return; }
      window.location.href = `./?token=${match[0].toLowerCase()}`;
    }

    function toggleRegVessel(btn) {
      btn.classList.toggle('is-active');
      const active = getRegVessels();
      if (active.length === 0) { btn.classList.add('is-active'); return; }
      const rfqSel = document.getElementById('r-rfq-vessel');
      if (rfqSel && active.length > 0 && !active.includes(rfqSel.value)) {
        rfqSel.value = active[0];
        renderRegRankChips();
      }
    }

    function getRegVessels() {
      return [...document.querySelectorAll('#reg-vessel-chips .chip.is-active')].map((b) => b.getAttribute('data-vessel-chip'));
    }

    function goRegStep(step) {
      const errBox = document.getElementById('reg-alert');
      errBox.style.display = 'none';
      if (step >= 2) {
        const comp = document.getElementById('r-company').value.trim();
        const ctry = document.getElementById('r-country').value.trim();
        const name = document.getElementById('r-name').value.trim();
        const email = document.getElementById('r-email').value.trim();
        if (!comp || !ctry || !name || !email) {
          errBox.textContent = 'Please fill in Company Name, Country, Authorized Representative Name, and Corporate Email.';
          errBox.style.display = 'block';
          return;
        }
      }
      [1, 2, 3].forEach((n) => {
        const sec = document.getElementById(`reg-step-${n}`);
        const ind = document.getElementById(`wstep-ind-${n}`);
        if (sec) sec.style.display = n === step ? 'block' : 'none';
        if (ind) ind.className = 'wstep' + (n === step ? ' is-active' : (n < step ? ' is-done' : ''));
      });
      window.scrollTo({ top: 0, behavior: 'smooth' });
    }

    function toggleRfqFields() {
      const on = document.getElementById('r-include-rfq').checked;
      document.getElementById('rfq-fields-wrap').style.display = on ? 'grid' : 'none';
    }

    function renderRegRankChips() {
      const wrap = document.getElementById('reg-rank-chips');
      if (!wrap) return;
      const vessel = document.getElementById('r-rfq-vessel')?.value || 'Bulk Carrier';
      const wave = PP_VESSEL_WAVES[vessel] || 1;
      const cat = PP_RANK_CATALOG[wave] || PP_RANK_CATALOG[1];
      wrap.innerHTML = cat.map((label) => {
        const qty = ppSelectedRanks.get(label) || 0;
        const isFull = label.startsWith('Full ');
        if (isFull || qty === 0) {
          return `<button type="button" class="chip ${qty > 0 ? 'is-active' : ''}" onclick="toggleRegRank(${JSON.stringify(label)})">${label}</button>`;
        }
        return `<span class="chip is-active" style="gap:6px;padding:0 8px;">
          <button type="button" onclick="toggleRegRank(${JSON.stringify(label)})" style="border:none;background:none;color:#fff;font-weight:700;cursor:pointer;">${label}</button>
          <button type="button" onclick="stepRegRank(${JSON.stringify(label)}, -1)" style="border:none;background:rgba(255,255,255,0.22);color:#fff;border-radius:4px;width:20px;height:20px;cursor:pointer;">&minus;</button>
          <span class="mono">${qty}</span>
          <button type="button" onclick="stepRegRank(${JSON.stringify(label)}, 1)" style="border:none;background:rgba(255,255,255,0.22);color:#fff;border-radius:4px;width:20px;height:20px;cursor:pointer;">+</button>
        </span>`;
      }).join('');
      syncRegRanks();
    }

    function toggleRegRank(label) {
      if (label.startsWith('Full ')) {
        ppSelectedRanks = new Map([[label, 1]]);
      } else if (ppSelectedRanks.has(label)) {
        ppSelectedRanks.delete(label);
      } else {
        ppSelectedRanks.forEach((_v, k) => { if (k.startsWith('Full ')) ppSelectedRanks.delete(k); });
        ppSelectedRanks.set(label, 1);
      }
      renderRegRankChips();
    }

    function stepRegRank(label, delta) {
      const next = (ppSelectedRanks.get(label) || 1) + delta;
      if (next <= 0) ppSelectedRanks.delete(label);
      else ppSelectedRanks.set(label, Math.min(20, next));
      renderRegRankChips();
    }

    function serializeRegRanks() {
      const parts = [];
      ppSelectedRanks.forEach((qty, label) => {
        parts.push(label.startsWith('Full ') ? label : `${qty}x ${label}`);
      });
      const custom = (document.getElementById('r-rfq-custom')?.value || '').trim();
      if (custom) parts.push(custom);
      return parts.join(', ');
    }

    function syncRegRanks() {
      const el = document.getElementById('r-rfq-preview');
      if (el) el.textContent = serializeRegRanks() || 'Select at least one rank';
    }

    async function submitPrincipalRegistration(e) {
      e.preventDefault();
      const errBox = document.getElementById('reg-alert');
      errBox.style.display = 'none';
      const includeRfq = document.getElementById('r-include-rfq').checked;
      const track = document.querySelector('input[name="onboarding_track"]:checked')?.value || 'provisional_150_day';
      const btn = document.getElementById('reg-submit-btn');
      btn.disabled = true;
      btn.textContent = 'Creating Encrypted Workspace...';

      try {
        const res = await fetch('api.php', {
          method: 'POST',
          headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
          body: JSON.stringify({
            csrf_token: PP_CSRF,
            website_trap: document.querySelector('input[name="website_trap"]')?.value || '',
            action: 'register',
            company_name: document.getElementById('r-company').value.trim(),
            imo_company_no: document.getElementById('r-imo').value.trim(),
            country_region: document.getElementById('r-country').value.trim(),
            website_url: document.getElementById('r-website').value.trim(),
            business_address: document.getElementById('r-address').value.trim(),
            principal_name: document.getElementById('r-name').value.trim(),
            principal_title: document.getElementById('r-title').value.trim(),
            contact_email: document.getElementById('r-email').value.trim(),
            contact_phone: document.getElementById('r-phone').value.trim(),
            contact_wechat: document.getElementById('r-wechat').value.trim(),
            preferred_channel: document.getElementById('r-channel').value,
            fleet_size: document.getElementById('r-fleet').value,
            flag_states: document.getElementById('r-flags').value.trim(),
            pi_club_insurer: document.getElementById('r-pi').value.trim(),
            vessel_classes: getRegVessels(),
            onboarding_track: track,
            include_rfq: includeRfq,
            rfq_vessel_class: document.getElementById('r-rfq-vessel').value,
            rfq_embarkation_window: document.getElementById('r-rfq-window').value,
            rfq_requested_ranks: serializeRegRanks(),
            rfq_notes: document.getElementById('r-rfq-notes').value.trim(),
            attestation_mlc: document.getElementById('att-mlc').checked,
            attestation_ra12021: document.getElementById('att-ra12021').checked,
            attestation_non_hazardous: document.getElementById('att-nonhaz').checked,
            dpa_consent: document.getElementById('att-dpa').checked ? 'true' : 'false',
          })
        });
        const data = await res.json();
        if (!res.ok || !data.ok) {
          errBox.textContent = data.error || 'Registration failed. Please verify all fields.';
          errBox.style.display = 'block';
          btn.disabled = false;
          btn.textContent = 'Submit Registration & Open Onboarding Workspace →';
          return;
        }
        window.location.href = `./?token=${encodeURIComponent(data.token)}&welcome=1`;
      } catch {
        errBox.textContent = 'Network error submitting registration. Please try again.';
        errBox.style.display = 'block';
        btn.disabled = false;
        btn.textContent = 'Submit Registration & Open Onboarding Workspace →';
      }
    }

    async function uploadPrincipalDoc(docType, inputEl) {
      const file = inputEl.files && inputEl.files[0];
      if (!file) return;
      if (file.size > 5 * 1024 * 1024) {
        ppToast('File exceeds 5MB limit.', true);
        inputEl.value = '';
        return;
      }
      const fd = new FormData();
      fd.append('csrf_token', PP_CSRF);
      fd.append('action', 'upload_doc');
      fd.append('token', PP_TOKEN);
      fd.append('doc_type', docType);
      fd.append('document', file);

      ppToast('Encrypting & uploading document...');
      const res = await fetch('api.php', { method: 'POST', body: fd });
      const data = await res.json();
      inputEl.value = '';
      if (!res.ok || !data.ok) {
        ppToast(data.error || 'Upload failed.', true);
        return;
      }
      const badge = document.getElementById(`doc-badge-${docType}`);
      const meta = document.getElementById(`doc-meta-${docType}`);
      if (badge) { badge.className = 'pill pill-amber'; badge.textContent = 'UPLOADED · UNDER REVIEW'; }
      if (meta && data.document) { meta.textContent = `File: ${data.document.original_label} (${(data.document.file_bytes / 1024).toFixed(1)} KB)`; }
      if (data.dd) {
        const ctr = document.getElementById('ws-doc-counter');
        const lbl = document.getElementById('ws-dd-score-label');
        const fill = document.getElementById('ws-progress-fill');
        if (ctr) ctr.textContent = `${data.dd.required_uploaded}/${data.dd.required_total} Uploaded • ${data.dd.required_verified} Verified`;
        if (lbl) lbl.textContent = `${data.dd.dd_score} / 100`;
        if (fill) fill.style.width = `${data.dd.dd_score}%`;
      }
      ppToast('Encrypted document stored securely.');
    }

    function toggleNewRfqDrawer() {
      const f = document.getElementById('ws-rfq-form');
      if (f) f.style.display = f.style.display === 'none' ? 'block' : 'none';
    }

    async function submitWorkspaceRfq(e) {
      e.preventDefault();
      const res = await fetch('api.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
        body: JSON.stringify({
          csrf_token: PP_CSRF,
          action: 'submit_rfq',
          token: PP_TOKEN,
          vessel_class: document.getElementById('ws-rfq-vessel').value,
          embarkation_window: document.getElementById('ws-rfq-window').value,
          requested_ranks: document.getElementById('ws-rfq-ranks').value.trim(),
          notes: document.getElementById('ws-rfq-notes').value.trim(),
        })
      });
      const data = await res.json();
      if (!res.ok || !data.ok) { ppToast(data.error || 'Could not submit RFQ.', true); return; }
      ppToast(`RFQ ${data.rfq.rfq_code} registered!`);
      setTimeout(() => window.location.reload(), 650);
    }

    renderRegRankChips();
  </script>
</body>
</html>

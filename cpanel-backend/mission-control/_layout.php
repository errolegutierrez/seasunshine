<?php
declare(strict_types=1);

/**
 * Sea Sunshine Shipping, Inc. — Mission Control Shared UI Shell
 * Editorial Off-White + Restrained Crimson layout matching reference/mission-control.html.
 */

if (PHP_SAPI !== 'cli' && basename($_SERVER['SCRIPT_FILENAME'] ?? '') === '_layout.php') {
    http_response_code(403);
    exit;
}

/**
 * Render Mission Control page header, RBAC-filtered sidebar, maritime clocks, and top command bar.
 *
 * @param array<string, mixed> $user
 */
function mc_render_header(
    array $user,
    string $activeNav,
    string $pageTitle,
    int $pendingIntakeCount = 0
): void {
    $csrf = mc_csrf_token();
    $perms = is_array($user['permissions'] ?? null) ? $user['permissions'] : [];
    $can = static fn (string $k): bool => in_array($k, $perms, true);

    $openComplianceAlerts = 0;
    if ($can('compliance.manage')) {
        try {
            $openComplianceAlerts = (int) sssi_db()->query("SELECT COUNT(*) FROM privacy_requests WHERE status != 'resolved'")->fetchColumn();
        } catch (Throwable) {
            $openComplianceAlerts = 0;
        }
    }

    $hasOpsAccess = $can('pool.view') || $can('rfq.view_match') || $can('intake.review_approve');

    $navItems = [
        [
            'id' => 'overview',
            'href' => 'index.php',
            'label' => 'Executive Overview',
            'sub' => 'Fleet & Crew Readiness',
            'allowed' => $hasOpsAccess,
            'badge' => null,
        ],
        [
            'id' => 'intake',
            'href' => 'intake-queue.php',
            'label' => 'Intake Queue',
            'sub' => 'Incoming Applications',
            'allowed' => $can('intake.review_approve'),
            'badge' => $pendingIntakeCount > 0 ? $pendingIntakeCount : null,
        ],
        [
            'id' => 'pool',
            'href' => 'pool.php',
            'label' => 'Standby Pool',
            'sub' => 'Crew Roster & Pipeline',
            'allowed' => $can('pool.view'),
            'badge' => null,
        ],
        [
            'id' => 'rfqs',
            'href' => 'rfqs.php',
            'label' => 'Principal RFQs',
            'sub' => 'Requests & Crew Matcher',
            'allowed' => $can('rfq.view_match'),
            'badge' => null,
        ],
        [
            'id' => 'principals',
            'href' => 'principals.php',
            'label' => 'Principal Onboarding',
            'sub' => 'Due Diligence & DMW Track',
            'allowed' => $can('rfq.view_match') || $can('compliance.manage'),
            'badge' => (($pCount = mc_count_pending_principals(sssi_db())) > 0) ? $pCount : null,
        ],
        [
            'id' => 'cms',
            'href' => 'cms.php',
            'label' => 'News & Blog CMS',
            'sub' => 'News, Compliance & Stories',
            'allowed' => $can('cms.publish'),
            'badge' => null,
        ],
        [
            'id' => 'controls',
            'href' => 'site-controls.php',
            'label' => 'Site Controls',
            'sub' => 'Desk Status & Assets',
            'allowed' => $can('site.controls'),
            'badge' => null,
        ],
        [
            'id' => 'compliance',
            'href' => 'compliance.php',
            'label' => 'Compliance Dashboard',
            'sub' => 'RAs, Audits & Security',
            'allowed' => $can('compliance.manage'),
            'badge' => $openComplianceAlerts > 0 ? $openComplianceAlerts : null,
        ],
        [
            'id' => 'rbac',
            'href' => 'users-rbac.php',
            'label' => 'Staff & Roles',
            'sub' => 'Accounts & Permissions',
            'allowed' => $can('rbac.manage'),
            'badge' => null,
        ],
    ];

    $safeTitle = htmlspecialchars($pageTitle, ENT_QUOTES, 'UTF-8');
    $safeUser = htmlspecialchars((string) ($user['name'] ?? 'Staff'), ENT_QUOTES, 'UTF-8');
    $safeRole = htmlspecialchars((string) ($user['role_label'] ?? ''), ENT_QUOTES, 'UTF-8');
    $safeCsrf = htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8');
    $cmdModulesJson = json_encode(array_values(array_map(
        static fn (array $item): array => ['label' => $item['label'], 'sub' => $item['sub'], 'href' => $item['href']],
        array_filter($navItems, static fn (array $item): bool => (bool) $item['allowed'])
    )), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    ?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <meta name="robots" content="noindex, nofollow" />
  <meta name="mc-csrf" content="<?= $safeCsrf ?>" />
  <title><?= $safeTitle ?> — SSSI Mission Control</title>
  <link rel="preconnect" href="https://fonts.googleapis.com" />
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin />
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=JetBrains+Mono:wght@500;600;700&family=Plus+Jakarta+Sans:wght@600;700;800&display=swap" rel="stylesheet" />
  <link rel="stylesheet" href="assets/mc.css?v=<?= (int) @filemtime(__DIR__ . '/assets/mc.css') ?>" />
</head>
<body>
  <div id="mc-sidebar-backdrop" class="mc-backdrop" onclick="mcToggleSidebar(false)"></div>

  <div class="mc-shell">
    <aside id="mc-sidebar" class="mc-sidebar" aria-label="Mission Control Navigation">
      <div>
        <div class="mc-sidebar-head">
          <a href="index.php" class="mc-brand-link">
            <svg width="46" height="24" viewBox="0 0 116 56" fill="none" xmlns="http://www.w3.org/2000/svg" aria-hidden="true">
              <circle cx="62" cy="14" r="10.5" fill="#A80000" />
              <path d="M6 37 L18 37 L18 22 L23 22 L25 19 L31 19 L31 40 L98 40 L101 37 L112 37 L101 49 L16 49 Z" stroke="#0F1C26" stroke-width="2.4" stroke-linejoin="round" stroke-linecap="round" />
              <rect x="37" y="30" width="11.5" height="10" stroke="#0F1C26" stroke-width="2.2" stroke-linejoin="round" />
              <rect x="52" y="30" width="11.5" height="10" stroke="#0F1C26" stroke-width="2.2" stroke-linejoin="round" />
              <rect x="67" y="30" width="11.5" height="10" stroke="#0F1C26" stroke-width="2.2" stroke-linejoin="round" />
              <rect x="82" y="30" width="11.5" height="10" stroke="#0F1C26" stroke-width="2.2" stroke-linejoin="round" />
            </svg>
            <div>
              <div class="mc-brand-name">SEA SUNSHINE</div>
              <div class="mc-brand-sub">Mission Control</div>
            </div>
          </a>
          <button type="button" class="mc-btn mc-btn-sm mc-mobile-btn" onclick="mcToggleSidebar(false)" aria-label="Close Menu">&times;</button>
        </div>

        <nav class="mc-nav">
          <?php foreach ($navItems as $item): ?>
            <?php if (!$item['allowed']) { continue; } ?>
            <?php $isActive = ($activeNav === $item['id']); ?>
            <a href="<?= htmlspecialchars($item['href'], ENT_QUOTES, 'UTF-8') ?>" class="mc-nav-item <?= $isActive ? 'is-active' : '' ?>">
              <div>
                <div class="mc-nav-title"><?= htmlspecialchars($item['label'], ENT_QUOTES, 'UTF-8') ?></div>
                <div class="mc-nav-sub"><?= htmlspecialchars($item['sub'], ENT_QUOTES, 'UTF-8') ?></div>
              </div>
              <?php if ($item['badge'] !== null): ?>
                <span class="mc-badge mc-badge-red"><?= (int) $item['badge'] ?></span>
              <?php endif; ?>
            </a>
          <?php endforeach; ?>
        </nav>
      </div>

      <div class="mc-sidebar-foot">
        <div style="display:flex;align-items:center;justify-content:space-between;gap:8px;">
          <span style="font-size:10px;font-weight:700;text-transform:uppercase;letter-spacing:0.06em;color:var(--muted);">Active Workspace</span>
          <span class="mc-dot mc-dot-green"></span>
        </div>
        <div class="mc-cred-box">
          <div style="font-weight:700;"><?= $safeRole ?></div>
          <div style="color:var(--muted);">Manila Crewing Operations</div>
        </div>
        <div style="margin-top:8px;display:flex;justify-content:space-between;align-items:center;" class="font-mono-data">
          <?php
            $mcPublicBase = mc_public_site_url();
            $mcPublicHomeUrl = $mcPublicBase !== '' ? $mcPublicBase . '/' : '/';
            $mcPublicMatrixUrl = $mcPublicBase . '/principals/crew-matrix/';
          ?>
          <a href="<?= htmlspecialchars($mcPublicHomeUrl, ENT_QUOTES, 'UTF-8') ?>" target="_blank" rel="noopener noreferrer" style="font-size:10px;color:var(--crimson);text-decoration:none;font-weight:700;">Public Website &nearr;</a>
          <span style="font-size:10px;color:var(--muted);">SSSI HQ</span>
        </div>
      </div>
    </aside>

    <div class="mc-main-wrap">
      <div class="mc-clock-strip">
        <div class="mc-clock-group">
          <span style="color:var(--ink);font-weight:700;display:inline-flex;align-items:center;gap:6px;">
            <span class="mc-dot mc-dot-red"></span>
            MANILA HQ (PHT): <span id="clock-manila">--:--:--</span>
          </span>
          <span>PIRAEUS (EET): <strong id="clock-piraeus" style="color:var(--ink);">--:--</strong></span>
          <span>LONDON (GMT): <strong id="clock-london" style="color:var(--ink);">--:--</strong></span>
          <span>SINGAPORE (SGT): <strong id="clock-singapore" style="color:var(--ink);">--:--</strong></span>
        </div>
        <div style="font-size:10px;color:var(--muted);">Maritime Dispatch Clocks</div>
      </div>

      <header class="mc-topbar">
        <div style="display:flex;align-items:center;gap:12px;">
          <button type="button" class="mc-btn mc-mobile-btn" onclick="mcToggleSidebar(true)" aria-label="Open Menu">&#9776;</button>
          <div>
            <h1 class="mc-topbar-title"><?= $safeTitle ?></h1>
            <div class="mc-topbar-sub">
              <span><strong><?= $safeUser ?></strong> &bull; <?= $safeRole ?></span>
            </div>
          </div>
        </div>

        <div class="mc-topbar-actions">
          <button type="button" class="mc-btn" onclick="mcOpenCommandPalette()">
            <span>Quick Jump</span>
            <kbd class="font-mono-data" style="font-size:10px;padding:1px 5px;border:1px solid var(--hairline);border-radius:4px;background:var(--canvas);">&#8984;K</kbd>
          </button>
          <a href="<?= htmlspecialchars($mcPublicMatrixUrl, ENT_QUOTES, 'UTF-8') ?>" target="_blank" rel="noopener noreferrer" class="mc-btn">Public Crew Matrix &nearr;</a>
          <form method="post" action="logout.php" style="margin:0;">
            <input type="hidden" name="csrf_token" value="<?= $safeCsrf ?>" />
            <button type="submit" class="mc-btn mc-btn-danger">Sign Out</button>
          </form>
        </div>
      </header>

      <main class="mc-main">
        <script>
          window.MC_CSRF = <?= json_encode($csrf) ?>;
          window.MC_CMD_MODULES = <?= $cmdModulesJson ?: '[]' ?>;
        </script>
    <?php
}

function mc_render_footer(): void
{
    ?>
      </main>
    </div>
  </div>

  <!-- Shared Modal -->
  <div id="mc-modal-backdrop" class="mc-backdrop" style="padding:16px;" onclick="mcCloseModal()">
    <div id="mc-modal-box" class="mc-modal" onclick="event.stopPropagation()"></div>
  </div>

  <!-- Shared Slide-Over Drawer -->
  <div id="mc-drawer-backdrop" class="mc-backdrop" onclick="mcCloseDrawer()"></div>
  <aside id="mc-drawer" class="mc-drawer" aria-label="Detail Drawer">
    <div id="mc-drawer-content" style="display:flex;flex-direction:column;height:100%;overflow:hidden;"></div>
  </aside>

  <div id="mc-toast-stack" class="mc-toast-stack"></div>

  <script>
    function mcToggleSidebar(open) {
      const sb = document.getElementById('mc-sidebar');
      const bd = document.getElementById('mc-sidebar-backdrop');
      if (!sb || !bd) return;
      const isOpen = !!open;
      sb.classList.toggle('is-open', isOpen);
      bd.classList.toggle('is-open', isOpen);
      document.body.classList.toggle('mc-scroll-lock', isOpen);
    }

    const mcDesktopMq = window.matchMedia('(min-width: 1025px)');
    const mcHandleDesktopResize = (e) => {
      if (e.matches) mcToggleSidebar(false);
    };
    if (mcDesktopMq.addEventListener) {
      mcDesktopMq.addEventListener('change', mcHandleDesktopResize);
    } else if (mcDesktopMq.addListener) {
      mcDesktopMq.addListener(mcHandleDesktopResize);
    }

    function mcUpdateClocks() {
      const now = new Date();
      const fmt = (tz, sec) => new Intl.DateTimeFormat('en-GB', {
        timeZone: tz, hour: '2-digit', minute: '2-digit', ...(sec ? { second: '2-digit' } : {}), hour12: false
      }).format(now);
      const set = (id, v) => { const el = document.getElementById(id); if (el) el.textContent = v; };
      set('clock-manila', fmt('Asia/Manila', true));
      set('clock-piraeus', fmt('Europe/Athens', false));
      set('clock-london', fmt('Europe/London', false));
      set('clock-singapore', fmt('Asia/Singapore', false));
    }
    mcUpdateClocks();
    setInterval(mcUpdateClocks, 1000);

    function mcEscapeHtml(str) {
      return String(str ?? '').replace(/[&<>"']/g, (ch) => ({ '&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;' }[ch]));
    }

    function mcShowToast(msg, type = 'success') {
      const stack = document.getElementById('mc-toast-stack');
      if (!stack) return;
      const el = document.createElement('div');
      el.className = 'mc-toast' + (type === 'error' ? ' is-error' : type === 'amber' ? ' is-amber' : '');
      el.textContent = msg;
      stack.appendChild(el);
      setTimeout(() => el.remove(), 3800);
    }

    function mcOpenModal(html, maxWidth = '720px') {
      const bd = document.getElementById('mc-modal-backdrop');
      const box = document.getElementById('mc-modal-box');
      if (!bd || !box) return;
      box.style.maxWidth = maxWidth;
      box.innerHTML = html;
      bd.classList.add('is-open');
    }

    function mcCloseModal() {
      const bd = document.getElementById('mc-modal-backdrop');
      if (bd) bd.classList.remove('is-open');
    }

    function mcOpenDrawer(html) {
      const bd = document.getElementById('mc-drawer-backdrop');
      const dr = document.getElementById('mc-drawer');
      const ct = document.getElementById('mc-drawer-content');
      if (!bd || !dr || !ct) return;
      ct.innerHTML = html;
      bd.classList.add('is-open');
      dr.classList.add('is-open');
    }

    function mcCloseDrawer() {
      const bd = document.getElementById('mc-drawer-backdrop');
      const dr = document.getElementById('mc-drawer');
      if (bd) bd.classList.remove('is-open');
      if (dr) dr.classList.remove('is-open');
    }

    function mcOpenCommandPalette() {
      const rows = (window.MC_CMD_MODULES || []).map((m) => `
        <a href="${mcEscapeHtml(m.href)}" style="display:flex;justify-content:space-between;align-items:center;padding:10px 12px;border-radius:8px;text-decoration:none;color:var(--ink);" onmouseover="this.style.background='var(--stone)'" onmouseout="this.style.background='transparent'">
          <strong style="font-size:13px;">${mcEscapeHtml(m.label)}</strong>
          <span style="font-size:11px;color:var(--muted);">${mcEscapeHtml(m.sub)}</span>
        </a>
      `).join('');
      mcOpenModal(`
        <div class="mc-card-head">
          <h3>Quick Jump — Permitted Modules</h3>
          <button type="button" class="mc-btn mc-btn-sm" onclick="mcCloseModal()">ESC</button>
        </div>
        <div style="padding:12px;overflow-y:auto;">${rows || '<div style="padding:16px;text-align:center;color:var(--muted);">No modules available.</div>'}</div>
      `, '520px');
    }

    document.addEventListener('keydown', (e) => {
      if ((e.metaKey || e.ctrlKey) && e.key.toLowerCase() === 'k') {
        e.preventDefault();
        mcOpenCommandPalette();
      } else if (e.key === 'Escape') {
        mcToggleSidebar(false);
        mcCloseModal();
        mcCloseDrawer();
      }
    });
  </script>
</body>
</html>
    <?php
}

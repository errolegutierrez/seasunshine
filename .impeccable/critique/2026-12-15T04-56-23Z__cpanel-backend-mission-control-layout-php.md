---
target: mission control layout
total_score: 22
max_score: 40
na_heuristics: 
p0_count: 0
p1_count: 3
target_identity: "file:/Users/eg/Projects/Sea Sunshine Shipping/cpanel-backend/mission-control/_layout.php"
target_fingerprint: "sha256:cd2e399cb52e2e6afb79232b50b6c085df1cc0cf1955a4c6389d4f5a04646b0a"
target_path: /Users/eg/Projects/Sea Sunshine Shipping/cpanel-backend/mission-control/_layout.php
timestamp: 2026-12-15T04-56-23Z
slug: cpanel-backend-mission-control-layout-php
---
# Critique: Mission Control shell (cpanel-backend/mission-control/_layout.php)
Method: dual-agent. Detector covered assets/mc.css only (PHP pages not scanned); no browser. Score 22/40, Acceptable. Mode: Operate.

Detector (partial): side-tab mc.css:462; overused-font Inter/Plus Jakarta (brand-locked, note only).

## Priority Issues
- [P1] No accessibility baseline in shared shell: skip link, focus-visible, dialog semantics/focus trap, aria-live toasts, aria-current, amber contrast (harden)
- [P1] Destructive actions use native confirm() or nothing: CV purge, role delete, suspend, reset 2FA, instant role change (harden)
- [P1] Pool is mouse-first and heavy: clickable tr, no sort/count/sticky header, too many header controls (layout)
- [P2] Flat 8-item nav, build-jargon titles, heavy chrome and permanent badges, inline styles (distill, quieter)
- [P3] Loading/error/empty states, 401 handling, tablet layout (adapt)

## Questions
Which task gets harder without clock strip and badges? Where is PII access proven necessary and logged? What should a coordinator land on at 8:30 Manila?

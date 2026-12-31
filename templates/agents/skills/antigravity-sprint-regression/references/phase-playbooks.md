# Sprint Regression Phase Playbooks (`antigravity-sprint-regression`)

## Phase 1 — Pre-Flight Gate (US-6)
- Verify `tst` safety contract (`actscolleges_test`, `actscolleges_library_test`, `Main`/`Annex A`/`Annex B`, `QA-*` accounts, `SCRUM-516` SMS/SMTP whitelists, Google `qa_sandbox`).
- Run `php scripts/preflight_tst_smoke.php --manifest=<manifest_path>` and confirm `GATE-3 PASS` across `employee`, `library`, `student`, `parent`, `admission`, `public`, `careers` (`tst-careers.actscolleges.edu.ph`), and conditional `rfid`.

## Phase 2 — Direct Story & Negative-Path Verification (US-8)
- Test every US-4 Acceptance Criterion on `tst` for each story in `stories[]`.
- Include negative/tamper checks (missing/invalid CSRF, unauthorized role `403`, invalid input `422`) and verify persisted DB/audit state (`transaction_id`, `Asia/Manila +08:00`).

## Phase 3 — Adjacent, Critical-Path & 3-Campus RBAC/IDOR Sweep (US-9)
- Run `php scripts/verify_adjacent_sweep_tst.php --manifest=<manifest_path> --sweep=<sweep_path> --devtools=<dt_path> --zap=<zap_path> --out=<report_path>` (use `--dry-run` first).
- Exercise every `adjacent` and `critical_path` entry listed in `<manifest_path>`.
- Verify 3-campus isolation (`Main`, `Annex A`, `Annex B`) with `qa_account_roles[]` — unauthorized roles, out-of-campus requests, cross-user IDOR (`ADM-INIT-*`, `PRE-ADM-*`, Parent child switcher, Employee `201`), and missing `ADMIN_2FA` overrides must fail closed (`403`).

## Phase 4 — Chrome DevTools & Server Log / ZAP DAST Inspection (US-9)
- Confirm zero uncaught console errors, zero unexpected `5xx`/`4xx` responses, and intact Bootstrap 5 modals/tables/forms across desktop + mobile viewports.
- Verify `ACTS_*_SESSID` cookies carry `HttpOnly`, `Secure`, `SameSite=Lax` and responses carry required security headers.
- Check `X-Regression-Probe-Token` `recent_error_count` delta (pre vs post sweep) and `zap-dast-<app>-test` for High/Medium alerts, routing any finding into US-10 triage.

## Phase 5 — Defect Triage, Rework Bounce & ADF Go/No-Go Report (US-10)
- Never include `.env` secrets, `Bearer`/`Basic` headers, `ACTS_*_SESSID` values, non-`QA-*` PII, or `file:///` links in Jira artifacts.
- Bounce failed stories `In Review -> In Progress` with reproduction steps; emit `GO` only when all Phases 1–4 pass with zero P0/P1 defects.

## Hotfix Retest (`mode=retest`)
- Mandatory: always re-run Phase 1 first against the updated `hotfix_sha` in `repositories[]`.
- Scope Phases 2–4 strictly to `hotfix_keys[]` and their `adjacent` + `critical_path` blast radius.

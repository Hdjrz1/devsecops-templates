# Sprint Regression Phase Playbooks (`antigravity-sprint-regression`)

## Phase 1 — Pre-Flight Gate (US-6)
- Verify `tst` safety contract (`actscolleges_test`, `actscolleges_library_test`, `Main`/`Annex A`/`Annex B`, `QA-*` accounts, `SCRUM-516` SMS/SMTP whitelists, Google `qa_sandbox`).
- Run `php scripts/preflight_tst_smoke.php --manifest=<manifest_path>` and confirm `GATE-3 PASS` across `employee`, `library`, `student`, `parent`, `admission`, `public`, `careers` (`tst-careers.actscolleges.edu.ph`), and conditional `rfid`.

## Phase 2 — Direct Story & Negative-Path Verification (US-8 / Phase 8A)
- Run `php scripts/verify_direct_stories_tst.php --manifest=<manifest_path> --checks=<checks_path> --out=<report_path>` (use `--dry-run` first to validate 1:1 `SCRUM-### + AC-#` mapping).
- Test every US-4 Acceptance Criterion on `tst` for each story in `stories[]`, traced 1:1 by `SCRUM-### + AC-#`.
- Execute at least one invalid-input/boundary payload (clean HTTP `400`/`422` JSON, zero PHP stack trace leak) and one missing/invalid CSRF token mutation probe (fail-closed HTTP `403`).
- Confirm persisted DB state via fresh uncached readback (including cross-portal SSOT readback) alongside an immutable `transaction_id` (`+08:00`) audit entry in `audit_logs` / `ops_portal_audit_events`.
- Strict Runtime Evidence Rule: zero checks may be marked `PASS` from code reading alone — every verdict (`PASS`, `FAIL`, `BLOCKED`, `SKIPPED`) logs live `tst` HTTP status, redacted observation, or `transaction_id`.

## Phase 3 — Adjacent, Critical-Path & 3-Campus RBAC/IDOR Sweep (US-9)
- Exercise every `adjacent` and `critical_path` entry listed in `<manifest_path>`.
- Verify 3-campus isolation (`Main`, `Annex A`, `Annex B`) with `qa_account_roles[]` — cross-campus or cross-user IDOR attempts must fail closed (`403`).

## Phase 4 — Chrome DevTools & Server Log / ZAP DAST Inspection (US-9)
- Confirm zero uncaught console errors and zero unexpected `5xx`/`4xx` responses on `tst` flows.
- Verify `ACTS_*_SESSID` cookies carry `HttpOnly`, `Secure`, `SameSite=Lax`.
- Check server logs for zero stack traces/secret leaks and review OWASP ZAP baseline alerts.

## Phase 5 — Defect Triage, Rework Bounce & ADF Go/No-Go Report (US-10)
- Never include `.env` secrets, `Bearer`/`Basic` headers, `ACTS_*_SESSID` values, non-`QA-*` PII, or `file:///` links in Jira artifacts.
- Bounce failed stories `In Review -> In Progress` with reproduction steps; emit `GO` only when all Phases 1–4 pass with zero P0/P1 defects.

## Hotfix Retest (`mode=retest`)
- Mandatory: always re-run Phase 1 first against the updated `hotfix_sha` in `repositories[]`.
- Scope Phases 2–4 strictly to `hotfix_keys[]` and their `adjacent` + `critical_path` blast radius.

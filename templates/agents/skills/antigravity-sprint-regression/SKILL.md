---
name: antigravity-sprint-regression
description: Modular 5-phase tst sprint regression & hotfix retest skill for ACTS Colleges multi-repo releases (Gate 3 pre-flight, direct story/negative-path, adjacent/3-campus RBAC/IDOR, DevTools/ZAP DAST, and defect triage/Go-No-Go ADF report).
---

# Antigravity Sprint Regression (`antigravity-sprint-regression`)

Standardized `tst` regression workflow for ACTS Colleges multi-repo promotions (`dev -> tst`). Progressive-disclosure design: keep `AGENTS.md` lean and load `references/phase-playbooks.md` only for detailed phase checklists.

## Parameterized Input Slots

- `manifest_path`: Path to `docs/releases/sprint-<id>-manifest.json` (from `scripts/build_sprint_manifest.php`)
- `sprint_id`: Target Jira sprint ID
- `repositories[]`: Ordered `tst` URLs + expected `dev_commit_sha` (`employee`, `library` DB-owners first; `student`, `parent`, `admission`, `public`, `careers`; conditional `rfid`)
- `stories[]`: Verified `In Review` / `UAT Test` `SCRUM-###` stories with US-4 Acceptance Criteria & proof links
- `qa_account_roles[]`: Seeded `QA-*` test accounts across `Main`, `Annex A`, `Annex B`
- `mode`: `full` (default, Phases 1–5) or `retest` (targeted single-phase hotfix re-execution)
- `hotfix_keys[]`: Specific `SCRUM-###` keys when `mode=retest`

## Callable Phases

Execute phases in order (`mode=full`) or invoke a single phase by name. See `references/phase-playbooks.md` for detailed assertions.

1. **Phase 1 — Pre-Flight Gate (US-6):** Run `php scripts/preflight_tst_smoke.php --manifest=<manifest_path>` against `repositories[]`. Halt immediately on `PREFLIGHT_DB_MIGRATION`, `PREFLIGHT_SHA_MISMATCH`, `PREFLIGHT_HEALTH_HTTP`, `PREFLIGHT_WHITELIST_UNSAFE`, or `PREFLIGHT_AUTH_FAIL`.
2. **Phase 2 — Direct Story & Negative-Path Verification (US-8):** For each ticket in `stories[]`, execute happy-path, boundary, negative/tamper (`403`/`422`), CSRF, and persisted DB/`transaction_id` audit checks against `tst` using `qa_account_roles[]`.
3. **Phase 3 — Adjacent, Critical-Path & 3-Campus RBAC/IDOR Sweep (US-9):** Verify mapped `adjacent` and `critical_path` consumers from `manifest_path` plus strict campus isolation (`Main`, `Annex A`, `Annex B`) and cross-campus/role IDOR denial.
4. **Phase 4 — Chrome DevTools & Server Log / ZAP DAST Inspection (US-9):** Inspect `tst` browser console errors, failed network requests, `ACTS_*_SESSID` flags (`HttpOnly`, `Secure`, `SameSite=Lax`), server error logs, and OWASP ZAP baseline findings.
5. **Phase 5 — Defect Triage, Rework Bounce & ADF Go/No-Go Report (US-10):** On any failure, bounce the offending `SCRUM-###` ticket `In Review -> In Progress` with sanitized defect proof; when all checks pass, publish the sanitized Go/No-Go ADF report.

## Targeted Single-Phase Hotfix Re-Execution (`mode=retest`)

When a hotfix SHA is promoted to `tst` for specific `hotfix_keys[]`:
1. Re-run **Phase 1 (Pre-Flight Gate)** to confirm the new hotfix `git_sha` is live and `tst` safety contracts hold.
2. Re-run **only** the failed `SCRUM-###` story checks (Phase 2) and their mapped `adjacent` / `critical_path` blast radius (Phase 3–4), then update Phase 5 Go/No-Go status.

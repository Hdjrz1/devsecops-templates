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

1. **Phase 1 — Pre-Flight Gate (US-6)**
2. **Phase 2 — Direct Story & Negative-Path Verification (US-8)**
3. **Phase 3 — Adjacent, Critical-Path & 3-Campus RBAC/IDOR Sweep (US-9)**
4. **Phase 4 — Chrome DevTools & Server Log / ZAP DAST Inspection (US-9)**
5. **Phase 5 — Defect Triage, Rework Bounce & ADF Go/No-Go Report (US-10)**

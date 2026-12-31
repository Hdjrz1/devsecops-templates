---
trigger: always_on
description: "ACTS Jira constants and mandatory delivery gate halt rules across all ACTS Colleges repositories."
---

# ACTS Delivery Gates & Jira Constants

## Institutional Jira Constants

- **Site:** `actscolleges.atlassian.net`
- **Project Key:** `SCRUM`
- **Timezone:** `Asia/Manila` (`+08:00`)
- **Custom Fields:**
  - `customfield_10045` — Acceptance Criteria (ADF)
  - `customfield_10050` — Start Timestamp (`YYYY-MM-DDTHH:mm:ss.000+0800`)
  - `customfield_10051` — End Timestamp (`YYYY-MM-DDTHH:mm:ss.000+0800`)
- **Transitions:**
  - `11` — `To Do`
  - `21` — `In Progress`
  - `31` — `In Review`
  - `2` — `UAT Test`
  - `41` — `Done`

## Mandatory Delivery Gate Guardrails

1. **Gate 0 — Sprint Backlog Audit (HALT):** Present the readiness table and Foundations-First queue, then halt and wait for explicit developer confirmation of the target `SCRUM-###` before mutating Jira or files.
2. **Gate 1 — Pre-Dev Start Gate (HALT):** Run `php scripts/jira_dev_gate.php start SCRUM-### --slug=<slug>` before any code edit. On rework bounces, existing `customfield_10050` is preserved and `[REWORK-RESUME | +08:00]` is logged. If `start` exits non-zero (unresolved blocker, missing token, or HTTP 4xx/5xx), halt immediately with zero codebase edits. `templates/githooks/pre-commit` blocks commits on `feature/SCRUM-###-*` branches missing `.git/acts-gate/SCRUM-###.started` (bypass only via `ACTS_SKIP_JIRA=1` for `[SKIP-JIRA]` chores).
3. **Phases 2–3 — Pre-Code Plan & Incremental Delivery:** Post `[GATE-PLAN]` strictly at `0` commits ahead of `origin/dev` (Archetype A or B). After verifying each slice (`php -l`, `node --check`, focused test), commit atomically (`SCRUM-### [P<n>]: ...`) and immediately post `[GATE-P1..P3]` with zero local `file:///` links. Never batch-post phase comments at story end (`ANTI_BATCH_VIOLATION` rejects missing, out-of-order, `<60s`-spaced comments, or missing commits).
4. **Phases 4–5 — Sanitized Proof & End Gate:** Scan all artifacts for `.env` secrets, Bearer/Basic headers, `ACTS_*_SESSID`, and non-`QA-*` PII before upload. Use zero local `file:///` links. Run `end-gate` to record `customfield_10051` (`+08:00`), verify AC traceability, and transition `In Progress -> In Review` (`31`).

---
name: antigravity-jira-story-dev
description: End-to-end ACTS Colleges sprint story delivery workflow in Google Antigravity backed by scripts/jira_dev_gate.php (Gate 0 sprint readiness audit, Foundations-First queue, and subsequent delivery phases).
---

# Antigravity Jira Story Delivery (`antigravity-jira-story-dev`)

Standardized Module-1 delivery workflow for all ACTS Colleges repositories (`Hdjrz1/*`). Zero hardcoded secrets, zero local `file:///` links, `Asia/Manila` (`+08:00`) timestamps throughout.

## Phase 0 — Sprint Backlog Readiness Audit & Gate 0 (HALT)

1. **Query Target Sprint:** Run live `twg --mode agent jira workitem query` or:
   ```bash
   php scripts/jira_dev_gate.php audit-sprint <SPRINT_ID>
   ```
   Offline fallback:
   ```bash
   php scripts/jira_dev_gate.php audit-sprint <SPRINT_ID> --offline=docs/jira-board/sprints/sprint-<SPRINT_ID>.md
   ```
2. **Render Token-Compact Readiness Table:**
   `| Key | Repo(s) | Title | Status | Assignee | SP | Priority | GWT AC? | Blocked By | Blocks | Ready? |`
3. **Exclude Non-Ready Stories:** Flag and exclude any story that lacks Given/When/Then acceptance criteria (`customfield_10045` / description), has unclear portal/DB-owner scope (`NEEDS_REFINEMENT`), or has an inward `Blocks` link whose status is NOT `In Review`, `UAT Test`, or `Done` (`BLOCKED`).
4. **Order Ready Stories Foundations-First:**
   1. DB Schema migrations in `employee` / `library`
   2. Auth / RBAC / Core PHP Libraries & DevSecOps Foundations
   3. API Endpoints
   4. Dependent Portal UI Flows
5. **GATE 0 (HALT):** Stop and await explicit developer confirmation of the target `SCRUM-###` key before changing any Jira status, creating any branch, or editing any file.

## Phase 1 — Pre-Development Start Gate (Gate 1)

1. Run:
   ```bash
   php scripts/jira_dev_gate.php start SCRUM-### --slug=<short-slug>
   ```
2. Verifies all inward `Blocks` links are at least `In Review` (`In Review`, `UAT Test`, or `Done`).
3. Sets `customfield_10050` in ISO-8601 `Asia/Manila` (`YYYY-MM-DDTHH:mm:ss.000+0800`); if already set (rework bounce from `UAT Test`), preserves it and posts `[REWORK-RESUME | YYYY-MM-DD HH:mm +08:00]`.
4. Transitions `To Do -> In Progress` (ID `21`), checks out `feature/SCRUM-###-<short-slug>` from latest `origin/dev`, and writes `.git/acts-gate/SCRUM-###.started` (enforced by `templates/githooks/pre-commit`).
5. **GATE 1 (HALT):** If `start` exits non-zero (HTTP 4xx/5xx, missing token, or unresolved blocker), halt immediately with zero codebase edits permitted.

## Phase 2 — Pre-Code 4-Phase Plan (`[GATE-PLAN]`)

1. Confirm Gate 1 succeeded (`.git/acts-gate/SCRUM-###.started` exists) and **`0` commits** exist ahead of `origin/dev` on `feature/SCRUM-###-*`.
2. Draft the plan using exactly one archetype:
   - **Archetype A (Full-Stack UI Story):**
     - `P1` — UI/Bootstrap States (Empty / Loading / Validation / Error, zero persisted mock data)
     - `P2` — API / CSRF / 3-Campus RBAC (`Main`, `Annex A`, `Annex B`)
     - `P3` — Core PHP / PDO / MySQL Migration (`employee` / `library` only) & `transaction_id` Audit
     - `P4` — Runtime Verification & Proof
   - **Archetype B (Backend / DB / DevOps Story):**
     - `P1` — Contract & Dry-Run Guard
     - `P2` — Core Implementation / Migration
     - `P3` — Security / Idempotency / Rollback
     - `P4` — Automated Self-Check & Proof
3. Attach `SCRUM-###-plan.md` and post `[GATE-PLAN | YYYY-MM-DD HH:mm +08:00]`:
   ```bash
   php scripts/jira_dev_gate.php plan SCRUM-### --file=<plan.md> --archetype=<A|B>
   ```
   Zero local `file:///` links permitted.

## Phase 3 — Incremental Execution & Live Phase Updates (`[GATE-P1..P3]`)

1. Complete one slice at a time (`P1`, then `P2`, then `P3`).
2. Run local layer verification (`php -l`, `node --check`, `python3 -m py_compile`, or focused test).
3. Create an atomic commit matching `SCRUM-### [P<n>]: <summary>`.
4. **Immediately** post the 5-column Jira ADF progress table (`Phase Window & Elapsed Mins | Commit SHA & Modified Files | Key Decisions | Verification Command & Output | Plan Deviations`, zero `file:///` links):
   ```bash
   php scripts/jira_dev_gate.php phase SCRUM-### --phase=P<1|2|3> --verify-cmd="<cmd>" --verify-out="<out>"
   ```
5. **Anti-Batching Enforcement (`ANTI_BATCH_VIOLATION`):** Never batch-post `[GATE-P1..P3]` at story end. `verify-phases` (and `end-gate`) reject missing, out-of-order, `<60s`-spaced phase comments, or missing atomic `[P1..P3]` commits.

## Phase 4 — Sanitized Proof-of-Work Artifact Capture

_Pending `SCRUM-762`._

## Phase 5 — Hard End Gate (`In Progress -> In Review`)

_Pending `SCRUM-762`._

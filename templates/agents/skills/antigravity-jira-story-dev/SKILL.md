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

_Pending `SCRUM-761`._

## Phase 3 — Incremental Execution & Live Phase Updates (`[GATE-P1..P3]`)

_Pending `SCRUM-761`._

## Phase 4 — Sanitized Proof-of-Work Artifact Capture

_Pending `SCRUM-762`._

## Phase 5 — Hard End Gate (`In Progress -> In Review`)

_Pending `SCRUM-762`._

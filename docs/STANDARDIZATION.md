# ACTS Colleges — Repository & Delivery Standardization Playbook

Canonical engineering playbook for all ACTS Colleges repositories (`Hdjrz1/*`) governed by `Hdjrz1/devsecops-templates`.

## 1. Repository Inventory & Stack Map

| Repository | Primary Stack | DB Migration Owner? |
| :--- | :--- | :---: |
| `Hdjrz1/employeeactscollegeseduph` | PHP, HTML/CSS/JS, Playwright E2E | **Yes** (Single-Owner SSOT) |
| `Hdjrz1/libraryactscollegeseduph` | PHP, HTML/CSS/JS | **Yes** (Single-Owner SSOT) |
| `Hdjrz1/student-actscollegeseduph` | PHP, HTML/CSS/JS | No |
| `Hdjrz1/parent-actscollegeseduph` | PHP, HTML/CSS/JS | No |
| `Hdjrz1/admissionactscollegeseduph` | PHP API, HTML/CSS/JS | No |
| `Hdjrz1/ACTSColleges-RFID` | Node.js (Express, Socket.IO, MySQL2), Python | No |
| `Hdjrz1/ACTSColleges-CareersPortal` | HTML/CSS/JS | No |
| `Hdjrz1/ACTS-College` | HTML/CSS/JS | No |
| `Hdjrz1/devsecops-templates` | Public zero-secret CI/CD, gates & templates | N/A |

## 2. Branching & GitHub Environments

| Branch | GitHub Environment | Purpose & Required Gate |
| :--- | :--- | :--- |
| `feature/SCRUM-###-<slug>` | Local / PR | Active story work; requires Gate-1 start receipt (`.git/acts-gate/SCRUM-###.started`) and pre-push syntax checks. |
| `dev` | `development` | Integration & live QA (`reusable-ci-security.yml@v1` + `reusable-deploy-vps.yml@v1`). |
| `tst` | `test` | UAT regression; requires Gate-2 PR verifier (`jira_dev_gate.php verify-release-pr`) and optional OWASP ZAP baseline DAST. |
| `main` | `production` | Production release; requires manual GitHub Environment reviewer approval and post-deploy smoke verification. |

## 3. Single-Owner DB Migrations & Expand/Contract

- Only **Single-Owner DB** repos (`employeeactscollegeseduph`, `libraryactscollegeseduph`) run schema migrations via `scripts/migrate.php`.
- All schema changes must follow **Expand/Contract** discipline:
  1. **Expand:** Add nullable columns/tables/indexes without breaking running code.
  2. **Migrate/Backfill:** Deploy app code writing both old and new shapes; backfill data safely.
  3. **Contract:** Remove deprecated columns/paths only in a later release after UAT sign-off.
- Every migration passes `scripts/sql_safety_lint.php` and ephemeral MySQL 8.0 **double-migrate idempotency** in CI (`run_db_migration_test: true`).
- Institutional invariants: canonical campuses are strictly `Main`, `Annex A`, `Annex B`; all timestamps use `Asia/Manila` (`+08:00`, `SET time_zone = '+08:00'`); secrets live exclusively on Hostinger KVM 8 at `~/secrets/<app_name>/.env.<short_env>` (`chmod 600`).

## 4. `[OPS-FACTORY]` Antigravity Skills & Delivery Gates

- **Module 1 (`antigravity-jira-story-dev` + `scripts/jira_dev_gate.php`):**
  - **Phase 0 / Gate 0 (`audit-sprint`):** Backlog readiness table, Foundations-First queue, halt for confirmation.
  - **Phase 1 / Gate 1 (`start`):** Blocker verification, `customfield_10050`, `To Do -> In Progress` (`21`), `feature/SCRUM-###-<slug>`, `.started` receipt.
  - **Phases 2–3 (`plan`, `phase`, `verify-phases`):** Pre-code Archetype A/B plan (`[GATE-PLAN]` at 0 commits), atomic `[P1..P3]` commits + live ADF tables, `<60s` anti-batching enforcement.
  - **Phases 4–5 (`sanitize`, `attach-proof`, `end-gate`):** Secret/PII sanitization, proof attachment traceability, `customfield_10051`, `In Progress -> In Review` (`31`).
- **Module 2 (Promotion Gates):** Multi-repo `dev -> tst` manifest, Gate-2 CI story-evidence blocker, Gate-3 pre-flight smoke.
- **Module 3 (`antigravity-sprint-regression`):** Layered `tst` runtime/RBAC/DevTools regression and Go/No-Go reporting.

### Institutional Jira Constants

- **Site:** `actscolleges.atlassian.net` · **Project:** `SCRUM` · **Timezone:** `Asia/Manila (+08:00)`
- **Custom Fields:** `customfield_10045` (Acceptance Criteria), `customfield_10050` (Start Timestamp), `customfield_10051` (End Timestamp)
- **Transitions:** `11` (`To Do`), `21` (`In Progress`), `31` (`In Review`), `2` (`UAT Test`), `41` (`Done`)

## 5. Developer Workstation Alignment (Hadje Rodriguez & Jhon Elopre)

Run and verify each item on every developer machine:

1. **`twg` CLI Authentication:** Install `twg` and authenticate against `actscolleges.atlassian.net` (`twg doctor`).
2. **Jira API Token (`JIRA_API_TOKEN`):** Store `JIRA_BASE_URL`, `JIRA_EMAIL`, and `JIRA_API_TOKEN` in environment variables or `~/.gemini/jira.env` (never inside any repository).
3. **PHP CLI Extensions (Windows/Linux):** Ensure `curl` and `openssl` are enabled (`php -m | grep -E '^(curl|openssl)$'`). On Windows, configure `curl.cainfo` and `openssl.cafile` in `php.ini` to a valid CA bundle (e.g., Git's `ca-bundle.crt`).
4. **Chrome DevTools MCP:** Enable Chrome DevTools MCP in Google Antigravity settings for live UI/network verification.
5. **Local Git Hooks:** In each onboarded repository run:
   ```bash
   git config core.hooksPath .githooks
   ```

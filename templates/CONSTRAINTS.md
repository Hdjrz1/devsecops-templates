# ACTS System — Repository Constraints (Synced Standard)

These non-negotiable guardrails apply to every ACTS Colleges repository (`Hdjrz1/*`). Canonical playbook: `Hdjrz1/devsecops-templates/docs/STANDARDIZATION.md`. Do not weaken them to make a change pass.

1. **Canonical Campuses Only:** `Main`, `Annex A`, `Annex B`. Never invent aliases or alternate campus names.
2. **Institutional Timezone:** All server timestamps, DB session offsets (`SET time_zone = '+08:00'`), audit logs, and user-facing dates must use `Asia/Manila` (`UTC+08:00`).
3. **Zero Tracked Secrets:** Never commit `.env`, `.env.*` (except `*.example`), private keys (`*.pem`, `*.key`), or hardcoded credential fallbacks. Production/staging/dev secrets live exclusively on Hostinger KVM 8 at `~/secrets/<app_name>/.env.<short_env>` (`chmod 600`).
4. **Single-Owner SSOT DB Migrations:** Only DB-owner repositories (`employeeactscollegeseduph`, `libraryactscollegeseduph`) run schema migrations (`scripts/migrate.php`). Non-owner portals must never run destructive DDL or duplicate schema ownership.
5. **Pre-Push & Traceability Gate:** Every modified PHP/JS/Python file must pass syntax checks (`php -l`, `node --check`, `python3 -m py_compile`) before push, and commits must reference a Jira key (`SCRUM-### [P1..P4|HOTFIX]: ...` or `[SKIP-JIRA]`).
6. **Branch Promotion Discipline:** Work-in-progress features land on `dev` first. Promotions to `tst` require Gate-2 release PR verification (`scripts/jira_dev_gate.php verify-release-pr`); `production` requires GitHub Environment reviewer approval.

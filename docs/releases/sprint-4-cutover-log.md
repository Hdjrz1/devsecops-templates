# Sprint 4 Single-Pass `dev -> tst` Cutover Log (`SCRUM-433`)

- **Executed At (Asia/Manila):** `2026-12-31 23:16 +08:00`
- **Orchestration Release Tag:** `Hdjrz1/devsecops-templates@v1` (`e19c364`)
- **Attestation:** `legacy_cutover_cohort: SCRUM-433` (Sprint 1-2 + Bootstrap Cohort `#1-#12`)

## Ordered Promotion Results (DB-Owners First, Then Non-DB-Owners)

| # | Repository | Role | `tst` SHA | Actions Run ID | Status | Key Verification |
|---:|---|---|---|---|---|---|
| 1 | `Hdjrz1/employeeactscollegeseduph` | `db_owner` (`actscolleges_test`) | `fe5b056` | `52986775645` | `success` | Gate 2 + MySQL 8.0 double-migrate + pre-sync DB/code backups + `scripts/migrate.php` + rsync + HTTP 200 + ZAP DAST |
| 2 | `Hdjrz1/libraryactscollegeseduph` | `db_owner` (`actscolleges_library_test`) | `1529c70` | `52986798090` | `success` | Gate 2 + MySQL 8.0 double-migrate + pre-sync DB/code backups + `scripts/migrate.php` + rsync + HTTP 200 + ZAP DAST |
| 3 | `Hdjrz1/student-actscollegeseduph` | `non_db_owner` | `1e6c941` | `52988010836` | `success` | Gate 2 + code backup + rsync + HTTP 200 + ZAP DAST |
| 4 | `Hdjrz1/parent-actscollegeseduph` | `non_db_owner` | `288210f` | `52988005721` | `success` | Gate 2 + code backup + rsync + HTTP 200 + ZAP DAST |
| 5 | `Hdjrz1/admissionactscollegeseduph` | `non_db_owner` | `a490f44` | `52988027016` | `success` | Gate 2 + code backup + rsync + HTTP 200 + ZAP DAST |
| 6 | `Hdjrz1/actscollegeseduph` | `non_db_owner` | `c6b168b` | `52988012898` | `success` | Gate 2 + code backup + rsync + HTTP 200 + ZAP DAST |
| 7 | `Hdjrz1/careersactcollegeseduph` | `non_db_owner` | `1446d2d` | `52988033529` | `success` | Gate 2 + code backup + rsync + HTTP 200 + ZAP DAST |

## Pre-Cutover Fixes Landed During Phase 2
- Removed hardcoded `CREATE DATABASE / USE actscolleges_dev` and `schema_migrations` DDL from `employee/database/migrations/000_baseline.sql`; guarded `179_scrum555_reconcile_shared_table_drift.sql` with `INFORMATION_SCHEMA.TABLES` checks.
- Fixed MySQL 8.0 zero-date defaults in `library/database/migrations/000_baseline.sql`, untracked legacy `.env`, and resolved all active Semgrep SAST findings (incl. SQLi in `api/admin/books/get-book.php` and path traversal in `update-*-image.php`).
- Added PDO rowset draining (`HY000/2014`) and populated-DB auto-baseline guard to `scripts/migrate.php` (never executing `DROP TABLE` from `000_baseline.sql` on existing DBs).
- Synced `scripts/migrate.php` and `database/migrations/` before pre-sync `migrate_cmd` in `reusable-deploy-vps.yml@v1`.
- Configured explicit `JIRA_BASE_URL`, `JIRA_EMAIL`, and `JIRA_API_TOKEN` secrets across all 7 portal repositories and workflows for Gate 2 `verify-release-pr`.

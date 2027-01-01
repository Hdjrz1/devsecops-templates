# SCRUM-517 Pre-Cutover Drill & Rollback Verification Log

- **Story:** `SCRUM-517` — Pre-Cutover MySQL Snapshot, Migration Dry-Run, Maintenance 503 & `templates/rollback.sh` Restore Drill
- **Branch:** `feature/SCRUM-517-cutover-rollback-drill` (`devsecops-templates`)
- **Timestamp:** `2027-01-01 23:12 +08:00` (`Asia/Manila`)
- **Canonical Campuses:** `Main`, `Annex A`, `Annex B`

## 1. Automated Contract & Self-Test Verification
Command:
```bash
php -l templates/maintenance_503.php scripts/cutover_drill.php
bash -n templates/maintenance_toggle.sh templates/rollback.sh
php scripts/cutover_drill.php --self-test
```
Result:
- `maintenance_503_html`: PASS — HTTP 503 + `Retry-After=180` + branded ACTS Colleges notice (`Main, Annex A, and Annex B`).
- `maintenance_503_json`: PASS — API HTTP 503 JSON + `Retry-After=120`.
- `maintenance_toggle_script`: PASS — Atomic `.maintenance` toggle `on`/`status`/`off` idempotency verified in isolated temp directory.
- `rollback_script_security`: PASS — `templates/rollback.sh` enforces `--dry-run`, `tar -tzf` / `gzip -t` archive integrity checks, `chmod 600` temp `--defaults-extra-file` (`trap EXIT`), zero CLI `DB_PASS`, and `opcache_reset()`.
- `deploy_workflow_backup_contract`: PASS — `reusable-deploy-vps.yml` creates `code_*.tar.gz` and `db_*.sql.gz` backups with `chmod 600` `--defaults-extra-file` and OPcache reset.
- `portal_and_campus_matrix`: PASS — 7 portals, 3 canonical campuses, 4 baseline seed groups (PSGC 3Q 2026, campuses, fees, bootstrap accounts).
- `mock_smoke_pass` & `mock_smoke_500_guard`: PASS — 7/7 HTTP 200 pass & HTTP 500 fail guard verified.

## 2. Live Test (`tst`) Multi-Portal Smoke Check
Command:
```bash
php scripts/cutover_drill.php --smoke --manifest=docs/releases/sprint-4-manifest.json
```
Observed Live Results (Zero HTTP 500s across all 7 portals):
- `admission` (`https://tst.admission.actscolleges.edu.ph/api/health.php`): **HTTP 200 (`ok=true`)**
- `employee` (`https://tst.employee.actscolleges.edu.ph/api/health.php`): **HTTP 200 (`ok=true`)**
- `parent` (`https://tst.parent.actscolleges.edu.ph/api/health.php`): **HTTP 200 (`ok=true`)**
- `student` (`https://tst.student.actscolleges.edu.ph/api/health.php`): **HTTP 200 (`ok=true`)**
- `library` (`https://tst.library.actscolleges.edu.ph/api/health.php`): **HTTP 200 (`ok=true`)**
- `public` (`https://tst.actscolleges.edu.ph/api/health.php`): **HTTP 200 (`ok=true`)**
- `careers` (`https://tst.careers.actscolleges.edu.ph/api/careers/jobs.php`): **HTTP 404** (zero HTTP 500; endpoint route pending careers portal deployment alignment on `tst`).

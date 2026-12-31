# Sprint 4 Gate 3 Pre-Flight Smoke & OWASP ZAP DAST Verification (`SCRUM-433`)

- **Verified At (Asia/Manila):** `2026-12-31 23:20 +08:00`
- **Target Environment:** `tst` (`actscolleges_test`, `actscolleges_library_test`)
- **Zero-Leak Public Probe Check:** Confirmed all 6 PHP `/api/health.php` endpoints return strictly `{ok, status, checks}` without `X-Regression-Probe-Token` (zero secrets, zero `git_sha` leakage).

## Live `tst` Portal Health, SHA Parity & OWASP ZAP Baseline DAST Matrix

| # | Portal | Live URL | HTTP | Expected `tst` SHA | `/release-meta.json` | Security Headers | ZAP Baseline DAST (`FAIL-NEW / WARN-NEW / PASS`) |
|---:|---|---|---:|---|---|---|---|
| 1 | `employee` (`db_owner`) | `https://tst.employee.actscolleges.edu.ph/api/health.php` | `200` | `fe5b056` | `fe5b056` (`tst`) — **MATCH** | `nosniff`, `SAMEORIGIN` | `0 / 9 / 59` (Run `52986775645`) |
| 2 | `library` (`db_owner`) | `https://tst.library.actscolleges.edu.ph/api/health.php` | `200` | `1529c70` | `1529c70` (`tst`) — **MATCH** | `nosniff`, `SAMEORIGIN` | `0 / 9 / 59` (Run `52986798090`) |
| 3 | `student` | `https://tst.student.actscolleges.edu.ph/api/health.php` | `200` | `1e6c941` | `1e6c941` (`tst`) — **MATCH** | `nosniff`, `SAMEORIGIN` | `0 / 10 / 58` (Run `52988010836`) |
| 4 | `parent` | `https://tst.parent.actscolleges.edu.ph/api/health.php` | `200` | `288210f` | `288210f` (`tst`) — **MATCH** | `nosniff`, `SAMEORIGIN` | `0 / 9 / 59` (Run `52988005721`) |
| 5 | `admission` | `https://tst.admission.actscolleges.edu.ph/api/health.php` | `200` | `a490f44` | `a490f44` (`tst`) — **MATCH** | `nosniff`, `SAMEORIGIN` | `0 / 10 / 58` (Run `52988027016`) |
| 6 | `public` | `https://tst.actscolleges.edu.ph/api/health.php` | `200` | `c6b168b` | `c6b168b` (`tst`) — **MATCH** | `nosniff`, `SAMEORIGIN` | `0 / 11 / 57` (Run `52988012898`) |
| 7 | `careers` | `https://tst.careers.actscolleges.edu.ph/` | `200` | `1446d2d` | `1446d2d` (`tst`) — **MATCH** | Static Nginx + `/release-meta.json` | `0 / 10 / 58` (Run `52988033529`) |

## Rollback & Migration Readiness Confirmation
- Pre-migration & pre-sync backups verified in KVM 8 deployment logs:
  - `employee`: `code_20261231_230646.tar.gz` + `db_20261231_230646.sql.gz` (`actscolleges_test`)
  - `library`: `code_20261231_230513.tar.gz` + `db_20261231_230513.sql.gz` (`actscolleges_library_test`)
- `scripts/preflight_tst_smoke.php --self-test` PASS (all 5 Gate-3 categories + careers + rfid + cookie flags).
- `templates/api/health_probe_ext.php --self-test` PASS (prod suppression + `hash_equals` token guard + `.baseline-cutoff` support).
- **Note for `SCRUM-766` / `SCRUM-767`:** Authenticated `X-Regression-Probe-Token` + `QA-*` login probe requires `REGRESSION_PROBE_TOKEN` in `~/secrets/<app>/.env.tst` on KVM 8 (not stored on local workstation).

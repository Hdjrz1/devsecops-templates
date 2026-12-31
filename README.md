# devsecops-templates

Centralized, **public, zero-secret** reusable GitHub Actions workflows for ACTS Colleges repositories (`Hdjrz1/*`).

> **Zero-Secret Policy:** Never commit credentials, tokens, private keys, `.env` files, or internal server hostnames to this repository.

## Reusable Workflows (`@v1`)

### CI Security & Quality Gates (`reusable-ci-security.yml`)

Runs least-privilege (`contents: read`, `security-events: write`) DevSecOps gates on every PR: tracked-`.env` blocker, pinned OSS Gitleaks `v8.21.2`, Semgrep SAST (`p/owasp-top-ten`), stack SCA (`composer audit` / `npm audit` / `pip-audit` / `flutter analyze`), Trivy fs (`CRITICAL,HIGH`), Checkov IaC/GitHub Actions scan, PHP/JS-ESM/Python syntax linting, `.agents/skills/*/SKILL.md` frontmatter validation, DB-free `.github/ci-test-manifest.txt` unit tests (`DB_PORT=65530`), Gate-2 `tst` PR verification (`scripts/jira_dev_gate.php`), and optional SQL Safety Lint + ephemeral MySQL 8.0 double-migrate idempotency checks (Single-Owner DB repos only).

```yaml
permissions:
  contents: read
  security-events: write

jobs:
  ci-security:
    uses: Hdjrz1/devsecops-templates/.github/workflows/reusable-ci-security.yml@v1
    with:
      stack: php
      php_version: '8.2'
      run_tests: true
      validate_skills: true
      run_iac_scan: true
      run_db_migration_test: false # true ONLY on Single-Owner DB repos (employee, library)
```

### Weekly Security & Dependency Audit

Runs Trivy filesystem CVE scanning (`CRITICAL,HIGH`) and conditional stack dependency audits (`composer audit`, `npm audit`, `pip-audit`) with least-privilege permissions (`contents: read`, `security-events: write`).

```yaml
name: Weekly Security Audit

on:
  schedule:
    - cron: '0 2 * * 1'
  workflow_dispatch:

permissions:
  contents: read
  actions: read
  security-events: write

jobs:
  audit:
    uses: Hdjrz1/devsecops-templates/.github/workflows/reusable-weekly-audit.yml@v1
```

### Jira Cloud REST v3 Sync (`reusable-jira-sync.yml`)

Runs `scripts/jira_sync.php` (native PHP 8+ cURL, zero dependencies, fail-open `continue-on-error: true`) to sync PR/deploy status, post `Asia/Manila` ADF comments, and upsert idempotent `cicd:<repo>:<env>` Remote Links at `$0` Jira Automation quota without regressing `In Review` / `UAT Test` tickets on `deploy_dev`.

```yaml
jobs:
  jira-sync:
    uses: Hdjrz1/devsecops-templates/.github/workflows/reusable-jira-sync.yml@v1
    with:
      event_context: deploy_dev
      message_url: ${{ github.server_url }}/${{ github.repository }}/actions/runs/${{ github.run_id }}
      pr_title: ${{ github.event.head_commit.message }}
      head_ref: ${{ github.ref_name }}
    secrets:
      JIRA_BASE_URL: ${{ secrets.JIRA_BASE_URL }}
      JIRA_EMAIL: ${{ secrets.JIRA_EMAIL }}
      JIRA_API_TOKEN: ${{ secrets.JIRA_API_TOKEN }}
```

Run offline self-test locally:

```bash
php scripts/jira_sync.php --self-test
```

### VPS Deploy (`reusable-deploy-vps.yml`)

Deploys to Hostinger KVM 8 with strict `environment` enforcement, `chmod 600` `~/secrets/<app_name>/.env.<short_env>` verification, pre-migration/pre-sync `code_*.tar.gz` + optional `mysqldump` `db_*.sql.gz` backups (via `chmod 600` temp `--defaults-extra-file`), pre-rsync `migrate_cmd`, `rsync --delete`, non-secret `${DEPLOY_PATH}/release-meta.json`, OPcache reset, HTTP `200` health + security-header check (printing `rollback.sh` on failure), and OWASP ZAP Baseline DAST on `test` when `run_dast: true`.

```yaml
jobs:
  deploy-dev:
    uses: Hdjrz1/devsecops-templates/.github/workflows/reusable-deploy-vps.yml@v1
    with:
      environment: development
      app_name: employee
      deploy_path: ${{ vars.DEPLOY_PATH_DEV }}
      health_url: https://dev.employee.actscolleges.edu.ph/api/health.php
      migrate_cmd: 'php scripts/migrate.php'
      enable_db_backup: true
      run_dast: false
    secrets:
      REMOTE_HOST: ${{ secrets.REMOTE_HOST }}
      REMOTE_PORT: ${{ secrets.REMOTE_PORT }}
      REMOTE_USER: ${{ secrets.REMOTE_USER }}
      SSH_PRIVATE_KEY: ${{ secrets.SSH_PRIVATE_KEY }}
```

## Central Repository Templates

- `docs/STANDARDIZATION.md` — canonical playbook covering 8-repo inventory, GitHub Environments, Single-Owner DB Expand/Contract rules, `[OPS-FACTORY]` gates, and developer workstation alignment.
- `templates/AGENTS.md` — compact repo-root agent guide pointing to synced local rules and skills.
- `templates/agents/rules/acts-delivery-gates.md` — `trigger: always_on` Jira constants and delivery gate halt guardrails.
- `templates/agents/skills/antigravity-jira-story-dev/SKILL.md` — Module-1 sprint delivery skill (`audit-sprint` Phase 0 / Gate 0).
- `scripts/jira_dev_gate.php` — centralized Jira delivery gate runner (`verify-release-pr`, `audit-sprint`, `start`, `plan`, `phase`, `verify-phases`, `sanitize`, `attach-proof`, `end-gate`, `--self-test`).
- `templates/scripts/jira_dev_gate.php` — thin forwarding stub synced into portal repos (resolves `ACTS_DEVSECOPS_TEMPLATES_DIR`, `.devsecops-templates/`, sibling checkout, or cached `@v1` raw GitHub fetch).
- `templates/githooks/pre-commit` — LF-safe Gate-1 receipt guard for `feature/SCRUM-###-*` branches (requires `.git/acts-gate/SCRUM-###.started`; `ACTS_SKIP_JIRA=1` bypass for `[SKIP-JIRA]` chores).
- `templates/migrate.php` — zero-dependency idempotent PDO migration runner for **Single-Owner DB repos only** (`employee`, `library`; `schema_migrations` with SHA-256 drift detection, multi-entry `.baseline-cutoff`, `--status`, `--mark-baseline`, `--dry-run`, `--self-test`).
- `scripts/sync_repo_standards.php` — dynamically and idempotently syncs `AGENTS.md`, `CONSTRAINTS.md`, `.github/PULL_REQUEST_TEMPLATE.md`, `.githooks/*` (LF, `chmod 0755`), `.agents/**` (preserving portal-local rules), and the thin `scripts/jira_dev_gate.php` stub (`php scripts/sync_repo_standards.php <repo_path> [--check]`).
- `templates/caller-pipeline.yml` — thin `.github/workflows/pipeline.yml` caller wiring CI security, VPS deploy, and Jira sync on `@v1`.
- `templates/rollback.sh` — Hostinger KVM 8 code + optional DB rollback script using `chmod 600` `--defaults-extra-file`.
- `templates/CONSTRAINTS.md` & `templates/scripts/jira_dev_gate.php` — synced institutional guardrails and Gate-2 `tst` release PR verifier.
- `templates/githooks/commit-msg` — auto-uppercases `scrum-###` and enforces `SCRUM-### [P1..P4|HOTFIX]: ...` (or `[SKIP-JIRA]`).
- `templates/PULL_REQUEST_TEMPLATE.md` — standard PR checklist with End-Gate proof and `Asia/Manila` (`+08:00`) timestamp fields.

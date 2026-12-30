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

## Central Repository Templates

- `templates/githooks/commit-msg` — auto-uppercases `scrum-###` and enforces `SCRUM-### [P1..P4|HOTFIX]: ...` (or `[SKIP-JIRA]`).
- `templates/PULL_REQUEST_TEMPLATE.md` — standard PR checklist with End-Gate proof and `Asia/Manila` (`+08:00`) timestamp fields.

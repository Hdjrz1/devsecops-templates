# devsecops-templates

Centralized, **public, zero-secret** reusable GitHub Actions workflows for ACTS Colleges repositories (`Hdjrz1/*`).

> **Zero-Secret Policy:** Never commit credentials, tokens, private keys, `.env` files, or internal server hostnames to this repository.

## Reusable Workflows (`@v1`)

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

# ACTS Colleges Repository — Agent Guide

Read these repo-local files before editing code:

- `CONSTRAINTS.md` — non-negotiable institutional guardrails
- `.agents/rules/acts-delivery-gates.md` — Jira constants & delivery gate halt rules (`always_on`)
- `.agents/skills/` — delivery workflows (e.g., `antigravity-jira-story-dev`)
- Playbook SSOT: `https://github.com/Hdjrz1/devsecops-templates/blob/main/docs/STANDARDIZATION.md`

Quick rules:

- Campuses: `Main`, `Annex A`, `Annex B` only; Timezone: `Asia/Manila` (`+08:00`).
- Zero tracked secrets (`.env`, private keys, tokens); secrets live on KVM 8 (`chmod 600`).
- Single-Owner DB migrations (`employee`, `library` only) via `scripts/migrate.php`.
- Pre-push syntax checks (`php -l`, `node --check`, `python3 -m py_compile`).
- Branch flow: `feature/SCRUM-###-*` -> `dev` -> `tst` -> `main`.

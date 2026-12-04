---
version: 1
run_mode: autonomous                    # or collaborative
answers_confirmed_at: 2026-09-21T14:11:05Z   # the confirmation
answers_source: questionnaire
answers_defaulted: [S2]
project: { purpose: project, name: acme-shop }
data: { mode: adapt }
---
## Steps
<!-- status values: pending | in-progress (+ progress note) | done | skipped (+ reason) | failed (+ where) -->
| step | status | note |
|---|---|---|
| wizard:interview | done | confirmed |
| project-ci-generator | done | |
| configure-codebase | done | |
| brand-project | skipped (no brand) | |
| configure-services | done | |
| define-stores | pending | (skipped if data.mode = leave) |
| project-data | pending | (strategy by data.mode) |
| cypress-migration | pending | |
| boot-and-verify | pending | |
| translate-content | skipped (localize.locales empty) | |

## Required follow-ups
<!-- Durable cross-step handoffs. -->
- define-stores: sweep the region token in .github/deploy/release.yml

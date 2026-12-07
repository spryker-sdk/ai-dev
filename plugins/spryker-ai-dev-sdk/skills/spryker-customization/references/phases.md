# Step 0b: the phase table

| Phase | Default | Reason a user might skip |
|---|---|---|
| Intake + plan | **always on** | (required) |
| Solution design (independent architect pass — Step 3a, gated on user approval) | **on for MVP — always proposed; the user turns it off if not needed. Off for PoC (still proposable).** Module count is not the test: a single-module feature can need it just as much (search/KV, identity, imports, or any design worth reviewing). | The user judges the design not worth a review pass for this change; they own the design themselves; accepted risk. A skip is logged in `run.log` with the reason and listed in the Step 8 Caveats — a skip is recorded as a decision. |
| Branch + edit | **always on** | (required) |
| Tests (write tests for non-trivial logic alongside the edit) | **on for MVP, off for PoC** | User will write tests later, or the feature isn't stable enough to test yet |
| Refresh (post-change console / composer commands via `spryker-refresher`) | **on** | User wants to inspect the diff first, run commands manually |
| Verification (per-AC via `spryker-verifier`) | **on** | User will verify manually, or AC list is too ambiguous to verify automatically |
| QA-thorough coverage (expand ACs into 5-bucket test plan via `spryker-qa-coverage` skill before verifier runs) | **on for MVP, off for PoC** | PoC verifies literal ACs only. MVP wants Happy + Negative + Authorization + Corner + Scale/NFR coverage. |
| Self-correction on red ACs (`spryker-issue-diagnoser` + retry) | **on if verification is on** | User wants to see red ACs and decide manually, no automatic retries |
| Cypress E2E coverage (fix/improve/add an E2E spec via the `cypress-tests` skill once all ACs are green) | **on for MVP, off for PoC** | PoC is throwaway; or the feature has no user-visible E2E surface (pure console/import/queue), or the user will cover E2E separately |
| Static validation (lint / phpcs / phpstan via the `static-validation` skill) | **on** | Catches style, architecture, and type errors automatically before commit. Skip only for very small / throwaway changes. |
| Code review (post-edit diff review via `spryker-code-reviewer`) | **off** | Opt-in. Adds a structured-review pass after edits — useful for MVP, optional for PoC. |
| Demo artifact capture (`spryker-screenshot-collector`) | **off** | Opt-in only on explicit request |
| Commit gate (user confirms before commit) | **always on** | (required — never auto-commits) |

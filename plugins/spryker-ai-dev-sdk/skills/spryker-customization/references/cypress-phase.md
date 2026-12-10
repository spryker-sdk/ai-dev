# Step 7a — Cypress E2E coverage: how to run the phase

Read this when Step 7a's gate conditions hold and the phase runs. The gate conditions live in SKILL.md Step 7a; this file is the execution detail and the verdict handling.

Invoke the **`cypress-tests`** skill (via the `Skill` tool — it's a skill, not a subagent) and work
from the green AC list plus the verifier's evidence (they are the ready-made scenarios the spec should
encode). Follow the skill's own workflow:

- **Decide fix vs improve vs add** against the existing suite first (the skill's Step 1 orientation):
  1. **Fix** — an existing spec covering the feature's flow went red because of this change → repair
     it against the new intended behavior (only if the change is intended; a spec red for an
     unintended reason is a red AC that belongs back in Step 7, not a spec to rewrite).
  2. **Improve** — an existing spec exercises the flow but asserts none of the new behavior →
     strengthen it to assert the concrete values the feature introduces.
  3. **Add** — no spec covers the flow → author a new one per the skill's conventions (page objects,
     dynamic/static fixture pair, typed fixtures, no selectors in the spec).
  4. **None needed** — the flow is genuinely outside the suite's scope → record that verdict with a
     one-line reason instead of forcing a spec.
- Run the result **targeted** (`npx cypress run --spec "<the spec>"`) and then the suite's quality
  gate (`npm run code:check`), per the skill's Step 3–4 checklist — including the re-run-green and
  no-flake (passed on attempt 1, not on a retry) checks.
- Bulk run output goes to `$BUILD_DIR/cypress-<n>.log`, and `run.log` gets the one-line verdict:
  `pass|fail|skipped(<reason>)` + the action taken (fix/improve/add/none) + the spec paths.
- **Track the spec/fixture/page-object files you touch** — they are part of the feature diff and go
  through Step 8's commit gate like every other edited file.

## Verdict handling

- **Green** (or a reasoned `none needed`/skip) → proceed to Step 7b.
- **Red because the feature is wrong** (the spec correctly asserts an AC and the running app doesn't
  deliver it) → that's a red AC that Step 6 missed: feed it into the Step 7 self-correct loop
  (diagnoser + attempt log), and note in `decisions.md` that the verifier's earlier green contradicts
  the spec — one of the two observations is wrong.
- **Red for test-authoring or environment reasons** (selector drift, fixture mistake, stack not up)
  → iterate on the test itself per the `cypress-tests` skill. If it can't get green, report the blocker in the Step 8 final report rather than deleting or weakening the spec — an
  assertion loosened until it passes no longer protects the behaviour.

## Gate and verdict (Step 7a)

Steps 6–7 proved every AC green in the running app; a **Cypress E2E spec** locks that user-visible
behavior in so the feature can't silently regress. Running it only after the self-correct loop has
converged (all ACs green, visual sign-offs done) means no spec-writing effort is wasted on an
implementation that is still changing.

**Gate it first** — run this step only when all of these hold; otherwise skip it and log the reason
in `run.log` (a skip is logged as a decision):

- The Cypress E2E phase is on (per Step 0b).
- The feature is user-visible on an E2E surface (storefront / Back Office / Merchant Portal / Glue
  API). A pure console/import/queue-level feature has nothing for an E2E spec to assert.
- The project's Cypress suite exists — the `cypress-tests` skill's own Step 0 locates `<e2e-dir>`;
  no suite found ⇒ skip.

**Hard gate — when the gate conditions above hold, read [references/cypress-phase.md](references/cypress-phase.md) now, before invoking anything.** It carries the execution detail: the fix / improve / add / none-needed decision against the existing suite, the targeted run + quality-gate commands, the `$BUILD_DIR/cypress-<n>.log` logging shape, and the rule that touched spec/fixture/page-object files join the Step 8 commit gate like every other edit.

**Verdict handling** (in full in the same reference): green → Step 7b; red because the feature is wrong → a red AC for the Step 7 loop; red for authoring or environment reasons → fix the test, and report a blocker honestly rather than weakening the spec.

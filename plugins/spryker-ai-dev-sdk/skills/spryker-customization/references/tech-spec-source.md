# Tech spec source (Step 0c, MVP only)

**Tech spec source (MVP only; skip for PoC and the demo preset).** A tech spec is the team-reviewed technical design of the feature, made with the `technical-specification` skill. Look for one: the user names a path, or a `*-tech-spec.md` for this ticket exists (default folder `resources/plan/tech-spec/`).

- **A tech spec is present:** ask the user to confirm it — (a) *Use this tech spec* (recommended), (b) *Update it* with the `technical-specification` skill.
- **No tech spec is present:** ask — (a) *Proceed without a tech spec* (recommended; Step 3a still designs the feature), (b) *Create a tech spec first* with the `technical-specification` skill, for a design that the team reviews before the build.

When the user chooses to create or update a tech spec, hand off to the `technical-specification` skill and **resume at Step 0d** once the user approves the spec. Record the tech spec path (or "none") in `decisions.md`. An approved tech spec is a design input: Step 3 and Step 3a build on it and do not contradict it silently.

For a user new to the suite: the full feature path is `product-requirement-document` → optionally `technical-specification` → **this skill** (plan → build → verify → commit gate) → optionally deeper QA via `spryker-qa-coverage` and E2E via `cypress-tests` (both already wired in as phases here). The PRD and tech spec skills are the only upstream stops — everything after them is driven from this workflow.

# Delegation cheatsheets — subagents and skills

## Subagent delegation cheatsheet

All of these ship as agent definitions — in the plugin's `agents/` directory, or in the harness's project agents folder on a setup install. Delegate to one with your harness's subagent tool, the same mechanism behind a custom agent or agent type, naming the agent below. They are agents, not skills: never invoke one the way you invoke a skill.

**Agent names carry the plugin prefix on a plugin install, and the separator differs by harness.**
Claude Code registers `spryker-ai-dev-sdk:spryker-verifier`; GitHub Copilot registers
`spryker-ai-dev-sdk/spryker-verifier`. Either one rejects an unregistered bare name with an error
that lists the valid names. The bare names in this document are shorthand: try the bare name only
on a setup install; if it does not resolve, retry with your harness's prefixed form before
reporting a step blocked.

| Subagent | When to invoke |
|---|---|
| `spryker-feature-expert` | Before planning — *"how does this feature work?"*, *"how is X configured in this project?"*, *"what's the extension point for Y?"*. At most 2 in parallel by default, one per application layer group (storefront; Zed and Back Office); a third only when the story names a separate area. |
| *(architect pass)* | Step 3a when the Solution-design phase is on — a **fresh general-purpose subagent** that reads [solution-design.md](solution-design.md) itself. Never a fork and never the implementing context. |
| *(late-phase worker)* | Tests (Step 6), Cypress E2E (Step 7a), static validation (Step 7b) — a **fresh general-purpose subagent** per phase that loads `codecept-functional`, `cypress-tests` or `static-validation` with the brief in SKILL.md "Late phases", and returns only the result lines. |
| `spryker-verifier` | After refresh — per-AC verification; browser-driving cases one at a time, browser-free cases (API, DB, console) may run together. |
| `spryker-issue-diagnoser` | When verifier returns red or refresher fails — diagnose root cause before retrying. |
| `spryker-data-seeder` | When a verification needs test data that doesn't yet exist. |
| `spryker-code-reviewer` | Step 7b and the final diff review before the commit gate, when the code-review phase is on. |
| `spryker-screenshot-collector` | Step 7c (before commit) when the screenshots phase is on — capture demo artifacts so they're part of the final report the user reviews before deciding to commit. |

## Weigh a verifier FAIL / BLOCKED

**Weigh a verifier FAIL / BLOCKED before acting on it.** Browser-driven agents fail for browser reasons — inherited tabs, cert interstitials, unbound JS — so a red verdict is a hypothesis, not a diagnosis. Before dispatching the diagnoser: (1) **act on the agent's own caveats first** — the verifier writes them at the top of `.ai-dev/verifier-report.md`; a flagged stale tab or skipped login means re-run it clean, not investigate; (2) **spend one first-party query on the same claim** — the table the action would have written (`spy_sales_order` for "place order", `spy_quote` for "add to cart"), or the log line the exception would have hit — via the read-only `executeDatabaseQuery` route, per the DB rule below. A verdict that contradicts persisted state is an agent problem, not a product defect. For example, "Add to basket produces zero effect — BLOCKED" next to a completed order in `spy_sales_order`, with an inherited-tab caveat in the report, is a browser problem.

## Skill delegation cheatsheet

These are **skills** (loaded into the main session), not subagents. `codecept-functional`, `cypress-tests` and `static-validation` are not in this table: the late-phase worker loads them, never the main session. Invoke each by its slash command (`/spryker-refresher`, or `/spryker-ai-dev-sdk:spryker-refresher` on a plugin install) — never hand one to the subagent tool.

| Skill | When to invoke |
|---|---|
| `find-existing-capability` | Step 3, before the solution design - when the work adds a new capability rather than changing an existing one. Searches the Spryker capability map and returns a reuse verdict (extend / install / build the gap / build new). Report-only. |
| `spryker-feature-install` | Step 3 - when the reuse gate says a shipped feature is `not_installed` or `partially_installed` and the user agrees to install it, before any custom code. Installs the feature per its official guide. |
| `product-requirement-document` | Step 0c — when the user has no PRD (or wants to create/refresh one) before intake. Creates the business-facing PRD that Step 1 reads. |
| `technical-specification` | Step 0c (MVP only) — when the user wants to create or update a tech spec before the build. The approved tech spec is a design input for Step 3 and Step 3a. |
| `spryker-refresher` | Step 5 — post-change commands (composer dumpautoload, codegen, schema, cache clears, frontend builds, cache warmups). Mandatory; the orchestrator must not run `docker/sdk console` / `docker/sdk cli composer` inline during Step 5. |
| `spryker-qa-coverage` | Step 6 (when the QA-thorough phase is on) — expand the AC list + scale envelope into a 5-bucket test plan before invoking the verifier. |
| `ai-runtime-debugging` | When you need to see runtime values that aren't surfacing in logs / DB / browser state — during Step 4 build or Step 7 self-correct. Teaches the `[AI-DEBUG]` tagged-log pattern and optional XDebug step-debug. Always paired with a cleanup pass in Step 7b. |
| `yves-atomic-frontend` | Step 4 — before the first write to any `.scss` / `.ts` / atomic-component file under `Theme/default/components/`. |
| `yves-twig-integration` | Step 4 - when the work relies on a core widget or component that the storefront does not render, or after `spryker-feature-install`: suggests where the vendor templates place it in templates the project overrides, and places the picked ones in the project's design. |

## Browser stays with the agents

- **Do not drive the browser from the main loop.** Verification UI work belongs to `spryker-verifier`; demo capture belongs to `spryker-screenshot-collector`. When a screenshot or verification result looks wrong, the answer is to **re-invoke the agent with sharper instructions** — never to load browser-automation tools into the main session and *"just check it yourself"*. Self-correction signal: if you're about to pull in any of the tools listed in the `spryker-runtime` skill's Browser tool map from the main loop, **stop** — that is main-loop bleed. The agents own the browser; the orchestrator delegates. This rule applies equally to *"just one quick screenshot to verify the agent's output"* — that quick check is still the agent's job.

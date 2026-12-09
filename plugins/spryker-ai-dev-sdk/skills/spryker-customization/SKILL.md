---
name: spryker-customization
description: "Builds a change to shop behaviour (PHP plugins, config, modules, checkout logic) from a PRD or criteria, from intake to commit. Use for 'build this', 'implement this' or a PoC or MVP."
---

# Spryker Customization Workflow

Take a PRD or acceptance criteria and walk it to a committed branch. Delegate focused work to the agents named below with your harness's subagent tool (see the "Subagent delegation cheatsheet" at the end of this document), and invoke a skill with its slash command (`/spryker-refresher`, or `/spryker-ai-dev-sdk:spryker-refresher` on a plugin install). User-facing interactions are limited to the consolidated planning gate and the commit gate.

## Intake rule — state the class of the work before accepting it (runs before Step 0)

**Before anything else, say in one line what class the request is — setup, data, design or customization — and whether the platform already does it.** This skill owns **customization only**: changing how the shop behaves. `../demo-intake/references/work-classes.md` is the authority for the classes, their file scopes and their owners.

**Read `../project-starter-wizard/references/autonomous-runs.md` before the first autonomous turn** — how a stop is judged, what a denied sub-agent call means for the task, what every sub-agent prompt must carry, and what "done" requires.

When the request is not customization, or spans classes, read [references/intake-rule.md](references/intake-rule.md) before the first edit.

## Run logging — the contract

Every run keeps a written trail in `$BUILD_DIR` = `$(pwd)/.ai-dev/spryker-customization/<feature-slug>/`, so the commit gate is judged on evidence rather than memory and a resumed run can re-orient. Three files: `run.log` (append-only timeline, one line per step boundary), `decisions.md` (rationale per fork + an OPEN QUESTIONS / RISKS section that feeds the Step 8 Caveats), `<stage>-<n>.log` (bulk subagent/gate output — never into `run.log` or your context). Three fixed rules: **never log a step green that wasn't**, **log every self-correct iteration, not just the exit**, and **bulk output goes to a file**.

**Locations.** `<RUN-LOG>` is `<skill-dir>/scripts/run-log.php` and `<DEBUG-CLEANUP>` is `<skill-dir>/../ai-runtime-debugging/scripts/ai-debug-cleanup.php`, where `<skill-dir>` is the path reported as `Base directory for this skill:` when this skill loaded. Substitute both inline as literal paths; never set a shell variable and never `cd`. Run the scripts from the project root. Each script prints its flags, output and exit codes with `--help`.

**Write `run.log` and `decisions.md` only with `php <RUN-LOG>`** (run `spryker-customization/<feature-slug>`): it creates the folder, adds the timestamp and keeps the line format. Read the files with the file read tool.

**Hard gate — before creating `$BUILD_DIR` at the end of Step 0, read [references/run-logging.md](references/run-logging.md) now.** It carries the `run-log.php` call for each event, the full what-to-log list, and the `decisions.md` rules (including recording overruled warnings with their predicted failure). Do not log from memory of this summary.

## Step 0: Setup decisions (quality bar + phases)

**Demo preset — when `demo-prep-wizard` invokes this skill for a row confirmed as "a small working version", read [references/demo-preset.md](references/demo-preset.md) before Step 0 and follow it in place of the Step 0 questions.**

Otherwise, before any planning, get two things from the user — together, in one round.

### 0a. Quality bar

- **PoC** — fast, throwaway. Hardcoded values OK. No tests. **The entry-point class absorbs the canonical chain** — for whatever domain (cart calculator plugin, BO controller, GLUE resource, storefront widget, OMS condition, etc.), put the logic directly in the entry-point class. No supporting classes (Calculator, Saver, Remover, Mapper, Adapter, FormHandler, etc. — names vary by domain) when the entry-point can do the job. No interfaces for single-implementation classes. Target: 1–2 PHP classes per feature.
- **MVP** — canonical Spryker patterns. Use the framework's plugin chains, factory expanders, project-layer transfer XML. **No hardcoded values** — config or DI. Locale completeness for all configured stores. ACL coverage for admin-touching features. The diff should survive a senior code review. (Tests are a separate skippable phase — see 0b below.)

**Visual quality applies to both bars — a feature is not done if it cannot be demoed.** "PoC" describes code complexity (minimum files, hardcoded values), not visual polish. **Every new UI element — badge, label, button, form field, banner, widget, table column, indicator — must visually fit the existing shop design.** A line of plain unstyled text on a styled Spryker page does not pass as a PoC, even when it compiles. Concretely:

When the feature adds or changes a visible UI element, read [references/ui-fit.md](references/ui-fit.md) § Visual fit (Step 0a) before the plan.

Infer from the user's wording when possible (*"PoC" / "demo" / "throwaway"* → PoC; *"production" / "real project" / "MVP"* → MVP). When ambiguous, ask.

### 0b. Phases to run

The workflow has these phases. **Show the user the list, mark each on/off with sensible defaults, and ask them to confirm or override before proceeding.** Always-on phases cannot be skipped; everything else can.

Read [references/phases.md](references/phases.md) for the phase table with its defaults, and show that table.

Present this as a checklist to the user. Confirm their choices before moving to Step 1. **Whatever phases are off, do not invoke their subagents** — skip those steps entirely in the workflow below.

Once the quality bar and phase list are confirmed, **create `$BUILD_DIR` with `php <RUN-LOG> init spryker-customization/<feature-slug> --title "<title>"`** — reading [references/run-logging.md](references/run-logging.md) first, per the hard gate in "Run logging" above. It writes `run.log`, and `decisions.md` with its `title:` / `status: in-progress` header. Record the quality bar with `decision` and the phase list with `php <RUN-LOG> phases <run> --on <list> --off <list>` as the first entries. Everything from here on appends to them.

## Step 0c: PRD source — confirm before intake

Intake (Step 1) needs a PRD or acceptance criteria to read. Before assuming one, resolve where it comes from. Branch on whether a PRD is already in context:

When a PRD is present in context, read [references/prd-source.md](references/prd-source.md) § A PRD is present; when none is present, read § No PRD is present. Ask its question before Step 1.

When the user chooses to create or refresh a PRD, hand off to the `product-requirement-document` skill and come back to the tech spec source below once it returns. Only after the PRD source is settled do you proceed to the tech spec source, then Step 0d and Intake — the scale envelope is never skipped on the PRD-creation path.

**Tech spec source (MVP only; skip for PoC and the demo preset):** read [references/tech-spec-source.md](references/tech-spec-source.md) before Step 0d.

## Step 0d: Project reality intake — the scale envelope

**MVP bar:** read [references/scale-envelope.md](references/scale-envelope.md) before Step 1 and emit the scale envelope block it defines.

**PoC bar:** one line — `Scale envelope: PoC — demo scale accepted (caveat)` — and the Step 8 Caveats section repeats it. Do not ask volume questions for a PoC.

## Step 1: Intake

Read the PRD / acceptance criteria. **Restate them as a numbered AC checklist**, flagging:

- Ambiguities
- Missing info
- Anything that conflicts with the chosen quality bar (e.g. user picked PoC but ACs require full locale coverage)

**Wait for user confirmation** of the AC checklist before any branching or editing.

### Demo-intake micro-step — short requests that name a UI symptom

A short ask ("hide this label") still gets a one-line intake before any edit — **who** (store / locale / actor), **where** (page and viewport), **what must be true after** — and one judgement: **is the stated fix the goal, or a symptom of one?** Implement a mechanism the person names (or ask exactly one question), keep their proposed data shape unless it cannot work, and read a supplied reference's structure before its content. Full procedure and examples: **[references/ui-symptom-intake.md](references/ui-symptom-intake.md)** — read it before the first edit on a short request.

## Step 2: Branch

- Confirm `git status` is clean. If not, ask before proceeding.
- Create `ai-customize/<slug>` from current `HEAD` (not master — the user may be mid-prep on another branch).
- Slug short and intent-conveying.

## Step 3: Plan

**Reuse gate** — when the work adds a new capability rather than changing an existing one, read [references/reuse-gate.md](references/reuse-gate.md) before the solution design.

**Before planning, always invoke `spryker-feature-expert`** for every Spryker domain the PRD touches. The division of labour is **discovery vs confirmation**:

- **Discovery is the expert's, never yours.** *Which* mechanism, *which* extension point, *how does feature X work*, *which fields does this transfer have*, *which modules exist* — sweeping questions where the expert's synthesis beats raw grepping (`getTransferStructureByName`, `getInterfaceMethodsByNamespace`, `getSprykerModules`, docs). If the expert's first answer isn't enough, ask a more specific follow-up — don't fall back to exploratory grep of `vendor/spryker/`.
- **Confirmation is yours, inline.** The exact spelling, signature, or stack position of a **symbol you can already name** (a method's parameter order, a plugin's position between two named neighbours, whether one named plugin is in one named stack) is one `Grep`/`Read` and a few seconds — dispatching an agent for it wastes minutes and tens of thousands of tokens. Allowed, with one standing requirement: **anything load-bearing gets stated with its `file:line`.** When a confirmation grep turns into exploration, it has become discovery: stop and ask the expert.

If the PRD touches multiple domains, **issue the feature-expert calls in parallel** — one subagent call per domain, all in a single message.

When a follow-up expert answer contradicts an earlier one, read [references/settled-facts.md](references/settled-facts.md) § Contradicting expert answers before you accept either.

**Settled reference facts** — when the work touches CMS block content or visibility per store, removes the marketplace from a demoshop, or a permission gate blocks a persona, read [references/settled-facts.md](references/settled-facts.md) before the plan.

Build the plan from the expert findings. For each AC, the plan covers:

- **Files to edit** — project layer only — under the project's namespace directories in `src/`, never `vendor/`. **If the project has a custom namespace, every file you create or edit goes there** — overrides and new code alike. Find it via `composer.json` `autoload.psr-4`; it is the one registered ahead of `Pyz` in `KernelConstants::PROJECT_NAMESPACES` (`config/Shared/config_default.php`), so its class always wins. Two cases, both landing in `src/<Ns>/…`:
  - **Custom namespace** (a namespace registered ahead of `Pyz`) → read [references/plan-files.md](references/plan-files.md) § Custom namespace before the file list.
  - (Single-namespace / `Pyz`-only projects: `src/Pyz` **is** the project layer — edit it directly.)
  - **Inserting a plugin at a fixed position in a parent's flat literal array** → read [references/plan-files.md](references/plan-files.md) § Plugin stack position.
- **Growth characteristic** for every new table / index field / KV entry — its row-count formula stated against the Step 0d scale envelope (`rows ≈ products` vs `rows ≈ products × business units`). A formula that **multiplies two envelope dimensions** is rejected or explicitly justified at the gate — never silently accepted. This line catches a demo-scale design before any file exists.
- **Post-change commands** required — delegated to `spryker-refresher`.
- **Verification approach** — UI / API / DB / console (what `spryker-verifier` will exercise).

### Namespace resolution (mandatory in every run — emit it before the file list)

**Before listing a single file**, emit this block. The block makes the rule produce output, so it cannot be skipped silently.

```
## Namespace resolution

PROJECT_NAMESPACES = ['<Ns>', 'Pyz']   (config/Shared/config_default.php)
Target for ALL new/edited project files: src/<Ns>/
Evidence: grep 'extends' src/<Ns>/** -> <n>/<m> are <Ns>\X extends Pyz\X
```

Run `php <skill-dir>/scripts/project-facts.php namespace` and use its block (exit 1: no list, target `Pyz`). Then **every path in the file list below must sit under that target**; a `src/Pyz/…` entry is a contradiction you must justify explicitly or fix. If the project has one namespace, say so in the block and move on.

### Code-convention resolution (mandatory for MVP — emit before the file list)

For MVP, read [references/mvp-plan.md](references/mvp-plan.md) § Code-convention resolution and emit its `Convention:` line before the file list.

### If PoC: PoC collapse mapping (mandatory)

For PoC, read [references/poc-collapse.md](references/poc-collapse.md) and emit its collapse mapping before the file list.

### If MVP: preserve the canonical pattern — floor and ceiling

For MVP, read [references/mvp-plan.md](references/mvp-plan.md) § Floor and ceiling before the file list.

### Step 3a: Solution design — independent architect pass (if the phase is on)

When the Solution-design phase is on (Step 0b), read [references/solution-design-phase.md](references/solution-design-phase.md) § When the phase is on before the plan gate.

When the phase is off, read [references/solution-design-phase.md](references/solution-design-phase.md) § When the phase is off and add its items to the consolidated questions below.

### PRD refinement (look at the PRD again, post-research)

The intake step (Step 1) caught **obvious** ambiguity in the PRD. Now that `spryker-feature-expert` has returned, look at the PRD again with that knowledge — research often surfaces issues that weren't visible on first read:

Read [references/prd-refinement.md](references/prd-refinement.md) for the five kinds of item to look for.

Surface these as **PRD refinement items** in the consolidated questions below. Don't pick the answer yourself; the user owns the PRD.

### Consolidate all questions into the plan (one round of clarification, not many)

Before showing the plan to the user, walk the rest of the workflow in your head and list **every question that will come up later** — gather them now so the user answers in one round, not piecemeal during execution. Anticipate:

- **PRD refinement items** from above — research-informed clarifications.
- **Credentials** for each AC's verification step — which role / permission does the AC require? Trace the role-permission chain (see the verifier's user-selection rules) and identify which seeded user fits. If no seeded user fits, list this as a question to the user up front rather than discovering it mid-verification.
- **Test data** for each AC's verification step — which entities with which attributes? List what needs to exist before verification runs. If something isn't seeded, decide here whether you'll invoke `spryker-data-seeder` for it or ask the user to provide it.
- **AC ambiguity** caught in Step 1 — these should already be in the AC restate; re-surface any that need a decision before edits start.
- **Locale / store scope** — if the AC doesn't specify, ask up front rather than picking one and rediscovering.
- **Anything else** that would otherwise interrupt verification, refresh, or commit.

Present the plan + the consolidated question list together. The user answers once. From this point on, execution should run end-to-end without further interruption, **except the final commit gate at Step 8**.

### Scope changes from the user — restate the cost before accepting

When the user changes the scope mid-plan, read [references/scope-change.md](references/scope-change.md) before the plan is regenerated.

**Show the plan + questions to the user. Wait for one consolidated round of answers before editing.**

## Step 4: Edit

Apply changes per the chosen quality bar.

**Common rules (both bars):**

- **Project layer only** — under the project's namespace directories in `src/`. Never `vendor/`. Some installs also enforce this with a `PreToolUse` hook that blocks vendor writes, but the rule holds regardless — don't attempt a vendor edit even where no hook is configured.
- **Never add, remove, or edit any file inside generated directories** — `src/Generated/`, `src/Orm/`, and any `*/Generated/*` path. To change a transfer field or an entity, read [references/edit-rules.md](references/edit-rules.md) § Generated directories.
- **Track which files you edited** during this step — you'll need the list for refresh in step 5 and for the commit gate in step 8.
- **Do not do discovery research yourself.** If a question came up during editing that needs Spryker domain knowledge — which mechanism, which seam, how does X work — invoke `spryker-feature-expert` again rather than exploring `vendor/spryker/`. **Confirming a named symbol stays inline** (exact signature / spelling / stack position of something you can already name — one grep, cite the `file:line`), per Step 3's discovery-vs-confirmation split.
- **Do not manipulate CSV files.** If the change involves data, delegate to `spryker-data-seeder`.
- **Do not touch the database directly.** No raw SQL through any route; the DB is state Spryker manages.
- **Stuck on *"why is this code doing X at runtime"*** → read [references/edit-rules.md](references/edit-rules.md) § Runtime debugging.
- **New UI element or frontend file** — when the change adds a visible UI element, or edits a `.scss` / `.ts` / atomic-component file, `assets/Zed/**` or Zed `Presentation/**` Twig, read [references/ui-fit.md](references/ui-fit.md) § Frontend edits (Step 4) before the first edit.
- **No defensive comments.** Don't add inline comments or PHPDoc to justify what the code does, why a review flag was addressed, or what an identifier means — well-named identifiers and the PR description carry that information. Specifically forbidden: class-level docblocks (already covered above), multi-line inline comments, references to recent reviews / fixes / iterations (*"addressed CR feedback"*, *"fixes #123"*, *"after refactor"*, *"per static-validation"*), explanations of *"why this approach over the obvious one"*, and `// TODO` markers that exist only because the model wasn't sure what to do. If the *why* is non-obvious enough to need text, that's a signal the code needs restructuring, not commenting. Self-correction signal: if you're about to type the words *"because"*, *"to handle"*, *"workaround for"*, *"to satisfy"*, *"per review"*, or *"fixes"* inside a comment — **stop**, the comment shouldn't be there.
- **Identity, plugin construction, DI wiring** — when the change reads who the caller is, constructs a plugin, or edits a DependencyProvider, `ApplicationServices.php` or other DI/container wiring, read [references/edit-rules.md](references/edit-rules.md) § Identity, plugins and DI wiring before the edit.
- **Scope tripwire.** The approved plan carries a file-count estimate and this step tracks actual files touched. **Actuals exceeding the estimate by >50% → stop, report, re-plan at the gate** (demo preset: re-plan yourself and log it) — don't keep building (an estimate that triples after planning is closed surfaces only if someone counts). One `run.log` line per re-forecast.
- **Decide per file.** A decision reached for one awkward file does not carry over to files that **do not share that difficulty** — re-decide each of them. Only the awkward case gets the exception.
- **Told a rule was not followed, or about to emit a plan after a long research phase** → read [references/edit-rules.md](references/edit-rules.md) § Re-read the rule.
- **Workaround** — when the chosen extension point does not fit and the code would need a workaround, read [references/edit-rules.md](references/edit-rules.md) § Workaround before you write it.

**PoC quality bar:** minimum files, hardcoded values OK, skip plugin/expander indirection when a direct edit works, no tests, no locale completeness beyond default, no ACL ceremony beyond what an AC demands.

**MVP quality bar:** canonical extension mechanisms, config / DI (no hardcoded values), project-layer transfer XML (not vendor edits), full locale coverage, ACL where admin actions exist, tests for non-trivial business logic.

## Step 5: Post-change commands

**Invoke the `spryker-refresher` skill** by its slash command (`/spryker-refresher`, or `/spryker-ai-dev-sdk:spryker-refresher` on a plugin install — note: this is a skill, not an agent; never hand it to the subagent tool) and pass it the list of files you just edited. The skill is loaded into your context and you then execute its file-pattern → command mapping directly. **Do not improvise the command chain** — follow the skill's mapping table. The skill encodes the file-pattern → command mapping drawn from this project's install recipes (composer dumpautoload, codegen, schema, cache clears including the critical `cache:class-resolver:build` for project-layer overrides, frontend builds, cache warmups).

**Self-correction signal.** If you catch yourself about to run a `docker/sdk console <command>` directly during Step 5 — because *"it's just one command"* or *"I know what's needed"* — **stop**. Invoke the refresher with the file list. The refresher catches mandatory commands (notably `cache:class-resolver:build`) that an inlined command chain tends to miss.

If `spryker-refresher` returns a non-zero exit on any command, treat it like a red AC: invoke `spryker-issue-diagnoser` with the failure context before retrying.

When the verification phase is on, read [references/verification.md](references/verification.md) § Cache pre-warm (before Step 6) before Step 6.

## Step 6: Per-AC verification

### Step 6a: Frontend smoke check (always, if any Yves changes were made)

When any Yves file changed, read [references/verification.md](references/verification.md) § Step 6a: Frontend smoke check before any other verification or functional test.

### Step 6b: Per-case verification (the main pass)

**Read [references/verification.md](references/verification.md) before the first case.**

## Step 7: Self-correct red ACs (iterate until green or stuck)

The default disposition is **persistence**: the loop runs until every red AC (and every red test, if the tests phase is on) goes green, OR a stuck signal fires. Do **not** stop after a fixed number of retries — a retry count is not the exit condition.

**Read [references/self-correct-loop.md](references/self-correct-loop.md) before the first iteration** — it holds the attempt log, the per-iteration procedure, tests in the loop, and the escalation script.

## Step 7a: Cypress E2E coverage (if the phase is on — runs after Step 7's loop has converged)

When the Cypress E2E phase is on, read [references/cypress-phase.md](references/cypress-phase.md) § Gate and verdict (Step 7a) after Step 7's loop has converged.

## Step 7b: Cleanup + static validation + code review (final pre-commit pass)

Once the self-correction loop has finished (and Step 7a, when its phase is on) — the code is now
stable — run the final pre-commit pass. Run these on the **final** set of edited files, not an interim version. **This is the only step in the workflow where `static-validation` runs.**

**Instrumentation cleanup (always, if `ai-runtime-debugging` was used at any point in Step 4 or Step 7).** Strip every trace of debug instrumentation **before** static validation starts — otherwise phpstan or the reviewer will flag it. Run `php <DEBUG-CLEANUP>` (add `--base <the branch point>` when the branch has commits). It prints each `[AI-DEBUG]` line, `@group AITestCase` tag, `ai-debug.log` fallback write and debug-only `LoggerTrait` line in `src/` and `tests/` with `file:line`, then under TO CHECK each file with an added `LoggerTrait` that also logs without the tag, or `clean`; exit 0 clean, 1 hits or a file to check. It deletes nothing.

Any hit → remove that line (or `git checkout --` the file if every change in it was instrumentation), then run the check again until it prints `clean`. For each file under TO CHECK, check whether the trait and its log lines are part of the feature: if they were added for debugging, remove them and run the check again; if they are part of the feature, run it again with `--keep <file>`. Re-run `spryker-refresher` if you removed code that affects autoload or DI.

**P&S consistency check** — when the feature touches search or key-value storage, read [references/ps-consistency.md](references/ps-consistency.md) and run its check before static validation.

**Static validation (if the phase is on):** invoke the **`static-validation`** skill (a skill, not a subagent) to run lint / phpcs / phpstan over the edited files. **Run it in `--working-tree` mode** — the branch's work is uncommitted at this step, which a base-diff run refuses. If an intermediate commit was made on the branch (nothing forbids the user doing so), pass `--base <the branch point>` instead, or working-tree mode covers only the uncommitted residue. Treat any blocking issues like red ACs: fix the smallest change, re-run any relevant refresh, re-run static-validation. Bounded retries: N=2. After 2 failed retries, surface the remaining issues in the final report.

**Code review (if the phase is on):** invoke `spryker-code-reviewer` after static validation passes — that way the reviewer sees a clean diff, not one cluttered with automated fixes. The reviewer's findings go into the final report.

If both phases are off (and no instrumentation was added), skip this step entirely. **If instrumentation was added, do the cleanup pass even when both quality phases are off** — instrumentation must not reach the commit.

### Handling code review findings — fix root cause, never work around

Apply a clean local fix; escalate with options when a clean fix needs more scope than the diff has touched; never add defensive commentary, masking conditionals or silent `try/catch`. The self-correction signals and the escalation wording: **[references/code-review-findings.md](references/code-review-findings.md)**.

## Step 7c: Demo artifact capture (if the screenshots phase is on)

When the Demo artifact capture phase is on (Step 0b), read [references/demo-capture.md](references/demo-capture.md) before the commit gate.

## Step 8: Final report and commit gate

First run `php <RUN-LOG> check-phases <run>`: exit 1 means an on phase has no STEP line or an off phase ran; fix it before the report.

Present the **Implementation Report** in the exact shape of **[references/final-report.md](references/final-report.md)** — quality bar, the Acceptance Criteria table, NFR verdicts (MVP), diff summary, caveats, the run-log path, and the closing *"Stage and commit these files?"* line.

Generate the report with `php <RUN-LOG> report <run>` and fill the purpose of each file and the evidence. Then
`php <RUN-LOG> check-report <run> <file>` must exit 0 (1: fix the report to match `run.log`).

**List the changed files, then show the commit gate** (full procedure: [references/final-report.md](references/final-report.md)): leave the files unstaged, review `git diff -- <your files>` plus the new files, and run the final code review on that diff when that phase is on. Ask *"Stage and commit these files?"* On yes: stage only the listed files, by path (`git add <your files>`) — never `git add .` or `git add -A`, which also stage unrelated changes on the branch — and make one structured commit listing the ACs, never a push. When this run created or changed a tech spec, commit the tech spec file first, in its own commit, per the `technical-specification` skill. On no, or with an AC still red: leave the files unstaged and say how to review, stage and commit them.

## Delegation — subagents and skills

**Read [references/delegation.md](references/delegation.md) before the first dispatch** — which agent or skill each step invokes, and how to weigh a verifier FAIL/BLOCKED before acting on it. Two rules that bind every dispatch:

- **Agent names carry the plugin prefix on a plugin install, and the separator differs by harness** — Claude Code registers `spryker-ai-dev-sdk:spryker-verifier`, GitHub Copilot `spryker-ai-dev-sdk/spryker-verifier`. Try the bare name only on a setup install; if it does not resolve, retry with your harness's prefixed form before reporting a step blocked.
- **Skills are invoked by their slash command, never handed to the subagent tool.**

## What you do NOT do

- When you need to read project files directly, read [references/edit-rules.md](references/edit-rules.md) § Reading project files first.
- Do not touch the database directly via any shell route. Reads go through `executeDatabaseQuery` (delegated to expert / verifier / debugger); writes go through the data-import path (delegated to data-seeder) or schema XML + propel migrations.
- **Do not drive the browser from the main loop.** When a verification or screenshot result looks wrong, read [references/delegation.md](references/delegation.md) § Browser stays with the agents.
- Do not push to remote.
- Do not run `docker/sdk reset` or any environment-destructive command. When the change needs one, say so in the report; under the demo preset `demo-prep-wizard` runs it.
- **Do not invoke the `static-validation` skill before Step 7b.** Same applies to `phpcbf` / `phpcs` / `phpstan` invoked any other way.

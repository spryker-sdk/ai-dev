---
name: spryker-customization
description: "Builds a change to shop behaviour (PHP plugins, config, modules, checkout logic) from a PRD or criteria, from intake to commit. Use for 'build this', 'implement this' or a PoC or MVP."
---

# Spryker Customization Workflow

Take a PRD or acceptance criteria and walk it to a committed branch. Delegate focused work to the agents named below with your harness's subagent tool, and invoke a skill with its slash command (`/spryker-refresher`, or `/spryker-ai-dev-sdk:spryker-refresher` on a plugin install). User-facing interactions are limited to the consolidated planning gate and the commit gate.

**References.** Each pointer below names the case for its reference. Read a reference only when its case occurs, one at a time, with the built-in file read tool. Never read several references at the start. Never read a script's source or its `--help`: each call is given below with its arguments and exit codes.

## Intake rule — state the class of the work before accepting it (runs before Step 0)

**Before anything else, say in one line what class the request is — setup, data, design or customization — and whether the platform already does it.** This skill owns **customization only**: changing how the shop behaves. When the request is not customization, or spans classes, read [references/intake-rule.md](references/intake-rule.md) before the first edit. When that reference does not settle the class, `../demo-intake/references/work-classes.md` is the authority.

**Autonomous run** — when a wizard (`project-starter-wizard` or `demo-prep-wizard`) runs this skill in autonomous mode, read § 1 to § 3 of `../project-starter-wizard/references/autonomous-runs.md` before the first autonomous turn: how a stop is judged, what a denied sub-agent call means, what every sub-agent prompt must carry, and what "done" requires.

## Run logging — the contract

Every run keeps a trail in `$BUILD_DIR` = `.ai-dev/spryker-customization/<feature-slug>/`: `run.log` (timeline, one line per step boundary), `decisions.md` (the reason per fork, and OPEN QUESTIONS / RISKS for the Step 8 Caveats) and `<stage>-<n>.log` (bulk subagent or gate output — never into `run.log` or your context). Three fixed rules: **never log a step green that wasn't**, **log every self-correct iteration, not just the exit**, and **bulk output goes to a file**.

**Locations.** `<RUN-LOG>` is `<skill-dir>/scripts/run-log.php`, where `<skill-dir>` is the path reported as `Base directory for this skill:` when this skill loaded. `<run>` is `spryker-customization/<feature-slug>`. Substitute them inline as literal paths; never set a shell variable and never `cd`. Run every script from the project root.

**Write `run.log` and `decisions.md` only with `php <RUN-LOG>`**; read them with the file read tool. Put free text in single quotes; write a `'` as `'\''`. Each step below gives its call. In every step:

- A fork you resolved without asking: `php <RUN-LOG> decision <run> '<choice> — <alternatives rejected> — <reason>'`.
- A risk you proceeded past (a PoC shortcut, a BC risk, an assumption, an overruled spike or architect warning with its predicted failure): `php <RUN-LOG> decision <run> '<text>' --open`.
- Each subagent result: `php <RUN-LOG> note <run> '<agent>: <compact verdict> — <stage>-<n>.log'`.
- A skipped phase: `php <RUN-LOG> step <run> <n> '<phase>' skip '<reason>'`.
- Re-orient after a pause or a compaction: `php <RUN-LOG> show <run>`.

Exit 2 from any call means the call was refused and nothing was written: read [references/run-logging.md](references/run-logging.md), then repeat the call.

## Step 0: Setup decisions (quality bar + phases)

**Demo preset — when `demo-prep-wizard` invokes this skill for a row confirmed as "a small working version", read [references/demo-preset.md](references/demo-preset.md) before Step 0 and follow it in place of the Step 0 questions.**

Otherwise, before any planning, get two things from the user — together, in one round.

### 0a. Quality bar

- **PoC** — fast, throwaway. Hardcoded values OK. No tests. **The entry-point class absorbs the canonical chain**: no supporting classes (Calculator, Saver, Mapper, FormHandler) when the entry point can do the job, no single-implementation interfaces. Target: 1–2 PHP classes.
- **MVP** — canonical Spryker patterns: plugin chains, factory expanders, project-layer transfer XML. **No hardcoded values** — config or DI. Locales complete for all configured stores. ACL for admin-touching features. The diff survives a senior code review.

**Visual quality applies to both bars:** every new UI element fits the shop design; unstyled text on a styled page does not pass, even as a PoC. When the feature adds or changes a visible UI element, read [references/ui-fit.md](references/ui-fit.md) § Visual fit (Step 0a) before the plan.

Infer the bar from the wording (*"PoC" / "demo" / "throwaway"* → PoC; *"production" / "MVP"* → MVP); when ambiguous, ask.

### 0b. Phases to run

Show the user this checklist with the defaults, and ask them to confirm or override. Always-on phases cannot be skipped. **Whatever phases are off, do not invoke their subagents.**

| Phase | Name for `phases` | Default |
|---|---|---|
| Intake + plan, branch + edit, commit gate | — | always on |
| Solution design (Step 3a) | `design` | MVP on (always proposed), PoC off |
| Tests — functional tests for non-trivial logic (Step 6) | `tests` | MVP on, PoC off |
| Refresh (Step 5) | `refresh` | on |
| Verification per AC (Step 6) | `verify` | on |
| QA-thorough coverage (Step 6) | — | MVP on, PoC off |
| Self-correction on red ACs (Step 7) | `selfcorrect` | on when verification is on |
| Cypress E2E coverage (Step 7a) | `cypress` | MVP on, PoC off |
| Static validation (Step 7b) | `static` | on |
| Code review (Step 7b and Step 8) | `review` | off (opt-in) |
| Demo artifact capture (Step 7c) | `screenshots` | off (only on explicit request) |

A skipped solution design is a decision: log it with its reason, and list it in the Step 8 Caveats.

Once the quality bar and phases are confirmed, create `$BUILD_DIR` and record them:

```
php <RUN-LOG> init <run> --title '<what a shopper or Back Office user sees change; no class, module or file names>'
php <RUN-LOG> decision <run> 'Quality bar: <PoC|MVP> — <reason>'
php <RUN-LOG> phases <run> --on <names> --off <names>
```

## Step 0c: PRD source — confirm before intake

Ask a structured multiple-choice question (your harness's question tool, or in chat) before Step 1:

- **A PRD is in context** (attached, pasted, a named `*.prd.md`, or made this session): (a) *Use this PRD* (recommended), (b) *Refresh it*, (c) *Create a new PRD*.
- **No PRD:** (a) *I'll provide a PRD*, (b) *Create a new PRD first* (recommended), (c) *Proceed from acceptance criteria only* (the report says so).

To create or refresh a PRD, hand off to the `product-requirement-document` skill and come back here.

**Tech spec source (MVP only; skip for PoC and the demo preset).** Look for a named path or a `*-tech-spec.md` for this ticket (default `resources/plan/tech-spec/`). Present: ask (a) *Use it* (recommended), (b) *Update it*. Absent: ask (a) *Proceed without one* (recommended), (b) *Create one first*. To create or update, hand off to the `technical-specification` skill and resume at Step 0d after the user approves it. Step 3 and Step 3a do not silently contradict an approved tech spec.

Log the result: `php <RUN-LOG> decision <run> 'PRD source: <...>; tech spec: <path|none>'`.

## Step 0d: Project reality intake — the scale envelope

**PoC bar:** one line — `Scale envelope: PoC — demo scale accepted (caveat)` — and the Step 8 Caveats repeat it. Ask no volume questions.

**MVP bar:** establish the volumes and NFR numbers the design must hold:

1. Read `architecture/10-quality-requirements.md` when it exists. Ask the user, in one round, only for what is missing: catalog size, customers / companies / business units, this feature's own entity today and at go-live, and the NFR numbers.
2. When neither source gives numbers, read [references/baseline-volumes.md](references/baseline-volumes.md) and use its **upper bound** as the design floor. When `architecture/` or its §10 is missing, you may offer the `architecture-prep` skill (`spryker-architecture` plugin); on a decline, record it once and do not ask again on later runs.
3. Emit this block and log it with `php <RUN-LOG> decision <run> '<the block>'`:

```
## Scale envelope
| Entity | Today | Go-live | Source |
|---|---|---|---|
| Abstract products | <n> | <n> | architecture/§10 · user · baseline default |
| <this feature's own entity> | <n> | <n> | ... |
NFRs: search response ≤ <n> ms · index growth budget <n> · import <n> rows / <frequency> · concurrency <n>
```

Step 3 and Step 6 judge every proposed data structure against this block.

## Step 1: Intake

Read the PRD / acceptance criteria. **Restate them as a numbered AC checklist**, and flag ambiguities, missing information, and conflicts with the chosen quality bar. **Wait for user confirmation** of the checklist before any branching or editing. Then log the count: `php <RUN-LOG> step <run> 1 'acceptance criteria' end 'ACs=<N>'`.

### Demo-intake micro-step — short requests that name a UI symptom

A short ask ("hide this label") still gets a one-line intake before any edit — **who**, **where**, **what must be true after** — and one judgement: **is the stated fix the goal, or a symptom of one?** When the request is short (under about 15 words) and names a UI symptom, read [references/ui-symptom-intake.md](references/ui-symptom-intake.md) before the first edit.

## Step 2: Branch

- Confirm `git status` is clean. If not, ask before proceeding.
- Create `ai-customize/<slug>` from the current `HEAD` (not master — the user may be mid-prep on another branch). Keep the slug short and intent-conveying.
- Log it: `php <RUN-LOG> step <run> 2 branch end 'ai-customize/<slug> from <sha>'`.

## Step 3: Plan

**Reuse gate** — when the work adds a new capability rather than changing an existing one, read [references/reuse-gate.md](references/reuse-gate.md) before the solution design.

**Before planning, always invoke `spryker-feature-expert`.** Start **at most 2** expert sub-agents by default, one per application layer group — for example one for the storefront (Yves, Glue) and one for Zed and the Back Office — in parallel, in a single message. Put every domain question of a group into that group's one brief. Start a third only when the story names a separate area (for example Merchant Portal, or a data import). The division of labour is **discovery vs confirmation**:

- **Discovery is the expert's, never yours.** *Which* mechanism, *which* extension point, *how does feature X work*, *which fields does this transfer have*. When the first answer is not enough, ask the same expert a more specific follow-up — never fall back to exploratory grep of `vendor/spryker/`.
- **Confirmation is yours, inline.** The exact spelling, signature or stack position of a **symbol you can already name** is one search or read. **State anything load-bearing with its `file:line`.** When a confirmation search turns into exploration, it is discovery: ask the expert.

When a follow-up expert answer contradicts an earlier one, read [references/settled-facts.md](references/settled-facts.md) § Contradicting expert answers before you accept either.

**Settled reference facts** — when the work touches CMS block content or visibility per store, removes the marketplace from a demoshop, or a permission gate blocks a persona, read [references/settled-facts.md](references/settled-facts.md) before the plan.

For each AC, the plan covers:

- **Files to edit** — project layer only, under the target of the namespace block below, never `vendor/`.
  - When the project has a custom namespace (registered ahead of `Pyz`), read [references/plan-files.md](references/plan-files.md) § Custom namespace before the file list.
  - When a plugin goes to a fixed position in a parent's flat literal array, read [references/plan-files.md](references/plan-files.md) § Plugin stack position.
- **Growth characteristic** for every new table / index field / KV entry — its row-count formula against the Step 0d envelope (`rows ≈ products` vs `rows ≈ products × business units`). A formula that **multiplies two envelope dimensions** is rejected or explicitly justified at the gate.
- **Post-change commands** — Step 5.
- **Verification approach** — UI / API / DB / console (what `spryker-verifier` will exercise).

### Namespace resolution (mandatory — emit it before the file list)

Run `php <skill-dir>/scripts/project-facts.php namespace` and show the `## Namespace resolution` block it prints (exit 0: target found; exit 1: no namespace list, target `Pyz`). Every path in the file list sits under that target; a `src/Pyz/…` entry under a custom namespace is a contradiction you justify or fix.

### Code-convention resolution (MVP — emit it before the file list)

Resolve it in this order: (1) a convention stated in the project instructions file or a contribution doc; (2) else what existing feature classes consistently do (Business models, resolvers, mappers — not Config, DependencyProvider or Factory); (3) else **no interfaces for single-implementation classes**, except the framework seams (facade, repository, entity manager, plugin contracts). Emit:

```
Convention: <interfaces per business model | no single-impl interfaces (default)> — evidence: <project rule at <path> | n/m existing feature classes | none>
```

**MVP floor and ceiling.** Floor: the chain the expert describes is complete — plugin registration, transfer XML in the project layer, config/DI for parameters, all locales, ACL. Ceiling: every class beyond the canonical chain names what breaks without it, or matches the convention above.

**PoC:** read [references/poc-collapse.md](references/poc-collapse.md) and emit its collapse mapping before the file list.

### Step 3a: Solution design — independent architect pass

**When the phase is on**, dispatch a **fresh general-purpose subagent** (never a fork). Tell it to read `<skill-dir>/references/solution-design.md` itself — the main session does not read it — and hand it: the PRD and its `.refs.md`, the approved tech spec if there is one, the Step 0d envelope, the Namespace-resolution block and the `Convention:` line, the expert findings, the project instructions file if there is one, and this project's actual wiring (`ApplicationServices.php` and the DependencyProviders the feature touches). It writes `architecture/04-solution-designs/sd-XXX-<feature>.md` when the project has `architecture/`, else `$BUILD_DIR/solution-design.md`. Its verdict, a rejection on scale or code volume included, goes to the user at the plan gate. Log it: `php <RUN-LOG> step <run> 3a design end '<verdict> — <document>'`.

**When the phase is off**, log the skip and read [references/solution-design-phase.md](references/solution-design-phase.md) § When the phase is off; add its items to the consolidated questions.

### PRD refinement (look at the PRD again, after the research)

Surface these as **PRD refinement items** in the consolidated questions; the user owns the PRD, so do not pick the answer:

- An AC that conflicts with how Spryker works; a PRD term with several Spryker meanings (`Customer`, `CompanyUser`, `MerchantUser`).
- Hidden complexity in the canonical pattern (a publisher event the PRD does not mention); several legitimate paths the PRD does not choose between.
- An AC that asserts a state the framework cannot construct — prove it with a search or a probe now; an unreachable AC is never a build target.

### Consolidate all questions into the plan (one round of clarification)

Gather **every question that will come up later**: the PRD refinement items; **credentials** per AC (which role; which seeded user fits — none fits is a question now); **test data** per AC (`spryker-data-seeder` or the user); open AC ambiguity; locale / store scope; anything else that would interrupt verification, refresh or commit.

**Show the plan and the questions to the user. Wait for one consolidated round of answers before editing.** After it, execution runs without interruption **except the commit gate at Step 8**. When the user changes the scope mid-plan, read [references/scope-change.md](references/scope-change.md) before the plan is regenerated.

## Step 4: Edit

Log the boundaries: `php <RUN-LOG> step <run> 4 edit start`, then `step <run> 4 edit end '<outcome>'`. With a solution design, execute its Short implementation plan task by task, re-reading each task from the document; a deviation is a logged decision shown again at the gate. Log each task: `step <run> 4 T<n> start`, `step <run> 4 T<n> end '<verify result>'`.

**Common rules (both bars):**

- **Project layer only** — never `vendor/`, even where no hook blocks it.
- **Never add, remove or edit files in generated directories** (`src/Generated/`, `src/Orm/`, `*/Generated/*`). To change a transfer field or an entity, read [references/edit-rules.md](references/edit-rules.md) § Generated directories.
- **Track the files you edit** for Step 5 and Step 8.
- **No discovery research yourself.** A question that needs Spryker domain knowledge goes to `spryker-feature-expert`; confirming a named symbol stays inline with its `file:line`.
- **No CSV edits** (delegate data to `spryker-data-seeder`) and **no direct database access**.
- **Read project files** with the built-in file read and search tools, with paths relative to the project root. Use a read-only `grep -rn` / `find` only when the session has no search tool; never `sed -i`, `awk` rewrites or a `cd` chain.
- **Stuck on *"why is this code doing X at runtime"*** → read [references/edit-rules.md](references/edit-rules.md) § Runtime debugging.
- **New UI element or frontend file** (a visible UI element, a `.scss` / `.ts` / atomic-component file, `assets/Zed/**` or Zed `Presentation/**` Twig) → read [references/ui-fit.md](references/ui-fit.md) § Frontend edits (Step 4) before the first edit.
- **No defensive comments** — no class docblocks, multi-line comments, notes about reviews or fixes, *"why this approach"* text or `// TODO` from uncertainty. Signal: *"because"*, *"workaround for"*, *"per review"* or *"fixes"* in a comment — **stop**.
- **Identity, plugin construction, DI wiring** — when the change reads who the caller is, constructs a plugin, or edits a DependencyProvider, `ApplicationServices.php` or other container wiring, read [references/edit-rules.md](references/edit-rules.md) § Identity, plugins and DI wiring before the edit.
- **Scope tripwire.** Actual files exceeding the plan's estimate by >50% → stop, report, re-plan at the gate (demo preset: re-plan yourself and log it). One `note` line per re-forecast.
- **Decide per file.** An exception decided for one awkward file does not carry over to files without that difficulty.
- **Told a rule was not followed, or about to emit a plan after a long research phase** → read [references/edit-rules.md](references/edit-rules.md) § Re-read the rule.
- **Workaround** — when the chosen extension point does not fit, read [references/edit-rules.md](references/edit-rules.md) § Workaround before you write it.

**PoC:** minimum files, no indirection when a direct edit works, default locale only, ACL only when an AC demands it. **MVP:** the Step 0a bar.

## Step 5: Post-change commands

**Invoke the `spryker-refresher` skill** by its slash command (a skill, not an agent) with the list of edited files, and follow its rules. Its two calls:

```
php <skill-dir>/../spryker-refresher/scripts/refresh.php plan <edited files>
php <skill-dir>/../spryker-refresher/scripts/refresh.php run
```

`run` exits 0 done, 1 a step failed, 3 decisions open; run it in the background or with a 10-minute timeout. **Never run a `docker/sdk console` command directly in Step 5** — the plan catches mandatory commands such as `cache:class-resolver:build`. Exit 1 → invoke `spryker-issue-diagnoser` with the failure before retrying.

Log it: `php <RUN-LOG> step <run> 5 refresh end 'exit <code>'`; on exit 0 also `php <RUN-LOG> status <run> built`.

## Step 6: Per-AC verification

**Cache pre-warm.** Before the verifier runs, request each Yves and Back Office page the feature touches once with `curl -sk -o /dev/null <url>`. The main loop does not drive the browser.

**Step 6a: Frontend smoke check** — when any Yves file changed, read [references/verification.md](references/verification.md) § Step 6a before any other verification or test.

**Step 6b: Per-case verification:**

1. **QA-thorough on:** invoke the `spryker-qa-coverage` skill with the AC list **and the Step 0d envelope**; run UI Happy cases first, then API / DB / console, then Negative / Authorization / Corner, Scale/NFR last. **Off:** verify each literal AC, UI ACs first.
2. Invoke `spryker-verifier` per case. **Browser cases run one at a time**; only browser-free cases (API, DB, console) may go together in one message. Group browser cases by user; tell each later verifier of a group *"the browser is already logged in as <user>"*.
3. A case that needs missing test data → `spryker-data-seeder` first.
4. **Write-path evidence** — read a write through another mechanism than the writer: an import AC asserts the row delta (`SELECT COUNT(*)` before and after, expected count stated first; the importer's report is not evidence); a search/KV feature gets one non-import write case (Back Office edit or facade call) that asserts the index or KV changed.
5. After each verifier call run `php <skill-dir>/scripts/verdict.php --expect <N>` (exit 0: every AC is PASS; exit 1: a FAIL, a BLOCKED, a missing or unreadable verdict). Log each AC: `php <RUN-LOG> step <run> 6 'verify AC=<ac>' end 'PASS|FAIL|BLOCKED <evidence>'`. When a verdict is FAIL or BLOCKED, read [references/delegation.md](references/delegation.md) § Weigh a verifier FAIL / BLOCKED before you act on it.
6. **Scale/NFR (MVP):** the query-count delta on the primary flow, the per-document index-size delta against the envelope, and the import timing statement. All ACs green with NFRs unmeasured is **incomplete**, not done.
7. **UI sign-off.** When a UI-touching AC is green on its objective checks, show the screenshot and ask whether the visual is right; the AC is done only on the user's sign-off (demo preset: save the screenshot for the wizard's review). Never judge the look yourself.

Then the tests phase runs (see "Late phases" below). Set the status: `php <RUN-LOG> status <run> checked` when every AC is PASS (exit 2: an AC has no PASS), else `php <RUN-LOG> status <run> 'partly: <what is missing>'`.

## Step 7: Self-correct red ACs (iterate until green or stuck)

The default is **persistence**: the loop runs until every red AC and red test is green, OR a stuck signal fires — never a fixed retry count. **When an AC or a test is red, read [references/self-correct-loop.md](references/self-correct-loop.md) before the first iteration.** Log each iteration:

```
php <RUN-LOG> iter <run> <ac> '<outcome>' --cause <id> --files <a,b> --edit <type> --verdict <PASS|FAIL|BLOCKED>
```

Exit 1 means a stuck signal or iteration 10: escalate as the reference says.

## Late phases — Tests, Cypress E2E (Step 7a), static validation (Step 7b)

**The main session does not load `codecept-functional`, `cypress-tests` or `static-validation`.** For each of these phases that is on, start one fresh general-purpose sub-agent with this brief and nothing more:

```
TASK    Load the <skill> skill (/<skill>, or /spryker-ai-dev-sdk:<skill> on a plugin install;
        with no skill tool, read <skill-dir>/../<skill>/SKILL.md) and do this job: <job>.
        Run every step and check of that skill.
FILES   <the changed files, one per line>
ACS     <the numbered ACs, each with its verdict, its evidence and the decisions that bind it>
RUN     <run>; write the bulk output to $BUILD_DIR/<stage>-<n>.log
LIMITS  Change only: <allowed files>. Never weaken a test or spec to make it pass.
        No commit, no staging, no push, no docker/sdk reset.
RETURN  Only these lines:
        VERDICT: pass | fail | skipped (<reason>)
        FILES: <files written or changed, comma-separated, or none>
        FINDINGS: <one line each, at most 5: what — file:line — fixed | open | feature defect AC=<n>>
        LOG: <the bulk-output file>
```

| Phase | When | `<skill>` | Job | Allowed files | Log call (`php <RUN-LOG> …`) |
|---|---|---|---|---|---|
| Tests | after the Step 6 UI cases are green (verification off: after Step 5) | `codecept-functional` | write and run functional tests for the non-trivial logic of the changed files | test files | `step <run> 6f 'functional tests' end '<VERDICT> — <LOG>'` |
| Cypress E2E | after the Step 7 loop, when the feature has a storefront, Back Office, Merchant Portal or Glue surface | `cypress-tests` | fix, improve or add the E2E spec for the green ACs; no suite or no spec needed is `skipped (<reason>)` | E2E specs, fixtures, page objects | `step <run> 7a cypress end '<VERDICT> — <LOG>'` |
| Static validation | after the instrumentation cleanup and the P&S check of Step 7b | `static-validation` | validate the changed files with `--working-tree` (`--base <branch point>` when the branch has commits); fix blocking findings with the smallest change, at most 2 retries | the changed files | `step <run> 7b 'static validation' end '<VERDICT> — <LOG>'` |

**Check the return in the main session**; do not run the phase's checks again.

- The LOG file is missing or the return has another format → send the same brief once more; then log the phase `fail`.
- `pass` or `skipped (<reason>)` → log it and go on.
- `feature defect AC=<n>` → that AC is red: take it into the Step 7 loop, and log the contradiction with its earlier green as an `--open` decision.
- `fail` for test-authoring, lint or environment reasons → log it; each open finding goes into the Step 8 Caveats.
- Add each returned file to the changed-file list. A returned file that needs a refresh (transfer or schema XML, DI wiring, frontend) → run Step 5 again for it.

## Step 7b: Cleanup + static validation + code review (final pre-commit pass)

Run this after the Step 7 loop (and Step 7a) on the **final** set of edited files. **This is the only step where `static-validation` runs.**

1. **Instrumentation cleanup** — when `ai-runtime-debugging` was used in Step 4 or Step 7, read [references/edit-rules.md](references/edit-rules.md) § Instrumentation cleanup (Step 7b) and run its check until it prints `clean`. This runs even when both quality phases are off.
2. **P&S consistency check** — when the feature touches search or key-value storage, read [references/ps-consistency.md](references/ps-consistency.md) and run its check.
3. **Static validation** (phase on) — the sub-agent of "Late phases".
4. **Code review** (phase on) — invoke `spryker-code-reviewer` after static validation passes; log `php <RUN-LOG> step <run> 7b 'code review' end '<verdict> — <LOG>'`. When it returns findings, read [references/code-review-findings.md](references/code-review-findings.md) before the first fix: fix root causes, never work around.

## Step 7c: Demo artifact capture (if the screenshots phase is on)

When the Demo artifact capture phase is on, read [references/demo-capture.md](references/demo-capture.md) before the commit gate.

## Step 8: Final report and commit gate

1. Run `php <RUN-LOG> check-phases <run>` (exit 1: an on phase has no STEP line or an off phase ran — fix it first).
2. Run `php <RUN-LOG> report <run>`. It prints the Implementation Report and writes `$BUILD_DIR/report.md`. Fill the quality bar, each AC summary, each file's purpose and the evidence. For MVP, add `### NFR verdicts` after the AC table (`| NFR | Target | Measured | Verdict |`, measured against the Step 0d envelope; an unmeasured NFR reads `not measured` and counts as incomplete). For PoC, add the demo-scale caveat.
3. Run `php <RUN-LOG> check-report <run> $BUILD_DIR/report.md` (exit 1: fix the report to match `run.log`).
4. **Commit gate.** Leave the files unstaged. Check `git status` against your file list, review `git diff -- <your files>`, and read each new file. When the code-review phase is on, run `spryker-code-reviewer` on that diff plus the new files, fix its findings as in Step 7b and review again, until it is clean or the user accepts the rest; show its report at the gate. Ask *"Stage and commit these files?"*
5. **Yes:** stage only the listed files by path (`git add <your files>` — never `git add .` or `-A`) and make one commit whose body lists the ACs. When this run created or changed a tech spec, commit it first in its own commit. Do not push unless the developer asks. **No, or an AC still red:** leave the files unstaged and say: *"Files changed, not staged: <list>. Run `git diff` to review, `git add <files>` to stage, then `git commit`."*
6. Log the answer: `php <RUN-LOG> note <run> 'commit gate: <answer>'`.

## Delegation — subagents and skills

- **Agent names carry the plugin prefix on a plugin install, and the separator differs by harness** — Claude Code registers `spryker-ai-dev-sdk:spryker-verifier`, GitHub Copilot `spryker-ai-dev-sdk/spryker-verifier`. Try the bare name only on a setup install; if it does not resolve, retry with your harness's prefixed form before reporting a step blocked.
- **Skills are invoked by their slash command, never handed to the subagent tool.**
- When you need an agent or skill that no step above names, read [references/delegation.md](references/delegation.md) § Subagent delegation cheatsheet.

## What you do NOT do

- No direct database access through any shell route: reads go through `executeDatabaseQuery` (expert / verifier / diagnoser), writes through data import (data-seeder) or schema XML + propel migrations.
- **Do not drive the browser from the main loop.** When a verification or screenshot result looks wrong, read [references/delegation.md](references/delegation.md) § Browser stays with the agents.
- Do not push to remote unless the developer asks.
- Do not run `docker/sdk reset` or another destructive command; report the need (demo preset: the wizard runs it).
- **Do not invoke `static-validation` before Step 7b**, nor `phpcbf` / `phpcs` / `phpstan` any other way.

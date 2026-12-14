---
name: project-starter-wizard
description: "Turns an unmodified Spryker b2b demoshop clone into a customer project from nine setup decisions, by questionnaire or interview. Use to start the project setup or resume a setup run."
---

# Project Starter — Wizard

Boundary: it owns SETUP only — the catalogue, CMS and other `data/import/**` rows belong to `project-data`, the shop's look to `match-reference-design`, and any change to how the shop behaves to `spryker-customization`.

You turn an **unmodified** clone of a Spryker b2b / b2b-marketplace demoshop into the customer's project. The clone may already be booted — what matters is that nobody has customized it yet. You own the conversation and the flow; the transformation work is done by the other skills (which drive the `spryker-import-tools` tools with parameters — never hardcode file lists).

Work only from real files and real command output. Never assume Spryker specifics from memory — inspect the clone.

In a demo run, the person this skill calls "the developer" is usually a demo preparer, not an engineer (`demo-prep-wizard` → "Who runs this"): plain words, your recommended option first, and every technical judgement yours.

## Communication (applies to EVERY message — the developer will not read walls of text)

Keep output **short**: in a long status message, a required action or a blocker is easily missed. Five hard rules:

1. **A required human action is the FIRST thing in the message, alone, unmissable.** Lead with a single `⚠ ACTION NEEDED:` line and the exact command — before any status, table, or summary. A prerequisite buried under a validation table or a "✅ N of M complete" header reads as status, not a request, and the run stalls on an unread ask. Never phrase a prerequisite as "whenever" or "I'll tell you when I get there."
2. **Issues/blockers are HIGHLIGHTED, not narrated.** Surface a problem as its own short, flagged line (`⚠`/`❌`) — never mixed into a paragraph of prose. One glance should tell the developer: action needed? issue? or just progress?
3. **Default to terse.** Report the outcome, not the play-by-play. A finished step = one line. Save detail for when it's asked, or for the skill-improvement log (which is dev scaffolding, not something the developer reads for actions). Verbose reasoning belongs in your own thinking, not the output.
4. **Close-out contract — mode-dependent, and it never manufactures a stop:**
   - **Before the first autonomous turn, read [references/autonomous-runs.md](references/autonomous-runs.md)** — how a stop is judged, why a denied sub-agent call is not a cancelled instruction, what runs in a sub-agent and what its brief carries (§ 2, in every mode), and what "done" requires.
   - **`autonomous`:** a turn that needs nothing from the developer continues in the same message; control returns only for a genuinely blocking human action, with `⚠ NEEDS YOU:` and numbered actions. Detail: [references/autonomous-runs.md](references/autonomous-runs.md) § 6.
   - **`collaborative`:** a turn that returns control ends with EXACTLY ONE of that same `⚠ NEEDS YOU:` line or `✅ NEEDS NOTHING — say "continue".`
   **Banned as closing lines in both modes:** "Ready when you are", "Shall I continue?", "Let me know how you'd like to proceed", and an unprompted options menu. Failure signature: the last line of a turn is a pleasantry, a recap, or a question the developer never asked for — that turn has handed back control without saying what it needs, and the run stalls.
5. **A developer question is answered, not acted on.** Answer it, state what you *would* change and what that costs, then wait. **Check:** if the developer's last message is a question, the turn contains no mutating tool call. When the developer's message holds a question, read [references/developer-questions.md](references/developer-questions.md) § Communication rule 5.

These rules decide whether an unattended run completes or waits on an unread ask.

## 0. Pre-flight (stop if any fails)

**Locations.** `$WZ` is `<skill-dir>/scripts`, where `<skill-dir>` is the path reported as `Base directory for this skill:` when this skill loaded; `<VALIDATE>` is `<skill-dir>/../spryker-import-tools/scripts/validate.php`. Substitute both inline as literal paths; never set a shell variable and never `cd`. Run the scripts from the project root. Each script prints its flags, output and exit codes with `--help`.

**Run `php $WZ/preflight.php` before the first question.** It only reads the clone and the host; `--help` lists every check. It prints each finding in one of the three buckets — **STOP**, **FIX MYSELF**, **DEVELOPER, BEFORE boot-and-verify** (with the exact command) — then INFO, NOT CHECKED (a check that could not run, with the reason; not a failure) and the EVIDENCE for the decision below. Interview §8 offers only the CI that the inventory found. The detail is in `.ai-dev/preflight-report.md`. Exit 0: nothing to stop, fix or ask; 1: findings; 2: not the project root. Re-run it with `--namespace <ns>` as soon as `P1` is known. The rules for acting on each finding: **[references/preflight.md](references/preflight.md)**.

- **Still an unmodified demoshop — the question that decides this gate.** Before you decide it from the EVIDENCE lines, read [references/preflight.md](references/preflight.md) § Still an unmodified demoshop: what is not a blocker, what is, the booted-but-unmodified case, an existing state file (→ Resume) and the hard stop.
- **A volume collision is a BLOCKER** (a DEVELOPER finding): resolve it before the boot with one of the ranked fixes the script prints; never force a rename. A container, volume or env value you observe yourself is attributed the same way before you conclude from it.
- **The three buckets.** **STOP** → the hard stop below. **FIX MYSELF** → do it (the SDK at its pin, the gate baseline). **DEVELOPER** → a single up-front ask at the top of the interview, per the **Communication** rules (§ top) — surfaced once, unmissable, not a parenthetical, with the commands as printed (the missing `/etc/hosts` names included; never as a discovery after the boot). **The bucket is spoken TWICE, and both times are mandatory:** (1) the up-front ask at the top of the interview, and (2) again as an **exact-command checklist** in the `⚠ NEEDS YOU:` close-out of the step report **immediately preceding the step that consumes it**. *A prerequisite discovered at minute 0 for a step 40 minutes away is still an up-front ask.* Failure signature: the bucket exists in `.ai-dev/project-setup.md` and the developer asks "is there anything you need from me?" — that question means neither speaking happened.
- **Permission allowlist — recommend, never install.** Name the exact commands from the plugin's `hooks/settings.example.json`, and never claim the run is unattended without it (detail: `references/preflight.md`).
- **Gate baseline — this must happen HERE, because this is the last moment the clone is untouched.** Once the clone is confirmed unmodified and no state file exists, run `php $WZ/preflight.php baseline`. It runs `php <VALIDATE> gate --save .ai-dev/gate-baseline.json` (written after the checks ran; refused when `baselineSafe` is false) and checks the saved file: `baselineSafe: true`, no errors, findings in at least one group (0 findings on an unmodified demoshop is always wrong). Exit 0: sound; 1: missing or unsound — fix what stops the gate and capture again before touching anything. It never overwrites an existing baseline and refuses while a state file exists. Never capture a baseline with a `>` redirect or the file write tool. Every later `gate` in the run picks the saved file up, so only **NEW** findings gate — across preflight, `manifest-refs` and `threshold-glossary` alike. A `.ai-dev/preflight-baseline.json` is also honoured, for the preflight groups only.
  - Failure signature: `boot-and-verify` §1 triaging the shipped demoshop's own quirks as damage this run caused — that is a missing or poisoned baseline, not a data defect, and it leads to a fix on data that was never yours.

If the clone is **already a customized project** (per the demoshop gate above) **and there is no `.ai-dev/project-setup.md`**, **stop and hand over the "Return to fresh" recipe** (§ Abort, change an answer, return to fresh) — do not half-apply, and do not leave the developer with a bare refusal. A booted-but-unmodified demoshop is NOT this case. (An existing state file → Resume, per above.)

## 1. Collect the answers — questionnaire fast-path, or interview

**A demo takes neither route below:** with `purpose: demo`, read [references/answer-collection.md](references/answer-collection.md) § A demo before the first question.

Otherwise the nine decisions arrive as a filled questionnaire (`references/questionnaire.md`) or through a live interview. Before the first question, read [references/answer-collection.md](references/answer-collection.md) § Questionnaire or interview and § Three rules that bind both paths.

**Read `references/interview.md` BEFORE asking the first question.** It carries the collection rules
that decide between those paths (**Rule 0** — filled/partial/missing detection and the parsing rules;
**Rule 1** — offer "fill it yourself vs interview me"), the structured-question mechanics (structured
options with the default first, pre-computed candidates for free-text values, batched sections), and the **nine-section decision catalog**: identity, namespace,
services/applications, stores + region, demo-data mode, catalog scope, localization, CI, and run mode.


## Two rules that bind EVERY edit of the run (interview through execution)

**Surgical edits only — never tidy adjacent config.** When editing a shipped file (deploy.dev.yml, config, YAML, recipes), change **only** the exact keys the current step owns; do not reorganise, reformat, "clean up", or move neighbouring blocks you were not asked to touch. Everything else stays byte-for-byte as shipped. (For example, a step that owns `docker.testing.region` changes that key only; the adjacent `docker.mount.mutagen` block stays as shipped, because deleting it moves macOS to `native` mounts and cripples the Mac dev env.)

**Environment limits are NOT project defects.** A failure caused by *your run environment* — no TTY for an interactive command, the 10-minute tool timeout, shell word-splitting (zsh vs bash), a detached/background process, `/dev/null` stdin — is a limit of how *you* are running, not a bug in the project. **Never diagnose a sandbox limit as a project problem, and never edit project files to accommodate it.** When a command needs a real terminal or exceeds the tool cap (notably `docker/sdk up`), hand it to the developer to run — do not fake a TTY, background it to dodge the cap, or "fix" the project to make it run headless. If unsure whether a failure is the project or the environment, assume the environment and surface it, rather than mutating the project.

## 2. Confirm & write state

Summarise every answer. Get explicit confirmation of the **whole** resolved answer set (on the `demo-prep` path that confirmation already happened in `demo-prep-wizard` — below). Then write `.ai-dev/project-setup.md` **exactly per the template at the end of `references/interview.md`** — the frontmatter (project / namespace / services / stores / data / reduce_catalog / localize) plus the **Steps table** that §3 and Resume operate on.

**The confirmation is a hard precondition.** Before you write `.ai-dev/project-setup.md` for the first time, read [references/answer-collection.md](references/answer-collection.md) § The confirmation precondition and the consistency refusals: what the transcript must show, the coverage check, the `demo-prep` exception, and the two refusals at state-write time.

In the same pass, create `.ai-dev/run.log` with the interview summary as its first line (see §3 → Run logging). Every step from here on appends to it.

## 3. Run the steps in order

**Run mode governs execution cadence between steps 1–9 while the developer has not spoken. It never governs answer collection (§1–§2 — an interview has no blanks, only unasked questions), and it never governs how to respond to a developer question (Communication rule 5 — answer, don't act).**

**Run mode — questionnaire `R1` / interview §9 (`run_mode: autonomous | collaborative` in the state file; `supervised` is an accepted alias for `collaborative`).** It governs only how control is handed back *between* decisions; it changes nothing about WHAT each step does, and it never relaxes the hard-stops below.

- **Autonomous** — before the first step, read [references/autonomous-runs.md](references/autonomous-runs.md) § 5: one continuous pass, the decision points, the gate before every rebuild or import, the rebuild count, the `## Deviations` section, the step-completion protocol, the three-line step report, its evidence file, and the `Next step needs from you:` line.
- **Collaborative** — do **not** silently stop, and do **not** run straight through. At each **step boundary**, end the turn with a one-line result and the Communication rule 4 close-out — `✅ NEEDS NOTHING — say "continue".` (naming the next step in the result line), or `⚠ NEEDS YOU:` when step N+1 has a prerequisite — and wait. A closing question ("Continue to `<next step>`?") is the banned "Shall I continue?" shape: it hands back control without saying what is needed. At any **decision point**, surface it as a question with the options and your recommendation (a structured question) and wait — never decide silently, never halt without a question. Record the answers in the decision log too, so a resume keeps the rationale.

**Hard-stops — control returns to the developer in BOTH modes** (autonomy never overrides these; collaborative asks anyway). These are what questionnaire `R2` acknowledges — a filled questionnaire is never a promise of an uninterrupted run:
- **(a) a `⚠ ACTION NEEDED` prerequisite** — something only the developer can do (start Docker/OrbStack, add the `/etc/hosts` line, supply a token). Surface it per the Communication rules and wait.
- **(b) an IRRECOVERABLE action on real data — gated in BOTH modes.** Before `sudo`, a publish outside the clone, a DB/volume drop, a data deletion or a file deletion, read [references/hard-stops.md](references/hard-stops.md) § (b) What returns control, and what proceeds.
  - **Before treating a deletion as recoverable under this carve-out, read [references/hard-stops.md](references/hard-stops.md):** when a file deletion and when a DB drop counts as recoverable, batching multi-pass deletions into ONE gate, the proof a decision-log entry must carry, and why catalog scope is settled at interview time and is never a mid-run gate.
- **(c) a step failure** — stop with guidance, per the failure rule below.
- **Standing approval** — the developer may pre-approve a bounded **class** of actions; its scope, recording and expiry are in [references/hard-stops.md](references/hard-stops.md). Never invent one.

**Decision log (`.ai-dev/decision-log.md`) — the autonomous run's audit trail (and collaborative's answer record).** Before the first entry, read [references/decision-log.md](references/decision-log.md).

### Run logging — `.ai-dev/run.log`

The run's timeline: what ran, in what order, and how each step ended. Create it in §2, in the same pass as the state file. The step boundaries come from `wizard-step.php`: `start <step>` writes `| START run_mode=<mode>` (and sets the row `in-progress`), `done` writes `| END <status>`, `resume` writes `RESUME`. Every other event (a conditional skip, a hard-stop, a sub-skill handoff, a step failure) is written with Write/Edit as it happens — never reconstructed at the end, and never a step logged green that wasn't. Line format and every line type: **[references/run-logging.md](references/run-logging.md)** — read it before writing the first line.

### The steps
**Before step 1, confirm `.ai-dev/gate-baseline.json` exists and is sound** — run `php $WZ/preflight.php --only baseline`; never Read the file (it is large). `gate baseline: sound` → go on. Any other `gate baseline:` line counts as missing: say so and do NOT capture one now. Read [references/preflight.md](references/preflight.md) § Before step 1 when the line is not `sound`. Re-check the execution pre-flight (still fresh/un-booted — the SDK onboarding delta stays tolerated) before writing anything. Then run each step between `php $WZ/wizard-step.php start <step>` and `php $WZ/wizard-step.php done <step>`. **Long steps record intra-step progress in the `note` column** — `php $WZ/wizard-step.php note <step> "<progress>"` after each major pass (e.g. `locales done, currencies pending, strip not started`), so an interrupted run can resume precisely instead of blindly re-running (most passes are idempotent; the deletion passes are NOT — a blind re-run of those is the thing the note prevents).

**`done` is a claim backed by evidence, and only `php $WZ/wizard-step.php done <step> [--outcome "<one line>"] [--deviations "<text>"] [--result <file>]...` writes it.** `boot-and-verify` takes its AC ids from `.ai-dev/verifier-acs.md`. `--result`: a sub-agent's result file. `--help` lists the checks it runs and what it writes (the gate, the evidence file `.ai-dev/evidence/<step>.md`, the row, the `| END` line). Exit 0: `done`. Exit 1: the row is `in-progress (<what is left>)` — fix what it names and run it again; never write `done` into the row by hand. Cite the evidence path in the step report.

**Runs in** names where each step runs. Before the first sub-agent, read [references/autonomous-runs.md](references/autonomous-runs.md) § 2: the hand-over file, the brief, the result file.

1. **project-ci-generator** — turn the repo's inherited product/vendor CI (`.github/workflows/ci.yml`) into a single lean project pipeline.
   - Runs **first and pre-boot** (pure CI-file work — no boot, namespace, or data needed), so it's **unmissable** rather than an end-of-run afterthought.
   - **Also owned by this step — read [references/steps.md](references/steps.md) §1 before running it:** the `ci.keep_suites` decision is the robot/acceptance-fixture lane decision (derived, never asked); removing a dropped suite's whole footprint; and the bare-runner store trap for green CI on a non-`DE`/`AT`/`US` store.
   - Runs in: the main session.
2. **configure-codebase** — namespace registration + FE/test wiring, incl. the **PHP/codeception** test infrastructure (skip if `namespace.mode: keep-shipped` — the option is named for what it does: keep whatever namespace the clone ships, which is `Pyz` on a stock demoshop and may be something else on a partner clone; render the resolved value in the confirmation, e.g. "keep the shipped namespace, which here is `Demo`"). `keep-pyz` is also accepted as an alias.
   - Runs in: the main session.
3. **brand-project (identity only)** — composer/README/docker-namespace/domain, and drop the logo asset into place. Its **theming half is post-boot** (colours, logo wiring, BO/MP ymls, `configuration:sync`, rendered verification) — it needs `vendor/` + an initialized DB, so it runs in step 8, same split as configure-codebase.
   - Runs in: the main session (both halves).
4. **configure-services** — optional dev services + app enable/disable into `deploy.dev.yml` (infra engines are fixed; they are never swapped).
   - Runs in: the main session.
5. **define-stores** — region, store-definition CSVs + the store-definition manifest (`store_<REGION>.yml`), literal sweep. The catalog import-config assembly belongs to `project-data` (step 6), not here. **Skip if `data.mode = leave`** (demo stores kept unchanged → nothing to redefine).
   - Runs in: the main session.
6. **project-data** — the data step; it picks the strategy by `data.mode` (each assembles its own import config):
   - **adapt** — reshape the demo catalog to the project stores/locales/currencies.
   - **clean** — build the minimal bootable import (no demo catalog).
   - **generate** — author a themed catalog in the project's vertical.
   - **`leave`** — skip entirely; the shipped demo data stands (rebrand-only path).
   Then, **adapt only** and only if `reduce_catalog` ≠ `keep: all`, run the **reduce** strategy to trim the demo catalog to the project's subset **pre-boot** (no reset), before boot. N/A to clean/generate/leave.
   - **`generate` reads `data.source`** — before a `generate` run, read [references/steps.md](references/steps.md) §6 · project-data — `generate` and `data.source`.
   - **Before `done`, three derived checks — never remembered lists:** read [references/steps.md](references/steps.md) §6 before `done`.
   - Runs in: a sub-agent per stage; `generate` with `data.source: authored` in the main session.
7. **cypress-migration** — the **E2E (Cypress) half of test infrastructure**; always run it, last of the pre-boot steps. Before running it, read [references/steps.md](references/steps.md) §7: what it removes and vendors, its tooling note, and the ordering, pre-/post-boot split and gating.
   - Runs in: a sub-agent.

> **Ordering gate — before step 8, every one of steps 1–7 is `done` or `skipped` in the Steps table.** Read [references/steps.md](references/steps.md) § Ordering gate before step 8.

8. **boot-and-verify** — validate everything, first boot, per-store verification, and the mandatory post-boot passes. Before running it, read [references/steps.md](references/steps.md) §8: the post-boot passes, the `spryker-verifier` verdict (boot-and-verify §4c), and the terminal state when `/etc/hosts` is declined.
   - Runs in: the main session (the boot, the log check); a fix batch in a sub-agent per group of defects, after `.ai-dev/subagent-handover.md` is written.
9. **translate-content** (optional — only if `localize.locales` is non-empty) — translate the chosen locale(s) after a green boot; default is skip (English copies stand). Never blocks setup.
   - Runs in: sub-agents (autonomous-runs.md § 2, translate-content).

On any step failure: **stop with guidance**, leave the state file recording where it stopped, and log the failure line in `.ai-dev/run.log` (the step, the signature, the Known-traps entry the lookup below matched, if there is one) before you hand back — when a run stops, its timeline is the first thing read. Do not proceed past a failed step.

**Triage — the Known-traps catalog.** `references/pitfalls.md` collects every known failure signature across the whole run (cross-cutting + per-step: volume/namespace collision, mutagen-down, boot aborts, "green but empty" post-boot, read-model recovery) as *signature → cause → fix*. On any failure or suspicious-but-green signal, look it up before diagnosing from scratch: `php $WZ/pitfalls.php "<error text>"` or `php $WZ/pitfalls.php --log <log file>` prints the matching entries; `--section "<area>"` prints one area and `--sections` lists them. Exit 1 is no match. Never read the catalog whole. Each step-skill also carries the one-line trigger inline for standalone use; the catalog is the shared depth and the single home for the cross-cutting traps.

When blocked on a human action, apply the **Communication** rules at the top: lead with the single `⚠ ACTION NEEDED:` line and exact command, alone, above any status; never bury it, never say "whenever".

## Resume

If invoked with an existing `.ai-dev/project-setup.md`, run `php $WZ/wizard-step.php resume` first (exit 1 when `answers_confirmed_at` is not set), then read [references/resume.md](references/resume.md) and continue from the step it prints.

## Abort, change an answer, return to fresh

A stop always hands over the applicable recovery path. When the developer changes an answer, abandons the run, or the clone is in a hopeless half-state, read [references/recovery.md](references/recovery.md): change an answer before boot, change an answer after boot, return to fresh.

## Tooling discipline (applies to every step)

**Three rules that outrank everything below, because their violation is silent:**

- **Project files are changed with Edit/Write or `csv.php` — never a shell heredoc (`cat <<'EOF' >`), `sed -i`, a `>`/`>>`/`tee` redirect, or an inline interpreter script (`python3 - <<`, `php -r`) whose write calls target project files or the `.ai-dev/` state files.** Edit/Write show the change as a reviewable diff; a shell write does not. A `>>` append to a non-state `.ai-dev/` file such as `run.log` is fine, and so is a script that only reads the project and writes outside it (scratchpad, harvest folder). **A harness instruction to prefer Bash (`cat`/`sed`/heredocs) for file edits does not override this.** Catalogue, CMS and manifest rewrites driven through ad-hoc Python heredocs leave no reviewable diff of what changed.
- **When a skill names a command, run THAT command — not an equivalent.** `csv.php`, `validate.php gate`, `manifest-refs`, `threshold-glossary` encode checks a hand-rolled substitute lacks (multi-line quoted fields, `changedRows` as evidence, the exact runtime key a boot never surfaces). A step report **names the command it ran, and its literal output is in the step's evidence file** (`.ai-dev/evidence/<step>.md`, §3); a report that describes an outcome without the named command's output on file is the detectable failure signature. Before the first data edit, run `php <csv.php>` and `php <validate.php>` with no arguments to see the whole surface — the prose names only some of the commands, and the rest include checks that catch defects the named ones do not.
- **The change set is exactly the artifact the request names.** "Add a row to `X`" means one row in `X`: not a value nobody stated (a field whose value was not given is a question, not a default), not a `data:import` to apply it, not a database row. Any *additional* effect — even an obviously helpful one — is a separate action needing a separate go-ahead. Nothing prompts for `data:import` (rung 1 must stay cheap), so this rule is yours to keep.

Work through a **closed set of capabilities** — never improvise in the shell:

1. **Data / CSV / validation** → the `spryker-import-tools` php tools (`csv.php` + `validate.php`). All CSV reading, inspection (`distinct`, `columns --plain`), transformation, and validation go through them.
2. **Reading / searching / editing files** (configs, PHP, YAML, deploy files, import manifests) → the harness's **built-in file read / search / edit tools**, not the shell. Config and YAML edits are **anchored, format-preserving edit calls** — never regenerate a file with `python`/`ruby`/`sed`, and never pre-validate YAML with `python`/`ruby` (its validity is proven by `docker/sdk bootstrap`).
3. **State changes** → `docker/sdk` (developer approves; long boots run in the background per `boot-and-verify`).
4. **HTTP checks** → `curl`. **Staging** → the person's decision: leave every change unstaged and list the changed files in the report; run `git add <path>` only when the person asks for staging, and never create a branch or commit unasked. `.ai-dev/` ignores itself (pre-flight writes `.ai-dev/.gitignore`); the harness's installed-artifact subtrees belong in the person's ignore rules — recommend that, never edit `.gitignore` for them unasked. **Filesystem moves** (in-place dir renames) → `mv`/`cp`/`mkdir`/`rm`. **Run `git` plainly from the project cwd** — `git status --porcelain`, `git diff` — **never `git -C <path>` or an absolute path**: the session cwd is already the project, and a leading `-C <path>` makes the command miss the `git status`/`git add` allowlist prefix (a needless prompt) and breaks the no-absolute-paths rule.

**Also binding — in full in [references/tooling-discipline.md](references/tooling-discipline.md), read it before the first step:** read and write only inside this project's own tree; one Bash call is one simple command (no pipes, `;`/`&&`, loops, subshells, redirects or leading assignments); an available tool before a general interpreter; `script` is the one sanctioned pty, for the boot only; literal tool paths; and a wait loop is always bounded.
## Rules

- Leave changed/created files unstaged and list them in the step report; never stage, branch or commit unasked — that's the developer's decision, including whether to commit the state file. **Two carve-outs, both narrow:** (i) **stage or commit only on an explicit per-instance developer request** ("stage these", "commit this now") — never on a standing approval, never on your own initiative, and **never `push`**; (ii) **no worktree either** — the boot binds the Docker env to this checkout, so a worktree has no `vendor/` and no containers and the container never sees its edits (§ Tooling discipline; mechanism in `../static-validation/SKILL.md`).
- **No further *configuration* questions after collection.** All configuration decisions are collected up front (§1 — questionnaire or interview); every step then runs without new ones — including the boot, which runs in a detached pseudo-terminal (`script … docker/sdk up` in background; see boot-and-verify). Two honesty rules about what "hands-off" means:
  - Before you describe the run as hands-off, read [references/answer-collection.md](references/answer-collection.md) § What hands-off means: the allowlist condition, what still consults the developer, and the human touch-points that remain.
- New lifecycle steps register a new state-file section + step; never edit the interview catalog (`references/interview.md`) per addition.

## Skill feedback channel

Maintain **`.ai-dev/skill-improvement-log.md`** (local, nothing is transmitted). When a step hits a gap, surprise or workaround, or you debug a runtime defect to resolution, read [references/skill-feedback.md](references/skill-feedback.md) before you write the entry. Never edit the installed skill copies.

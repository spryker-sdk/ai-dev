# Autonomous runs — stopping, delegating, and what "done" requires

These rules apply while `run_mode: autonomous`. Follow each of them as written. The plugin's Stop hook
(`hooks/guard-stop.php`) backs the first one: while the state file's Steps table has a row that is not
`done` or `skipped`, the turn cannot end, except on a question only the developer can answer — a
`⚠ NEEDS YOU:` line or a structured question.

---

## 1. When `run_mode: autonomous`, three things follow

Answering `autonomous` means the operator will not shepherd the run.

**A progress report does not end the turn.** "Step 6 is in progress, not done" is a reason to
carry on. The Stop guard blocks a turn that hands back only to report on unfinished rows, because
such a turn leaves the developer asking why the run stopped.


**A denied tool call does not cancel the task.** When a sub-agent's call is denied, the
parent sees `Agent "…" was stopped by user` — a notification that cannot distinguish a cancelled
task from a denied command. Re-dispatch with tools inside the allowlist (replacing shell assembly
with the named scripts usually resolves it), or record it blocked and continue. Never tell the
developer they stopped your work: the message does not mean the developer withdrew the instruction.


**A missing permission is a line in the report.** Finish every part the allowlist reaches — usually
most of the task — then table the rest: what you needed, the exact command a human runs, why it is
blocked, and what is now *unverified* rather than *failing*. A complete report takes minutes.

Stop for exactly the three hard-stops in `SKILL.md` §3, and end the turn **on** the first of them when
it applies: (a) a `⚠ ACTION NEEDED` prerequisite only the developer can do (a permission they must
grant included); (b) an irrecoverable action outside the first-setup carve-out; (c) a step failure.

## 2. Sub-agents — what runs in one, one item each, and the brief

This section applies in every run mode.

**Delegate a step only when it is large and independent:** the catalogue, each small working version,
the rehearsal walks, verification. Keep short steps in the main session: the store definition, the
brand identity, a single fix, bookkeeping (the state file, the decision log, `wizard-step.php done`).

**Give each sub-agent one item:**

- one sub-agent per small working version;
- one sub-agent per group of related defects: defects on the same page or in the same module;
- a large catalogue split by its stages, one sub-agent each: the harvest conversion, the catalogue
  import files, the content.

**Prefer the named agent type over `general-purpose` where one exists:** `spryker-verifier` for
verification and for anything behind a login, `spryker-data-seeder` for a small seed. A named agent
keeps its own report format.

A sub-agent starts with **no skill, no project instructions file, and none of this session's conventions.** Every
constraint you hold exists for that worker only if you wrote it into the prompt, or the prompt tells it to load the skill that holds it.
For example, a `general-purpose` worker told to "hand-write RFC4180 CSV with the file write tool"
hand-rolls quoting, uses python to verify it, and produces malformed data and a stream of permission
prompts.

Every `general-purpose` brief has this format and nothing more:

```
TASK     Load the <skill> skill (/<skill>, or /spryker-ai-dev-sdk:<skill> on a plugin install;
         with no skill tool, read <skill-dir>/../<skill>/SKILL.md) and do this one item: <item>.
         Run every step and check of that skill.
FILES    <the files this item reads and the files it may write, one per line>
TOOLING  <the literal commands>. Do not hand-write CSV. Do not use python or a heredoc.
LIMITS   Class: setup | data | design | customization. Change only the files above.
         No commit, no staging, no push. Rebuild or import only when the item names it.
         When your context passes about 150k tokens, stop and return what is left.
RETURN   Only these lines:
         VERDICT: pass | fail | blocked (<reason>)
         FILES: <files written or changed, comma-separated, or none>
         FINDINGS: <one line each, at most 5: what — file:line — fixed | open>
         LEFT: <what is left of the item, or none>
```

**Check the return in the main session.** A return in another format: send the same brief once more.
A `LEFT` line other than `none`, or a sub-agent that passed about 150k tokens of context: stop that
sub-agent and give the rest to a fresh one. Its brief is the same brief with a short hand-over: what
is done, what is left, the files written so far.

## 3. Done means every surface checked after the last change

A fix verified only against the surface that was just reported does not pass. A sweep limited to
that surface reports "fixed and verified" while other surfaces still carry defects. The surfaces most
often skipped are the dropdowns (not opened), the footer (not scrolled to) and the mobile width (not
tried).

Sweep **every** surface after the **last** change, not incrementally, and write the evidence down: a
measurement, a rendered value, a URL fetched, or a file path. The word "checked" on its own is not
evidence. For design work the artifact is `.ai-dev/design-acceptance.md` — see
`match-reference-design` §11a for the table and the surface list. A step that edited a theme
template, stylesheet or theming yml is marked `done` only once that file is current.

## 4. Load the skill that owns the work

Before editing Twig/SCSS files, load the design skill that owns them. Without it, the design loop
re-derives from screenshots what `yves-atomic-frontend` states outright (a molecule's real markup is
required; the built entry points are `critical.css` + `util.css`, never `app.css`).

Loading a skill takes one tool call; skipping it costs repeated round-trips.

## 5. The autonomous cadence between steps (`SKILL.md` §3)

- **Autonomous** — run steps 1–9 as **one continuous pass**; after a non-gated step completes, proceed to the next in the same turn. At any **reversible, in-project decision point** — which value to pick, how to resolve a dangling reference, a strategy fork the questionnaire didn't pin down, **or a questionnaire question left blank** — choose the best option, **record it in the decision log** (below), and keep going. The default is continue. **Asking a configuration question mid-run is a mode violation**: the answers were collected up front precisely so this pass needs none.
  - **`done` is a claim backed by evidence, and only `php $WZ/wizard-step.php done <step> [--expect <N>] [--outcome "<one line>"] [--deviations "<text>"]` writes it.** In this order it runs `gate` (`define-stores`, `demo-run-sheet`) or `gate --strict` (`project-data`, `boot-and-verify`, `rehearsal`) — with a baseline, only new findings count; checks `.ai-dev/verifier-report.md` for `boot-and-verify` (the `spryker-verifier` verdict, §4c — the executor's own probes are not a substitute; `--expect <N>` is required: the count of ACs handed to the verifier, numbered 1..N, each with a verdict line) and a current `.ai-dev/design-acceptance.md` when a template, style or theming file changed (when `git status` cannot run, the design acceptance is not checked and the step stays `in-progress`); appends the gate command and its literal output to `.ai-dev/evidence/<step>.md`; sets the row; appends the `| END` line to `.ai-dev/run.log`; prints the verdict, the evidence path and the next open step. Exit 0: `done`. Exit 1: the row is `in-progress (<what is left>)` — fix what it names and run it again; never write `done` into the row by hand. Cite the evidence path in the step report.
  - **Gate before every rebuild or import.** Before `docker/sdk reset|clean-data|up` or `console data:import`, run `php <VALIDATE> gate`; with a gate baseline, a new gating finding stops the command until the data is fixed; without a baseline, a gating finding stops a rebuild (`reset`/`clean-data`/`up`) and `data:import` proceeds — capture the baseline on the untouched clone first.
  - **Count rebuilds yourself.** Every step report that involved a `reset`/`clean-data`/`up` states the project's rebuild count so far (per project, across steps) and why each rebuild was necessary — above two is itself the failure signature. Before the third rebuild, write `rebuild #N: <why rung 1 cannot show it>` to the decision log, then continue (not a hard stop).
  - **`## Deviations` — mandatory in every step report.** One line per named command the skill prescribed and you did NOT run: the command, the substitute, the reason. `Deviations: none` is the normal case and fits the three-line report; a non-empty section is a **finding the developer sees now**, while they can still object — not at the end of the run. Failure signature: a run whose reports all say `none` while the transcript shows a `>` redirect, a heredoc, or a skipped `spryker-verifier` — exactly the deviations this section exists to surface.
  - **Step-completion protocol — two acts, ONE message, in this order:** (1) `php $WZ/wizard-step.php done <step>` (the row, the evidence file and the `| END` line); (2) **invoke the next step's skill — the one the script prints after `next:` — in that same message.** Failure signature: a turn whose last tool call was `wizard-step.php done` — the protocol stopped at act 1 and the run is now stalled.
  - **Never end a message with "Continuing to `<step>`" or any other forward-looking announcement.** If you have written that sentence, **the next skill's tool call belongs in the same message.** The *shape* of the message ends the turn: a message shaped like a finished deliverable hands back control.
  - **The step report is a log line — at most 3 lines:** outcome / gates hit / deferred, `Deviations: none` (or the list), then the mandatory `Next step needs from you:` line (below). Failure signature: a step report carrying a table, a "✅ N of M complete" header, or more than ~80 words.
  - **Evidence lives in a file, not in the message.** `wizard-step.php done` writes the gate output; everything else a step is asked to record — the classified `inventory`, the dispositions diff, the rebuild count's reasons — goes to the same `.ai-dev/evidence/<step>.md` (Write/Edit, appended per pass), and the report's gates line cites that path (`gate --strict ok — .ai-dev/evidence/project-data.md`). A step report that cites no evidence file for a step that ran a named check is the failure signature.
  - **`Next step needs from you:`** — the last line of every step report, resolved for **step N+1** specifically (the exact command, or the yes/no it will gate on), or the literal word `nothing`. Never "I'll tell you when I get there".
  - **A question whose options reduce to {continue, stop} is a mode violation, not a decision point.** The default is continue; a real decision point offers **substantive alternatives** (which value, which file, which strategy). Failure signature: a structured question whose options are "keep going" / "pause and review", including after the developer pre-approved the run. It is neither a step report nor a configuration question, yet it hands back control in the same way.

## 6. The close-out of an autonomous turn (`SKILL.md` → Communication rule 4)

   - **`autonomous`:** a turn that needs nothing from the developer does **not** hand control back at all — it continues in the same message (the step-completion protocol, §3). Never ask them to say "continue"; that is not autonomous. Control returns **only** for a genuinely blocking human action, and then the turn ends with `⚠ NEEDS YOU:` followed by **numbered** concrete actions — each one an **exact command** or a **yes/no**, each naming **what declining costs** — e.g. "1. Run `sudo … >> /etc/hosts` — declining leaves the browser ACs BLOCKED; the server-side checks still run."

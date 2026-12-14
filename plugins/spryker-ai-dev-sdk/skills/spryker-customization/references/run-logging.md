# Run logging — what, when, how, where

SKILL.md gives each call at its step. Read this file when a `run-log.php` call exits 2 (refused, nothing written): it has every call, the line it writes and the rules for each value.

A build spans many steps, several subagents, and a self-correct loop that can revisit the same AC more
than once. The run keeps a written trail so the commit gate is judged on evidence rather than memory,
and so a resumed or compacted run can re-orient. This **records** the workflow — it does not change any
step's behavior, gates, or ordering.

**Where.** One per-run folder under the project root:

```
.ai-dev/spryker-customization/<feature-slug>/
```

`<feature-slug>` is the same slug used for the `ai-customize/<slug>` branch. Keep **all** run files
inside `$BUILD_DIR` — never scatter them elsewhere. The folder survives across self-correct iterations,
which is what lets iteration N read what iteration N−1 already tried.

Three files, three distinct roles — keep them separate:

| File | Role |
|---|---|
| `run.log` | The append-only **timeline** — what happened, when. One line per step boundary. |
| `decisions.md` | The **rationale** — why each non-obvious fork was resolved the way it was. |
| `<stage>-<n>.log` | **Bulk output** from a subagent or gate (verifier runs, review findings, static-validation reports). |

**When.** Create the folder and the log at the **end of Step 0**, once the quality bar and phase list
are settled (those answers are the first thing worth recording) and before Step 0c / Intake. Write to
it continuously from that point on — never reconstruct the log at the end.

**The calls.** Write `run.log` and `decisions.md` only with `<RUN-LOG>` (SKILL.md, "Locations"), run
from the project root, with `<run>` = `spryker-customization/<feature-slug>`. It adds the timestamp,
keeps the line format and writes nothing outside `.ai-dev/`. Put free text in single quotes, so the
shell expands no `$` and no backtick. Write a `'` inside as `'\''` (for example `'it'\''s'`).
Each call and the line it appends:

```
php <RUN-LOG> init <run> --title '<title>'         # end of Step 0: the folder, run.log, decisions.md, .ai-dev/.gitignore
php <RUN-LOG> step <run> 4 edit start              # [2026-08-10 14:02:11] STEP 4 — edit | START
php <RUN-LOG> step <run> 4 edit end '<outcome>'    # [2026-08-10 14:31:47] STEP 4 — edit | END <outcome>
php <RUN-LOG> step <run> 4 T3 start                # one boundary per task of the Short implementation plan
php <RUN-LOG> iter <run> <ac> '<outcome>' --cause <id> --files <a,b> --edit <type> --verdict <v>
                                                   # [time] STEP 7 — self-correct iter=<k> AC=<ac> | END <outcome>
                                                   # exit 1 on a stuck signal (same cause+edit, same files+edit, insufficient-signal twice) or iteration 10
php <RUN-LOG> phases <run> --on <list> --off <list>  # end of Step 0: PHASES line (design,tests,refresh,verify,selfcorrect,cypress,static,review,screenshots)
php <RUN-LOG> check-phases <run>                   # before Step 8: exit 0 on phases ran, off phases did not; 1 findings
php <RUN-LOG> decision <run> '<text>'              # a bullet in decisions.md + a DECISION line
php <RUN-LOG> decision <run> '<text>' --open       # a bullet under OPEN QUESTIONS / RISKS + an OPEN line
php <RUN-LOG> status <run> built                   # the status: header line + a STATUS line
php <RUN-LOG> note <run> '<text>'                  # [time] NOTE <text>
php <RUN-LOG> show <run>                           # re-orient: title, status, branch, steps with no END, OPEN items, iterations, last lines
php <RUN-LOG> report <run>                         # Step 8: the Implementation Report from the run files
php <RUN-LOG> check-report <run> <file>            # Step 8: exit 0 the report matches run.log, 1 it does not
```

The report modes and `status` read these lines; write them with `step`:

```
php <RUN-LOG> step <run> 1 'acceptance criteria' end 'ACs=<N>'      # end of Step 1: the AC count
php <RUN-LOG> step <run> 5 refresh end 'exit 0'                    # `status built` needs this exit 0
php <RUN-LOG> step <run> 6 'verify AC=<ac>' end 'PASS|FAIL|BLOCKED <evidence>'   # the last line of an AC counts
php <RUN-LOG> step <run> <n> '<phase>' skip '<reason>'             # a skipped phase: it goes into Caveats
php <RUN-LOG> step <run> 6f 'functional tests' end '<verdict> — <log>'  # the tests phase (check-phases: STEP 6f)
php <RUN-LOG> step <run> 7a cypress end '<verdict> — <log>'           # the Cypress E2E phase
php <RUN-LOG> step <run> 7b 'static validation' end '<verdict> — <log>'  # static; a 7b name with `review` is the review phase
```

`status checked` exits 2 until each of the `ACs=<N>` ACs has a PASS line. `check-report` exits 1 when
an AC row, the `<X of N> ACs green` count, an OPEN bullet or a skipped phase differs from the run files.

The step number takes a letter (`0c`, `7b`). Each further line of a text becomes one `  - <line>` line.
A call that writes prints no copy of the line; add `--verbose` to see it. A redacted secret is always
reported. `3`, `AC3` and `03` are the same AC: `iter` writes `AC=3`, and the counters and verdicts
use that form. `decision` and `status` lock `decisions.md` while they change it, so parallel calls
lose no line.
`iter` counts the iteration of each AC itself and exits 1 at iteration 10 — the hard failsafe of the
Step 7 loop. `status` refuses a value outside the list below. Exit 2: a value the format refuses, or no
run folder; nothing is written.

**What.** Log one line per step boundary (`| START`, `| END <one-line outcome>`), plus every result a
later reader would need:

- The Step 0 answers: quality bar, and which phases are on/off (an off phase explains a missing step later).
- **When a solution design with a Short implementation plan exists: one boundary line per task** (`STEP 4 — T3 | START` / `| END <verify result>`), not just per step — the task list is what the build executes from, so the log mirrors it.
- The resolved PRD source from Step 0c, the Step 0d scale envelope, and the AC checklist count from Step 1.
- The branch cut in Step 2.
- Each subagent invocation: which agent, for what, and its compact verdict — plus the file holding its raw output.
- **Every self-correct iteration** in Step 7 (`iter`): the AC, what was changed, and the outcome; the
  script adds the iteration number. This part of the log makes a stuck loop visible as a
  pattern, and it feeds the "stuck signals" judgement the step already makes.
- Each gate verdict: refresh, verification, Cypress E2E (or its logged skip reason), static validation, code review — `pass|fail` and the output file.
- The final AC tally and the user's commit-gate answer.

Record in `decisions.md` (`decision`) every fork you resolved without asking: the choice, the
alternatives rejected, and a one-line reason (e.g. *"Extended the existing price expander rather than
adding a plugin — the canonical chain already runs it for this AC"*). Record under **OPEN QUESTIONS /
RISKS** (`decision --open`) anything you proceeded past: PoC shortcuts, out-of-scope smells, BC risks, assumptions a human should
confirm, and **every spike/architect warning the user overruled** (with the predicted failure, so a later
diagnosis can match against it). This is the source for the Step 8 report's Caveats block — do not wait
until the end to write it.

**`decisions.md` opens with a two-line header**, read by tools that list a project's customizations;
`init` writes it from `--title`:

```
title: Stock shown as a number in store A and as an availability label in store B
status: in-progress
```

- `title:` — one plain sentence for a reader who does not read code: what a shopper or Back Office
  user sees change. No class, module or file names.
- `status:` — exactly one of `in-progress` · `built` (code done, refresh passed, not yet verified) ·
  `checked` (every AC verified green) · `partly: <what is still missing>` · `failed: <where it stopped>`.
  `init` writes `in-progress`; set the line with `status` at each gate that changes it: the Step 5
  refresh → `built`; Step 6/7 verification → `checked` or `partly: …`; a stop → `failed: …`.

**How.** Three rules:

- **Bulk output goes to a file, not into the log or your context.** A subagent returns a compact
  verdict; its raw output (screenshots list, page text, phpstan report, review findings) belongs in
  `$BUILD_DIR/<stage>-<n>.log`. Keep the `run.log` line to the outcome plus that filename, and read
  the file later only if you need specific lines.
- **Never log a step green that wasn't.** A skipped phase, a blocked verification, or an AC that is
  still red after retries is logged as exactly that. The Step 8 report is built from this log, so its
  accuracy depends on it.
- **Log the loop, not just the exit.** Step 7 can revisit an AC repeatedly; each iteration gets its own
  line. A log that shows only the final state hides the attempts that failed before it.

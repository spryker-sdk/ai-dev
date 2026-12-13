# The state file: `.ai-dev/demo-prep.md`

Same shape and same role as the wizard's `.ai-dev/project-setup.md`: the run **is** this file. Write it
with Write/Edit.

```markdown
---
version: 1
run_mode: collaborative                 # or autonomous — asked last (SKILL.md, Run modes); governs cadence between phases only
answers_source: brief                   # where the demo came from — brief | script | paste. Never `proposed`:
                                        # this skill does not invent a demo. The first write of this file
                                        # waits until the preparer has seen and confirmed the routing table.
answers_confirmed_at: 2026-09-22T11:04:00Z   # required — the moment the preparer confirmed the routing table (phase 2).
                                        # Written only by that confirmation, never pre-filled. Its absence means the
                                        # routing was never agreed: resume re-shows the table instead of adopting the file.
up_front_confirmed_at: 2026-09-22T11:12:00Z  # the moment the one-sitting answers were confirmed. The demo fast path
                                        # copies it into project-setup.md's answers_confirmed_at.
customer: <name>
purpose: demo                           # from demo-intake — demo | project
platform: b2b-marketplace               # the literal composer.json name's flavour, from demo-intake §1
audience: both                          # business | consumer | both — from demo-intake §1; one clone serves all three
source: https://www.<customer>.com
brief: briefs/<customer>-brief.docx     # where the supplied demo lives — the file, or `pasted in chat`
entry_phase: 1                          # the phase this run started at (SKILL.md, Skip-ahead)
gaps_accepted: []                       # phase 4 and 6 gaps the preparer accepted, by needs-list line
up_front:                               # the one sitting (SKILL.md, Run modes) — delegates read these instead of asking
  products: []                          # names or URLs; [] = pick from the story. Key present = answered, never re-asked
  reference_sites: [https://www.<customer>.com]  # the look is matched to these; default = the intake's source URL
  shop_name: <name>                     # demo fast path — unmodified demoshop only
  stores: [{ country: DE, languages: [de_DE], currency: EUR }]
  sample_products: keep                 # keep | replace | trim: [<category>, …]
  handover_format: html                 # html | markdown — demo-run-sheet §0's two options
  harvest_root: ../<customer>-harvest/  # harvest-source-materials §1 — derived, shown at the confirmation
---
## Steps
<!-- status: pending | in-progress (+ progress note) | done | skipped (+ reason) | failed (+ where) -->
| phase | step | status | note |
|---|---|---|---|
| 1 | demo-intake | pending | |
| 2 | requirements | pending | (this skill — the confirmed routing table, then the needs list phase 4 harvests against and phase 6 accepts against; stamps answers_confirmed_at) |
| 3 | match-reference-design (spec) | pending | (before harvest — it sizes the editorial imagery) |
| 4 | harvest-source-materials | pending | |
| 5 | build (project track) | pending | (project-data · define-stores · translate-content · match-reference-design · boot-and-verify) |
| 6 | rehearsal | pending | (pass/gap per beat in .ai-dev/rehearsal.md) |
| 7 | demo-run-sheet | pending | |

## Decision log
<!-- One terse entry per decision: the phase, what was decided, the evidence, the alternatives rejected,
     and how to reverse it. A routing call the preparer overruled belongs here too — it is why the
     next table is shaped the way it is. Same file role as the wizard's .ai-dev/decision-log.md; keep
     it here so one demo reads as one artifact. -->

## Required follow-ups
<!-- Durable cross-phase handoffs, written by the phase that finds one and read by the phase that needs it. -->
```

## Rules the file follows

- **The first write waits for the routing confirmation.** Write `.ai-dev/demo-prep.md` only after the
  preparer has confirmed the routing table with one structured question (phase 2). The demo fast path writes
  `.ai-dev/project-setup.md` with `answers_source: demo-prep` only when `.ai-dev/demo-prep.md` carries
  `up_front_confirmed_at`.
- **The phase-5 step skills wait for `answers_confirmed_at`.** Do not start `project-data`,
  `define-stores`, `translate-content`, `brand-project`, `boot-and-verify`, … while the state file
  carries no confirmation stamp: phase 2 is not closed, so close it first. Never write the stamp without
  the confirmation.
- **A step is `done` only with its evidence, and only
  `php $WZ/wizard-step.php done <step>` writes it** (`$WZ`: `SKILL.md` → Locations). It checks
  `build` → a verdict of its owner for each id of `.ai-dev/verifier-acs.md`, the list that `boot-and-verify`
  builds with `verifier-acs.php`: a `script` id needs its verdict in `.ai-dev/verifier-script.json`
  (`verifier-run.php`), not older than the last rebuild log (after a script BLOCKED, the verifier verdict
  counts); a `verifier` id needs a `VERDICT <ac>: PASS|FAIL|BLOCKED` line in `.ai-dev/verifier-report.md`
  (more ids there are added ACs and are accepted). On a clone with no `.ai-dev/project-setup.md` there is no list: pass `--expect <N>` and number
  the ACs 1..N; then each of 1..N needs a verdict and no other id is allowed. A FAIL or BLOCKED
  refuses `done` unless `--deviations` names it as `AC <id>`, and so does an id of the list without a verdict; two lines that disagree for one AC are a
  finding; a report older than the last rebuild log is out of date), and a `.ai-dev/design-acceptance.md` newer than the newest
  template or style edit and the last rebuild; `rehearsal` → `gate --strict`, `.ai-dev/rehearsal.md`
  with no pending beat, one row for each `### <id>` of `## Needs` and no other row, each result `pass`,
  `pending`, `gap: <text>` or `blocked: <text>`, written after the last rebuild, each with its verdict in
  `.ai-dev/rehearsal-verifier-report.md` or `.ai-dev/rehearsal-rewalk-report.md` under the rules of
  § Rehearsal re-walk (no `## Needs` section is a
  finding; and the same design-acceptance rule); `demo-run-sheet` → `gate`, `.ai-dev/demo-handover-report.html` or `.md` and
  `handover-check.php` (structure, points, status), and each `gap:` or `blocked:` beat id in `gaps_accepted`
  (an entry starts with the beat id, for example `B2: approval mail`; a flow list `[…]`, also over several
  lines, or a `- ` block list). `--state` names a file inside `.ai-dev/` only. It appends the evidence to
  `.ai-dev/evidence/<step>.md` and the END line to `.ai-dev/run.log`; a failed check leaves the row
  `in-progress (<what is left>)`.
- **An autonomous run does not end its turn early.** While `run_mode: autonomous` and the Steps table
  has a row that is not `done` or `skipped`, the Stop guard (`hooks/guard-stop.php`,
  [`hooks/README.md`](../../../hooks/README.md)) keeps the turn going; it lets the turn end on a question
  only the preparer can answer, a `NEEDS YOU:` line, or a structured question.

## Rehearsal re-walk

The first walk writes `.ai-dev/rehearsal-verifier-report.md`. After a fix batch, a re-walk covers
only the beats that can have changed. Three files hold the record:

| file | written by | content |
|---|---|---|
| `.ai-dev/rehearsal-verifier-report.md` | the verifier, first walk | one `VERDICT <beat id>: …` line per beat |
| `.ai-dev/rehearsal-fixes.md` | this skill, one line per fix | `FIX <beat id>[, <beat id>…]: <what changed>`, or `FIX none: <what changed>` |
| `.ai-dev/rehearsal-rewalk-report.md` | the verifier, re-walk | one verdict line per re-walked beat |

Record the fix batch:

- Write one `FIX` line for each fix, at the line start, with no Markdown. Name every beat whose pages
  or data the fix touches. Use `FIX none:` only for a fix that touches no beat.
- Add lines to the fix log. Never remove a line: a later re-walk covers every beat the log names.

Brief the re-walk:

- Hand the verifier the beats that are not PASS in the first-walk report, plus every beat the fix log
  names. List the other beats as "not re-walked"; they keep their earlier verdict.
- Name `.ai-dev/rehearsal-rewalk-report.md` as the report path. Each re-walk writes the file anew.
- After the walk, update the beat rows in `.ai-dev/rehearsal.md`. Below the table, list the
  "not re-walked" beats.

`done rehearsal` and `close` merge the verdicts: a re-walk verdict wins, and every other verdict is
kept. The evidence file names the re-walked and the "not re-walked" beats, and the count of needs
with a verdict. They refuse:

- a kept verdict from a report older than the last rebuild log (`.ai-dev/boot.log`,
  `.ai-dev/reset.log`). A full rebuild or a data reset makes all earlier verdicts out of date: walk
  every beat again;
- a beat the fix log names without a verdict in a re-walk report written after the fix log;
- a file under `src/`, `config/`, `data/`, `frontend/` or `public/` that changed after the oldest
  report in use and after the fix log: add its `FIX` line, then re-walk the beats it names;
- a re-walk report older than the first-walk report, a `FIX` line in another form, and a beat id
  that is not in the needs list.

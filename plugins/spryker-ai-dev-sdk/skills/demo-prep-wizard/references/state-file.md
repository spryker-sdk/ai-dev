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
  `build` → `--expect <N>`, the count of ACs handed to the verifier (numbered 1..N), and
  `.ai-dev/verifier-report.md` with a `VERDICT <ac>: PASS|FAIL|BLOCKED` line for each AC of 1..N (a FAIL or BLOCKED
  refuses `done` unless `--deviations` names it as `AC <id>`; two lines that disagree for one AC are a
  finding; a report older than the last rebuild log is out of date), and a `.ai-dev/design-acceptance.md` newer than the newest
  template or style edit and the last rebuild; `rehearsal` → `gate --strict`, `.ai-dev/rehearsal.md`
  with no pending beat, one row for each `### <id>` of `## Needs` and no other row, each result `pass`,
  `pending`, `gap: <text>` or `blocked: <text>`, written after the last rebuild, each with its verdict in
  a `.ai-dev/rehearsal-verifier-report.md` newer than the last rebuild (no `## Needs` section is a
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

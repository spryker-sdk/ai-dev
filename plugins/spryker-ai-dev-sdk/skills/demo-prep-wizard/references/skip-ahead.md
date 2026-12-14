# demo-prep-wizard — skip-ahead and resume

## Skip-ahead — this skill is usable from any phase

**A demo can start at any phase.** Infer from what the preparer said and supplied which of these they
are in (never a question), state the entry phase in one line, write it to `entry_phase`, mark the skipped phases `skipped (<reason>)` in the Steps table so
resume never lands on one, and start there.

| the preparer says | entry | what you still need first |
|---|---|---|
| "here is the briefing for the demo" | **1** | nothing |
| "a second demo on the project we already built" | **2** | the new demo's beats, from wherever they were supplied; the earlier run's `## Needs` block stays as prior art and is never overwritten |
| "here is the demo, what do we need" | **2** | nothing — the beats are the input, and phase 2 derives the needs from them |
| "I already have the material — build it" | **5** | the phase-2 needs list, even if you derive it in one pass: phase 6 has no acceptance criterion without it, and the harvest coverage gate is skipped by a preparer who has done the harvesting themselves |
| "we ran this before, continue" | **resume** | `php $WZ/wizard-step.php resume --state .ai-dev/demo-prep.md` prints `run_mode`, whether `answers_confirmed_at` is set and the first phase that is not `done`/`skipped`; continue from there |

**Resume rule (the same as the wizard's):** resume from the frontmatter **only when
`answers_confirmed_at` is present**. Without it the routing was never confirmed — say so in one line,
then re-show the table with the recorded rows as candidates. Without `up_front_confirmed_at`, re-run
the one sitting before any delegate starts. Resuming from a just-rejected state file treats it as an
accepted answer set and skips the re-asking entirely, which leaves deleting the state directory by
hand as the only way out.

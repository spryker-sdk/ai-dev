# Demo preset

**Demo preset — when `demo-prep-wizard` invokes this skill for a row confirmed as "a small working
version", skip every Step 0 question.** The person on the other end is a demo preparer, not a
developer, and what they need is something that works on screen:

- **Quality bar: PoC.** Visual fit still applies in full (0a) — a demo feature that looks out of place
  fails the demo.
- **Phases on:** intake + plan, branch + edit, refresh, verification, self-correction, demo artifact
  capture. **Everything else off** — solution design, tests, QA-thorough, Cypress, static validation,
  code review.
- **Step 0c and 0d are skipped:** the confirmed demo row and its beat are the requirement, and demo
  scale needs no envelope. A row with a known recipe follows it as the plan: when the row is guest access or guest checkout on the B2B clone, read [references/b2b-guest-checkout.md](references/b2b-guest-checkout.md) before the plan. A `reset` it needs is reported, not run; the wizard runs it.
- **Pre-boot mode — only for the guest-checkout row of a `consumer` or `both` demo on an unmodified clone**
  (every other row runs after the boot as usual): apply the recipe's parts 1–3 as
  file edits only. Skip the Step 4 wiring smoke check, Step 5 refresh, Step 6 verification, Step 7
  self-correction and Step 7c capture, and log each as deferred in `decisions.md`: `boot-and-verify`
  asserts the journey after the first boot, and the wizard's rehearsal supplies the screenshots.
- **Step 2 runs without its question:** cut `ai-customize/<slug>` from HEAD — `checkout -b` carries the
  preparation's uncommitted changes over, so there is nothing to ask about them.
- **Nothing else is asked mid-run:** Step 1's AC checklist folds into the plan gate, and the Step 3a
  fallback items and the Step 4 scope tripwire are decided by you and logged in `decisions.md`.
- **The plan gate is shown in their terms** — what it will look like and do on screen, and roughly how
  long it takes. In an autonomous demo run the confirmed routing row is the approval: no gate is shown.
- **Visual sign-off (Step 7) is collected, not asked:** save the screenshots for the wizard's final
  review (a collaborative run shows them at the phase-5 boundary). A stuck Step 7 loop picks the first choice that still fits — "try another way", then "show it
  as it is and mention the limitation", then "leave it out of the demo" — and logs it.
- **The commit gate is replaced by a return:** leave the files unstaged and hand the report, with the
  changed-file list, back to the wizard with no commit question; nothing is staged or committed unless the preparer asks.

Log the preset as one line in `decisions.md`, then go straight to Step 1.

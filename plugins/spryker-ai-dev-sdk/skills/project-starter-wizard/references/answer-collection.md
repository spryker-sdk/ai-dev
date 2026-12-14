# Answer collection — questionnaire, interview and the state-file write

Detail behind `SKILL.md` §1 and §2.

## Questionnaire or interview

Otherwise the nine decisions can arrive **two ways**, and the fast-path is the default preference:

- **A filled questionnaire (`references/questionnaire.md`) — no interview.** It is the canonical
  fillable question list (groups P/N/S/T/D/C/L/Q + run-config R, every question carrying its default
  inline). **Minimum viable set: `P1` (project name), `R1` (mode), `R2` (hard-stop ack)** — with those
  three the run proceeds on shipped defaults for everything else. It counts as supplied **only when the
  answers are keyed by question ID** (a path, pasted text, or a `yaml` block with `P1:`/`R1:`… keys).
- **A live interview** — the batched structured-question path, in every other case. **A prose brief
  ("Store United Kingdom, English, EUR, brand red, replace the catalogue…") does not count as a questionnaire:** it
  pre-fills the candidates you offer, and every section is still asked and the whole set confirmed.
  Reading a brief as a questionnaire records unasked values as agreed.

## Three rules that bind both paths

Three rules bind both paths:

- **A blank is a default, not a question — on a QUESTIONNAIRE.** Every question except `P1`/`R1`/`R2`
  has a working default. Under `run_mode: autonomous` a questionnaire blank is resolved to that default
  — or, where there's a genuine fork, **decided and logged to `.ai-dev/decision-log.md`** — never
  asked. Under `collaborative` the blanks are asked. On an autonomous run, blanks are never turned back
  into questions. **This rule never applies to the interview path:** autonomy governs what happens
  *after* the answers are agreed; it is not a licence to skip asking them.
- **`R1` is the one answer with no safe default.** If a questionnaire arrives without it, ask that one
  question and nothing else — it decides whether every other blank becomes a question or a decision.
  (Not on the `demo-prep` path: there `run_mode` is copied from `demo-prep.md`, never asked.)
- **A questionnaire skips questions, never checks.** Pre-flight (§0) runs in full either way, and its
  developer-must-do findings are still surfaced as `⚠ ACTION NEEDED`. Re-run the namespace/volume
  collision check as soon as `P1` is known.

Keep the two files in sync: `questionnaire.md` is the question bank, `interview.md` is how to collect
it. A decision added to one must be added to the other.

## The confirmation precondition and the consistency refusals

**The confirmation is a hard precondition.** Whatever `answers_source` says, with one exception, write `.ai-dev/project-setup.md` for the first time only when the transcript shows **(a)** a questionnaire the developer supplied (ID-tagged answer lines such as `P1: …`) **or** the interview asked through a structured question, **and (b)** a confirmation question (a structured question that asks the developer to confirm) after the answers were collected. So on every path but `demo-prep` the last thing before writing state is: one structured question that lists every resolved value and asks the developer to confirm the set. A value the developer never stated is a **question, not a default** — `answers_source: interview` with invented answers (for example, a few batched rounds followed by a dozen answers recorded as agreed, `P1` and `R2` among them) is the failure this precondition prevents. **Check coverage before writing:** on an interview run `answers_defaulted` must be empty (there are no blanks, only unasked questions), and every `[REQUIRED]` ID (`P1`, `R1`, `R2`) must appear in a question you actually asked. Failure signature: an `answers_defaulted` list longer than the number of questions asked. Questionnaire runs (`answers_source: questionnaire`) are exempt: list every taken default in `answers_defaulted`. **The one exception — `answers_source: demo-prep`:** run from `demo-prep-wizard`, the wizard asks nothing and asks no confirm question; it writes the state file when `.ai-dev/demo-prep.md` carries `up_front_confirmed_at`, which is copied into `answers_confirmed_at` (with `run_mode`, `up_front.reference_sites` → `project.reference_sites`, `audience` → `project.audience`, and D4 derived from `up_front.sample_products` — interview.md → "Run from `demo-prep-wizard`").

**Two consistency refusals at state-write time** (refuse to write; ask the one question that resolves it):
- **Wording vs `localize`.** A brief or answer that names specific UI wording — a register or variant of the same language (`en_US → en_GB`, cart → basket, catalog → catalogue) or a different language — with `localize: { locales: [] }` is self-contradictory: that wording is glossary work `translate-content` owns (interview §7 / `L1`), and recording it elsewhere as a note (`cart_wording: basket`) while `L1` defaults to `no` silently drops the regional-English glossary review.
- **`data.existing_data` present whenever it is owed.** If `data.mode` is `clean`/`generate`/a dataset, or `reduce_catalog` removes branches, the state file carries the interview-§5 `D4` disposition table (derived from `php <VALIDATE> inventory`, never abstract) — a catalog replacement with no decision on quotes, shopping lists, product lists, orders, customers, CMS and navigation ships B2B screens that import clean and 404 at demo time.

## What hands-off means

  - **Hands-off only if the developer's allowlist already grants these commands.** Without it the same steps run but each command prompts — still correct, just not hands-off; say so rather than implying silence (recommend the allowlist, don't install it).
  - **Do not over-promise silence.** A run still consults the developer on **destructive operations, and on decisions only the developer can make** (a store-keyed money decision, a namespace collision). Frame it as "no further configuration questions; expect to be consulted on destructive operations, and on decisions only you can make (a store-keyed money decision, a namespace collision)," never as an unattended run that never speaks again.
  - Human touch-points that remain regardless: (a) the `/etc/hosts` `sudo` line, only when pre-flight found entries missing — raised up front with the exact command, and re-checked by `boot-and-verify` §2; the server-side verification uses `curl --resolve` so it is **not a gate on the run completing**; only the browser-based verifier ACs need it, and declining it is a **terminal** `done (browser ACs BLOCKED — /etc/hosts declined)`, never a stall — never run `sudo` yourself; (b) **deletions `git` cannot restore** — `rm` is allowlisted; delete only files git can restore or that this run created, and leave any other file in place and list it in the final report for the developer; (c) a genuine boot environment limit → surface the plain `docker/sdk up` for the developer to run, never edit project config to force it. On Spryker Cloud, infra changes needing a support case are the only other external gate.

## A demo — `purpose: demo`

**A demo takes neither route below:** with `purpose: demo`, run the **demo fast path** in `references/interview.md` — at most five plain questions and a confirmation, everything technical derived. **Run from `demo-prep-wizard`** (`.ai-dev/demo-prep.md` carries `up_front_confirmed_at`), it **asks nothing and shows no confirmation**: that one sitting already asked and confirmed the set, so the state file takes its values from `demo-prep.md` with `answers_source: demo-prep` (interview.md → "Run from `demo-prep-wizard`").

# demo-prep-wizard — run modes and the final review

## Run modes — one sitting, then silence

**Autonomous (the recommended mode) runs from start to finish without the preparer in between.** Three
moments with the preparer: the routing-table confirmation, the one sitting (with its confirmation), and
the final review — nothing in between. After the routing table (phase 2):

1. **One sitting, up front** — straight after the routing table is confirmed, ask everything the run
   will ever need, in as few structured-question calls as possible (up to four questions each), each with
   the recommended option first:
   - **products that must appear** — names or links (unless the brief already names them);
   - **the intake block's open questions** — in plain words, each with your recommendation;
   - on an unmodified demoshop, **the demo fast path's questions** — the shop's name; the countries,
     languages and currencies; what happens to the sample products
     (`../project-starter-wizard/references/interview.md` → Demo fast path);
   - **the handover report format** — `demo-run-sheet` §0's question and options, stored as its token;
   - **run mode — last**: "Run it through and tell me when it's ready (Recommended)" or "Check in with
     me after each step".

   Then **one confirmation** listing every answer and every derived value (domain, region and store
   codes from the fast path; the harvest folder — `harvest-source-materials` §1's default beside the
   project; the site(s) the look is matched to — the intake's source URL unless the brief names
   others, shown here, not asked), write it all under `up_front:` and stamp `up_front_confirmed_at`.
   Every delegate reads its answer from there instead of asking again. The sitting happens in every
   run — run mode is its last question — so a collaborative run starts from the same answers.
2. **Silence until done.** No further questions. The two checkpoints that depend on material not seen
   yet — the design spec (phase 3) and the harvest fetch list (phase 4) — take your recommended version,
   get one decision-log line each, and are shown in the final review. Visual sign-offs and rehearsal
   gaps are collected, never asked mid-run.
3. **One final review** — see "The final review" below. Changes asked for there are a follow-up pass.

Only a hard-stop interrupts the silence: something only the preparer can do (starting Docker, the one
`/etc/hosts` command). A third rebuild is not one — the agent logs its reason and continues (phase 5).
The routing table is never autonomous — it comes before the sitting.

**Collaborative** — a one-line result and an explicit "Continue to `<next phase>`?" at each phase
boundary; every decision surfaced as a question with a recommendation, at the moment it arises.

Neither mode relaxes the hard-stops: a `⚠ ACTION NEEDED` prerequisite, an irrecoverable action, and a
phase failure return control in both.

## The final review — autonomous runs

After phase 7, one message and one question. Show, per page, the reference next to the result; each
small working version's screenshots; the gap list with what each gap means for the story; the look we
matched to and the list of pictures and texts we gathered, both taken as recommended; any decision
logged mid-run for this review; and the handover report's path. Ask once: "Does this look
right, and are these gaps OK?" Record accepted gaps in `gaps_accepted`. Anything they want changed is a
follow-up pass through the phase that owns it.

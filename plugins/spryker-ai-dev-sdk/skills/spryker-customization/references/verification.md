# Step 6b — per-case verification in full

After each verifier call, `php <skill-dir>/scripts/verdict.php [--expect <N>]` reads the `VERDICT <ac>: PASS|FAIL|BLOCKED` lines of
`.ai-dev/verifier-report.md`. An AC id has letters, digits, `.`, `_` and `-` only. Exit 0: every AC is PASS. Exit 1: an AC is FAIL or BLOCKED, a line reads as a verdict line but does not parse (indented, in Markdown such as `**VERDICT 2: FAIL**`, or `Verdict 2: fail`), or, with `--expect <N>`, an AC of 1..N has no verdict or an id is not in 1..N (`AC1` and `01` count as 1). Only `--expect <N>` detects a missing verdict. Log each verdict as a `verify AC=<ac>` step ([run-logging.md](run-logging.md)).

**If the QA-thorough phase is on** (default for MVP):

1. Invoke the `spryker-qa-coverage` Skill (via the `Skill` tool) and pass it the AC list from Step 1 **and the Step 0d scale envelope** — without the envelope its Scale/NFR bucket reports "no envelope provided" and the whole NFR chain silently degrades.
2. The skill returns a structured test plan with cases bucketed as Happy / Negative / Authorization / Corner / Scale-NFR — each case tagged with its lightest verification mode (DB / Console / API / Chrome / Mailpit / Queue-UI / Redis-UI).
3. **Order matters**: run **UI / Chrome cases first** for the Happy bucket (they cheap-fail if something visual is broken), then API/DB/Console cases, then Negative/Authorization/Corner, then the Scale/NFR measurements last (they need a working feature to measure).
4. **Login session reuse.** Group the Chrome cases by required user (Admin / Buyer / Buyer_With_Limit / Approver / Merchant user / etc.) and run each group back to back. The first verifier in a group logs in itself; each later one gets the hint *"the browser is already logged in as <user>"* in its prompt, checks the session, and skips its own login (saves ~5s per case). The main loop never logs in.
5. Invoke `spryker-verifier` per test case from the plan. Each case becomes its own green/red verdict with evidence.
6. **Functional tests** (facade-level codecept tests, when the tests phase is on) run **after** the UI verification cases — never before. If UI Happy cases are red, don't run functional tests; the feature isn't ready.

**If the QA-thorough phase is off** (default for PoC):

Invoke `spryker-verifier` per literal AC from Step 1 — no expansion. Order: UI ACs first, then API/DB/console ACs. Functional tests (if the tests phase is on) run last, after all UI ACs are green.

**In both modes, browser-driving cases run one at a time** — parallel verifiers share the browser's tab group and evict each other (the `spryker-verifier` agent definition). Only cases that drive no browser (API, DB, console) may be dispatched together in one message.

**In both modes**, if a verification needs test data that doesn't exist (a specific entity with specific attributes referenced by the case), invoke **`spryker-data-seeder`** first to seed the minimum entities, then run verifier.

**Write-path evidence rule (both modes, unconditional).** A write path is verified by reading the written state through a **different mechanism than the one that wrote it**. Concretely:

- Any import-touching AC asserts the **row delta** — expected count stated up front, `SELECT COUNT(*)` on the target table before/after. The importer's own console report is explicitly **not** acceptable evidence: a "Successful, 3 imported DataSets" line can be printed with zero rows written.
- Any search/KV-touching feature gets at least one case exercising a **non-import write path** (Back Office edit or direct facade call) asserting the index/KV updated — "import propagates" is not evidence any other write does, and an index that drifts on non-import writes drifts silently.

**Scale/NFR bucket (MVP, when the QA-thorough phase is on).** `spryker-qa-coverage` returns a fifth bucket that verifies the Step 0d scale envelope: the **query-count delta** on the primary flow (ES/DB round trips before vs after the feature), the **per-document index-size delta** multiplied out against the envelope, and the **import-path timing statement** (synchronous work inside import at envelope scale — state the math). Verdict rule: *all ACs green + NFRs unmeasured is reported as incomplete, not done* — the Step 8 report carries the NFR verdicts alongside the AC table.

## Cache pre-warm (before Step 6)

**Cache pre-warm before Step 6 fan-out.** Spryker's first hit to a page is slow (cold Twig template cache + cold router cache + ESI fragment fetches); subsequent hits are 5-10× faster. Before invoking the verifier on N cases, hit each unique affected page **once** with a plain HTTP request (`curl -sk -o /dev/null <url>`) to warm its cache — the main loop does not drive the browser. Throw the result away — it's just for warm-up. Pages to consider:

- Each Yves page the feature touches (PDP / cart / checkout step / customer area page)
- Each Zed BO page the feature touches (admin form / detail page)
- Each storefront page that displays the feature's data (homepage if a banner is there, etc.)

A 2-second warmup phase saves 5-10s per case afterwards, on every feature with multiple test cases.

## Step 6a: Frontend smoke check

**Before running any other verification or functional tests**, do a quick smoke check that the frontend is functional. Running facade-level tests or per-AC verification on a broken frontend wastes minutes on results that don't reflect a working feature (facade tests can pass even if the UI is broken).

Invoke `spryker-verifier` with a single "smoke" task:

- Navigate to the most-affected Yves page (the PDP, cart, or checkout step the feature touches).
- Navigate to the most-affected BO page (the admin form / detail page the feature touches), if any.
- For each, assert: HTTP 200 + no JS console errors + the bundle contains a sentinel from the new code (grep the built `yves_default.app.js` for a symbol from the new code).

**If the smoke check fails** (page 500s, JS console errors, missing bundle symbol):
- Stop Step 6 immediately. Do not proceed to the test plan / functional tests / verifier per case.
- Hand the failure context to `spryker-issue-diagnoser` (Step 7's diagnose-and-fix loop).
- After the diagnoser-and-fix loop converges, re-run the smoke check from the top of Step 6a.

**If the smoke check passes**, proceed to Step 6b.

Skip Step 6a only if the feature has zero Yves changes (pure BO / backend / console).

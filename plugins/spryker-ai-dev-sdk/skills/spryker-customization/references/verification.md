# Step 6a — frontend smoke check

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

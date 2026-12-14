# Smoke test mode

For **mid-development sanity checks** and **post-refactor regression checks** — "does this still work", "did my refactor break anything", "quick check the slice I just built". **No PRD needed** — derive the key paths straight from what the user changed or described (the file/area touched, the flow they name). The point is fast feedback, not a paper trail, so:
- **Do NOT save a checklist artifact and do NOT write the formal report.** Just run the checks and tell the user inline: a short pass/fail line per check with the evidence, and a one-line verdict ("looks good" / "this broke: …").
- Run only the **key paths**: the happy path for the touched area, plus the one or two checks most likely to regress (e.g. the authorization boundary, or whether published data still lands in storage). Skip the full corner-case sweep.
- Lean on the **lightest modes** (CLI / API / storage); reserve Chrome for flows whose UI actually changed.
- The bar is **"still behaves the same"** — favour catching regressions over hunting new edge cases.
- Open the reply by stating it's a smoke test (not full coverage), so the user knows what was and wasn't checked.

If a smoke test surfaces something serious, say so and offer to do a full QA pass on that area. When unsure which mode the user wants, default to smoke for "still works / refactor" phrasing and full for "QA this feature / test this PRD".

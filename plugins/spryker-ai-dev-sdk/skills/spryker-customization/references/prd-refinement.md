# PRD refinement items (Step 3)

- An AC that **conflicts with how Spryker actually works** (e.g. the PRD says behaviour X happens during checkout, but Spryker's checkout pipeline orders things differently).
- A **PRD term that has multiple meanings** in Spryker context (e.g. "customer" could mean a `Customer` entity, a `CompanyUser`, or a `MerchantUser`).
- An AC that **looked simple but has hidden complexity** once you know the canonical pattern (e.g. a "show value X on the cart" AC that turns out to need a publisher event the PRD didn't mention).
- **Multiple legitimate implementation paths** the PRD doesn't pick between (e.g. a value can live on the abstract product or the concrete product — both work, with different trade-offs).
- **An AC asserting a state the framework cannot construct.** For any criterion that asserts a *state* rather than a *transition*, ask: *"in the system as it actually works, can this state be reached at all?"* — and answer it with a grep or a probe now, not with a verifier run later. (For example, "two same-SKU cart lines merge" is unreachable when the framework stamps a random group-key prefix on each line — two greps disprove it, where a verifier FAIL would push correct code to be "fixed" against an unreachable test.) An unreachable AC is a PRD refinement item for the user, never a build target.

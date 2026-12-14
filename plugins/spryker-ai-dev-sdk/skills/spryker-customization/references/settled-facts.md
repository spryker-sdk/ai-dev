# Settled reference facts (Step 3)

**Settled reference facts — do not re-derive them, and never assert the opposite.** Each is easy to get wrong from memory:

- **A CMS block's content is per locale (the glossary mapping); its visibility is per store (the block↔store relation). There is no per-store content dimension.** So "different text per store" is a **second block** — its own key, its own store row, its own slot row — never a per-store variant of the existing one.
- **Turning a marketplace demoshop into a plain B2B shop has a canonical script shipped in the repository root** — an uninstall-marketplace script plus its JSON config. **Read it and work from its lists**, rather than removing import entities ad hoc. Removing a single import entity by hand can silently strip every marketplace payment method from checkout.
- **A permission gate blocking a persona is enumerated, not fixed one at a time.** List **every** capability check on the affected page — templates **and** controllers — and decide each one **before the first edit**. Granting one permission at a time misses the controller-level check that bypasses the helper entirely.

## Contradicting expert answers

**When a follow-up expert answer contradicts an earlier one, neither is accepted on argument — the cheaper runtime probe decides** (one live query against the index/DB settles most such disputes in seconds). Log the contradiction and the probe result in `decisions.md`. A second research pass that reverses the first is a signal to test, not a decision: a query shape shipped on reversed reasoning can make every search return 0 results.

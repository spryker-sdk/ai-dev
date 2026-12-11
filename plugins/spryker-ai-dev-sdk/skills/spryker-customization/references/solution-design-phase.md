# Step 3a: Solution design phase — when the phase is off

## When the phase is off

**When the phase is off** (logged skip), four of its checks survive as single items in the Step 3 consolidated questions; each is cheap:

- **Search/KV-touching feature** → the one-question P&S assessment: is propagation needed at all (is the data read from Yves/Glue, and is staleness tolerable — product data yes, credentials/authorization state never), what staleness window, and which single mechanism (event-behavior-plus-subscriber vs deliberate direct publish)?
- **Per-actor data isolation** → where is the trust boundary enforced, named per entry point (Yves controller, API Platform, Glue, suggestion/count paths, core re-entrant calls)?
- **Multi-store write sequence** (DB + index, DB + KV, delete + publish) → the transaction boundary, or an explicit "non-atomic + recovery path" statement.
- **A new module, or new persistent names** (table, index/KV field) → the two-line `Modules:` / `Names:` header from the solution design's implementation plan (one module unless justified in writing; platform-entity names; domain word over mechanism word; one concept = one guessable name across PRD/module/DB/index) — as a consolidated-questions item the user confirms.

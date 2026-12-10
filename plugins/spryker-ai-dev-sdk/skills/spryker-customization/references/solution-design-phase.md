# Step 3a: Solution design phase

## When the phase is on

When the Solution-design phase is on (Step 0b), the design is authored by an **architect that is not the implementing context**: dispatch a **fresh subagent** (`general-purpose` — never a fork; a fork inherits the forming implementation bias, and an author can't see its own gaps) with the brief and template in [references/solution-design.md](references/solution-design.md). Hand it: the PRD + `.refs.md`, the approved tech spec from Step 0c **if there is one**, the Step 0d scale envelope, the Step 3 **Namespace-resolution block and `Convention:` line** (the plan's class list is checked against both), the feature-expert findings, the project `CLAUDE.md` **if the project has one** (a plugin-only install does not), and **this project's actual wiring** (`ApplicationServices.php` / DI registrations — read, not assumed; a wrong entry there takes the whole project down). When the project has an `architecture/` folder, the architect also reads `02-constraints.md`, `05-building-block-view.md`, and existing ADRs before designing, and writes the plan as `architecture/04-solution-designs/sd-XXX-<feature>.md` (the folder's own Solution Design template); otherwise it writes `$BUILD_DIR/solution-design.md`.

The architect has **authority to reject** the approach on scale or code-volume grounds and demand a re-cut; its verdict goes to the user at the plan gate, never around them. Step 4 starts from the **approved** solution design and **executes its Short implementation plan task by task — re-reading the task from the document before starting it, not from memory of the whole design**; deviating from it mid-build is a logged decision that must be re-surfaced, not silently absorbed.

## When the phase is off

**When the phase is off** (logged skip), three of its checks survive as single items in the consolidated questions below; each is cheap:

- **Search/KV-touching feature** → the one-question P&S assessment: is propagation needed at all (is the data read from Yves/Glue, and is staleness tolerable — product data yes, credentials/authorization state never), what staleness window, and which single mechanism (event-behavior-plus-subscriber vs deliberate direct publish)?
- **Per-actor data isolation** → where is the trust boundary enforced, named per entry point (Yves controller, API Platform, Glue, suggestion/count paths, core re-entrant calls)?
- **Multi-store write sequence** (DB + index, DB + KV, delete + publish) → the transaction boundary, or an explicit "non-atomic + recovery path" statement.
- **A new module, or new persistent names** (table, index/KV field) → the two-line `Modules:` / `Names:` header from the solution design's implementation plan (one module unless justified in writing; platform-entity names; domain word over mechanism word; one concept = one guessable name across PRD/module/DB/index) — as a consolidated-questions item the user confirms.

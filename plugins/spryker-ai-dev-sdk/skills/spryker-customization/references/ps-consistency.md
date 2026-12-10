# P&S consistency check (Step 7b)

**P&S consistency check (any feature touching search or key-value storage).** Two greps, each a red finding if it hits:

```bash
grep -rn '<behavior name="event"' src/<Ns>/           # every hit needs a registered event subscriber consuming it
grep -rn '<Ns>\\Shared\\.*Events' src/ config/        # an events interface referenced only by its own declaration is dead code
```

A schema event behavior with no subscriber (or the inverse), or an events interface with zero consumers, means a **half-built propagation path**: events emitted that nobody reads, plus a synchronous publish bypassing the queue. Exactly **one** propagation mechanism ships, per the plan's §P&S decision (event-behavior-plus-subscriber, or deliberate direct publish) — never both half-present. A hit here goes back through the Step 7 loop, not into a comment.

# PoC collapse mapping (Step 3)

After receiving the canonical pattern from `spryker-feature-expert`, **before listing files in the plan**, produce a collapse mapping:

```
## PoC collapse mapping

Canonical pattern (from feature-expert):
- <Class A> — <role>
- <Class B> — <role>
- (...N canonical classes)

PoC implementation (collapsed):
- src/<Namespace>/.../<EntryPointClass>.php — absorbs roles of <A>, <B>, <C>
- (...as few classes as possible)

Total new PHP classes: <N>
```

**Justification check** on every class in the collapsed mapping: *"what would break if I inlined this into the entry-point class above, or into another class in this mapping?"*

- *"Nothing / just code organization"* → inline it.
- *"A real Spryker hook wouldn't fire / different framework lifecycle / two distinct registration points"* → keep it.

Interfaces, Facades, Factories, Calculators, Savers, Removers, Mappers, Adapters, FormHandlers etc. rarely survive the check in a PoC — they're organization, not function. There is no hard file-count limit, but if you end up with more than ~5 PHP classes for one feature, double-check that you didn't skip the justification on a couple.

- Do not produce MVP-grade ceremony when the chosen bar is PoC. If you have more than ~5 PHP classes in a PoC, you're building MVP — re-cut.

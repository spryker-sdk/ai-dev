# Scale envelope (Step 0d, MVP)

A design verified only against demo data can fail at customer scale (per-business-unit data indexed into every product's search document is fine at thousands of demo documents and `products × business units` at customer scale). Before intake, establish the volumes and NFR numbers the design must hold:

1. **Read the project's own numbers first.** If the project carries an `architecture/` folder, read `architecture/10-quality-requirements.md` — its Volume Planning table (Go-Live / +1Y columns) and Quality Scenarios answer most of this step without asking anything. Ask the user only for what's empty or missing: catalog size (abstract/concrete products), customers / companies / business units, the expected row count for whatever entity this feature introduces — **today and at go-live** — and the NFR numbers (search/page response time, index growth budget, import volume + frequency, concurrency). This step runs **after the PRD source is settled** (the feature-entity row needs the PRD); batch whatever must be asked into one round.
2. **No numbers from either source → the baseline volumes apply**, from [references/baseline-volumes.md](references/baseline-volumes.md), **upper bound**. The design floor is the Spryker baseline volumes, never demo-data reality. Where the `architecture/` folder is missing, or §10 exists but is empty, you may offer to create/seed it via the `architecture-prep` skill (`spryker-architecture` plugin) — if the plugin isn't installed or the user declines, keep the envelope in `decisions.md` for this run only, record the decline once, and don't re-ask on later runs.
3. **Emit the envelope as a forced-output block** — the same discipline as Step 3's Namespace-resolution block, for the same reason: a rule that must produce output cannot be skipped silently.

```
## Scale envelope

| Entity | Today | Go-live | Source |
|---|---|---|---|
| Abstract products | <n> | <n> | architecture/§10 · user · baseline default |
| Business units | <n> | <n> | ... |
| <this feature's own entity> | <n> | <n> | ... |

NFRs: search response ≤ <n> ms · index growth budget <n> · import <n> rows / <frequency> · concurrency <n>
```

The block lands in `decisions.md` and is re-read at the Step 3 plan gate and at Step 6 verification. Every data structure the plan proposes is judged against it (see Step 3's growth rule).

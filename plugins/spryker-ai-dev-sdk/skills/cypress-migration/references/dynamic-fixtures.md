# Step 8 — dynamic fixture constraints

**When authoring or porting a dynamic fixture, three non-obvious constraints of the `/dynamic-fixtures` DSL** (`testify-backend-api`) — invisible until a `#key` reference explodes at runtime:
- **A `#key` reference can only point at a helper that returns an `AbstractTransfer`/`ArrayObject`.** A scalar-returning helper is silently discarded and a later `#key` dies with `Undefined array key`. This rules out chaining on `haveCurrency`/`haveLocaleStore`/… (they return `int`) — resolve the store via `getAllowedStore` (returns a `StoreTransfer`) instead.
- **References are one level deep and can't index arrays** — `#store.countries.0` yields the whole array, not element 0.
- **Resolve shop facts through glue-backend `/dynamic-fixtures`, never storefront Glue `/stores`** — `glue` is an optional app (`configure-services` can disable it), so a suite that reads storefront Glue becomes unrunnable on a headless project; glue-backend is the one backend the suite can't run without. (Required header `Content-Type: application/vnd.api+json`; `application/json` returns a bare 404 that looks like a missing route.)

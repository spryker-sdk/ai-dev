# Files to edit — namespace and plugin stack rules (Step 3)

## Custom namespace

  - **Overriding something that already exists** → `src/<Ns>/…` **extending** the `Pyz` counterpart (extend core only when no Pyz counterpart exists). Editing the `Pyz` class in place fails silently: the higher-precedence namespace still resolves first, so **the Pyz overrides you just wrote are silently dropped** — nothing errors, the app keeps the old behaviour.
  - **Adding a method to a core facade that another module consumes through a bridge**, or wiring a new dependency → read [references/core-facade-extension.md](references/core-facade-extension.md) before that edit, and follow it (no new Bridge classes).
  - **Brand-new project code with no counterpart anywhere** (a new plugin, a new service, a new DependencyProvider override that `Pyz` never had) → also `src/<Ns>/…`. This is not an override case and has no `Pyz` sibling by definition; **the absence of a counterpart is not a reason to fall back to `src/Pyz`.**
  - **A sparse or near-empty `src/<Ns>/` is not evidence the namespace is unused.** On a new project it is *expected* to hold only a handful of files. Likewise, research output in which most verified paths are `src/Pyz/…` reflects what the demoshop shipped, not where *your* new code belongs.

## Plugin stack position

  - **Inserting a plugin at a fixed position in a parent's flat literal array** (a `get…PluginStack()` where the new plugin must sit between two named neighbours). **Decide this yourself, in this order — do not ask the developer; it is an implementation detail they have no context on:**
    1. **Follow the project's own pattern.** Grep the project layer for an existing override of a plugin-stack method and do what it already does. An established convention wins outright.
    2. **No pattern → `parent::` plus a positional insert** (splice/merge), anchored on the **named neighbour class**, never a numeric index — the parent's array is free to grow.
    3. **Only if the stack genuinely has to change wholesale → redefine the whole array** and move on. Note the divergence in the plan so an upgrade review can find it.
    Whichever route you take, it decides **this file only** — every other file still follows the precedence rule above.

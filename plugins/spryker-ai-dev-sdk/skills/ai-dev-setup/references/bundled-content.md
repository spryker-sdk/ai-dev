# Step 5 — bundled content

### How the bundled content is delivered

Source-of-truth content for both artifacts lives in the package install at `vendor/spryker-sdk/ai-dev/`:

- `vendor/spryker-sdk/ai-dev/data/agents/AGENTS.example.md` — the bundled project instructions template
- `vendor/spryker-sdk/ai-dev/plugins/spryker-ai-dev-sdk/rules/*.md` — the bundled rule files, in their untransformed source form

The package also ships an interactive console command — `docker/sdk cli console ai-dev:setup` — that walks through copying these into the project. **Prefer `ai-dev:setup` when it exists** so the package owns the placement logic. Some package versions do not ship it, or ship one that prompts in a way that doesn't fit the agent's per-artifact consent flow. Then fall back per the rule above: `cp` for `claude`, the sync script for `copilot` and `vscode`.

### Resolve the bundled-content source

`php <SETUP> instructions` reads the template from the project's own vendor folder (`config.vendor-dir` of `composer.json`, default `vendor/`), and exits 2 when the package is not installed. This is the source for the **project instructions file** only.

Two sources, and they are not interchangeable:

- **The instructions file** comes from the project's own `vendor/spryker-sdk/ai-dev/data/`. Never read it from `<plugin-root>`: that directory belongs to whichever project the harness
  happened to load the plugin from, which may be a *different* project on this machine.
- **The rules** ship inside the plugin, at `<plugin-root>/rules/`, and
  are installed by `<plugin-root>/scripts/sync-rules.sh` (Artifact 2). That is the correct source for
  them, and it is why the rules work before Composer has ever run. `<plugin-root>` is the parent of
  the `skills/` folder in the path reported as `Base directory for this skill:`.

Skills are out of scope for the onboarder. They load automatically through the plugin mechanism in both harnesses (the `spryker-ai-dev-sdk` plugin) and require no project-level copying.

### On pinning

Files copied from `vendor/spryker-sdk/ai-dev/data/` are pinned to `composer.lock` (whatever version Composer installed). They do not auto-refresh against `master`. If the user wants newer artifacts, they should run `composer update spryker-sdk/ai-dev` first, then re-run this skill in update flow.

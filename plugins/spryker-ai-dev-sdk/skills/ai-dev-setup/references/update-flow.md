# Update flow

Create `$SETUP_DIR` + `run.log` (see "Run logging" above) and record the harness and mode decisions before jumping to Step 5.

When in update flow, **skip Requirements / Preflight / Step 1 / Step 2 / Step 3 / Step 4 entirely**. Jump straight to Step 5, but apply these overrides:

- The user is **refreshing**, not installing for the first time. Frame the prompts that way. Suggested phrasing for the instructions file: *"Refresh the project instructions file from the bundled content in `vendor/spryker-sdk/ai-dev/data/`? Choose overwrite (replace), merge (append missing sections), or skip."* For the rules: *"Refresh the rules folder from the bundled rule set? Choose overwrite (replace same-named files), merge (only add missing files), or skip."*
- The recommended default in update flow is **overwrite** (the user explicitly asked to refresh). Still ask for confirmation — never overwrite silently. But say "Default: overwrite — confirm with y, or pick merge / skip" rather than the conservative onboarding default of "keep yours".
- If the user wants the *latest from `master`* rather than what Composer has installed, instruct them to run `composer update spryker-sdk/ai-dev` first; the bundled content under `vendor/spryker-sdk/ai-dev/data/` will then reflect the new version. The skill itself only copies what's on disk — it does not fetch from GitHub.
- If the project instructions file does **not** exist when update flow runs, tell the user this looks like a first-time install and ask whether to switch to onboarding. Do not silently install.
- If the rules folder does not exist or is empty when update flow runs, same handling.
- **Artifact 3 is refreshed in update flow too, when the project's own hooks folder for this SDK exists** (a setup install; a plugin install gets the guard from the plugin). Re-copy `hooks/guard-stop.php`, `hooks/guard-rebuild.php` and `hooks/lib.php`, and **diff the `Stop` and `PreToolUse` entries of `hooks/settings.example.json` against the project's harness settings file** — report a matcher or command that is missing or different in the project, and offer to add it. Any other file in that folder, and any settings hook entry pointing at one, is outside this artifact: list them for the person to remove.
- The Final report in update flow only mentions which artifacts were refreshed (or skipped) and the bundled version copied from (e.g. `from vendor/spryker-sdk/ai-dev 0.5.0`). Skip the "what was installed (package + version)" and "MCP server registered" lines — those steps did not run.

After Step 5 completes in update flow, **stop**. Do not run anything else in this file.

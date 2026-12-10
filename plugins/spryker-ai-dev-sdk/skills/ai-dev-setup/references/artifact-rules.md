# Step 5 — Artifact 2 install

**To install or refresh**, run the script — never a plain `cp`, which skips the frontmatter transform:

```bash
<plugin-root>/scripts/sync-rules.sh --target "$(pwd)" --harness <claude|copilot>
```

`<plugin-root>` is the plugin directory holding this skill — the parent of the `skills/` folder in the path reported as `Base directory for this skill:` when this skill loaded. Substitute the literal absolute path. Pass `--harness claude` for Claude Code, `--harness copilot` for both Copilot CLI and VS Code.

What the script guarantees, so you can describe it accurately when asking:

- It **never overwrites a rule file a human has edited** — it compares each file against the sha recorded in the manifest, and files that differ are preserved and reported.
- To deliberately replace an edited rule with the bundled version, the user has to ask for it, and
  the flag is `--discard-local-edits`. Never pass that flag unless they did.
- It writes exactly what the console writes: `name`/`description` dropped for every harness, plus `paths` → `applyTo` (unscoped rules default to `applyTo: "**"`) for `copilot` and `vscode`.
- It prints one summary line: how many were added, refreshed, and left untouched. Put that line in `run.log` and in the report.

Ask before running it: *"Install the Spryker coding rules into `<rules folder>`? Locally edited rule files are preserved."* If the user says the rules should not be installed at all, tell them about the per-project opt-out — create `.ai-dev/no-rules-sync` in the project root and the session-start hook stops touching this project.

When the console command is available and the user prefers it, `docker/sdk cli console ai-dev:setup` does the same transform and is equally correct; check what it offers first:

```bash
docker/sdk cli console ai-dev:setup --help 2>&1 | head -20
```

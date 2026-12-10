# Final report

In **3–5 lines** tell the user:

- The harness that was detected or chosen, since every path below depends on it.
- What was installed (package + version).
- Which file was edited and how many consoles were added (state the *actual* file edited — Pyz or the project-namespace override).
- That the MCP server is registered under the project root folder name (state the actual name used) and in which scope (the harness's user-level config, `.mcp.json`, or `.vscode/mcp.json`).
- The outcome of Step 5 — list each artifact (the project instructions file, the rules, the stop guard + permissions) with one of: `added`, `overwritten`, `merged: <description of what was appended>`, `skipped (user declined)`, `skipped (already present)`, or `failed: <one-line reason>`. Name the actual paths written.
- ALWAYS highlight that the user must **restart their session** for the Spryker MCP tools to become available — Claude Code: `/exit` and reopen; GitHub Copilot CLI: quit and restart; VS Code: reload the window. The running session will not pick them up automatically.
- Name what **this run** changed, and say it needs nothing from the user: tracked `composer.json`, `composer.lock`, the `ConsoleDependencyProvider.php` actually edited, plus `.mcp.json` if one was written; untracked project instructions file, rules folder, `.ai-dev/`. **These are expected install artifacts and every skill tolerates them uncommitted — `project-starter-wizard` included, which recognises this exact shape and proceeds.** Committing them is optional housekeeping, not a step: mention it only in passing, and only alongside `.ai-dev/` in `.gitignore` (it is per-run log state). Never imply anything is blocked until they commit.
- Recommend where to go next, so the entry points are known — name them, never start them. Do **not** invoke, launch, or auto-continue into any of these skills; the user chooses if and when to run one.
  - New project from a demoshop clone → `/spryker-ai-dev-sdk:project-starter-wizard` is the recommended next skill.
  - Feature work on an existing project → `/spryker-ai-dev-sdk:spryker-customization` (from a PRD or acceptance criteria), or `/spryker-ai-dev-sdk:product-requirement-document` first when there is no spec yet.
  - Mention that the Spryker MCP tools only exist after the **session restart** above.
- Suggest setup improvements:
  - A PHP Language Server plugin for the harness in use — for Claude Code, `php-lsp@claude-plugins-official` (https://github.com/anthropics/claude-plugins-official/blob/main/plugins/php-lsp/README.md); for VS Code, the PHP Intelephense or PHP Tools extension.
  - Setup MCP server for Context7 to work with Spryker documentation https://docs.spryker.com/docs/dg/dev/ai/ai-assistants/context7-mcp-server
- As the **last line**, the absolute path to the run log (`$SETUP_DIR/run.log`), so the user can audit
  what ran, what was skipped, and why.

Do **not** print a long summary or restate the steps. The user can read the diff.

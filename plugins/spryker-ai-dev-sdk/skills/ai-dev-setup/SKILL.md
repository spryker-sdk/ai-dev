---
name: ai-dev-setup
description: "Sets up the Spryker AI Dev SDK in a project: onboarding (package, console commands, MCP server, instructions, rules), update, or rules-only. Use to install or refresh the SDK."
disable-model-invocation: true
user-invocable: true
---

# Spryker AI Dev Setup

## Only the coding rules? Run one command and stop

If the person asked only for the Spryker coding rules — to install, refresh or check them — run this and nothing else from this skill: no run log, no harness detection, no other steps.

```bash
<plugin-root>/scripts/sync-rules.sh --target "$(pwd)" --harness <copilot|claude>
```

- `<plugin-root>`: see **Locations** below.
- `--harness copilot` if you are GitHub Copilot (CLI or VS Code), `--harness claude` if you are Claude Code.
- Run it from the project root, show the person the one line it prints, and stop.

It never overwrites a rule the team has edited. Add `--discard-local-edits` only when the person explicitly asks to replace their edited rules with the shipped ones.

You set up the Spryker **AI Dev SDK** (`spryker-sdk/ai-dev`) in a Spryker project. The skill covers three related flows — first-time onboarding, updating bundled artifacts, and installing the coding rules alone — and infers which one the user wants. When fully onboarded, the project has:

1. The `spryker-sdk/ai-dev` package installed as a dev dependency.
2. Two console commands wired in `ConsoleDependencyProvider` (`McpServerConsole`, `AiToolSetupConsole`).
3. The AI Dev MCP server registered with the coding agent in use, so other sessions in this project can use Spryker-aware tools (transfers, OMS, module map, CSV/ODS, etc.).
4. (Optional) The project instructions file at the root and the Spryker coding rules in the harness's rules folder — see the artifact table in Step 5 for the per-harness names.

Everything downstream branches on **one** value: which coding agent is running this skill. Step 0 decides it; call it the **harness**.

**Locations.** `<SETUP>` is `<skill-dir>/scripts/setup.php`, where `<skill-dir>` is the path reported as `Base directory for this skill:` when this skill loaded. `<plugin-root>` is the plugin directory that holds this skill: the parent of the `skills/` folder in that path. Substitute them inline as literal absolute paths; never set a shell variable and never `cd`. Run it from the project root. Its modes do the fixed checks and edits of Steps 0–5 (`detect`, `install`, `mcp`, `verify`, `instructions`); `php <SETUP> --help` gives the flags, output and exit codes (0 good, 1 findings or a decision for the person, 2 could not run). It writes only inside the project, and each mode's detail to `.ai-dev/ai-dev-setup/<mode>.md`. It never runs a user-level `mcp add`: it prints the command.

---

## Run logging — what, when, how, where

Every run keeps a plain-text trail — the harness decision, the mode decision, which steps ran, what each changed, and what was skipped because it was already in place — in one per-run folder, `$SETUP_DIR = $(pwd)/.ai-dev/ai-dev-setup/<UTC timestamp>/`, with `run.log` inside it. **Run this skill from the project root** so that path resolves consistently regardless of where the harness started. It records what the steps do and changes none of them. The folder layout, line format and per-step log files: **[references/run-logging.md](references/run-logging.md)** — read it before creating `$SETUP_DIR`.

---

## Step 0 — Detect the harness

**Do this before anything else**, including the mode decision: the mode signals, the MCP registration
in Step 3, and the artifact names in Step 5 all depend on it. The check is cheap, read-only, and
ordered — first match wins.

```bash
php <SETUP> detect
```

The first line is `harness: claude`, `copilot` or `vscode` with the signal that matched
(`CLAUDECODE` or `CLAUDE_PROJECT_DIR` → claude; `COPILOT_HOME` or `~/.copilot` → copilot;
`TERM_PROGRAM=vscode` → vscode, which uses Copilot's artifacts). The same call also prints the
Requirements, the Preflight and Signal B (below), so it runs once.

**`harness: unknown`** → ask the user a structured multiple-choice question (use your harness's
question tool if it has one, otherwise ask in chat and wait for the answer): *"Which coding agent
are you running this in?"* with the options **Claude Code**, **GitHub Copilot CLI**,
**VS Code Copilot**, **other**. On *other*, ask which one and which artifact layout it expects;
if you cannot map it onto one of the three, stop and say so rather than guessing.

**Detection is best-effort, so always confirm before acting on it.** State the result in exactly one
line — *"Detected harness: GitHub Copilot CLI (COPILOT_HOME set). Correct?"* — and let the user
correct you. A wrong harness writes the right content to the wrong paths, which is worse than asking.

Record the harness and its signal, plus whether the user confirmed or corrected the guess, and
write them into `run.log` as the `HARNESS` line as soon as `$SETUP_DIR` exists (see "Run logging").
The `mcp`, `verify` and `instructions` modes take the confirmed value as `--harness <h>`.

Use the value everywhere below. `vscode` uses Copilot's artifacts (Step 5) but its own MCP config file
(Step 3) — where the two differ, this file says so.

---

## Mode selection — infer the flow before running anything

This skill operates in one of three flows. **Decide which one is appropriate before doing any work.** The decision uses two signals: (a) what the user said when invoking the skill, and (b) the current state of the project. Do not ask the user "which mode?" as a first question — pick the mode yourself and only confirm if genuinely ambiguous.

### Signal A — read the user's invocation

When the user invokes this skill, scan the message they sent (the prompt that triggered the skill, plus any words on the invocation line) for intent:

- Words like *"update"*, *"refresh"*, *"sync"*, *"pull latest"*, *"get newer"*, *"upgrade rules"*, *"refresh the instructions file"* → user wants **update**.
- Words like *"install"*, *"set up"*, *"onboard"*, *"add"*, *"configure"*, *"first time"*, *"new project"* → user wants **onboarding**.
- Words like *"just the rules"*, *"only the rules"*, *"coding rules"*, *"no setup"*, *"I don't have docker"* → user wants **rules only**.
- Bare invocation with no context (just `/spryker-ai-dev-sdk:ai-dev-setup` and nothing else) → ambiguous, use Signal B.

### Signal B — read the project state

`php <SETUP> detect` (Step 0) prints the project state for the harness: the package (from
`composer.lock`), the instructions file, the rule count in the rules folder (the Step 5 table), the MCP
entry named after the project folder (user level, `.mcp.json`, `.vscode/mcp.json`), and a `state:` line.

- **`state: fully set up`** (package, MCP server, instructions file, rules) → almost certainly an **update** request. The user has nothing left to onboard.
- **`state: nothing installed`** → onboarding.
- **`state: mixed`** (e.g. package installed but no instructions file) → onboarding, but the per-step idempotency pre-checks below will skip what's already in place.
- **`requirements:` names no `composer` on `PATH`, or no `docker/sdk`** → onboarding is impossible; this is a **rules-only** candidate. Say so and offer it.

### Decide and proceed

Combine Signals A and B:

- **A says update, B confirms (fully set up)** → run **update flow**.
- **A says update, B says nothing is installed** → tell the user "this project does not appear to be onboarded — `spryker-sdk/ai-dev` is not installed. Want me to run the full onboarding flow instead?" Wait for confirmation. Do not silently fall through.
- **A says onboarding, B says fully set up** → tell the user "this project already has the SDK installed and configured. Did you mean to refresh the instructions file and the coding rules instead?" Wait. Do not silently re-run onboarding.
- **A says rules only** → run **rules-only flow**, whatever B says.
- **A says onboarding or update, but B shows no Composer or no `docker/sdk`** → tell the user what is missing and offer **rules-only flow** as the thing that *can* run here. Wait for their answer; do not run a flow whose requirements cannot be met.
- **A is ambiguous or absent**, B fully set up → assume **update flow**, but state your assumption in one line and let the user redirect.
- **A is ambiguous or absent**, B nothing installed → assume **onboarding**, state your assumption in one line.
- **A and B disagree any other way** → state both signals and ask the user which flow they want.

### Update flow

When the mode is update, read `references/update-flow.md` before you start: it names the steps to skip and the overrides for Step 5.

### Rules-only flow

Run the command in **Only the coding rules?** at the top of this skill, show its line, and stop. It needs neither Composer nor `docker/sdk`. Mention once, without pushing, that full onboarding is available when the project has a running Spryker environment.

### Onboarding flow

Create `$SETUP_DIR` + `run.log` (see "Run logging" above) and record the harness and mode decisions before running Requirements.

Run all the sections below in order: Requirements → Preflight → Step 1 → Step 2 → Step 3 → Step 4 → Step 5. The per-step idempotency pre-checks (defined in the Preflight "Idempotency principle" paragraph) automatically skip work that is already in place, so this is also safe to re-run on a partially-onboarded project — the user does not need to manually pick "onboarding" vs. "update" to handle the partial case.

---

## Requirements (hard preconditions)

This onboarder **requires both Composer and a running `docker/sdk` environment**. Neither is optional:

- **Composer** is needed to install the `spryker-sdk/ai-dev` package (Step 1) and to inspect what is already installed.
- **A running `docker/sdk` environment** is needed to generate transfers, list console commands for verification (Step 4), and serve as the MCP server transport (Step 3 registers `docker/sdk console ai-dev:mcp-server` as the command the harness will invoke). If the container stack is not up, the MCP server registration will succeed on disk but the server will fail to start on every session.

Before doing anything else, verify both are available and functional: the `requirements:` line of `php <SETUP> detect` (Composer on `PATH` and its version; `docker/sdk` present and `docker/sdk help` runs). If either is missing or not running, stop the onboarder, tell the user clearly what is missing and ask them to remedy it before you continue — and offer the **rules-only flow**, which needs neither. **Do not start the containers or install Composer for the user** — these are state-changing on their machine and outside the scope of "onboard the SDK".

When the `requirements:` line names a missing Composer, a Composer older than 2.x, a `docker/sdk cli composer` wrapper, or a `docker/sdk` that is missing or not running, read `references/requirements.md` before you answer the user.

Only proceed past this section once both Composer and `docker/sdk` checks pass (or the user has explicitly waived a check with full awareness of the consequences).


## Preflight — confirm we're in a Spryker project and capture current state

The `preflight:` line of `php <SETUP> detect` checks, before anything changes, that `composer.json` has a `spryker/*` dependency and lists the `src/*/Zed/Console/ConsoleDependencyProvider.php` files. If either fails, stop and tell the user what's missing. Typical: just `src/Pyz/...`; some projects also have a higher-precedence override (e.g. `src/Acme/Zed/Console/ConsoleDependencyProvider.php`), which Step 2 handles. If none is found at all, the project layout is non-standard — ask the user where console commands are wired before continuing.

(The harness decision lives in **Step 0**, and the Composer and `docker/sdk` checks in the **Requirements** section above; both must already have happened before reaching this point.)

Report what you found in one short sentence before proceeding.

**Idempotency principle (applies to every step below).** Every step in this onboarder MUST first check whether its work is already done correctly. If it is, the agent skips the step, reports the existing state in one line ("already installed: X 1.2.3", "already wired: 2/2 consoles present", "already registered: <name>"), and moves on. If it is partially done, the agent narrates the gap and fills only the gap — never re-runs the full step blindly. The agent should be safe to run repeatedly on the same project without duplicating work, overwriting user changes, or producing different results between runs.


## Step 1 — Install the Composer package

**Pre-check (do this first).** `php <SETUP> install` prints the state of `spryker-sdk/ai-dev` (the version in `composer.lock`, and whether `composer.json` has it in `require-dev`), the generated `AiDev*Transfer.php` files and the console wiring of Step 2. `--outdated` adds the latest version (`composer outdated`, network).

- **Not installed** → the script prints both install commands: `composer require spryker-sdk/ai-dev --dev --ignore-platform-reqs`, and `docker/sdk cli composer require spryker-sdk/ai-dev --dev` when the project has `docker/sdk` (common in Spryker dev environments). Pick one based on what the user has been using in this session. If unsure, ask once.
- **Installed, up to date** → skip the install. Report: `spryker-sdk/ai-dev <version> already installed and up-to-date`.
- **A newer version is available** → tell the user the current version and the latest available, and ask whether to upgrade. Only run `composer update spryker-sdk/ai-dev` (not `require`) if the user confirms. If the user declines, keep the existing version and continue.
- **Not in `composer.json`** (rare — e.g. dependency-of-a-dependency) → tell the user and ask whether to add it explicitly to `require-dev`.

**Transfers.** When no `AiDev*Transfer.php` is generated (or the install just happened), run `docker/sdk cli console transfer:generate`. Success prints *only* the environment banner (`-->  DEVELOPMENT MODE`, `Region: … | Environment: docker.dev`): any other output (warnings, errors, stack traces) is a failure to surface. If `docker/sdk` is unavailable, ask the user to run `docker/sdk up`.


## Step 2 — Wire console commands: McpServerConsole, AiToolSetupConsole only

Spryker projects frequently put a project-namespace `ConsoleDependencyProvider` above `Pyz` (e.g. `src/Acme/Zed/Console/ConsoleDependencyProvider.php` extending `Pyz\Zed\Console\ConsoleDependencyProvider`). The class that actually runs is the *leaf* — the one no other ConsoleDependencyProvider extends. The `consoles:` line of `php <SETUP> install` names the file to wire and why:

- **One file** → that file. Standard case.
- **Several files, and every override above `src/Pyz/...` calls `parent::getConsoleCommands($container)`** → `src/Pyz/Zed/Console/ConsoleDependencyProvider.php`; the leaf's `parent::` chain surfaces the added consoles.
- **An override does NOT call `parent::getConsoleCommands`** → no target: wiring into Pyz would be silently invisible. Ask the user: wire the leaf directly (`--file <leaf>`), or add the `parent::` call to the override first.

It also reports, per console (`McpServerConsole`, `AiToolSetupConsole`), whether the `use` line and the registration are in place. A registration in a comment does not count. An import with an alias counts, and a new registration uses the alias. When another import holds the short name, the registration uses the full class name and gets no import. `php <SETUP> install --wire` (with `--file <path>` after the user chose) adds only the missing pieces: the `use` lines in sorted order and `class_exists()`-guarded registrations before `return $commands;`, so the project boots without the dev dependency (e.g. on production). That return must be the last statement of `getConsoleCommands()`; an early return or a method that ends another way is refused, and the line names the file for a hand edit. It never touches present lines. A method it cannot parse is left as it is, and the line says so: ask the user where to wire.

- **Both consoles already wired** → skip Step 2. Report: `ConsoleDependencyProvider already wires all needed ai-dev consoles — no changes needed`.
- **A removed console is wired** (`GeneratePromptsConsole`, `GenerateSkillsConsole`, `GenerateAgentsFileConsole`; the line starts with `removed:`) → the class is not in the package since 1.0.0, so an unguarded registration stops the boot. Tell the user and ask whether to remove the line. Do not silently delete.

State explicitly in one line which file was edited and why (the reason the line gives, e.g. *"src/Pyz/...; the leaf src/Acme/... calls parent::getConsoleCommands"*).


## Step 3 — Register the MCP server with the harness

This is what makes the live Spryker context (transfer structures, OMS transitions, module map) available to the assistant inside this project.

Two invariants hold in **every** branch below:

- **The MCP server name is the project root folder name** — the `basename` of the current working directory — so that developers with multiple Spryker checkouts on the same machine do not collide on a single shared entry in the harness's user-level config. Do not hardcode a generic name like `spryker-project`.
- **The trailing `-q` (quiet) is mandatory.** MCP servers communicate over stdio, and the `docker/sdk console` banner (`--> DEVELOPMENT MODE…`) would otherwise pollute the channel and cause the MCP handshake to fail.

First decide the **scope**, then pick the branch:

- **User-level** (the CLI `mcp add` commands below) — registers for this developer only, on this machine. The default for a solo setup.
- **Project-scoped** (`.mcp.json` at the project root) — checked into the repository and read by both Claude Code and Copilot CLI. **Recommended when the team shares the repo**, because every developer gets the server without re-running this skill. Offer it whenever the project is a shared checkout, and ask before writing a file that lands in the team's diff.

### Pre-check (do this first, in every branch)

`php <SETUP> mcp --harness <h>` reports whether the MCP server is already registered for this project and whether it works: the user-level entry named after the project root folder (Claude Code: the status from `claude mcp list`; Copilot CLI: its user MCP config, which has no health status), a stale entry that runs this project's `docker/sdk console ai-dev:mcp-server` under another name (e.g. `spryker-project` from an older onboarder run), the same in `.mcp.json` and `.vscode/mcp.json`, and an entry without `-q`. Three cases:

- **`connected`** → the MCP server is already registered and working. Skip the `mcp add` below. Report: `MCP server <name> already registered and reachable — no changes needed`. Still emit the session-restart reminder at the end of this step, because sessions started *before* this one will not see the existing entry either if they predate its addition.
- **`failing`** → **do not re-register yet.** Failing entries are almost always a downstream symptom of Step 1 (package not installed) or Step 2 (console not wired) not having run yet — both of which the onboarding flow has already addressed by the time you reach Step 3. Report `MCP server <name> exists but failing — will re-verify after Step 4`, skip the `mcp add` below, and let Step 4 decide. The `mcp` mode exits 1 for a failing entry, also after `--write`.
- **`no entry`** → proceed with the registration for your harness below.

A stale duplicate may shadow the new entry: flag it to the user and ask whether to remove it (the line gives the `mcp remove` command).

### Register for the harness

Read the file for the harness from Step 0, and only that file:

- `claude` → `references/mcp-claude.md` (Branch A).
- `copilot` → `references/mcp-copilot.md` (Branch B; Branch E for the Copilot cloud agent).
- `vscode` → `references/mcp-vscode.md` (Branch D).
- Project scope (`.mcp.json`), for every harness → `references/mcp-project-file.md` (Branch C).

### Important — session restart required

The `mcp add` commands write the registration to disk immediately, so the list command shows it right away. However, **the currently running session loaded its MCP servers at startup and will not pick up the new one**. The Spryker MCP server's tools (transfer lookups, OMS transitions, module map, etc.) only become available in a **new** session started after this step. Explicitly instruct the user to restart, in the form their harness needs:

- **Claude Code** — `/exit` and reopen, or open a new session in this project directory.
- **GitHub Copilot CLI** — quit and restart the CLI in this project directory.
- **VS Code** — reload the window (*Developer: Reload Window*).

If the new session still shows no Spryker MCP tools, check the harness's `mcp list` for an error status on the entry and inspect the output of `docker/sdk console ai-dev:mcp-server` for startup failures.


## Step 4 — Verify

```bash
php <SETUP> verify --harness <h>
```

If it exits 1, surface the failure and stop — do not silently continue. This check is also the source of truth for whether earlier steps' "skip — already done" decisions were correct: if a step was skipped because the agent believed it was already done but the verification here fails, the agent must go back and fix it rather than reporting success.

It runs `docker/sdk cli console` and expects exactly two `ai-dev:*` commands — `ai-dev:setup` and `ai-dev:mcp-server`. If one is missing, check Step 2 — the console is not wired (or wired behind a `class_exists()` guard that is failing because the class is actually unavailable, which points back to Step 1). If it reports `ai-dev:generate-prompts`, `ai-dev:generate-skills` or `ai-dev:generate-agents-file`, the project runs a package older than 1.0.0 with a removed console wired — flag it and offer to remove. It then checks the MCP entry named after the project root folder (`--name` for another name): `connected` at user level (`configured (not health-checked)` under Copilot CLI, which has no health status; the status text of `claude mcp list` goes to the detail file), or present in `.mcp.json` / `.vscode/mcp.json`, which must parse — the CLI list commands only show a project file once a session has loaded it.

When Step 3 deferred a failing entry, read `references/mcp-failing-entry.md` before you report this step.


## Step 5 — Install artifacts one by one (with user consent per artifact)

The onboarder installs up to three project-level artifacts: the **project instructions file** at the project root, the **Spryker coding rules** in the harness's rules folder, and the **permission rules** from the SDK's `hooks/settings.example.json` plus, for a project that does not use the plugin, its **stop guard and rebuild guard** (Artifact 3). The first two differ per harness.

### Per-harness artifact table

Authoritative values; they mirror `TOOL_ARTIFACT_MAP` in `src/SprykerSdk/Zed/AiDev/AiDevConfig.php`.

| Harness (Step 0) | Project instructions file | Rules folder and file names | Rule frontmatter |
|---|---|---|---|
| `claude` — Claude Code | `CLAUDE.md` at the project root | `.claude/rules/<name>.md` | `paths` kept as-is; `name` and `description` are dropped |
| `copilot` — GitHub Copilot CLI | `.github/copilot-instructions.md` | `.github/instructions/<name>.instructions.md` | `paths` becomes `applyTo`; `name` and `description` are dropped; unscoped rules get `applyTo: "**"` |
| `vscode` — VS Code Copilot | `.github/copilot-instructions.md` | `.github/instructions/<name>.instructions.md` | same as `copilot` |

Read the row for the harness from Step 0 and use it for the rest of this step. Everywhere below, "the project instructions file" and "the rules folder" mean that row's values.

**Install with the console or the sync script, never a plain `cp`.** Both rewrite the rule frontmatter per harness and produce identical files:

```bash
docker/sdk cli console ai-dev:setup
```

When the console is not available, the fallback is the **sync script** below, for every harness. A plain `cp` keeps fields the console drops, so the sync script sees the copy as locally edited and never refreshes it; under Copilot a `cp`-ed rule with a `paths:` key is also silently ignored — it looks installed and does nothing.

**Auto mode does NOT bypass Step 5 prompts.** Each artifact decision is a separate consent. Overwriting an existing custom instructions file or replacing files in the rules folder is a destructive action; ask even when the harness is otherwise configured for autonomous execution. (Adding a missing instructions file or populating an empty rules folder is not destructive — those can proceed on a clear yes/no.)

Read `references/bundled-content.md` when `php <SETUP> instructions` exits 2, before you copy an artifact by any means other than the console, `php <SETUP> instructions` or `sync-rules.sh`, and when the person asks where the content comes from or how to get newer content.

### Pre-check — what is already in place

Inspect the project so each per-artifact prompt below can include the current state:

- The project instructions file: `php <SETUP> instructions --harness <h>` compares it with the bundled `AGENTS.example.md`.
- Is the rules folder already populated? See Artifact 2.

### Artifact 1 — Project instructions file

Three cases from the `instructions` mode. `<instructions-file>` is the value from the table (`CLAUDE.md`, or `.github/copilot-instructions.md`). Each `--apply` runs only after the user's answer.

Read the paragraph for the case the mode printed (Case A `absent`, Case B `a bundled install`, Case C `custom`) in `references/artifact-instructions-file.md` before you ask.

### Artifact 2 — Spryker coding rules (may already be installed)

**Check before asking.** The plugin ships the rules as plugin data under `<plugin-root>/rules/`. A session-start hook offers to install them once per project and tool, but writes nothing by itself. Count the rule files in the rules folder from the Step 5 table:

- **The folder already holds the rule files** → the rules are installed. **Skip this artifact.** Report: `rules: already installed (<N> files in <rules folder>) — skipped`. Do not ask a question the user has nothing to decide.
- **The folder is missing or empty** → offer to install.

When the folder is missing or empty, or the person asked to refresh the rules, read `references/artifact-rules.md` before you ask: the command, what it guarantees, and the question to ask.

### Artifact 3 — Stop guard, rebuild guard + permission rules (permissions only on a plugin install)

**On a plugin install, skip copying the guard but still offer the `permissions` block.** When the `spryker-ai-dev-sdk` plugin is installed (the harness's plugin list names it — `claude plugin list` or `copilot plugin list`), the plugin's own hook files provide both guards without any project file; offer to merge only the `permissions` block of `hooks/settings.example.json` into the harness settings file. On a setup install, offer the whole artifact, and explain what each part does in one line:

The `permissions` block is Claude Code's format. Under Copilot there is no equivalent project file to merge it into, so on `copilot` or `vscode` state that the guard comes from the plugin and skip the permissions offer.

Before you offer any part of this artifact, read `references/artifact-stop-guard.md`: the one-line explanation of each part, and the install steps.

### Rules for running this step as a whole
- Ask in the order above (agents file → rules → hooks + permissions). Do not batch the questions into one combined prompt — each artifact is a separate decision.

- Ask in the order above (instructions file → rules). Do not batch the two questions into one combined prompt — each artifact is a separate decision.
- Only act on the artifacts the user approved.
- Each operation must complete cleanly before moving to the next.
- If a copy fails (permission denied, source missing), surface the actual error verbatim and stop — do not retry, do not auto-recover, do not proceed to the next artifact silently.
- If the user said no to all three, skip the rest of Step 5 and report that in the Final report.


## Final report

Read `references/final-report.md` before you write the final report, and follow it. In update flow, `references/update-flow.md` states what the report leaves out.

## What to refuse / escalate

When the harness stays unknown, `composer require` fails, `ConsoleDependencyProvider.php` is missing or cannot be parsed, the harness has no `mcp add`, or Composer or `docker/sdk` blocks progress, read `references/escalation.md` before you continue.

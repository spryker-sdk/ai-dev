---
name: spryker-refresher
description: "Runs the console commands that make changed code, schema, frontend or config take effect, in dependency order. Use after edits: 'regenerate transfers', 'rebuild the frontend'."
---

# Spryker Refresher

When invoked, this skill runs the post-change command chain for a list of touched files. The main session executes the commands directly — no sub-agent spawn.

This skill doesn't edit code. It doesn't decide whether changes are *correct*. It makes them *active*: codegen runs, caches clear, frontends rebuild, autoloaders refresh, the right warmups run.

**Examples of jobs this skill handles:**

- *"I just touched a transfer XML — refresh."*
- *"I edited a schema XML — refresh."*
- *"I touched some Twig templates and a Yves controller — refresh."*
- *"I added a new plugin registration — refresh."*
- *"After this build, run the full post-change chain for everything we touched."*

**Locations.** `$RF` is `<skill-dir>/scripts`, where `<skill-dir>` is the path reported as `Base directory for this skill:` when this skill loaded. Substitute it inline as a literal path; never set a shell variable and never `cd`. Run the script from the project root: it writes only under `.ai-dev/refresher/` in the project. It refuses a file there that is a symlink or resolves outside the project root (exit 2): remove the link, then call again.

**References.** Read a reference only when its case occurs, one at a time, with the built-in file read tool. Never read several references at the start.

## The two calls

1. **Plan.** `php $RF/refresh.php plan [<file>...]`
   - Files: the caller's list is best. Name each one as a path, or with its status: `A:<path>`, `M:<path>`, `D:<path>`, `R:<old>-><new>`. Without files the script takes the working tree and untracked files against `HEAD` (`--base <ref>` for another base, for example `--base HEAD~1` after a commit). When neither gives the list, ask.
   - `--symptom <name>` without files plans the symptom steps only; it does not read git.
   - It prints the commands in run order, each with the file and the mapping row that caused it, and writes `.ai-dev/refresher/plan.json`. `php $RF/refresh.php table` prints the mapping.
2. **Run.** `php $RF/refresh.php run` runs the written plan one time. Exit 0: every step exited 0 and no decision is open. Exit 1: a step failed, or the data gate stopped the run. Exit 3: the steps exited 0, but decisions are open, so the refresh is not complete.
   - Data gate: when the project has `.ai-dev/gate-baseline.json`, `run` runs `validate.php gate` of `spryker-import-tools` before the first data import or `docker/sdk up --assets` step. A gating finding stops the run before that step. A gate that does not run (no `validate.php`, no report) also stops the run. Fix the cause, run the gate again, then resume with the `--from <n>` that the run prints.
   - Assets fallback: when `/data/node_modules` is absent in the cli container, `run` runs `docker/sdk up --assets` in place of `frontend:yves:build`. The plan and the run announce it on their own line before it runs. Pass the announcement on to the caller.
   - `propel:install` and the frontend builds can run longer than the default timeout of a shell call. Run `run` in the background, or with a long timeout (10 minutes), or step by step with `--only <n>`.

Follow the decision lines of the plan and the error and closing lines of the run: each names its flag or next command.

**Full refresh (opt-in).** `php $RF/refresh.php full` prints the command; the script never runs it.
- Use it when a file needs a project step that the table does not have (see **No row matches**), or when the caller asks for it.
- Command: `docker/sdk up --build --assets`, inside `script`, in the background. It rebuilds the images, runs `composer install` and the `build`, `build-development` and `build-static*` sections of `config/install/docker.yml`, and starts the containers again. It takes much longer than the targeted plan.
- Before the command, run `php <skill-dir>/../spryker-import-tools/scripts/validate.php gate` from the project root. On a gating finding, do not run the command. Fix the finding and run the gate again.
- Announce the command and its expected duration before it starts. On a project that already carries real data, read the destructive-command gate in `boot-and-verify` §3b and ask first, unless the caller already decided. During first setup or on a demo clone, announce the command and run it.
- Data: this skill never adds `--data`. With `--data`, the stock install recipe drops every table and imports the demo data again. That is a decision for the caller under the destructive-command gate of `boot-and-verify`. Whether `up` without `--data` loads data depends on the Docker SDK version of the project: on a project with real data, check it before the command.
- It does not run CSV imports, the DMS queue drain, a queue worker restart or the phpstan cache clear: the plan's steps of those kinds still apply.

## Reading the plan

- **Needs a decision** — the plan holds these steps back until a flag gives the fact. Plan again with the flag the line names. For the stores of a DMS project, ask the caller when the store or region is not given — a store-less queue or publish command in DMS is a silent no-op (banner, exit 0, nothing processed), not a default.
- **Manual** — the skill never runs these. Put each into the report's caveats.
- **Skipped** — a recipe step for a Glue application the project does not have: report it as `skipped (no such Glue application)`.
- **No row matches** — the table has no command for the file. If the file needs a command, look for it in `config/install/*.yml`, confirm it exists in `docker/sdk console list`, and run it by hand as `docker/sdk console <command>` (Glue: `docker/sdk cli "vendor/bin/glue <command>"`; on macOS wrap a non-interactive call in `script -q /dev/null …`).

## What needs judgement

- **Install recipes** under `config/install/*.yml` are authoritative for this project's command spelling, flags and order. Read them. If a recipe orders the commands differently from the plan, run the plan's steps in the recipe's order with `--only <n>`. If a recipe spells a command or its flags differently, skip that step with `--skip <n>` and run the recipe's form by hand: `docker/sdk console <command> <flags>` (Glue: `docker/sdk cli "vendor/bin/glue <command>"`). Several data imports run in the order of the `data/import/**/*.yml` file that lists the most of them, else in the order of the files given; the plan names the source. Exception: the recipe never decides which Glue applications exist — `config/install/docker.yml` lists steps for `GLUE_STOREFRONT`, `GLUE_BACKEND` and the default application regardless of what the project runs. The script resolves them from `public/Glue*/index.php` and the deploy file.
- **`docker/sdk console list`** is the live source of what commands exist; `searchAlgoliaDocumentation` (Spryker MCP) or `https://docs.spryker.com/` via the web fetch tool is the fallback when a command's purpose is not obvious.
- **A stale template symptom.** A Yves template fix "does nothing" — the `.twig` is correct on disk AND in the container (`docker/sdk cli "cat /data/<path>"` shows the new markup), yet the page is the old one: plan with `--symptom yves-twig-stale` (and the file, when it is a new override) BEFORE concluding the change had no effect and writing a second fix; `up --assets` does not clear it. A Back Office template still stale after a clean refresh: `--symptom zed-twig-stale`.
- **Never delete `data/cache/Yves/<env>`** — that is the Symfony DI container, not the Twig cache; removing it mid-request gives transient 500s ("Failed opening required …/Container…"). The one case for clearing it is a stale container after generated-code changes: in that case only, read `../boot-and-verify/references/verify-gates.md` § "Class not found" triage.
- **Failure signature:** `ERR_MODULE_NOT_FOUND: Cannot find package '<x>'` from `vendor/spryker-shop/shop-ui/.../FrontendBuilder` during a frontend build is stale or incomplete frontend dependencies, not a code defect. Report it as a **pre-existing environment issue**. Fix: `frontend:project:install-dependencies`; if the project's `package-lock.json` lacks the package, propose a lock update for the user to approve. Do not edit source. The same applies when the run's frontend dependency check fails.
- **Failure signature:** phpstan reports `Call to an undefined method …LocatorLocatorInterface::<newModule>()` for a module that exists — the locator stub is stale, not a code defect. The new-module row regenerates it (`dev:ide-auto-completion:generate`, the project's install recipe runs it too — see `config/install/development.yml`) and clears the phpstan result cache, which keeps reporting the stale error after the stub is fixed.
- **Glossary import** (`data:import:glossary`) updates the Yves storefront translations only, not the Zed Back Office labels: those come from the translator CSV and `translator:generate-cache`.
- **A Yves build** ends with `webpack compiled successfully` in its log. Look for this line in the log of the build step.
- **DMS queue drain.** In DMS, `queue:worker:start`, `queue:task:start` and `publish:trigger-events` take the store as a prefix: `docker/sdk cli "APPLICATION_STORE=<STORE> vendor/bin/console <command>"`, once per store. A worker that exits at once with only the env banner while the queues stay full is a missing `APPLICATION_STORE`, not a broken publisher. Assert the drain, don't infer it: find the broker container with `docker ps --format '{{.Names}}'` (filter for `broker`; it is `<namespace>_broker_1` — never hardcode `spryker_broker_1`) and confirm `docker exec <broker> rabbitmqctl list_queues -p /<project vhost> name messages` fell to 0.
- **Data import manual items.** A removed row, or a changed value on `product-price`, `product-price-schedule`, `discount-amount` or `cms-block`, is not re-imported: those importers look rows up by value, so a re-import duplicates the row or fails on a unique key, and no importer deletes. They follow `project-data`'s reset ladder (`boot-and-verify` §3b) — out of scope here, since this skill runs no `reset`; report the file and hand it over.
- **`propel:install` after a `composer.lock` change** changes the database schema: say so in the report.
- **A deleted `*.schema.xml`**, or a schema diff against the base that removes a table or a column, gives a decision line and no `propel:install`: the command drops the tables and columns that left the schema. A diff that cannot be read gives the same decision. Ask the developer: restore what left the schema, or run `propel:install` by hand.
- **A `composer.lock` package name that is not `vendor/name`** gives a decision line: the plan does not read `vendor/` for it. Check `composer.lock`.
- **A failed step:** the caller decides retry vs hand-off to `spryker-issue-diagnoser`.

## Constraints

- Read source files only — never edit them.
- Destructive commands (anything from `destructive*.yml`, anything that drops, deletes, truncates or wipes data, schemas, indices, queues or storage, `docker/sdk reset`) are out of scope.
- Run only the commands the plan holds for the actual file list — never the full install chain. The one exception is the full refresh printed by `refresh.php full`, without `--data`.
- Use relative paths from the project root, and do not prepend `cd /absolute/path && …` to a command: the harness already runs in the project root, and a `cd` shifts the command to another allowlist pattern and causes permission prompts.

## Report to the caller

```
## Refresh Report
- Files touched: <list> (or "derived from git against <base>")
- Change classes detected: <the mapping rows of the plan, for example "transfer", "schema", "yves-assets">
- Plan: <the plan lines, or "see the run lines">
- Run: <the run script's lines, as printed>
- Failure (if any): the failing command, its exit code, the 20-line tail the run printed; suggested next step: hand to `spryker-issue-diagnoser`
- Decisions left open: <the plan's "Needs a decision" items not resolved>
- Caveats: the plan's manual items, for example: queue workers need a restart (publisher plugin changed); the storefront may need a browser hard refresh; after a DependencyProvider, `ApplicationServices.php` or other DI/container wiring change, a clean exit code does NOT prove the application still serves — run the wiring smoke check (one Back Office route + one backend-gateway route) before continuing: a stateful-plugin DI mistake exits 0 here and 500s every route at runtime.
```

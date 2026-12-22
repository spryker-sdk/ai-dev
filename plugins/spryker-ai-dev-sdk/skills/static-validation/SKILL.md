---
name: static-validation
description: "Runs Spryker static analysis (phpcs, phpstan, phpmd, eslint, stylelint, prettier) on the files changed against a base branch. Use after edits, before a commit, or for 'lint' or 'validate'."
---

# static-validation

Static analysis of **only what changed** against a base branch. Wraps the same tools the
project's Spryker QA / `package.json` use — **PHP**: `phpcbf`, `phpcs`, `phpmd`
(architecture-sniffer), `phpstan`; **frontend**: `eslint`, `stylelint`, `prettier` — all
executed inside the container via `docker/sdk cli`.

It replaces fixed, single-base validation scripts with a single flexible engine:

- **Any base branch** — `--base <ref>`, or auto-detected (`master` → `main` →
  remote default). Handles the diff via merge-base (`base...HEAD`) plus working-tree changes against
  `HEAD`, so staged and unstaged in-progress work is covered.
- **Worktree-aware** — resolves the current worktree's root with `git rev-parse --show-toplevel`
  for file/diff detection, and locates `docker/sdk` in the **main** working tree via
  `git rev-parse --git-common-dir` (a linked worktree doesn't contain the SDK-provided,
  untracked `docker/sdk`). Tools therefore run correctly from any worktree or subdirectory.
  In a linked worktree the container mounts the main checkout, so the run prints a notice: files
  changed only in the worktree must be committed/synced into the main tree to be analysed.
- **Module-level scope (PHP)** — `--scope module` detects the changed Spryker **modules**
  (`src/{Org}/{Layer}/{Module}`) and validates each whole module directory, not only the touched
  files. Files outside a module shape (e.g. `config/…`) stay as individual paths.
  Generated code (`src/Generated`, `src/Orm`) is always skipped.
- **Frontend, changed-only** — changed files are partitioned by extension and each linter runs on
  just those files (not the `**/*` globs in `package.json`): `.js/.ts` → eslint + prettier,
  `.scss/.css/.less` → stylelint + prettier, Merchant Portal component `.html` → eslint + prettier,
  other `.json/.html` → prettier. Each file is linted with the config **its surface's npm script
  uses** (see [Frontend surfaces](#frontend-surfaces)). `.twig` has no linter: changed templates are
  listed as *not analysed*. `--scope` does not apply to frontend files (always individual).
- **XML definitions** — a changed `*.schema.xml` runs `propel:schema:validate`, a changed `*.transfer.xml`
  runs `transfer:validate`. Both commands validate the **whole project**, so a finding can be in a file the
  change did not touch: report it as such. If the project does not register the command, the changed
  files are listed as *not analysed*.

**Delegated run.** A caller can run this skill in a sub-agent with a brief: changed files, acceptance criteria with decisions, run id and result format. The sub-agent runs every step and check of this skill. It returns only the result in the brief's format: verdict, files written, findings. The caller records the result. In a delegated run, each "report" or "tell the user" below goes into that result, and the brief can name the base.

**References.** Read a reference only when its case occurs, one at a time, with the built-in file read tool. Never read several references at the start.

## The command

**Locate the engine:** `<skill-dir>/scripts/static-check-diff.sh`, where `<skill-dir>` is the path
reported as `Base directory for this skill:` when this skill loaded — that line is correct for every
install. `$SCD` below is shorthand for that path — substitute it inline as a literal path;
**never set a shell variable and never `cd` to the skill directory**.

**Run it from the Spryker project root** (the directory containing `docker/sdk`), or point it at the
project with `--repo`. The project to validate comes from your working directory or `--repo` — **never**
from wherever this skill happens to be installed (plugin cache, marketplace install, git clone, or a
Composer `vendor/` tree). Running with the skill directory as cwd is refused with an actionable error.

```bash
# From the project root (preferred):
bash "$SCD" [options]

# From anywhere, naming the project explicitly:
bash "$SCD" --repo /path/to/project [options]
```

| Option | Meaning |
|---|---|
| `-r, --repo <path>` | Project root to validate. Defaults to the current working directory's git repo. Also reads `$STATIC_CHECK_REPO`. |
| `-b, --base <ref>` | Base branch/ref to diff against. Omit to auto-detect. Also reads `$STATIC_CHECK_BASE`. |
| `-w, --working-tree` | Validate ONLY uncommitted + untracked changes against `HEAD` — no base ref. **This is the right mode for a fresh branch whose work is not yet committed** (the normal shape mid-build, e.g. `spryker-customization` Step 7b before the commit gate). Mutually exclusive with `--base`; errors on a clean tree instead of passing vacuously; the run output states the mode so the narrower coverage is explicit. |
| `-s, --scope <mode>` | `files` (default) or `module`. PHP grouping only — frontend files are always individual. |
| `--tools <list>` | Comma subset of `phpcbf,phpcs,phpmd,phpstan,schema-validate,transfer-validate,eslint,stylelint,prettier`. Default is every tool **except `phpcbf`**, which mutates source and is therefore opt-in via `--fix` or by naming it here. |
| `--fix` | Autofix where supported: adds `phpcbf` to the tool set, and switches `eslint`/`stylelint` to `--fix` and `prettier` to `--write`. **Rewrites files.** Also via `STATIC_CHECK_FIX=1`. |
| `--include-tests` | Also analyse test files. Applies to phpcs/phpcbf **and** the frontend linters (phpmd/phpstan always skip tests + config). Off by default: the run then prints how many changed test files phpcs skipped. Report that number. |
| `--dry-run` | Print the resolved base, scope and per-tool paths; run no tools. |
| `-h, --help` | Usage. |

Exit code: `0` = clean (or dry-run / nothing changed), `1` = **code violations** found, `2` = usage
error, environment error, **or a tool that failed to run**.

Exit `0` is not full coverage: changed files no tool analysed (Twig, an XML file whose console command is not registered, eslint *"no matching configuration"*,
a surface with no config) are listed under *"Changed files NOT analysed"*, and the verdict then reads
*"passed for the files it analysed ONLY"*. Report those files as unlinted, never as clean.

**Exit 2 is not a code finding.** If a tool crashes before analysing anything (missing `src/Generated`,
missing `node_modules`, unresolvable config), the script says so explicitly and names the tool. Do **not**
report those as violations and do **not** try to "fix" code for them — resolve the environment and re-run:
`docker/sdk cli console transfer:generate` for `src/Generated`, `docker/sdk cli composer phpstan-setup`
for `src/Generated/Client/Ide/AutoCompletion.php` (phpstan's bootstrap file — `transfer:generate` alone
does **not** create it), `docker/sdk cli npm install` for `node_modules`. An unknown `--tools` name and a
base that resolves to the same commit as `HEAD` are also exit 2 — both would otherwise analyse nothing
and look like a pass. When that same-commit guard fires and the working tree carries uncommitted or
untracked changes, the error names the fix: re-run with `--working-tree` to validate exactly those.

### Environment overrides

Tool config and the base branch can be overridden via env vars (project defaults apply otherwise):

| Env var | Default | Overrides |
|---|---|---|
| `STATIC_CHECK_BASE` | auto-detect | Base branch/ref (same as `--base`). |
| `STATIC_CHECK_PHPCS_STANDARD` | `phpcs.xml` | phpcs/phpcbf ruleset. |
| `STATIC_CHECK_PHPMD_RULESET` | `phpmd.xml` | phpmd ruleset (project-level; falls back to `vendor/spryker/architecture-sniffer/src/Project/ruleset.xml` when absent). |
| `STATIC_CHECK_PHPMD_PRIORITY` | `4` | phpmd `--minimumpriority` (project-level baseline). |
| `STATIC_CHECK_PHPSTAN_CONFIG` | `phpstan.neon` | phpstan config file. |
| `STATIC_CHECK_PHPSTAN_LEVEL` | `6` | phpstan level (matches `phpstan.neon`). |
| `STATIC_CHECK_FIX` | `0` | `1` = autofix mode (same as `--fix`). |
| `STATIC_CHECK_REPO` | cwd's git repo | Project root to validate (same as `--repo`). |

```bash
STATIC_CHECK_PHPSTAN_LEVEL=6 bash "$SCD" --tools phpstan
```

## Frontend surfaces

When the change holds a Yves, Merchant Portal or Back Office frontend file, read [references/frontend.md](references/frontend.md) § Frontend surfaces and § Frontend caveats before you run or report the check.

## How to use it (agent workflow)

1. **Preview first** with `--dry-run` to confirm the base branch and the exact targets:
   ```bash
   bash "$SCD" --scope module --dry-run
   ```
   Report the detected base branch and the module/file list back to the user. **On a fresh branch
   whose work is uncommitted** (the same-commit guard fires, or you already know that's the state —
   e.g. `spryker-customization` Step 7b), add `-w` to the dry-run too: `bash "$SCD" -w --dry-run`.

2. **Run the check.** The default set validates PHP + frontend changes together and **touches
   nothing** — `phpcbf` is deliberately excluded from it, so a bare run is safe to point at anyone's
   diff, including someone else's.
   - **Check-only (the default)**: `phpcs`/`phpmd`/`phpstan`/`eslint`/`stylelint`/`prettier` only
     *report*. Nothing is rewritten. This is the right mode for reviewing a diff.
   - **Autofix everything**: add `--fix` — this pulls in `phpcbf` for PHP and switches
     eslint/stylelint to `--fix` and prettier to `--write`. **It rewrites files in your working
     tree**, so run it on a clean or committed tree, and note that `--scope module` widens the blast
     radius to every file in each changed module.
   - **Fix PHP only / FE only**: combine `--fix` with `--tools`, e.g. `--fix --tools phpcbf` for PHP
     formatting alone.
   ```bash
   # Validate every changed PHP module + all changed FE files:
   bash "$SCD" --scope module

   # Autofix the diff (PHP + FE):
   bash "$SCD" --fix
   ```

3. **Interpret results.** Report `phpcs`/`phpstan`/`phpmd`/`eslint`/`stylelint`/`prettier` findings
   using the project's absolute clickable-path format. If any autofixer ran, tell the user which
   files were modified (they appear in `git status`). List separately every changed file the run
   did **not** analyse — Twig, eslint/stylelint "NOT linted" / "no matching configuration" files —
   so a green exit is never read as coverage it did not have.

   **First check the exit code.** On exit `2` at least one tool could not RUN. Name the failed
   tool(s) and the remediation the script printed, and do NOT edit code for them — a bootstrap fatal
   or a missing dependency is never fixed by changing source.

   But exit `2` does **not** invalidate the tools that did run. Report their findings too (the
   script prints "(Other tools also reported real violations …)" when that applies), then state
   which tools were blocked and why. Only stop entirely if **every** selected tool failed to run —
   otherwise one missing generated directory would silence a gate that mostly worked.

4. **Base branch choice.** If the user names a base ("vs main", "against develop"), pass it with
   `--base`. Otherwise let auto-detect run and state which base it picked. For uncommitted work on a
   branch at the same commit as its base, there is no base to pick — use `--working-tree` and say the
   run covered the working tree only.

5. **Frontend changed? Rebuild the surface** once the linters are clean — `yves`, `zed`, `mp:build`,
   and `twig:cache:warmer` for new or moved Twig files (see [Frontend surfaces](#frontend-surfaces)). Report a build
   failure as a finding; the linters cannot see it.

## Notes & caveats

- **Before pushing, confirm every file the change needs is actually staged.** The analysed set is the
  merge-base diff (`base...HEAD`), working-tree changes against `HEAD`, **and untracked non-ignored
  files** — so a brand-new file can be analysed green and still never reach the commit, because it was
  never `git add`ed. A green run is not evidence the work is complete in git. Check
  `git status --porcelain` for `??` lines belonging to the change and stage them before you push.
- Runs against a **running** Spryker environment (`docker/sdk cli`). If containers are down,
  start them first (see the `spryker-docker-sdk` skill).
- Autofixers **modify files**: `phpcbf` always (whenever included); `eslint`/`stylelint`/`prettier`
  only with `--fix`. For a non-mutating check, drop `phpcbf` from `--tools` and omit `--fix`.
- Uses the project configs verbatim — `phpcs.xml`, `phpmd.xml` (priority 4), `phpstan.neon` (level 6),
  `.prettierrc.json`/`.prettierignore`, and the per-surface eslint/stylelint configs above.
- **phpmd runs BOTH rulesets, because CI does.** Spryker ships two and they are **disjoint, not
  nested**: `phpmd.xml` (project, priority 4) and `vendor/spryker/architecture-sniffer/src/ruleset.xml`
  (core, priority 2, ~26 rules that exist nowhere else — `FacadeReturnValueRule`, `FacadeArgumentsRule`,
  `SpyEntityUsageRule`, …). Spryker CI typically runs both unconditionally, so checking only the project
  ruleset lets a green local run coexist with a red CI "Run Architecture rules" step. The script runs the
  project ruleset, then the core one when that file exists. Pin a single pair with
  `STATIC_CHECK_PHPMD_RULESET` (+ `STATIC_CHECK_PHPMD_PRIORITY`), which disables the second run.
- Frontend changed-file detection covers committed, uncommitted, and brand-new untracked files.
  `--scope module` groups **PHP only**; FE files are always validated individually.
- The script is `bash 3.2` compatible (macOS default) — no `mapfile`/associative arrays.

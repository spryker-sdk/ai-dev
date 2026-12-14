# Spryker Upgrade Tooling

Deterministic detectors for the *silent* failure modes of a Spryker module upgrade on a project
with heavy `src/Pyz` customization. Orchestrated by the `spryker-upgrade` skill — invoke it with
its slash command (`/spryker-upgrade`, or `/spryker-ai-dev-sdk:spryker-upgrade` on a plugin
install); `SKILL.md` sits next to this file. The full **128-row coverage matrix** — including the
process-level modes these scripts cannot cover (Propel schema merges, glossary keys, behavioural
changes) — is in [references/coverage-matrix.md](references/coverage-matrix.md). Every script is a
standalone CLI, usable in CI.

All scripts run on host PHP (reflection or static parsing only, no Spryker bootstrap) and keep their
snapshots and reports in `.spryker-upgrade/state/` inside the project, created self-gitignoring on
first use. Three exceptions: `backoffice-smoke.php` and `api-smoke.php` need the booted Back Office and Glue applications,
`storage-search-counts.php` runs inside the cli container from a copy in the state directory, and
`coverage-gaps/coverage-gaps.php` runs inside the cli container from a copy in `.spryker-upgrade/`.

**Where they live and how to call them.** `$UP` in every example below is the scripts directory:
`<skill-dir>/scripts`, where `<skill-dir>` is the path reported as `Base directory for this skill:`
when the skill loads — that line is correct for every install, so substitute the literal absolute
path. Run them **from the project root** — the project is discovered by walking up from the working
directory, so nothing is derived from where the scripts themselves sit. Two overrides exist for CI
and for calling from elsewhere:

```bash
SPRYKER_PROJECT_ROOT=/path/to/project        # skip discovery
SPRYKER_UPGRADE_STATE_DIR=/path/to/state     # move baselines/reports (e.g. a CI cache directory)
```

## The scripts

| Script | Phase | What it answers |
|---|---|---|
| `check-added-comments.php` | 0 (`--record-base`), every lane, 7 | were explanatory comments or suppressions added since the upgrade began? |
| `check-baselines.php` | 0 (gate) | do all Phase 0 baselines exist, so Phase 1 may start? |
| `run-detectors.php` | 0, 3 | what do the detectors of the phase find, and what is new against Phase 0? |
| `run-tools.php` | 0, 1.2, 3, 5, 5.5 | what did PHPStan, the sniffer, the evaluator and the test suite report, with the invocation Phase 0 pinned? |
| `compare-tool-runs.php` | 1.2, 3, 5, 5.5 | which PHPStan errors, sniffer violations, evaluator findings and failing tests are new against the baselines? |
| `backoffice-smoke.php` | 0 (`--baseline`), 4.9, 6.5 | does every Back Office navigation page and table data endpoint still answer? |
| `api-smoke.php` | 0 (`--baseline`), 4.9 or 5, 6.5 | does every GET route of the Glue applications answer with the same status code and top-level keys as in Phase 0? |
| `check-platform-alignment.php` | 0, 1.2 | will a lock resolved on this host install on the project's image, and does `vendor/` match `composer.lock`? |
| `coverage-gaps/coverage-gaps.php` | 0.5 | which classes that extend core have methods no test reaches, and through which entry point is each tested? |
| `check-vendor-class-replacement.php` | 0 | does the project declare classes in a vendor's namespace? |
| `check-tooling-alignment.php` | 0 (`--docker-checkout`), 1.2, 5 | do tooling, the Docker SDK pin, Node and the deploy files match the target release's reference demo shop, and did the tooling step move runtime packages? |
| `check-constraint-style.php` | 0, 1.5 | which root constraints are patch-locked, exact, or merged in from another repository? |
| `resolve-constraints.php` | 1.5 | what must the root constraints become for the release group to resolve? |
| `unpin-feature-driven-modules.php` | 1.5 | which root pins can go so the feature meta-packages decide (cohort deadlocks)? |
| `list-major-bumps.php` | 3 | which packages crossed a major, arrived, or left? |
| `check-typed-members.php` | 0, 3, Lane 1 | which untyped overrides fatal against PHP 8.3-typed core members? |
| `check-dead-overrides.php` | 0 (`snapshot`), 3 (`verify`) | which overrides lost their vendor method or parent class? |
| `twig-shadow-map.php` | 0 (`snapshot`), 3 (`diff`) | which shadowed templates/assets changed upstream? |
| `merge-shadowed-files.php` | Lane 2 | which shadowed-file conflicts merge cleanly? |
| `check-legacy-css-classes.php` | Lane 2 | which legacy CSS classes does vendor still emit or select? |
| `check-plugin-usage.php` | 0, 3, Lane 3 | which wired plugins are missing or deprecated? |
| `check-config-constants.php` | 0, 3, Lane 4 | which config references point at removed vendor constants/types? |
| `check-constant-overrides.php` | 0 (`--snapshot`), 3, Lanes 1/3/4 | which project class and interface constants override a vendor constant, and which core values changed under them? |
| `storage-search-counts.php` | 0 (`--snapshot before`), 4.9/5.5 (`--snapshot after`, `--compare`) | did any `*_storage` / `*_search` table lose rows after the same import? |
| `check-performance.php` | 3, Lane 2, 6.2, 7 | which pages do Spryker's performance guidelines have today, has every page its fixes or a no-fix reason, every fix a size and a final status and every M/L fix the developer's decision, which fixes are deferred, and did shop-ui 1.103.0 remove product group rendering the project relies on? |

Phase 0 (`snapshot`) and Phase 6.1 (`diff`) also run `yves-integration-scan.php` from the sibling `yves-twig-integration` skill: which widgets the upgrade added that no template the project renders calls. Its findings are suggestions for the developer, not upgrade damage.

`bootstrap.php` is the shared library the scripts load; `detector-output.php` prints the detector
summaries; `tool-output.php` parses the tool output
for `check-baselines.php`, `run-tools.php`, `compare-tool-runs.php` and `spryker-feature-install`. `upgrade-scripts.test.php` is the
maintainer test suite for the scripts (`php tests/plugins/spryker-ai-dev-sdk/skills/spryker-upgrade/scripts/upgrade-scripts.test.php` from the repository root); it is not part of an
upgrade run.

## What these detectors typically find on an older project

Typical findings, and why each matters:

| Finding | Why it matters |
|---|---|
| Root constraints injected from **another repository** via composer-merge-plugin | Nothing in the project can fix them; composer blames "your root composer.json" for constraints that are not in it |
| Core adopted **PHP 8.3 typed constants/properties** | Every untyped override becomes a fatal on class load — one in a console command aborts `vendor/bin/console` entirely |
| **Tilde-pinned** module constraints | Bumping the feature meta-packages alone can never resolve |
| A **cohort deadlock** (Angular 20, Bootstrap 5) | A family of modules must move together; per-package bumping oscillates |
| **Constructor arity** changes in classes Pyz factories instantiate | Invisible to reflection — only PHPStan catches them |
| A whole module removed in favour of a feature | Its wired plugins vanish, and the extension points it wired register nothing by default in core |
| Most breaking churn lives in `x.1.0` **minors**, not at major boundaries | Scoping review to majors misses most of it |
| Many **shadowed frontend files** changed upstream | Few merge cleanly when the overrides restructured components; the rest need design decisions |
| Two vendor packages that must move together | Every Back Office table can fail while every page the upgrade touched still renders — only a full crawl sees it |

Published migration guides can be stale, absent, or describe a change that is not in the release;
the tag diff is the source of truth.

## Order to run them in

The scripts depend on each other's output; running them out of order produces spurious findings:

```bash
# Phase 0: base ref, detector baselines, then (booted) quality baselines
php $UP/check-added-comments.php --record-base
php $UP/run-detectors.php phase0              # the detector baselines, in the order of SKILL.md Phase 0
cp composer.lock .spryker-upgrade/state/composer.lock.before
php $UP/run-tools.php baseline phpstan sniffer evaluator
php $UP/run-tools.php baseline codecept-build tests --tests-args=--no-exit
php $UP/backoffice-smoke.php --url <zed base url> --baseline
php $UP/api-smoke.php --baseline --user glue=<customer> --user glue-backend=<user>   # route list first: references/api-smoke.md
cp $UP/storage-search-counts.php .spryker-upgrade/state/   # queues drained first
docker/sdk cli php .spryker-upgrade/state/storage-search-counts.php --snapshot before
php $UP/check-baselines.php                    # gate: Phase 1 starts only when this exits 0

# Phase 1.2: tooling, Docker SDK, deploy files
php $UP/check-tooling-alignment.php --reference .spryker-upgrade/state/reference

# Phase 1.5: resolve
php $UP/check-constraint-style.php --relax
php $UP/resolve-constraints.php --max-rounds=8
php $UP/unpin-feature-driven-modules.php --match=...   # only on a cohort deadlock

# Phase 3 and the lanes: detection, then resolution
php $UP/run-detectors.php phase3              # check-typed-members FIRST (fatals block the console), then the rest
php $UP/merge-shadowed-files.php --dry-run
php $UP/check-added-comments.php              # end of every lane, and Phase 7

# Phase 4.9 / 6.5: the whole Back Office against the baseline
php $UP/backoffice-smoke.php --url <zed base url>

# Phase 4.9 or 5, and 6.5: every Glue GET route against the baseline (route list generated again first)
php $UP/api-smoke.php --user glue=<customer> --user glue-backend=<user>

# Phase 4.9 / 5.5: same data imported and published, queues drained
docker/sdk cli php .spryker-upgrade/state/storage-search-counts.php --snapshot after
php .spryker-upgrade/state/storage-search-counts.php --compare before after

# Phase 6.2: performance guidelines read at upgrade time, fixes one at a time
git clone --depth 1 --filter=blob:none --sparse https://github.com/spryker/spryker-docs.git .spryker-upgrade/state/spryker-docs
git -C .spryker-upgrade/state/spryker-docs sparse-checkout set docs/dg/dev/guidelines/performance-guidelines
php $UP/check-performance.php --init --docs .spryker-upgrade/state/spryker-docs
php $UP/check-performance.php --scan-code
php $UP/check-performance.php --set <slug>-<n> --status pending --size S|M|L --touches <a,b> --gain "..." ...
php $UP/check-performance.php --no-fix <slug> --reason "..." --evidence "..."
php $UP/check-performance.php --decisions     # the M and L fixes for the one developer question
php $UP/check-performance.php --decide <slug>-<n> --decision apply|defer|skip [--reason "..."]
php $UP/check-performance.php --backlog       # the deferred fixes, for the report's Performance backlog
php $UP/check-performance.php --verify        # gate: Phase 7 starts only when this exits 0
```

## Detector output and run-detectors.php

Every detector prints one verdict line (the detector, `OK` or `FOUND`, a count per category), at
most 10 findings of one line each, one "For each <CATEGORY>: ..." line per printed category with the
fix or command that is the same for each of its findings (`<placeholders>` name the parts of the
finding line), and "(K more: <command>)" with the complete command that prints the rest. The report
file holds the full list; its path is not printed. `FOUND` is the condition of the detector's exit
1; informational counts (minor/patch bumps, IDENTICAL merges, new overlaps) do not make it `FOUND`.
A finding line leaves out the file of a class in src/<namespace path>.php and the namespace of a
parent that differs only in its root (`Spryker\…`); a legend line says so. A prose field is cut to
about 120 characters.
`--limit N` sets the number of findings; `--limit 0` prints the counts only. `--category <name>`
(comma list or repeated; the name is the first word of a finding line) prints only that category,
the Phase 0 entries marked `[Phase 0]`; a name that is not a category of the detector exits 2 and
lists the names.
`check-plugin-usage.php`, `check-config-constants.php` and `check-typed-members.php` have no snapshot
of their own: `--baseline` (Phase 0) also writes `<name>-baseline.json`, and a later run marks each
finding `inBaseline` in its report, lists only the new findings and counts those Phase 0 already
had. A finding is in Phase 0 only when the fields that give its meaning are the same (for
`check-plugin-usage.php` the note or the reason, so a plugin that stops loading is new). When the
baseline file exists, `--baseline` exits 2 and keeps the file; `--force` records it again. A baseline file that is not valid JSON gives a note.
Exit codes do not change: exit 1 means findings exist, also when Phase 0 had them all.

```bash
php $UP/run-detectors.php phase0 [--limit N] [--force]
php $UP/run-detectors.php phase3 [--limit N] [--typed-members-dir vendor/<v>/<pkg>/Bundles]
```

Runs the detectors of the phase in the order of SKILL.md, each as its own process, and prints their
summaries. `phase0` does not run `coverage-gaps.php`: Phase 0.5 runs it in the container. `--force` goes to the
`--baseline` detectors. `phase0` skips a snapshot detector whose snapshot file exists (`override-map.json`,
`twig-shadow-map.json` or `vendor-baseline/`, `constant-overrides-baseline.json`) and prints a `SKIPPED` line;
with `--force` it records the snapshot again. A detector that exits with another code than 0 or 1, or that prints no
verdict line, is reported as `DID NOT RUN` with its first error line; the others still run. The
first stderr line of a detector that ran is printed under its output. Exit 0 nothing found,
1 findings, 2 a detector did not run or usage.

## check-added-comments.php — no explanatory comments, no suppressions

Upgrade code carries no explanatory comments: methods and variables are named so the code explains
itself.

```bash
php $UP/check-added-comments.php --record-base [--force]   # Phase 0: store HEAD as the base ref
php $UP/check-added-comments.php                            # compare against the stored base
php $UP/check-added-comments.php --base <ref>               # compare against an explicit ref
```

`--record-base` writes `base-ref`; a second call keeps the existing ref unless `--force` is given.
Without flags it lists comment lines added since the base in the project's own code (`src/`,
`config/` and `tests/`, excluding generated code) and writes `added-comments-report.json`. A comment on
a changed line whose text the base version of the file already holds is not added. Allowed without being
reported: the license header, docblock tags, `{@inheritDoc}`, `Specification:` blocks, and any comment
containing `upgrade-debt`. Suppressions (`phpcs:ignore`, `@phpstan-ignore`, `@psalm-suppress`,
`eslint-disable`, `@ts-ignore`, …) are reported with kind `suppression`: an upgrade fixes each finding
instead of silencing it. Exit 0 clean, 1 findings, 2 no base ref.

## check-baselines.php — the Phase 1 gate

```bash
php $UP/check-baselines.php                   # all baselines required
php $UP/check-baselines.php --no-backoffice   # only when the environment cannot boot
php $UP/check-baselines.php --no-api          # only when the environment cannot boot
php $UP/check-baselines.php --no-data         # only when the environment cannot boot with data
```

Checks the state directory for `base-ref`, `codecept-baseline.txt`, `phpstan-baseline-run.txt`,
`sniff-baseline.txt`, `evaluator-baseline.txt`, `backoffice-smoke-baseline.json`,
`api-smoke-baseline.json`, `constant-overrides-baseline.json`, the Phase 0 results of the detectors (`plugin-usage-baseline.json`,
`config-constants-baseline.json`, `typed-members-baseline.json`) and
`storage-search-counts-before.json`, and that each holds a real
result of its tool: `run-tools.php` writes the file also when the tool did not run. The check is a
codecept summary line (`OK (`, `Tests:`, `FAILURES!`), a PHPStan `[OK]` or `Found N errors` line,
sniffer or evaluator output that is not only a tool error or usage message, a commit hash in
`base-ref`, a `results` list in the Back Office baseline, a `results` list or a `notApplicable` reason
in the API baseline, an `overrides` list in the constant-overrides
snapshot, and at least one row in the storage/search counts; an empty file always fails. `--no-data`
skips the counts baseline, and the publish check (`storage-search-counts.php --compare`) is then not
done. `--no-api` skips the API baseline, and the Glue API smoke check (`api-smoke.php`) is then not done. A
project without a Glue application or OpenAPI document needs no `--no-api`: `api-smoke.php --baseline`
records it as not applicable.
The Phase 1.2 re-takes (`codecept-`, `phpstan-`, `sniff-`, `evaluator-post-tooling.txt`) are checked
the same way when they exist. It names the command that produces each missing file or file without
a result. Every "after" check of the upgrade is compared against a "before" run; without it a new
failure cannot be told from a pre-existing one. A PHPStan log that says "Result is incomplete" holds
no result. A post-tooling re-take that a fatal error of the upgraded code stopped gets the order of
work: fix that error first (Lane 1), then re-take. A NOTE names each suite of the test baselines
with more than 10 % red tests: it gives no signal, and the report lists it as not proven; the NOTE
does not change the exit code. Exit 0 all present with a result, 1 otherwise.

## run-tools.php — PHPStan, sniffer, evaluator and tests in one call

```bash
php $UP/run-tools.php baseline phpstan sniffer evaluator codecept-build tests --tests-args=--no-exit
php $UP/run-tools.php verify evaluator phpstan sniffer
php $UP/run-tools.php verify codecept-build tests --tests-args="-x Acceptance"
php $UP/run-tools.php final codecept-build tests --memory-limit 2048M   # after a run aborted at the memory limit
```

Runs each named tool in the container with the commands of the phases (inside `script` for a
pseudo-terminal, in its macOS or Linux form), writes the full output to `<tool>-<run>.txt` in the
state directory (`phpstan-baseline-run.txt` for the baseline) with `exit <code>` as the last line,
and prints one line per tool: exit code, result (error count, or tests passed/failed/skipped and the
failing suites) and log file. A tool whose output holds no result is reported as "did not run".
The baseline run pins the sniffer entry point (detected, or `--sniffer`), the `--env` variables and
the `--codecept-options` in `tool-invocation.json`; later runs use the pin (`--pin-dir` reads it from
another directory) and refuse values that differ from it. A repeated baseline run refuses them too;
`--force` replaces the pin. A project with several test configurations
gives `--codecept-options` once for each (`--codecept-options "-c codeception.api.yml"`): the tests
tool runs `codecept run` once per configuration into one log, and a configuration that did not start
makes it "did not run". A sniffer or evaluator output without a result line and with an exit code
other than 0 is "did not run" too. A test run that stopped at the memory limit is "aborted" and
names the `--memory-limit` to use: it adds Codeception's `-o "settings: memory_limit: <value>"` and
is not pinned. A PHPStan run that says "Result is incomplete because of severe errors" is
"incomplete". `codecept-build` runs before the other tools of the call; the sniffer refuses (exit 2)
without it while a tester class under `tests/` misses its generated actions trait. After the tests of
a baseline or post-tooling run, a `no signal` line names each suite with more than 10 % red tests.
Before a tool starts, its log of an earlier run is removed.
`tool-runs-<run>.json` holds the commands, exit codes, the tests per suite and the names of the
failing tests; it is written after each tool, so a stopped run keeps the tools that finished.
`failing-tests-<run>.txt` lists the failing tests, one per line under its suite. The baseline run
refuses to replace a baseline log that holds a result when `base-ref` exists and HEAD is another
commit; `--force` replaces it. Exit 0 every tool ran to its end, 1 a tool did not run, aborted or is
incomplete, 2 usage, no pin, a refused baseline run or missing actor classes for the sniffer.

## compare-tool-runs.php — what is new against the baselines

```bash
php $UP/compare-tool-runs.php verify                       # every tool with a log of the run
php $UP/compare-tool-runs.php final tests --limit 20
php $UP/compare-tool-runs.php detect phpstan --baseline phase0
SPRYKER_UPGRADE_STATE_DIR=<state dir of the run> php $UP/compare-tool-runs.php after --baseline-dir .spryker-upgrade/state
```

Compares the logs of a run with each tool's baseline: `*-post-tooling.txt` when it exists, else the
Phase 0 file (`--baseline phase0` forces the Phase 0 file; the post-tooling run is always compared
with it; `--baseline-dir` reads the baseline files from another directory). Prints one verdict line
per tool and at most `--limit` (default 10) new entries: PHPStan errors and sniffer violations by
file and message, printed as `file:line: message [identifier]`, evaluator violations, tests that fail
now and did not fail in the baseline, and tests that passed in the baseline and are skipped or
absent now, per suite. New failing tests are grouped by failure message (`<n>x <message>`, then the
tests; every group is printed, the tests count against `--limit`). The tests verdict line holds the
baseline totals. A log whose last line is not `exit <code>`, an aborted test run and an incomplete
PHPStan run are NO RESULT; an incomplete post-tooling baseline is a baseline without a result. The full lists go to `tool-comparison-<run>.json`. Exit 0 no
regression, 1 regression or a run without a result, 2 usage, a missing log or a missing baseline.

## backoffice-smoke.php — crawl the whole Back Office

```bash
SPRYKER_BACKOFFICE_USER=... SPRYKER_BACKOFFICE_PASSWORD=... \
  php $UP/backoffice-smoke.php --url <zed base url> [--baseline] [--max 200] [--timeout 30] [--insecure]
```

Logs in, requests every page linked from the Back Office navigation, and every table data endpoint on
those pages. A vendor-to-vendor conflict can break every page with a table while the pages the upgrade
touched still render, so a check limited to the touched pages misses it. `--baseline` writes
`backoffice-smoke-baseline.json` (Phase 0); without it the script writes `backoffice-smoke-report.json`
and marks each problem `inBaseline`. Links that look destructive (delete, remove, cancel, logout,
deactivate) are never followed. The `--url` host must be local (the rule of `spryker-runtime`
`deploy-file.php` `df_is_local_host()`); each request connects to the checked address, never through a
proxy. Redirects are followed as GET on the `--url` origin only, and the password goes only to a login
form action on that origin. Exit 0 ok, 1 any problem, 2 usage error, a host that is not local,
unreachable URL, login page without a login form, a form action on another origin, or failed login;
exit 2 writes no report and no baseline.

Table endpoints are requested as a plain GET without DataTables parameters, so a table endpoint that
fails only here is confirmed in the browser (the skill hands that to the `spryker-verifier` agent)
before it is called damage. A table endpoint that is not in the baseline and answers HTTP 404 is no
failure: a new table often needs a route parameter that the page script adds. The report lists it in
`newTableEndpointsNotFound`, and the summary prints it in a NOTE line to check in the browser.

## api-smoke.php — every GET route of the Glue applications

```bash
php $UP/api-smoke.php [--app glue,glue-backend] [--user <app>=<user>]... [--spec <app>=<file>]... \
  [--deploy-file deploy.dev.yml] [--region <region or store>] [--baseline [--force]] [--max 300] [--timeout 30] [--insecure]
```

Calls each GET route of the Glue applications that the deploy file names (`glue`, `glue-storefront`,
`glue-backend`) without credentials and, with `--user`, with a token from the `spryker-runtime` login.
It records the status code and the top-level response keys of each call. `--baseline` writes
`api-smoke-baseline.json` (Phase 0); without it the script writes `api-smoke-report.json` and compares.
The route list is the union of the GET paths of the OpenAPI documents of each application: the
generated `src/Generated/<Glue|GlueStorefront|GlueBackend>/Specification/*.schema.yml` and the API
Platform export `.spryker-upgrade/state/openapi-<app>.json`. A path with one parameter takes the
first id of its collection route; other paths with parameters are skipped and named. Findings: a new
5xx, a changed status code, changed top-level keys, no answer. A route that answers 200 without
credentials is a NOTE. GET only; only hosts of the deploy file; no redirects. When the deploy file
names no Glue application, or no OpenAPI document exists, `--baseline` writes a baseline that records
"not applicable" with the reason (`notApplicable`) and exits 0; a later compare against it says so,
writes no report and exits 0. Exit 0 no new finding or not applicable, 1 a new finding, 2 usage, no
route list without `--baseline`, failed login, no answer, or an existing baseline without
`--force`; exit 2 writes no report and no baseline. The commands that generate the route list and
the limits are in [references/api-smoke.md](references/api-smoke.md). Tests:
`php tests/plugins/spryker-ai-dev-sdk/skills/spryker-upgrade/scripts/api-smoke.test.php`.

## check-constant-overrides.php — project constants that override core constants

Spryker classes read their settings through `static::CONSTANT`, so a project class that redeclares a
vendor constant replaces the vendor value. Since PHP 8.1 that includes a constant of an interface the
class implements (unless the interface constant is `final`), and a project interface may redeclare a
constant of a vendor interface it extends, such as a project `*Constants` interface extending the core
one. When core changes that value, the project keeps the old one.

```bash
php $UP/check-constant-overrides.php --snapshot   # Phase 0, before composer moves
php $UP/check-constant-overrides.php              # Phase 3, after the update
```

Scans every class and interface under `src/<Ns>/` for each `KernelConstants::PROJECT_NAMESPACES`
entry of `config/Shared/config_default.php` (else `src/Pyz`) with `token_get_all`: DependencyProviders,
Config, Factories and any other class that extends a vendor class or implements a vendor interface
(directly or through its parents), and interfaces that extend a vendor interface. Supertypes resolve
through the project types and `vendor/composer/autoload_classmap.php` / `autoload_psr4.php`: the whole
parent class chain, the interfaces each class implements, and the interfaces each interface extends
(an interface can extend several). For each constant the type declares, the nearest vendor supertype
declaring the same constant gives the core value; nearer means fewer `extends`/`implements` steps, the
parent class before interfaces at the same distance. A constant whose nearest declaration is a project
type is not compared. Values compare as normalised source text (quote style, `array()` vs `[]`,
trailing commas and whitespace ignored; `self::`, `static::` and `parent::` resolved along the
supertypes; literal string concatenation folded); a value that still references another class or calls
a function is compared as `expression`.

`--snapshot` writes `constant-overrides-baseline.json` (project value, core value, vendor file of every
override) and exits 0. The default run writes `constant-overrides-report.json`: `differing` (every
override whose value differs from core, for review), `coreChanges` (`CORE_VALUE_CHANGED`,
`CORE_CONSTANT_REMOVED` — a core value that changed or disappeared under a project override since the
snapshot) and `newOverlaps` (core added a constant the project already declared; printed as
`NEW_OVERLAP_SAME_VALUE` when core declares the project value). Each entry names the
source kind of the project type (`sourceKind`) and of the declaring core type (`coreSourceKind`):
`class` or `interface`. `coreFinal: true` marks a core constant declared `final`, which PHP does not
allow a subtype to redeclare. Each entry names the lane that owns the type: Lane 3 DependencyProvider,
Lane 4 Config and `*Constants` interfaces, Lane 1 otherwise. Exit 0 no core change, 1 core changes,
2 unknown argument, no `vendor/composer/autoload_psr4.php`, or no snapshot.

## storage-search-counts.php — publish tables before and after, on the same data

A publisher, storage or search plugin, or event subscriber lost in the upgrade leaves its publish
table with fewer rows after the same import. The database is reachable only in the cli container, so
the script is standalone (no `bootstrap.php`) and runs from a copy in the state directory:

```bash
cp $UP/storage-search-counts.php .spryker-upgrade/state/
docker/sdk cli php .spryker-upgrade/state/storage-search-counts.php --snapshot <label> \
  [--dsn <pdo dsn>] [--user <name>] [--password-env <VAR>]
php .spryker-upgrade/state/storage-search-counts.php --compare <before> <after>
```

`--snapshot` counts the rows of every `*_storage` and `*_search` base table and writes
`storage-search-counts-<label>.json` next to the script: label, timestamp, engine, database, table
count, total rows, the per-table counts, and the conditions the comparison needs. It connects through
PDO with the variables the Docker SDK sets in the cli container — `SPRYKER_DB_ENGINE` (`mysql` for
MySQL/MariaDB, `pgsql` for PostgreSQL), `SPRYKER_DB_HOST`, `SPRYKER_DB_PORT`, `SPRYKER_DB_DATABASE`,
`SPRYKER_DB_USERNAME`, `SPRYKER_DB_PASSWORD` — or `--dsn`, `--user` and `--password-env` (the name of
the variable that holds the password). Exit 0 written, 1 refused (a queue holds messages), 2 usage,
connection or broker error, or no `data/import/**/*.yml` under the project root (`--project <dir>`).

`--snapshot` reads the queue lengths from the RabbitMQ management API and refuses while a queue holds
messages. A `*.error` queue is no refusal: workers do not process it, so the snapshot names it in a
NOTE line and in `errorQueues`. `--broker-url` replaces the API base URL: `http` or `https` only. It
gets the user and password of its own user info; the broker credentials of the environment go only
to the broker host of the environment. The snapshot also records a hash of every
`data/import/**/*.yml` and `config/Shared/stores.php`.

`--compare` takes two labels or file paths (looked up next to the script, then in
`.spryker-upgrade/state/`) and writes `storage-search-counts-report.json` next to the `<after>` file:
before, after and delta per table, with status `same`, `grew`, `dropped`, `emptied` (rows before, 0
after), `disappeared` or `appeared`. Exit 1 when a table dropped, emptied or disappeared, or the
inputs hash differs; 0
otherwise (`appeared` and `grew` are informational); 2 usage error or a missing snapshot. A snapshot
written in the container reaches the host through the file sync: when `--compare` on the host finds
no snapshot, run `mutagen sync flush --all` (or wait), or run `--compare` in the container too.

The comparison is valid only when both snapshots ran with the same `data/import` set and the same
stores, after a full import, with the publish queues drained (worker idle, queue lengths 0).

## check-performance.php — performance guideline pages, fixes and the shop-ui 1.103.0 break

```bash
php $UP/check-performance.php [--before-lock <composer.lock of Phase 0>]
php $UP/check-performance.php --scan-code
php $UP/check-performance.php --init [--docs <spryker-docs copy>]
php $UP/check-performance.php --set <slug>-<n> --status <status> [--title <t>] [--detected <t>] [--size S|M|L]
    [--touches <a,b>] [--gain <t>] [--files <a,b>] [--checked <page or flow>] [--reason <t>] [--evidence <t>]
php $UP/check-performance.php --no-fix <slug> --reason <t> --evidence <t>
php $UP/check-performance.php --import <file.json>
php $UP/check-performance.php --decisions
php $UP/check-performance.php --decide <slug>-<n> --decision apply|defer|skip|accept [--reason <t>]
php $UP/check-performance.php --backlog
php $UP/check-performance.php --unreachable --evidence <t>
php $UP/check-performance.php --verify
```

Serves Phase 6.2. The guideline content is not part of the skill: Phase 6.2 fetches the current
pages of `spryker/spryker-docs` into `.spryker-upgrade/state/spryker-docs` (the `--docs` default), and
the agent derives the fixes from them, so a guideline Spryker adds or changes reaches the next
upgrade without a skill change. The method is in [references/performance.md](references/performance.md).

`--init` reads the index page `docs/dg/dev/guidelines/performance-guidelines/performance-guidelines.md`
of the copy and writes `performance-fixes.json`: one entry per page the index links (in the folder or
elsewhere in the docs), then one per page of the folder and its subfolders the index does not link;
each with slug, path, title, URL, `pending` and an empty `fixes` list. A linked page missing from the
copy is listed with `inDocs: false`; for a git copy, `inRepository` says whether the repository has
it, and the output prints the `sparse-checkout add` command for those it has. Re-running keeps every
recorded page and fix and adds pages that appeared. Exit 2 when the copy has no index page.

`--set <slug>-<n>` records a fix of a page: a new fix needs `--title` (the page's recommendation) and
`--detected` (what the project has); every status except `not-applicable` also needs `--size` (`S` a
config value or flag, `M` a package update or a change in a few files, `L` a code refactor, a schema
change or many files), `--touches` (the files the fix would change) and `--gain` (the expected gain
the page names); `pending` is allowed until it is applied; `applied` needs files, `--checked` (the
page or flow whose check ran and passed) and evidence; `applied-unverified` (the check of that page
or flow was blocked: no data, no user, the page not reachable) needs files, `--checked`, a reason and
evidence; `not-applicable`, `not-applied` and `reverted` need a reason and evidence. Title, detected,
size, touches and gain are kept when a later `--set` does not give them. An `M` or `L` fix is
recorded `applied`, `applied-unverified` or `reverted` only after the developer's `apply` decision.
`--no-fix`
records a page without a fix (reason and evidence), rejected on a page with fixes or on a page the
repository has but the copy lacks. `--import` takes a JSON object keyed by fix ID or page slug. An
incomplete entry is rejected and nothing is written (exit 2). The writing modes lock the status file,
so parallel sub-agents can record. `--unreachable` records that the docs could not be fetched: every
page without fixes becomes `not-checked` with the reason "docs unreachable".

`--decisions` lists the `pending` `M` and `L` fixes without a decision, each with its size, files and
expected gain: the content of the one structured question. It also lists the `applied-unverified`
fixes without the developer's accept, with the page or flow and the reason. `--decide <ID> --decision
apply|defer|skip` records the developer's answer: `apply` keeps the fix `pending` for the
apply-verify-revert procedure, `defer` sets `deferred` and `skip` sets `skipped`, both with `--reason`.
`deferred` and `skipped` are recorded only this way; `--set` and `--import` reject them, any decision
and an `accepted`. These three decisions reject an `S` fix, a fix without a size, and a fix that is
not `pending`, `deferred` or `skipped` (exit 2). `--decision accept --reason <t>` records that the
developer keeps an `applied-unverified` fix of any size without the check; it rejects any other
status and a blank reason (exit 2). A later `--set` drops the accept.
`--backlog` prints the `deferred` fixes as rows of the report's Performance backlog table (ID, fix,
size, files, expected gain, reason). Both exit 0.

`--verify` exits 0 when every page has fixes or a `no-fix` / `not-checked` reason, every fix a
final, complete status, every applicable fix a size, every `M` and `L` fix the developer's
decision, and every `applied-unverified` fix the developer's accept (with `NOT RUN` when the docs
were unreachable), 1 otherwise or without a status file, and lists what is open; Phase 7 does not
start before it exits 0. It prints each `applied-unverified` fix with its `- not-proven:` line for
section 12 of the report; `check-upgrade-report.php developer` requires that line.

`--scan-code` writes `performance-code-scan.json`: code-pattern candidates by pattern name in the
project's `src/<Ns>` PHP files — Propel queries, entity saves, Facade calls, storage reads and HTTP
calls inside a `foreach`, `for` or `while` body; `join<Relation>()`, `KEYS`/`SCAN`,
`createTemplate()`, SQL functions in `where()`, storage writes anywhere; HTTP clients in Yves, Glue
and Client code. The sub-agents read them against the pages. Exit 0.

The default run reads `composer.lock`, the Phase 0 lock (`.spryker-upgrade/state/composer.lock.before`
unless `--before-lock` names another), the project's molecule templates and the `data/import`
manifests: when `spryker-shop/shop-ui` crossed 1.103.0 since the Phase 0 lock, whether a project
template of the `product-card`, `product-item` or `product-list-item` molecule (any project namespace
and module) renders `ProductGroupWidget`, and whether the project uses product groups (a
`product-group` entry with rows in a `data/import` manifest, or rows in
`spy_product_abstract_group_storage` in `storage-search-counts-before.json`). Report:
`performance-report.json`. Exit 1 when product groups were imported, `product-group-widget` was
installed before the upgrade, and no project template renders the widget, so the colour swatches
disappear (Lane 2 restores it). Exit 2 on an unknown argument, a missing `--before-lock` file or no
`composer.lock`.

## check-tooling-alignment.php — tooling, Docker SDK and deploy files vs the reference

```bash
php $UP/check-tooling-alignment.php --reference .spryker-upgrade/state/reference
php $UP/check-tooling-alignment.php --docker-checkout     # Phase 0, before the boot
php $UP/check-tooling-alignment.php --moved-since .spryker-upgrade/state/composer.lock.before-tooling
```

Compares the project with the reference demo shop of the target release, cloned beforehand
(`git clone --depth 1 --branch <tag>` or `gh`):

- the `require`/`require-dev` constraints of the tooling set — `phpstan/phpstan` and the PHPStan
  extensions (`phpstan/*`, `spryker-sdk/phpstan-*`), `spryker-sdk/evaluator`, `spryker/code-sniffer`,
  `phpunit/phpunit`, `codeception/*`, and the test-tool pins that move with Codeception:
  `behat/gherkin`, `spryker/testify`;
- `.git.docker`, and whether the `docker/` checkout matches it. A commit hash and a tag are the same
  pin when the tag resolves to that commit: in the `docker/` checkout, else with `git ls-remote` on
  its origin (the only network access). A pin that resolves nowhere is `unknown` and fails;
- `package.json` `engines.node` and `engines.npm`;
- every `deploy*.yml` of the project that git does not ignore: `image.tag`, `image.node.version`,
  `image.node.npm` and the engine/version of the search, broker, database, key-value, session and
  scheduler services. A deploy file the reference also has is compared with that file (`project-only`
  and `missing-in-project` keys are informational). Any other deploy file is compared with the value
  all reference deploy files share (row marked `*`); a key on which the reference deploy files disagree
  is `not-compared` there.

Only rows that are not `ok` are printed. `project-only`, `missing-in-project` and `not-compared` rows
are informational, except a `.git.docker` the project lacks. Report: `tooling-alignment-report.json`.
Exit 0 aligned, 1 differs or unknown, 2 bad reference.

`--docker-checkout` checks only that the `docker/` checkout is at the project's pin (`.git.docker`, or
the commit of a `docker` submodule) and prints the command that fixes it. Exit 0 at the pin or nothing
pinned, 1 otherwise.

`--moved-since <lock>` lists the packages outside the tooling set that differ between `<lock>` and
`composer.lock`. A package the project's code depends on (reachable from the root requirements without
passing through a tooling package) is a runtime package; any other is a tool dependency. Report:
`tooling-moved-report.json`. Exit 1 when a runtime package crossed a major (`0.x` minors count as
majors), 0 otherwise.

## coverage-gaps/coverage-gaps.php — is the upgrade verifiable?

Everything a Spryker project overrides fails *quietly* when core moves: a dead override still loads,
a replaced plugin stack still boots, a stale template still renders. The question this script
answers is therefore which customisations have a test that would notice if they stopped working.

It loads project classes, so it runs in the cli container (PHP 7.4 or later), from a copy in the project:

```bash
mkdir -p .spryker-upgrade/coverage-gaps
cp $UP/bootstrap.php $UP/detector-output.php .spryker-upgrade/
cp $UP/coverage-gaps/coverage-gaps.php .spryker-upgrade/coverage-gaps/
script -q /dev/null docker/sdk cli php .spryker-upgrade/coverage-gaps/coverage-gaps.php --section=not-analysed,core-extended
```

It follows the calls of each test method in `tests/<Org>Test/` through facades, factories, dependency
providers, plugin stacks and Zed stubs, and lists, per class and method, what no test reaches. A path
through a mocked factory or a mocked project class does not count. `*Factory`, `*Config` and
`*DependencyProvider` classes are not analysed: they are wiring, and dependency-provider stacks are
checked statically by `check-plugin-usage.php`. Shadowed templates are not analysed either:
`twig-shadow-map.php` covers them.

For each gap it names the entry point to test through ("test via"), and lists methods that no
production code calls as "delete instead of testing". Exit 0 no core-extended class without a test,
1 core-extended classes without a test, 2 usage or requirements error, 3 classes or files could not
be analysed. Report: `.spryker-upgrade/state/coverage-gaps-report.json`. Flags, output, requirements
and limits: [scripts/coverage-gaps/coverage-gaps.md](scripts/coverage-gaps/coverage-gaps.md); the
analysis rules: [scripts/coverage-gaps/coverage-gaps-logic.md](scripts/coverage-gaps/coverage-gaps-logic.md).

Suites that cover API endpoints rather than the override surface are the normal starting point, which
is why Phase 0.5 offers to write tests *before* the upgrade: written afterwards they pin the upgraded
behaviour and can no longer detect that it changed.

## check-vendor-class-replacement.php — classes declared in vendor namespaces

No other detector sees this override style. A file that simply *is*
`Spryker\Zed\Gui\Communication\Table\AbstractTable` has no parent to compare against — it replaces
the class outright, and when it is listed in composer's `autoload.files` it is included eagerly, so
the vendor implementation never loads at all.

```bash
php $UP/check-vendor-class-replacement.php            # exit 1 if a vendor class is replaced
php $UP/check-vendor-class-replacement.php src lib    # extra roots
```

It reads the project's own `autoload`/`autoload-dev` maps to learn which namespace roots the project
legitimately owns, then flags every class declared under `src/` outside them:

- `VENDOR_CLASS_REPLACED` — vendor ships the same FQCN. Reports the vendor path, both line counts and
  a ready `diff -u`, and whether the file is force-loaded (project always wins) or merely competing
  in the classmap (whichever the autoloader dumped first wins — behaviour depends on dump order).
- `VENDOR_NAMESPACE_ADDITION` — a namespace the project does not own, with no vendor file behind it.
  It works until upstream adds a class with that name, then collides. This also catches a file under `src/Pyz/`
  declaring a non-Pyz namespace, which PSR-4 cannot load at all.
- `GLOBAL_NAMESPACE_COPY` — a copy that lost its `namespace` line, so it overrides nothing while
  still being parsed on every request.

Run it in Phase 0. The diff shows what the copy changes and what it lacks: a long copy of a core
class typically differs in a handful of lines, and some of those are vendor improvements the copy is
missing, so upstream changes are discarded before any upgrade starts. Report:
`.spryker-upgrade/state/vendor-class-replacement-report.json`.

## check-constraint-style.php — patch-locked constraints (upgrade blocker)

Run before any composer update. A project pins hundreds of individual modules next to the
`spryker-feature/*` meta-packages; any module pinned `~x.y.z` or exact produces "conflicts with your
root composer.json require" instead of upgrading, so bumping the feature packages alone cannot resolve.

```bash
php $UP/check-constraint-style.php            # report — exit 1 if patch-locked
php $UP/check-constraint-style.php --relax    # rewrite ~/exact -> ^, review the diff
```

Branch/wildcard constraints (`dev-main`, `*`, `@dev`) are reported as *floating* and left alone.
Exactly-pinned **third-party** packages are reported separately and never auto-relaxed — they block
Spryker modules needing a newer version (for example, an exact `"<vendor>/<package>": "x.y"` pin blocks a
security-driven bump), but third-party majors carry their own breaking changes, so each is a manual
decision. Constraints merged in by composer-merge-plugin are reported as `mergedConstraints`. Report:
`.spryker-upgrade/state/constraint-style-report.json`.

## resolve-constraints.php — iterative constraint resolution

Conflicts arrive in waves: each root bump reveals the next transitive layer. This script runs a full
`composer update --dry-run`, parses the problems, raises the root constraints to what the tree
demands, and repeats. It parses root conflicts, `<feature> conflicts with <module>` rules (the
range comes from `composer show`) and cohorts (`You can only install one version of a package`: the
root-pinned holder of the old major moves to its first release that accepts the new major).
A third-party constraint moves only inside its major.

```bash
php $UP/resolve-constraints.php --max-rounds=8 [--dry-run]
```

Every bump is logged to `.spryker-upgrade/state/constraint-resolution-log.json`, and bumps crossing a
**major** boundary are flagged — that flagged list is the migration-guide worklist. It treats
`^0.19 -> ^0.20` as major, because caret on a `0.x` package is major-locked.

The composer runs happen on the host with `--dry-run --ignore-platform-reqs` and only discover
constraints: only `composer.json` changes, `composer.lock` and `vendor/` stay. An error after the lock
operations does not count as a resolution failure. The log keeps every problem line; the full output
of the last round is in `.spryker-upgrade/state/resolve-constraints-composer.txt`. The Phase 2 full
update in the container is the resolution.

`UNRESOLVED` entries are deliberately left for a human: a third-party/eco package pinning an old core
major, an exact third-party pin or a third-party major, or a transitive dependency blocked by a
security advisory with no safe version. The script
never disables composer's advisory blocking to force a resolution.

## unpin-feature-driven-modules.php — break a cohort deadlock

Some majors are cohort migrations, not module migrations: the Angular 20 move bumps the whole
`*-merchant-portal-gui` family at once because it shares `spryker/zed-ui`. With each pinned
individually, composer sees half the cohort demanding `zed-ui ^3` and half `^4`, and no per-package
bump breaks the tie (`resolve-constraints.php` reports OSCILLATION).

```bash
php $UP/unpin-feature-driven-modules.php --match=zed-ui,gui-table,merchant-portal-gui --dry-run
php $UP/unpin-feature-driven-modules.php --all      # every feature-governed module
```

Removes root pins for modules a `spryker-feature/*` package already governs, so the meta-packages
drive those versions — which is how Spryker's own demo shops are laid out. It reads the feature
requirements from **composer.lock**, because feature packages are metapackages and install no files.
With `--match`, it lists the matching root pins that no feature package governs apart: they stay.
Report: `.spryker-upgrade/state/unpinned-modules.json` (`unpinned`, `notGoverned`).

## check-typed-members.php — PHP 8.3 typed constants/properties (fatal on load)

When the target release's core adopts PHP 8.3 typing, an untyped override of a typed constant or
property is a **compile-time fatal**, so it aborts
`vendor/bin/console` itself and every command with it.

```bash
php $UP/check-typed-members.php                                   # src/Pyz
php $UP/check-typed-members.php --baseline                        # Phase 0: also keeps typed-members-baseline.json
php $UP/check-typed-members.php src/Pyz vendor/<v>/<pkg>/Bundles  # + merged tree
```

Scans **statically** rather than loading classes, for two reasons: PHP reports only the first
offending member per class (hiding the rest until you fix one and re-run), and a class that fatals
cannot be reflected at all. Reports `CONSTANT` (add the parent's type) and `PROPERTY` (usually the
redeclaration only narrowed a docblock and should be deleted — core may promote it as a typed
constructor property, which cannot be redeclared narrower). Report:
`.spryker-upgrade/state/typed-members-report.json`.

## merge-shadowed-files.php — batch three-way merge for Lane 2

```bash
php $UP/merge-shadowed-files.php --dry-run   # classify only
php $UP/merge-shadowed-files.php --apply     # write the clean merges
```

Runs `git merge-file` for every entry in `twig-conflicts-report.json` and sorts the outcomes:
`CLEAN` (applied), `IDENTICAL` (the override matched the old vendor file exactly — it carried no
customisation, so the vendor version is adopted and the override becomes a deletion candidate),
`CONFLICTED` (project file untouched; the conflicted merge is written to `<file>.merge-conflict`
for review) and `REMOVED` (vendor template gone — a semantic decision, never merged).

Expect a low clean rate where overrides restructured components rather than tweaking them.
`*.merge-conflict` files are gitignored review artifacts; never commit them. Report:
`.spryker-upgrade/state/merge-results.json`.

## check-dead-overrides.php — removed vendor methods

PHP lets `src/Pyz` override a method that a new module version deleted — the project
business logic silently stops being called.

```bash
php $UP/check-dead-overrides.php snapshot   # before composer update
php $UP/check-dead-overrides.php verify     # after — exit 1 on conflicts
```

`snapshot` records every Pyz method overriding a `Spryker*` ancestor method. `verify` reports
`OVERRIDE_ORPHANED` (vendor method gone) and `CLASS_BROKEN` (vendor parent class gone). Classes are
reflected in child processes, so one class that fatals on load costs its batch, not the scan. Report:
`.spryker-upgrade/state/dead-overrides-report.json`.

## twig-shadow-map.php — shadowed frontend/presentation changes

Project files fully shadow vendor files via template resolution, so vendor changes never reach
the page. Two shadowing surfaces are mapped:
- Yves themes: `src/Pyz/Yves/<M>/Theme/<theme>/` → `vendor/spryker-shop/<m>/.../Theme/default/`
- Zed presentation (Backoffice twig, OMS mail templates):
  `src/Pyz/Zed/<M>/Presentation/` → `vendor/spryker/<m>/.../Presentation/`

```bash
php $UP/twig-shadow-map.php snapshot   # before composer update
php $UP/twig-shadow-map.php diff       # after — exit 1 on conflicts
php $UP/twig-shadow-map.php resolve <project file> --reason <text>   # a file ported by hand
php $UP/twig-shadow-map.php skip-app <Yves|Zed> --reason <text>     # an application the project does not run
```

`snapshot` maps every shadowing project file (twig/scss/ts/js/css) to its vendor counterpart, copies
the pre-upgrade vendor files into `.spryker-upgrade/state/vendor-baseline/` as merge bases, and records
the vendor file listing per scope. `diff` reports `VENDOR_FILE_CHANGED` with a ready-to-run
`git merge-file -p <project> <baseline> <new-vendor>` three-way merge command, `VENDOR_FILE_REMOVED`
for renamed/deleted vendor files, and informational `NEW_VENDOR_FILE` notes for files that appeared in
an overridden module scope (template splits, new sub-components an override may need to reference).
A changed file whose project version already holds the vendor change (the three-way merge changes
nothing) counts as `PORTED`. `resolve` records a file ported by hand; it counts as `RESOLVED` while
its vendor file stays as it was when recorded. `skip-app` records an application that the developer
confirmed the project does not run; its files count as `SKIPPED`. Both write
`twig-shadow-decisions.json`. `PORTED`, `RESOLVED` and `SKIPPED` do not set exit 1.

Known limits: assumes vendor theme `default`; scans `src/Pyz` only (not a custom namespace); and a Twig
override that `extends` the core file explicitly (`'@SprykerShop:<Module>'`, `'@Spryker:<Module>/…'`) is
reported like a full shadow although vendor changes outside its blocks still reach the page — review its
blocks, don't text-merge it, then record it with `resolve`.

## check-plugin-usage.php — replaced plugin stacks

```bash
php $UP/check-plugin-usage.php --baseline   # Phase 0: also keeps plugin-usage-baseline.json
php $UP/check-plugin-usage.php              # any time — exit 1 on MISSING
```

Scans all Pyz dependency providers for imported vendor plugin classes and reports:
- `MISSING` — plugin class gone after upgrade (stack replaced/removed); must be rewired.
- `DEPRECATED` — the docblock note usually names the replacement. The skill analyses each one (old vs
  replacement, difference, consequences) and the developer decides at gate #3.
- `PROJECT PLUGINS NEEDING PORTING` — Pyz plugins implementing a deprecated/removed vendor
  interface; these need code porting, not just rewiring.

This is also the check that covers dependency providers — they get no tests. Report:
`.spryker-upgrade/state/plugin-usage-report.json`.

## check-config-constants.php — broken config references

Project configuration (`config/**/*.php`) keys settings by vendor `*Constants` interfaces. An upgrade
that removes/renames an interface or constant breaks bootstrap of every application.

```bash
php $UP/check-config-constants.php --baseline   # Phase 0: also keeps config-constants-baseline.json
php $UP/check-config-constants.php              # any time — exit 1 on problems
```

Reports `TYPE_MISSING` (imported/inline vendor type gone) and `CONSTANT_MISSING` (constant gone
— config fatals, or a renamed setting silently stops applying). Report:
`.spryker-upgrade/state/config-constants-report.json`.

## list-major-bumps.php — majors, migration guides, feature gate input

```bash
cp composer.lock .spryker-upgrade/state/composer.lock.before   # during preflight
php $UP/list-major-bumps.php [--json]         # after update — exit 1 on majors
```

Classifies every spryker* package change in the lock diff: `MAJOR` (migration guide mandatory —
emits a docs search URL, the module CHANGELOG URL, and a GitHub compare URL per package),
`minor/patch`, `NEW` (input for the developer opt-in feature gate), `REMOVED` (must be
explained). A `spryker-feature/*` metapackage that moves to another release group is counted as a
feature release (`featureReleases`), never as `MAJOR`: it has no migration guide, and its modules
are classified on their own lines. Migration guides are located via web search
(`site:docs.spryker.com upgrade the <Module> module`) — the docs URLs are per-PBC and not
mechanically derivable. Report: `.spryker-upgrade/state/lock-diff-report.json`.

## check-legacy-css-classes.php — legacy CSS classes vs what vendor actually emits

For releases that cross a CSS framework major (Bootstrap 3 → 5). Rewriting every class the
framework's changelog lists as removed is unsafe: most of those classes are conventions core still
emits, and some are selected by vendor JavaScript, so rewriting them breaks vendor behaviour.

```bash
php $UP/check-legacy-css-classes.php                  # Bootstrap 3->5 default list, Zed
php $UP/check-legacy-css-classes.php --layer=Yves     # storefront instead
php $UP/check-legacy-css-classes.php --classes=a,b    # your own list
php $UP/check-legacy-css-classes.php --verbose        # show the vendor evidence lines
```

It checks whether **vendor, at the installed release, still emits or selects the class itself**,
which is answerable from source with no browser, no compiled CSS and no built assets. Verdicts:

- `MIGRATE` — absent from vendor templates *and* vendor JS. A genuine leftover; safe to convert.
- `KEEP` — vendor still emits it in its own templates, so core styles it deliberately.
- `KEEP (JS)` — **vendor JavaScript selects or toggles it.** Rewriting detaches project markup from
  vendor behaviour. Typical Back Office cases: `has-error` (`gui` `tabs.js` marks invalid tabs),
  `hidden` (`init.js`/`tabs.js` toggle it), `form-group` (`sales-order-threshold-gui` does
  `.parents('.form-group').addClass('hidden')`), `btn-default` (`init.js` swaps it on hover) and
  `control-label` (`discount`'s query builder generates the markup).
- `PAIR` — vendor emits the legacy class *and* its modern equivalent on the same element
  (`nav-item pull-left float-start`). Mirror the pair; do not replace.

It scans **every** Spryker vendor package's `assets/<Layer>/js`, not just the module that seems to
own the behaviour, because the JS dependencies are spread across packages.

Exit 1 only when something is `MIGRATE`. It never rewrites anything: `KEEP (JS)` rows in
particular need a human to leave them alone. If vendor templates cannot be found at all it exits 2
rather than reporting everything as `MIGRATE`, because a false `MIGRATE` verdict leads to breaking
rewrites.

## check-platform-alignment.php — is this host a valid place to resolve at all?

Run this in **Phase 0**, and in Phase 1.2 with `--target` set to the new image's PHP before the
deploy files change — always before the first `composer update`. It answers two questions: will a
lock resolved here install on the machine the project runs on, and does `vendor/` hold what
`composer.lock` records?

```bash
php $UP/check-platform-alignment.php                 # report
php $UP/check-platform-alignment.php --vendor        # only vendor/ vs composer.lock (Phase 0, before the detector baselines)
php $UP/check-platform-alignment.php --target=8.3.2  # override the detected deployment PHP
```

The full result goes to `platform-alignment-report.json`.

The mechanism: for example, a project declares `require.php: ">=8.3"` and runs `spryker/php:8.3`. A
host on PHP 8.5 satisfies `">=8.3"`, so composer raises no objection and resolves dev tooling
(`doctrine/instantiator`, `symfony/type-info`, `lcobucci/clock`, `phpunit`) to versions needing PHP
8.4+. The lock installs on that host and in no container:

```
Your lock file does not contain a compatible set of packages.
doctrine/instantiator 2.1.0 requires php ^8.4 -> your php version (8.3.32) does not satisfy that
```

Without the check this surfaces only when `docker/sdk up` fails at `composer install`, several phases
later, and any test run on the host in the meantime ran on the wrong PHP minor.

It reports:

- **host PHP vs the image tag of every `deploy*.yml` git does not ignore** — and flags deploy files
  that *disagree* with each other, since then there is no single platform to resolve for. A
  gitignored deploy file (a developer's `deploy.local.yml`) is named in a note and not read;
- **a `config.platform.php` newer than the deployment PHP, or outside `require.php`** — the fix is
  one: set it within `require.php` and not newer than the deployment PHP (major.minor when the target
  is an image tag). The reference demo shops set it to the lowest version `require.php` allows. A
  `config.platform.php` at the deployed minor or lower passes;
- **locked packages that cannot install on the target PHP** — the decisive check, and what
  `docker/sdk up` would otherwise discover at install time;
- **`vendor/` packages that differ from `composer.lock`** (`VENDOR`: version or dist/source reference
  differs, missing, or extra; read from `vendor/composer/installed.json`). A detector baseline taken
  on a stale `vendor/` is wrong;
- **extensions the lock requires that this host lacks** (`ext-redis`, `ext-pgsql`). This is a separate
  failure: composer on this host cannot resolve those packages at all. The answer is to run composer in the container — never
  `--ignore-platform-req`, which fakes the requirement and re-creates the uninstallable lock.

The target is `--target` when given, otherwise the image tag's `.0` floor.

Exit 1 on anything that can produce an uninstallable lock or a stale `vendor/`, 0 when aligned.

## CI wiring

Two of these are cheap enough to gate every PR, and both catch damage that is otherwise invisible
until runtime:

```bash
php $UP/check-typed-members.php     # fatals on class load
php $UP/check-plugin-usage.php      # missing (not deprecated) plugins
```

Neither needs a snapshot, a database or a search backend — just an installed `vendor/`. Failing the
build on exit code 1 stops a change that would return 500s in the Back Office before it deploys.

For dependency-bumping PRs (dependabot, the Spryker upgrader), also wrap the change in a
`snapshot` → `verify` pair for `check-dead-overrides.php` and `twig-shadow-map.php`, since those
compare against pre-upgrade state and cannot work from a single point in time. Where CI boots the
application, `backoffice-smoke.php --baseline` on the base branch and a plain run on the PR catch
vendor-to-vendor conflicts no static check sees.

Note `check-constraint-style.php` exits 1 merely for *reporting* exactly-pinned third-party packages,
which is informational — treat its output as a review item, not a gate.

`coverage-gaps.php` can run in CI where the job has the project's `vendor/`, but gate it on a
*ratchet* rather than on zero: record `counts["core-extended without test"]` from
`.spryker-upgrade/state/coverage-gaps-report.json` and fail when a PR increases it. New customisation then arrives with a test, without requiring full
coverage before merging.

## Known limits

- **Yves theme fallback** assumes the vendor theme is `default`.
- **`check-typed-members.php`** resolves the parent from source text; a parent reached through an
  unusual alias or a trait may be missed. It also only inspects classes that declare untyped members,
  so it says nothing about classes that are already fully typed.
- **`coverage-gaps.php`** does not follow HTTP tests (Glue Cest, Yves acceptance, Cypress), so a
  class reached only through an endpoint counts as untested. It measures whether a test *reaches* a
  method, never the quality or assertion depth of the test. Its other limits are in
  [scripts/coverage-gaps/coverage-gaps.md](scripts/coverage-gaps/coverage-gaps.md) § Limits.
- **`backoffice-smoke.php`** requests table endpoints without DataTables parameters and follows only
  navigation links; pages reached only through a form or a row action are not visited.
- **`check-tooling-alignment.php`** compares against the one reference demo shop it is given; a
  project derived from a different demo shop needs that one as the reference. Of the frontend
  toolchain it compares Node and npm only (deploy files, `package.json` engines); Angular, the Back
  Office and Merchant Portal builders and the other `package.json` entries are not compared.
- **`check-constant-overrides.php`** reads classes and interfaces only; constants declared in traits
  and enums are not compared. Values that reference other classes are compared as text, so an alias
  change in a referenced constant reads as a difference.
- **`check-performance.php`** detects the widget by its `{% widget 'ProductGroupWidget' %}` call in
  the three molecule templates; a project that renders product groups through another template is
  reported as not rendering them. `--scan-code` matches lines, not data flow: a call in a loop body is
  a candidate whether or not it repeats per iteration, and a loop that calls a method which queries is
  not seen. `--init` lists the pages the index links and the pages of its folder; a guideline page
  outside the folder that the index does not link is not listed. `--verify` checks that every page
  and fix has a complete status, not that the evidence is true or that a page's fixes are complete.
- **`storage-search-counts.php`** counts rows, not content: a publisher that writes the right number
  of rows with wrong data is not detected.
- **`resolve-constraints.php`** cannot decide cohort migrations — it detects the deadlock
  (OSCILLATION / "would LOWER") and hands over to `unpin-feature-driven-modules.php`.
- **No detector covers** Propel schema merges, glossary keys, ACL/navigation for new Backoffice
  routes, or pure behavioural change. Those are Phase 5 process gates and tests, and the matrix marks
  them as such.

## Scope rule these detectors serve

Every detector here answers one question: **did the project's existing behaviour survive the version
bump?** None of them asks whether the project should adopt something new.

An upgrade updates what the project already has; a version bump does not authorise integrating the
architecture, DI mechanism or feature that the new version enables. A capability the project never
used and still does not use is therefore not a finding, and a new version's recommendation is no
reason to adopt something inside an upgrade. When restoring existing behaviour appears to require
adopting something new, report it as a vendor BC break instead of re-architecting. See the Scope
section of `SKILL.md`. The three places where something new is adopted are all
explicit: the tooling/Docker SDK alignment of Phase 1.2 (the release's own toolchain), the
deprecation replacements the developer chooses at gate #3, and the performance guideline fixes of
Phase 6.2, applied only where the shop's visible behaviour stays the same: `S` fixes without a
question, `M` and `L` fixes on the developer's decision.

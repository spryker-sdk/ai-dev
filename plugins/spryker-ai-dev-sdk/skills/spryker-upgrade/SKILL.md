---
name: spryker-upgrade
description: "Upgrades a Spryker project's modules and features to a newer release with baselines, test coverage, constraint fixes and damage detection. Use for 'upgrade the project' or a package bump."
---

# Spryker Project Upgrade

## Non-negotiables — read these before Phase 0, re-read them on every compaction

These five rules apply to every phase and lane; § Hard rules at the end does not repeat them.

1. **An upgrade changes versions only.** Never integrate a feature, DI mechanism, storage backend or
   extension point the developer did not explicitly ask for, even when the new version supports it.
   A capability the project never had is outside the definition of damage. If restoring existing
   behaviour looks impossible without adopting the new thing, report it as a **vendor BC break**
   instead of re-architecting. Full rule, and its one exception (Phase 6.2 performance fixes): § Scope.
   *Failure signature:* the plan contains a file the project never had (`config/bundles.php`, a new
   service config, a new provider registration) that no phase's detector asked for.
2. **Baselines come first.** Phase 1 does not start until `check-baselines.php` exits 0: without the
   pre-upgrade results nothing tells upgrade damage from what was already broken.
   *Failure signature:* a constraint edit or `composer update` before `check-baselines.php` passed.
3. **Lane 0 is mandatory.** No major bump ships without its migration guide processed, or an
   explicit `none published` record naming the module and version pair.
   *Failure signature:* `list-major-bumps.php` lists a module that appears in no Lane 0 record.
4. **Re-run the detectors after every resolution lane.** Fixes create new conflicts, and a fix in
   one lane routinely resolves or reveals entries in another.
   *Failure signature:* a lane closed on a report file whose mtime predates that lane's last edit.
5. **A red detector, PHPStan or sniffer regression, or failing test blocks the next phase. Never
   suppress.** Not with a baseline entry, a phpcs/phpstan ignore, or narrower analysed paths.
   *Failure signature:* the diff touches `phpstan-baseline.neon`, a `@phpstan-ignore`, a phpcs
   exclude, or a detector's exclude list — none of which is ever part of an upgrade's deliverable.

**Plan tracking is mandatory.** At the end of Phase 0, create one `TaskCreate` task each for Phase
0.5, 1, 1.2, 1.5, 2, 3, Lane 0, Lanes 1–4, Lane 5 (if reached), Phase 4.9, 5, 5.5, 6, 6.1, 6.2, 6.5, 6.8 and 7,
and drive them with `TaskUpdate`: `in_progress` on entry, `completed` only once its checks are green; a
detector re-run that reopens a lane reopens its task. `TaskList` survives compaction; nothing else does.

**Locate the scripts:** `<skill-dir>/scripts/`, where `<skill-dir>` is the path reported as
`Base directory for this skill:` when this skill loaded — that line is correct for every install. `$UP` below stands for
whichever resolves — substitute it inline as a literal path; never set a shell variable and never
`cd`, both prompt on every call. Run them from the project root: they write every snapshot and report
into `<project>/.spryker-upgrade/state/`, created self-gitignoring. The scripts are listed in
`README.md` next to this skill; your job is to run the phases in order, do the semantic resolution
work, and stop at the gates that belong to the developer.

**No explanatory comments and no suppressions in code.** Use method and variable names that say what
the code does. Allowed: the license header, docblock tags, `{@inheritDoc}`, Spryker `Specification:`
blocks, and an `upgrade-debt:` docblock on a temporary shim. `check-added-comments.php` — which also
reports added `phpcs:ignore`, `@phpstan-ignore` and similar as `suppression` — must exit 0 at the end
of every lane and in Phase 7.

## Scope: an upgrade updates only what the project already has

**The deliverable is the project doing exactly what it did before, on newer versions.** Modernising
the project or moving it onto the vendor's recommended architecture is out of scope. **Exception:** the
Phase 6.2 performance guideline fixes are part of the deliverable: the developer asks for them with it.

- **Moving a module to a newer version does not authorise adopting what that version enables** — a
  new architecture, DI mechanism, storage backend or extension point.
- **No new feature is integrated unless the developer explicitly asked for it.** This is Phase 6's
  rule, and it applies equally to new capabilities inside a module the project already had — easier
  to miss, because no new package shows up in the lock diff.
- **Damage is the project's existing behaviour changing or disappearing.** A feature the project
  never had is outside that definition.

When a vendor change breaks existing behaviour and the only visible fix adopts something new, read [references/scope.md](references/scope.md): a worked example, and the rules for a project-side shim.

**Use the siblings rather than reinvent:** `spryker-docs-research` (Lane 0 guides),
`codecept-functional` (Phase 0.5 tests), `cypress-migration` (storefront E2E), `static-validation`
(phpcs/phpstan per lane), `spryker-runtime` / `boot-and-verify` (booting and exercising the app), and
the `spryker-verifier` agent (Phase 6.5 visual and login-gated checks).

**Environment.** `docker/` is a clone pinned by `.git.docker` or a git submodule; a missing one is not
an unavailable environment: run `php $UP/check-tooling-alignment.php --docker-checkout` and `docker
info` first. Run composer, PHPStan, the
sniffer and the tests in the container (`script -q /dev/null docker/sdk cli <cmd>`); the detector
scripts run on host PHP, `coverage-gaps.php` (Phase 0.5) in the container. Never modify `vendor/`. Read
[references/environment.md](references/environment.md) before the first boot in Phase 0, in Phase
4.9, and when a command behaves differently in the container than on the host.
Before the first `composer` command, run the shared environment preflight in
[../spryker-feature-install/references/environment-preflight.md](../spryker-feature-install/references/environment-preflight.md).

**Tool output.** Read the summary that `run-tools.php` and `compare-tool-runs.php` print. Open a log
file only for the failing part and search it for that part; never read the whole file. Do not read `tool-comparison-*.json`; to see
more new findings, run `compare-tool-runs.php` again with `--limit N <tool>`. When a run is stopped
before it ends, `tool-runs-<run>.json` holds the tools that finished: run the other tools again.
For the detectors and `run-detectors.php`: process each printed finding not marked `[Phase 0]`, and a
`[Phase 0]` finding where the lane says so. Apply the `For each` line of its category. When a `more`
line is printed, run its command (`$UP` substituted) until no `more` line is left. Do not read the
report files. The findings of `check-platform-alignment.php`, `check-vendor-class-replacement.php`
(Phase 0 step 5) and `check-constraint-style.php` (Phase 1.5) belong to no lane: process them in
those steps.

**Coverage matrix.** Every known failure mode, what detects it and which phase resolves it is in
[references/coverage-matrix.md](references/coverage-matrix.md). When something turns up that you cannot
place, read the section for its area (the headings name the area and the rows); a `matrix #N`
reference names the row. Before the Phase 7 report, read all sections; a new failure mode gets a row and a check.

## Phase 0 — Preflight and baselines (abort on failure)

1. `git status` must be clean; create branch `upgrade/<target-release>`.
2. Before any edit, record the diff base: `php $UP/check-added-comments.php --record-base`.
3. **Boot the pre-upgrade environment** with `docker/sdk up -t --build --assets --data`, after § Before
   the Phase 0 boot of [references/environment.md](references/environment.md); every baseline below and the Phase 0.5
   tests run in it. The boot runs `composer install` in the container when `vendor/` is absent;
   otherwise run `script -q /dev/null docker/sdk cli composer install`.
4. `php $UP/check-platform-alignment.php --vendor` exits 0 (else `composer install` in the container):
   snapshots taken against a stale `vendor/` are wrong. Then the detector baselines:
   ```bash
   php $UP/run-detectors.php phase0             # exit 1 = findings: the Phase 0 baseline, not a stop
   php $YI/yves-integration-scan.php snapshot  # storefront widgets the project already does not render (Phase 6.1)
   cp composer.lock .spryker-upgrade/state/composer.lock.before
   cp $UP/storage-search-counts.php .spryker-upgrade/state/   # publish baseline: workers idle, queues empty
   script -q /dev/null docker/sdk cli php .spryker-upgrade/state/storage-search-counts.php --snapshot before
   ```
   `run-detectors.php` exit 2 names a detector that did not run: run it alone, fix the cause, run it
   again. A Phase 0 result or snapshot is not replaced (exit 2 or `SKIPPED`): after a fix of a pre-existing break, run
   `run-detectors.php phase0 --force`. Phase 0.5 runs `coverage-gaps.php`.
5. MISSING plugins, config problems or unloadable classes in these baselines are pre-existing breaks,
   usually leftovers of a removed feature. Surface them, offer to fix first, at minimum record counts.
   Platform problems (`check-platform-alignment.php`) are fixed before the first composer update;
   each VENDOR_CLASS_REPLACED entry (`check-vendor-class-replacement.php`) gets a decision here.
6. **Static baselines** (record, don't fix):
   ```bash
   php $UP/run-tools.php baseline codecept-build phpstan sniffer evaluator
   ```
   When the printed sniffer entry point is wrong, run it again with `--sniffer "<command>" --force`.
7. **Baseline test run** — projects routinely start with red tests, often because of their own
   customisation, so the post-upgrade result means nothing without it:
   ```bash
   php $UP/run-tools.php baseline codecept-build tests --tests-args=--no-exit
   ```
   Add `--env NAME=VALUE` for each environment variable the developer sets for the tests, and
   `--codecept-options "<options>"` once for each test configuration the project runs, in the order
   to run them. The run pins the invocation (matrix #66); every later run uses it. It writes the
   failing tests, by suite, to `failing-tests-baseline.txt`. Take the report's "Tests already red
   before the upgrade" list from that file; a suite that cannot run is named with the reason, never
   counted as passing.
8. **Back Office crawl baseline** — every navigation page and every table data endpoint; `--baseline`
   writes `backoffice-smoke-baseline.json`; record the pages exit 1 lists (exit codes, credentials:
   [references/verification.md](references/verification.md) § The crawl):
   ```bash
   SPRYKER_BACKOFFICE_USER=<user> SPRYKER_BACKOFFICE_PASSWORD=<password> php $UP/backoffice-smoke.php --url <zed base url> --baseline
   ```
   **Glue API baseline:** generate the route list, then `php $UP/api-smoke.php --baseline --user
   <app>=<user>…` ([references/api-smoke.md](references/api-smoke.md)); exit 2 writes nothing.
9. **Gate the baselines:** `php $UP/check-baselines.php` exits 0 before Phase 1 starts. It names each
   baseline file above that is missing or holds no result of its tool: re-run that command.
   `--no-backoffice --no-api` (`--no-data`) only when the environment cannot boot (with data); the report then says the crawl and the API check (publish check) never ran.
10. **Create the task list** (§ Non-negotiables) as the last action of Phase 0.

## Phase 0.5 — Verifiability gate (developer gate #1)

What breaks silently is what customises core: a dead override still loads, a replaced plugin stack
still boots, a stale template still renders.

`coverage-gaps.php` follows the calls of each test method and lists the project classes that extend
core and have methods no test reaches. It loads project classes, so it runs in the container, before
the first package change and never after it:

```bash
mkdir -p .spryker-upgrade/coverage-gaps
cp $UP/bootstrap.php $UP/detector-output.php .spryker-upgrade/
cp $UP/coverage-gaps/coverage-gaps.php .spryker-upgrade/coverage-gaps/
script -q /dev/null docker/sdk cli php .spryker-upgrade/coverage-gaps/coverage-gaps.php --section=not-analysed,core-extended
```

The first line is the verdict with the counts, then at most 8 lines per section. In a `more` line,
`php $UP/coverage-gaps/coverage-gaps.php` stands for the container command above. Flags: `--help`.
Exit 0: each core-extended class has a tested method. Exit 1: core-extended classes have no test.
Exit 3: the classes under "Could not analyse" did not load; they are pre-existing breaks (Phase 0
step 5). Exit 3 wins over exit 1: handle the core-extended classes it still lists as for exit 1. Exit 2 or another code: it did not run; stderr says why (PHP 7.4+, `nikic/php-parser` ^5:
`scripts/coverage-gaps/coverage-gaps.md`); fix it, run again.

The end of each finding line says what to do ([scripts/coverage-gaps/coverage-gaps.md](scripts/coverage-gaps/coverage-gaps.md) § Output); log `delete instead of testing` methods as dead code in `findings.md`.

Factories, `*Config` and `*DependencyProvider` are wiring and get no test. Shadowed templates are
`twig-shadow-map.php`'s surface, wired vendor plugins `check-plugin-usage.php`'s (both in Phase 0).

Report the counts `core-extended without test` and `core-extended partial` to the developer, and ask the user a structured question (use your harness's question tool if it has one, otherwise ask in chat and wait):

- **Write tests for the core-extended classes without a test first (recommended)** — a test written
  after the upgrade pins whatever the upgrade produced.
- **Cover a chosen subset** — typically checkout, pricing, cart, order flow; the developer knows which.
- **Proceed without new tests** — then the report states which lanes were verified statically only.

When the developer chose to write tests, read [references/testing.md](references/testing.md) § Phase 0.5 — the rules before the first test, and hand the writing to `codecept-functional`.

Commit the tests on their own branch, green against the current version — that branch becomes **the
tests pull request**, and the upgrade branch starts from it. With no new tests there is no tests pull
request; record why (the developer proceeded without them, or the suite already covered the gaps) for
the handover report.

**Log every defect that already exists on the current release** in `.spryker-upgrade/state/findings.md`
([references/handover-report.md](references/handover-report.md) § The findings log). A test pins current
behaviour, wrong or not; the log is how the wrong behaviour reaches the project team. Keep logging in
every later phase — Phase 0's red tests, the Back Office crawl baseline, the verifier, lane reading.

## Phase 1 — Target selection (developer gate #2)

**Build the current-state inventory from `composer.lock`.** `composer.lock` records the installed
state; `composer.json` records the intent. The two diverge routinely: loose constraints, modules bumped since the feature was pinned.

```bash
php -r '$l=json_decode(file_get_contents("composer.lock"),true); foreach(array_merge($l["packages"],$l["packages-dev"]??[]) as $p) { if (str_starts_with($p["name"],"spryker-feature/")) { echo $p["name"]," ",$p["version"],PHP_EOL; } }'
grep '"spryker-feature/' composer.json    # the intent, for comparison only
```

1. **Report divergence before the update**, one line per feature: `<feature>: lock <resolved> / json
   <constraint>`. Name every constraint that does not pin the resolved version exactly (`^`, `~`, `*`,
   `dev-*` — a divergence to state, never a version to infer from) and every feature present in one
   file only (matrix row 38: a lock too stale to trust). *Failure signature:* a target chosen from a
   `^x.y` constraint, so the report's "current" release is not the one the lock installed.
2. A target the developer already named is the target: do not ask. Otherwise find newer releases
   (`composer show -a spryker-feature/spryker-core | grep versions`) and ask with
   a structured question — never pick silently: **next release group (recommended)** — the smallest
   reviewable step, repeating the skill per release — or **latest release**, one big jump.
3. **Record the security releases** after the installed release up to the target, and save the old
   vendor packages: [references/security-fixes.md](references/security-fixes.md) § Phase 1.

## Phase 1.2 — Tooling, Docker SDK and deploy files

Start the release-steps log `.spryker-upgrade/state/release-steps.md` here, and add to it in every
later phase ([references/release-steps.md](references/release-steps.md) § 1).

The target release also means a Docker SDK version, an image, and the dev tooling its code is checked
with; the Spryker composer update touches none of them. Align them with the **reference demo shop of
the target release**, each as its own commit, following
[references/tooling-and-docker-sdk.md](references/tooling-and-docker-sdk.md) step by step:

Its § Phase 1.2 — the steps in order lists the four steps; its numbered sections hold the detail.

If the new tools cannot resolve or run against the pre-upgrade modules, or move a runtime package
across a major, the tooling step (and an image tag the old lock cannot install on) defers until right after Phase 2 (the reference's § When the new tools cannot resolve against the old code).

## Phase 1.5 — Constraint style (before the release-group update)

Bumping the `spryker-feature/*` meta-packages alone cannot resolve while individual modules are pinned
`~x.y.z`, exactly, or `^0.x`; read [references/constraints.md](references/constraints.md) on entry. Set every
`spryker-feature/*` constraint in `composer.json` to the target release first; then:

```bash
php $UP/check-constraint-style.php            # report patch-locked + merged constraints
php $UP/check-constraint-style.php --relax    # rewrite ~/exact -> ^ (review the diff)
php $UP/resolve-constraints.php --max-rounds=8
# only on OSCILLATION / "would LOWER" (a cohort that must move together):
php $UP/unpin-feature-driven-modules.php --match=<substr,substr> --dry-run
php $UP/unpin-feature-driven-modules.php --match=<substr,substr>
php $UP/resolve-constraints.php --max-rounds=8
```

`resolve-constraints.php` runs `composer update --dry-run` on the host only to discover constraints;
it changes `composer.json` alone. After another composer run, restore `composer.lock` and `vendor/`
as [references/constraints.md](references/constraints.md) § Restore says. Phase 2's full update in the container is the authoritative resolution. The
resolver's major-crossing list is the Lane 0 worklist. UNRESOLVED entries — an eco package pinning
an old core major, a security advisory — go to the developer, never around them: never disable
advisory blocking, and never drop a package to make the tree resolve (Lane 5).

## Phase 2 — Composer update

1. Confirm every `spryker-feature/*` constraint is on the chosen release.
2. Run a **full** update in the container:
   `script -q /dev/null docker/sdk cli composer update --with-all-dependencies`. Not a filtered
   `spryker*/*` update: that re-uses the lock's root requirements, so removed pins keep conflicting
   (matrix #35), and it leaves the tooling behind. Phase 1.2's constraints say where tooling may move.
3. On resolution failure read `composer why-not`, adjust the blocking constraint, retry. Never
   `--ignore-platform-reqs`. Record every constraint the resolver changed — the diff is reviewed.
4. A tooling step Phase 1.2 deferred runs now, as its own commit, re-baselined before Phase 3. Fix a fatal that stops a re-take first (verification.md § Phase 5 — the rules).
5. Do [references/security-fixes.md](references/security-fixes.md) § Phase 2 — check against composer.lock.

## Phase 3 — Detection (run all, collect before resolving)

```bash
php $UP/run-detectors.php phase3               # exit 1 = findings; each verdict line names them
php $UP/run-tools.php detect phpstan
php $UP/compare-tool-runs.php detect phpstan   # exit 1 = new PHPStan errors against the baseline
```

With composer-merge-plugin, add `--typed-members-dir vendor/<vendor>/<pkg>/Bundles` to
`run-detectors.php phase3`. Present a
summary: packages moved (majors highlighted), conflicts per lane, NEW packages, deprecated items.
PHPStan errors only a database, a search backend or the bootstrap explain are environment gaps (matrix #50).

**Security fixes in project overrides.** When `security-fixes.md` has a `fixed` row, do [references/security-fixes.md](references/security-fixes.md) § Phase 3 — project overrides.

## Lane 0 — Migration guides (mandatory for every major bump)

For each package in the MAJOR list of `.spryker-upgrade/state/lock-diff-report.json`, follow [references/lanes.md](references/lanes.md) § Lane 0.

## Lanes 1–4 — Conflict resolution

Work lane by lane; commit each lane separately. **Closing a lane** means: the detectors of that lane
re-run and green against the baseline (Lane 1 `check-typed-members.php` and
`check-dead-overrides.php verify`; Lane 2 `twig-shadow-map.php diff` and `check-performance.php`;
Lane 3 `check-plugin-usage.php`; Lane 4 `check-config-constants.php`; `check-constant-overrides.php`
for the lanes its entries name), `php $UP/run-detectors.php phase3 --limit 0` for the counts of the
other detectors, no PHPStan regression, `php $UP/check-added-comments.php` exits 0. Read the lane's
section of [references/lanes.md](references/lanes.md) when you enter it.
`constant-overrides-report.json` entries name their lane: 3 DependencyProvider, 4 Config/Constants, 1 other.

- **Lane 1 — Dead overrides and broken classes**, **Lane 2 — Shadowed frontend/presentation files**, **Lane 4 — Config constants and transfer definitions**: the inputs and the order of work are at the top of the lane's section in [references/lanes.md](references/lanes.md).
- **Lane 3 — Plugin stacks and deprecations** (`plugin-usage-report.json`) — below.

### Lane 3 — Plugin stacks and deprecations (developer gate #3)

Read [references/lanes.md](references/lanes.md) § Lane 3 on entry: gate #3 rules at its top; `deprecations.php table|decide|check|accept|verify` records the decisions and the checks.

### Lane 5 — A dependency with no compatible release (developer decision)

When `resolve-constraints.php` reports UNRESOLVED for a third-party/eco package, establish why, then
present drop / fork / wait with the feature's footprint and let the developer choose — never drop
unilaterally. The analysis and the drop procedure are in [references/lanes.md](references/lanes.md).

## Phase 4.9 — Boot the upgraded environment (always attempted)

Before the boot, do [references/lanes.md](references/lanes.md) § Application containers and the install recipe.
Boot the upgraded code as in [references/environment.md](references/environment.md)
(`docker/sdk boot deploy.dev.yml`, then `docker/sdk up -t --build --assets --data`), with the Docker SDK
on the Phase 1.2 version and the same topology as the Phase 0 baseline. As soon as the stack is up,
run the Back Office crawl (Phase 6.5 command): a vendor-to-vendor conflict breaks many pages at once,
and this is the cheapest point to find it. Then a new route list and `php $UP/api-smoke.php`
with the Phase 0 `--user` options (exit 1: a new 5xx, status or keys). "Could not boot" is only acceptable
after `check-tooling-alignment.php --docker-checkout` and `docker info` have been shown; then record which checks it costs.
**Publish check:** re-run the Phase 0 counts command with `--snapshot after`, then `--compare before after`.
`--snapshot` exits 1 (`REFUSED`) while a queue holds messages (a `*.error` queue only gets a NOTE; never purge a queue),
`--compare` when the `data/import` or store inputs changed: let the workers finish or fix, repeat. Compare exit 1 is upgrade damage (a lost publisher, plugin or subscriber): trace each table per
[references/verification.md](references/verification.md), and re-check after Phase 5.5.

## Phase 5 — Regenerate artifacts & verify

```bash
script -q /dev/null docker/sdk cli vendor/bin/console transfer:generate
script -q /dev/null docker/sdk cli vendor/bin/console propel:migration:diff   # inspect; NEVER auto-migrate
script -q /dev/null docker/sdk cli vendor/bin/console search:setup:index-map
script -q /dev/null docker/sdk cli vendor/bin/console navigation:build-cache
php $UP/run-tools.php verify evaluator phpstan sniffer
php $UP/run-tools.php verify codecept-build tests --tests-args="-x Acceptance"
php $UP/compare-tool-runs.php verify   # exit 1 = new findings or failing tests against the baselines
script -q /dev/null docker/sdk cli npm run yves   # only when the project runs Yves
php $UP/check-tooling-alignment.php --reference .spryker-upgrade/state/reference
```

Read [references/verification.md](references/verification.md) before the first of these. The rules:

- [references/verification.md](references/verification.md) § Phase 5 — the rules.

## Phase 5.5 — The full suite against the final code, in the real environment

Until the suite has run in the booted environment against the final code, it has not verified the
upgrade. Run it after Phase 5's regeneration, never before.

```bash
php $UP/run-tools.php final codecept-build tests
php $UP/compare-tool-runs.php final tests
```

Compare per suite with the test baseline (as in Phase 5) and classify every failure before fixing as
app damage, harness damage or already red ([references/verification.md](references/verification.md)
§ Phase 5.5 has the signatures and the response to each).

**A Phase 0.5 test that fails after the upgrade has detected a behaviour change.** Explain the change, get the developer to
confirm it is intended, then move the expectation in its own commit with the reason in the message.
Never relax an assertion or delete a test to get green.

## Phase 6 — New features gate (developer gate #4)

Two kinds of "new" need this gate, and only the first is visible in the lock diff:

1. **New packages** — the NEW list in `.spryker-upgrade/state/lock-diff-report.json`.
2. **New capabilities inside modules the project already had** — Lane 0's second pile, a
   `class_exists` branch (matrix #64), a new extension point (performance fixes: Phase 6.2, not here).

Fetch each description (`composer show <pkg>` + release notes) and ask the user a structured question (use your harness's question tool if it has one, otherwise ask in chat and wait)
(multiSelect): integrate now / defer / never. Nothing new is wired in the upgrade branch: each accepted
feature goes to `spryker-feature-install` after the upgrade pull request, one feature per run, on its
own branch (it includes the optional storefront placement step). REMOVED packages: explain each.

## Phase 6.1 — Storefront placement (optional, suggested)

Skip this phase when the project has no Yves storefront. Otherwise read [references/storefront-placement.md](references/storefront-placement.md) after the lanes and Phase 6, and follow its steps.

`$YI` is `<skill-dir>/../yves-twig-integration/scripts/` (the sibling skill shipped in the same plugin),
substituted inline like `$UP`; it writes to `<project>/.ai-dev/yves-integration/`.

For the handover report, read the release notes of every release after the starting release, up to
the target (`spryker-docs-research`), and list the features the project could adopt:
[references/handover-report.md](references/handover-report.md) § 6. `check-upgrade-report.php handover` checks the release list.

## Phase 6.2 — Performance fixes

Read [references/performance.md](references/performance.md) on entry: § Phase 6.2 — in short, then § Phase 6.2 step by step. `php $UP/check-performance.php --verify` exits 0 before Phase 6.5.

## Phase 6.5 — Back Office crawl and browser verification gate

Read [references/verification.md](references/verification.md) § Phase 6.5 — the two parts on entry, and do both parts in order: the crawl of the whole Back Office, then the `spryker-verifier` agent with the report path that part names.

## Phase 6.8 — Release steps verification

Do [references/release-steps.md](references/release-steps.md) § 2 in order. `verified` needs the
`dump-state.php --compare` result; the report check refuses it without.

## Phase 7 — Report & handoff

`php $UP/check-added-comments.php` and `php $UP/check-performance.php --verify` exit 0 first. Then
write two reports:

- **The developer report** — the sections [references/verification.md](references/verification.md)
  lists (shape: [EXAMPLE-UPGRADE-REPORT.md](EXAMPLE-UPGRADE-REPORT.md)), including **Tests already red
  before the upgrade** under its own heading, the gate #3 deprecation table and **Performance fixes**.
  Separate what is proven from what has not failed yet: `check-upgrade-report.php unproven` lists the
  checks that did not run; name each with its matrix rows.
- **The handover report** for the development team — Markdown or HTML for a paste into Confluence;
  ask the person which one. [references/handover-report.md](references/handover-report.md) (shape:
  [EXAMPLE-HANDOVER-REPORT.md](EXAMPLE-HANDOVER-REPORT.md)).

Write both reports by the writing rules in
[references/handover-report.md](references/handover-report.md) § Writing rules. Then
`php $UP/check-upgrade-report.php developer|handover <file>` must exit 0, or 3: then tell the developer each open item it lists.

Deliver two pull requests: the tests pull request first, the upgrade pull request built on it — or the
upgrade pull request alone when there were no new tests. One upgrade pull request per release group.
Ask before committing or opening a pull request.

## Hard rules

- Offline / lookup failure → say so and stop for that module; never invent migration steps.
- All state lives in `.spryker-upgrade/state/` (gitignored); never commit baselines, reports, the
  reference demo shop clone or `*.merge-conflict` artifacts. Prefer explicit `git add <path>` over
  `git add -A` while a Lane 2 pass is in flight.
- Never claim "verified" for what could not run: a suite already red, unrunnable, or not touching the
  customised modules proves nothing; without a booted Back Office the visual and data-migration
  results are unverified; declined tests at gate #1 mean the report names the static-only lanes.

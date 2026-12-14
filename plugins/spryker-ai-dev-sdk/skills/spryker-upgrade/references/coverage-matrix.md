# Coverage matrix — every upgrade failure mode and what catches it

Read this when a detector, a composer error or a live page shows something you cannot place, and
before writing the Phase 7 report (every row a check did not run for is a row the report names as
unproven). The ids are stable: other files refer to rows by number.

If you meet a failure mode that is not in this table, add a row (next free id) and add the check to
a detector or to the Phase 5 checks before finishing the upgrade — the matrix must stay exhaustive.

## Rows 1–24 — overrides, templates, plugins, schema and release content

| # | Use case | Detection | Resolution |
|---|----------|-----------|------------|
| 1 | Overridden vendor method removed/renamed (logic silently unhooked) | `check-dead-overrides.php` (OVERRIDE_ORPHANED) | Lane 1 |
| 2 | Vendor parent class/interface removed → Pyz class fatals | `check-dead-overrides.php` (CLASS_BROKEN) | Lane 1 |
| 3 | Vendor interface gained a method → Pyz implementor fatals | `check-dead-overrides.php` (CLASS_BROKEN) + PHPStan | Lane 1 |
| 4 | Constructor/signature change in classes Pyz factories instantiate | PHPStan (level 6, docker) | Lane 1 |
| 5 | Vendor constant/class removed that `config/*` references | `check-config-constants.php` | Lane 4 |
| 6 | Vendor constant removed that Pyz code references | PHPStan | Lane 1 |
| 7 | Shadowed Yves Twig/scss/ts changed in vendor (change never reaches shop) | `twig-shadow-map.php` (VENDOR_FILE_CHANGED) | Lane 2 |
| 8 | Shadowed Zed Presentation twig (Backoffice, OMS mails) changed | `twig-shadow-map.php` (Zed scopes) | Lane 2 |
| 9 | Shadowed vendor template removed/renamed | `twig-shadow-map.php` (VENDOR_FILE_REMOVED) | Lane 2 |
| 10 | New vendor file in an overridden component scope (template split, new sub-component) | `twig-shadow-map.php` (NEW_VENDOR_FILE, info) | Lane 2 |
| 11 | Frontend build contract changes (ShopUi, webpack, tsconfig, node deps) | `npm run yves` build in docker | Lane 2 |
| 12 | Wired vendor plugin removed → stack replaced | `check-plugin-usage.php` (MISSING) | Lane 3 |
| 13 | Wired vendor plugin deprecated (replacement named in note) | `check-plugin-usage.php` (DEPRECATED) | Lane 3 analysis → **Gate #3 — developer chooses** |
| 14 | Project plugin implements deprecated/removed vendor interface | `check-plugin-usage.php` (PORTING) | Lane 3 (removed: porting; deprecated: Gate #3) |
| 15 | New mandatory plugin wiring required by a feature | migration guide steps (Lane 0) | Lane 0/3 |
| 16 | Major version bump → documented breaking changes | `list-major-bumps.php` (MAJOR) | **Lane 0 — guide mandatory** |
| 17 | Propel schema changes (vendor + project schema XML overrides merge) | `propel:migration:diff` (Phase 5) | developer-reviewed migration |
| 18 | Transfer definition changes (vendor + Pyz transfer XML merge) | `transfer:generate` + PHPStan (Phase 5) | Lane 1 |
| 19 | Data import format/plugin changes | `check-plugin-usage.php` + migration guides | Lane 3 |
| 20 | New infra requirements (PHP image, search/key-value/broker/database versions, new or renamed `deploy.*.yml` keys) | Docker SDK release notes + `check-tooling-alignment.php` against the reference demo shop (Phase 1.2) | Phase 1.2 — deploy file update together with the Docker SDK, developer confirms |
| 21 | New Backoffice routes needing ACL/navigation entries | migration guide + `navigation:build-cache` smoke | Lane 0 |
| 22 | Missing glossary keys for new vendor templates | `data:import glossary` + E2E smoke | Phase 5 |
| 23 | Pure behavior change, no API change | Codeception suites (Phase 5) | characterization tests through the Facade/Client |
| 24 | NEW packages/features arriving with the release | `list-major-bumps.php` (NEW) | **Gate #4 — developer opt-in** |

## Rows 25–40 — constraints and composer resolution

| # | Use case | Detection | Resolution |
|---|----------|-----------|------------|
| 25 | Direct module constraints patch-locked (`~x.y.z`/exact) block feature-driven upgrade | `check-constraint-style.php` | Phase 1.5 |
| 26 | Caret on a `0.x` package is major-locked (`^0.19` excludes `0.20`) | `resolve-constraints.php` (flags `[MAJOR]`) | Phase 1.5 + Lane 0 |
| 27 | Transitive conflicts appear in waves — each bump reveals the next layer | `resolve-constraints.php` (iterative rounds) | Phase 1.5 |
| 28 | Third-party/eco package pins an old core major and blocks everything | `resolve-constraints.php` (UNRESOLVED) | developer decision: update, replace, or drop |
| 29 | `Generated\` transfers absent before `transfer:generate` (false positive) | `check-config-constants.php` (reported separately) | re-check after Phase 5 |
| 30 | Overrides of modules shipped by `spryker-eco`/`spryker-feature`, not `spryker-shop` | `twig-shadow-map.php` (glob-resolved vendor roots) | Lane 2 |
| 31 | Transitive dep blocked by a security advisory | composer output in Phase 1.5 | check the advisory's affected range — usually a **safe newer version exists** and the real blocker is an exact root pin; never disable advisory blocking |
| 32 | Exactly-pinned third-party package blocks a Spryker module needing a newer one | `check-constraint-style.php` (thirdPartyPinned) | manual bump — third-party majors have their own breaking changes |
| 33 | A third-party/eco package has NO release compatible with the target release | `resolve-constraints.php` (UNRESOLVED) + packagist version scan | **developer decision: drop the feature, fork, or wait for upstream** |
| 34 | A whole cohort must bump together (Angular 20 / Bootstrap 5 waves) — per-package bumps deadlock | `resolve-constraints.php` (OSCILLATION / "would LOWER"; a root-pinned holder of the old major is raised to its first release that accepts the new major) | `unpin-feature-driven-modules.php`, then let features drive |
| 35 | A *filtered* `composer update` re-uses the lock's root requirements, so removed pins still conflict | phantom "root composer.json require" for a package absent from composer.json | the release-group update (Phase 2) is always a **full** `composer update`. The only filtered update is the isolated tooling step of Phase 1.2, which removes no root pins |
| 36 | Much of the breaking churn ships in `x.1.0` **minors**, not at the major boundary | `twig-shadow-map.php` diffs file content over the whole range, not version numbers | Lane 2 — never scope review to major boundaries |
| 37 | A published migration guide is stale or contradicts the release | cross-check the guide against the actual tag diff / release notes | trust the diff; record the discrepancy in the report |
| 38 | A badly out-of-sync `composer.lock` makes composer report **old** root constraints for packages no longer in composer.json | conflict cites a constraint absent from composer.json | back up the lock (`.spryker-upgrade/state/composer.lock.before`), delete it, resolve fresh from composer.json |
| 39 | `composer-merge-plugin` injects root constraints from **another repository** (`extra.merge-plugin.include`) | `check-constraint-style.php` (mergedConstraints) | fix upstream — no downstream edit can override a merged root constraint |
| 40 | Merged includes are read from the **installed** `vendor/` copy, so a fixed upstream branch has no effect until it is installed | conflicts persist citing old constraints even after pointing at a fixed branch | update the providing package **alone, first** (before bumping anything else), then resolve the release group |

## Rows 41–55 — typed members, constructors, transfers, plugin successors and tests

| # | Use case | Detection | Resolution |
|---|----------|-----------|------------|
| 41 | Core adopts **PHP 8.3 typed class constants / typed properties**; any untyped override is a fatal on class load | `check-typed-members.php` | Lane 1 — add the type, or delete a redeclaration that only narrowed a docblock |
| 42 | PHP reports only the **first** incompatible member per class, hiding the rest | `check-typed-members.php` scans statically instead of loading | fix all reported at once rather than iterating one fatal per run |
| 43 | Core **appends or reorders constructor arguments** in classes Pyz factories instantiate — invisible to reflection | PHPStan (`constructor invoked with N parameters, M required`) | Lane 1 — mirror core's current argument list, including order |
| 44 | Transfer XML `strict` attribute differs from core's, at **transfer or property level** | `transfer:generate` aborts with `TransferDefinitionMismatchException` | Lane 4 — match core; scan **both** levels, one error is reported per run |
| 45 | A deprecated plugin's replacement is **already imported and registered** next to it | swapping produces a duplicate import (PHP lint catches it) | when the developer chose the swap at Gate #3: delete the deprecated entry instead of substituting |
| 46 | Two deprecated plugins **consolidate into one** successor, registered in different lists | `check-plugin-usage.php` shows two entries naming the same replacement | a decision at Gate #3, not a swap — which list keeps it; never batch-apply |
| 47 | A deprecated plugin's successor sits on a **different extension point** | compare the two classes' `Extension`/`Dependency\Plugin` interfaces | Gate #3 item: moving it to the other dependency-provider key changes semantics, so treat as porting |
| 48 | Removing a feature leaves an `{% embed %}` **wrapping** project markup | grep for the removed partial | unwrap — keep the inner block, drop the wrapper; deleting the embed loses the fields |
| 49 | `merge-shadowed-files.php --apply` leaves `*.merge-conflict` review artifacts | `git status` after a Lane 2 pass | gitignored; never commit them — `git add -A` stages them anyway |
| 50 | PHPStan output is dominated by environment gaps (no DB, no search backend, no bootstrap) | categorise before reading | only errors not explained by Propel/IndexMap/`APPLICATION_*` are upgrade damage — typically constructor arity, which no reflection-based detector sees |
| 51 | Customised module has **no test**, so a dead override / replaced stack fails silently and nothing notices | `coverage-gaps.php` (core-extended without test, exit 1) | **Phase 0.5 — propose functional tests through the Facade/Client before upgrading** |
| 52 | Test suite is **already red** before the upgrade, so "tests pass/fail" proves nothing afterwards | Phase 0 baseline suite run, results recorded (`check-baselines.php`) | compare post-upgrade run against the recorded baseline, never against "green"; the report lists already-red tests under their own heading |
| 53 | A module's test directory holds only `_support/` helpers — looks like coverage, asserts nothing | `coverage-gaps.php`: it follows calls from test methods only and skips `_support/`, so a helper reaches nothing | treat as uncovered |
| 54 | The upgrade breaks the **tests** rather than the app: vendor `SprykerTest` helpers/Testers/fixtures moved or changed signature | `codecept build` + suite run in Phase 5 | fix the test-side usage; this is damage in the harness, report it separately from app damage |
| 55 | A CSS framework major (Bootstrap 3→5) removes classes the project still uses — but most are **vendor conventions core still emits**, and some are selected by **vendor's own JS**, so rewriting them from the changelog breaks vendor behaviour | grep the class in vendor's `*/src/**/<Layer>/**/*.twig` **and** `assets/<Layer>/js` **at the target release** — never reason from the framework's changelog | keep any class vendor still emits or selects; migrate only classes absent from vendor. Where vendor pairs old+new (`pull-left float-start`), mirror the pair |

## Rows 57–72 — environment, generated files and runtime breaks

| # | Use case | Detection | Resolution |
|---|----------|-----------|------------|
| 57 | The host is not a valid resolution environment at all — it is missing **extensions** the project requires (`ext-redis`, `ext-pgsql`), so composer cannot resolve those packages | `composer update` on the host reports *"ext-redis is missing from your system"* | run composer **in the container** (`docker/sdk cli composer …`). Never use `--ignore-platform-req`: it marks the requirement as met and produces a lock the container cannot install |
| 58 | Tests pass on host PHP but the project runs a **different PHP minor** — the suite never exercised the deployed runtime | compare `php -v` against `image.tag`; any gap invalidates "tests pass" as an upgrade claim | run the suite in the container (Phase 5.5) before reporting any test result |
| 59 | The verification plan assumes a storefront the project does not have (headless / API-only projects ship `zed` + `glue` and no `yves`) | `grep -oE "application: [a-z_]+" deploy.*.yml \| sort -u` | build the browser checklist from the applications that exist; for a headless project the Back Office is the only UI |
| 60 | A **manifest** is bumped but its **lock** is not, so the thing that consumes the lock keeps installing the old version — silently. `package.json` vs `package-lock.json` is the common case: `npm ci` reads only the lock, so a Bootstrap-5 asset toolchain bump never reaches CI | `git diff --stat` shows the manifest changed and the lock did not; or run the asset build and see the lock move | update the lock **by running the installer** (`npm install`, `composer update <pkg>`), never by hand-editing. Any manifest edit verified only by reading is unverified |
| 61 | `propel:install` **deletes tracked files** — it runs migration cleanup, removing `src/Orm/Propel/*/Migration_*` files. Gitignore does not protect them if they were committed before the ignore rule existed | `git status` immediately after Phase 5 | restore with `git checkout --`. Treat every Phase 5 command as potentially write-heavy and diff the working tree after each; never assume regeneration is read-only |
| 62 | Generated artifacts land in a path the project does not ignore, so they show up as untracked noise in the upgrade diff (e.g. `src/Orm/Propel/*/Config/propel.json`) | untracked files appear after Phase 5 | add the path to `.gitignore` next to the sibling generated dirs; never commit generated output into the upgrade branch |
| 63 | A live 500 whose failing call path is **identical in the pre-upgrade versions** — so the files in the stack trace look innocent | comparing the pre-upgrade file at its tag can only **exonerate those files**; it cannot establish that the release is innocent, because the cause is often several layers above the trace. The only decisive test is a **version rollback**: check out the pre-upgrade tree, install its lock in the container, clear caches, reload the page | a "pre-existing, not upgrade damage" verdict reached by file comparison alone is unproven. The rollback takes minutes; do it before concluding, and use file comparison only to *localise* a confirmed regression |
| 64 | A vendor package adds a class whose **mere existence flips a runtime branch** (`class_exists(X)` feature detection), silently moving the project onto a code path it is not configured for | no signature changes, no removed methods, nothing any static detector sees. Found only by exercising the app | grep the new package version for `class_exists(` gates and check whether the project satisfies what the new branch requires. Restore the project's previous behaviour instead of adopting the new path (see SKILL.md § Scope); adopting it would integrate an unrequested feature. If the version offers no way back, it is a vendor BC break — report it as a blocker. Example: `spryker/container` 1.11.0 adds `ContainerDelegator`, whose presence moves `Kernel::boot()` onto the Symfony-DI path, which a project without `config/bundles.php` is not configured for |
| 65 | Application-plugin **boot lifecycle** moves between versions, so plugins that register fine never boot — every `boot()`-time side effect silently disappears (sessions, tracing, feature toggles) | a null/uninitialised service that the wiring clearly registers. Check whether the plugin's work happens in `provide()` or `boot()`, then whether anything still calls the boot stage | example: `spryker/application` 3.48 moves `bootPlugins()` out of `handle()` into a public `registerPluginsAndBoot()` driven by the Kernel, leaving `Application::boot()` — which project entry points call — a no-op. Restore the boot behaviour the project had, not by migrating it to the new mechanism. Verify by loading a page that exercises a `boot()`-time service, never by unit tests |
| 66 | A missing harness environment variable makes a specific subset of suites fail in a way indistinguishable from upgrade damage. The suite total stays identical while assertions drop, because the affected tests error before asserting | run any suspect suite **alone**. If it passes alone, the batch invocation differs from the single one — compare the two command lines before suspecting the code | omitting `SPRYKER_TESTING_ENABLED=1` makes `tests/_bootstrap.php` fall back to `APPLICATION_ENV=devtest`, so suites that need the real service config fail while the test count stays the same. **Pin the exact invocation** (env vars included) alongside the baseline numbers, and re-use it verbatim for every comparison run |
| 67 | Editing a file on the host then immediately running composer/console in the container — the container still sees the old file, so the command exits 0 having done nothing (a composer update reports no changes; `composer validate` later flags the lock as out of sync) | after any host-side edit, poll until the container observes the change before invoking the tool | mutagen/file sync is asynchronous. Verify with `docker exec … grep <the edit> <file>` in a short wait loop, then run the command. An exit 0 that changed nothing is the signature |
| 68 | The project declares a class **in a vendor's own namespace** and force-loads it via `autoload.files`, so the vendor implementation never loads at all | `check-vendor-class-replacement.php` (VENDOR_CLASS_REPLACED) | **decide before upgrading** — the copy is frozen at an older version, so upstream changes are already being discarded; re-copy from the target release and re-apply the delta |
| 69 | A copied vendor class **lost its namespace** and sits in the global namespace, so it overrides nothing while still being parsed on every request | `check-vendor-class-replacement.php` (GLOBAL_NAMESPACE_COPY) | verify nothing references the global name, then delete — the vendor class is the one in use |
| 70 | A file under `src/Pyz/` declares a **non-Pyz namespace**, so PSR-4 cannot load it — it resolves only under an optimized/classmap dump, making behaviour differ between dev and prod | `check-vendor-class-replacement.php` (VENDOR_NAMESPACE_ADDITION) + `check-dead-overrides.php` (unloadable) | move it to the namespace's real path or delete it if unreferenced |
| 71 | Tests fail with `Class Generated\Shared\Transfer\* not found` on a fresh checkout | `src/Generated` is gitignored and absent | run `transfer:generate` before writing or running any test — not a code problem |
| 72 | **Vendor packages that must move together**: a vendor-to-vendor conflict with no project code involved (for example a newer `spryker/application` next to an older `spryker/silexphp` makes every Back Office table's data endpoint return 500). No detector that reads project code can see it, and a page list derived from what the upgrade touched never visits those pages | `backoffice-smoke.php` — any page or table endpoint that passes in `backoffice-smoke-baseline.json` and fails now | find the lagging package from the failing endpoint's stack trace and `composer why-not <pkg> <version>`; lift the root pin or constraint that holds it back. Never patch `vendor/` |

## Rows 73–83 — deprecations, comments, tooling, publish and performance

| # | Use case | Detection | Resolution |
|---|----------|-----------|------------|
| 73 | Deprecated plugins and other deprecated vendor APIs stay in use after the upgrade, so the next release removes them as MISSING damage | `check-plugin-usage.php` (DEPRECATED, PORTING); PHPStan deprecation rules where the project has them; `@deprecated` on vendor classes Pyz classes extend or call | Lane 3 analysis (old vs replacement, difference, consequences) → **Gate #3**; apply what the developer chooses, list the rest in the report |
| 74 | Explanatory comments added to project code during the upgrade | `check-added-comments.php` (lines added since `base-ref` in `src/`, `config/` and `tests/`; a comment the base version of the file already holds is not added), run at the end of every lane and in Phase 7 | rename the method or variable so the comment is unnecessary; allowed are docblock tags, `{@inheritDoc}`, `Specification:` blocks and an `upgrade-debt` docblock on a temporary shim |
| 75 | New code-sniffer violations in changed files | sniffer run in Phase 5 compared against the sniffer baseline (`sniff-post-tooling.txt` when Phase 1.2 re-took it, else `sniff-baseline.txt`) | auto-fix changed files first (`-f`), fix the rest by hand; a new violation blocks like a PHPStan regression |
| 76 | Dev tooling (`phpstan/phpstan`, `spryker-sdk/evaluator`, `spryker/code-sniffer`, `codeception/*`, `phpunit/phpunit`) left on the pre-upgrade versions, so the upgraded code is checked with rules the target release no longer uses | `check-tooling-alignment.php --reference <reference demo shop>` | Phase 1.2 — align with the reference demo shop in its own commit, then re-take the PHPStan/sniffer/evaluator baselines |
| 77 | Docker SDK (`docker/` clone or submodule, `.git.docker`) left on the pre-upgrade version while the deploy files or the target release need a newer one | `check-tooling-alignment.php` (`.git.docker`, deploy image/service versions); `check-tooling-alignment.php --docker-checkout` for the `docker/` checkout | Phase 1.2 — update `.git.docker` and the `docker/` checkout (or the submodule pointer) together with `deploy.*.yml`, from the Docker SDK release notes |
| 78 | Tests written for `*Factory`, `*Config` or `*DependencyProvider` classes, or getter/wiring tests (which class or value a method returns), pass whatever the upgrade does to behaviour | review the Phase 0.5 test list before writing; `coverage-gaps.php` leaves these classes out, and a test that reaches only them proves nothing | do not write them. Wiring is covered by `check-plugin-usage.php`; behaviour is tested through the Facade (Zed) or the public Client/Service |
| 79 | A project class (DependencyProvider, Config, Factory, any other) or interface (a `*Constants` interface, any other) redeclares a vendor class or interface constant, and core changes or removes that constant's value in the upgrade: the project keeps the old value, so the core change never takes effect, or the project value has no effect | `check-constant-overrides.php` — `--snapshot` in Phase 0, default run in Phase 3 (`CORE_VALUE_CHANGED`, `CORE_CONSTANT_REMOVED`) | the lane that owns the type: Lane 3 for DependencyProviders, Lane 4 for Config and `*Constants` interfaces, Lane 1 otherwise ([lanes.md](lanes.md) § Constant overrides) |
| 80 | A publisher, storage or search plugin, or event subscriber lost in the upgrade: publish tables hold fewer rows, or none, after the same import | `storage-search-counts.php` — `--snapshot before` in Phase 0, `--snapshot after` and `--compare before after` once the upgraded environment holds the same data with the queues drained (Phase 4.9 / 5.5) | trace each table to its entity's publisher wiring and restore it ([verification.md](verification.md) § Publish check) |
| 81 | A page of the Spryker performance guidelines, as published at upgrade time, left unread, or one of its fixes left unsized, undecided, unapplied without a reason, or unreported | `check-performance.php --init` lists every page from the live guideline index and folder; read-only sub-agents per page group record each page's fixes (`<slug>-<n>`) with size (`S`/`M`/`L`), files and expected gain, or its no-fix reason, with `--scan-code` candidates; `--decisions` / `--decide` record the developer's apply / defer / skip for every `M` and `L` fix; `check-performance.php --verify` exits 1 while a page has neither, a fix has no final status or no size, or an `M` or `L` fix has no decision | Phase 6.2 — `S` fixes applied, `M` and `L` fixes as the developer decides, each only where the visible behaviour stays the same, otherwise recorded with the reason; "Performance fixes" and its Performance backlog in the report ([performance.md](performance.md)) |
| 82 | `spryker-shop/shop-ui` 1.103.0 removes `ProductGroupWidget` from the `groups` blocks of the `product-card`, `product-item` and `product-list-item` molecules: product groups (colour swatches) stop rendering where the project used them | `check-performance.php` (shop-ui crossed 1.103.0, product groups imported, no project molecule template renders the widget; exit 1) | Lane 2 — render `ProductGroupWidget` in the project molecule templates ([lanes.md](lanes.md) § Lane 2) |
| 83 | A performance fix changes what a customer type sees or can do (a page renders differently, a feature or a value disappears, data appears later) | the before/after comparison of the pages the fix touches, for every customer type the project has (guest, customer, business user), and the checks the fix names | Phase 6.2 — revert the fix and record it `reverted`; a fix that alters visible behaviour by design is recorded `not-applied` with the proposed change ([performance.md](performance.md)) |

## Rows 84–92 — workspace, platform and tooling

| # | Use case | Detection | Resolution |
|---|----------|-----------|------------|
| 84 | `vendor/` does not match `composer.lock`, so the detector baselines describe other code | `check-platform-alignment.php --vendor` (version, reference, missing or extra packages; exit 1) | Phase 0 step 4 — `composer install` in the container, then check again |
| 85 | The `docker/` checkout is not at the project's pin, so the boot and the baselines use another Docker SDK | `check-tooling-alignment.php --docker-checkout` | Phase 0 before the boot; Phase 1.2 ([tooling-and-docker-sdk.md](tooling-and-docker-sdk.md) § 2) |
| 86 | Stale generated state (`data/cache`, `src/Generated`) or untracked leftovers break the Phase 0 boot | `git status --short --ignored` ([environment.md](environment.md) § Before the Phase 0 boot) | Phase 0 before the boot; delete only with the developer's yes |
| 87 | A gitignored local deploy file counts as a deployment and gives a false PHP disagreement | `check-platform-alignment.php` and `check-tooling-alignment.php` skip gitignored deploy files | none needed |
| 88 | `config.platform.php` is newer than the deployment PHP or outside `require.php` | `check-platform-alignment.php` PROBLEM | Phase 0 — set it within `require.php` and not newer than the deployment PHP, as the reference demo shop does |
| 89 | The tooling step moves runtime packages across a major | `check-tooling-alignment.php --moved-since <lock>` (exit 1) | Phase 1.2 — revert and defer the tooling step until after Phase 2 ([tooling-and-docker-sdk.md](tooling-and-docker-sdk.md) § 3) |
| 90 | The new tools resolve but do not run with the old test helpers | the post-tooling test re-take and `check-baselines.php` | Phase 1.2 — revert and defer ([tooling-and-docker-sdk.md](tooling-and-docker-sdk.md) § When the new tools cannot resolve against the old code) |
| 91 | The old lock cannot install on the new image | `check-platform-alignment.php --target=<new minor>` (INCOMPATIBLE) | Phase 1.2 § 2 step 1 — the tooling step moves the package, or the image tag defers |
| 92 | The frontend toolchain stays behind (Node, npm, `package.json` engines, Angular and the frontend builders) | `check-tooling-alignment.php` for Node, npm and engines; no detector for Angular and the builders | Phase 1.2 for Node; Phase 2, Lane 0 and the frontend builds ([tooling-and-docker-sdk.md](tooling-and-docker-sdk.md) § 4) |

## Rows 93–97 — resolution and release groups

| # | Use case | Detection | Resolution |
|---|----------|-----------|------------|
| 93 | A feature package declares a `conflict` with a root-pinned module ("X conflicts with Y") | `resolve-constraints.php` (conflict rule; the range comes from `composer show`) | Phase 1.5 — the root constraint is raised past the range |
| 94 | A root-pinned module holds the old major of a shared dependency that a feature needs at the new major | `resolve-constraints.php` (cohort; the holder is raised to its first accepting release) | Phase 1.5, then Lane 0 for the MAJOR |
| 95 | A third-party root pin blocks the tree | `resolve-constraints.php` (raised inside its major; an exact pin or a major is UNRESOLVED) | Phase 1.5, or a developer decision |
| 96 | Composer fails after the resolution (a download, a git source without `.git`) | `resolve-constraints.php` (`--dry-run`; "composer exited N after the resolution") | none: not a constraint problem |
| 97 | A `spryker-feature/*` metapackage moves to another release group | `list-major-bumps.php` (`featureReleases`, not MAJOR) | no Lane 0 record; Phase 6 release notes |

## Rows 98–101 — security fixes

| # | Use case | Detection | Resolution |
|---|----------|-----------|------------|
| 98 | A security release between the installed and the target release is missed | `check-security-fixes.php`: the range does not cover the lock releases, a feed release in the range is not listed, or a listed release has no row | save `feed-security.xml`, list every release in the range, one row per issue ([security-fixes.md](security-fixes.md) § Phase 1) |
| 99 | The old packages are gone when Phase 3 compares the overrides | `check-security-fixes.php --overrides` exits 1 with "no old copy" | `--save-old-vendor` in Phase 1 before the update, or `composer create-project` of the old version |
| 100 | A security fix is in an npm package (`@scope/name`, `name`) | `check-security-fixes.php`: npm parts checked against every copy in `package-lock.json` | update the npm package, or give a status per part (`composer: fixed; npm: not fixed: <why>`) |
| 101 | A project class replaces a method or constant that the security fix changed | `check-security-fixes.php --overrides` (a replaced member without a parent call, or a Twig file at a changed path) | `not fixed: project override <file>` with the recommended fix, or `reviewed: <why>` in `security-overrides.md` |

## Rows 102–111 — detectors, ports and runtime

| # | Use case | Detection | Resolution |
|---|----------|-----------|------------|
| 102 | Comments added to the Phase 0.5 tests | `check-added-comments.php` scans `tests/` | remove the comment; rename instead |
| 103 | A suppression or comment already in the base sits on a changed line | `check-added-comments.php` compares the comment text with the base version | none: it is not reported |
| 104 | Core adds a constant with the value the project already declares | `check-constant-overrides.php` `NEW_OVERLAP_SAME_VALUE` | none: the behaviour is the same |
| 105 | A new `check-plugin-usage.php` run makes the deprecation verify fail, or `table` drops the analysis | `deprecations.php verify` compares the usedIn content; `table` keeps decisions, hand-filled columns and decided items | run `table` again only when the usedIn files changed |
| 106 | A shadowed file that was ported keeps counting | `twig-shadow-map.php diff` `PORTED`, and `resolve` | record a port by hand with `resolve` |
| 107 | The project does not run Yves | deploy files without `yves` ([environment.md](environment.md)) | the developer confirms; `twig-shadow-map.php skip-app Yves`; skip `npm run yves` and the Yves renders ([lanes.md](lanes.md) § Lane 2) |
| 108 | A DI container or router no longer compiles (500 on one application, `api:generate` aborts) | console `list` per application and the install-recipe warm-ups before Phase 4.9 ([lanes.md](lanes.md) § Application containers and the install recipe) | Lane 1 — fix the wiring from the first exception line |
| 109 | The install recipe misses a command of the reference (a Glue cache clear or warm-up after `api:generate`) | diff `config/install/*.yml` against the reference ([lanes.md](lanes.md)) | add it at the same position; list it as a release step |
| 110 | A host `--compare` runs before the file sync copied the container snapshot | `storage-search-counts.php` missing-snapshot message | `mutagen sync flush --all`, or compare in the container |
| 111 | A new Back Office table endpoint is requested without its route parameter (404) | `backoffice-smoke.php` `newTableEndpointsNotFound` | check the page in the browser |

## Rows 112–115 — Phase 0.5 tests and test coverage

| # | Use case | Detection | Resolution |
|---|----------|-----------|------------|
| 112 | A test builds a facade with the real factory or uses a partial mock that keeps the real code | `coverage-gaps.php` | the real factory and the methods the mock does not replace count as reached; replaced methods and replaced kernel getters are blocked |
| 113 | A form type added as a field (`$builder->add('f', XForm::class)` or a class-name string) shows "no entry point" or "unused" | `coverage-gaps.php` | `add()` is followed into the form methods; a fully qualified class-name string counts as a reference |
| 114 | A data-import test leaves rows in the shared database, because the step broker commits the `TransactionHelper` transaction | none (rule) | [testing.md](testing.md) § Data-import tests |
| 115 | The Client or Glue "test via" needs a stubbed Zed client, which conflicts with "no mocked Zed request" | none (rule) | [testing.md](testing.md) § Zed requests and mocks |

## Rows 116–124 — tool runs, test signal and proof

| # | Use case | Detection | Resolution |
|---|----------|-----------|------------|
| 116 | A baseline suite has more than 10 % red tests, so it gives no signal for damage | `run-tools.php` `no signal` line; `check-baselines.php` NOTE; `check-upgrade-report.php` requires a `not-proven` line | tell the developer which suites give no signal; report them as not proven ([verification.md](verification.md)) |
| 117 | The final test run aborted at the memory limit and counts as proof | `run-tools.php` `aborted`; `check-upgrade-report.php unproven` lists final-tests | run again with `--memory-limit`; a change of `codeception.yml` needs the developer's yes |
| 118 | An incomplete PHPStan run ("Result is incomplete because of severe errors") is compared as ok | `tool-output.php` `incomplete`: compare gives NO RESULT, `check-baselines.php` NO RESULT | fix the severe error, run again |
| 119 | A PHPStan major leaves `phpDoc.parseError` errors that the post-tooling baseline hides | `check-upgrade-report.php` requires `open: phpstan` when the final count is above Phase 0 | fix the docblock syntax; never ignore (non-negotiable 5) |
| 120 | One cause is given for failing tests with different messages | `compare-tool-runs.php` groups new failures by message | classify each group on its own |
| 121 | A replaced or added plugin stack without data to exercise it is called verified | `deprecations.php verify` (an applied swap without a page or flow check, or a blocked one without the developer's accept, is exit 1); `check-upgrade-report.php developer` (requires `- not-proven: <short class name>` for each applied swap with a blocked check, and refuses a not-proven subject called verified) | `deprecations.php check <item> passed\|blocked`; on blocked: the developer accepts, the swap is reverted, or the data is given and the check runs again; a `not-proven` line ([lanes.md](lanes.md) § Lane 3, [verification.md](verification.md) § Phase 6.5) |
| 122 | The sniffer runs before `codecept build` and fails on missing generated actor traits | `run-tools.php` order and refusal (exit 2) | `codecept-build` first in the same call |
| 123 | A post-tooling re-take stops on a fatal of the upgraded code | `check-baselines.php` hint | fix the fatal (Lane 1), commit it, re-take |
| 124 | A release step the run cannot prove | `check-upgrade-report.php handover`: `to verify: <reason>` / `not proven: <reason>`, exit 3 | list it for the developer ([release-steps.md](release-steps.md)) |

## Rows 125–129 — applied fixes, API routes and release notes

| # | Use case | Detection | Resolution |
|---|----------|-----------|------------|
| 125 | A performance fix is recorded applied while the check of its page or flow was blocked (no data), and the change breaks the page | `check-performance.php` (`applied` needs `--checked`; a blocked check is `applied-unverified`; `--verify` exits 1 until the developer accepts it); `check-upgrade-report.php developer` (requires `- not-proven: <fix ID>` and refuses one called verified) | give the data and check, revert, or `--decide <ID> --decision accept`; the report lists the fix as not proven ([performance.md](performance.md)) |
| 126 | A Glue route answers 5xx after the upgrade (for example `GET /stores`) | `api-smoke.php`: Phase 0 `--baseline`, then the compare (`[5xx]`) | find the exception in the application log and fix the cause ([api-smoke.md](api-smoke.md)) |
| 127 | A Glue route changed its status code or its top-level response keys | `api-smoke.php` `[status]` / `[keys]` | read the migration guide or the tag diff of the owning module; an intended change is a behaviour change in the report, else fix it |
| 128 | A Glue route answers 200 without credentials | `api-smoke.php` NOTE | confirm with the developer that the route is meant to be public |
| 129 | The handover report names the features of some releases only, and misses releases between the installed one and the target | `check-upgrade-report.php handover`: the `Release notes <installed> -> <target>` line against composer.lock.before and composer.lock, and one entry per release of `feature-releases.txt` (`composer show --all`) | Phase 6: save the release list and read the notes of each release; Phase 7: the release-notes table in handover Part 6 ([handover-report.md](handover-report.md) § 6) |

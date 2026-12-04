---
name: cypress-migration
description: "Replaces Spryker's demo-shop Cypress and Robot suites with a project-owned Cypress baseline, CI wiring and a cypress-tests skill. Use once, to migrate off spryker/cypress-tests."
---

# Cypress Migration: Demo-Shop Suites → Project-Owned Baseline

Boundary: this is a one-time migration. For writing or running tests after the migration use `cypress-tests`.

Failure-signature triage for the E2E steps: `../project-starter-wizard/scripts/pitfalls.php` (from this skill's base directory), run with the error text from the project root, prints the matching Known-traps entries; `--section "E2E / Cypress"` prints the area.

**Locations.** `<MIGRATE>` is `<skill-dir>/scripts/migrate.php`, where `<skill-dir>` is the path reported as `Base directory for this skill:` when this skill loaded. Substitute it inline as a literal path; never set a shell variable and never `cd`. Run it from the project root. Its modes do the fixed discovery, edits and checks of Steps 1–3, 5–7 and 10 (`scope`, `composer`, `vendor`, `check`, `render-skill`); `php <MIGRATE> --help` gives the flags, output and exit codes (0 good, 1 findings or work left, 2 could not run). It writes only inside the project, each mode's detail to `.ai-dev/cypress-migration/<mode>.md`, and never runs Composer or npm: it prints those commands.

Every step below discovers facts about the **target project** before acting. Do not assume
file names, job names, hostnames, or conventions from any other project — grep and verify in
the repo you're actually working in. Several steps below exist specifically because assuming
instead of verifying caused real mistakes the first time this migration was done; don't skip
the verification sub-steps even though they look like extra work.

### What is proven vs. what is not

Be honest with yourself about this while working, because the two halves of this migration have
very different track records in the reference repo (`spryker-shop/b2b-demo-marketplace`):

- **Proven (Steps 6–11):** the vendored `tests/cypress-boilerplate/` suite, its CI jobs, and the
  companion skill were built and debugged against a live Spryker B2B Marketplace instance.
- **NOT yet executed anywhere (the removal half — Step 2 here, plus the CI/config removal now owned
  by `project-ci-generator`):** the reference repo is Spryker's own *product* repo — it still needs
  its demo-shop suites, so it never deleted them. Its cypress-boilerplate work was purely
  **additive**: `spryker/cypress-tests` and `spryker/robotframework-suite-tests` are still in its
  `composer.json`/`composer.lock`, and the old Robot/Cypress CI jobs are still live there. So the
  removal instructions have never been run end-to-end — treat them as a careful plan, not a proven
  script; verify each deletion with the greps given rather than trusting the step.

Instead of deleting its own suites, the reference repo **labels everything an adopting project
should delete** — that inventory is the authoritative removal list. Under the wizard,
`project-ci-generator` consumes it (it owns the CI + deploy/install-pipeline/fixture removal, per
its `keep_suites` decision); this skill's own removal is limited to the Composer packages (Step 2).

## Step 1 — Confirm scope

```bash
php <MIGRATE> scope
```

It reads the facts of Steps 1, 2, 3, 5 and 6 in one call: the two packages in `composer.json`, the install state (`vendor/`, `composer.lock`), each installer path and its git state, the old-suite residue, the `.gitignore` candidates and the locator attributes in use.

If neither package is present, this project doesn't need the Composer removal (Step 2) — skip
ahead to Step 6 (detect the locator convention) and Step 7 (vendoring) if the goal is just
adding a Cypress baseline to a project that never had these suites.

If the project uses a different combination (only one of the two packages, or additional
similar internal test packages), adapt the steps below accordingly rather than assuming both
are always present together.

## Step 2 — Remove Composer entries

```bash
php <MIGRATE> composer            # the plan
php <MIGRATE> composer --write    # apply it
```

It removes from `composer.json` the `require`/`require-dev` entries of the packages found in Step 1,
the `repositories` entries whose `url` names them, their `extra.installer-paths` entries (a path that
maps other packages too keeps those), and an `extra.installer-types` value that no other package in
`composer.lock` uses. It refuses to rewrite a `composer.json` that is not in Composer's own format and
lists the changes to make by hand.

> **Under the project-starter wizard this is pre-boot, where there is no `vendor/` yet.** So Step 2 there **edits `composer.json` only**; the lock-file + `vendor/` sync happens at the first boot's in-container `composer install`. On a **standalone, already-installed** project the script prints the sync: `composer update --lock` rewrites only `composer.lock`, and `composer install` removes the packages from `vendor/`. (`composer remove --dev spryker/cypress-tests spryker/robotframework-suite-tests` does the edit, the lock and `vendor/` in one step instead.) Don't run them pre-boot when `composer`/`vendor/` isn't there. If `composer`/PHP isn't available in your environment, tell the user this step still needs to be run and why (the lock file must reflect the require-dev removal).

A leftover install directory from a custom installer path (e.g. `tests/cypress-tests/`, checked out
by Composer via `installer-paths`) is on the `installer dir:` line of `scope`: **untracked** (also when
ignored) is a stale local build artifact — safe to delete. **Tracked** — investigate before touching
it; it may be legitimate project content.

## Step 3 — CI + deploy/install-pipeline removal is owned by `project-ci-generator`

The old suites' CI jobs and the deploy/install-pipeline/fixture configs those jobs referenced are
removed by **`project-ci-generator`**, not here. It is the CI skill, it decides the
robot/acceptance-fixture lane from the interview `keep_suites`, and it already rebuilds the
pipeline — so keeping this removal here too would re-edit the same files (`.github/workflows`,
`config/install/*.yml`, `.github/deploy/*.yml`) at a second point in the run.

- **Under the wizard:** ci-generator (step 1) has already done it. Verify rather than redo — the
  `old-suite residue:` line of `scope` must say `none` (it lists `robot`/`cypress` config files other
  than `…cypress-boilerplate…` under `config/install/` and `.github/deploy/`, and workflow lines that
  name `cypress-tests`, `robotframework`, `robot` or the `REMOVE FOR PROJECT` banner); an old-suite job
  or config that survives is a ci-generator gap to report, not something to fix here.
- **Standalone (no ci-generator run):** do the removal per ci-generator's "a dropped suite's job
  pulls support files out with it" guidance — remove the old suites' CI jobs and the
  `.github/deploy/*.yml` / `config/install/*.yml` configs (and fixture dirs) they alone reference,
  honouring its two traps: near-identical kept-vs-dropped filenames (`…cypress-boilerplate.yml` kept
  vs `…cypress.yml` dropped — delete by which surviving job references it), and a `*_ROBOT.yml`
  fixture config that may be shared with the regular demodata import (grep the literal filename
  repo-wide and read the actual `source:`/`command:` lines before deleting).

## Step 4 — (folded into Step 3)

Deploy and install-pipeline config removal is part of Step 3's `project-ci-generator` ownership
above — nothing separate here. (Step number kept so later step references don't shift.)

## Step 5 — Clean up `.gitignore`

Remove now-dead ignore entries tied to the removed suites (old install path, old result-output
directories). The `.gitignore:` line of `scope` lists the candidate lines (the installer paths,
`cypress-tests`, `robot`). Don't remove ignore entries you're not sure are dead.

## Step 6 — Detect the project's existing locator convention

**Do not assume any locator attribute convention.** The `locators:` line of `scope` counts the
`src/**/*.twig` files that use `data-qa`, `data-testid` and `data-cy`. (For templating other than Twig —
JSX, Blade, etc. — count that template type the same way.)

- If one convention already has real usage in the project's templates, use that one — adding
  a second, competing convention creates long-term maintenance drift.
- If none exist yet, `data-qa` is a reasonable default — it's what the b2b-demo-marketplace
  reference implementation (Step 7) already uses throughout — but **confirm this choice with
  the user explicitly** before proceeding — it's a project-wide convention that's expensive to
  reverse once tests and templates are built on it.

## Step 7 — Vendor the `tests/cypress-boilerplate/` implementation from b2b-demo-marketplace

The source of truth is the **already-adapted, already-battle-tested** copy committed at
`tests/cypress-boilerplate/` in `spryker-shop/b2b-demo-marketplace`. That copy has had real
bugs found and fixed against a live Spryker B2B Marketplace instance (locator fixes, OMS
transition timing/race fixes, search-index sync timing, DataTables-based list filtering, etc.).
Vendoring from it means the target project starts from a working baseline instead of
rediscovering the same bugs from scratch.

```bash
php <MIGRATE> vendor --clone                  # git clone --depth 1 into .ai-dev/cypress-migration/ (network)
php <MIGRATE> vendor --from <clone-dir>       # or copy from a clone you already have
```

It copies `<clone>/tests/cypress-boilerplate/` without `.git` and `node_modules`. When the clone has no
`tests/cypress-boilerplate/package.json`, the folder is not on that branch yet (it was developed on
`add-cypress-boilerplate`): the script prints the `git ls-remote` command to find the branch and the
`--clone --branch <branch>` call. Delete the clone folder after the copy.

The destination (`--dest`, default `tests/cypress-boilerplate/`, the established convention; only
deviate from it with an explicit reason) must be **absent or empty**, **not** the old installer-path
directory, and **not** covered by a stale `.gitignore` rule from Step 5 — the script refuses each case.

Then adapt, discovering each value rather than assuming a default is correct. `php <MIGRATE> check`
verifies the adapted copy (the package name, the `.envs` keys and hosts, no store facts in `.envs`,
`cy.formatDisplayPrice`, the `CurrencyDataHelper` pair, not git-ignored) and never prints a value:
- `package.json`: set `name`/`description` to the project's own.
- **Store facts are resolved from the running shop, not configured — this is what makes the suite
  portable with no per-helper edits.** `cypress.config.ts`'s `resolveStoreContext()` POSTs
  `getAllowedStore` to glue-backend `/dynamic-fixtures` once per run and writes
  `STORE_NAME`/`LOCALE_NAME`/`LOCALE_PREFIX`/`CURRENCY_CODE`/`COUNTRY_ISO2` into `config.env`; specs
  read them via `Cypress.env()`, fixtures via `{{PLACEHOLDER}}`. So do **not** put
  store/locale/currency/country in `.envs` — a hand-set value reintroduces a second source of truth.
- `.envs/.env.local` / `.envs/.env.ci` / etc.: set the endpoint URLs — `BACK_OFFICE_URL`/
  `STOREFRONT_URL`/`GLUE_URL`/`MP_URL` and **`GLUE_BACKEND_URL`** (mandatory — the store-context
  resolution above dies without it) — to the project's actual local/CI hostnames (`check` flags a host
  that is in no `deploy*.yml` of the project) rather than trusting the reference project's hostnames. Plus the values that are genuinely not store
  properties, each with a one-line reason it can't be resolved:
  - `PROJECT_LOCATION` — relative path from the vendored Cypress dir back to the repo root (e.g.
    `../..` when Cypress runs with `tests/cypress-boilerplate` as its cwd, two dirs deep). Set it in
    **every** `.envs/.env.<environment>`, including local — a value only set for CI silently no-ops
    any CLI-exec step (OMS transitions, etc.) when run locally instead of failing loudly.
  - `DEFAULT_PASSWORD` — the password every fixture-created customer/admin/merchant user is given.
  - `PRODUCT_PRICE_ABOVE_THRESHOLD` — a fixture price above the store's hard-minimum and below its
    soft-minimum `spy_sales_order_threshold`; no API exposes those thresholds, so it lives here.
- **Verify `cy.formatDisplayPrice` exists and is store-derived** — post-vendor, before any spec
  asserts a price. A naive implementation gets this wrong in ways that only surface on non-EUR
  stores: hardcoding `€` with `toLocaleString('en-US')` breaks on any non-EUR store, and calling
  `Intl.NumberFormat` with no `currencyDisplay` misses the narrow-symbol requirement below. `check`
  requires all three: it exists; it takes currency and locale from the resolved
  `CURRENCY_CODE`/`LOCALE_NAME` rather than literals; it passes `currencyDisplay: 'narrowSymbol'`.
  Without that last option ICU's default
  differs per runtime — UAH renders `грн` under Electron's bundled ICU and `₴` under
  Chrome (what CI uses) and the app's own PHP formatter. Signature of skipping this: a price
  assertion failing on a string that differs only in symbol form, read as an app bug; it cost a
  full false-failure investigation.
- **One fact the shop can't expose — ship a helper in the project test namespace.** Fixtures need the
  currency's DB id (`fkCurrency`), which no API returns. Add a ~10-line `CurrencyDataHelper` extending
  `SprykerTest\Shared\Currency\Helper\CurrencyDataHelper` that overrides `getCurrencyByIsoCode()` →
  `$this->getCurrencyFacade()->fromIsoCode($isoCode)`, in the **project** test namespace
  (`tests/<Ns>Test/Shared/Currency/_support/Helper/`, or `tests/PyzTest/Shared/Currency/_support/Helper/`
  for keep-Pyz), and enable it in `tests/PyzTest/Zed/TestifyBackendApi/codeception.dynamic.fixtures.yml`.
  The helper file and that enable line are a pair — one without the other is a dangling reference. (No
  `codecept build` needed — the fixtures endpoint runs helpers directly, not via the generated actor.)
- **BO/MP specs depend on the `getBackofficeUILocales()` override** on any project whose store locales
  exclude `en_US`/`de_DE` — without it a BO admin on the project locale sees empty product lists. It's a
  general Back Office requirement owned by `define-stores` (see its Back Office interface-language rule),
  not a cypress one; if BO/MP specs are kept it's a prerequisite for them to pass.
- If Step 6 determined the project's convention differs from `data-qa` (what this reference
  copy already uses throughout), update the vendored page-object selectors accordingly.
- **Fixture data:** the converted specs provision their own data per run via `POST /dynamic-fixtures`
  (merchant/warehouse/product/price/customer created with the resolved store facts), so they do **not**
  assert on the project's demodata — nothing to match against `data/import`. The demodata check below
  applies **only** to any spec still on the legacy static path (reading `cypress/fixtures/*-data.json`):
  ```bash
  grep -rl "<fixture-customer-email>" data/import/common/ 2>/dev/null
  grep -rl "<fixture-product-sku>" data/import/common/ 2>/dev/null
  ```
  If a static spec's values aren't in the project's demodata, replace them with values that are — or
  convert the spec to a dynamic fixture. (B2B Purchasing Control has no Glue REST support — a customer
  whose business unit requires cost-center/budget selection makes Glue-API setup 422 regardless of the
  code under test; avoid such customers in fixtures.)

## Step 8 — Add representative smoke tests

At minimum, prove the baseline works end-to-end with:
1. A storefront homepage → search/PDP → add-to-cart flow.
2. A full checkout flow.

Reuse whatever page objects/scenarios the vendored `tests/cypress-boilerplate/` copy already
ships (it already includes working examples for common Spryker flows — check
`cypress/support/page-objects/` and `cypress/e2e/` before writing new ones). Every test must
reset any state it mutates in a `before`/`beforeEach` hook (deterministic setup/cleanup) and
assert on specific, meaningful content rather than mere presence/visibility.

**When authoring or porting a dynamic fixture, three non-obvious constraints of the `/dynamic-fixtures` DSL** (`testify-backend-api`) — invisible until a `#key` reference explodes at runtime:
- **A `#key` reference can only point at a helper that returns an `AbstractTransfer`/`ArrayObject`.** A scalar-returning helper is silently discarded and a later `#key` dies with `Undefined array key`. This rules out chaining on `haveCurrency`/`haveLocaleStore`/… (they return `int`) — resolve the store via `getAllowedStore` (returns a `StoreTransfer`) instead.
- **References are one level deep and can't index arrays** — `#store.countries.0` yields the whole array, not element 0.
- **Resolve shop facts through glue-backend `/dynamic-fixtures`, never storefront Glue `/stores`** — `glue` is an optional app (`configure-services` can disable it), so a suite that reads storefront Glue becomes unrunnable on a headless project; glue-backend is the one backend the suite can't run without. (Required header `Content-Type: application/vnd.api+json`; `application/json` returns a bare 404 that looks like a missing route.)

**Storefront checkout specs must use a NON-marketplace payment method** (e.g. `dummyPaymentInvoice`) as long as their fixtures put a plain product in the cart — marketplace payment (`dummyMarketplacePaymentInvoice`) is filtered out of the form until a merchant **offer** is in the cart, so a spec selecting it hangs waiting for a radio that never renders. State this next to the `paymentMethodKey` fixture, or the next person "corrects" it back to the marketplace method. A spec that wants to exercise marketplace payment must add an offer to the cart first.

Run locally before moving on:
```bash
cd <project>/tests/cypress-boilerplate && npm ci
npm run lint:check && npm run prettier:check   # NOT `code:check` — see below
npm run cy:run
```

Do **not** use `npm run code:check` as a pass/fail gate. The boilerplate defines it as
`eslint . ; prettier . --check` — the `;` means the script exits with *prettier's* status, so a
real ESLint failure is silently reported as success. Always run `lint:check` and
`prettier:check` as separate commands (this is why the CI job in Step 9 runs them as two
separate steps). `code:check` is fine for eyeballing all issues at once, just not for gating.
(`cy:run` requires a locally booted instance of the target project — if one isn't available
in your environment, say so explicitly rather than claiming this step passed.)

## Step 9 — Wire CI, reusing the project's existing acceptance stack

Find the project's existing CI job that boots a full Docker/SDK stack for its other UI/API
tests (Codeception acceptance/functional, etc.) — reuse its `docker/sdk boot <deploy>.yml` /
`docker/sdk up` pattern rather than inventing a new deploy config:
```bash
grep -rn "docker/sdk boot" .github/workflows/*.yml
```

Add two jobs:
1. A fast, Docker-independent lint/format job (`npm ci && npm run lint:check && npm run
   prettier:check` in the Cypress directory) that runs on every push/PR.
2. A Docker-dependent E2E job that `needs:` the lint job (fail fast, avoid booting the full
   stack on a trivial style violation), boots the reused acceptance stack, sets up Node,
   installs the Cypress project's dependencies, and runs `npx cypress run --env
   environment=ci ...`, uploading screenshots/reports as artifacts on failure.

Those two jobs are **not on the default branch** — they ship in the boilerplate's own workflow
(`…cypress-boilerplate.yml`) on the `add-cypress-boilerplate` branch, the same branch Step 7 names
as the boilerplate's source (`git ls-remote` to confirm it still exists). If you can reach that
branch, copy the two jobs from there; if not, the inline shape above is authoritative — author the
two jobs to it. Place them **above** the `REMOVE FOR PROJECT` banner deliberately, so the old-suite
CI removal (owned by `project-ci-generator`) doesn't take them with it. The `cypress-e2e`
step order is worth reproducing,
because two of the steps exist to fix real flakiness rather than as boilerplate:

1. `actions/checkout` → `ramsey/composer-install` → `actions/setup-node` (Node 24, npm cache
   keyed on `tests/cypress-boilerplate/package-lock.json`) → `npm ci`
2. `docker/sdk boot <deploy>.yml`, add the stack's hostnames to `/etc/hosts`, `docker/sdk up -t`
3. **`docker/sdk console queue:worker:start --stop-when-empty`** — drain the queue, otherwise
   asynchronously-published data isn't visible to the UI yet. This drains what was published
   **before** the run; fixtures the specs create mid-run publish *during* it, and `synchronize: true`
   does not make search indexing synchronous — if a spec searches for its just-created SKU and gets 0
   results, run a **continuous** `queue:worker:start` (no `--stop-when-empty`) alongside the Cypress run.
4. **`docker/sdk console sync:data merchant` + drain the queue again** — warm the search index,
   otherwise merchant/product listings are empty on the first assertions
5. `npx cypress run --env environment=ci --headless --browser chrome` (`--browser chrome` relies
   on Chrome being preinstalled on the GitHub-hosted runner image; nothing in the repo installs
   or version-pins it, and the Cypress binary itself is downloaded on first use because only the
   npm cache is cached, not `~/.cache/Cypress`)
6. Upload `cypress/data/screenshots/**` and `cypress/data/reports/**` as artifacts, `if:
   always() && steps.<id>.outcome == 'failure'`

If you removed `spryker/cypress-tests` in Step 2, make sure you do **not** carry over any
workaround step that deletes its installer path (e.g. `rm -rf tests/cypress-tests`) — such a
step only exists while that package is still installed, and is dead weight afterwards.

Match the existing workflow file's formatting/indentation style exactly, then validate:
```bash
python3 -c "import yaml; yaml.safe_load(open('<workflow-file>')); print('OK')"
```

## Step 10 — Generate the companion day-to-day skill

```bash
php <MIGRATE> render-skill --harness <claude|copilot> --locator <the attribute of Step 6> --ci-jobs <the job ids of Step 9>
```

It writes `cypress-tests/SKILL.md` into the target project's skills folder for the harness in use
(`.claude/skills/` under Claude Code, `.github/skills/` under GitHub Copilot; an existing one of those
folders wins) from the skill's `templates/cypress-tests-skill.md.tpl`, with the values actually
discovered/decided in this migration: the vendored folder, its e2e areas and spec suffix, the
**actual** locator convention, the npm scripts of the vendored `package.json`, the `.envs` files and
key names, the CI jobs (each must exist in `.github/workflows`), and the quality gate CI enforces
(tests pass; `lint:check` and `prettier:check` as two commands; no raw `cy.get()` outside page objects,
no positional/XPath selectors; deterministic setup/cleanup; clear/specific assertions). An existing
file with other content is kept and the rendered one goes to `.ai-dev/cypress-migration/` for a
comparison. If the other skills of the folder use another frontmatter or structure convention, align
the file to them.

## Step 11 — Update project documentation

If the project's README (or equivalent) documents the old demo-shop suites, update it to
describe the new project-owned setup, its location, and a pointer to the new
`cypress-tests` skill.

## Final checklist (acceptance criteria)

- [ ] 1. `composer.json` and `composer.lock` no longer contain `spryker/cypress-tests` or
      `spryker/robotframework-suite-tests`.
      ```bash
      grep -n "spryker/cypress-tests\|spryker/robotframework-suite-tests" composer.json composer.lock
      ```
      must return nothing.
- [ ] 2. No active project command, configuration, or CI job depends on the removed demo-shop
      Cypress or Robot Framework suites. Repo-wide grep for the removed packages' names and
      deleted file names (deploy configs, docker-compose files, install pipelines) returns
      nothing outside historical git log; no remaining CI job's `needs:` references a job you
      deleted; data-import fixture configs still used by *other* pipelines were verified as
      still referenced (by `project-ci-generator`'s removal, which owns deploy/install-config
      pruning), not deleted by mistake. Every test-suite block the reference workflow marked for
      removal is gone, and the installer path is gone:
      ```bash
      grep -rn "REMOVE FOR PROJECT" .github/workflows/*.yml   # banner + its jobs should be gone
      ls -d tests/cypress-tests 2>/dev/null                   # must not exist
      ls .github/deploy/ config/install/ | grep -i "robot\|cypress"   # only cypress-boilerplate may remain
      ```
- [ ] 3. The target project's repository contains its own Cypress boilerplate — vendored
      under `tests/cypress-boilerplate/` (per Step 7), committed to the repo, not a Composer
      dependency and not re-fetched at CI/runtime.
- [ ] 4. Cypress can be installed and executed using documented project commands (`npm ci`,
      `npm run cy:run`, `npx cypress open`, etc.) without any Composer-based Cypress
      dependency. `npm run lint:check` **and** `npm run prettier:check` each pass in the
      vendored Cypress directory (run separately — `code:check` masks ESLint failures, Step 8).
- [ ] 5. At least one project-specific Cypress smoke test runs successfully against a
      configured target environment (or the limitation is stated explicitly if no environment
      was available to test against).
- [ ] 6. Test selectors, fixtures, test users, and assertions used by the initial tests are
      project-owned — verified against the target project's own demodata/templates (Step 6/7),
      not copied from the reference project's fixtures unexamined; no demo-shop-specific
      dependencies or locators remain.
- [ ] 7. An agent skill for Cypress (`cypress-tests`, generated in Step 10) is available in
      the project repository and contains clear, actionable instructions for the assistant to create,
      run, review, and validate Cypress tests.
- [ ] 8. That agent skill defines the project's actual conventions for test structure,
      naming, locators, fixtures/test data, environment variables, and supported test
      commands — the real, discovered values, not generic placeholders.
- [ ] 9. That agent skill applies an executable quality gate that, at minimum, verifies tests
      pass, lint/format is clean, no brittle selectors are used (no raw `cy.get()` outside
      page objects, no positional/XPath selectors), setup/cleanup is deterministic, and
      assertions are clear and specific.
- [ ] 10. Cypress setup, initial tests, the agent skill, and quality-gate automation are all
      committed to the main repository — including the new/edited CI workflow YAML, verified
      to parse and to follow the existing file's formatting.

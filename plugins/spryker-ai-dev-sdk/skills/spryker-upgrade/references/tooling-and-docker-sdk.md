# Tooling, Docker SDK and deploy files — the Phase 1.2 procedure

Read this when you enter Phase 1.2, and again if the tooling step has to be deferred until after
Phase 2.

The target release is more than a set of Spryker module versions. It is also the Docker SDK and the
image the release runs on, and the dev tooling its code is checked with. A composer update of
`spryker*/*` touches none of those, so they are aligned here, as their own step and commit, against the
reference demo shop of the target release.

## Phase 1.2 — the steps in order

1. Clone the reference demo shop at the release tag into `.spryker-upgrade/state/reference/` (`git
   clone --depth 1 --branch <tag> …`), then run `php $UP/check-tooling-alignment.php --reference
   .spryker-upgrade/state/reference` (`project-only`, `missing-in-project` and `not-compared` rows are
   informational).
2. **Docker SDK together with the deploy files.** First check that the current lock installs on the
   new image: `php $UP/check-platform-alignment.php --target=<new PHP minor>` (§ 2 step 1). Then take
   the Docker SDK version from the reference, update `.git.docker` and the `docker/` checkout, read the
   Docker SDK release notes between the two versions, and update every `deploy.*.yml` (image tag, Node
   version, service versions, new and renamed keys), keeping the project's own topology. Validate with
   `docker/sdk boot`; show the developer the deploy diff. Then rebuild with `script -q /dev/null
   docker/sdk up -t --build`: steps 3–4 run in the container, which runs the old image until that
   rebuild. Composer always runs in the container, never with `--ignore-platform-req` (matrix #57).
3. **Tooling set** — `phpstan/phpstan` and the PHPStan extensions the project has,
   `spryker-sdk/evaluator`, `spryker/code-sniffer`, `codeception/*`, `phpunit/phpunit`, and the
   test-tool pins `behat/gherkin` and `spryker/testify` — to the reference's constraints, updated in
   the container. `check-tooling-alignment.php --moved-since` must exit 0 (§ 3).
4. **Re-take the PHPStan, sniffer, evaluator and test baselines** with `php $UP/run-tools.php
   post-tooling phpstan sniffer evaluator codecept-build tests --tests-args=--no-exit`, then
   `check-baselines.php` must exit 0. Only then commit the step. From here on a tool's baseline is its
   `*-post-tooling.txt` file, so new tool rules are not upgrade damage.

## 1. Fetch the reference demo shop at the target release

Use the demo shop the project was created from (B2B, B2C, marketplace B2B, marketplace B2C — read it
from the project's README, its `composer.json` name, or ask the developer). Clone it at the release
tag into the state directory, which is gitignored:

```bash
git clone --depth 1 --branch <release-tag> https://github.com/spryker-shop/<demo-shop>.git .spryker-upgrade/state/reference
# or: gh repo clone spryker-shop/<demo-shop> .spryker-upgrade/state/reference -- --depth 1 --branch <release-tag>
```

List the tags first if you are unsure of the exact name (`git ls-remote --tags <repo-url>`). Then see
what differs:

```bash
php $UP/check-tooling-alignment.php --reference .spryker-upgrade/state/reference
```

It compares the tooling set, `.git.docker`, the Node and npm versions (deploy files and
`package.json` engines) and the deploy files' image and service versions with the reference, checks
that the `docker/` checkout matches `.git.docker`, and writes `tooling-alignment-report.json`. Exit 0
means aligned, 1 a difference or an `unknown` pin, 2 a reference directory it cannot read.

- Packages only the project has show as `project-only`, and packages or deploy keys only the
  reference has show as `missing-in-project`; both are informational, never a failure (a package the
  project lacks is not added). A `.git.docker` the project lacks is the one `missing-in-project` row
  that fails.
- Every deploy file of the project is compared, except the ones git ignores (a developer's local
  file). A deploy file the reference does not have is compared with the value all reference deploy
  files share (row marked `*`). Where the reference deploy files disagree, the row is `not-compared`:
  take the value of the reference file for the same environment (local, CI or production).
- A commit hash in `.git.docker` and the reference's tag are the same pin when the tag resolves to
  that commit. `unknown` means the tag could not be resolved: write the reference's pin into
  `.git.docker` in step 2.

## 2. Docker SDK and deploy files — one step

The Docker SDK version and the deploy files depend on each other: a newer image tag or a renamed key
needs the Docker SDK that understands it, and a newer Docker SDK may drop keys the old deploy files
use. Move them together.

1. **Check the old lock against the new image first.** Read the PHP minor of the reference's image
   tag, and run `php $UP/check-platform-alignment.php --target=<that minor>`. Each `INCOMPATIBLE`
   line is a locked package that cannot install on the new image. When a tooling-set package (§ 3) or
   one of its dependencies blocks, the tooling step moves it. Otherwise keep the old image tag for now
   and move it together with the Phase 2 update. The Docker SDK and the other deploy keys still move
   here, and the rebuild of step 8 still runs. Record in the report which image the re-taken baselines
   ran on.
2. **Pick the version.** The reference's `.git.docker` names it.
3. **Update the file and the checkout.** Write the reference's value into the project's
   `.git.docker`, then `git -C docker fetch --tags origin && git -C docker checkout <version>`. With a
   `docker` submodule, check out the version in the submodule and commit the new pointer.
   `php $UP/check-tooling-alignment.php --docker-checkout` must exit 0.
4. **Read the Docker SDK release notes between the two versions**
   (`gh release list -R spryker/docker-sdk`, then `gh release view <tag> -R spryker/docker-sdk` for each
   one in the range). Note every change to `deploy.*.yml`: image tag, Node version, service versions
   (database, search, key-value store, broker), new required keys, renamed or removed keys.
5. **Update every `deploy.*.yml`** accordingly, and compare with the reference's deploy files. Take the
   image tag, `image.node`, the service versions and the key names the release needs. Keep the
   project's own topology — its regions, stores, domains, applications and extra services are project
   decisions, not upgrade material (see SKILL.md § Scope).
6. **Validate.** `script -q /dev/null docker/sdk boot deploy.dev.yml` must pass for each deploy file
   the project uses.
7. Show the developer the deploy diff and the Docker SDK version change, and name any service version
   the project deliberately keeps (a production database engine, for example) — `check-tooling-alignment.php`
   will keep reporting it, and the report lists it as a recorded project choice.
8. **Rebuild.** `script -q /dev/null docker/sdk up -t --build`. The container keeps running the old
   image and Docker SDK until this rebuild, and § 3 below — the tooling update and the baseline
   re-takes — runs in the container.

## 3. The tooling set

The tooling set is `phpstan/phpstan`, `spryker-sdk/evaluator`, `spryker/code-sniffer`, `codeception/*`,
`phpunit/phpunit`, the PHPStan extensions the project already uses (`phpstan/*`,
`spryker-sdk/phpstan-*`), and the test-tool pins that move with Codeception: `behat/gherkin` (often
pinned exactly in the root `composer.json`) and `spryker/testify`. `check-tooling-alignment.php`
compares exactly these packages.

1. Copy the reference's `require-dev` constraints for those packages into the project's
   `composer.json`. Do not add packages the project does not have.
2. Keep the lock before the step: `cp composer.lock .spryker-upgrade/state/composer.lock.before-tooling`.
3. Update only those packages, in the container:

   ```bash
   script -q /dev/null docker/sdk cli composer update phpstan/phpstan spryker-sdk/evaluator spryker/code-sniffer "codeception/*" phpunit/phpunit behat/gherkin spryker/testify --with-dependencies
   ```

   Add the PHPStan extensions whose constraints moved to that package list, and leave out the
   packages the project does not have. A filtered update is right here and only here: it removes no
   root pin, so matrix #35 does not apply. The release-group update in Phase 2 is always a full one.
4. **Check what else moved.** The update also moves shared dependencies (`symfony/*`, `nikic/php-parser`),
   so the step is not tooling alone:

   ```bash
   php $UP/check-tooling-alignment.php --moved-since .spryker-upgrade/state/composer.lock.before-tooling
   ```

   Exit 1 lists runtime packages (packages the project's code depends on) that crossed a major.
   Before Phase 2, revert the step and run it right after Phase 2 (§ When the new tools cannot resolve
   against the old code). After Phase 2, name them in the report. Exit 0 with `MOVED` lines: name
   those packages in the commit message and the report; the post-tooling baselines include their
   change.
5. **Re-take the baselines** — the new tools bring new rules, and a finding from a new rule is not
   upgrade damage. The re-takes go to `*-post-tooling.txt`; the Phase 0 files stay as they are. Re-take
   the tests too, with the invocation Phase 0 pinned: a new Codeception or PHPUnit can stop the old
   test helpers at runtime.

   ```bash
   php $UP/run-tools.php post-tooling phpstan sniffer evaluator codecept-build tests --tests-args=--no-exit
   ```

   The runner uses the sniffer entry point and the environment variables Phase 0 pinned. Then
   `php $UP/check-baselines.php` must exit 0: it checks each `*-post-tooling.txt` that exists for a
   real result. From here on a tool's baseline is its `*-post-tooling.txt` file (after a deferred
   tooling step: see the next section).
6. Commit this step on its own (`composer.json`, `composer.lock`, and the tool configuration files the
   new versions require — a renamed PHPStan parameter, a new sniffer ruleset reference).

## When the new tools cannot resolve against the old code

Three cases defer the tooling step:

- **The tools do not resolve.** New tooling can require versions of shared dependencies
  (`symfony/*`, `nikic/php-parser`, `phpunit`'s own dependencies) that the pre-upgrade Spryker modules
  exclude.
- **The tools resolve but do not run.** A re-take stops with an error from the tool or test-helper
  code (a fatal on a changed method signature, an uncaught exception before the first result), so
  `check-baselines.php` names its `*-post-tooling.txt` as having no result. A test that fails with an
  assertion is a result, not this case.
- **The step moves a runtime package across a major** (`--moved-since` exit 1 before Phase 2).

Then:

1. Record the composer output or the tool error that shows the cause, and revert the tooling edit to
   `composer.json` and the lock (and `vendor/`: `script -q /dev/null docker/sdk cli composer install`).
   Delete the `*-post-tooling.txt` files of the attempt.
2. Run the Phase 2 update without it.
3. Directly after Phase 2 — before Phase 3 and before any lane edits a file — do the tooling step
   above as its own commit, with the re-takes into the `*-post-tooling.txt` files. The Phase 0 files
   stay unchanged.
4. Those re-takes run on upgraded code, so they mix two causes. Compare each with its Phase 0 file
   (`php $UP/compare-tool-runs.php post-tooling` lists what is new against it): a finding whose
   rule or error identifier is new in the tool version is a tool finding; every other new finding
   is Phase 3 upgrade damage. The baseline for the rest of the upgrade is the Phase 0 findings plus
   only the tool findings; list those tool findings in the report.
5. Say in the report that the tooling moved after Phase 2 and why, and which image the re-takes ran
   on when the image tag was deferred too.

Baseline here always means the run recorded under `.spryker-upgrade/state/`. It never means
`phpstan-baseline.neon`, an ignore rule or a narrowed path (non-negotiable 5).

## 4. The frontend toolchain

The Node and npm versions move in § 2 with the deploy files (`image.node`), and the `package.json`
`engines` with them; `check-tooling-alignment.php` compares both. No detector compares the rest:
Angular and the builders of the Merchant Portal and the Back Office, and the other `package.json`
entries. They follow the Spryker modules, so they move in Phase 2:

1. After the Phase 2 update, diff the project's root `package.json` against the reference's
   (`scripts`, `workspaces`, `devDependencies`). Take the changes the new module versions need, and
   keep the project's own entries.
2. A module whose major bump moves Angular or a builder (`spryker/zed-ui`, `spryker/gui` and the
   Merchant Portal modules) is Lane 0 work: its migration guide names the configuration files to
   change.
3. Regenerate `package-lock.json` in the container (`script -q /dev/null docker/sdk cli npm install`).
4. Run each frontend build of an application the deploy files run (`npm run yves`, `npm run zed`,
   `npm run mp:build`, as the project's `package.json` names them). Each must exit 0 before Phase 4.9.
   A build error that names a vendor source is upgrade damage of that module (Lane 0), not a project
   change to make.

## 5. Finish

`php $UP/check-tooling-alignment.php --reference .spryker-upgrade/state/reference` is clean, or every
remaining difference is a recorded project choice from § 2 step 7.

# Environment — docker, boot and host fallbacks

Read this in Phase 0 before the first boot, again in Phase 4.9, and whenever a command behaves
differently in the container than on the host.

## The `docker/` directory: a pinned clone or a submodule

Never conclude the environment is unavailable from a missing or empty `docker/` directory. A Spryker
project pins the Docker SDK in one of two ways:

- **`.git.docker`** (the demo shops): the file names a tag or a commit, and `docker/` is a
  gitignored clone of `https://github.com/spryker/docker-sdk.git` checked out at it. A missing
  `docker/` is a clone not made yet.
- **A git submodule**: `git submodule status` lists `docker`. A leading `-` means present but not
  initialised, an empty directory.

Establish it before making any claim, and again before writing "not verifiable" in a report:

```bash
php $UP/check-tooling-alignment.php --docker-checkout   # prints the clone, checkout or submodule command
docker info --format '{{.ServerVersion}} CPUs={{.NCPU}} Mem={{.MemTotal}}'
```

A missing `docker/` next to a running Docker daemon means everything downstream — migration diff,
index map, the asset build, the Back Office crawl, every browser check — is reachable. Record work as
unverifiable only after these commands show that the environment cannot run it.

Phase 1.2 moves the pin to the Docker SDK version of the target release. Until then the checkout stays
on the version the project already pins.

## Before the Phase 0 boot

1. **The Docker SDK checkout is at the pin.** `php $UP/check-tooling-alignment.php
   --docker-checkout` exits 0. On exit 1, run the command it prints. A checkout on another Docker SDK
   version boots a different environment, and every baseline taken in it is wrong.
2. **No stale generated state and no leftovers.** List them with `git status --short --ignored`:
   generated state (`data/cache/`, `src/Generated/`, the Propel `Base` and `Map` classes under
   `src/Orm/`) and untracked files the project does not create (for example a frontend build
   configuration left by an earlier run). Generated state of another code version breaks the boot (a
   compiled Symfony container that names classes `vendor/` does not have). Show the list to the
   developer. Delete the generated state, and delete or move aside each leftover, only with the
   developer's yes. The boot creates the generated state again. On a mutagen project delete in the
   container too (§ Running commands).
3. **Ask before `--data`.** `--data` drops every table and imports the demo data again. Run
   `docker volume ls` and look for volumes of the deploy `namespace:`. When they exist, the database
   can hold data the developer needs (local test data, a copy of a shared database). Ask the developer
   before the boot: boot with `--data`, or boot without `--data` and keep the data. Use the same
   answer for the Phase 4.9 boot. Without `--data`, run the same `data:import` configuration before
   each storage/search counts snapshot ([verification.md](verification.md)).
4. **`composer install`.** The boot runs `composer install` in the container when `vendor/` is
   absent. Otherwise run `script -q /dev/null docker/sdk cli composer install` after the boot.

## Running commands

- Run composer and CI-grade checks inside docker: `script -q /dev/null docker/sdk cli <cmd>` (a
  pseudo-TTY is required in non-interactive shells). The detector scripts use reflection or static
  parsing only and run fine on host PHP.
- Mutagen two-way sync can resurrect deleted files — delete in the container too, then
  `mutagen sync flush <sync-session>`. It is also asynchronous: after a host-side edit, wait until
  the container sees the change before running composer or console there (matrix #67).
- Never modify files under `vendor/` — all resolution happens in `src/Pyz` and `config/`. The one
  exception is a package whose bundles are merged into the root via composer-merge-plugin: that is
  another repository and must be fixed there (matrix #39/#40).

## Booting (Phase 0 on the pre-upgrade code, Phase 4.9 on the upgraded code)

Delegate the boot itself to the `boot-and-verify` sibling skill where it applies; what follows is
what an upgrade specifically needs from the boot.

```bash
php $UP/check-tooling-alignment.php --docker-checkout   # exit 0: docker/ is at the pin
script -q /dev/null docker/sdk boot deploy.dev.yml  # generation only, cheap, validates the deploy file
script -q /dev/null docker/sdk up -t --build --assets --data   # --data only as the developer answered (§ Before the Phase 0 boot)
```

`-t` starts the testing container. Without it `docker/sdk testing …` runs nothing and exits 0, so every
test baseline and test run of the upgrade reads as green without having run. An environment already
up without `-t` gets it by re-running `docker/sdk up -t`; volumes and data are kept.

Read the deploy file before booting — it changes the whole verification plan:

- **Which applications exist.** `grep -oE "application: [a-z_]+" deploy.*.yml | sort -u`. A project
  with no `yves` entry is headless: there is no storefront to check, and the Back Office is the only
  UI. Do not write a storefront checklist for a project that has no storefront.
- **How many stores.** A 9-store deploy with 8 workers per application will not fit in a laptop's
  Docker memory alongside OpenSearch, MariaDB, RabbitMQ and Jenkins. If `docker info` reports less
  than ~16 GB, expect to verify against one store. Prefer an additive `deploy.upgrade-verify.yml`
  (copy, one region/store, optional dev services dropped) over editing the project's own deploy files
  — and say in the report that verification ran on a trimmed topology, because a single-store boot
  does not exercise store-resolution paths. Use the same topology for the Phase 0 baseline and the
  post-upgrade runs, or the comparison is meaningless.
- **`docker.testing.store`** — the store the test suites will use.

`boot` prints a `sudo … /etc/hosts` command. You cannot run it (it needs the developer's password):
surface it verbatim and continue — the build and the whole CLI/test path do not need it, only browser
access by hostname does.

Run the build in the background with a monitor covering **failure** signatures, not just progress: a
filter that greps only for success markers stays silent through an OOM kill or an image-pull failure,
and no output then looks the same as "still building".

If the boot cannot complete (insufficient memory, an image the project has no credentials for),
record which checks it costs, using the Phase 5, 5.5 and 6.5 lists as the
inventory of what is now unproven. "Could not boot" is only acceptable after `check-tooling-alignment.php
--docker-checkout` and `docker info` have both been shown.

## Console commands outside docker (fallback when `docker/sdk` is absent)

The environment must be supplied explicitly, and the default memory limit is too low for
`transfer:generate` — it dies at 128M with a misleading fatal after partially generating:

```bash
APPLICATION_ENV=development SPRYKER_CURRENT_REGION=GLOBAL DYNAMIC_STORE_MODE=true \
  php -d memory_limit=3072M vendor/bin/console transfer:generate
```

Confirm the real exit code with stdout/stderr separated — a nonzero status can come from a shutdown
handler after the work succeeded, so check the artifacts too (`ls src/Generated/Shared/Transfer | wc -l`).

PHPStan needs `src/Generated/Client/Ide/AutoCompletion.php`, produced by
`dev:ide-auto-completion:generate`. If that command is not registered in the project's console, run
PHPStan against a copy of `phpstan.neon` with the `bootstrapFiles` block removed rather than skipping
static analysis — it is the only thing that catches constructor-arity breakage.

A host-side test run is never a substitute for the suite in the container: host PHP is usually a
different minor from the deployed image (matrix #58), and anything needing a database, a search
backend or a broker cannot run there.

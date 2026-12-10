# Constraint resolution — the Phase 1.5 detail

Read this when you enter Phase 1.5, and when composer reports a conflict you cannot place.

## Patch-locked and exact constraints

A Spryker project pins hundreds of individual modules next to the `spryker-feature/*` meta-packages.
Any module pinned with `~x.y.z` (patch-only) or an exact version produces "conflicts with your root
composer.json require" instead of upgrading, so bumping the feature packages alone cannot resolve.
The same applies to `^0.x`: caret on a `0.x` package is major-locked.

```bash
php $UP/check-constraint-style.php            # report patch-locked constraints
php $UP/check-constraint-style.php --relax    # rewrite ~/exact -> ^ (review the diff)
```

Exactly-pinned third-party packages are reported separately and never auto-relaxed: third-party
majors carry their own breaking changes, so each is a manual decision (matrix #32). Constraints merged
in by composer-merge-plugin from another repository cannot be fixed here at all — fix them upstream,
and install the fixed providing package alone, first (matrix #39/#40).

## Iterative resolution

Set every `spryker-feature/*` constraint in `composer.json` to the target release, then let the
resolver iterate — conflicts arrive in waves, each bump revealing the next transitive layer:

```bash
php $UP/resolve-constraints.php --max-rounds=8
```

It bumps root constraints to what the tree demands, round by round, logs every change to
`.spryker-upgrade/state/constraint-resolution-log.json`, and flags each bump that crosses a major
boundary — that flagged list is the Lane 0 migration-guide worklist. Review `git diff composer.json`.

The resolver parses these composer problems:

| Problem | What the resolver does |
|---|---|
| `… requires <dep> <c> -> found … but it conflicts with your root composer.json require (…)` | raises the root constraint of `<dep>` to `<c>` |
| `<feature> <v> conflicts with <dep> <v>` | raises the root constraint of `<dep>` past the range in the `conflict` section of `<feature>` (`composer show`) |
| `You can only install one version of a package` with two majors demanded (a cohort) | raises each root-pinned holder of the lower major to its first release that accepts the higher major (`composer show`) |

A third-party root constraint moves only inside its major. An exact third-party pin and a third-party
major stay UNRESOLVED. The log keeps every problem line of each round. The full composer output of
the last round is in `.spryker-upgrade/state/resolve-constraints-composer.txt`.

The resolver runs `composer update --dry-run … --ignore-platform-reqs --no-scripts` on the host. It
changes only `composer.json`; `composer.lock` and `vendor/` stay as they are. A composer error after
the lock operations (a download, a git source) does not stop the resolution: the resolver reports
the tree as resolved and names the error. Phase 2's full update in the container is the
authoritative resolution, without `--ignore-platform-reqs`.

## Restore composer.lock and vendor/ after a composer run in Phase 1.5

Any other composer run in Phase 1.5 (a manual `composer update`, a `composer require`) can change
`composer.lock` and `vendor/`. `composer install` refuses a lock that does not match `composer.json`,
so install with the original `composer.json` and put the edited one back after:

```bash
cp composer.json .spryker-upgrade/state/composer.json.phase15
git checkout -- composer.json composer.lock
script -q /dev/null docker/sdk cli composer install
cp .spryker-upgrade/state/composer.json.phase15 composer.json
```

## Cohorts: OSCILLATION / "would LOWER"

A cohort must move together — two halves of a plugin family demanding different majors of a shared
module. The resolver raises the root-pinned holders of the old major itself. When it reports
OSCILLATION or "would LOWER", let the feature meta-packages decide the pins they govern, then resolve
again:

```bash
php $UP/unpin-feature-driven-modules.php --match=<substr,substr> --dry-run
php $UP/unpin-feature-driven-modules.php --match=<substr,substr>
php $UP/resolve-constraints.php --max-rounds=8
```

The un-pinner never removes a module that no feature package governs. It lists those matching pins
apart (`notGoverned`). Bump each to a release whose own requirements match the cohort
(`composer show <module> <version> --all`).

## UNRESOLVED — a human decision, never a workaround

Each UNRESOLVED line names the package and the reason. When no problem could be parsed, the PROBLEM
lines show composer's problem lines in full.

- **An exact third-party pin, or a third-party major.** Third-party majors carry their own breaking
  changes. Read the package's changelog for the crossed versions, then ask the developer.
- **A third-party/eco package pinning an old core major.** Before offering options, check what it
  actually uses from the blocking module: if it references a class the new major removed, no
  constraint change can help and it needs upstream code work (Lane 5).
- **A transitive dependency blocked by a security advisory.** Read the advisory's affected range
  first: usually a safe newer version exists and the real blocker is an exact root pin. Never set
  `policy.advisories.block: false` or add ignore-ids to get past this — it is a security decision for
  the developer, and disabling it hides real vulnerabilities.
- **A lock so stale that composer reports root constraints for packages no longer in
  `composer.json`.** Back up the lock to `.spryker-upgrade/state/composer.lock.before` (Phase 0 did),
  delete it, and resolve fresh from `composer.json` (matrix #38).

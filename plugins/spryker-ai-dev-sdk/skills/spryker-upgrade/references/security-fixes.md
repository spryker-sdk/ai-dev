# Security fixes — Phase 1, Phase 2 and Phase 3

## Phase 1 — record the security releases

Do these steps before Phase 1.2: the old vendor packages must still be installed.

1. **Save the security feed.** Spryker has no index page of the security release notes; the
   release-notes URLs redirect. The security feed lists every note:

   ```bash
   curl -sSfL https://docs.spryker.com/feed-security.xml -o .spryker-upgrade/state/feed-security.xml
   ```

   Each feed item whose description names a release number (`Security updates released for version
   <release>`) is one security release. Its link is the note:
   `https://docs.spryker.com/docs/about/all/releases/security-releases/security-release-notes-<release>.html`.
   An item with an empty title and description is a redirect. An image release item is not a
   security release.
2. **Write the first line of `.spryker-upgrade/state/security-fixes.md`:**
   `Security releases <installed> -> <target>: <release>, <release>`. `<installed>` is the highest
   `spryker-feature/*` release in `.spryker-upgrade/state/composer.lock.before`. `<target>` is the
   chosen release. List every security release of the feed after `<installed>`, up to and including
   `<target>`. Write `none` when there is no such release. Offline: write `not checked (offline)`, and
   the reports say that the security fixes are not checked.
3. **Add one row per issue of each listed release:** `| <issue> (<release>) | <package>: <fixed
   version>, <package>: <fixed version> | <extra steps> | <status> |`. A package is composer
   `vendor/name`, or npm `@scope/name` or `name`. Extra steps are all actions in the note's fix
   section other than the package update. The status stays empty until Phase 2.
4. **Save the old version of each composer package of the rows:**
   `php $UP/check-security-fixes.php --save-old-vendor`. It copies `vendor/<package>` to
   `.spryker-upgrade/state/old-vendor/<package>` when the installed version is the one of
   `composer.lock.before`. It keeps a copy that exists. Exit 1: a package is not at its Phase 0
   version; run `composer install` on the Phase 0 lock and run the step again. Exit 2: no
   `composer.lock.before`. Phase 3 reads these copies.

## Phase 2 — check against composer.lock

5. **Check `security-fixes.md` against `composer.lock`.** Do each extra step that changes project
   code or configuration, in its own commit. Put each step for the environments (a variable, a
   command) into the release-steps log. A module below its fixed version: set its constraint to
   `^<fixed version>` and run `script -q /dev/null docker/sdk cli composer update <module>
   --with-dependencies`, as its own commit. When that does not resolve, it goes to the developer with
   the `composer why-not` output. Set the status: `fixed`, `fixed, release step`, `not fixed: <why>`, or `not affected:
   <why>` (for example, the project does not install the module). A row with composer and npm
   packages can have one status per part: `composer: fixed; npm: not fixed: <why>`.

`php $UP/check-security-fixes.php [--feed <file>]` checks:

- The `Security releases` range covers the `spryker-feature/*` release of `composer.lock.before` up
  to the one of `composer.lock`.
- Each security release of the feed (default `state/feed-security.xml`) in the range is in the
  list, and each listed release has a row. Each row names a listed release.
- Each status agrees with `composer.lock` (composer packages) and `package-lock.json` (npm
  packages, every installed copy). The row format and the status vocabulary are correct.

Exit 0: no problem. Exit 1: a missing release or row, no saved feed, or a status that claims more
than the locks prove; detail in `security-check.txt`. Exit 2: no `security-fixes.md` or no
`composer.lock`.

## Phase 3 — project overrides

`php $UP/check-security-fixes.php --overrides [--old-vendor <dir>]` finds the project files that
replace a file the fix changed. The old copy is `<dir>`, else `state/old-vendor` (Phase 1 step 4),
else `state/vendor-baseline/vendor` (`twig-shadow-map.php snapshot`: Twig files only). A package with
no old copy: download the old version and give that folder:

```bash
script -q /dev/null docker/sdk cli composer create-project -n --no-install --no-scripts --no-plugins <vendor>/<name> .spryker-upgrade/state/old-vendor/<vendor>/<name> <old version>
```

`<old version>` is the version of the package in `.spryker-upgrade/state/composer.lock.before`.

An override is:

- a project class that extends a changed vendor class and declares a method or a constant that the
  new version changed or added. A method that calls the parent method of the same name does not
  count. Generated classes (`src/Orm`, `src/Generated`) and DependencyProvider classes do not count:
  a plugin that the fix adds is an extra step of the row.
- a Twig file under `src/<project namespace>/` at the path of a changed Twig file.

Read each override against the fix in the release note. Then record one result:

- The override hides the fix: set the status to `not fixed: project override <file>` and write the
  recommended fix next to it. Do not change the file: the fix can change the project's behavior.
  Lanes 1 and 2 do not port these changes either.
- The override does not hide the fix (for example, it applies the fix, or it changes a part that
  the fix does not touch): add the row `| <issue> | <file> | reviewed: <why the override does not
  hide the fix> |` to `.spryker-upgrade/state/security-overrides.md`. `<issue>` is the issue cell of
  `security-fixes.md`, exactly.

Exit 0: no override without a result. Exit 1: an override without a result, or a `fixed` package
with no old copy or with a Twig-only old copy. Exit 2: no old copy folder, or a project namespace
list that cannot be read.

# Security fixes — Phase 2 and Phase 3

## Phase 2 — check against composer.lock

5. **Check `security-fixes.md` against `composer.lock`.** Do each extra step that changes project
   code or configuration, in its own commit. Put each step for the environments (a variable, a
   command) into the release-steps log. A module below its fixed version: set its constraint to
   `^<fixed version>` and run `script -q /dev/null docker/sdk cli composer update <module>
   --with-dependencies`, as its own commit. When that does not resolve, it goes to the developer with
   the `composer why-not` output. Set the status: `fixed`, `fixed, release step`, `not fixed: <why>`, or `not affected:
   <why>` (for example, the project does not install the module).

`php $UP/check-security-fixes.php` compares each row with `composer.lock` and checks the row format
and the status vocabulary. Exit 0: every status agrees with the lock. Exit 1: a row claims more than
the lock proves; detail in `security-check.txt`.

## Phase 3 — project overrides

`php $UP/check-security-fixes.php --overrides [--old-vendor <dir>]` finds the project classes and
Twig files that replace a file the fix changed. `<dir>` holds the old version of each package as
`<dir>/<vendor>/<name>/` (default `state/vendor-baseline/vendor`, which `twig-shadow-map.php snapshot`
fills with the shadowed Twig files only). The default folder has no PHP file, so for PHP overrides
make a full copy of the old version of each `fixed` package and give that folder:

```bash
script -q /dev/null docker/sdk cli composer create-project -n --no-install --no-scripts --no-plugins <vendor>/<name> .spryker-upgrade/state/old-vendor/<vendor>/<name> <old version>
php $UP/check-security-fixes.php --overrides --old-vendor .spryker-upgrade/state/old-vendor
```

`<old version>` is the version of the package in `.spryker-upgrade/state/composer.lock.before`.
`--no-install` downloads only the package, not its dependencies. A file with no old copy counts as
added. Exit 0: no unrecorded override. Exit 1: an override without
the status `not fixed: project override <file>`, or a `fixed` package with no old copy or with a
Twig-only old copy. Exit 2: no
old copy folder.

**Security fixes in project overrides.** For each `fixed` row in `security-fixes.md`, find the
vendor files that the fix changed (the module's tag diff between the old and the new version). Find
the project files that replace or extend them: classes in `src/Pyz` and the Twig overrides that
`twig-shadow-map.php` lists. A vendor update does not reach these files. Do not change them: the fix
can change the project's behavior. Set the status to `not fixed: project override <file>` and write
the recommended fix next to it. Lanes 1 and 2 do not port these changes either.

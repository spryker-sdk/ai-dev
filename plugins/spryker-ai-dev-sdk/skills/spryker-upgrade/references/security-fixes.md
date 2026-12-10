# Security fixes — Phase 2 and Phase 3

## Phase 2 — check against composer.lock

5. **Check `security-fixes.md` against `composer.lock`.** Do each extra step that changes project
   code or configuration, in its own commit. Put each step for the environments (a variable, a
   command) into the release-steps log. A module below its fixed version: set its constraint to
   `^<fixed version>` and run `script -q /dev/null docker/sdk cli composer update <module>
   --with-dependencies`, as its own commit. When that does not resolve, it goes to the developer with
   the `composer why-not` output. Set the status: `fixed`, `fixed, release step`, `not fixed: <why>`, or `not affected:
   <why>` (for example, the project does not install the module).

## Phase 3 — project overrides

**Security fixes in project overrides.** For each `fixed` row in `security-fixes.md`, find the
vendor files that the fix changed (the module's tag diff between the old and the new version). Find
the project files that replace or extend them: classes in `src/Pyz` and the Twig overrides that
`twig-shadow-map.php` lists. A vendor update does not reach these files. Do not change them: the fix
can change the project's behavior. Set the status to `not fixed: project override <file>` and write
the recommended fix next to it. Lanes 1 and 2 do not port these changes either.

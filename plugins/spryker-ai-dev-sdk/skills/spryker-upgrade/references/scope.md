# Scope — an example and the shim rules

Example: `spryker/container` 1.11.0 ships `ContainerDelegator`, whose presence flips `Kernel::boot()`
onto a Symfony-DI code path; a project without `config/bundles.php` stops booting its application
plugins, and the Back Office login breaks. **Wrong:** "adopt the Symfony container — add
`config/bundles.php` and service config" — a new architecture nobody asked for. **Right:** restore the
behaviour the project had with the minimal change, and if the new version offers no such path, report
a vendor BC break as a blocker with evidence and let the developer decide.

**Restoring behaviour usually means a narrowly-guarded project-side shim** — override the project's
own bootstrap/factory and call what the vendor stopped calling. **Guard on the exact broken
condition**, not on the version, so the shim disables itself once upstream is fixed (a shim that always
fires becomes a double-execution bug), and **check idempotence** — if the vendor never sets its
`$booted` flag, an unguarded re-boot registers event subscribers again on every request. Mark it with
an `upgrade-debt:` docblock (removal condition, vendor issue). When the only apparent fix is
"integrate the new thing", stop and say so; offer it as separate, explicitly-scoped work.

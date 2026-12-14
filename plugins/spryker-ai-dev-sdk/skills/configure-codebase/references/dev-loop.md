# Dev-loop reference (verified edit→effect — pass to the team)

Detail behind `SKILL.md` → Dev-loop reference.

## Edit → effect

- Class override (`src/<Ns>/**/*.php`): add/remove/rename → `docker/sdk console cache:class-resolver:build` (method-body edits need no rebuild).
- Transfer (`src/<Ns>/Shared/*/Transfer/*.transfer.xml`): `transfer:generate` → `src/Generated/`. Propel schema (`src/<Ns>/Zed/*/Persistence/Propel/Schema/*.schema.xml`): `propel:schema:copy` → `propel:model:build` → `propel:diff`. Both discover `src/<Ns>` by path glob — no namespace coupling.
- Tests: a new module copies the `tests/<Ns>Test/Shared/Example` seed (its `codeception.yml` with `namespace: <Ns>Test\...` + `projectNamespaces: ['<Ns>','Pyz']`, actor, cest) → `vendor/bin/codecept build` → `codecept run -c <suite-dir> <Suite>`. Never copy a PyzTest config's `projectNamespaces: ['Pyz']` verbatim — set `['<Ns>','Pyz']` or the test won't see `src/<Ns>`.
- macOS/OrbStack bind-mount has a sync lag both directions — re-check generated/removed files a beat later before asserting.

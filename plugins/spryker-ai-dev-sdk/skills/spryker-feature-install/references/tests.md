# Phase 6b — the tests to write

2. **Start from the reference.** The `test` rows that `find-feature-change.php` added are the
   reference demo shop's tests for the feature. Port each one into the project's namespace, fixtures
   and data, or skip it with the reason (a scenario the developer declined, a capability the project
   lacks).
3. **Cover what the reference does not.** One test per behaviour the feature adds, not per class:
   - backend behaviour (a Verification row with a Back Office, API or database result, a plugin
     stack the feature extends): a functional test through the Facade or the public Client or
     Service, written with `codecept-functional`;
   - an API block the developer chose: a Glue API test in the project's Glue suite;
   - a storefront or Back Office flow, when the project has Cypress: an E2E test with
     `cypress-tests`.

   The rules of [../spryker-upgrade/references/testing.md](../spryker-upgrade/references/testing.md)
   apply: no tests for `*Factory`, `*Config` or `*DependencyProvider` classes, no getter or wiring
   tests, no mocks of the feature's own modules.

# Final checklist (acceptance criteria)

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

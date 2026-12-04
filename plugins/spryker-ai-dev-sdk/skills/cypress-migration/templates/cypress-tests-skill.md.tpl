---
name: cypress-tests
description: "Creates, runs, reviews and validates this project's Cypress E2E tests in {{DIR}}. Use for 'add a cypress test', 'run e2e tests' or a quality-gate check."
---

# Cypress E2E tests of this project

The suite is a self-contained Node project in `{{DIR}}/`, committed to this repository. It is not a
Composer dependency and CI does not fetch it.

## Layout and names

- Specs: `{{DIR}}/cypress/e2e/<area>/<feature>/<name>{{SPEC_SUFFIX}}`. Areas: {{AREAS}}.
- Page objects: `{{DIR}}/cypress/support/page-objects/<area>/`. Specs call page objects; selectors live
  only in page objects.
- Scenarios (multi-step flows): `{{DIR}}/cypress/support/scenarios/`.
- Test data: the fixture pair beside the spec name under `{{DIR}}/cypress/fixtures/<area>/<feature>/`.
  The data is created per run; a spec does not depend on the demo data.

## Locators

Use the `{{LOCATOR}}` attribute. Add `{{LOCATOR}}="<name>"` to the template when an element has none.
No positional CSS, no generated class names, no XPath.

## Commands

Run from `{{DIR}}/`. `npm ci` installs the dependencies.

| Command | Runs |
|---|---|
{{SCRIPTS}}

Environment: `--env environment=<name>` selects `.envs/.env.<name>`; the files are {{ENV_FILES}}.
Keys: {{ENV_KEYS}}. A value that is a password is never written into a spec or a report.

## CI

The jobs {{CI_JOBS}} run the lint and format checks and the E2E suite. A failure in one of them blocks
the pull request.

## Quality gate

Do each item before a test counts as done:

- [ ] The spec passes: `{{RUN}}` for the suite, or `npx cypress run --spec "<spec>"` for one file, and it
      passes again on a second run.
- [ ] Lint and format are clean. Run each command on its own, because `code:check` reports the
      format status only and hides an ESLint failure:
      ```bash
{{GATE}}
      ```
- [ ] No raw `cy.get()` outside page objects; no positional or XPath selectors.
- [ ] Setup and cleanup are deterministic: the spec creates its own data in a `before`/`beforeEach` hook
      and resets what it changes.
- [ ] Each assertion checks a specific value (a name, a price, a status), not presence alone.

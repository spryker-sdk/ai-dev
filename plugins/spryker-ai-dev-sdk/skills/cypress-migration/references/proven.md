# What is proven vs. what is not

### What is proven vs. what is not

Be honest with yourself about this while working, because the two halves of this migration have
very different track records in the reference repo (`spryker-shop/b2b-demo-marketplace`):

- **Proven (Steps 6–11):** the vendored `tests/cypress-boilerplate/` suite, its CI jobs, and the
  companion skill were built and debugged against a live Spryker B2B Marketplace instance.
- **NOT yet executed anywhere (the removal half — Step 2 here, plus the CI/config removal now owned
  by `project-ci-generator`):** the reference repo is Spryker's own *product* repo — it still needs
  its demo-shop suites, so it never deleted them. Its cypress-boilerplate work was purely
  **additive**: `spryker/cypress-tests` and `spryker/robotframework-suite-tests` are still in its
  `composer.json`/`composer.lock`, and the old Robot/Cypress CI jobs are still live there. So the
  removal instructions have never been run end-to-end — treat them as a careful plan, not a proven
  script; verify each deletion with the greps given rather than trusting the step.

Instead of deleting its own suites, the reference repo **labels everything an adopting project
should delete** — that inventory is the authoritative removal list. Under the wizard,
`project-ci-generator` consumes it (it owns the CI + deploy/install-pipeline/fixture removal, per
its `keep_suites` decision); this skill's own removal is limited to the Composer packages (Step 2).

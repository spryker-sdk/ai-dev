# Writing the Phase 0.5 tests

Read this when the developer chose to write tests at gate #1, before writing the first one. Hand the
writing itself to the `codecept-functional` skill (and `cypress-migration` for storefront paths); this
file says what those tests must cover and what they must not.

## What a test here is for

A test written before the upgrade pins what a customisation does today, so it goes red if the
upgrade changes that. It counts only when it fails as soon as the behaviour changes and passes
whatever else the upgrade touches.

## What is never written

- **No tests for `*Factory`, `*Config` or `*DependencyProvider` classes.** A test that a factory
  method returns an instance of some class, that a config method returns some value, or that a
  dependency provider's stack contains some plugin pins wiring, not behaviour — it stays green while
  the behaviour behind the wiring changes. Dependency-provider stacks are covered by
  `check-plugin-usage.php` (MISSING, DEPRECATED, PORTING), which runs in every lane, and
  `coverage-gaps.php` leaves these classes out of its analysis.
- **No getter or wiring tests** anywhere: nothing that only asserts which class or value a method
  returns.
- **No mocked host-PHP unit tests of models as the default.** A unit test that mocks the model's
  constructor dependencies exercises the mocks, while the upgrade changes the real collaborators.
- **No test per method or per class.** The unit is a behaviour an override changes.

There is no separate cap on the number of tests; the exclusions above bound it.

## What is written

- **Business behaviour through the public API of its layer**: the Facade for Zed, the public Client
  or Service for Yves, Glue and shared code. Call the Facade method a shopper's or an operator's action
  reaches, with realistic transfers, and assert the output the override changes.
- **One test per behaviour an override changes**, called through the entry point that the "test via"
  of `coverage-gaps.php` names for the class. Read the override, name the observable difference
  it makes against core (a price rounded differently, an item filtered out, a field copied into the
  order), and assert exactly that difference. Two overrides serving one behaviour share one test.
- **Functional tests, run in the booted Docker environment.** The collaborators are real, the database
  and the search backend are real, and the PHP minor is the deployed one:

  ```bash
  script -q /dev/null docker/sdk cli vendor/bin/console transfer:generate   # run first — see below
  script -q /dev/null docker/sdk testing codecept build
  script -q /dev/null docker/sdk testing codecept run -c tests/PyzTest/Zed/<Module>
  ```

- **Overridden templates**: one acceptance or Cypress path per customised page, asserting the
  project's own additions are on the page rather than re-testing core markup. The Back Office crawl
  (`backoffice-smoke.php`) already covers "every Back Office page renders", so do not write tests for
  that.

Keep them characterization tests: assert what the code does today, including quirks. When a test
fails on first run, assume the assumption was wrong before assuming the code is — an absent
array-typed transfer field yields `[]`, not `null`, and that is the behaviour to pin.

## Zed requests and mocks

One rule for Zed, Client, Glue and Yves tests:

- **Never replace a Zed request.** Do not mock or stub a `*Stub` class, the `ZedRequest` client, or a Client that
  only forwards to Zed. `coverage-gaps.php` follows a Zed request into the Zed gateway controller, so a stub cuts
  the path that the report counts.
- **Replace only a boundary to an outside system**: a mail provider, a payment provider, an outside HTTP API. A mock
  of a mail facade bridge that only counts the sent mails is such a boundary.
- **A Client or Glue test runs the real Zed request** in the booted testing environment. This applies to "test via
  directly" on a Client method and to the Glue and Yves "unit test of …, create it with …" advice: create the object
  with the real factory method that the line names, and keep the real Client behind it.
- **When the suite cannot run the path** (it needs a storefront session or an HTTP request), split the test: the Zed
  behaviour through its Facade, the Glue or Yves behaviour through an API or acceptance test of the endpoint.
  `coverage-gaps.php` does not see the endpoint test, so the class stays `✗`. Record the endpoint test for that
  class in the handover report.

## Data-import tests

A data-import test leaves its rows in the shared test database. The step broker
(`DataSetStepBrokerTransactionAware`) commits after each data set or bulk. When a transaction is already open, it does
not open its own, so it commits the transaction that `TransactionHelper` opened for the test. The rollback after the
test then has nothing to roll back.

- Give every row that the test imports a key that only this test uses.
- Do one of these:
  - Import through the Facade, and delete the imported rows after the test (in `_after()`, or in a cleanup callback
    that the test registers before the import).
  - Call the writer step `execute()` with a `DataSet` that the test builds, without the step broker. Nothing commits,
    and `TransactionHelper` rolls the rows back.

## Order and commit

1. Core-extended classes without any test (`✗` lines of `coverage-gaps.php`), then those with
   untested methods (`◐`).
2. Modules the developer named as business-critical (checkout, pricing, cart, order flow) even if the
   list names other classes first.
3. Overridden templates, if the developer asked for them.

Commit them on their own, before the upgrade branch diverges — they must be provably green against the
current version. A test written after the upgrade pins whatever the upgrade produced and cannot detect
a change.

## Practical notes

- `src/Generated` is gitignored, so a fresh checkout fails every test with
  `Class Generated\Shared\Transfer\* not found` until `transfer:generate` has run (matrix #71).
- Pin the exact suite invocation, environment variables included, next to the baseline numbers —
  `SPRYKER_TESTING_ENABLED=1` missing makes suites fail in a way that looks like upgrade damage
  (matrix #66).
- Use the project's existing Tester and helpers (`tests/PyzTest/**/_support`) and follow the suite's
  `codeception.yml` conventions; a new module suite copies the nearest existing functional suite's
  configuration rather than inventing one.
- No explanatory comments in the tests either. A test method name states the behaviour
  (`testCartTotalExcludesGiftCardItemsFromDiscount`), which is what the comment would have said.

## Phase 0.5 — the rules

Hand the writing to `codecept-functional`. The rules, in detail in the sections above:

- Business behaviour is tested through the **Facade** (Zed) or the public **Client/Service**, as
  functional tests run in the booted Docker environment.
- **One test per behaviour an override changes** — not per method, not per class.
- **Never** a test for a `*Factory`, `*Config` or `*DependencyProvider` class, and no getter or wiring
  test (which class or value a method returns). They stay green whatever the upgrade does.
- No mocked host-PHP unit tests of models as the default.
- No mocked Zed request; mock only a boundary to an outside system ([Zed requests and mocks](#zed-requests-and-mocks)).
- A data-import test removes the rows it imports, or does not commit them ([Data-import tests](#data-import-tests)).

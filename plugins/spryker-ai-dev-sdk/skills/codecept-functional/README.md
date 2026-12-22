# codecept-functional

Write, fix, and run **Codeception tests that follow Spryker conventions** — expressive naming, AAA
structure, entry-point focus, and helpers for anything reusable.

Codeception in Spryker has a lot of surface: a per-module `codeception.yml`, a generated tester
Actor, Testify helpers, data builders, and a `codecept build` step that must be re-run whenever any
of that changes. This skill is the convention sheet plus the exact commands, so a test lands in the
right directory, uses the right helper, and actually runs.

## When it triggers

Whenever tests under `src/**/tests/**` or `tests/**` are being created, updated, fixed, edited, or
run — functional tests, unit tests, any Codeception suite.

## Flow schema

```mermaid
flowchart TD
    A([Test work requested]) --> B{New module<br/>or existing?}

    B -- "existing" --> W1[Write test class<br/>test-prefixed given/when/then name<br/>AAA body, max 3 lines per section]
    B -- "new module" --> N1["1 · test-skeleton.php<br/>folder tests/&lt;Ns&gt;Test/Layer/Module"]

    N1 --> N2[2 · it writes codeception.yml<br/>suite + the kind's helpers]
    N2 --> N3[3 · it writes the Tester in _support/]
    N3 --> N4[4 · with --helper: the Helper in _support/Helper/]
    N4 --> BUILD

    W1 --> D{Needs a helper,<br/>new Tester method,<br/>or codeception.yml change?}
    D -- "yes" --> BUILD[Build tester actions<br/>docker/sdk testing codecept build -c &lt;dir&gt;]
    D -- "no" --> RUN
    BUILD --> RUN[Run<br/>docker/sdk testing codecept run -c &lt;dir&gt;]

    RUN --> R{Green?}
    R -- "no · missing transfer builder" --> DB[transfer:databuilder:generate]
    DB --> RUN
    R -- "no · PropelException about transactions" --> DT["Add @disableTransaction<br/>+ register DataCleanupHelper cleanups"]
    DT --> RUN
    R -- "no · other failure" --> W1
    R -- "yes" --> Z([Tests pass<br/>entry points covered,<br/>no internal mocks])

    classDef step fill:#1f6feb,stroke:#0b3d91,color:#fff;
    classDef decision fill:#f0ad4e,stroke:#8a6d3b,color:#000;
    classDef terminal fill:#2ea043,stroke:#176f2c,color:#fff;
    class N1,N2,N3,N4,W1,BUILD,RUN,DB,DT step;
    class B,D,R decision;
    class A,Z terminal;
```

## The rules that shape every test

| Rule | What it means |
|------|---------------|
| **Entry-point focus** | Test Facades, Controllers, and Console Commands — not method flows. Verify outcomes. |
| **Naming** | `test` prefix, given/when/then or outcome-focused: `testGivenValidQuoteWhenPlacingOrderThenOrderIsCreatedSuccessfully()`. Not `testPlaceOrder()`. |
| **Body** | `// Arrange` `// Act` `// Assert` (`// Expect` optional for exception setup); max 3 lines per section — extract the rest to helper methods. |
| **Setup** | Per-test `setUp()` only. **Never** `setUpBeforeClass()` or global class-wide setup. |
| **Coverage** | As **few** tests as possible to cover core functionality. |
| **Static analysis** | Do not assert what PHPStan, Code Sniffer or Architecture Sniffer enforces. `references/static-analysis-ownership.md` lists each property with the tool and rule that owns it, and the properties that always need a test. |
| **Data** | DataBuilders for transfers (`(new QuoteBuilder())->withItem(…)->build()`), tester `have*()` helpers for entities, unique IDs (`uniqid()`) to avoid collisions. |
| **Mocking** | Mock **only** Config and 3rd-party external APIs. **Never** mock Facade, Plugins, Factory, Repository, EntityManager — use the real ones via `$this->tester->getFacade()` / `getFactory()`. |
| **Cleanup** | Where `TransactionHelper` can't apply (`@disableTransaction`), register `DataCleanupHelper::_addCleanup()` callbacks inside `have*()` helpers so the DB isn't polluted. |

## Usage

**Prerequisite for every command below: the stack must be booted with `docker/sdk up -t`.** Without
`-t` there is no testing container, `SPRYKER_TESTING_ENABLED` is unset, and `docker/sdk testing …` is
a **silent no-op** — codeception drops into a phantom `devtest` env and the output reads as project
failures with nothing naming the cause. A running plain stack upgrades non-destructively: re-run
`docker/sdk up -t`, no reset needed.

```bash
# Build tester actions — required after a new module, new helper, or a codeception.yml change
docker/sdk testing codecept build -c path/to/codeception.yml

# Run every test in a module
docker/sdk testing codecept run -c path/to/codeception.yml

# Run one suite
docker/sdk testing codecept run -c path/to/codeception.yml -g Business

# Run one file, or one method
docker/sdk testing codecept run tests/SprykerTest/Zed/ModuleName/Business/SomeFacadeTest.php
docker/sdk testing codecept run tests/SprykerTest/Zed/ModuleName/Business/SomeFacadeTest.php::testSpecificMethod

# Verbose
docker/sdk testing codecept run -c path/to/codeception.yml -vvv

# Generate a data builder for a transfer that has none
docker/sdk testing console transfer:databuilder:generate
```

## What the skill spells out

- **Directory structure**: the generator places each kind; Persistence and Yves Presentation tests (and
  `_support/PageObject/`) follow the same tree by hand.
- **The project-namespace case**: on a project with a custom namespace the tests live in
  `tests/<Ns>Test/**`, every suite config carries `projectNamespaces: ['<Ns>', 'Pyz']` (project
  first = highest precedence, or the suite silently tests `src/Pyz`), and `<Ns>Test` cests need
  hand-written `@group` blocks — the upstream sniff only generates them for `SprykerTest|PyzTest`.
- **The test skeleton generator** (`scripts/test-skeleton.php`, templates in `templates/`): the test
  class with hand-written group annotations and AAA method stubs, and, when absent, the module tester
  (the `@method` docblock that types `getFacade()` / `getFactory()`), the `codeception.yml` suite with
  the helpers of the kind (facade, plugin, console, publish, unit) and a `have<Entity>()` helper. Tests:
  `tests/plugins/spryker-ai-dev-sdk/skills/codecept-functional/scripts/` in the repository (not shipped); each written PHP file
  passes `php -l`.
- **The `have[Entity]()` / `see[Entity]()` method convention** for testers and helpers.
- **Key helpers** and what each unlocks — `ConfigHelper`, `DependencyHelper`, `LocatorHelper`,
  `DataCleanupHelper`, `BusinessHelper`, `CommunicationHelper`, `ConsoleHelper`, `TransactionHelper`,
  plus the Publish & Synchronize set (`PublishAndSynchronizeHelper`, `EventBehaviorHelper`,
  `QueueHelper`, `StorageHelper`, `SearchHelper`).
- **P&S testing flow** — save/update/delete an entity, then assert it published, synchronized, and
  landed in (or was removed from) storage.
- **Redundant assertions**: ask "which assertions in `<test file>` does static analysis already enforce?". The skill
  checks each assertion against the lookup table and the project's own configuration, then lists what to
  remove and what to keep.
- **Console command tests** via `$this->tester->getConsoleTester($command)`, asserting the status
  code and display output.

## Packaging note

This skill ships in the `spryker-ai-dev-sdk` plugin under `vendor/spryker-sdk/ai-dev/…`, which is
Composer-managed — `composer update spryker-sdk/ai-dev` may overwrite it. The durable home for edits
is the plugin's own repository (`github.com/spryker-sdk/ai-dev`).

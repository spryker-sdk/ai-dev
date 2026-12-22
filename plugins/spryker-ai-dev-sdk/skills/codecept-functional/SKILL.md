---
name: codecept-functional
description: "Writes, fixes and runs Codeception unit and functional tests in a Spryker project (Facades, controllers, console commands, plugins, P&S). Use for any Codeception test work in src or tests."
---

Boundary: for browser E2E tests use `cypress-tests`.

**Delegated run.** A caller can run this skill in a sub-agent with a brief: changed files, acceptance criteria with decisions, run id and result format. The sub-agent runs every step and check of this skill. It returns only the result in the brief's format: verdict, files written, findings. The caller records the result.

**References.** Read a reference only when its case occurs, one at a time, with the built-in file read tool. Never read several references at the start.

**Testing rule**
Codeception tests MUST follow Spryker conventions: expressive naming, AAA structure, entry point focus, and helpers for reusable logic.

## Critical Instructions

**Test Naming**: Use `test` prefix with given/when/then pattern or outcome-focused names
**Structure**: Arrange/Act/Assert comments, max 3 lines per section
**Focus**: Test entry points (Facades, Controllers, Commands), verify outcomes not flows
**Setup**: Per-test only, never global setUp for whole class
**Data**: Use DataBuilders for transfers, tester helpers for entities
**Tester**: Access facade via `$this->tester->getFacade()`, factory via `$this->tester->getFactory()`
**Mocking**: Mock external dependencies only (3rd party APIs), not internal components
**PHP version**: Match the syntax to the project's PHP version (`config.platform.php` in `composer.json`, else `require.php`). The examples use PHP 8.x syntax: typed constants need PHP 8.3, named arguments PHP 8.0.
**Focus:** Test **entry points** (Controllers, Facades, Console Commands).
**Coverage Goal:** Add as **less tests as possible** to cover core functionality.
**Test Depth:** **Do not test method flows.** Focus on outcomes.
**Static analysis:** **Do not assert what static analysis enforces** (types, layer access, naming, factory and facade shape). Test values, `null` branches, wiring, configuration and queries. Before you write an assertion on the shape of the code, or when you review or reduce existing tests, read [references/static-analysis-ownership.md](references/static-analysis-ownership.md).
**Body Structure:** Use the following four-part structure:
  ```php
  // Arrange
  // Act
  // Assert
  // Expect (Optional: for exceptions/assertions that require setup)
  ```
**Readability:** Use **helper methods** and classes when possible to keep tests clean.
**Setup:** **NEVER** use global framework `setup` methods for the whole test class. Setup must be done **per test method** (locally) when required.

## Test Naming

```php
// ✅ Good
testGivenValidQuoteWhenPlacingOrderThenOrderIsCreatedSuccessfully()
testCheckoutResponseContainsErrorIfCustomerAlreadyRegistered()
testCanWithCentAmountLessThanConfigurationReturnsTrue()

// ❌ Bad
testPlaceOrder(), testSuccess(), testValidateCustomerEmailFormat()
```

## Test Structure (Unit Tests)

```php
public function testCheckoutSuccessfully(): void
{
    // Arrange
    $productTransfer = $this->tester->haveProduct();
    $quoteTransfer = $this->buildQuoteWithProduct($productTransfer);

    // Act
    $result = $this->tester->getFacade()->placeOrder($quoteTransfer);

    // Assert
    $this->assertTrue($result->getIsSuccess());
}
```

Extract complex setup to helper methods when >3 lines needed.

## Data Builders & Helpers

```php
// Use builders for transfers
$quote = (new QuoteBuilder())
    ->withItem($itemBuilder)
    ->withCustomer()
    ->withTotals()
    ->build();

// Use tester helpers
$product = $this->tester->haveProduct();
$store = $this->tester->haveStore([StoreTransfer::NAME => 'DE']);
$this->tester->haveAvailabilityConcrete($sku, $store);

// Constants for test data
protected const string STORE_NAME_DE = 'DE';
```

**Generate data builders** when a transfer has no existing builder:
```bash
docker/sdk testing console transfer:databuilder:generate
```

## Setup & Teardown

```php
// ✅ Per-test setup
protected function setUp(): void
{
    parent::setUp();
    $this->tester->setDependency(Key::PLUGINS, [new Plugin()]);
}

// ❌ Never do this
public static function setUpBeforeClass(): void // DON'T
```

## Data Cleanup

When `TransactionHelper` cannot be used (e.g. tests with `@disableTransaction`), read [references/test-kinds.md](references/test-kinds.md) § Data cleanup before you write the `have*()` helpers.

## DO NOT Mock Internal Components

**NEVER mock**: Facade, Plugins, Factory, Repository, EntityManager
**ONLY mock**: Config (when needed), External 3rd party APIs

```php
// ✅ Use real facade
$result = $this->tester->getFacade()->processEntity($transfer);

// ✅ Use real plugin with factory
$plugin = new MyPlugin();
$plugin->setFactory($this->tester->getFactory());

// ✅ Mock config only when needed
$configMock = $this->createMock(Config::class);
$configMock->method('getSomething')->willReturn('value');
$this->tester->getFactory()->setConfig($configMock);

// ✅ Set dependencies via tester
$this->tester->setDependency(DependencyProvider::PLUGINS, []);

// ❌ Never mock facade
$facadeMock = $this->createMock(FacadeInterface::class); // DON'T

// ❌ Never mock plugin
$pluginMock = $this->createMock(PluginInterface::class); // DON'T
```

## Mocking External Dependencies

Mock 3rd party APIs to avoid real network calls.

```php
// Mock external provider
protected function createFacadeWithMockedProvider(): FacadeInterface
{
    $mockProvider = $this->createMock(ExternalProviderInterface::class);
    $mockProvider->method('execute')->willReturn(new Response('Test'));

    $adapter = new VendorAdapter(
        provider: $mockProvider,
        mapper: $this->tester->getFactory()->createDataMapper(),
        config: $this->createMockConfig()->getConfigurations(),
    );

    $plugin = $this->createMock(ProviderPluginInterface::class);
    $plugin->method('getAdapter')->willReturn($adapter);

    $this->tester->setDependency(DependencyProvider::PLUGIN, $plugin);

    return $this->tester->getFacade();
}
```

## New test class, tester, suite and helper

**Locations.** `<SKELETON>` is `<skill-dir>/scripts/test-skeleton.php`, where `<skill-dir>` is the path reported as `Base directory for this skill:` when this skill loaded. Substitute it inline as a literal path; never set a shell variable and never `cd`. Run it from the project root. `php <SKELETON> --help` gives the kinds, the flags, the output and the exit codes (0 written, 1 refused or a hand edit left, 2 could not run). It writes only under `tests/<Ns>Test/<Layer>/<Module>/`, its detail to `.ai-dev/codecept-functional/test-skeleton.md`, and runs no codecept or docker command.

Write every new test class with the generator, from the skill's templates (`templates/*.tpl`):

```bash
php <SKELETON> --module Picker --kind facade --method testGivenValidPickerWhenSavingThenPickerIsStored --helper Picker
```

- `--kind`: `facade` (Zed `Business/Facade/`), `plugin` and `console` (Zed `Communication/Plugin/`, `Communication/Console/`), `publish` (Zed `Communication/Plugin/`, with the P&S helpers), `unit` (`Business/` of a Client, Service, Glue or Shared module, `--layer`).
- The test class gets the group annotations, the typed `$tester`, and one method per `--method` with the Arrange/Act/Assert comments and `markTestIncomplete()` until the test is written.
- When absent, it writes the module's `codeception.yml` (the suite with the kind's helpers, `projectNamespaces` first), the tester in `_support/` and, with `--helper <Entity>`, `_support/Helper/<Module>Helper.php` with `have<Entity>()`, enabled in the new suite. An existing `codeception.yml` is checked: the script names a missing helper and appends a missing suite only when `suites:` is its last key.
- An existing test class or helper stops the run (`--force` replaces them).
- Persistence tests (`Persistence/`) and Yves UI tests (`Presentation/`, page objects in `_support/PageObject/`) follow the same tree by hand.

**Custom methods**: `have[Entity]()` for data, `see[Entity]()` for assertions

**Use unique IDs** to avoid conflicts:
```php
public function haveEntity(): int
{
    $parent = $this->haveParentEntity([
        'name' => sprintf('Parent_%s', uniqid()),
    ]);

    $entity = $this->haveChildEntity([
        'name' => sprintf('Child_%s', uniqid()),
        'fkParent' => $parent->getId(),
    ]);

    return $entity->getId();
}
```

**After creating**: Run `docker/sdk testing codecept build -c path/to/codeception.yml`

## Communication Layer Plugin Tests

When you test a Communication layer plugin, read [references/test-kinds.md](references/test-kinds.md) § Communication layer plugin tests.

## Project Namespace

When the project registered a custom namespace instead of `Pyz`, or you write a suite or cest by hand, read [references/test-kinds.md](references/test-kinds.md) § Custom project namespace before you choose a test path. Never assume `PyzTest`: read the real namespaces from `composer.json` `autoload-dev.psr-4`.

## Testing Console Commands

When you test a console command (`--kind console`), read [references/test-kinds.md](references/test-kinds.md) § Testing console commands.

## Key Test Helpers

**Enable in codeception.yml** `modules.enabled`:

**Testify helpers** (Shared):
- `ConfigHelper` - Mock configs: `$this->tester->getModuleConfig()`, `mockConfigMethod()`
- `DependencyHelper` - Mock dependencies: `$this->tester->setDependency()`
- `LocatorHelper` - Access modules: `$this->tester->getLocator()->module()->facade()`
- `DataCleanupHelper` - Auto cleanup test data

**P&S helpers** (Zed): when you test P&S (`--kind publish`), read [references/test-kinds.md](references/test-kinds.md) § P&S testing (storage/search).

**Business/Communication** (Zed):
- `BusinessHelper` - Mock facade: `$this->tester->mockFacadeMethod()`
- `CommunicationHelper` - Mock communication layer
- `ConsoleHelper` - Test console commands: `$this->tester->getConsoleTester()`

**Database**:
- `TransactionHelper` - Wrap tests in transactions, auto rollback

## P&S Testing (Storage/Search)

When you test Publish & Synchronize (`--kind publish`), read [references/test-kinds.md](references/test-kinds.md) § P&S testing (storage/search).

## New Module Test Setup

1. Run `php <SKELETON>` for the first test class: it writes the folder, `codeception.yml`, the tester and, with `--helper`, the helper
2. **Build** to generate tester actions: `docker/sdk testing codecept build -c tests/<Ns>Test/<Layer>/<Module>`
3. Write the test methods following the AAA pattern
4. Run tests to verify

**Always run `codecept build` after**: creating a new module, adding helpers, or changing `codeception.yml`.

## Running Tests

**Prerequisite — the stack MUST have been booted with `docker/sdk up -t`.** Every command in this
section is `docker/sdk testing …`, which needs the testing container that only `-t` creates. On a
stack booted with a plain `docker/sdk up` these commands are a **silent no-op**: no testing
container, `SPRYKER_TESTING_ENABLED` unset, and codeception falls into a phantom `devtest`
environment — so the output reads as project failures (or as nothing at all) with no error naming the
real cause. An already-running plain stack **upgrades non-destructively**: just re-run
`docker/sdk up -t` — no reset, no data loss. Other skills work around this by entering testing mode
first (`script -q /dev/null docker/sdk testing "exit"`) without naming the root cause; the missing
`-t` **is** the root cause — fix it there, don't rely on the workaround.

**Scope `script` to commands that actually allocate a TTY** — `docker/sdk up`, `docker/sdk reset`,
and entering an interactive `docker/sdk testing`/`cli` shell. Never wrap `docker/sdk console …` or
`npx cypress run` in it: they need no TTY, and the wrapper fails with
`tcgetattr/ioctl: Operation not supported on socket` plus an **empty log**, which reads as a project
failure rather than a wrapper failure.

**Build tests** (after adding helpers/changes):
```bash
docker/sdk testing codecept build -c path/to/codeception.yml
```

**Run all tests in a module:**
```bash
docker/sdk testing codecept run -c path/to/codeception.yml
```

**Run a specific suite:**
```bash
docker/sdk testing codecept run -c path/to/codeception.yml -g Business
```

**Run a specific test file:**
```bash
docker/sdk testing codecept run tests/SprykerTest/Zed/ModuleName/Business/SomeFacadeTest.php
```

**Run a single test method:**
```bash
docker/sdk testing codecept run tests/SprykerTest/Zed/ModuleName/Business/SomeFacadeTest.php::testSpecificMethod
```

**Verbose output:**
```bash
docker/sdk testing codecept run -c path/to/codeception.yml -vvv
```

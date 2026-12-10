---
name: codecept-functional
description: "Writes, fixes and runs Codeception unit and functional tests in a Spryker project (Facades, controllers, console commands, plugins, P&S). Use for any Codeception test work in src or tests."
---

Boundary: for browser E2E tests use `cypress-tests`.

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
**Focus:** Test **entry points** (Controllers, Facades, Console Commands).
**Coverage Goal:** Add as **less tests as possible** to cover core functionality.
**Test Depth:** **Do not test method flows.** Focus on outcomes.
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

When `TransactionHelper` cannot be used (e.g. tests with `@disableTransaction`), register cleanup callbacks in helper `have*()` methods to prevent DB pollution across tests:

```php
public function havePriceProduct(array $seed = []): PriceProductTransfer
{
    $transfer = $this->getFacade()->createPriceForProduct(
        (new PriceProductBuilder($seed))->build()
    );

    $this->getDataCleanupHelper()->_addCleanup(function () use ($transfer): void {
        $this->cleanupPriceProductStore($transfer->getIdPriceProduct());
        $this->cleanupPriceProduct($transfer->getIdPriceProduct());
    });

    return $transfer;
}
```

`DataCleanupHelper` must be enabled in `codeception.yml` for this to work.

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

```php
// Test plugin with real facade and factory
public function testPluginMethod(): void
{
    // Arrange
    $this->tester->setDependency(DependencyProvider::PLUGINS, []);
    $plugin = new MyPlugin();
    $plugin->setFactory($this->tester->getFactory());

    // Act
    $result = $plugin->doSomething();

    // Assert
    $this->assertTrue($result);
}

// Test with config mock
public function testPluginWithConfig(): void
{
    // Arrange
    $configMock = $this->createMock(Config::class);
    $configMock->method('getValue')->willReturn('test');
    $this->tester->getFactory()->setConfig($configMock);

    $plugin = new MyPlugin();
    $plugin->setFactory($this->tester->getFactory());

    // Act & Assert
    $this->assertSame('test', $plugin->getConfigValue());
}
```

## Project Namespace

**Project namespace — tests live in `tests/<Ns>Test/**`.** Every `tests/SprykerTest/…` path in this
skill is the **core-package** layout. A project that registered a
custom namespace instead of `Pyz` (`KernelConstants::PROJECT_NAMESPACES = ['<Ns>', 'Pyz']` in
`config/Shared/config_default.php`) has a third tree, and that is where the project's own tests
belong. Read the real namespaces from `composer.json` `autoload-dev.psr-4` before choosing a path —
never assume `PyzTest`. The generator does this read, writes `projectNamespaces` into a new suite and the
group annotations into each test class; the rules below hold for every suite and cest written by hand.

- **Path + namespace:** `tests/<Ns>Test/<Layer>/<Module>/…`, mirroring the core layout, with
  `namespace: <Ns>Test\<Layer>\<Module>` in its `codeception.yml`.
- **`projectNamespaces: ['<Ns>', 'Pyz']`** in every suite config — project namespace first = highest
  precedence. `LocatorHelper` **overwrites** the runtime `PROJECT_NAMESPACES` with the suite's own
  value, so a suite left on `['Pyz']` resolves `src/Pyz` and never exercises the project's `src/<Ns>`
  overrides. *Failure signature:* the suite is green and every assertion is about the inherited
  demoshop's values instead of the project's — nothing fails, the values are just someone else's.
- **`<Ns>Test` cests need HAND-WRITTEN `@group` annotations.** The upstream
  `DocBlockTestGroupAnnotation2Sniff` matches `(SprykerTest|PyzTest)` only, so it generates nothing
  for a custom namespace. *Failure signature:* `codecept run … -g <Group>` runs **zero** tests out of
  `tests/<Ns>Test/**` while the files plainly exist — inclusive group filters require every named
  group to be present on the test.

## Testing Console Commands

`--kind console` enables `\SprykerTest\Zed\Console\Helper\ConsoleHelper` in a new suite; an existing suite needs it in `modules.enabled`.

**Test**:
```php
$command = new MyConsoleCommand();
$commandTester = $this->tester->getConsoleTester($command);
$commandTester->execute([
    MyConsoleCommand::ARGUMENT_FOO => 'value',
    '--' . MyConsoleCommand::OPTION_BAR => 'value',
]);

$this->assertSame(MyConsoleCommand::CODE_SUCCESS, $commandTester->getStatusCode());
$this->assertStringContainsString('Expected output', $commandTester->getDisplay());
```

## Key Test Helpers

**Enable in codeception.yml** `modules.enabled`:

**Testify helpers** (Shared):
- `ConfigHelper` - Mock configs: `$this->tester->getModuleConfig()`, `mockConfigMethod()`
- `DependencyHelper` - Mock dependencies: `$this->tester->setDependency()`
- `LocatorHelper` - Access modules: `$this->tester->getLocator()->module()->facade()`
- `DataCleanupHelper` - Auto cleanup test data

**P&S helpers** (Zed):
- `PublishAndSynchronizeHelper` - `assertEntityIsPublished()`, `assertEntityIsSynchronizedToStorage()`
- `EventBehaviorHelper` - `triggerRuntimeEvents()`
- `QueueHelper` - `assertMessagesConsumedFromEventQueue()`, `cleanupInMemoryQueue()`
- `StorageHelper` - `assertStorageHasKey()`, `cleanupInMemoryStorage()`
- `SearchHelper` - `assertSearchHasKey()`, `cleanupInMemorySearch()`

**Business/Communication** (Zed):
- `BusinessHelper` - Mock facade: `$this->tester->mockFacadeMethod()`
- `CommunicationHelper` - Mock communication layer
- `ConsoleHelper` - Test console commands: `$this->tester->getConsoleTester()`

**Database**:
- `TransactionHelper` - Wrap tests in transactions, auto rollback

## P&S Testing (Storage/Search)

**Enable helpers**: PublishAndSynchronizeHelper, EventBehaviorHelper, QueueHelper, StorageHelper, SearchHelper (`--kind publish` enables them in a new suite)

**Test flow**:
```php
// Save entity
$entity = $this->tester->haveEntity();
$this->tester->assertEntityIsPublished('event.name', 'publish.queue');
$this->tester->assertEntityIsSynchronizedToStorage('sync.queue');
$this->tester->assertStorageHasKey('storage:key');

// Update entity
$this->tester->updateEntity($entity);
$this->tester->assertEntityIsPublished('event.name', 'publish.queue');
$this->tester->assertEntityIsUpdatedInStorage('sync.queue');

// Delete entity
$this->tester->deleteEntity($entity);
$this->tester->assertEntityIsPublished('event.name', 'publish.queue');
$this->tester->assertEntityIsRemovedFromStorage('sync.queue');
$this->tester->assertStorageNotHasKey('storage:key');
```

**Troubleshooting**: Add `@disableTransaction` if `PropelException` about transactions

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

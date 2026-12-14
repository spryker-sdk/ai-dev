# Test kinds — conditional sections

Read only the section of the test kind or case you write.

## Data cleanup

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

## Communication layer plugin tests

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

## Custom project namespace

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

## Testing console commands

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

## P&S testing (storage/search)

**P&S helpers** (Zed):
- `PublishAndSynchronizeHelper` - `assertEntityIsPublished()`, `assertEntityIsSynchronizedToStorage()`
- `EventBehaviorHelper` - `triggerRuntimeEvents()`
- `QueueHelper` - `assertMessagesConsumedFromEventQueue()`, `cleanupInMemoryQueue()`
- `StorageHelper` - `assertStorageHasKey()`, `cleanupInMemoryStorage()`
- `SearchHelper` - `assertSearchHasKey()`, `cleanupInMemorySearch()`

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

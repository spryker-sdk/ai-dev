# Static analysis ownership — what no test asserts

PHPStan, Code Sniffer and Architecture Sniffer check every analyzed file on every change. A property that one of them enforces needs no test. Find the property in the lookup table. If a tool owns it, drop the assertion and test behavior instead.

## When a guarantee holds

A rule replaces a test only when all of these are true. Check them against the project's `phpstan.neon`, `phpcs.xml`, `phpmd.xml` and CI pipeline:

- The tool runs in CI and a violation fails the build.
- The file under test is inside the path the tool analyzes.
- The rule is not dropped from the configuration, not matched by an `ignoreErrors` entry, and not covered by a baseline.
- For Architecture Sniffer, the rule's priority is less than or equal to the `--minimumpriority` of the pipeline. A rule with priority 4 does not run with `--minimumpriority 2`.

If one condition fails or you cannot verify it, keep the test and say why.

The demo shops run these commands:

| Tool | Command | What it analyzes |
|---|---|---|
| PHPStan | `vendor/bin/phpstan analyze -l 6 -c phpstan.neon src/` | `src/`, without `src/Generated` and `src/Orm`. Not `tests/`. |
| Code Sniffer | `vendor/bin/console code:sniff:style` | `src/`, `config/` and `tests/`, with the `Spryker` and `SprykerStrict` rulesets from `phpcs.xml`. |
| Architecture Sniffer, project ruleset | `vendor/bin/phpmd src/ text phpmd.xml --minimumpriority 4` | `src/`, without the paths excluded in `phpmd.xml`. Default exclusions: `Persistence/Propel`, `Presentation`, `Generated`, `Orm`, every `*DataImport*` module. |
| Architecture Sniffer, core ruleset | `vendor/bin/phpmd src/ text vendor/spryker/architecture-sniffer/src/ruleset.xml --minimumpriority 2` | `src/`. Many of its rules match the `Spryker` namespace only, so for project code rely on the project ruleset. |

## Lookup table

`AS` is Architecture Sniffer with the priority of the rule in the project ruleset. `CS` is Code Sniffer.

### Types and references

| Property | Owner |
|---|---|
| A referenced class, function or constant exists; a method called on `$this` exists | PHPStan level 0 |
| A method exists on every expression; PHPDoc types are valid | PHPStan level 2 |
| A magic method or property exists on a class with `__call()` or `__get()` | PHPStan level 1 |
| A call passes the right number of arguments | PHPStan level 0 |
| A variable is defined before it is read | PHPStan levels 0 and 1; AS `UndefinedVariable` (1) |
| A method returns its declared type; a property gets only values of its type | PHPStan level 3 |
| No dead code: unreachable branch, always-false `instanceof`, code after `return` | PHPStan level 4 |
| Arguments match the declared parameter types | PHPStan level 5 |
| A parameter, return value or property declares its type | PHPStan level 6; CS `SprykerStrict.TypeHints.ParameterTypeHint`, `ReturnTypeHint`, `PropertyTypeHint` (native types where PHP supports one) |
| An overriding method declares a native return type when the parent documents one | AS `ExternalMethodExtensionReturnTypeRule` (3) |
| A class declares `@method` for `getFactory()`, `getFacade()`, `getClient()`, `getConfig()`, `getQueryContainer()` | PHPStan `DynamicMethodMissingPhpDocAnnotationRule` (`spryker-sdk/phpstan-spryker`); CS `Spryker.MethodAnnotation.*` |
| A file declares `strict_types=1` | CS `SlevomatCodingStandard.TypeHints.DeclareStrictTypes` |

The PHPStan extension resolves the return types of these getters from `@method`. The checks of levels 3 and 5 therefore also cover the calls from a facade to its factory and from a factory to its dependencies.

### Layers and access

| Property | Owner |
|---|---|
| Yves code imports no Zed class, and Zed code imports no Yves class | CS `Spryker.Namespaces.SprykerNoCrossNamespace`; AS `LayerAccessRule` (2) |
| No call from Yves to Zed or Glue; from Client to Zed, Glue or Yves; from Shared or Service to Zed, Client, Yves or Glue; from Zed to Yves or Glue | AS `LayerAccessRule` (2) |
| No call from Glue to Yves, Zed Persistence, Zed Presentation or Zed ORM classes | AS `LayerAccessRule` (2) |
| No call from Zed Business or Communication to Zed Presentation; from Zed Persistence to Zed Business, Communication, Presentation or to Client | AS `LayerAccessRule` (2) |
| A Storage or Search client makes no Zed request | AS `UnusedZedRequestInSearchAndStorageRule` (1) |
| The kernel resolves facades, factories, repositories, entity managers and query containers; no `new` | AS `InstanceResolvingRule` (1) |
| The locator and `getInstance()` singletons occur only in a dependency provider | AS `LocatorInDependencyProviderOnlyRule` (2), `SingletonInstanceInDependencyProviderOnlyRule` (2) |

### Facades, plugins, controllers

| Property | Owner |
|---|---|
| A facade method only delegates: no logic, at most one factory call, no properties, no created objects | AS `FacadeNoLogicRule`, `FacadeSingleFactoryCallRule`, `FacadeRule` (2) |
| A facade has only public methods | AS `AllMethodsPublicInFacadeRule` (2) |
| A facade implements the interface with its name and the `Interface` suffix | AS `FacadeInterfaceRule` (4) |
| A facade or plugin method accepts no entity transfer | AS `FacadeArgumentsNotAllowedUseEntityTransferRule`, `PluginArgumentsNotAllowedUseEntityTransferRule` (2) |
| A plugin class ends in `Plugin`, its interface in `PluginInterface` | AS `PluginSuffixRule`, `PluginInterfaceSuffixRule` (3) |
| Every public method of a Zed controller ends in `Action` | AS `CommunicationControllerRule` (3) |
| Project code does not use the bridge pattern | AS `ProjectNoBridgeRule` (3) |

### Factories

| Property | Owner |
|---|---|
| A `create*()` method has exactly one `new`, a `get*()` method has none | AS `FactoryCreateContainOneNewRule`, `FactoryGetContainNoNewRule` (3); CS `Spryker.Factory.CreateVsGetMethods` |
| A factory has only `get*()` and `create*()` methods, without loops | AS `FactoryOnlyGetAndCreateRule`, `FactoryNoLoopsRule` (3) |
| A factory has no business logic | AS `FactoryNoLogicRule` (4) |

### Persistence

| Property | Owner |
|---|---|
| A repository does not save, update or delete | AS `RepositoryReadOnlyRule` (2) |
| No ORM entity is created in Zed Communication | AS `OrmNewEntityNotInCommunicationRule` (2) |
| An ORM query or entity does not call Zed Business | AS `OrmAccessRule` (2) |
| In Zed Persistence, only a repository, entity manager or query container uses ORM queries | AS `RestrictedOrmQueryAccessInZedPersistenceRule` (4) |

### Module shape, naming, language use

| Property | Owner |
|---|---|
| A `*Constants` file is in Shared, is an interface and has no methods | AS `ModuleConstantsPathRule`, `ModuleConstantsTypeRule`, `ModuleConstantsNoMethodAllowedRule` (4) |
| A module name has no disallowed word | AS `DisallowedModuleNameRule` (2) |
| A class name matches its filename; names use camel case | CS `Spryker.Classes.ClassFileName`; AS `CamelCase*` |
| A class stays below the maximum of public methods (10 by default) | AS `TooManyPublicMethodsRule` (2) |
| Methods and classes stay below the complexity thresholds | AS `CyclomaticComplexity`, `NPathComplexity`, `ExcessiveClassComplexity`, `ExcessiveParameterList` (3) |
| No `eval`, superglobal or debugging function such as `var_dump()` | AS `EvalExpression`, `Superglobals`, `DevelopmentCodeFragment` (2); CS `Squiz.PHP.Eval`, `SlevomatCodingStandard.Variables.DisallowSuperGlobalVariable` |
| No function that is missing from the minimum PHP version | CS `Spryker.Internal.SprykerDisallowFunctions` (`phpVersion` in `phpcs.xml`) |
| No deprecated PHP function, no error silenced with `@` | CS `Generic.PHP.DeprecatedFunctions`, `Generic.PHP.NoSilencedErrors` |
| No empty `catch` block | AS `EmptyCatchBlock` (3) |
| No unused private method, private property, local variable or parameter | AS `UnusedPrivateMethod`, `UnusedPrivateField`, `UnusedLocalVariable` (4); CS `SlevomatCodingStandard.Variables.UnusedVariable`, `SlevomatCodingStandard.Functions.UnusedParameter` |
| Formatting: indentation, spacing, import order, array syntax | CS as a whole (PSR-2, PSR-12 and the `spryker/code-sniffer` additions) |

`Spryker.Factory.OneNewPerMethod` and `Spryker.Internal.SprykerFacade` apply to the `Spryker` namespace only. They do not analyze project code.

### Rules for the tests themselves

| Rule | What it enforces |
|---|---|
| CS `Spryker.Testing.AssertPrimitives` | `assertTrue()`, `assertFalse()` and `assertNull()` instead of `assertSame()` with a primitive |
| CS `Spryker.Testing.ExpectException` | No `assert*()` call after `expectException()`, where it never runs |
| CS `Spryker.Testing.Mock` | A method that returns a mock declares the mocked class in its return annotation |

The `static-validation` skill skips test files by default. Pass `--include-tests` to run these rules on changed tests.

## What always needs a test

Static analysis proves the shape of the code, never what the code computes. Keep or write a test for:

- **Values.** PHPStan proves that a method returns a `CartTransfer`, not that the total is right.
- **Behavior on `null`.** PHPStan reports a call on a value that can be `null` from level 8, not at level 6.
- **Union types.** PHPStan reports a method that only some members of the union have from level 7.
- **Wiring.** No tool proves that the dependency provider returns the plugin the feature needs, or that plugins run in the right order.
- **Configuration.** The value that a config method returns, and the value an environment sets.
- **The database.** What a query returns, whether a filter matches the right rows, whether a schema change keeps existing data readable.
- **Anything that is not PHP.** Twig, JavaScript, YAML, schema XML and transfer XML. `propel:schema:validate` and `transfer:validate` prove that the XML is well formed, not that the definitions are right.
- **Excluded paths.** Code that a tool excludes, such as `*DataImport*` modules or `Presentation` for Architecture Sniffer.

## Review the assertions of an existing test

1. Read the test and list its assertions.
2. For each assertion, find the property in the lookup table. An assertion on a value, a branch or wiring has no owner, also when it uses a typed object.
3. For each owned property, check the conditions in *When a guarantee holds* against this project.
4. Report two lists with `file:line`: assertions to remove, each with the tool and rule, and assertions to keep, each with the reason.
5. Remove assertions only when the user asked for the change. Remove a test method only when no assertion is left.

## Keep the guarantee

A new `ignoreErrors` entry, baseline entry or `<exclude>` element ends the guarantee of that rule, and a test must then prove the property. Fix the violation instead of ignoring it.

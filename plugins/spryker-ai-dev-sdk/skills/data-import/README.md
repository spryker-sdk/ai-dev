# data-import

Scaffold a **complete Spryker CSV data importer for a new entity** — the entity module (schema +
transfer) plus a `{Module}DataImport` module with its config, DataSet interface, step pipeline, business
factory, facade, plugin, registration, YAML entry, and a sample CSV.

A working Spryker import is not one class — it's a fixed constellation of nine pieces that must agree on
one import-type string and one set of CSV column keys. Miss the plugin registration or the `data/import`
YAML entry and the importer exists but never runs. This skill writes the full set with one generator (`scripts/data-import.php`) from the table's Propel
schema.

## When it triggers

"Create a data import", "implement an importer for entity X", "update/fix the data import", "I need to
import this CSV into a new table" — anything that creates, updates, fixes, or implements a Spryker data
import.

## Flow schema

```mermaid
flowchart TD
    A(["Entity + module name given<br/>e.g. 'picker' → Picker<br/>schema.php, then data-import.php"]) --> M1

    subgraph M1["Module {MODULE_NAME} — Zed"]
        B["1 · Database schema<br/>table, columns,<br/>timestampable behavior"]
        B --> C["2 · Transfer objects<br/>Shared layer transfer.xml"]
    end

    M1 --> M2

    subgraph M2["Module {MODULE_NAME}DataImport — Zed"]
        D["1 · {Module}DataImportConfig<br/>extends DataImportConfig<br/>IMPORT_TYPE_{ENTITY} constant +<br/>get{Entity}DataImporterConfiguration"]
        D --> E["2 · {Entity}DataSetInterface<br/>CSV column key constants"]
        E --> F["3 · Business step pipeline<br/>RequiredFieldValidatorStep →<br/>WriterStep (upsert via Propel query)"]
        F --> FK{"Foreign keys<br/>needed?"}
        FK -- "yes" --> FKS["Add {Reference}To{Id}Step<br/>resolver steps<br/>with internal ID cache"]
        FK -- "no" --> G
        FKS --> G["4 · {Module}DataImportBusinessFactory<br/>wires CSV importer +<br/>transaction-aware step broker"]
        G --> H["5 · Facade + FacadeInterface<br/>import{Entity}s(?DataImporterConfigurationTransfer)<br/>: DataImporterReportTransfer"]
        H --> I["6 · {Entity}DataImportPlugin<br/>implements DataImportPluginInterface<br/>getImportType + import"]
        I --> J["7 · Register in<br/>DataImportDependencyProvider<br/>::getDataImporterPlugins"]
        J --> K["8 · Add entry to data/import/*.yml<br/>data_entity + source"]
        K --> L["9 · Sample CSV — headers match<br/>DataSetInterface constants"]
    end

    M2 --> N(["Code written only —<br/>NO propel:install,<br/>NO transfer:generate"])

    classDef step fill:#1f6feb,stroke:#0b3d91,color:#fff;
    classDef decision fill:#f0ad4e,stroke:#8a6d3b,color:#000;
    classDef terminal fill:#2ea043,stroke:#176f2c,color:#fff;
    class B,C,D,E,F,FKS,G,H,I,J,K,L step;
    class FK decision;
    class A,N terminal;
```

## The nine pieces

| # | Piece | Role |
|---|---|---|
| 1 | `{Module}DataImportConfig` | Extends `DataImportConfig`; declares `IMPORT_TYPE_{ENTITY_UPPER}` and returns the `DataImporterConfigurationTransfer`. |
| 2 | `{Entity}DataSetInterface` | The CSV column-key constants — the single contract between the CSV file and the steps. |
| 3 | Step pipeline | `{Entity}RequiredFieldValidatorStep` (validates required fields) → `{Entity}WriterStep` (reads the DataSet, upserts via the Propel query, saves). Foreign keys add `{Reference}To{Id}Step` resolvers with an internal ID cache. |
| 4 | `{Module}DataImportBusinessFactory` | Extends `DataImportBusinessFactory`; `get{Entity}DataImport()` wires the CSV importer plus a transaction-aware step broker holding every step. |
| 5 | Facade + interface | `import{Entity}s(?DataImporterConfigurationTransfer $c = null): DataImporterReportTransfer`. |
| 6 | `{Entity}DataImportPlugin` | In `Communication/Plugin`, implements `DataImportPluginInterface`: `getImportType()` returns the constant, `import()` delegates to the facade. |
| 7 | Registration | Added to `DataImportDependencyProvider::getDataImporterPlugins()` — without this the importer never runs. |
| 8 | YAML entry | `- data_entity: {import-type}` + `source: data/import/common/common/{entity}.csv` in the relevant `data/import/*.yml`. |
| 9 | Sample CSV | Headers matching the `DataSetInterface` constants exactly. |

## Conventions baked in

- **Spryker best practices, native PHP types, no extra DocBlocks.**
- **Works on the current branch** — no branching.
- **Writes code only.** It deliberately does **not** run `propel:install` or `transfer:generate`;
  refreshing the system afterwards is the caller's step (see `spryker-refresher`).
- **Upsert, not insert.** The writer step upserts through the Propel query so re-running an import is
  idempotent.
- **Transaction-aware broker.** The step broker wraps the pipeline so a partial import doesn't leave
  half-written rows.
- **The project's PHP version.** The generated code runs on PHP 7.4 and newer. Class constants are typed
  from PHP 8.3; before 8.3 they carry a `@var` doc block. A project older than PHP 7.4 stops the run.

## Files

| File | Role |
|---|---|
| [`SKILL.md`](SKILL.md) | The skill — the schema and generator commands with a `picker` example, the P&S boundary and the row-delta verification rule. |
| `scripts/data-import.php` | The module generator: reads the table from its schema file, writes the nine pieces and the transfer from `templates/module/`, registers the plugin, adds the yml entry, writes the CSV header. Refuses to overwrite a module file without `--force`. |
| `templates/module/` | One `.tpl` per generated file (config, DataSet, validator, lookup and writer steps, factory, facade, interface, plugin, transfer). |
| Tests (in the repository, not shipped): `tests/plugins/spryker-ai-dev-sdk/skills/data-import/scripts/` | Tests on a fixture project: each generated PHP file passes `php -l`, the transfer parses, the registration and yml edits, refusals. `tests/bin/php74-data-import.test.php`: the output for a PHP 7.4 project passes `bin/php74-check.php`; the version sources and the refusal of PHP 7.3. |

## Packaging note

This skill ships in the `spryker-ai-dev-sdk` plugin under `vendor/spryker-sdk/ai-dev/…`, which is
Composer-managed — `composer update spryker-sdk/ai-dev` may overwrite it. The durable home for edits
is the plugin's own repository (`github.com/spryker-sdk/ai-dev`).

---
name: data-import
description: "Creates or fixes a Spryker data import module for an entity: DataImport steps, plugin, registration, yml entry, sample CSV. Use when an entity needs a new or changed importer."
---

# Data Import Generator

Boundary: this skill writes importer code. For filling, reshaping or reducing existing import CSVs use `project-data`.

**Locations.** `<IMPORT>` is `<skill-dir>/scripts/data-import.php` and `<SCHEMA>` is `<skill-dir>/../propel-schema/scripts/schema.php`, where `<skill-dir>` is the path reported as `Base directory for this skill:` when this skill loaded. Substitute them inline as literal paths; never set a shell variable and never `cd`. Run them from the project root. `--help` gives the flags, the output and the exit codes (0 written, 1 refused or a hand edit left, 2 could not run). Each writes only inside the project, its detail to `.ai-dev/data-import/data-import.md` or `.ai-dev/propel-schema/schema.md`, and runs no console command.

## Build the importer for an entity

1. **The table.** An entity with no table gets its schema from the `propel-schema` generator, with the timestampable behavior (column spec and flags: `php <SCHEMA> --help`):
   ```bash
   php <SCHEMA> --module Picker --table pyz_picker --column 'picker_key:VARCHAR(64):required' \
     --column 'first_name:VARCHAR(255):required' --column rating:INTEGER --column fk_company:INTEGER:required \
     --fk fk_company=spy_company.id_company --unique picker_key --behavior timestampable
   ```
2. **The module.** The generator reads the table from its schema file and writes `{Module}DataImport` from `templates/module/`:
   ```bash
   php <IMPORT> --module Picker --table pyz_picker --lookup fk_company=key --yml data/import/common/minimal.yml
   ```
   It writes the config (`IMPORT_TYPE_{ENTITY}`, `get{Entity}DataImporterConfiguration()`), the DataSet interface, the required-field validator step, one `{Ref}{Column}ToId{Ref}Step` per `--lookup` (with an id cache), the writer step (upsert by `--key`, default the table's single-column unique constraint), the business factory (CSV importer and transaction-aware step broker), the facade and its interface (`import{Entity}s()`), the plugin, the entity transfer, the registration in `DataImportDependencyProvider::getDataImporterPlugins()`, the entry in the `--yml` file and the CSV file with its header row. A foreign key without `--lookup` is read from the CSV as an id. An existing module file stops the run (`--force` replaces the files of `{Module}DataImport` only). The script never replaces an existing transfer file or CSV, also with `--force`: it keeps them and reports the transfer properties or the CSV header row to add by hand.
3. **The yml file and the rows.** `--yml` names the import config the entity belongs to; without it the script prints the entry to add. Add the rows to `data/import/common/common/{entity}.csv`.

The generated code runs on the project's PHP version (7.4 and newer; the output names the version and its source). Match the syntax of hand edits to that version: no PHP 8 syntax on a PHP 7.4 project. Hand edits to the generated files use native PHP types and add no extra DocBlocks. Use the current branch. Do not run `propel:install` or `transfer:generate` — write code only.

## Scope boundary: this skill does NOT own propagation (Publish & Synchronize)

This skill builds the import path — CSV → validator/writer steps → database rows. **How those rows
reach search or key-value storage is a separate, deliberate design decision that belongs to the
feature's solution design** (the `spryker-customization` skill's §P&S section: is propagation needed
at all, which single mechanism, what transaction boundary). Never wire a publish into an
after-import hook as a side effect of building the import — that decision was made outside any
review once, and it shipped a synchronous publish that bypassed the queue while the declared event
behavior had no subscriber.

## Verification rule: a success message is not evidence of a write

The importer's console report (*"Successful, N imported DataSets"*) is **not** acceptable evidence —
a real run printed exactly that with zero rows written. Verify every import by the **row delta**:
state the expected count, then `SELECT COUNT(*)` on the target table before/after (through the DB,
not through the importer). A write path is proven by reading the written state through a different
mechanism than the one that wrote it.

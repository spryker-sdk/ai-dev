---
name: propel-schema
description: "Creates, updates or reviews Propel schema XML for Spryker modules: tables, columns, keys, indexes, behaviors, naming. Use for any change to a schema.xml file of a Spryker module."
---

# Propel Schema Generator

Create Propel schema definitions following Spryker conventions.

## Naming Conventions

- **Table prefix**: `spy_` for core/feature modules, `pyz_` for project-level modules
- **Primary key**: `id_{table_name}` — INTEGER, autoIncrement, required
- **Foreign key columns**: `fk_{referenced_table}` — INTEGER
- **Sequence**: `<id-method-parameter value="{table_name}_pk_seq"/>`
- **Foreign key names**: `{table}-fk_{column}`
- **Index names**: `{table}-{column}`
- **Unique constraint names**: `{table}-unique-{column}`
- **Column names**: snake_case only

## Column Types

| Use Case            | Type         |
|---------------------|--------------|
| IDs, counters       | INTEGER      |
| Short strings       | VARCHAR      |
| Long text / JSON    | LONGVARCHAR  |
| Flag                | BOOLEAN      |
| Fixed options       | ENUM         |
| UUID                | VARCHAR size="36" |
| Timestamps          | TIMESTAMP    |
| Date only           | DATE         |
| Decimal             | DECIMAL      |

## Behaviors

- `timestampable` — adds `created_at`, `updated_at`
- `uuid` — auto-generates UUID; requires `<parameter name="key_columns" value="id_{table}"/>`
- `event` — triggers sync events; requires `<parameter name="{table}_all" column="*"/>`
- `synchronization` — syncs data to Redis/Elasticsearch

## Architecture Rules

- Primary keys MUST be INTEGER with `id_{table_name}` pattern
- Every foreign key column MUST have a matching `<foreign-key>` element
- Every foreign key column SHOULD have an `<index>` element for performance
- Use `onDelete="CASCADE"` on foreign keys only when child rows should be deleted with parent
- Table and column names MUST be snake_case
- Always add `idMethod="native"` and `<id-method-parameter>` on tables with primary keys
- Only add indexes and behaviors that are explicitly requested or clearly needed

## Create a table

**Locations.** `<SCHEMA>` is `<skill-dir>/scripts/schema.php`, where `<skill-dir>` is the path reported as `Base directory for this skill:` when this skill loaded. Substitute it inline as a literal path; never set a shell variable and never `cd`. Run it from the project root. `php <SCHEMA> --help` gives the column spec, the flags, the output and the exit codes (0 written, 1 refused, 2 could not run). It writes the schema file, and its detail to `.ai-dev/propel-schema/schema.md`; it runs no console command.

Write a new table with the generator. It renders `templates/schema.xml.tpl` and `templates/table.xml.tpl` with the conventions above: the primary key, the sequence and `idMethod="native"`, a `<foreign-key>` and an `<index>` for each `--fk`, the unique and index names, and the parameters of the `uuid` and `event` behaviors. Quote a column spec that has parentheses.

```bash
php <SCHEMA> --module CompanyCatalog --table pyz_company_catalog \
  --column fk_company:INTEGER:required --column 'name:VARCHAR(255):required' \
  --column is_active:BOOLEAN:required:default=false \
  --fk fk_company=spy_company.id_company --behavior timestampable
```

- The file is `src/<Ns>/Zed/<Module>/Persistence/Propel/Schema/<table>.schema.xml` (`<Ns>` is the first project namespace). An existing file is kept: `--append` adds the table to it, `--force` replaces it with a file that holds only this table. The script refuses `--force` when the file holds another table: change an existing table of that file by hand.
- Many-to-many: add the junction table to the parent's file with `--append --file <the parent's schema file>`, both `--fk` (`:cascade` on the side whose rows go with the parent) and `--unique fk_a,fk_b`.
- The `synchronization` behavior, other behaviors and changes to an existing table are hand edits that follow the same conventions; the XML header of a new file is `templates/schema.xml.tpl`.
- PHP code that uses the generated Propel classes matches the syntax to the project's PHP version (composer.json `config.platform.php`, else `require.php`).

<?php

/**
 * The module generator of the data-import skill: writes the {Module}DataImport module for one table
 * (config, DataSet interface, validator, lookup and writer steps, business factory, facade, plugin), the
 * entity transfer, the plugin registration in DataImportDependencyProvider, the data/import/*.yml entry and
 * the CSV header file. It reads the columns, keys and foreign keys from the table's Propel schema file, so
 * the schema file comes first (propel-schema skill).
 *
 * Usage (from the project root):
 *   php data-import.php --module <Module> --table <table> [--entity <Entity>] [--key <column>]
 *                       [--lookup <fk_column>=<column>[@<OrmModule>]]... [--yml <file>] [--type <import-type>]
 *                       [--schema <file>] [--namespace <Ns>] [--force]
 *
 * The script writes only inside the project, and its detail to .ai-dev/data-import/data-import.md. It
 * refuses to overwrite an existing module file unless --force is given. It never replaces an existing
 * transfer file or CSV, also with --force. The registration and the yml entry are added only when absent.
 * It runs no console command. The generated code runs on the project's PHP version (7.4 and newer): typed
 * class constants only from PHP 8.3.
 *
 * Exit codes: 0 everything written; 1 refused (a file exists) or an edit left for a hand edit; 2 the script
 * could not run (usage, no schema for the table, no composer.json in the working folder, a PHP version
 * older than 7.4).
 */

declare(strict_types=1);

const DI_DETAIL = '.ai-dev/data-import/data-import.md';
const DI_TEMPLATES = __DIR__ . '/../templates/module';
const DI_CSV_DIR = 'data/import/common/common';
const DI_INT_TYPES = ['INTEGER', 'BIGINT', 'SMALLINT', 'TINYINT'];
const DI_MAX_LINES = 12;
const DI_MIN_PHP = '7.4';
const DI_TYPED_CONSTANTS_PHP = '8.3';

const DI_HELP = <<<'HELP'
Usage (from the project root):
  php data-import.php --module <Module> --table <table> [--entity <Entity>] [--key <column>]
                      [--lookup <fk_column>=<column>[@<OrmModule>]]... [--yml <file>] [--type <import-type>]
                      [--schema <file>] [--namespace <Ns>] [--force]

Reads the table from its Propel schema file (--schema, else the src/*/Zed/*/Persistence/Propel/Schema/
*.schema.xml that defines it) and writes, for <Module>DataImport in src/<Ns>/Zed/:
  <Module>DataImportConfig                  IMPORT_TYPE_<ENTITY> = '<type>', get<Entity>DataImporterConfiguration()
  Business/DataSet/<Entity>DataSetInterface  one constant per CSV column
  Business/DataImport/<Entity>DataImportStep/
    <Entity>RequiredFieldValidatorStep       the required columns of the schema
    <Ref><Column>ToId<Ref>Step               one per --lookup, with an id cache
    <Entity>WriterStep                       upsert by --key through the Propel query
  Business/<Module>DataImportBusinessFactory get<Entity>DataImport(): CSV importer + transaction-aware broker
  Business/<Module>DataImportFacade(+Interface) import<Entity>s()
  Communication/Plugin/<Entity>DataImportPlugin
and src/<Ns>/Shared/<Module>/Transfer/<module>.transfer.xml, data/import/common/common/<entity>.csv (the
header row), the plugin in getDataImporterPlugins() of DataImportDependencyProvider (the project
namespace's file when it defines the method, else Pyz's), and with --yml the entry
  - data_entity: <type>
    source: data/import/common/common/<entity>.csv
after the last data_entity entry of that file.

  --entity   the entity name in class names (default: <Module>)
  --key      the column the writer upserts by (default: the table's single-column unique constraint)
  --lookup   fk_company=key: the CSV carries company_key, a step resolves it to fk_company through the
             referenced table's key column; @Company names the ORM module when the referenced table's
             schema is not in src/ or vendor/. A foreign key column without --lookup is read from the CSV.
  --type     the import type (default: the entity in kebab-case)
  <Ns>       --namespace, else the first entry of KernelConstants::PROJECT_NAMESPACES, else Pyz

An existing module file stops the run before any write (--force replaces the files of <Module>DataImport).
The script never replaces an existing transfer file or CSV, also with --force: it keeps them and names the
transfer properties or the CSV header row to add by hand. Each written PHP file is checked with the PHP
tokenizer. A new CSV gets the header row only: the rows are yours.

The PHP version of the project: composer.json config.platform.php, else the lowest version that
require.php allows, else the lowest spryker/php image of the deploy*.yml files. From PHP 8.3 the class
constants are typed; before 8.3 they are untyped with a @var doc block. The rest of the code runs on
PHP 7.4 and newer. An older version stops the run (exit 2); no version found gives the PHP 7.4 form.

Output: at most 12 lines; the detail goes to .ai-dev/data-import/data-import.md.

Exit codes: 0 everything written; 1 refused or an edit left for a hand edit; 2 the script could not run.

HELP;

// --- helpers ---------------------------------------------------------------------------------------

function di_fail(string $message): int
{
    fwrite(STDERR, $message . "\n");

    return 2;
}

function di_project_namespace(string $root): string
{
    $source = @file_get_contents($root . '/config/Shared/config_default.php');
    if (is_string($source) && preg_match('/KernelConstants::PROJECT_NAMESPACES\]\s*=\s*(?:\[|array\()\s*[\'"]([A-Za-z][A-Za-z0-9]*)[\'"]/', $source, $m) === 1) {
        return $m[1];
    }

    return 'Pyz';
}

/** The lowest major.minor version that a composer version constraint allows, or null. */
function di_constraint_lowest(string $constraint): ?string
{
    $lowest = null;
    foreach (preg_split('/\s*\|\|?\s*/', $constraint) ?: [] as $alternative) {
        $lowerBounds = (string) preg_replace('/(?:<=?|!=)\s*[0-9.*x]+/', '', $alternative);
        if (preg_match('/(\d+)(?:\.(\d+))?/', $lowerBounds, $m) !== 1) {
            continue;
        }
        $version = $m[1] . '.' . ($m[2] ?? '0');
        if ($lowest === null || version_compare($version, $lowest, '<')) {
            $lowest = $version;
        }
    }

    return $lowest;
}

/**
 * The PHP version the generated code runs on: composer.json config.platform.php, else the lowest version
 * that require.php allows, else the lowest spryker/php image of the deploy*.yml files.
 *
 * @return array{version: ?string, source: string}
 */
function di_php_version(string $root): array
{
    $composer = json_decode((string) @file_get_contents($root . '/composer.json'), true);
    $platform = is_array($composer) ? ($composer['config']['platform']['php'] ?? null) : null;
    if (is_string($platform) && preg_match('/^(\d+)\.(\d+)/', $platform, $m) === 1) {
        return ['version' => "{$m[1]}.{$m[2]}", 'source' => "composer.json config.platform.php {$platform}"];
    }
    $require = is_array($composer) ? ($composer['require']['php'] ?? null) : null;
    $lowest = is_string($require) ? di_constraint_lowest($require) : null;
    if ($lowest !== null) {
        return ['version' => $lowest, 'source' => "composer.json require.php {$require}"];
    }
    $found = ['version' => null, 'source' => 'no version found in composer.json or deploy*.yml'];
    foreach (glob($root . '/deploy*.yml') ?: [] as $file) {
        preg_match_all('#spryker/php:(\d+)\.(\d+)#', (string) file_get_contents($file), $images, PREG_SET_ORDER);
        foreach ($images as $image) {
            $version = "{$image[1]}.{$image[2]}";
            if ($found['version'] === null || version_compare($version, $found['version'], '<')) {
                $found = ['version' => $version, 'source' => basename($file) . " image spryker/php:{$version}"];
            }
        }
    }

    return $found;
}

function di_camel(string $snake): string
{
    return str_replace(' ', '', ucwords(str_replace(['_', '-'], ' ', $snake)));
}

function di_upper(string $camelOrSnake): string
{
    return strtoupper((string) preg_replace('/(?<=[a-z0-9])(?=[A-Z])/', '_', $camelOrSnake));
}

function di_kebab(string $camel): string
{
    return strtolower((string) preg_replace('/(?<=[a-z0-9])(?=[A-Z])/', '-', $camel));
}

function di_plural(string $word): string
{
    if (preg_match('/[^aeiou]y$/i', $word) === 1) {
        return substr($word, 0, -1) . 'ies';
    }
    if (preg_match('/(s|x|z|ch|sh)$/i', $word) === 1) {
        return $word . 'es';
    }

    return $word . 's';
}

function di_render(string $template, array $values): string
{
    return strtr((string) file_get_contents(DI_TEMPLATES . '/' . $template), $values);
}

/** Sort the use block after the namespace line: a namespace separator sorts before any letter. */
function di_sort_uses(string $code): string
{
    return (string) preg_replace_callback('/(?:^use [^;\n]+;\n)+/m', static function (array $m): string {
        $lines = array_values(array_unique(array_filter(explode("\n", $m[0]))));
        usort($lines, static fn (string $a, string $b): int => strcmp(strtolower(str_replace('\\', ' ', $a)), strtolower(str_replace('\\', ' ', $b))));

        return implode("\n", $lines) . "\n";
    }, $code, 1);
}

function di_parses(string $code): bool
{
    try {
        PhpToken::tokenize($code, TOKEN_PARSE);

        return true;
    } catch (ParseError) {
        return false;
    }
}

/** @return list<string> project-relative schema files of src/ and vendor/ */
function di_schema_files(string $root, bool $withVendor): array
{
    $files = glob($root . '/src/*/Zed/*/Persistence/Propel/Schema/*.schema.xml') ?: [];
    if ($withVendor) {
        $files = array_merge($files, glob($root . '/vendor/*/*/src/*/Zed/*/Persistence/Propel/Schema/*.schema.xml') ?: []);
    }

    return array_map(static fn (string $p): string => substr($p, strlen($root) + 1), $files);
}

/**
 * Read one table of a schema file.
 *
 * @return array{file: string, ormNamespace: string, phpName: string, columns: array<string, array{type: string, required: bool, primary: bool}>, fks: array<string, array{table: string, foreign: string}>, uniques: list<list<string>>}|null
 */
function di_read_table(string $root, string $file, string $table): ?array
{
    $previous = libxml_use_internal_errors(true);
    $doc = new DOMDocument();
    $ok = $doc->load($root . '/' . $file);
    libxml_clear_errors();
    libxml_use_internal_errors($previous);
    if (!$ok || $doc->documentElement === null) {
        return null;
    }
    foreach ($doc->documentElement->childNodes as $node) {
        if (!$node instanceof DOMElement || $node->localName !== 'table' || $node->getAttribute('name') !== $table) {
            continue;
        }
        $info = [
            'file' => $file,
            'ormNamespace' => $doc->documentElement->getAttribute('namespace'),
            'phpName' => $node->getAttribute('phpName') !== '' ? $node->getAttribute('phpName') : di_camel($table),
            'columns' => [],
            'fks' => [],
            'uniques' => [],
        ];
        foreach ($node->childNodes as $child) {
            if (!$child instanceof DOMElement) {
                continue;
            }
            if ($child->localName === 'column') {
                $info['columns'][$child->getAttribute('name')] = [
                    'type' => strtoupper($child->getAttribute('type')),
                    'required' => $child->getAttribute('required') === 'true',
                    'primary' => $child->getAttribute('primaryKey') === 'true',
                ];
            } elseif ($child->localName === 'foreign-key') {
                foreach ($child->getElementsByTagName('reference') as $reference) {
                    $info['fks'][$reference->getAttribute('local')] = ['table' => $child->getAttribute('foreignTable'), 'foreign' => $reference->getAttribute('foreign')];
                }
            } elseif ($child->localName === 'unique') {
                $list = [];
                foreach ($child->getElementsByTagName('unique-column') as $uc) {
                    $list[] = $uc->getAttribute('name');
                }
                $info['uniques'][] = $list;
            }
        }

        return $info;
    }

    return null;
}

/** @return array{file: string, ormNamespace: string, phpName: string, columns: array, fks: array, uniques: list<list<string>>}|null */
function di_find_table(string $root, string $table, bool $withVendor): ?array
{
    foreach (di_schema_files($root, $withVendor) as $file) {
        if (!str_contains((string) file_get_contents($root . '/' . $file), 'name="' . $table . '"')) {
            continue;
        }
        $info = di_read_table($root, $file, $table);
        if ($info !== null && $info['columns'] !== []) {
            return $info;
        }
    }

    return null;
}

/**
 * Add the plugin to getDataImporterPlugins(). Returns the new source, or an error text.
 *
 * @return array{source: ?string, error: ?string, already: bool}
 */
function di_register(string $source, string $fqcn): array
{
    $short = substr($fqcn, (int) strrpos($fqcn, '\\') + 1);
    if (preg_match('/new\s+\\\\' . preg_quote($fqcn, '/') . '\s*\(/', $source) === 1) {
        return ['source' => $source, 'error' => null, 'already' => true];
    }
    $imported = preg_match('/^use\s+\\\\?' . preg_quote($fqcn, '/') . '(?:\s+as\s+(\w+))?\s*;/m', $source, $um) === 1;
    $alias = $imported && isset($um[1]) && $um[1] !== '' ? $um[1] : $short;
    if ($imported && preg_match('/new\s+' . preg_quote($alias, '/') . '\s*\(/', $source) === 1) {
        return ['source' => $source, 'error' => null, 'already' => true];
    }
    if (!$imported && preg_match('/^use\s+[^;]*\\\\' . preg_quote($short, '/') . '\s*;/m', $source) === 1) {
        return ['source' => null, 'error' => "another class named {$short} is imported", 'already' => false];
    }
    if (preg_match('/function\s+getDataImporterPlugins\s*\([^)]*\)[^{]*\{/', $source, $fm, PREG_OFFSET_CAPTURE) !== 1) {
        return ['source' => null, 'error' => 'no getDataImporterPlugins() method', 'already' => false];
    }
    $open = (int) $fm[0][1] + strlen($fm[0][0]);
    $depth = 1;
    $end = null;
    for ($i = $open, $n = strlen($source); $i < $n; $i++) {
        if ($source[$i] === '{') {
            $depth++;
        } elseif ($source[$i] === '}' && --$depth === 0) {
            $end = $i;
            break;
        }
    }
    $body = $end === null ? '' : substr($source, $open, $end - $open);
    if ($end === null || preg_match('/return\s*\[/', $body, $rm, PREG_OFFSET_CAPTURE) !== 1 || preg_match('/^([ \t]*)\];/m', $body, $cm, PREG_OFFSET_CAPTURE, (int) $rm[0][1]) !== 1) {
        return ['source' => null, 'error' => 'getDataImporterPlugins() does not "return [ … ];"', 'already' => false];
    }
    preg_match('/\n([ \t]+)new\s/', substr($body, (int) $rm[0][1], (int) $cm[0][1] - (int) $rm[0][1]), $im);
    $indent = $im[1] ?? $cm[1][0] . '    ';
    $at = $open + (int) $cm[0][1];
    $source = substr($source, 0, $at) . "{$indent}new {$short}(),\n" . substr($source, $at);
    // The use line, at its sorted place in the use block before the class.
    $classPos = preg_match('/^(?:final\s+|abstract\s+)?class\s/m', $source, $km, PREG_OFFSET_CAPTURE) === 1 ? (int) $km[0][1] : strlen($source);
    preg_match_all('/^use\s+([^;\s]+)[^;]*;\n/m', substr($source, 0, $classPos), $uses, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
    if ($uses === []) {
        return ['source' => null, 'error' => 'no use statement block before the class', 'already' => false];
    }
    $key = static fn (string $name): string => strtolower(str_replace('\\', ' ', ltrim($name, '\\')));
    $insertAt = null;
    foreach ($uses as $use) {
        if ($key($use[1][0]) > $key($fqcn)) {
            $insertAt = (int) $use[0][1];
            break;
        }
    }
    if ($insertAt === null) {
        $last = end($uses);
        $insertAt = (int) $last[0][1] + strlen($last[0][0]);
    }
    $source = substr($source, 0, $insertAt) . "use {$fqcn};\n" . substr($source, $insertAt);
    if (!di_parses($source)) {
        return ['source' => null, 'error' => 'the edited file would not parse', 'already' => false];
    }

    return ['source' => $source, 'error' => null, 'already' => false];
}

/**
 * Append the import entry after the last data_entity entry. Returns the new text, or an error text.
 *
 * @return array{text: ?string, error: ?string, already: bool}
 */
function di_yml_entry(string $text, string $type, string $source): array
{
    if (preg_match('/^\s*-\s*data_entity\s*:\s*' . preg_quote($type, '/') . '\s*$/m', $text) === 1) {
        return ['text' => $text, 'error' => null, 'already' => true];
    }
    if (preg_match_all('/^([ \t]*)-([ \t]*)data_entity\s*:.*$/m', $text, $entries, PREG_SET_ORDER | PREG_OFFSET_CAPTURE) === 0) {
        return ['text' => null, 'error' => 'no "- data_entity:" entry to align with', 'already' => false];
    }
    $last = end($entries);
    $indent = $last[1][0];
    $itemIndent = $indent . ' ' . $last[2][0];
    // The entry's block ends at the next line that is not indented deeper than the dash.
    $pos = (int) $last[0][1] + strlen($last[0][0]);
    $lines = preg_split('/(?<=\n)/', substr($text, $pos)) ?: [];
    $consumed = 0;
    $first = true;
    $sourceKey = 'source: ';
    foreach ($lines as $line) {
        if ($first) {
            $consumed += strlen($line);
            $first = false;
            continue;
        }
        if (trim($line) === '' || strlen($line) - strlen(ltrim($line, " \t")) <= strlen($indent)) {
            break;
        }
        if (preg_match('/^\s*source(\s*):/', $line, $sk) === 1) {
            $sourceKey = 'source' . $sk[1] . ': ';
        }
        $consumed += strlen($line);
    }
    $at = $pos + $consumed;
    $prefix = substr($text, 0, $at);
    if (!str_ends_with($prefix, "\n")) {
        $prefix .= "\n";
    }
    $entry = "{$indent}-{$last[2][0]}data_entity: {$type}\n{$itemIndent}{$sourceKey}{$source}\n";

    return ['text' => $prefix . $entry . substr($text, $at), 'error' => null, 'already' => false];
}

/**
 * @param list<string> $lines
 */
function di_finish(string $root, array $lines, array $detail, int $exit): int
{
    @mkdir(dirname($root . '/' . DI_DETAIL), 0777, true);
    file_put_contents($root . '/' . DI_DETAIL, '# data-import — ' . date('Y-m-d H:i:s') . "\n\n" . implode("\n", array_map(static fn (string $l): string => "- {$l}", array_merge($lines, $detail))) . "\n");
    if (count($lines) > DI_MAX_LINES - 1) {
        $more = count($lines) - (DI_MAX_LINES - 2);
        $lines = array_slice($lines, 0, DI_MAX_LINES - 2);
        $lines[] = "… {$more} more line(s) in " . DI_DETAIL;
    }
    echo implode("\n", $lines) . "\ndetail: " . DI_DETAIL . "\n";

    return $exit;
}

// --- generation ------------------------------------------------------------------------------------

/**
 * @return array{files: array<string, string>, shared: array<string, string>, properties: list<string>, entity: string, notes: list<string>, plugin: string, csv: string, type: string}|string
 */
function di_build(string $root, array $o): array|string
{
    $table = di_find_table($root, $o['table'], false);
    if ($o['schema'] !== null) {
        $table = is_file($root . '/' . $o['schema']) ? di_read_table($root, $o['schema'], $o['table']) : null;
    }
    if ($table === null) {
        return "No schema defines table {$o['table']}" . ($o['schema'] !== null ? " in {$o['schema']}" : ' under src/*/Zed/*/Persistence/Propel/Schema/') . ': write the schema first (propel-schema skill).';
    }
    $ns = $o['namespace'];
    $module = $o['module'] . 'DataImport';
    $entity = $o['entity'] ?? $o['module'];
    $upper = di_upper($entity);
    $type = $o['type'] ?? di_kebab($entity);
    $csvName = strtolower(di_upper($entity)) . '.csv';
    $csv = DI_CSV_DIR . '/' . $csvName;
    $set = "{$entity}DataSetInterface";

    // Lookups: fk column => CSV column, referenced table and its ORM classes.
    $lookups = [];
    foreach ($o['lookups'] as $spec) {
        if (preg_match('/^([a-z][a-z0-9_]*)=([a-z][a-z0-9_]*)(?:@([A-Z][A-Za-z0-9]*))?$/', $spec, $m) !== 1) {
            return "--lookup '{$spec}' is not <fk_column>=<column>[@<OrmModule>]";
        }
        if (!isset($table['fks'][$m[1]])) {
            return "--lookup {$m[1]}: {$o['table']} has no foreign key on {$m[1]} in {$table['file']}";
        }
        $refTable = $table['fks'][$m[1]]['table'];
        $refId = $table['fks'][$m[1]]['foreign'];
        if (isset($m[3]) && $m[3] !== '') {
            $refOrm = "Orm\\Zed\\{$m[3]}\\Persistence";
            $refPhp = di_camel($refTable);
        } else {
            $ref = di_find_table($root, $refTable, true);
            if ($ref === null) {
                return "--lookup {$m[1]}: no schema for {$refTable} in src/ or vendor/ — add @<OrmModule>, e.g. {$spec}@" . di_camel((string) preg_replace('/^(spy|pyz)_/', '', $refTable));
            }
            $refOrm = $ref['ormNamespace'];
            $refPhp = $ref['phpName'];
        }
        $refBase = (string) preg_replace('/^(spy|pyz)_/', '', $refTable);
        $csvColumn = "{$refBase}_{$m[2]}";
        $lookups[$m[1]] = [
            'csv' => $csvColumn,
            'column' => $m[2],
            'table' => $refTable,
            'id' => $refId,
            'query' => "{$refPhp}Query",
            'queryFqcn' => "{$refOrm}\\{$refPhp}Query",
            'map' => "{$refPhp}TableMap",
            'mapFqcn' => "{$refOrm}\\Map\\{$refPhp}TableMap",
            'step' => di_camel($refBase) . di_camel($m[2]) . 'To' . di_camel($refId) . 'Step',
        ];
    }

    // Columns of the CSV and of the writer.
    $constants = [];
    $required = [];
    $setters = [];
    $helpers = [];
    $properties = [];
    foreach ($table['columns'] as $name => $column) {
        $property = lcfirst(di_camel($name));
        $properties[] = '        <property name="' . $property . '" type="' . (in_array($column['type'], DI_INT_TYPES, true) ? 'int' : ($column['type'] === 'BOOLEAN' ? 'bool' : (in_array($column['type'], ['FLOAT', 'DOUBLE'], true) ? 'float' : 'string'))) . '"/>';
        if ($column['primary']) {
            continue;
        }
        $const = di_upper($name);
        $constants[$const] = $name;
        if (isset($lookups[$name])) {
            $constants[di_upper($lookups[$name]['csv'])] = $lookups[$name]['csv'];
            if ($column['required']) {
                $required[] = di_upper($lookups[$name]['csv']);
            }
        } elseif ($column['required']) {
            $required[] = $const;
        }
        $kind = in_array($column['type'], DI_INT_TYPES, true) ? 'int' : ($column['type'] === 'BOOLEAN' ? 'bool' : 'string');
        $helpers[$kind] = true;
        $setters[$name] = '            ->set' . di_camel($name) . '($this->' . $kind . "Value(\$dataSet, {$set}::{$const}))";
    }
    if (preg_match('/<behavior\s+name="timestampable"/', (string) file_get_contents($root . '/' . $table['file'])) === 1) {
        $properties[] = '        <property name="createdAt" type="string"/>';
        $properties[] = '        <property name="updatedAt" type="string"/>';
    }
    $key = $o['key'];
    if ($key === null) {
        $single = array_values(array_filter($table['uniques'], static fn (array $u): bool => count($u) === 1 && $u[0] !== 'uuid'));
        if ($single === []) {
            return "{$o['table']} has no single-column unique constraint: give --key <column> (the column the writer upserts by)";
        }
        $key = $single[0][0];
    }
    if (!isset($setters[$key])) {
        return "--key {$key}: no such non-primary column in {$o['table']}";
    }
    $keyKind = in_array($table['columns'][$key]['type'], DI_INT_TYPES, true) ? 'int' : ($table['columns'][$key]['type'] === 'BOOLEAN' ? 'bool' : 'string');
    $keySetter = $setters[$key];
    unset($setters[$key]);
    if ($setters === []) {
        $setters[$key] = $keySetter;
    }

    $helperCode = '';
    $helperBodies = [
        'string' => "    protected function stringValue(DataSetInterface \$dataSet, string \$key): ?string\n    {\n        \$value = \$dataSet[\$key] ?? null;\n\n        return \$value === null || trim((string)\$value) === '' ? null : trim((string)\$value);\n    }\n",
        'int' => "    protected function intValue(DataSetInterface \$dataSet, string \$key): ?int\n    {\n        \$value = \$dataSet[\$key] ?? null;\n\n        return \$value === null || trim((string)\$value) === '' ? null : (int)\$value;\n    }\n",
        'bool' => "    protected function boolValue(DataSetInterface \$dataSet, string \$key): ?bool\n    {\n        \$value = \$dataSet[\$key] ?? null;\n\n        return \$value === null || trim((string)\$value) === '' ? null : filter_var(\$value, FILTER_VALIDATE_BOOLEAN);\n    }\n",
    ];
    $helpers[$keyKind] = true;
    foreach (['string', 'int', 'bool'] as $kind) {
        if (isset($helpers[$kind])) {
            $helperCode .= "\n" . $helperBodies[$kind];
        }
    }

    $base = "src/{$ns}/Zed/{$module}";
    $stepDir = "{$base}/Business/DataImport/{$entity}DataImportStep";
    $stepNs = "{$ns}\\Zed\\{$module}\\Business\\DataImport\\{$entity}DataImportStep";
    $common = [
        '{{NS}}' => $ns, '{{MODULE}}' => $module, '{{ENTITY}}' => $entity, '{{ENTITY_UPPER}}' => $upper,
        '{{TYPE}}' => $type, '{{CSV}}' => "common/common/{$csvName}", '{{PLURAL}}' => di_plural($entity), '{{TABLE}}' => $o['table'],
        // Typed class constants from PHP 8.3; before, the type goes into a @var doc block.
        '{{CONST_STRING}}' => $o['typedConstants'] ? 'string ' : '', '{{CONST_ARRAY}}' => $o['typedConstants'] ? 'array ' : '',
        '{{CONST_STRING_DOC}}' => $o['typedConstants'] ? '' : "/**\n     * @var string\n     */\n    ",
    ];
    $files = [];
    $files["{$base}/{$module}Config.php"] = di_render('Config.php.tpl', $common);
    $files["{$base}/Business/DataSet/{$set}.php"] = di_render('DataSetInterface.php.tpl', $common + [
        '{{CONSTANTS}}' => implode($o['typedConstants'] ? "\n" : "\n\n", array_map(static fn (string $c, string $v): string => "    {$common['{{CONST_STRING_DOC}}']}public const {$common['{{CONST_STRING}}']}{$c} = '{$v}';", array_keys($constants), $constants)),
    ]);
    $files["{$stepDir}/{$entity}RequiredFieldValidatorStep.php"] = di_render('RequiredFieldValidatorStep.php.tpl', $common + [
        '{{REQUIRED}}' => implode("\n", array_map(static fn (string $c): string => "        {$set}::{$c},", $required)),
    ]);
    $stepUses = "use {$stepNs}\\{$entity}RequiredFieldValidatorStep;\n";
    $stepAdds = ["            ->addStep(\$this->create{$entity}RequiredFieldValidatorStep())"];
    $stepMethods = "\n    public function create{$entity}RequiredFieldValidatorStep(): DataImportStepInterface\n    {\n        return new {$entity}RequiredFieldValidatorStep();\n    }\n";
    foreach ($lookups as $fk => $l) {
        $files["{$stepDir}/{$l['step']}.php"] = di_render('LookupStep.php.tpl', $common + [
            '{{STEP}}' => $l['step'], '{{REF_QUERY_FQCN}}' => $l['queryFqcn'], '{{REF_MAP_FQCN}}' => $l['mapFqcn'],
            '{{REF_QUERY}}' => $l['query'], '{{REF_MAP}}' => $l['map'], '{{REF_ID_COL}}' => 'COL_' . di_upper($l['id']),
            '{{LOOKUP_CONST}}' => di_upper($l['csv']), '{{FK_CONST}}' => di_upper($fk), '{{LOOKUP_PHPNAME}}' => di_camel($l['column']),
            '{{LOOKUP_COLUMN}}' => $l['column'], '{{REF_TABLE}}' => $l['table'],
        ]);
        $stepUses .= "use {$stepNs}\\{$l['step']};\n";
        $stepAdds[] = "            ->addStep(\$this->create{$l['step']}())";
        $stepMethods .= "\n    public function create{$l['step']}(): DataImportStepInterface\n    {\n        return new {$l['step']}();\n    }\n";
    }
    $files["{$stepDir}/{$entity}WriterStep.php"] = di_render('WriterStep.php.tpl', $common + [
        '{{QUERY_FQCN}}' => "{$table['ormNamespace']}\\{$table['phpName']}Query", '{{QUERY}}' => "{$table['phpName']}Query",
        '{{KEY_PHPNAME}}' => di_camel($key), '{{KEY_VALUE}}' => "\$this->{$keyKind}Value(\$dataSet, {$set}::" . di_upper($key) . ')',
        '{{SETTERS}}' => implode("\n", $setters), '{{HELPERS}}' => $helperCode,
    ]);
    $stepUses .= "use {$stepNs}\\{$entity}WriterStep;\n";
    $stepAdds[] = "            ->addStep(\$this->create{$entity}WriterStep())";
    $stepMethods .= "\n    public function create{$entity}WriterStep(): DataImportStepInterface\n    {\n        return new {$entity}WriterStep();\n    }\n";
    $files["{$base}/Business/{$module}BusinessFactory.php"] = di_render('BusinessFactory.php.tpl', $common + [
        '{{STEP_USES}}' => $stepUses, '{{STEP_ADDS}}' => implode("\n", $stepAdds), '{{STEP_METHODS}}' => $stepMethods,
    ]);
    $files["{$base}/Business/{$module}FacadeInterface.php"] = di_render('FacadeInterface.php.tpl', $common);
    $files["{$base}/Business/{$module}Facade.php"] = di_render('Facade.php.tpl', $common);
    $files["{$base}/Communication/Plugin/{$entity}DataImportPlugin.php"] = di_render('DataImportPlugin.php.tpl', $common);
    foreach ($files as $path => $code) {
        $files[$path] = di_sort_uses($code);
    }
    // Files outside the module: written only when absent, never replaced.
    $header = array_values(array_diff(array_values($constants), array_keys($lookups)));
    $shared = [
        "src/{$ns}/Shared/{$o['module']}/Transfer/" . strtolower(di_upper($o['module'])) . '.transfer.xml' => di_render('transfer.xml.tpl', $common + ['{{PROPERTIES}}' => implode("\n", $properties)]),
        $csv => implode(',', $header) . "\n",
    ];

    $notes = ["schema: {$table['file']} ({$table['phpName']}), upsert key {$key}"];
    foreach ($table['fks'] as $fk => $ref) {
        if (!isset($lookups[$fk])) {
            $notes[] = "foreign key {$fk} → {$ref['table']}: no --lookup, the CSV carries the id";
        }
    }

    return ['files' => $files, 'shared' => $shared, 'properties' => $properties, 'entity' => $entity, 'notes' => $notes, 'plugin' => "{$ns}\\Zed\\{$module}\\Communication\\Plugin\\{$entity}DataImportPlugin", 'csv' => $csv, 'type' => $type];
}

// --- main ------------------------------------------------------------------------------------------

/**
 * @param list<string> $argv
 */
function di_main(array $argv): int
{
    $args = array_slice($argv, 1);
    if ($args === [] || array_intersect($args, ['--help', '-h', 'help']) !== []) {
        echo DI_HELP;

        return $args === [] ? 2 : 0;
    }
    $o = ['module' => null, 'table' => null, 'entity' => null, 'key' => null, 'yml' => null, 'type' => null, 'schema' => null, 'namespace' => null, 'force' => false, 'lookups' => []];
    $values = ['--module' => 'module', '--table' => 'table', '--entity' => 'entity', '--key' => 'key', '--yml' => 'yml', '--type' => 'type', '--schema' => 'schema', '--namespace' => 'namespace'];
    for ($i = 0, $n = count($args); $i < $n; $i++) {
        $arg = $args[$i];
        if ($arg === '--lookup' && isset($args[$i + 1])) {
            $o['lookups'][] = $args[++$i];
        } elseif (isset($values[$arg]) && isset($args[$i + 1])) {
            $o[$values[$arg]] = $args[++$i];
        } elseif ($arg === '--force') {
            $o['force'] = true;
        } else {
            return di_fail("Unknown or incomplete argument {$arg}. Run: php data-import.php --help");
        }
    }
    $root = (string) realpath((string) getcwd());
    if (!is_file($root . '/composer.json')) {
        return di_fail("No composer.json in {$root}: run from the project root.");
    }
    foreach (['module', 'entity', 'namespace'] as $name) {
        if ($o[$name] !== null && preg_match('/^[A-Z][A-Za-z0-9]*$/', $o[$name]) !== 1) {
            return di_fail("--{$name} {$o[$name]} is not CamelCase.");
        }
    }
    if ($o['module'] === null || $o['table'] === null) {
        return di_fail('--module <Module> and --table <table> are required.');
    }
    if ($o['type'] !== null && preg_match('/^[a-z0-9][a-z0-9-]*$/', $o['type']) !== 1) {
        return di_fail("--type {$o['type']} is not kebab-case.");
    }
    if ($o['yml'] !== null && !is_file($root . '/' . $o['yml'])) {
        return di_fail("--yml {$o['yml']}: no such file.");
    }
    $o['namespace'] ??= di_project_namespace($root);
    $php = di_php_version($root);
    if ($php['version'] !== null && version_compare($php['version'], DI_MIN_PHP, '<')) {
        return di_fail("PHP {$php['version']} ({$php['source']}): the generated module needs PHP 7.4 or newer (typed properties). Nothing is written. Write the module by hand for PHP {$php['version']}, or raise the project's PHP version first.");
    }
    $o['typedConstants'] = $php['version'] !== null && version_compare($php['version'], DI_TYPED_CONSTANTS_PHP, '>=');
    $build = di_build($root, $o);
    if (is_string($build)) {
        return di_fail($build);
    }
    $existing = array_values(array_filter(array_keys($build['files']), static fn (string $p): bool => is_file($root . '/' . $p)));
    if ($existing !== [] && !$o['force']) {
        return di_finish($root, ['refused: ' . count($existing) . " module file(s) exist (first: {$existing[0]}) — nothing written; --force replaces the files of {$o['module']}DataImport"], array_map(static fn (string $p): string => "exists: {$p}", $existing), 1);
    }
    foreach ($build['files'] as $path => $code) {
        if (str_ends_with($path, '.php') && !di_parses($code)) {
            return di_finish($root, ["refused: the generated {$path} does not parse — nothing written"], [], 2);
        }
    }
    // The transfer file and the CSV can hold other transfers and rows: an existing one is kept, also with --force.
    $kept = [];
    foreach ($build['shared'] as $path => $code) {
        if (is_file($root . '/' . $path)) {
            $kept[$path] = (string) file_get_contents($root . '/' . $path);
        } else {
            $build['files'][$path] = $code;
        }
    }
    foreach ($build['files'] as $path => $code) {
        @mkdir(dirname($root . '/' . $path), 0777, true);
        file_put_contents($root . '/' . $path, $code);
    }
    $exit = 0;
    $lines = [
        'module: ' . count($build['files']) . " file(s) written for {$o['module']}DataImport (" . ($existing === [] ? 'new' : count($existing) . ' replaced with --force') . "), import type {$build['type']}",
        ($php['version'] === null ? "php: {$php['source']}" : "php: {$php['version']} from {$php['source']}") . ' — ' . ($o['typedConstants'] ? 'typed class constants' : 'class constants with a @var doc block, the PHP 7.4 form'),
        ...$build['notes'],
    ];
    $detail = [];
    foreach ($kept as $path => $text) {
        if ($path === $build['csv']) {
            continue;
        }
        $defined = str_contains($text, '<transfer name="' . $build['entity'] . '"');
        $missing = array_values(array_filter(array_map('trim', $build['properties']), static fn (string $p): bool => !$defined || !str_contains($text, $p)));
        if ($missing === []) {
            $lines[] = "transfer: {$path} kept, it defines {$build['entity']} already";
        } else {
            $lines[] = "transfer: {$path} exists and is kept — add the {$build['entity']} transfer properties by hand (listed in the detail file)";
            $detail[] = "add to {$path}, in <transfer name=\"{$build['entity']}\">: " . implode(' ', $missing);
            $exit = 1;
        }
    }

    // Registration.
    $providers = [];
    foreach ([$o['namespace'], 'Pyz'] as $candidate) {
        $file = "src/{$candidate}/Zed/DataImport/DataImportDependencyProvider.php";
        if (is_file($root . '/' . $file) && str_contains((string) file_get_contents($root . '/' . $file), 'getDataImporterPlugins')) {
            $providers[] = $file;
        }
    }
    if ($providers === []) {
        $lines[] = 'registration: no DataImportDependencyProvider with getDataImporterPlugins() in src/' . $o['namespace'] . ' or src/Pyz — register ' . $build['plugin'] . ' by hand';
        $exit = 1;
    } else {
        $result = di_register((string) file_get_contents($root . '/' . $providers[0]), $build['plugin']);
        if ($result['error'] !== null) {
            $lines[] = "registration: {$providers[0]}: {$result['error']} — register the plugin by hand";
            $exit = 1;
        } elseif ($result['already']) {
            $lines[] = "registration: already in {$providers[0]}";
        } else {
            file_put_contents($root . '/' . $providers[0], (string) $result['source']);
            $lines[] = "registration: added to getDataImporterPlugins() in {$providers[0]}";
        }
    }

    // The yml entry.
    if ($o['yml'] === null) {
        $lines[] = "yml: no --yml — add \"- data_entity: {$build['type']}\" with source {$build['csv']} to the relevant data/import/*.yml";
        $exit = 1;
    } else {
        $result = di_yml_entry((string) file_get_contents($root . '/' . $o['yml']), $build['type'], $build['csv']);
        if ($result['error'] !== null) {
            $lines[] = "yml: {$o['yml']}: {$result['error']} — add the entry by hand";
            $exit = 1;
        } elseif ($result['already']) {
            $lines[] = "yml: {$o['yml']} already has data_entity {$build['type']}";
        } else {
            file_put_contents($root . '/' . $o['yml'], (string) $result['text']);
            $lines[] = "yml: entry added to {$o['yml']}";
        }
    }
    $header = rtrim($build['shared'][$build['csv']], "\n");
    if (!isset($kept[$build['csv']])) {
        $lines[] = "csv: {$build['csv']} has the header row only — add the rows";
    } elseif (rtrim((string) strtok($kept[$build['csv']], "\n"), "\r") === $header) {
        $lines[] = "csv: {$build['csv']} kept, its header row matches";
    } else {
        $lines[] = "csv: {$build['csv']} exists and is kept — its header row must be: {$header}";
        $exit = 1;
    }

    return di_finish($root, $lines, array_merge($detail, array_map(static fn (string $p): string => "written: {$p}", array_keys($build['files'])), array_map(static fn (string $p): string => "kept: {$p}", array_keys($kept))), $exit);
}

if (realpath($argv[0] ?? '') === __FILE__) {
    exit(di_main($argv));
}

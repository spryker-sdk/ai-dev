<?php

/**
 * The schema generator of the propel-schema skill: writes one table of a Spryker Propel schema file from
 * the skill's templates (templates/schema.xml.tpl, templates/table.xml.tpl), with the skill's naming
 * conventions applied (primary key, sequence, foreign key, index and unique names).
 *
 * Usage (from the project root):
 *   php schema.php --module <Module> --table <table> --column <spec>... [--fk <column>=<table>.<column>[:cascade]]...
 *                  [--unique <column>[,<column>]]... [--index <column>]... [--behavior timestampable|uuid|event]...
 *                  [--namespace <Ns>] [--file <path>] [--append] [--force]
 *
 * The script writes only inside the project: the schema file, and its detail to .ai-dev/propel-schema/schema.md.
 * It refuses to overwrite an existing schema file unless --force is given, and also with --force when the
 * file holds another table; --append adds the table to an existing file. It runs no console command.
 *
 * Exit codes: 0 written; 1 refused (the file exists, the file holds another table, the table is already in
 * the file); 2 the script could not run (usage, an invalid name or column spec, no composer.json in the
 * working folder).
 */

declare(strict_types=1);

const PS_DETAIL = '.ai-dev/propel-schema/schema.md';
const PS_TEMPLATES = __DIR__ . '/../templates';
const PS_TYPES = ['INTEGER', 'BIGINT', 'SMALLINT', 'TINYINT', 'VARCHAR', 'CHAR', 'LONGVARCHAR', 'CLOB', 'BLOB', 'BOOLEAN', 'ENUM', 'TIMESTAMP', 'DATE', 'TIME', 'DECIMAL', 'FLOAT', 'DOUBLE'];
const PS_SIZED = ['VARCHAR', 'CHAR'];
const PS_BEHAVIORS = ['timestampable', 'uuid', 'event'];
const PS_MAX_LINES = 12;

const PS_HELP = <<<'HELP'
Usage (from the project root):
  php schema.php --module <Module> --table <table> --column <spec> [--column <spec>]...
                 [--fk <column>=<table>.<column>[:cascade]]... [--unique <column>[,<column>]]...
                 [--index <column>]... [--behavior timestampable|uuid|event]...
                 [--namespace <Ns>] [--file <path>] [--append] [--force]

Column spec: <name>:<TYPE>[(<args>)][:required][:default=<value>]
  TYPE  INTEGER BIGINT SMALLINT TINYINT VARCHAR CHAR LONGVARCHAR CLOB BLOB BOOLEAN ENUM TIMESTAMP DATE
        TIME DECIMAL FLOAT DOUBLE. VARCHAR and CHAR need a size: VARCHAR(64). DECIMAL(10,2) sets size and
        scale. ENUM(new,paid) sets the value set.
  e.g.  --column 'name:VARCHAR(128):required' --column is_active:BOOLEAN:required:default=false
        (quote a spec with parentheses: the shell reads them otherwise)

The script adds, by the skill's conventions:
  - the primary key id_<table without spy_/pyz_> (INTEGER, autoIncrement, required) and the sequence
    <table>_pk_seq, with idMethod="native";
  - for each --fk: <foreign-key name="<table>-<column>"> and an <index name="<table>-<column>">; the
    column must be declared with --column;
  - --unique a,b: <unique name="<table>-unique-a-b">; --index c: <index name="<table>-c">;
  - --behavior uuid: the uuid column (VARCHAR 36) and its unique constraint when absent, and the
    key_columns parameter; --behavior event: the <table>_all parameter.

File: --file, else src/<Ns>/Zed/<Module>/Persistence/Propel/Schema/<table>.schema.xml. <Ns>: --namespace,
else the first entry of KernelConstants::PROJECT_NAMESPACES in config/Shared/config_default.php, else Pyz.
An existing file is kept: --append adds the table before </database> (refused when the table is already
there); --force replaces the file with a file that holds only this table. --force is refused when the
file holds another table: change an existing table of that file by hand. The written XML is parsed before
the script reports success.

Output: at most 12 lines; the detail goes to .ai-dev/propel-schema/schema.md.

Exit codes: 0 written; 1 refused (the file exists, the table is already in it); 2 the script could not run.

HELP;

// --- helpers ---------------------------------------------------------------------------------------

function ps_fail(string $message): int
{
    fwrite(STDERR, $message . "\n");

    return 2;
}

/** The first entry of KernelConstants::PROJECT_NAMESPACES, else Pyz. */
function ps_project_namespace(string $root): string
{
    $source = @file_get_contents($root . '/config/Shared/config_default.php');
    if (is_string($source) && preg_match('/KernelConstants::PROJECT_NAMESPACES\]\s*=\s*(?:\[|array\()\s*[\'"]([A-Za-z][A-Za-z0-9]*)[\'"]/', $source, $m) === 1) {
        return $m[1];
    }

    return 'Pyz';
}

function ps_render(string $template, array $values): string
{
    return strtr((string) file_get_contents(PS_TEMPLATES . '/' . $template), $values);
}

function ps_attr(string $value): string
{
    return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
}

/** id_<table>, with the spy_ or pyz_ prefix taken off. */
function ps_primary_key(string $table): string
{
    return 'id_' . (preg_replace('/^(spy|pyz)_/', '', $table) ?? $table);
}

/**
 * @return array{name: string, type: string, size: ?string, scale: ?string, values: ?string, required: bool, default: ?string}|string
 */
function ps_parse_column(string $spec): array|string
{
    if (preg_match('/^([^:]+):([A-Za-z]+)(?:\(([^)]*)\))?((?::[^:]+)*)$/', $spec, $m) !== 1) {
        return "column spec '{$spec}' is not <name>:<TYPE>[(<args>)][:required][:default=<value>]";
    }
    [$name, $type, $args, $flags] = [$m[1], strtoupper($m[2]), $m[3] ?? '', $m[4] ?? ''];
    if (preg_match('/^[a-z][a-z0-9_]*$/', $name) !== 1) {
        return "column name '{$name}' is not snake_case";
    }
    if (!in_array($type, PS_TYPES, true)) {
        return "column {$name}: unknown type {$type}";
    }
    $column = ['name' => $name, 'type' => $type, 'size' => null, 'scale' => null, 'values' => null, 'required' => false, 'default' => null];
    if ($type === 'ENUM') {
        $values = array_values(array_filter(array_map('trim', explode(',', $args)), static fn (string $v): bool => $v !== ''));
        if ($values === []) {
            return "column {$name}: ENUM needs its values, e.g. ENUM(new,paid)";
        }
        $column['values'] = implode(', ', $values);
    } elseif ($type === 'DECIMAL' && $args !== '') {
        $parts = array_map('trim', explode(',', $args));
        if (!ctype_digit($parts[0]) || (isset($parts[1]) && !ctype_digit($parts[1]))) {
            return "column {$name}: DECIMAL({$args}) is not DECIMAL(<size>[,<scale>])";
        }
        $column['size'] = $parts[0];
        $column['scale'] = $parts[1] ?? null;
    } elseif ($args !== '') {
        if (!ctype_digit($args)) {
            return "column {$name}: size '{$args}' is not a number";
        }
        $column['size'] = $args;
    }
    if (in_array($type, PS_SIZED, true) && $column['size'] === null) {
        return "column {$name}: {$type} needs a size, e.g. {$type}(64)";
    }
    foreach (array_filter(explode(':', $flags)) as $flag) {
        if ($flag === 'required') {
            $column['required'] = true;
        } elseif (str_starts_with($flag, 'default=')) {
            $column['default'] = substr($flag, 8);
        } else {
            return "column {$name}: unknown flag '{$flag}'";
        }
    }

    return $column;
}

/** @param array{name: string, type: string, size: ?string, scale: ?string, values: ?string, required: bool, default: ?string} $c */
function ps_column_xml(array $c, bool $primary = false): string
{
    $xml = '        <column name="' . ps_attr($c['name']) . '" required="' . ($c['required'] ? 'true' : 'false') . '" type="' . $c['type'] . '"';
    if ($primary) {
        return $xml . ' autoIncrement="true" primaryKey="true"/>';
    }
    if ($c['size'] !== null) {
        $xml .= ' size="' . $c['size'] . '"';
    }
    if ($c['scale'] !== null) {
        $xml .= ' scale="' . $c['scale'] . '"';
    }
    if ($c['values'] !== null) {
        $xml .= ' valueSet="' . ps_attr($c['values']) . '"';
    }
    if ($c['default'] !== null) {
        $xml .= ' default="' . ps_attr($c['default']) . '"';
    }

    return $xml . '/>';
}

/**
 * Build the <table> element from the options. Returns the XML and a summary, or an error text.
 *
 * @param array{table: string, columns: list<string>, fks: list<string>, uniques: list<string>, indexes: list<string>, behaviors: list<string>} $o
 * @return array{xml: string, summary: list<string>}|string
 */
function ps_table(array $o): array|string
{
    $table = $o['table'];
    if (preg_match('/^[a-z][a-z0-9]*(_[a-z0-9]+)+$/', $table) !== 1) {
        return "table name '{$table}' is not snake_case with a prefix, e.g. pyz_company_catalog";
    }
    $pk = ps_primary_key($table);
    $columns = [$pk => ['name' => $pk, 'type' => 'INTEGER', 'size' => null, 'scale' => null, 'values' => null, 'required' => true, 'default' => null]];
    foreach ($o['columns'] as $spec) {
        $column = ps_parse_column($spec);
        if (is_string($column)) {
            return $column;
        }
        if (isset($columns[$column['name']])) {
            return "column {$column['name']} is declared twice" . ($column['name'] === $pk ? ' (the script adds the primary key)' : '');
        }
        $columns[$column['name']] = $column;
    }
    $behaviors = [];
    $uniques = [];
    $indexes = [];
    $fks = [];
    $added = [];
    foreach ($o['behaviors'] as $behavior) {
        if (!in_array($behavior, PS_BEHAVIORS, true)) {
            return "behavior '{$behavior}' is not one of " . implode(', ', PS_BEHAVIORS) . ' (synchronization and other behaviors are written by hand)';
        }
        $behaviors[$behavior] = true;
    }
    if (isset($behaviors['uuid']) && !isset($columns['uuid'])) {
        $columns['uuid'] = ['name' => 'uuid', 'type' => 'VARCHAR', 'size' => '36', 'scale' => null, 'values' => null, 'required' => false, 'default' => null];
        $added[] = 'uuid column (VARCHAR 36) for the uuid behavior';
    }
    foreach ($o['fks'] as $fk) {
        if (preg_match('/^([a-z][a-z0-9_]*)=([a-z][a-z0-9_]*)\.([a-z][a-z0-9_]*)(:cascade)?$/', $fk, $m) !== 1) {
            return "--fk '{$fk}' is not <column>=<table>.<column>[:cascade]";
        }
        if (!isset($columns[$m[1]])) {
            return "--fk {$m[1]}: declare the column with --column {$m[1]}:INTEGER[:required]";
        }
        $fks[$m[1]] = ['table' => $m[2], 'foreign' => $m[3], 'cascade' => ($m[4] ?? '') !== ''];
        $indexes[$m[1]] = [$m[1]];
    }
    foreach ($o['uniques'] as $unique) {
        $list = array_values(array_filter(array_map('trim', explode(',', $unique))));
        foreach ($list as $name) {
            if (!isset($columns[$name])) {
                return "--unique {$unique}: no column {$name}";
            }
        }
        $uniques[implode('-', $list)] = $list;
    }
    if (isset($behaviors['uuid']) && !isset($uniques['uuid'])) {
        $uniques['uuid'] = ['uuid'];
        $added[] = 'unique constraint on uuid';
    }
    foreach ($o['indexes'] as $index) {
        if (!isset($columns[$index])) {
            return "--index {$index}: no column {$index}";
        }
        $indexes[$index] = [$index];
    }

    $columnXml = implode("\n", array_map(static fn (array $c): string => ps_column_xml($c, $c['name'] === $pk), array_values($columns)));

    $behaviorXml = '';
    foreach (array_keys($behaviors) as $behavior) {
        $behaviorXml .= match ($behavior) {
            'timestampable' => "        <behavior name=\"timestampable\"/>\n",
            'uuid' => "        <behavior name=\"uuid\">\n            <parameter name=\"key_columns\" value=\"{$pk}\"/>\n        </behavior>\n",
            'event' => "        <behavior name=\"event\">\n            <parameter name=\"{$table}_all\" column=\"*\"/>\n        </behavior>\n",
        };
    }
    $fkXml = '';
    foreach ($fks as $local => $fk) {
        $fkXml .= "        <foreign-key name=\"{$table}-{$local}\" foreignTable=\"{$fk['table']}\"" . ($fk['cascade'] ? ' onDelete="CASCADE"' : '') . ">\n"
            . "            <reference local=\"{$local}\" foreign=\"{$fk['foreign']}\"/>\n        </foreign-key>\n";
    }
    $uniqueXml = '';
    foreach ($uniques as $key => $list) {
        $uniqueXml .= "        <unique name=\"{$table}-unique-{$key}\">\n";
        foreach ($list as $name) {
            $uniqueXml .= "            <unique-column name=\"{$name}\"/>\n";
        }
        $uniqueXml .= "        </unique>\n";
    }
    $indexXml = '';
    foreach ($indexes as $key => $list) {
        $indexXml .= "        <index name=\"{$table}-{$key}\">\n            <index-column name=\"{$list[0]}\"/>\n        </index>\n";
    }
    $section = static fn (string $xml): string => $xml === '' ? '' : $xml . "\n";
    $xml = ps_render('table.xml.tpl', [
        '{{TABLE}}' => $table,
        '{{COLUMNS}}' => $columnXml,
        '{{BEHAVIORS}}' => $section($behaviorXml),
        '{{FOREIGN_KEYS}}' => $section($fkXml),
        '{{UNIQUES}}' => $section($uniqueXml),
        '{{INDEXES}}' => $section($indexXml),
    ]);

    $summary = [
        "table {$table}: " . count($columns) . " column(s) (primary key {$pk}), " . count($fks) . ' foreign key(s), ' . count($uniques) . ' unique(s), ' . count($indexes) . ' index(es)'
            . ($behaviors === [] ? '' : ', behaviors: ' . implode(', ', array_keys($behaviors))),
    ];
    foreach ($added as $a) {
        $summary[] = "added: {$a}";
    }

    return ['xml' => $xml, 'summary' => $summary];
}

function ps_xml_parses(string $xml): bool
{
    $previous = libxml_use_internal_errors(true);
    $doc = new DOMDocument();
    $ok = $doc->loadXML($xml) !== false;
    libxml_clear_errors();
    libxml_use_internal_errors($previous);

    return $ok;
}

/**
 * @param list<string> $lines
 */
function ps_finish(string $root, array $lines, int $exit): int
{
    @mkdir(dirname($root . '/' . PS_DETAIL), 0777, true);
    file_put_contents($root . '/' . PS_DETAIL, '# propel-schema — ' . date('Y-m-d H:i:s') . "\n\n" . implode("\n", array_map(static fn (string $l): string => "- {$l}", $lines)) . "\n");
    if (count($lines) > PS_MAX_LINES - 1) {
        $more = count($lines) - (PS_MAX_LINES - 2);
        $lines = array_slice($lines, 0, PS_MAX_LINES - 2);
        $lines[] = "… {$more} more line(s) in " . PS_DETAIL;
    }
    echo implode("\n", $lines) . "\ndetail: " . PS_DETAIL . "\n";

    return $exit;
}

// --- main ------------------------------------------------------------------------------------------

/**
 * @param list<string> $argv
 */
function ps_main(array $argv): int
{
    $args = array_slice($argv, 1);
    if ($args === [] || array_intersect($args, ['--help', '-h', 'help']) !== []) {
        echo PS_HELP;

        return $args === [] ? 2 : 0;
    }
    $o = ['module' => null, 'table' => null, 'namespace' => null, 'file' => null, 'append' => false, 'force' => false, 'columns' => [], 'fks' => [], 'uniques' => [], 'indexes' => [], 'behaviors' => []];
    $lists = ['--column' => 'columns', '--fk' => 'fks', '--unique' => 'uniques', '--index' => 'indexes', '--behavior' => 'behaviors'];
    $values = ['--module' => 'module', '--table' => 'table', '--namespace' => 'namespace', '--file' => 'file'];
    for ($i = 0, $n = count($args); $i < $n; $i++) {
        $arg = $args[$i];
        if (isset($lists[$arg]) && isset($args[$i + 1])) {
            $o[$lists[$arg]][] = $args[++$i];
        } elseif (isset($values[$arg]) && isset($args[$i + 1])) {
            $o[$values[$arg]] = $args[++$i];
        } elseif ($arg === '--append' || $arg === '--force') {
            $o[substr($arg, 2)] = true;
        } else {
            return ps_fail("Unknown or incomplete argument {$arg}. Run: php schema.php --help");
        }
    }
    $root = (string) realpath((string) getcwd());
    if (!is_file($root . '/composer.json')) {
        return ps_fail("No composer.json in {$root}: run from the project root.");
    }
    if ($o['module'] === null || preg_match('/^[A-Z][A-Za-z0-9]*$/', $o['module']) !== 1) {
        return ps_fail('--module <Module> is required, in CamelCase.');
    }
    if ($o['table'] === null) {
        return ps_fail('--table <table> is required.');
    }
    if ($o['columns'] === []) {
        return ps_fail('Give at least one --column.');
    }
    if ($o['namespace'] !== null && preg_match('/^[A-Z][A-Za-z0-9]*$/', $o['namespace']) !== 1) {
        return ps_fail("--namespace {$o['namespace']} is not CamelCase.");
    }
    $table = ps_table($o);
    if (is_string($table)) {
        return ps_fail($table);
    }
    $ns = $o['namespace'] ?? ps_project_namespace($root);
    $rel = $o['file'] ?? "src/{$ns}/Zed/{$o['module']}/Persistence/Propel/Schema/{$o['table']}.schema.xml";
    $path = $root . '/' . ltrim($rel, '/');
    $exists = is_file($path);
    $others = [];
    if ($exists) {
        preg_match_all('/<table\s[^>]*\bname="([^"]+)"/', (string) file_get_contents($path), $tm);
        $others = array_values(array_unique(array_diff($tm[1], [$o['table']])));
    }
    // --force writes a file with only this table: a file with other tables is never replaced.
    if ($exists && !$o['append'] && $others !== []) {
        return ps_finish($root, ["refused: {$rel} holds other tables (" . implode(', ', $others) . ') — nothing written; --append adds a new table to it, a change to an existing table is a hand edit', ...$table['summary']], 1);
    }
    if ($exists && !$o['append'] && !$o['force']) {
        return ps_finish($root, ["refused: {$rel} exists — --append adds the table to it, --force replaces it", ...$table['summary']], 1);
    }
    if ($exists && $o['append']) {
        $current = (string) file_get_contents($path);
        if (preg_match('/<table\s[^>]*name="' . preg_quote($o['table'], '/') . '"/', $current) === 1) {
            return ps_finish($root, ["refused: {$rel} already has table {$o['table']} — edit it by hand"], 1);
        }
        $end = strrpos($current, '</database>');
        if ($end === false) {
            return ps_finish($root, ["refused: {$rel} has no </database> — edit it by hand"], 1);
        }
        $xml = rtrim(substr($current, 0, $end)) . "\n\n" . $table['xml'] . "\n" . substr($current, $end);
        $verb = 'table appended to';
    } else {
        $xml = ps_render('schema.xml.tpl', ['{{MODULE}}' => $o['module'], '{{TABLES}}' => $table['xml']]);
        $verb = $exists ? 'replaced (--force)' : 'written';
    }
    if (!ps_xml_parses($xml)) {
        return ps_finish($root, ["refused: the generated XML for {$rel} does not parse — nothing written"], 2);
    }
    @mkdir(dirname($path), 0777, true);
    file_put_contents($path, $xml);

    return ps_finish($root, ["schema: {$rel} {$verb}", ...$table['summary'], 'the script runs no console command'], 0);
}

if (realpath($argv[0] ?? '') === __FILE__) {
    exit(ps_main($argv));
}

<?php

declare(strict_types=1);

/** The script under test: the test lives in tests/plugins/, the script in the plugin. */
const SCRIPT_DIR = __DIR__ . '/../../../../../../plugins/spryker-ai-dev-sdk/skills/propel-schema/scripts';

/** Zero-dependency tests for schema.php: a fixture project per case. No Docker, no network, no real project. Run: php tests/plugins/spryker-ai-dev-sdk/skills/propel-schema/scripts/schema.test.php */

$failures = 0;
$count = 0;
function check(string $name, bool $ok): void
{
    global $failures, $count;
    $count++;
    echo ($ok ? '  ok   ' : '  FAIL ') . $name . "\n";
    if (!$ok) {
        $failures++;
    }
}

const FIXTURE_PROJECT = __DIR__ . '/fixtures/schema/project';

function copy_tree(string $from, string $to): void
{
    @mkdir($to, 0777, true);
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($from, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
    foreach ($it as $item) {
        $target = $to . '/' . substr($item->getPathname(), strlen($from) + 1);
        $item->isDir() ? @mkdir($target, 0777, true) : copy($item->getPathname(), $target);
    }
}

function project(string $name): string
{
    global $tmp;
    $dir = $tmp . '/' . $name;
    copy_tree(FIXTURE_PROJECT, $dir);

    return $dir;
}

/** @return array{0: int, 1: string} */
function run(string $cwd, array $args): array
{
    $process = proc_open(array_merge([PHP_BINARY, SCRIPT_DIR . '/schema.php'], $args), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cwd, ['PATH' => (string) getenv('PATH')]);
    $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return [proc_close($process), (string) $output];
}

function xml(string $file): ?DOMDocument
{
    $previous = libxml_use_internal_errors(true);
    $doc = new DOMDocument();
    $ok = is_file($file) && $doc->load($file);
    libxml_clear_errors();
    libxml_use_internal_errors($previous);

    return $ok ? $doc : null;
}

function xpath(DOMDocument $doc): DOMXPath
{
    $x = new DOMXPath($doc);
    $x->registerNamespace('s', 'spryker:schema-01');

    return $x;
}

$tmp = sys_get_temp_dir() . '/schema_' . getmypid();
@mkdir($tmp, 0777, true);
$tmp = (string) realpath($tmp);

echo "help and usage\n";
[$code, $out] = run($tmp, ['--help']);
check('--help exits 0 and names the column spec', $code === 0 && str_contains($out, 'Column spec'));
[$code] = run($tmp, []);
check('no argument exits 2', $code === 2);
[$code, $out] = run($tmp, ['--module', 'X', '--table', 'pyz_x', '--column', 'a:INTEGER']);
check('no composer.json in the working folder exits 2', $code === 2 && str_contains($out, 'composer.json'));

echo "the skill's catalog example\n";
$p = project('catalog');
[$code, $out] = run($p, ['--module', 'CompanyCatalog', '--table', 'pyz_company_catalog', '--column', 'fk_company:INTEGER:required', '--column', 'name:VARCHAR(255):required', '--column', 'is_active:BOOLEAN:required:default=false', '--fk', 'fk_company=spy_company.id_company', '--behavior', 'timestampable']);
$file = "{$p}/src/Acme/Zed/CompanyCatalog/Persistence/Propel/Schema/pyz_company_catalog.schema.xml";
check('exit 0', $code === 0);
check('the file goes to the first project namespace (Acme)', is_file($file));
$doc = xml($file);
check('the written XML parses', $doc !== null);
if ($doc !== null) {
    $x = xpath($doc);
    check('database namespace Orm\\Zed\\CompanyCatalog\\Persistence', $doc->documentElement->getAttribute('namespace') === 'Orm\\Zed\\CompanyCatalog\\Persistence');
    check('package src.Orm.Zed.CompanyCatalog.Persistence', $doc->documentElement->getAttribute('package') === 'src.Orm.Zed.CompanyCatalog.Persistence');
    check('idMethod native on the table', $x->query('//s:table[@name="pyz_company_catalog"][@idMethod="native"]')->length === 1);
    check('primary key id_company_catalog: INTEGER, autoIncrement, required', $x->query('//s:column[@name="id_company_catalog"][@type="INTEGER"][@autoIncrement="true"][@primaryKey="true"][@required="true"]')->length === 1);
    check('sequence pyz_company_catalog_pk_seq', $x->query('//s:id-method-parameter[@value="pyz_company_catalog_pk_seq"]')->length === 1);
    check('VARCHAR size 255', $x->query('//s:column[@name="name"][@size="255"]')->length === 1);
    check('BOOLEAN default false', $x->query('//s:column[@name="is_active"][@default="false"]')->length === 1);
    check('timestampable behavior', $x->query('//s:behavior[@name="timestampable"]')->length === 1);
    check('foreign key pyz_company_catalog-fk_company → spy_company.id_company', $x->query('//s:foreign-key[@name="pyz_company_catalog-fk_company"][@foreignTable="spy_company"]/s:reference[@local="fk_company"][@foreign="id_company"]')->length === 1);
    check('index pyz_company_catalog-fk_company for the foreign key', $x->query('//s:index[@name="pyz_company_catalog-fk_company"]/s:index-column[@name="fk_company"]')->length === 1);
}
check('detail file written', is_file("{$p}/.ai-dev/propel-schema/schema.md"));
check('output names the file and the counts', str_contains($out, 'pyz_company_catalog.schema.xml written') && str_contains($out, '1 foreign key(s)'));
$text = (string) file_get_contents($file);
check('the skill sample layout: blank line between columns and behaviors', str_contains($text, "default=\"false\"/>\n\n        <behavior name=\"timestampable\"/>"));

echo "refuse, append, force\n";
$before = (string) file_get_contents($file);
[$code, $out] = run($p, ['--module', 'CompanyCatalog', '--table', 'pyz_company_catalog', '--column', 'name:VARCHAR(64)']);
check('an existing file is refused with exit 1', $code === 1 && str_contains($out, 'refused'));
check('the refused file is unchanged', (string) file_get_contents($file) === $before);
[$code, $out] = run($p, ['--module', 'CompanyCatalog', '--table', 'pyz_company_catalog_category', '--append', '--column', 'fk_company_catalog:INTEGER:required', '--column', 'fk_category:INTEGER:required', '--fk', 'fk_company_catalog=pyz_company_catalog.id_company_catalog:cascade', '--fk', 'fk_category=spy_category.id_category', '--unique', 'fk_company_catalog,fk_category', '--file', 'src/Acme/Zed/CompanyCatalog/Persistence/Propel/Schema/pyz_company_catalog.schema.xml']);
check('--append adds the junction table (exit 0)', $code === 0 && str_contains($out, 'table appended'));
$doc = xml($file);
check('the appended file parses', $doc !== null);
if ($doc !== null) {
    $x = xpath($doc);
    check('both tables are in the file', $x->query('//s:table')->length === 2);
    check('cascade on the junction foreign key', $x->query('//s:foreign-key[@name="pyz_company_catalog_category-fk_company_catalog"][@onDelete="CASCADE"]')->length === 1);
    check('no cascade on the other foreign key', $x->query('//s:foreign-key[@name="pyz_company_catalog_category-fk_category"][@onDelete]')->length === 0);
    check('unique pyz_company_catalog_category-unique-fk_company_catalog-fk_category with two columns', $x->query('//s:unique[@name="pyz_company_catalog_category-unique-fk_company_catalog-fk_category"]/s:unique-column')->length === 2);
    check('an index for each foreign key column', $x->query('//s:table[@name="pyz_company_catalog_category"]/s:index')->length === 2);
}
[$code, $out] = run($p, ['--module', 'CompanyCatalog', '--table', 'pyz_company_catalog', '--append', '--column', 'name:VARCHAR(64)', '--file', 'src/Acme/Zed/CompanyCatalog/Persistence/Propel/Schema/pyz_company_catalog.schema.xml']);
check('--append of a table already in the file is refused (exit 1)', $code === 1 && str_contains($out, 'already has table'));
$before = (string) file_get_contents($file);
[$code, $out] = run($p, ['--module', 'CompanyCatalog', '--table', 'pyz_company_catalog', '--force', '--column', 'title:VARCHAR(64):required']);
check('--force on a file with another table is refused (exit 1), the other table and --append named', $code === 1 && str_contains($out, 'holds other tables (pyz_company_catalog_category)') && str_contains($out, '--append') && !str_contains($out, 'replaced'));
check('the refused --force leaves both tables and their columns', (string) file_get_contents($file) === $before);
$p = project('force');
run($p, ['--module', 'CompanyCatalog', '--table', 'pyz_company_catalog', '--column', 'name:VARCHAR(255):required']);
$file = "{$p}/src/Acme/Zed/CompanyCatalog/Persistence/Propel/Schema/pyz_company_catalog.schema.xml";
[$code, $out] = run($p, ['--module', 'CompanyCatalog', '--table', 'pyz_company_catalog', '--force', '--column', 'title:VARCHAR(64):required']);
$doc = xml($file);
check('--force replaces a file that holds only this table (exit 0)', $code === 0 && $doc !== null && xpath($doc)->query('//s:column[@name="title"]')->length === 1 && str_contains($out, 'replaced'));

echo "behaviors and types\n";
$p = project('types');
[$code, $out] = run($p, ['--module', 'Ticket', '--table', 'pyz_ticket', '--namespace', 'Pyz', '--column', 'status:ENUM(new,paid,closed):required', '--column', 'amount:DECIMAL(10,2)', '--column', 'code:CHAR(3)', '--column', 'payload:LONGVARCHAR', '--index', 'code', '--behavior', 'uuid', '--behavior', 'event']);
$file = "{$p}/src/Pyz/Zed/Ticket/Persistence/Propel/Schema/pyz_ticket.schema.xml";
$doc = xml($file);
check('--namespace Pyz writes under src/Pyz (exit 0, parses)', $code === 0 && $doc !== null);
if ($doc !== null) {
    $x = xpath($doc);
    check('ENUM valueSet', $x->query('//s:column[@name="status"][@type="ENUM"][@valueSet="new, paid, closed"]')->length === 1);
    check('DECIMAL size and scale', $x->query('//s:column[@name="amount"][@size="10"][@scale="2"]')->length === 1);
    check('uuid behavior adds the uuid column (VARCHAR 36)', $x->query('//s:column[@name="uuid"][@type="VARCHAR"][@size="36"]')->length === 1);
    check('uuid behavior adds its unique constraint', $x->query('//s:unique[@name="pyz_ticket-unique-uuid"]')->length === 1);
    check('uuid key_columns = id_ticket', $x->query('//s:behavior[@name="uuid"]/s:parameter[@name="key_columns"][@value="id_ticket"]')->length === 1);
    check('event behavior pyz_ticket_all column *', $x->query('//s:behavior[@name="event"]/s:parameter[@name="pyz_ticket_all"][@column="*"]')->length === 1);
    check('--index code', $x->query('//s:index[@name="pyz_ticket-code"]')->length === 1);
}
check('output names the added uuid column', str_contains($out, 'added: uuid column'));

echo "invalid input exits 2 and writes nothing\n";
$p = project('invalid');
$cases = [
    'VARCHAR without a size' => ['--column', 'name:VARCHAR'],
    'unknown type' => ['--column', 'name:STRING(10)'],
    'column not snake_case' => ['--column', 'firstName:VARCHAR(10)'],
    'ENUM without values' => ['--column', 'status:ENUM'],
    'foreign key on an undeclared column' => ['--column', 'name:VARCHAR(10)', '--fk', 'fk_company=spy_company.id_company'],
    'synchronization behavior' => ['--column', 'name:VARCHAR(10)', '--behavior', 'synchronization'],
    'the primary key declared again' => ['--column', 'id_thing:INTEGER'],
    'unknown flag' => ['--column', 'name:VARCHAR(10):unique'],
];
foreach ($cases as $name => $args) {
    [$code] = run($p, array_merge(['--module', 'Thing', '--table', 'pyz_thing'], $args));
    check("{$name}: exit 2", $code === 2);
}
[$code] = run($p, ['--module', 'thing', '--table', 'pyz_thing', '--column', 'a:INTEGER']);
check('module not CamelCase: exit 2', $code === 2);
[$code] = run($p, ['--module', 'Thing', '--table', 'Thing', '--column', 'a:INTEGER']);
check('table not snake_case with a prefix: exit 2', $code === 2);
check('nothing written for invalid input', !is_dir("{$p}/src/Acme/Zed/Thing"));

echo "the existing fixture schema still parses (sample of a hand-written file)\n";
check('fixture pyz_catalog.schema.xml parses', xml(FIXTURE_PROJECT . '/src/Acme/Zed/Catalog/Persistence/Propel/Schema/pyz_catalog.schema.xml') !== null);

exec('rm -rf ' . escapeshellarg($tmp));
echo "\n{$count} checks, {$failures} failed\n";
exit($failures === 0 ? 0 : 1);

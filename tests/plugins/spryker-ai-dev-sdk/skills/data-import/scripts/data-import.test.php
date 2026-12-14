<?php

declare(strict_types=1);

/** The script under test: the test lives in tests/plugins/, the script in the plugin. */
const SCRIPT_DIR = __DIR__ . '/../../../../../../plugins/spryker-ai-dev-sdk/skills/data-import/scripts';

/** Zero-dependency tests for data-import.php: a fixture project per case. No Docker, no network, no real project. Run: php tests/plugins/spryker-ai-dev-sdk/skills/data-import/scripts/data-import.test.php */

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

const FIXTURE_PROJECT = __DIR__ . '/fixtures/data-import/project';

function copy_tree(string $from, string $to): void
{
    @mkdir($to, 0777, true);
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($from, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
    foreach ($it as $item) {
        $target = $to . '/' . substr($item->getPathname(), strlen($from) + 1);
        $item->isDir() ? @mkdir($target, 0777, true) : copy($item->getPathname(), $target);
    }
}

/** A fixture copy; vendor.fixture/ becomes vendor/ (the repository ignores vendor/). */
function project(string $name): string
{
    global $tmp;
    $dir = $tmp . '/' . $name;
    copy_tree(FIXTURE_PROJECT, $dir);
    rename("{$dir}/vendor.fixture", "{$dir}/vendor");

    return $dir;
}

/** @return array{0: int, 1: string} */
function run(string $cwd, array $args): array
{
    $process = proc_open(array_merge([PHP_BINARY, SCRIPT_DIR . '/data-import.php'], $args), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cwd, ['PATH' => (string) getenv('PATH')]);
    $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return [proc_close($process), (string) $output];
}

function lint(string $file): bool
{
    exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($file) . ' 2>&1', $out, $code);

    return $code === 0;
}

function xml_parses(string $file): bool
{
    $previous = libxml_use_internal_errors(true);
    $ok = (new DOMDocument())->load($file);
    libxml_clear_errors();
    libxml_use_internal_errors($previous);

    return $ok;
}

/** @return array<string, string> */
function snapshot(string $dir): array
{
    $files = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)) as $file) {
        $rel = substr($file->getPathname(), strlen($dir) + 1);
        if (!str_starts_with($rel, '.ai-dev/')) {
            $files[$rel] = (string) file_get_contents($file->getPathname());
        }
    }
    ksort($files);

    return $files;
}

$tmp = sys_get_temp_dir() . '/data_import_' . getmypid();
@mkdir($tmp, 0777, true);
$tmp = (string) realpath($tmp);
$base = 'src/Pyz/Zed/PickerDataImport';
$steps = "{$base}/Business/DataImport/PickerDataImportStep";

echo "help and usage\n";
[$code, $out] = run($tmp, ['--help']);
check('--help exits 0 and names --lookup', $code === 0 && str_contains($out, '--lookup'));
[$code] = run($tmp, []);
check('no argument exits 2', $code === 2);
[$code, $out] = run($tmp, ['--module', 'Picker', '--table', 'pyz_picker']);
check('no composer.json exits 2', $code === 2 && str_contains($out, 'composer.json'));

echo "the full module for pyz_picker, with a lookup and the yml entry\n";
$p = project('full');
[$code, $out] = run($p, ['--module', 'Picker', '--table', 'pyz_picker', '--lookup', 'fk_company=key', '--yml', 'data/import/common/minimal.yml']);
check('exit 0', $code === 0);
$expected = [
    "{$base}/PickerDataImportConfig.php",
    "{$base}/Business/DataSet/PickerDataSetInterface.php",
    "{$steps}/PickerRequiredFieldValidatorStep.php",
    "{$steps}/CompanyKeyToIdCompanyStep.php",
    "{$steps}/PickerWriterStep.php",
    "{$base}/Business/PickerDataImportBusinessFactory.php",
    "{$base}/Business/PickerDataImportFacadeInterface.php",
    "{$base}/Business/PickerDataImportFacade.php",
    "{$base}/Communication/Plugin/PickerDataImportPlugin.php",
];
foreach ($expected as $file) {
    check("written and passes php -l: {$file}", is_file("{$p}/{$file}") && lint("{$p}/{$file}"));
}
check('transfer src/Pyz/Shared/Picker/Transfer/picker.transfer.xml parses', xml_parses("{$p}/src/Pyz/Shared/Picker/Transfer/picker.transfer.xml"));
$transfer = (string) @file_get_contents("{$p}/src/Pyz/Shared/Picker/Transfer/picker.transfer.xml");
check('transfer properties: idPicker int, isActive bool, createdAt (timestampable)', str_contains($transfer, '<property name="idPicker" type="int"/>') && str_contains($transfer, '<property name="isActive" type="bool"/>') && str_contains($transfer, 'createdAt'));
check('CSV header: data columns plus the lookup column, no fk_company, no id', (string) @file_get_contents("{$p}/data/import/common/common/picker.csv") === "picker_key,first_name,middle_name,rating,is_active,date_of_birth,company_key\n");
$config = (string) file_get_contents("{$p}/{$base}/PickerDataImportConfig.php");
check("config: IMPORT_TYPE_PICKER = 'picker' and the CSV path", str_contains($config, "IMPORT_TYPE_PICKER = 'picker'") && str_contains($config, "'common/common/picker.csv'"));
$set = (string) file_get_contents("{$p}/{$base}/Business/DataSet/PickerDataSetInterface.php");
check('DataSet: FIRST_NAME, COMPANY_KEY and FK_COMPANY constants', str_contains($set, "FIRST_NAME = 'first_name'") && str_contains($set, "COMPANY_KEY = 'company_key'") && str_contains($set, "FK_COMPANY = 'fk_company'"));
$validator = (string) file_get_contents("{$p}/{$steps}/PickerRequiredFieldValidatorStep.php");
check('validator: required picker_key, first_name, is_active and the lookup column', str_contains($validator, '::PICKER_KEY,') && str_contains($validator, '::FIRST_NAME,') && str_contains($validator, '::IS_ACTIVE,') && str_contains($validator, '::COMPANY_KEY,'));
check('validator: optional columns are not required', !str_contains($validator, '::MIDDLE_NAME') && !str_contains($validator, '::RATING'));
$writer = (string) file_get_contents("{$p}/{$steps}/PickerWriterStep.php");
check('writer: PyzPickerQuery from the schema namespace, upsert by the unique picker_key', str_contains($writer, 'use Orm\\Zed\\Picker\\Persistence\\PyzPickerQuery;') && str_contains($writer, '->filterByPickerKey($this->stringValue($dataSet, PickerDataSetInterface::PICKER_KEY))') && str_contains($writer, 'findOneOrCreate()'));
check('writer: typed setters (int, bool, string) and the resolved fk', str_contains($writer, '->setRating($this->intValue(') && str_contains($writer, '->setIsActive($this->boolValue(') && str_contains($writer, '->setFkCompany($this->intValue($dataSet, PickerDataSetInterface::FK_COMPANY))'));
check('writer: saves only a new or modified entity', str_contains($writer, 'isNew() || $entity->isModified()'));
$lookup = (string) file_get_contents("{$p}/{$steps}/CompanyKeyToIdCompanyStep.php");
check('lookup: SpyCompanyQuery from the vendor schema, filterByKey, id cache', str_contains($lookup, 'use Orm\\Zed\\Company\\Persistence\\SpyCompanyQuery;') && str_contains($lookup, '->filterByKey($value)') && str_contains($lookup, 'SpyCompanyTableMap::COL_ID_COMPANY') && str_contains($lookup, 'idCache'));
$factory = (string) file_get_contents("{$p}/{$base}/Business/PickerDataImportBusinessFactory.php");
check('factory: validator, lookup, writer in this order on a transaction-aware broker', preg_match('/createPickerRequiredFieldValidatorStep\(\)\)\s*->addStep\(\$this->createCompanyKeyToIdCompanyStep\(\)\)\s*->addStep\(\$this->createPickerWriterStep\(\)\)/', $factory) === 1 && str_contains($factory, 'createTransactionAwareDataSetStepBroker'));
check('factory: use lines sorted', strpos($factory, 'use Generated\\') < strpos($factory, 'use Pyz\\') && strpos($factory, 'use Pyz\\') < strpos($factory, 'use Spryker\\'));
check('facade: importPickers()', str_contains((string) file_get_contents("{$p}/{$base}/Business/PickerDataImportFacade.php"), 'public function importPickers('));
$plugin = (string) file_get_contents("{$p}/{$base}/Communication/Plugin/PickerDataImportPlugin.php");
check('plugin: import type from the config, delegates to the facade', str_contains($plugin, 'PickerDataImportConfig::IMPORT_TYPE_PICKER') && str_contains($plugin, '->importPickers('));
$provider = (string) file_get_contents("{$p}/src/Pyz/Zed/DataImport/DataImportDependencyProvider.php");
check('registration: the plugin before the closing ];', preg_match('/new CompanyDataImportPlugin\(\), #CompanyFeature\n            new PickerDataImportPlugin\(\),\n        \];/', $provider) === 1);
check('registration: the use line at its sorted place', str_contains($provider, "use Pyz\\Zed\\PickerDataImport\\Communication\\Plugin\\PickerDataImportPlugin;\nuse Spryker\\Zed\\CompanyDataImport"));
check('registration: the provider passes php -l', lint("{$p}/src/Pyz/Zed/DataImport/DataImportDependencyProvider.php"));
$yml = (string) file_get_contents("{$p}/data/import/common/minimal.yml");
check('yml: the entry with the file\'s indentation and key style', str_ends_with($yml, "      source : data/import/common/common/company.csv\n    - data_entity: picker\n      source : data/import/common/common/picker.csv\n"));
check('output: module, registration, yml, csv lines', str_contains($out, '11 file(s) written') && str_contains($out, 'registration: added') && str_contains($out, 'yml: entry added') && str_contains($out, 'header row only'));
check('detail file lists each written file', substr_count((string) @file_get_contents("{$p}/.ai-dev/data-import/data-import.md"), 'written: ') === 11);

echo "refuse, then force\n";
$before = snapshot($p);
[$code, $out] = run($p, ['--module', 'Picker', '--table', 'pyz_picker', '--lookup', 'fk_company=key', '--yml', 'data/import/common/minimal.yml']);
check('second run refused with exit 1', $code === 1 && str_contains($out, 'refused'));
check('the refused run changes no file', snapshot($p) === $before);
[$code, $out] = run($p, ['--module', 'Picker', '--table', 'pyz_picker', '--lookup', 'fk_company=key', '--yml', 'data/import/common/minimal.yml', '--force']);
check('--force rewrites (exit 0)', $code === 0 && str_contains($out, '--force'));
check('--force: registration and yml entry are not added twice', substr_count((string) file_get_contents("{$p}/src/Pyz/Zed/DataImport/DataImportDependencyProvider.php"), 'new PickerDataImportPlugin()') === 1 && substr_count((string) file_get_contents("{$p}/data/import/common/minimal.yml"), 'data_entity: picker') === 1);
check('--force: output says both are already there', str_contains($out, 'registration: already') && str_contains($out, 'already has data_entity picker'));

echo "an existing transfer file and CSV are kept, also with --force\n";
$p = project('kept');
$transferFile = "{$p}/src/Pyz/Shared/Picker/Transfer/picker.transfer.xml";
$csvFile = "{$p}/data/import/common/common/picker.csv";
@mkdir(dirname($transferFile), 0777, true);
@mkdir(dirname($csvFile), 0777, true);
$ownTransfer = "<?xml version=\"1.0\"?>\n<transfers xmlns=\"spryker:transfer-01\">\n    <transfer name=\"PickerShift\">\n        <property name=\"idPickerShift\" type=\"int\"/>\n    </transfer>\n</transfers>\n";
$ownCsv = "picker_key,first_name\npk-1,Anna\npk-2,Ben\n";
file_put_contents($transferFile, $ownTransfer);
file_put_contents($csvFile, $ownCsv);
[$code, $out] = run($p, ['--module', 'Picker', '--table', 'pyz_picker', '--lookup', 'fk_company=key', '--yml', 'data/import/common/minimal.yml']);
check('only the transfer file and the CSV exist: the module is written, exit 1 for the hand edits', $code === 1 && is_file("{$p}/{$base}/PickerDataImportConfig.php") && !str_contains($out, '--force'));
check('the transfer file and the CSV are unchanged', (string) file_get_contents($transferFile) === $ownTransfer && (string) file_get_contents($csvFile) === $ownCsv);
check('output names the transfer properties and the CSV header row to add', str_contains($out, 'transfer properties by hand') && str_contains($out, 'header row must be: picker_key,first_name,middle_name,rating,is_active,date_of_birth,company_key') && str_contains((string) file_get_contents("{$p}/.ai-dev/data-import/data-import.md"), '<property name="idPicker" type="int"/>'));
[$code, $out] = run($p, ['--module', 'Picker', '--table', 'pyz_picker', '--lookup', 'fk_company=key', '--yml', 'data/import/common/minimal.yml', '--force']);
check('--force replaces the module files and keeps the transfer file and the CSV', str_contains($out, 'replaced with --force') && (string) file_get_contents($transferFile) === $ownTransfer && (string) file_get_contents($csvFile) === $ownCsv);

echo "yml shapes\n";
$p = project('yml');
[$code] = run($p, ['--module', 'Picker', '--table', 'pyz_picker', '--lookup', 'fk_company=key', '--yml', 'data/import/common/two-space.yml']);
$yml = (string) file_get_contents("{$p}/data/import/common/two-space.yml");
check('two-space yml: entry after the last block, before the comment', $code === 0 && str_contains($yml, "currency_store.csv\n  - data_entity: picker\n    source: data/import/common/common/picker.csv\n# end\n"));
$p = project('yml-empty');
[$code, $out] = run($p, ['--module', 'Picker', '--table', 'pyz_picker', '--lookup', 'fk_company=key', '--yml', 'data/import/common/empty.yml']);
check('yml with no data_entity entry: exit 1, hand edit named, module written', $code === 1 && str_contains($out, 'add the entry by hand') && is_file("{$p}/{$base}/PickerDataImportConfig.php"));
check('yml with no data_entity entry: file unchanged', (string) file_get_contents("{$p}/data/import/common/empty.yml") === (string) file_get_contents(FIXTURE_PROJECT . '/data/import/common/empty.yml'));
$p = project('no-yml');
[$code, $out] = run($p, ['--module', 'Picker', '--table', 'pyz_picker', '--lookup', 'fk_company=key']);
check('no --yml: exit 1 and the entry to add is named', $code === 1 && str_contains($out, 'data_entity: picker'));

echo "keys, lookups and foreign keys\n";
$p = project('fk-raw');
[$code, $out] = run($p, ['--module', 'Picker', '--table', 'pyz_picker', '--yml', 'data/import/common/minimal.yml']);
check('a foreign key without --lookup: the CSV carries fk_company (exit 0, noted)', $code === 0 && str_contains((string) file_get_contents("{$p}/data/import/common/common/picker.csv"), 'fk_company') && str_contains($out, 'the CSV carries the id'));
check('a foreign key without --lookup: no lookup step', !is_file("{$p}/{$steps}/CompanyKeyToIdCompanyStep.php"));
$p = project('note');
[$code, $out] = run($p, ['--module', 'Picker', '--entity', 'PickerNote', '--table', 'pyz_picker_note', '--yml', 'data/import/common/minimal.yml']);
check('a table with no single-column unique and no --key: exit 2', $code === 2 && str_contains($out, '--key'));
[$code] = run($p, ['--module', 'Picker', '--entity', 'PickerNote', '--table', 'pyz_picker_note', '--key', 'note', '--yml', 'data/import/common/minimal.yml']);
check('--entity PickerNote --key note: exit 0, entity names in the files', $code === 0 && is_file("{$p}/{$base}/Communication/Plugin/PickerNoteDataImportPlugin.php") && is_file("{$p}/data/import/common/common/picker_note.csv"));
check("--entity PickerNote: import type 'picker-note'", str_contains((string) file_get_contents("{$p}/{$base}/PickerDataImportConfig.php"), "IMPORT_TYPE_PICKER_NOTE = 'picker-note'"));
$p = project('lookup-no-schema');
unlink("{$p}/vendor/spryker/company/src/Spryker/Zed/Company/Persistence/Propel/Schema/spy_company.schema.xml");
[$code, $out] = run($p, ['--module', 'Picker', '--table', 'pyz_picker', '--lookup', 'fk_company=key']);
check('a lookup whose referenced table has no schema: exit 2, @Module named', $code === 2 && str_contains($out, '@Company'));
[$code] = run($p, ['--module', 'Picker', '--table', 'pyz_picker', '--lookup', 'fk_company=key@Company', '--yml', 'data/import/common/minimal.yml']);
check('--lookup fk_company=key@Company: exit 0, SpyCompanyQuery', $code === 0 && str_contains((string) file_get_contents("{$p}/{$steps}/CompanyKeyToIdCompanyStep.php"), 'Orm\\Zed\\Company\\Persistence\\SpyCompanyQuery'));
[$code] = run(project('lookup-not-fk'), ['--module', 'Picker', '--table', 'pyz_picker', '--lookup', 'rating=key']);
check('a lookup on a column with no foreign key: exit 2', $code === 2);
[$code, $out] = run(project('no-schema'), ['--module', 'Ghost', '--table', 'pyz_ghost']);
check('no schema for the table: exit 2, the propel-schema skill named', $code === 2 && str_contains($out, 'propel-schema'));

echo "namespace and registration target\n";
$p = project('acme');
[$code, $out] = run($p, ['--module', 'Picker', '--table', 'pyz_picker', '--lookup', 'fk_company=key', '--namespace', 'Acme', '--yml', 'data/import/common/minimal.yml']);
check('--namespace Acme writes src/Acme/Zed/PickerDataImport', $code === 0 && is_file("{$p}/src/Acme/Zed/PickerDataImport/PickerDataImportConfig.php"));
check('Acme has no provider: the Pyz provider gets the Acme plugin', str_contains((string) file_get_contents("{$p}/src/Pyz/Zed/DataImport/DataImportDependencyProvider.php"), 'use Acme\\Zed\\PickerDataImport\\Communication\\Plugin\\PickerDataImportPlugin;'));
$p = project('no-provider');
unlink("{$p}/src/Pyz/Zed/DataImport/DataImportDependencyProvider.php");
[$code, $out] = run($p, ['--module', 'Picker', '--table', 'pyz_picker', '--lookup', 'fk_company=key', '--yml', 'data/import/common/minimal.yml']);
check('no provider: exit 1, register by hand', $code === 1 && str_contains($out, 'register'));

$p = project('same-short-name');
$provider = "{$p}/src/Pyz/Zed/DataImport/DataImportDependencyProvider.php";
file_put_contents($provider, str_replace(['use Spryker\\Zed\\StoreDataImport\\Communication\\Plugin\\StoreDataImportPlugin;', 'new StoreDataImportPlugin(),'], ['use Spryker\\Zed\\StoreDataImport\\Communication\\Plugin\\StoreDataImportPlugin;' . "\nuse Acme\\Zed\\PickerDataImport\\Communication\\Plugin\\PickerDataImportPlugin;", "new StoreDataImportPlugin(),\n            new PickerDataImportPlugin(),"], (string) file_get_contents($provider)));
$before = (string) file_get_contents($provider);
[$code, $out] = run($p, ['--module', 'Picker', '--table', 'pyz_picker', '--lookup', 'fk_company=key', '--yml', 'data/import/common/minimal.yml']);
check('another class with the same short name registered: exit 1, not counted as registered', $code === 1 && str_contains($out, 'another class named PickerDataImportPlugin') && (string) file_get_contents($provider) === $before);

exec('rm -rf ' . escapeshellarg($tmp));
echo "\n{$count} checks, {$failures} failed\n";
exit($failures === 0 ? 0 : 1);

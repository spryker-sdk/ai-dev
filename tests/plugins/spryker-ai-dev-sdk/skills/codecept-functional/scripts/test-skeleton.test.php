<?php

declare(strict_types=1);

/** The script under test: the test lives in tests/plugins/, the script in the plugin. */
const SCRIPT_DIR = __DIR__ . '/../../../../../../plugins/spryker-ai-dev-sdk/skills/codecept-functional/scripts';

/** Zero-dependency tests for test-skeleton.php: a fixture project per case. No Docker, no network, no real project. Run: php tests/plugins/spryker-ai-dev-sdk/skills/codecept-functional/scripts/test-skeleton.test.php */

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

const FIXTURE_PROJECT = __DIR__ . '/fixtures/test-skeleton/project';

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
    $process = proc_open(array_merge([PHP_BINARY, SCRIPT_DIR . '/test-skeleton.php'], $args), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cwd, ['PATH' => (string) getenv('PATH')]);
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

$tmp = sys_get_temp_dir() . '/test_skeleton_' . getmypid();
@mkdir($tmp, 0777, true);
$tmp = (string) realpath($tmp);

echo "help and usage\n";
[$code, $out] = run($tmp, ['--help']);
check('--help exits 0 and lists the kinds', $code === 0 && str_contains($out, 'facade') && str_contains($out, 'publish'));
[$code] = run($tmp, []);
check('no argument exits 2', $code === 2);
[$code, $out] = run($tmp, ['--module', 'Picker', '--kind', 'facade']);
check('no composer.json exits 2', $code === 2 && str_contains($out, 'composer.json'));

echo "facade test in the custom namespace (from composer.json autoload-dev)\n";
$p = project('facade');
[$code, $out] = run($p, ['--module', 'Picker', '--kind', 'facade', '--method', 'testGivenValidPickerWhenSavingThenPickerIsStored', '--method', 'testGivenMissingNameWhenSavingThenErrorIsReturned', '--helper', 'Picker']);
$base = "{$p}/tests/AcmeTest/Zed/Picker";
$test = "{$base}/Business/Facade/PickerFacadeTest.php";
check('exit 0', $code === 0);
check('test class written and passes php -l', is_file($test) && lint($test));
$source = (string) @file_get_contents($test);
check('namespace AcmeTest\\Zed\\Picker\\Business\\Facade', str_contains($source, 'namespace AcmeTest\\Zed\\Picker\\Business\\Facade;'));
check('hand-written groups: AcmeTest, Zed, Picker, Business, Facade, PickerFacadeTest', str_contains($source, " * @group AcmeTest\n * @group Zed\n * @group Picker\n * @group Business\n * @group Facade\n * @group PickerFacadeTest\n * Add your own group annotations below this line"));
check('typed tester property', str_contains($source, 'protected PickerBusinessTester $tester;'));
check('two methods with Arrange/Act/Assert and markTestIncomplete', substr_count($source, '// Arrange') === 2 && substr_count($source, 'markTestIncomplete') === 2 && str_contains($source, 'public function testGivenMissingNameWhenSavingThenErrorIsReturned(): void'));
check('use lines sorted', strpos($source, 'use AcmeTest\\') < strpos($source, 'use Codeception\\'));
$tester = "{$base}/_support/PickerBusinessTester.php";
check('tester written and passes php -l', is_file($tester) && lint($tester));
$testerSource = (string) @file_get_contents($tester);
check('tester: getFacade() of the module in src/Pyz', str_contains($testerSource, '@method \\Pyz\\Zed\\Picker\\Business\\PickerFacadeInterface getFacade()') && str_contains($testerSource, 'use _generated\\PickerBusinessTesterActions;'));
$helper = "{$base}/_support/Helper/PickerHelper.php";
check('helper written and passes php -l, havePicker()', is_file($helper) && lint($helper) && str_contains((string) file_get_contents($helper), 'public function havePicker(array $seed = []): PickerTransfer'));
$yml = (string) @file_get_contents("{$base}/codeception.yml");
check('codeception.yml: namespace AcmeTest\\Zed\\Picker', str_contains($yml, 'namespace: AcmeTest\\Zed\\Picker'));
check("codeception.yml: projectNamespaces ['Acme', 'Pyz']", str_contains($yml, "projectNamespaces: ['Acme', 'Pyz']"));
check('codeception.yml: the project Environment helper (tests/PyzTest has one)', str_contains($yml, '- \\PyzTest\\Shared\\Testify\\Helper\\Environment'));
check('codeception.yml: Business suite with BusinessHelper, TransactionHelper and the project helper', str_contains($yml, "    Business:\n        path: Business\n        actor: PickerBusinessTester") && str_contains($yml, 'BusinessHelper') && str_contains($yml, 'TransactionHelper') && str_contains($yml, '- \\AcmeTest\\Zed\\Picker\\Helper\\PickerHelper'));
check('output names the build command', str_contains($out, 'docker/sdk testing codecept build -c tests/AcmeTest/Zed/Picker'));
check('detail file written', is_file("{$p}/.ai-dev/codecept-functional/test-skeleton.md"));

echo "a second kind appends its suite; an existing test is refused\n";
[$code, $out] = run($p, ['--module', 'Picker', '--kind', 'console', '--method', 'testGivenNoArgumentWhenRunningThenUsageIsPrinted']);
$yml = (string) file_get_contents("{$base}/codeception.yml");
check('console: exit 0, suite Communication appended', $code === 0 && str_contains($out, 'suite Communication appended') && str_contains($yml, "    Communication:\n        path: Communication"));
check('console: ConsoleHelper enabled in the new suite', str_contains($yml, '\\SprykerTest\\Zed\\Console\\Helper\\ConsoleHelper'));
check('console: test under Communication/Console passes php -l', lint("{$base}/Communication/Console/PickerConsoleTest.php"));
check('the Business suite is still there once', substr_count($yml, '    Business:') === 1);
$before = (string) file_get_contents($test);
[$code, $out] = run($p, ['--module', 'Picker', '--kind', 'facade', '--method', 'testOther']);
check('existing test class refused (exit 1), unchanged', $code === 1 && str_contains($out, 'refused') && (string) file_get_contents($test) === $before);
[$code] = run($p, ['--module', 'Picker', '--kind', 'facade', '--method', 'testOther', '--force']);
check('--force replaces the test class', $code === 0 && str_contains((string) file_get_contents($test), 'testOther'));
check('--force keeps the existing tester', (string) file_get_contents($tester) === $testerSource);

echo "kinds and layers\n";
$p = project('kinds');
[$code] = run($p, ['--module', 'PickerStorage', '--kind', 'publish', '--method', 'testGivenPickerWhenPublishingThenStorageHasKey']);
$yml = (string) @file_get_contents("{$p}/tests/AcmeTest/Zed/PickerStorage/codeception.yml");
check('publish: the P&S helpers in the suite', $code === 0 && str_contains($yml, 'PublishAndSynchronizeHelper') && str_contains($yml, 'EventBehaviorHelper') && str_contains($yml, 'QueueHelper') && str_contains($yml, 'StorageHelper') && str_contains($yml, 'SearchHelper'));
check('publish: test class passes php -l', lint("{$p}/tests/AcmeTest/Zed/PickerStorage/Communication/Plugin/PickerStoragePublishAndSynchronizeTest.php"));
[$code] = run($p, ['--module', 'Picker', '--kind', 'plugin', '--class', 'PickerExpanderPluginTest', '--method', 'testExpandsTheQuote']);
check('plugin --class: Communication/Plugin/PickerExpanderPluginTest.php', $code === 0 && lint("{$p}/tests/AcmeTest/Zed/Picker/Communication/Plugin/PickerExpanderPluginTest.php"));
[$code] = run($p, ['--module', 'Money', '--kind', 'unit', '--layer', 'Service', '--method', 'testFormatsCents']);
$serviceTest = "{$p}/tests/AcmeTest/Service/Money/Business/MoneyTest.php";
check('unit --layer Service: Business/MoneyTest.php passes php -l', $code === 0 && lint($serviceTest));
check('unit --layer Service: no BusinessHelper or TransactionHelper', !str_contains((string) file_get_contents("{$p}/tests/AcmeTest/Service/Money/codeception.yml"), 'TransactionHelper'));
check('unit --layer Service: the tester passes php -l', lint("{$p}/tests/AcmeTest/Service/Money/_support/MoneyBusinessTester.php"));
[$code] = run($p, ['--module', 'Picker', '--kind', 'facade', '--layer', 'Client']);
check('facade with --layer Client: exit 2', $code === 2);
[$code] = run($p, ['--module', 'Picker', '--kind', 'facade', '--namespace', 'Pyz', '--method', 'testA']);
$pyzYml = (string) @file_get_contents("{$p}/tests/PyzTest/Zed/Picker/codeception.yml");
check("--namespace Pyz: tests/PyzTest, projectNamespaces ['Pyz']", $code === 0 && str_contains($pyzYml, "projectNamespaces: ['Pyz']"));

echo "existing codeception.yml files\n";
$p = project('existing');
[$code, $out] = run($p, ['--module', 'Existing', '--kind', 'facade', '--method', 'testA', '--helper', 'Thing']);
check('suite present without the project helper and the Acme namespace list: exit 1, both named', $code === 1 && str_contains($out, 'ExistingHelper') && str_contains($out, "projectNamespaces ['Acme', 'Pyz']"));
check('the existing codeception.yml is not rewritten', (string) file_get_contents("{$p}/tests/AcmeTest/Zed/Existing/codeception.yml") === (string) file_get_contents(FIXTURE_PROJECT . '/tests/AcmeTest/Zed/Existing/codeception.yml'));
check('the test class is still written', lint("{$p}/tests/AcmeTest/Zed/Existing/Business/Facade/ExistingFacadeTest.php"));
[$code, $out] = run($p, ['--module', 'Other', '--kind', 'plugin', '--method', 'testA']);
check('suites: not the last key: exit 1, hand edit named', $code === 1 && str_contains($out, 'add the suite by hand'));
check('the detail file holds the suite block to add', str_contains((string) file_get_contents("{$p}/.ai-dev/codecept-functional/test-skeleton.md"), 'actor: OtherCommunicationTester'));

echo "namespace resolution and input checks\n";
$p = project('two-ns');
$composer = json_decode((string) file_get_contents("{$p}/composer.json"), true);
$composer['autoload-dev']['psr-4']['BetaTest\\'] = 'tests/BetaTest/';
file_put_contents("{$p}/composer.json", json_encode($composer));
[$code, $out] = run($p, ['--module', 'Picker', '--kind', 'facade']);
check('two custom test namespaces: exit 2, --namespace asked', $code === 2 && str_contains($out, '--namespace'));
$composer['autoload-dev']['psr-4'] = ['PyzTest\\' => 'tests/PyzTest/'];
file_put_contents("{$p}/composer.json", json_encode($composer));
[$code] = run($p, ['--module', 'Picker', '--kind', 'facade', '--method', 'testA']);
check('only PyzTest: tests go to tests/PyzTest', $code === 0 && is_file("{$p}/tests/PyzTest/Zed/Picker/Business/Facade/PickerFacadeTest.php"));
[$code] = run(project('bad-method'), ['--module', 'Picker', '--kind', 'facade', '--method', 'savesPicker']);
check('a method name without the test prefix: exit 2', $code === 2);
[$code] = run(project('bad-kind'), ['--module', 'Picker', '--kind', 'controller']);
check('an unknown kind: exit 2', $code === 2);
[$code] = run(project('bad-class'), ['--module', 'Picker', '--kind', 'facade', '--class', 'PickerFacadeCheck']);
check('a class name without the Test suffix: exit 2', $code === 2);

exec('rm -rf ' . escapeshellarg($tmp));
echo "\n{$count} checks, {$failures} failed\n";
exit($failures === 0 ? 0 : 1);

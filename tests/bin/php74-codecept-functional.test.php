<?php

/**
 * Copyright © 2016-present Spryker Systems GmbH. All rights reserved.
 * Use of this software requires acceptance of the Evaluation License Agreement. See LICENSE file.
 */

declare(strict_types=1);

// The PHP code that test-skeleton.php of the codecept-functional skill writes into a project must run on PHP 7.4.
// The test renders every kind for a fixture project that declares PHP 7.4 and checks the written PHP files with
// bin/php74-check.php. The templates hold {{...}} placeholders, so only the rendered files parse. It needs vendor/
// for the checker.

const ROOT = __DIR__ . '/../..';
const CHECK_SCRIPT = ROOT . '/bin/php74-check.php';
const SKELETON_SCRIPT = ROOT . '/plugins/spryker-ai-dev-sdk/skills/codecept-functional/scripts/test-skeleton.php';
const FIXTURE_PROJECT = ROOT . '/tests/plugins/spryker-ai-dev-sdk/skills/codecept-functional/scripts/fixtures/test-skeleton/project';

$failures = 0;
$count = 0;

function check(string $name, bool $ok, string $output = ''): void
{
    global $failures, $count;
    $count++;
    echo ($ok ? '  ok   ' : '  FAIL ') . $name . "\n";

    if (!$ok) {
        $failures++;
        echo '         ' . str_replace("\n", "\n         ", trim($output)) . "\n";
    }
}

/**
 * @param array<string> $command
 *
 * @return array{0: int, 1: string} exit code and output
 */
function runCommand(array $command, string $cwd): array
{
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cwd);
    $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return [proc_close($process), (string)$output];
}

function copyTree(string $from, string $to): void
{
    if (!is_dir($to)) {
        mkdir($to, 0777, true);
    }

    $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($from, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);

    foreach ($items as $item) {
        $target = $to . '/' . substr($item->getPathname(), strlen($from) + 1);
        $item->isDir() ? mkdir($target, 0777, true) : copy($item->getPathname(), $target);
    }
}

function removeTree(string $directory): void
{
    $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);

    foreach ($items as $item) {
        $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
    }

    rmdir($directory);
}

/**
 * @return array<string> the PHP files under the directory
 */
function phpFiles(string $directory): array
{
    $files = [];

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS)) as $file) {
        if (substr($file->getFilename(), -4) === '.php') {
            $files[] = $file->getPathname();
        }
    }

    sort($files);

    return $files;
}

$temporary = sys_get_temp_dir() . '/php74_codecept_functional_' . getmypid();
$project = $temporary . '/project';
copyTree(FIXTURE_PROJECT, $project);
$composer = json_decode((string)file_get_contents($project . '/composer.json'), true);
$composer['config']['platform']['php'] = '7.4.33';
file_put_contents($project . '/composer.json', json_encode($composer, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");

echo "render every kind for a PHP 7.4 project\n";
$runs = [
    'facade with methods and a helper' => ['--module', 'Picker', '--kind', 'facade', '--method', 'testGivenValidPickerWhenSavingThenPickerIsStored', '--method', 'testGivenMissingNameWhenSavingThenErrorIsReturned', '--helper', 'Picker'],
    'plugin' => ['--module', 'Picker', '--kind', 'plugin', '--method', 'testGivenPickerWhenExpandingThenNameIsSet'],
    'console' => ['--module', 'Picker', '--kind', 'console', '--method', 'testGivenNoArgumentWhenRunningThenExitCodeIsSuccess'],
    'publish' => ['--module', 'Picker', '--kind', 'publish', '--method', 'testGivenPickerWhenSavingThenStorageHasKey'],
    'unit in the Client layer with a helper' => ['--module', 'Picker', '--kind', 'unit', '--layer', 'Client', '--method', 'testGivenNameWhenFormattingThenLabelIsReturned', '--helper', 'Picker'],
    'facade in the Pyz namespace' => ['--module', 'Picker', '--kind', 'facade', '--namespace', 'Pyz', '--method', 'testGivenValidPickerWhenSavingThenPickerIsStored', '--helper', 'Picker'],
];

foreach ($runs as $name => $arguments) {
    [$exitCode, $output] = runCommand(array_merge([PHP_BINARY, SKELETON_SCRIPT], $arguments), $project);
    check($name . ': the generator writes the files', in_array($exitCode, [0, 1], true) && strpos($output, 'written') !== false, $output);
}

$written = array_merge(phpFiles($project . '/tests/AcmeTest'), phpFiles($project . '/tests/PyzTest'));
$kinds = ['FacadeTest.php', 'PluginTest.php', 'ConsoleTest.php', 'PublishAndSynchronizeTest.php', 'PickerTest.php', 'Tester.php', 'PickerHelper.php'];
$found = array_filter($kinds, static function (string $suffix) use ($written): bool {
    foreach ($written as $file) {
        if (substr($file, -strlen($suffix)) === $suffix) {
            return true;
        }
    }

    return false;
});
check('the run wrote a test class of each kind, a tester and a helper', count($found) === count($kinds), implode("\n", $written));

echo "check the written PHP files with the PHP 7.4 checker\n";
[$exitCode, $output] = runCommand(array_merge([PHP_BINARY, CHECK_SCRIPT], $written), $project);
check('php74-check reports OK for ' . count($written) . ' written file(s)', $exitCode === 0 && strpos($output, 'php74-check: OK ' . count($written) . ' file(s)') !== false, $output);

removeTree($temporary);

echo "\n" . ($count - $failures) . '/' . $count . " passed\n";

exit($failures > 0 ? 1 : 0);

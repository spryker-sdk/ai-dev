<?php

/**
 * Copyright © 2016-present Spryker Systems GmbH. All rights reserved.
 * Use of this software requires acceptance of the Evaluation License Agreement. See LICENSE file.
 */

declare(strict_types=1);

// The data-import generator writes PHP code into the project: the code must run on the PHP version of the
// project. The test renders the module for a copy of the data-import fixture project with a PHP version in
// composer.json or in a deploy file, and checks the output with bin/php74-check.php.

const GENERATOR = __DIR__ . '/../../plugins/spryker-ai-dev-sdk/skills/data-import/scripts/data-import.php';
const CHECKER = __DIR__ . '/../../bin/php74-check.php';
const FIXTURE = __DIR__ . '/../plugins/spryker-ai-dev-sdk/skills/data-import/scripts/fixtures/data-import/project';
/**
 * @var string
 */
const MODULE = 'src/Pyz/Zed/PickerDataImport';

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
    mkdir($to, 0777, true);
    $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($from, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);

    foreach ($items as $item) {
        $target = $to . '/' . substr($item->getPathname(), strlen($from) + 1);
        $item->isDir() ? mkdir($target, 0777, true) : copy($item->getPathname(), $target);
    }
}

/**
 * A copy of the fixture project with the given composer.json and extra files.
 *
 * @param array<string, mixed> $composer
 * @param array<string, string> $files
 */
function project(string $name, array $composer, array $files = []): string
{
    global $tmp;
    $dir = $tmp . '/' . $name;
    copyTree(FIXTURE, $dir);
    rename($dir . '/vendor.fixture', $dir . '/vendor');
    file_put_contents($dir . '/composer.json', json_encode(['name' => 'fixture/data-import-project'] + $composer, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

    foreach ($files as $path => $content) {
        file_put_contents($dir . '/' . $path, $content);
    }

    return $dir;
}

/**
 * @return array{0: int, 1: string} exit code and output
 */
function generate(string $project): array
{
    return runCommand([PHP_BINARY, GENERATOR, '--module', 'Picker', '--table', 'pyz_picker', '--lookup', 'fk_company=key', '--yml', 'data/import/common/minimal.yml'], $project);
}

/**
 * @return array{0: int, 1: string} exit code and output
 */
function checkPhp74(string $project): array
{
    return runCommand([PHP_BINARY, CHECKER, $project . '/' . MODULE, $project . '/src/Pyz/Zed/DataImport/DataImportDependencyProvider.php'], $project);
}

$tmp = sys_get_temp_dir() . '/php74_data_import_' . getmypid();
mkdir($tmp, 0777, true);
$tmp = (string)realpath($tmp);

echo "a project on PHP 7.4 (composer.json config.platform.php)\n";
$project = project('php74', ['require' => ['php' => '>=8.2'], 'config' => ['platform' => ['php' => '7.4.33']]]);
[$code, $output] = generate($project);
check('the generator exits 0', $code === 0, $output);
check('the output names the version and its source', str_contains($output, 'php: 7.4 from composer.json config.platform.php 7.4.33'), $output);
[$code, $output] = checkPhp74($project);
check('the module and the edited dependency provider pass bin/php74-check.php', $code === 0 && str_contains($output, 'php74-check: OK 10 file(s)'), $output);
$config = (string)file_get_contents($project . '/' . MODULE . '/PickerDataImportConfig.php');
check('the import type constant has a @var string doc block and no type', str_contains($config, "    /**\n     * @var string\n     */\n    public const IMPORT_TYPE_PICKER = 'picker';"), $config);
$dataSet = (string)file_get_contents($project . '/' . MODULE . '/Business/DataSet/PickerDataSetInterface.php');
check('each DataSet constant has a @var string doc block and no type', substr_count($dataSet, "     * @var string\n     */\n    public const ") === 8 && !str_contains($dataSet, 'const string'), $dataSet);
$validator = (string)file_get_contents($project . '/' . MODULE . '/Business/DataImport/PickerDataImportStep/PickerRequiredFieldValidatorStep.php');
check('the required fields constant has no type', str_contains($validator, 'protected const REQUIRED_FIELDS = ['), $validator);

echo "a project on PHP 8.3\n";
$project = project('php83', ['config' => ['platform' => ['php' => '8.3.14']]]);
[$code, $output] = generate($project);
check('the generator exits 0', $code === 0, $output);
check('the output names the version and its source', str_contains($output, 'php: 8.3 from composer.json config.platform.php 8.3.14'), $output);
$config = (string)file_get_contents($project . '/' . MODULE . '/PickerDataImportConfig.php');
check('typed class constants', str_contains($config, "    public const string IMPORT_TYPE_PICKER = 'picker';") && !str_contains($config, '@var string'), $config);
[$code, $output] = checkPhp74($project);
check('the only PHP 8 feature is the typed class constant', $code === 1 && str_contains($output, 'typed class constant') && !str_contains($output, 'trailing comma'), $output);

echo "a project on PHP 7.3 is refused\n";
$project = project('php73', ['config' => ['platform' => ['php' => '7.3.33']]]);
[$code, $output] = generate($project);
check('the generator exits 2 and names the version and PHP 7.4', $code === 2 && str_contains($output, 'PHP 7.3') && str_contains($output, 'PHP 7.4 or newer'), $output);
check('no module file is written', !is_dir($project . '/' . MODULE), $output);

echo "the other version sources\n";
$project = project('require', ['require' => ['php' => '^7.4 || ^8.0']]);
[$code, $output] = generate($project);
check('composer.json require.php: the lowest version it allows', $code === 0 && str_contains($output, 'php: 7.4 from composer.json require.php') && checkPhp74($project)[0] === 0, $output);
$project = project('require82', ['require' => ['php' => '>=8.2']]);
[$code, $output] = generate($project);
check('require.php >=8.2: untyped constants (typed ones need PHP 8.3)', $code === 0 && checkPhp74($project)[0] === 0, $output);
$project = project('deploy', [], ['deploy.dev.yml' => "image:\n    tag: spryker/php:8.3-alpine3.20\n", 'deploy.yml' => "image:\n    tag: spryker/php:8.4\n"]);
[$code, $output] = generate($project);
check('no version in composer.json: the lowest spryker/php image of the deploy files', $code === 0 && str_contains($output, 'php: 8.3 from deploy.dev.yml') && str_contains((string)file_get_contents($project . '/' . MODULE . '/PickerDataImportConfig.php'), 'const string'), $output);
$project = project('none', []);
[$code, $output] = generate($project);
check('no version anywhere: the PHP 7.4 form, and the output says so', $code === 0 && str_contains($output, 'php: no version found') && checkPhp74($project)[0] === 0, $output);

exec('rm -rf ' . escapeshellarg($tmp));
echo "\n{$count} checks, {$failures} failed\n";
exit($failures === 0 ? 0 : 1);

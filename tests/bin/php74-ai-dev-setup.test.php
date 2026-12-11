<?php

/**
 * Copyright © 2016-present Spryker Systems GmbH. All rights reserved.
 * Use of this software requires acceptance of the Evaluation License Agreement. See LICENSE file.
 */

declare(strict_types=1);

// The PHP code that setup.php of the ai-dev-setup skill writes into a project must run on PHP 7.4: the `use` lines and
// the class_exists()-guarded registrations that `install --wire` adds to ConsoleDependencyProvider.php. The test runs
// install --wire for a fixture project that declares PHP 7.4, in three forms of the provider (no import, an import
// with an alias, a short name that another class takes), and checks each edited file with bin/php74-check.php.
// It needs vendor/ for the checker.

const ROOT = __DIR__ . '/../..';
const CHECK_SCRIPT = ROOT . '/bin/php74-check.php';
const SETUP_SCRIPT = ROOT . '/plugins/spryker-ai-dev-sdk/skills/ai-dev-setup/scripts/setup.php';
const FIXTURES = ROOT . '/tests/plugins/spryker-ai-dev-sdk/skills/ai-dev-setup/scripts/fixtures/setup';

/**
 * @var string The file that install --wire edits.
 */
const PROVIDER = 'src/Pyz/Zed/Console/ConsoleDependencyProvider.php';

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
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cwd, ['PATH' => (string)getenv('PATH')]);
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

function removeTree(string $directory): void
{
    $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);

    foreach ($items as $item) {
        $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
    }

    rmdir($directory);
}

/**
 * A fresh fixture project that declares PHP 7.4, with the provider changed by $edit.
 */
function project(string $directory, callable $edit): string
{
    copyTree(FIXTURES . '/project', $directory);
    copy(FIXTURES . '/composer.lock.json', $directory . '/composer.lock');
    $composer = json_decode((string)file_get_contents($directory . '/composer.json'), true);
    $composer['require']['php'] = '>=7.4';
    $composer['config']['platform']['php'] = '7.4.33';
    file_put_contents($directory . '/composer.json', json_encode($composer, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
    file_put_contents($directory . '/' . PROVIDER, $edit((string)file_get_contents($directory . '/' . PROVIDER)));

    return $directory;
}

$temporary = sys_get_temp_dir() . '/php74_ai_dev_setup_' . getmypid();
$cases = [
    'no import' => [
        static function (string $source): string {
            return $source;
        },
        4,
        ['use SprykerSdk\\Zed\\AiDev\\Communication\\Console\\McpServerConsole;', 'if (class_exists(McpServerConsole::class)) {', '$commands[] = new McpServerConsole();'],
    ],
    'an import with an alias' => [
        static function (string $source): string {
            return str_replace("use Spryker\\Zed\\Kernel\\Container;\n", "use Spryker\\Zed\\Kernel\\Container;\nuse SprykerSdk\\Zed\\AiDev\\Communication\\Console\\AiToolSetupConsole as AiSetup;\n", $source);
        },
        3,
        ['if (class_exists(AiSetup::class)) {', '$commands[] = new AiSetup();'],
    ],
    'a short name that another class takes' => [
        static function (string $source): string {
            return str_replace("use Spryker\\Zed\\Kernel\\Container;\n", "use Pyz\\Zed\\Mcp\\Communication\\Console\\McpServerConsole;\nuse Spryker\\Zed\\Kernel\\Container;\n", $source);
        },
        3,
        ['if (class_exists(\\SprykerSdk\\Zed\\AiDev\\Communication\\Console\\McpServerConsole::class)) {', '$commands[] = new \\SprykerSdk\\Zed\\AiDev\\Communication\\Console\\McpServerConsole();'],
    ],
];

foreach ($cases as $name => [$edit, $lines, $expected]) {
    echo "install --wire in a PHP 7.4 project: {$name}\n";
    $project = project($temporary . '/' . md5($name) . '/project', $edit);

    [$exitCode, $output] = runCommand([PHP_BINARY, CHECK_SCRIPT, $project . '/' . PROVIDER], $project);
    check('the provider passes the checker before the edit', $exitCode === 0, $output);

    [$exitCode, $output] = runCommand([PHP_BINARY, SETUP_SCRIPT, 'install', '--wire'], $project);
    check("install --wire adds {$lines} line(s)", strpos($output, 'wired in ' . PROVIDER . ": {$lines} line(s) added") !== false, $output);

    $after = (string)file_get_contents($project . '/' . PROVIDER);
    $missing = array_filter($expected, static function (string $line) use ($after): bool {
        return strpos($after, $line) === false;
    });
    check('the edited provider holds the added code', $missing === [], implode("\n", $missing) . "\n" . $after);

    [$exitCode, $output] = runCommand([PHP_BINARY, CHECK_SCRIPT, $project . '/' . PROVIDER], $project);
    check('php74-check: the edited provider is OK', $exitCode === 0 && strpos($output, 'php74-check: OK 1 file(s)') !== false, $output);
}

removeTree($temporary);

echo "\n{$count} checks, {$failures} failed\n";
exit($failures === 0 ? 0 : 1);

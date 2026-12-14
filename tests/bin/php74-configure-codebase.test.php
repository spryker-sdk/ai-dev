<?php

/**
 * Copyright © 2016-present Spryker Systems GmbH. All rights reserved.
 * Use of this software requires acceptance of the Evaluation License Agreement. See LICENSE file.
 */

declare(strict_types=1);

// The PHP code that namespace.php of the configure-codebase skill writes into a project must run on PHP 7.4: the
// PROJECT_NAMESPACES edits of config/Shared/config_default*.php, the sourceDirectories() edits of the API Platform
// configs and the seed cests. The test runs register and seed for a fixture project that declares PHP 7.4 and
// checks the edited and written PHP files with bin/php74-check.php. The templates hold {{...}} placeholders, so
// only the rendered files parse. It needs vendor/ for the checker.

const ROOT = __DIR__ . '/../..';
const CHECK_SCRIPT = ROOT . '/bin/php74-check.php';
const NAMESPACE_SCRIPT = ROOT . '/plugins/spryker-ai-dev-sdk/skills/configure-codebase/scripts/namespace.php';
const FIXTURE_PROJECT = ROOT . '/tests/plugins/spryker-ai-dev-sdk/skills/configure-codebase/scripts/fixtures/namespace/project';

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

$temporary = sys_get_temp_dir() . '/php74_configure_codebase_' . getmypid();
$project = $temporary . '/project';
copyTree(FIXTURE_PROJECT, $project);

// The composer.json stays in Composer's own format, so register can add the autoload entries.
$composer = json_decode((string)file_get_contents($project . '/composer.json'), true);
$composer['config']['platform']['php'] = '7.4.33';
file_put_contents($project . '/composer.json', json_encode($composer, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");

// One API Platform config with the inline array form, next to the multi-line form of the fixture.
file_put_contents($project . '/config/Glue/packages/spryker_api_platform.php', <<<'PHP'
<?php

declare(strict_types = 1);

use Spryker\ApiPlatform\SprykerApiPlatformConfig;

return static function (SprykerApiPlatformConfig $sprykerApiPlatform): void {
    $sprykerApiPlatform->sourceDirectories(['src/Pyz', 'vendor/spryker', 'vendor/spryker-shop']);
};

PHP);

$edited = [
    'config/Shared/config_default.php',
    'config/Shared/config_default-ci.php',
    'config/Shared/config_default-docker.dev.php',
    'config/Glue/packages/spryker_api_platform.php',
    'config/GlueBackend/packages/spryker_api_platform.php',
    'config/GlueStorefront/packages/spryker_api_platform.php',
];
$before = [];

foreach ($edited as $file) {
    $before[$file] = (string)file_get_contents($project . '/' . $file);
}

echo "register and seed the namespace Acme in a PHP 7.4 project\n";
[$exitCode, $output] = runCommand([PHP_BINARY, NAMESPACE_SCRIPT, 'register', '--namespace', 'Acme'], $project);
check('register exits 0', $exitCode === 0, $output);
[$exitCode, $output] = runCommand([PHP_BINARY, NAMESPACE_SCRIPT, 'seed', '--namespace', 'Acme'], $project);
check('seed writes the seed module', strpos($output, 'written: codeception.yml, Example/ExampleCest.php, Example/ProjectNamespaceCest.php') !== false, $output);

$changed = array_filter($edited, static function (string $file) use ($project, $before): bool {
    return (string)file_get_contents($project . '/' . $file) !== $before[$file];
});
check('register edited each config file that assigns a namespace or lists source directories', count($changed) === count($edited), implode("\n", array_diff($edited, $changed)));

$seed = [
    'tests/AcmeTest/Shared/Example/Example/ExampleCest.php',
    'tests/AcmeTest/Shared/Example/Example/ProjectNamespaceCest.php',
];
$written = array_merge($edited, $seed);
$paths = array_map(static function (string $file) use ($project): string {
    return $project . '/' . $file;
}, $written);
check('the seed cests exist', is_file($paths[count($edited)]) && is_file($paths[count($edited) + 1]));

echo "check the edited and written PHP files with the PHP 7.4 checker\n";
[$exitCode, $output] = runCommand(array_merge([PHP_BINARY, CHECK_SCRIPT], $paths), $project);
check('php74-check reports OK for ' . count($paths) . ' file(s)', $exitCode === 0 && strpos($output, 'php74-check: OK ' . count($paths) . ' file(s)') !== false, $output);

removeTree($temporary);

echo "\n" . ($count - $failures) . '/' . $count . " passed\n";

exit($failures > 0 ? 1 : 0);

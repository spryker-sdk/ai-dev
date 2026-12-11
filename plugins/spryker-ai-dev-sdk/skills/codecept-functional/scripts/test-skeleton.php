<?php

/**
 * The test skeleton generator of the codecept-functional skill: writes a Codeception test class for one
 * module from the skill's templates (templates/*.tpl), and the module's codeception.yml, tester and helper
 * when they are absent. The test class carries the group annotations by hand, so a custom <Ns>Test tree
 * runs under `-g` filters too.
 *
 * Usage (from the project root):
 *   php test-skeleton.php --module <Module> --kind facade|plugin|console|publish|unit [--layer <Layer>]
 *                         [--class <TestClass>] [--method <testName>]... [--helper <Entity>] [--namespace <Ns>] [--force]
 *
 * The script writes only inside the project (under tests/<Ns>Test/<Layer>/<Module>/), and its detail to
 * .ai-dev/codecept-functional/test-skeleton.md. It refuses to overwrite an existing test class or helper
 * unless --force is given; an existing codeception.yml and tester are kept and checked, never rewritten.
 * It runs no codecept or docker command.
 *
 * Exit codes: 0 written; 1 refused (a file exists) or a hand edit left (a helper missing from an existing
 * suite); 2 the script could not run (usage, no test namespace, no composer.json in the working folder).
 */

declare(strict_types=1);

const TS_DETAIL = '.ai-dev/codecept-functional/test-skeleton.md';
const TS_TEMPLATES = __DIR__ . '/../templates';
const TS_LAYERS = ['Zed', 'Client', 'Service', 'Glue', 'Shared'];
const TS_MAX_LINES = 12;
const TS_HELPER = [
    'locator' => '\\SprykerTest\\Shared\\Testify\\Helper\\LocatorHelper',
    'config' => '\\SprykerTest\\Shared\\Testify\\Helper\\ConfigHelper',
    'dependency' => '\\SprykerTest\\Shared\\Testify\\Helper\\DependencyHelper',
    'cleanup' => '\\SprykerTest\\Shared\\Testify\\Helper\\DataCleanupHelper',
    'business' => '\\SprykerTest\\Zed\\Testify\\Helper\\Business\\BusinessHelper',
    'communication' => '\\SprykerTest\\Zed\\Testify\\Helper\\Communication\\CommunicationHelper',
    'transaction' => '\\SprykerTest\\Shared\\Propel\\Helper\\TransactionHelper',
    'console' => '\\SprykerTest\\Zed\\Console\\Helper\\ConsoleHelper',
    'publish' => '\\SprykerTest\\Zed\\Publisher\\Helper\\PublishAndSynchronizeHelper',
    'event' => '\\SprykerTest\\Zed\\EventBehavior\\Helper\\EventBehaviorHelper',
    'queue' => '\\SprykerTest\\Client\\Queue\\Helper\\QueueHelper',
    'storage' => '\\SprykerTest\\Client\\Storage\\Helper\\StorageHelper',
    'search' => '\\SprykerTest\\Client\\Search\\Helper\\SearchHelper',
];
/** kind => [suite, sub-directory under the suite, default class suffix, helper keys, layers] */
const TS_KINDS = [
    'facade' => ['Business', 'Facade', 'FacadeTest', ['config', 'dependency', 'cleanup', 'business', 'transaction'], ['Zed']],
    'plugin' => ['Communication', 'Plugin', 'PluginTest', ['config', 'dependency', 'cleanup', 'business', 'communication', 'transaction'], ['Zed']],
    'console' => ['Communication', 'Console', 'ConsoleTest', ['config', 'dependency', 'cleanup', 'business', 'communication', 'transaction', 'console'], ['Zed']],
    'publish' => ['Communication', 'Plugin', 'PublishAndSynchronizeTest', ['config', 'dependency', 'cleanup', 'business', 'communication', 'transaction', 'publish', 'event', 'queue', 'storage', 'search'], ['Zed']],
    'unit' => ['Business', '', 'Test', ['config', 'dependency'], ['Client', 'Service', 'Glue', 'Shared']],
];

const TS_HELP = <<<'HELP'
Usage (from the project root):
  php test-skeleton.php --module <Module> --kind <kind> [--layer <Layer>] [--class <TestClass>]
                        [--method <testName>]... [--helper <Entity>] [--namespace <Ns>] [--force]

Kinds (suite, folder, helpers enabled in a new suite):
  facade   Zed  Business/Facade/<Module>FacadeTest            Testify, BusinessHelper, TransactionHelper
  plugin   Zed  Communication/Plugin/<Module>PluginTest       + CommunicationHelper
  console  Zed  Communication/Console/<Module>ConsoleTest     + ConsoleHelper
  publish  Zed  Communication/Plugin/<Module>PublishAndSynchronizeTest
                                                              + PublishAndSynchronize, EventBehavior, Queue,
                                                                Storage and Search helpers
  unit     Client, Service, Glue or Shared (--layer)  Business/<Module>Test   Testify only
Every new suite also enables Asserts, Environment and LocatorHelper with projectNamespaces.

Files, under tests/<Ns>Test/<Layer>/<Module>/:
  <suite>/<folder>/<Class>.php   the test class: hand-written group annotations (<Ns>Test, <Layer>,
                                 <Module>, the folders, the class), a typed $tester, one method per
                                 --method with Arrange/Act/Assert comments and markTestIncomplete()
  _support/<Module><Suite>Tester.php   when absent (getFacade()/getFactory() annotations for Zed)
  codeception.yml                when absent; an existing one gets the suite appended when it has none,
                                 and is checked for the kind's helpers
  _support/Helper/<Module>Helper.php   with --helper <Entity>: have<Entity>(), enabled in a new suite

<Ns>: --namespace, else the one custom <Ns>Test\\ entry of composer.json autoload-dev.psr-4, else Pyz
when PyzTest\\ is there. projectNamespaces is ['<Ns>', 'Pyz'] for a custom namespace, ['Pyz'] for Pyz.
--method names must start with "test". An existing test class or helper stops the run (--force replaces
them). Each written PHP file is checked with the PHP tokenizer.

Output: at most 12 lines; the detail goes to .ai-dev/codecept-functional/test-skeleton.md.

Exit codes: 0 written; 1 refused or a hand edit left; 2 the script could not run.

HELP;

// --- helpers ---------------------------------------------------------------------------------------

function ts_fail(string $message): int
{
    fwrite(STDERR, $message . "\n");

    return 2;
}

function ts_render(string $template, array $values): string
{
    return strtr((string) file_get_contents(TS_TEMPLATES . '/' . $template), $values);
}

/** Sort the use block after the namespace line: a namespace separator sorts before any letter. */
function ts_sort_uses(string $code): string
{
    return (string) preg_replace_callback('/(?:^use [^;\n]+;\n)+/m', static function (array $m): string {
        $lines = array_values(array_unique(array_filter(explode("\n", $m[0]))));
        usort($lines, static fn (string $a, string $b): int => strcmp(strtolower(str_replace('\\', ' ', $a)), strtolower(str_replace('\\', ' ', $b))));

        return implode("\n", $lines) . "\n";
    }, $code, 1);
}

function ts_parses(string $code): bool
{
    try {
        PhpToken::tokenize($code, TOKEN_PARSE);

        return true;
    } catch (ParseError) {
        return false;
    }
}

/**
 * The test namespace from composer.json autoload-dev.psr-4.
 *
 * @return array{ns: ?string, error: ?string}
 */
function ts_test_namespace(string $root): array
{
    $composer = json_decode((string) file_get_contents($root . '/composer.json'), true);
    $psr4 = is_array($composer) ? ($composer['autoload-dev']['psr-4'] ?? []) : [];
    $custom = [];
    $pyz = false;
    foreach (array_keys(is_array($psr4) ? $psr4 : []) as $prefix) {
        if (preg_match('/^([A-Z][A-Za-z0-9]*)Test\\\\$/', (string) $prefix, $m) !== 1 || $m[1] === 'Spryker') {
            continue;
        }
        if ($m[1] === 'Pyz') {
            $pyz = true;
        } else {
            $custom[] = $m[1];
        }
    }
    if (count($custom) === 1) {
        return ['ns' => $custom[0], 'error' => null];
    }
    if (count($custom) > 1) {
        return ['ns' => null, 'error' => 'composer.json autoload-dev has several test namespaces (' . implode(', ', array_map(static fn (string $c): string => "{$c}Test", $custom)) . '): give --namespace'];
    }
    if ($pyz) {
        return ['ns' => 'Pyz', 'error' => null];
    }

    return ['ns' => null, 'error' => 'composer.json autoload-dev.psr-4 has no <Ns>Test\\ entry: give --namespace'];
}

/**
 * @param list<string> $lines
 * @param list<string> $detail
 */
function ts_finish(string $root, array $lines, array $detail, int $exit): int
{
    @mkdir(dirname($root . '/' . TS_DETAIL), 0777, true);
    file_put_contents($root . '/' . TS_DETAIL, '# codecept-functional test-skeleton — ' . date('Y-m-d H:i:s') . "\n\n" . implode("\n", array_map(static fn (string $l): string => "- {$l}", array_merge($lines, $detail))) . "\n");
    if (count($lines) > TS_MAX_LINES - 1) {
        $more = count($lines) - (TS_MAX_LINES - 2);
        $lines = array_slice($lines, 0, TS_MAX_LINES - 2);
        $lines[] = "… {$more} more line(s) in " . TS_DETAIL;
    }
    echo implode("\n", $lines) . "\ndetail: " . TS_DETAIL . "\n";

    return $exit;
}

/**
 * @param list<string> $helpers module lines (FQCN, optionally followed by a config block)
 */
function ts_suite_block(string $suite, string $tester, array $helpers): string
{
    return rtrim(ts_render('suite.yml.tpl', [
        '{{SUITE}}' => $suite,
        '{{TESTER}}' => $tester,
        '{{HELPERS}}' => implode("\n", array_map(static fn (string $h): string => '                - ' . $h, $helpers)),
    ]), "\n") . "\n";
}

// --- main ------------------------------------------------------------------------------------------

/**
 * @param list<string> $argv
 */
function ts_main(array $argv): int
{
    $args = array_slice($argv, 1);
    if ($args === [] || array_intersect($args, ['--help', '-h', 'help']) !== []) {
        echo TS_HELP;

        return $args === [] ? 2 : 0;
    }
    $o = ['module' => null, 'kind' => null, 'layer' => null, 'class' => null, 'helper' => null, 'namespace' => null, 'force' => false, 'methods' => []];
    $values = ['--module' => 'module', '--kind' => 'kind', '--layer' => 'layer', '--class' => 'class', '--helper' => 'helper', '--namespace' => 'namespace'];
    for ($i = 0, $n = count($args); $i < $n; $i++) {
        $arg = $args[$i];
        if ($arg === '--method' && isset($args[$i + 1])) {
            $o['methods'][] = $args[++$i];
        } elseif (isset($values[$arg]) && isset($args[$i + 1])) {
            $o[$values[$arg]] = $args[++$i];
        } elseif ($arg === '--force') {
            $o['force'] = true;
        } else {
            return ts_fail("Unknown or incomplete argument {$arg}. Run: php test-skeleton.php --help");
        }
    }
    $root = (string) realpath((string) getcwd());
    if (!is_file($root . '/composer.json')) {
        return ts_fail("No composer.json in {$root}: run from the project root.");
    }
    foreach (['module', 'class', 'helper', 'namespace'] as $name) {
        if ($o[$name] !== null && preg_match('/^[A-Z][A-Za-z0-9]*$/', $o[$name]) !== 1) {
            return ts_fail("--{$name} {$o[$name]} is not CamelCase.");
        }
    }
    if ($o['module'] === null || $o['kind'] === null) {
        return ts_fail('--module <Module> and --kind <kind> are required.');
    }
    if (!isset(TS_KINDS[$o['kind']])) {
        return ts_fail("--kind {$o['kind']} is not one of " . implode(', ', array_keys(TS_KINDS)) . '.');
    }
    [$suite, $folder, $suffix, $helperKeys, $layers] = TS_KINDS[$o['kind']];
    $layer = $o['layer'] ?? $layers[0];
    if (!in_array($layer, $layers, true)) {
        return ts_fail("--kind {$o['kind']} takes --layer " . implode(' or ', $layers) . ", not {$layer}.");
    }
    foreach ($o['methods'] as $method) {
        if (preg_match('/^test[A-Z][A-Za-z0-9]*$/', $method) !== 1) {
            return ts_fail("--method {$method} must start with \"test\" and be camelCase, e.g. testGivenXWhenYThenZ.");
        }
    }
    if ($o['class'] !== null && !str_ends_with($o['class'], 'Test')) {
        return ts_fail("--class {$o['class']} must end with Test.");
    }
    if ($o['namespace'] === null) {
        $resolved = ts_test_namespace($root);
        if ($resolved['ns'] === null) {
            return ts_fail((string) $resolved['error']);
        }
        $o['namespace'] = $resolved['ns'];
    }
    $ns = $o['namespace'];
    $module = $o['module'];
    $srcNs = $ns;
    foreach (array_unique([$ns, 'Pyz']) as $candidate) {
        if (is_dir("{$root}/src/{$candidate}/{$layer}/{$module}")) {
            $srcNs = $candidate;
            break;
        }
    }
    $testRootNs = "{$ns}Test\\{$layer}\\{$module}";
    $base = "tests/{$ns}Test/{$layer}/{$module}";
    $tester = "{$module}{$suite}Tester";
    $class = $o['class'] ?? $module . $suffix;
    $dirParts = array_values(array_filter([$suite, $folder]));
    $testNs = $testRootNs . '\\' . implode('\\', $dirParts);
    $testPath = "{$base}/" . implode('/', $dirParts) . "/{$class}.php";
    $helperPath = "{$base}/_support/Helper/{$module}Helper.php";
    $testerPath = "{$base}/_support/{$tester}.php";
    $ymlPath = "{$base}/codeception.yml";

    $targets = [$testPath];
    if ($o['helper'] !== null) {
        $targets[] = $helperPath;
    }
    $existing = array_values(array_filter($targets, static fn (string $p): bool => is_file($root . '/' . $p)));
    if ($existing !== [] && !$o['force']) {
        return ts_finish($root, ['refused: ' . implode(', ', $existing) . ' exist(s) — nothing written; --force replaces the test class and helper'], [], 1);
    }

    // Helpers of a new suite.
    $environment = is_file("{$root}/tests/PyzTest/Shared/Testify/_support/Helper/Environment.php") ? '\\PyzTest\\Shared\\Testify\\Helper\\Environment' : '\\SprykerTest\\Shared\\Testify\\Helper\\Environment';
    $projectNamespaces = $ns === 'Pyz' ? "['Pyz']" : "['{$ns}', 'Pyz']";
    $helpers = ['Asserts', $environment, TS_HELPER['locator'] . ":\n                    projectNamespaces: {$projectNamespaces}"];
    foreach ($helperKeys as $key) {
        $helpers[] = TS_HELPER[$key];
    }
    $projectHelper = "\\{$testRootNs}\\Helper\\{$module}Helper";
    if ($o['helper'] !== null) {
        $helpers[] = $projectHelper;
    }

    // Files.
    $files = [];
    $groups = array_merge(["{$ns}Test", $layer, $module], $dirParts, [$class]);
    $methods = '';
    foreach ($o['methods'] as $method) {
        $methods .= ts_render('test-method.php.tpl', ['{{METHOD}}' => $method]);
    }
    $files[$testPath] = ts_sort_uses(ts_render('Test.php.tpl', [
        '{{TEST_NS}}' => $testNs, '{{TEST_ROOT_NS}}' => $testRootNs, '{{TESTER}}' => $tester, '{{CLASS}}' => $class,
        '{{GROUPS}}' => implode("\n", array_map(static fn (string $g): string => " * @group {$g}", $groups)),
        '{{METHODS}}' => $methods,
    ]));
    if ($o['helper'] !== null) {
        $files[$helperPath] = ts_render('Helper.php.tpl', [
            '{{TEST_ROOT_NS}}' => $testRootNs, '{{MODULE}}' => $module, '{{ENTITY}}' => $o['helper'], '{{LOCATOR}}' => lcfirst($module),
        ]);
    }
    $created = [];
    if (!is_file($root . '/' . $testerPath)) {
        $testerMethods = $layer === 'Zed'
            ? " * @method \\{$srcNs}\\Zed\\{$module}\\Business\\{$module}BusinessFactory getFactory()\n * @method \\{$srcNs}\\Zed\\{$module}\\Business\\{$module}FacadeInterface getFacade()"
            : ' *';
        $files[$testerPath] = ts_render('Tester.php.tpl', ['{{TEST_ROOT_NS}}' => $testRootNs, '{{TESTER}}' => $tester, '{{TESTER_METHODS}}' => $testerMethods]);
        $created[] = 'tester';
    }
    $lines = [];
    $exit = 0;
    $ymlNote = null;
    $suiteBlock = ts_suite_block($suite, $tester, $helpers);
    if (!is_file($root . '/' . $ymlPath)) {
        $files[$ymlPath] = ts_render('codeception.yml.tpl', ['{{TEST_ROOT_NS}}' => $testRootNs, '{{SUITE}}' => rtrim($suiteBlock, "\n")]);
        $created[] = 'codeception.yml';
    } else {
        $yml = (string) file_get_contents($root . '/' . $ymlPath);
        if (preg_match('/^    ' . $suite . ':\s*$/m', $yml) !== 1) {
            if (preg_match('/^suites:\s*$/m', $yml, $sm, PREG_OFFSET_CAPTURE) === 1 && preg_match('/^\S/m', $yml, $after, 0, (int) $sm[0][1] + strlen($sm[0][0])) !== 1) {
                $files[$ymlPath] = rtrim($yml, "\n") . "\n\n" . $suiteBlock;
                $ymlNote = "codeception.yml: suite {$suite} appended";
            } else {
                $ymlNote = "codeception.yml: no {$suite} suite, and \"suites:\" is not its last key — add the suite by hand (the detail file has the block)";
                $exit = 1;
            }
        } else {
            $missing = [];
            foreach ($helperKeys as $key) {
                if (in_array($key, ['console', 'publish', 'event', 'queue', 'storage', 'search'], true) && !str_contains($yml, TS_HELPER[$key])) {
                    $missing[] = TS_HELPER[$key];
                }
            }
            if ($o['helper'] !== null && !str_contains($yml, $projectHelper)) {
                $missing[] = $projectHelper;
            }
            if ($ns !== 'Pyz' && preg_match('/projectNamespaces:\s*\[\s*[\'"]' . $ns . '[\'"]/', $yml) !== 1) {
                $missing[] = "LocatorHelper projectNamespaces {$projectNamespaces}";
            }
            if ($missing !== []) {
                $ymlNote = "codeception.yml: suite {$suite} lacks " . implode(', ', $missing) . ' — add to its modules.enabled by hand';
                $exit = 1;
            } else {
                $ymlNote = "codeception.yml: suite {$suite} kept";
            }
        }
    }
    foreach ($files as $path => $code) {
        if (str_ends_with($path, '.php') && !ts_parses($code)) {
            return ts_finish($root, ["refused: the generated {$path} does not parse — nothing written"], [], 2);
        }
    }
    foreach ($files as $path => $code) {
        @mkdir(dirname($root . '/' . $path), 0777, true);
        file_put_contents($root . '/' . $path, $code);
    }
    $lines[] = "test: {$testPath} written" . ($existing === [] ? '' : ' (--force)') . ' — ' . count($o['methods']) . ' method(s), groups ' . implode(', ', $groups);
    if ($created !== []) {
        $lines[] = 'created: ' . implode(', ', $created) . " under {$base}";
    }
    if ($o['helper'] !== null) {
        $lines[] = "helper: {$helperPath} — have{$o['helper']}() calls create{$o['helper']}() on the {$module} facade; adjust it to the facade's API";
    }
    if ($ymlNote !== null) {
        $lines[] = $ymlNote;
    }
    $lines[] = "next: docker/sdk testing codecept build -c {$base}, then write the tests";

    return ts_finish($root, $lines, ["suite block for {$suite}:", ...explode("\n", rtrim($suiteBlock))], $exit);
}

if (realpath($argv[0] ?? '') === __FILE__) {
    exit(ts_main($argv));
}

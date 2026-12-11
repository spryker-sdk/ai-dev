<?php

declare(strict_types=1);

const SCRIPT_DIR = __DIR__ . "/../../../../../../plugins/spryker-ai-dev-sdk/skills/spryker-upgrade/scripts";

$failures = 0;
function check(string $name, bool $ok): void
{
    global $failures;
    echo ($ok ? "  ok   " : "  FAIL ") . $name . "\n";
    if (!$ok) {
        $failures++;
    }
}

/** @return array{0: int, 1: string} */
function run_script(string $script, array $args, string $project): array
{
    $env = array_merge(getenv(), ["SPRYKER_PROJECT_ROOT" => $project]);
    $p = proc_open(array_merge([PHP_BINARY, SCRIPT_DIR . "/" . $script], $args), [1 => ["pipe", "w"], 2 => ["pipe", "w"]], $pipes, $project, $env);
    $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);

    return [proc_close($p), $out];
}

function put(string $file, string $content): void
{
    @mkdir(dirname($file), 0775, true);
    file_put_contents($file, $content);
}

function project(): string
{
    $dir = sys_get_temp_dir() . "/up-test-" . bin2hex(random_bytes(4));
    put($dir . "/composer.json", "{}");
    mkdir($dir . "/src/Pyz", 0775, true);

    return $dir;
}

$dir = project();
$state = $dir . '/.spryker-upgrade/state';
put($dir . '/src/Pyz/Zed/A/ADependencyProvider.php', "<?php\nuse Spryker\\Zed\\X\\OldPlugin;\nclass P { f() { return [new OldPlugin()]; } }\n");
put($state . '/plugin-usage-report.json', json_encode(['deprecated' => [[
    'plugin' => 'Spryker\\Zed\\X\\OldPlugin', 'note' => 'Use \\Spryker\\Zed\\X\\NewPlugin instead.', 'usedIn' => ['src/Pyz/Zed/A/ADependencyProvider.php'],
]]]));
[$code, $out] = run_script('deprecations.php', ['table'], $dir);
$data = json_decode((string)file_get_contents($state . '/deprecations.json'), true);
check('table: row with replacement', $code === 0 && ($data['items']['Spryker\\Zed\\X\\OldPlugin']['replacement'] ?? '') === 'Spryker\\Zed\\X\\NewPlugin');
[$code] = run_script('deprecations.php', ['verify'], $dir);
check('verify: item without decision fails', $code === 1);
[$code] = run_script('deprecations.php', ['decide', 'Spryker\\Zed\\X\\OldPlugin', 'defer', '--reason', 'later'], $dir);
check('decide: recorded', $code === 0);
[$code] = run_script('deprecations.php', ['verify'], $dir);
check('verify: deferred and still wired passes', $code === 0);
run_script('deprecations.php', ['decide', 'Spryker\\Zed\\X\\OldPlugin', 'apply', '--reason', 'now'], $dir);
[$code, $out] = run_script('deprecations.php', ['verify'], $dir);
check('verify: applied but still wired fails', $code === 1 && str_contains($out, 'still in'));
put($dir . '/src/Pyz/Zed/A/ADependencyProvider.php', "<?php\nuse Spryker\\Zed\\X\\NewPlugin;\n");
[$code, $out] = run_script('deprecations.php', ['verify'], $dir);
check('verify: applied and swapped without a check of the page or flow fails', $code === 1 && str_contains($out, 'no check of the page or flow'));
$checkArgs = ['--flow', 'storefront order detail', '--evidence', 'verifier: PASS'];
run_script('deprecations.php', array_merge(['check', 'Spryker\\Zed\\X\\OldPlugin', 'passed'], $checkArgs), $dir);
[$code] = run_script('deprecations.php', ['verify'], $dir);
check('verify: applied and swapped passes', $code === 0);

// verify without the table, and table with an empty report
$dir = project();
$state = $dir . '/.spryker-upgrade/state';
[$code] = run_script('deprecations.php', ['verify'], $dir);
check('verify: no deprecations.json is exit 2', $code === 2);
put($state . '/plugin-usage-report.json', '[]');
[$code] = run_script('deprecations.php', ['table'], $dir);
check('table: a report with neither key is exit 2', $code === 2 && !is_file($state . '/deprecations.json'));
put($state . '/plugin-usage-report.json', json_encode(['deprecated' => [['plugin' => 'A\\B', 'note' => 'x']]]));
[$code, $out] = run_script('deprecations.php', ['table'], $dir);
check('table: an entry without usedIn is exit 2 without a PHP error', $code === 2 && !str_contains($out, 'Fatal') && !str_contains($out, 'Warning'));
put($state . '/plugin-usage-report.json', json_encode(['deprecated' => [['plugin' => 'A\\B', 'usedIn' => []]]]));
[$code, $out] = run_script('deprecations.php', ['table'], $dir);
check('table: an entry without note is exit 2 without a PHP warning', $code === 2 && !str_contains($out, 'Warning'));

// apply with a same-name replacement, a V2 name, a comment; and a porting item
$old = 'Spryker\\Zed\\X\\Communication\\Plugin\\FooPlugin';
put($dir . '/src/Pyz/Zed/A/ADependencyProvider.php', "<?php\nuse $old;\n");
put($state . '/plugin-usage-report.json', json_encode([
    'deprecated' => [['plugin' => $old, 'note' => 'Use {@link \\Spryker\\Zed\\Y\\Communication\\Plugin\\FooPlugin} instead.', 'usedIn' => ['src/Pyz/Zed/A/ADependencyProvider.php']]],
    'projectPluginsNeedingPorting' => [['projectPlugin' => 'Pyz\\Zed\\A\\MyPlugin', 'reason' => 'deprecated interface']],
]));
run_script('deprecations.php', ['table'], $dir);
[$code] = run_script('deprecations.php', ['decide', $old, 'keep', '--reason', ' '], $dir);
check('decide: a blank reason is refused', $code === 2);
run_script('deprecations.php', ['decide', $old, 'apply', '--reason', 'x'], $dir);
run_script('deprecations.php', ['decide', 'Pyz\\Zed\\A\\MyPlugin', 'apply', '--reason', 'x'], $dir);
run_script('deprecations.php', array_merge(['check', $old, 'passed'], $checkArgs), $dir);
run_script('deprecations.php', array_merge(['check', 'Pyz\\Zed\\A\\MyPlugin', 'passed'], $checkArgs), $dir);
foreach ([
    'same short name, other namespace' => "<?php\nuse Spryker\\Zed\\Y\\Communication\\Plugin\\FooPlugin;\n",
    'V2 name' => "<?php\nuse Spryker\\Zed\\X\\Communication\\Plugin\\FooPluginV2;\n",
    'comment' => "<?php\n// replaces $old\nuse Spryker\\Zed\\Y\\Communication\\Plugin\\FooPlugin;\n",
] as $case => $code) {
    put($dir . '/src/Pyz/Zed/A/ADependencyProvider.php', $code);
    [$exit, $out] = run_script('deprecations.php', ['verify'], $dir);
    check("verify: apply with $case passes", $exit === 0);
}
check('verify: a porting item is listed as not checked', str_contains($out, 'Not checked') && str_contains($out, 'MyPlugin'));
put($dir . '/src/Pyz/Zed/A/ADependencyProvider.php', "<?php\nclass P { function f() { return [new \\$old()]; } }\n");
[$exit] = run_script('deprecations.php', ['verify'], $dir);
check('verify: apply with the old class by full name still fails', $exit === 1);

// a broken decisions file is exit 2, never OK and never a crash
foreach (['not JSON' => "garbage\n", 'empty object' => '{}', 'items not a map' => '{"items": 3}', 'item without usedIn' => '{"items": {"A\\\\B": {"decision": "apply"}}}', 'unknown decision' => '{"items": {"A\\\\B": {"usedIn": [], "decision": "yes"}}}'] as $case => $body) {
    put($state . '/deprecations.json', $body);
    [$exit, $out] = run_script('deprecations.php', ['verify'], $dir);
    check("verify: deprecations.json '$case' is exit 2 without a PHP error", $exit === 2 && !str_contains($out, 'Fatal') && !str_contains($out, 'Warning'));
}

// group and namespace use forms
run_script('deprecations.php', ['table'], $dir);
run_script('deprecations.php', ['decide', $old, 'apply', '--reason', 'x'], $dir);
run_script('deprecations.php', ['decide', 'Pyz\\Zed\\A\\MyPlugin', 'apply', '--reason', 'x'], $dir);
run_script('deprecations.php', array_merge(['check', 'Pyz\\Zed\\A\\MyPlugin', 'passed'], $checkArgs), $dir);
foreach ([
    'group use' => "<?php\nuse Spryker\\Zed\\X\\Communication\\Plugin\\{FooPlugin, BarPlugin};\nclass P { function f() { return [new FooPlugin()]; } }\n",
    'group use with alias' => "<?php\nuse Spryker\\Zed\\X\\Communication\\Plugin\\{FooPlugin as Old};\n",
    'namespace use' => "<?php\nuse Spryker\\Zed\\X\\Communication\\Plugin;\nclass P { function f() { return [new Plugin\\FooPlugin()]; } }\n",
    'same namespace' => "<?php\nnamespace Spryker\\Zed\\X\\Communication\\Plugin;\nclass P { function f() { return [new FooPlugin()]; } }\n",
    'closure use' => "<?php\nclass P { function f() { \$c = 1; return function () use (\$c) { return [new \\$old()]; }; } }\n",
] as $case => $code) {
    put($dir . '/src/Pyz/Zed/A/ADependencyProvider.php', $code);
    [$exit] = run_script('deprecations.php', ['verify'], $dir);
    check("verify: apply with the old class wired through '$case' fails", $exit === 1);
}
put($dir . '/src/Pyz/Zed/A/ADependencyProvider.php', "<?php\nuse Spryker\\Zed\\X\\Communication\\Plugin\\{FooPlugin, BarPlugin};\n");
run_script('deprecations.php', ['decide', $old, 'keep', '--reason', 'x'], $dir);
[$exit] = run_script('deprecations.php', ['verify'], $dir);
check('verify: keep with a group use is no false alarm', $exit === 0);

// --- recheck 2 ---
$dir = project();
$state = $dir . '/.spryker-upgrade/state';
$old = 'Spryker\\Zed\\X\\Communication\\Plugin\\FooPlugin';
put($dir . '/src/Pyz/Zed/A/ADependencyProvider.php', "<?php\nuse $old;\n");
put($state . '/plugin-usage-report.json', json_encode(['deprecated' => [['plugin' => $old, 'note' => 'Use \\Spryker\\Zed\\Y\\BarPlugin instead.', 'usedIn' => ['src/Pyz/Zed/A/ADependencyProvider.php']]]]));
put($state . '/deprecations.json', '{"items":{}}');
touch($state . '/deprecations.json', time() + 5);
[$code, $out] = run_script('deprecations.php', ['verify'], $dir);
check('verify: an item of the report that is not in the table fails', $code === 1 && str_contains($out, 'not in the table'));
run_script('deprecations.php', ['table'], $dir);
run_script('deprecations.php', ['decide', $old, 'keep', '--reason', 'x'], $dir);
touch($state . '/plugin-usage-report.json', time() + 60);
[$code] = run_script('deprecations.php', ['verify'], $dir);
check('verify: a report written again with the same content passes', $code === 0);
put($state . '/plugin-usage-report.json', json_encode(['deprecated' => [['plugin' => $old, 'note' => 'Use \\Spryker\\Zed\\Y\\BarPlugin instead.', 'usedIn' => ['src/Pyz/Zed/A/ADependencyProvider.php', 'src/Pyz/Zed/B/BDependencyProvider.php']]]]));
[$code, $out] = run_script('deprecations.php', ['verify'], $dir);
check('verify: a report with other usedIn files fails', $code === 1 && str_contains($out, 'differ from the table'));
$table = (string)file_get_contents($state . '/deprecation-table.md');
put($state . '/deprecation-table.md', str_replace(' | | | |', ' | other extension point | order in the stack \\| config | swap |', $table));
run_script('deprecations.php', ['table'], $dir);
$data = json_decode((string)file_get_contents($state . '/deprecations.json'), true);
check('table again: the decision and the hand-filled columns stay', ($data['items'][$old]['decision'] ?? null) === 'keep'
    && str_contains((string)file_get_contents($state . '/deprecation-table.md'), '| other extension point | order in the stack \\| config | swap |'));
put($state . '/plugin-usage-report.json', json_encode(['deprecated' => [['plugin' => $old, 'note' => 'Use \\Spryker\\Zed\\Y\\BarPlugin instead.', 'usedIn' => ['src/Pyz/Zed/A/ADependencyProvider.php']]]]));
run_script('deprecations.php', ['table'], $dir);
[$code] = run_script('deprecations.php', ['verify'], $dir);
check('verify: a current table with every item decided passes', $code === 0);
run_script('deprecations.php', ['decide', $old, 'apply', '--reason', 'x'], $dir);
run_script('deprecations.php', array_merge(['check', $old, 'passed'], $checkArgs), $dir);
put($dir . '/src/Pyz/Zed/A/ADependencyProvider.php', "<?php\nuse Spryker\\Zed\\Y\\BarPlugin;\n");
put($state . '/plugin-usage-report.json', json_encode(['deprecated' => []]));
run_script('deprecations.php', ['table'], $dir);
$data = json_decode((string)file_get_contents($state . '/deprecations.json'), true);
[$code] = run_script('deprecations.php', ['verify'], $dir);
check('table again: an applied item that left the report stays with its decision, verify passes', ($data['items'][$old]['decision'] ?? null) === 'apply' && $code === 0);
put($dir . '/src/Pyz/Zed/A/ADependencyProvider.php', "<?php\nuse $old;\n");
unlink($state . '/plugin-usage-report.json');
[$code] = run_script('deprecations.php', ['verify'], $dir);
check('verify: no plugin-usage-report.json is exit 2', $code === 2);
put($state . '/plugin-usage-report.json', json_encode(['deprecated' => [['plugin' => $old, 'note' => 'x', 'usedIn' => ['src/Pyz/Zed/A/ADependencyProvider.php']]]]));
touch($state . '/deprecations.json', time() + 180);
// apply with a usedIn file that is gone
run_script('deprecations.php', ['decide', $old, 'apply', '--reason', 'x'], $dir);
touch($state . '/deprecations.json', time() + 240);
rename($dir . '/src/Pyz/Zed/A/ADependencyProvider.php', $dir . '/src/Pyz/Zed/A/ADependencyProviderOld.php');
[$code, $out] = run_script('deprecations.php', ['verify'], $dir);
check('verify: apply with a usedIn file that is gone fails', $code === 1 && str_contains($out, 'not found'));
run_script('deprecations.php', ['decide', $old, 'apply', '--reason', 'provider removed', '--removed', 'src/Pyz/Zed/A/ADependencyProvider.php'], $dir);
touch($state . '/deprecations.json', time() + 300);
[$code] = run_script('deprecations.php', ['verify'], $dir);
check('verify: a recorded removal passes', $code === 0);
// a class name in a string
put($dir . '/src/Pyz/Zed/A/ADependencyProvider.php', "<?php\nclass P { function f() { \$c = \"Spryker\\\\Zed\\\\X\\\\Communication\\\\Plugin\\\\FooPlugin\"; return [new \$c()]; } }\n");
run_script('deprecations.php', ['decide', $old, 'apply', '--reason', 'x'], $dir);
touch($state . '/deprecations.json', time() + 360);
[$code] = run_script('deprecations.php', ['verify'], $dir);
check('verify: the old class named in a string is still a use', $code === 1);

// --- an applied swap whose page or flow check was blocked ---
$dir = project();
$state = $dir . '/.spryker-upgrade/state';
$old = 'Spryker\\Zed\\Sales\\Communication\\Plugin\\OldOrderExpanderPlugin';
put($dir . '/src/Pyz/Zed/Sales/SalesDependencyProvider.php', "<?php\nuse Spryker\\Zed\\Sales\\Communication\\Plugin\\NewOrderExpanderPlugin;\n");
put($state . '/plugin-usage-report.json', json_encode(['deprecated' => [['plugin' => $old, 'note' => 'Use \\Spryker\\Zed\\Sales\\Communication\\Plugin\\NewOrderExpanderPlugin instead.', 'usedIn' => ['src/Pyz/Zed/Sales/SalesDependencyProvider.php']]]]));
run_script('deprecations.php', ['table'], $dir);
run_script('deprecations.php', ['decide', $old, 'defer', '--reason', 'x'], $dir);
[$code] = run_script('deprecations.php', ['check', $old, 'passed', '--flow', 'order detail', '--evidence', 'e'], $dir);
check('check: an item that is not applied is refused', $code === 2);
run_script('deprecations.php', ['decide', $old, 'apply', '--reason', 'x'], $dir);
[$noReason] = run_script('deprecations.php', ['check', $old, 'blocked', '--flow', 'storefront order detail', '--evidence', 'verifier: BLOCKED'], $dir);
[$passedReason] = run_script('deprecations.php', ['check', $old, 'passed', '--flow', 'storefront order detail', '--evidence', 'e', '--reason', 'r'], $dir);
[$noFlow] = run_script('deprecations.php', ['check', $old, 'passed', '--evidence', 'e'], $dir);
check('check: blocked needs --reason, passed takes none, both need --flow', $noReason === 2 && $passedReason === 2 && $noFlow === 2);
[$code] = run_script('deprecations.php', ['check', $old, 'blocked', '--flow', 'storefront order detail', '--evidence', 'verifier: BLOCKED, order list empty', '--reason', 'no order in the database'], $dir);
[$verify, $out] = run_script('deprecations.php', ['verify'], $dir);
check('verify: an applied swap with a blocked check is applied-unverified, listed as not proven -> exit 1', $code === 0 && $verify === 1
    && str_contains($out, 'OldOrderExpanderPlugin is applied-unverified (plugin stack swapped')
    && str_contains((string)file_get_contents($state . '/deprecations-verify.txt'), 'is applied-unverified (plugin stack swapped, storefront order detail not checked: no order in the database): the developer decides')
    && str_contains($out, '- not-proven: OldOrderExpanderPlugin — plugin stack swapped, storefront order detail not checked: no order in the database'));
[$acceptNoReason] = run_script('deprecations.php', ['accept', $old], $dir);
check('accept: needs the developer reason', $acceptNoReason === 2);
[$accept] = run_script('deprecations.php', ['accept', $old, '--reason', 'developer: checks it on staging'], $dir);
[$verify, $out] = run_script('deprecations.php', ['verify'], $dir);
check('verify: an accepted applied-unverified swap passes and stays listed as not proven', $accept === 0 && $verify === 0 && str_contains($out, '- not-proven: OldOrderExpanderPlugin') && str_contains($out, '(accepted: developer: checks it on staging)'));
run_script('deprecations.php', ['table'], $dir);
$data = json_decode((string)file_get_contents($state . '/deprecations.json'), true);
check('table again: the check and the accept stay', ($data['items'][$old]['check']['result'] ?? '') === 'blocked' && ($data['items'][$old]['accepted'] ?? '') !== '');
run_script('deprecations.php', ['check', $old, 'passed', '--flow', 'storefront order detail', '--evidence', 'order seeded; verifier: PASS'], $dir);
[$acceptPassed] = run_script('deprecations.php', ['accept', $old, '--reason', 'r'], $dir);
[$verify, $out] = run_script('deprecations.php', ['verify'], $dir);
check('check passed later: verify passes without a not-proven line; accept is refused', $verify === 0 && !str_contains($out, 'not-proven') && $acceptPassed === 2);
run_script('deprecations.php', ['decide', $old, 'keep', '--reason', 'x'], $dir);
run_script('deprecations.php', ['decide', $old, 'apply', '--reason', 'x'], $dir);
[$verify, $out] = run_script('deprecations.php', ['verify'], $dir);
check('decide: a new decision drops the check', $verify === 1 && str_contains($out, 'no check of the page or flow'));
put($state . '/deprecations.json', json_encode(['items' => [$old => ['usedIn' => [], 'decision' => 'apply', 'check' => 'passed']]]));
[$verify, $out] = run_script('deprecations.php', ['verify'], $dir);
check("verify: a check that is not {result: passed|blocked} is exit 2 without a PHP error", $verify === 2 && !str_contains($out, 'Fatal') && !str_contains($out, 'Warning'));

exit($failures === 0 ? 0 : 1);

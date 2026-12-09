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

exit($failures === 0 ? 0 : 1);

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

exit($failures === 0 ? 0 : 1);

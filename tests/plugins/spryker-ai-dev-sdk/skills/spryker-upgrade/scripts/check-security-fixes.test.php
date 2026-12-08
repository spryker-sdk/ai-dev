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
put($dir . '/composer.lock', json_encode(['packages' => [['name' => 'spryker/a', 'version' => '1.2.0'], ['name' => 'spryker/b', 'version' => '1.0.0']]]));
put($state . '/security-fixes.md', "| SA-1 | spryker/a: 1.1.0 | none | fixed |\n| SA-2 | spryker/zzz: 1.0.0 | none | not affected: not installed |\n");
[$code] = run_script('check-security-fixes.php', [], $dir);
check('lock: correct statuses pass', $code === 0);
put($state . '/security-fixes.md', "| SA-1 | spryker/b: 1.1.0 | none | fixed |\n| SA-3 | broken row | x | fixed |\n");
[$code, $out] = run_script('check-security-fixes.php', [], $dir);
check('lock: module below fixed version and bad row fail', $code === 1 && str_contains($out, 'SA-1') && str_contains($out, 'SA-3'));

// overrides
put($state . '/security-fixes.md', "| SA-1 | spryker/a: 1.1.0 | none | fixed |\n");
put($state . '/old/spryker/a/src/Spryker/Zed/A/Business/Foo.php', "<?php // old\n");
put($dir . '/vendor/spryker/a/src/Spryker/Zed/A/Business/Foo.php', "<?php // new\n");
put($dir . '/src/Pyz/Zed/A/Business/Foo.php', "<?php\nuse Spryker\\Zed\\A\\Business\\Foo as Base;\nuse Spryker\\Zed\\A\\Business\\Foo;\nclass X extends Foo {}\n");
[$code, $out] = run_script('check-security-fixes.php', ['--overrides', '--old-vendor', $state . '/old'], $dir);
check('overrides: changed class extended by project fails', $code === 1 && str_contains($out, 'overridden in src/Pyz/Zed/A/Business/Foo.php'));
put($state . '/security-fixes.md', "| SA-1 | spryker/a: 1.1.0 | none | not fixed: project override src/Pyz/Zed/A/Business/Foo.php |\n");
[$code] = run_script('check-security-fixes.php', ['--overrides', '--old-vendor', $state . '/old'], $dir);
check('overrides: recorded override passes', $code === 0);
unlink($dir . '/src/Pyz/Zed/A/Business/Foo.php');
put($state . '/security-fixes.md', "| SA-1 | spryker/a: 1.1.0 | none | fixed |\n");
[$code] = run_script('check-security-fixes.php', ['--overrides', '--old-vendor', $state . '/old'], $dir);
check('overrides: no override passes', $code === 0);

exit($failures === 0 ? 0 : 1);

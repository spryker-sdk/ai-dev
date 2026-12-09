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

// default baseline: the layout of twig-shadow-map.php snapshot (vendor-baseline/vendor/<package>)
$dir = project();
$state = $dir . '/.spryker-upgrade/state';
put($dir . '/composer.lock', json_encode(['packages' => [['name' => 'spryker-shop/cart-page', 'version' => '2.0.0']]]));
put($state . '/security-fixes.md', "| SA-1 | spryker-shop/cart-page: 2.0.0 | none | fixed |\n");
$twig = 'src/SprykerShop/Yves/CartPage/Theme/default/views/cart/cart.twig';
put($dir . '/vendor/spryker-shop/cart-page/' . $twig, "new\n");
put($dir . '/vendor/spryker-shop/cart-page/src/SprykerShop/Yves/CartPage/Other.php', "<?php // only in new\n");
put($state . '/vendor-baseline/vendor/spryker-shop/cart-page/' . $twig, "old\n");
put($dir . '/src/Pyz/Yves/CartPage/Theme/default/views/cart/cart.twig', "project\n");
[$code, $out] = run_script('check-security-fixes.php', ['--overrides'], $dir);
check('overrides: default baseline of twig-shadow-map is found', $code === 1 && str_contains($out, 'overridden in src/Pyz/Yves/'));
check('overrides: a file without an old copy is not a changed file', !str_contains($out, 'Other.php'));
check('overrides: a Twig-only baseline says that PHP overrides are not checked', str_contains($out, 'has no PHP file'));
// Twig override in another project namespace
mkdir($dir . '/src/Acme', 0775, true);
rename($dir . '/src/Pyz/Yves', $dir . '/src/Acme/Yves');
put($dir . '/config/Shared/config_default.php', "<?php\n\$config[KernelConstants::PROJECT_NAMESPACES] = ['Acme', 'Pyz'];\n");
[$code, $out] = run_script('check-security-fixes.php', ['--overrides'], $dir);
check('overrides: Twig override under src/Acme is found', $code === 1 && str_contains($out, 'overridden in src/Acme/'));
// a fixed row whose package has no old copy
put($dir . '/composer.lock', json_encode(['packages' => [['name' => 'spryker-shop/cart-page', 'version' => '2.0.0'], ['name' => 'spryker/b', 'version' => '1.0.0']]]));
put($dir . '/vendor/spryker/b/src/Spryker/Zed/B/B.php', "<?php\n");
put($state . '/security-fixes.md', "| SA-2 | spryker/b: 1.0.0 | none | fixed |\n");
[$code, $out] = run_script('check-security-fixes.php', ['--overrides'], $dir);
check('overrides: a fixed package without an old copy is a problem', $code === 1 && str_contains($out, 'no old copy of spryker/b'));
[$code] = run_script('check-security-fixes.php', ['--overrides', '--old-vendor'], $dir);
check('overrides: --old-vendor without a value is a usage error', $code === 2);

// the usual PHP override forms
$forms = [
    'alias' => "<?php\nnamespace Pyz\\Zed\\A\\Business\\Model;\nuse Spryker\\Zed\\A\\Business\\Model\\Writer as SprykerWriter;\nclass Writer extends SprykerWriter {}\n",
    'full name' => "<?php\nnamespace Pyz\\Zed\\A\\Business\\Model;\nclass Writer extends \\Spryker\\Zed\\A\\Business\\Model\\Writer {}\n",
    'group use' => "<?php\nnamespace Pyz\\Zed\\A\\Business\\Model;\nuse Spryker\\Zed\\A\\Business\\Model\\{Writer as SprykerWriter, Reader};\nclass Writer extends SprykerWriter {}\n",
    'namespace use' => "<?php\nnamespace Pyz\\Zed\\A\\Business\\Model;\nuse Spryker\\Zed\\A\\Business\\Model as Core;\nclass Writer extends Core\\Writer {}\n",
    'final multi-line' => "<?php\nnamespace Pyz\\Zed\\A\\Business\\Model;\nuse Spryker\\Zed\\A\\Business\\Model\\Writer as SprykerWriter;\nfinal class Writer\n    extends SprykerWriter\n{}\n",
    'other class name' => "<?php\nnamespace Pyz\\Zed\\A\\Business\\Model;\nuse Spryker\\Zed\\A\\Business\\Model\\Writer as BaseWriter;\nclass PyzWriter extends BaseWriter {}\n",
];
foreach ($forms as $name => $code) {
    $dir = project();
    $state = $dir . '/.spryker-upgrade/state';
    put($dir . '/composer.lock', json_encode(['packages' => [['name' => 'spryker/a', 'version' => '1.1.0']]]));
    put($state . '/security-fixes.md', "| SA-1 | spryker/a: 1.1.0 | none | fixed |\n");
    put($state . '/vendor-baseline/spryker/a/src/Spryker/Zed/A/Business/Model/Writer.php', "<?php // old\n");
    put($dir . '/vendor/spryker/a/src/Spryker/Zed/A/Business/Model/Writer.php', "<?php // new\n");
    put($dir . '/src/Pyz/Zed/A/Business/Model/Writer.php', $code);
    [$exit, $out] = run_script('check-security-fixes.php', ['--overrides'], $dir);
    check("overrides: override form '$name' is found", $exit === 1 && str_contains($out, 'overridden in src/Pyz/Zed/A/Business/Model/Writer.php'));
}
// a same-name class that extends something else is no override
put($dir . '/src/Pyz/Zed/A/Business/Model/Writer.php', "<?php\nnamespace Pyz\\Zed\\A\\Business\\Model;\nuse Other\\Writer as W;\n// class Writer extends \\Spryker\\Zed\\A\\Business\\Model\\Writer\nclass Writer extends W {}\n");
[$exit] = run_script('check-security-fixes.php', ['--overrides'], $dir);
check('overrides: a class that extends another parent is no override', $exit === 0);

// header row of the table, and the not-fixed excuse
$dir = project();
$state = $dir . '/.spryker-upgrade/state';
put($dir . '/composer.lock', json_encode(['packages' => [['name' => 'spryker/a', 'version' => '1.2.0']]]));
put($state . '/security-fixes.md', "| Issue | Affected modules | Extra steps | Status |\n|---|---|---|---|\n| SA-1 | spryker/a: 1.1.0 | none | fixed |\n");
[$code, $out] = run_script('check-security-fixes.php', [], $dir);
check('lock: the header row of the table is not a data row', $code === 0);
put($state . '/security-fixes.md', "| SA-1 | spryker/a: 1.1.0 | none | not fixed: no override, just later |\n");
[$code] = run_script('check-security-fixes.php', [], $dir);
check('lock: "override" in a free reason does not excuse a lock at the fixed version', $code === 1);
put($state . '/security-fixes.md', "| SA-1 | spryker/a: 1.1.0 | none | not fixed: project override src/Pyz/X.php |\n");
[$code] = run_script('check-security-fixes.php', [], $dir);
check('lock: a recorded project override excuses the lock', $code === 0);

// a usage error writes nothing
$dir = project();
[$code] = run_script('check-security-fixes.php', [], $dir);
check('no input: exit 2 and no state folder written', $code === 2 && !is_dir($dir . '/.spryker-upgrade'));

// a namespace list that cannot be read is exit 2, not a search of src/Pyz only
$dir = project();
$state = $dir . '/.spryker-upgrade/state';
put($dir . '/composer.lock', json_encode(['packages' => [['name' => 'spryker-shop/cart-page', 'version' => '2.0.0']]]));
put($state . '/security-fixes.md', "| SA-1 | spryker-shop/cart-page: 2.0.0 | none | fixed |\n");
put($dir . '/vendor/spryker-shop/cart-page/src/SprykerShop/Yves/CartPage/Theme/default/views/cart/cart.twig', "new\n");
put($state . '/vendor-baseline/vendor/spryker-shop/cart-page/src/SprykerShop/Yves/CartPage/Theme/default/views/cart/cart.twig', "old\n");
put($dir . '/src/Acme/Yves/CartPage/Theme/default/views/cart/cart.twig', "project\n");
foreach (['env default' => "explode(',', getenv('NS') ?: 'Acme,Pyz')", 'block' => null] as $case => $value) {
    put($dir . '/config/Shared/config_default.php', $value !== null
        ? "<?php\n\$config[KernelConstants::PROJECT_NAMESPACES] = $value;\n"
        : "<?php\n\$config[KernelConstants::PROJECT_NAMESPACES] = ['Pyz'];\nif (getenv('X')) {\n    \$config[KernelConstants::PROJECT_NAMESPACES] = ['Acme', 'Pyz'];\n}\n");
    [$code, $out] = run_script('check-security-fixes.php', ['--overrides'], $dir);
    check("overrides: a namespace list from '$case' is exit 2", $code === 2 && str_contains($out, 'cannot be read'));
}
put($dir . '/config/Shared/config_default.php', "<?php\n\$config[KernelConstants::PROJECT_NAMESPACES] = ['Pyz'];\n\$config[KernelConstants::PROJECT_NAMESPACES][] = 'Acme';\n");
[$code, $out] = run_script('check-security-fixes.php', ['--overrides'], $dir);
check('overrides: an appended namespace is searched', $code === 1 && str_contains($out, 'overridden in src/Acme/'));

// a separator line under the second data row does not drop a row
$dir = project();
$state = $dir . '/.spryker-upgrade/state';
put($dir . '/composer.lock', json_encode(['packages' => [['name' => 'spryker/a', 'version' => '1.2.0']]]));
put($state . '/security-fixes.md', "| SA-1 | spryker/a: 1.1.0 | none | fixed |\n| SA-2 | spryker/a: 1.3.0 | none | fixed |\n|---|---|---|---|\n");
[$code, $out] = run_script('check-security-fixes.php', [], $dir);
check('lock: only the first row of a table can be its header', $code === 1 && str_contains($out, 'SA-2'));

exit($failures === 0 ? 0 : 1);

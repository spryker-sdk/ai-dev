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

/**
 * Writes security-fixes.md with the Security releases line, each `| SA-n |` issue named with its
 * release, and a security feed with the releases.
 */
function sec_md(string $state, string $rows, string $releases = '202603.0', string $range = '202512.0 -> 202605.0'): void
{
    put($state . '/security-fixes.md', "Security releases $range: $releases\n\n" . preg_replace('/^\| (SA-\d+) \|/m', '| $1 (202603.0) |', $rows));
    $items = '';
    foreach (array_merge(['202511.0', '202603.0', '202606.0', '202609.0'], [''] ) as $r) {
        $items .= $r === ''
            ? "<item><title></title><description></description><link>https://docs.spryker.com/docs/about/all/releases/security-releases/security-release-notes-202605.0.html</link></item>\n"
            : "<item><title>Security release notes $r</title><description>Security updates released for version $r</description><link>https://docs.spryker.com/docs/about/all/releases/security-releases/security-release-notes-$r.html</link></item>\n";
    }
    put($state . '/feed-security.xml', "<rss><channel>\n$items</channel></rss>\n");
}

$dir = project();
$state = $dir . '/.spryker-upgrade/state';
put($dir . '/composer.lock', json_encode(['packages' => [['name' => 'spryker/a', 'version' => '1.2.0'], ['name' => 'spryker/b', 'version' => '1.0.0']]]));
sec_md($state, "| SA-1 | spryker/a: 1.1.0 | none | fixed |\n| SA-2 | spryker/zzz: 1.0.0 | none | not affected: not installed |\n");
[$code] = run_script('check-security-fixes.php', [], $dir);
check('lock: correct statuses pass', $code === 0);
sec_md($state, "| SA-1 | spryker/b: 1.1.0 | none | fixed |\n| SA-3 | broken row | x | fixed |\n");
[$code, $out] = run_script('check-security-fixes.php', [], $dir);
check('lock: module below fixed version and bad row fail', $code === 1 && str_contains($out, 'SA-1') && str_contains($out, 'SA-3'));

// overrides
put($state . '/security-fixes.md', "| SA-1 | spryker/a: 1.1.0 | none | fixed |\n");
put($state . '/old/spryker/a/src/Spryker/Zed/A/Business/Foo.php', "<?php\nclass Foo\n{\n    public function run() { return 1; }\n}\n");
put($dir . '/vendor/spryker/a/src/Spryker/Zed/A/Business/Foo.php', "<?php\nclass Foo\n{\n    public function run() { return 2; }\n}\n");
put($dir . '/src/Pyz/Zed/A/Business/Foo.php', "<?php\nuse Spryker\\Zed\\A\\Business\\Foo as Base;\nuse Spryker\\Zed\\A\\Business\\Foo;\nclass X extends Foo { public function run() { return 0; } }\n");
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
    put($state . '/vendor-baseline/spryker/a/src/Spryker/Zed/A/Business/Model/Writer.php', "<?php\nclass Writer { public function write() { return 1; } }\n");
    put($dir . '/vendor/spryker/a/src/Spryker/Zed/A/Business/Model/Writer.php', "<?php\nclass Writer { public function write() { return 2; } }\n");
    put($dir . '/src/Pyz/Zed/A/Business/Model/Writer.php', str_replace('{}', '{ public function write() { return 0; } }', $code));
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
sec_md($state, "| Issue | Affected modules | Extra steps | Status |\n|---|---|---|---|\n| SA-1 | spryker/a: 1.1.0 | none | fixed |\n");
[$code, $out] = run_script('check-security-fixes.php', [], $dir);
check('lock: the header row of the table is not a data row', $code === 0);
sec_md($state, "| SA-1 | spryker/a: 1.1.0 | none | not fixed: no override, just later |\n");
[$code] = run_script('check-security-fixes.php', [], $dir);
check('lock: "override" in a free reason does not excuse a lock at the fixed version', $code === 1);
sec_md($state, "| SA-1 | spryker/a: 1.1.0 | none | not fixed: project override src/Pyz/X.php |\n");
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
sec_md($state, "| SA-1 | spryker/a: 1.1.0 | none | fixed |\n| SA-2 | spryker/a: 1.3.0 | none | fixed |\n|---|---|---|---|\n");
[$code, $out] = run_script('check-security-fixes.php', [], $dir);
check('lock: only the first row of a table can be its header', $code === 1 && str_contains($out, 'SA-2'));

// the Security releases line: every security release after the installed one up to the target
$dir = project();
$state = $dir . '/.spryker-upgrade/state';
put($dir . '/composer.lock', json_encode(['packages' => [['name' => 'spryker/a', 'version' => '1.2.0'], ['name' => 'spryker-feature/spryker-core', 'version' => '202610.0']]]));
put($state . '/composer.lock.before', json_encode(['packages' => [['name' => 'spryker-feature/spryker-core', 'version' => '202512.0']]]));
$rowsAll = "| SA-1 (202603.0) | spryker/a: 1.1.0 | none | fixed |\n| SA-2 (202606.0) | spryker/a: 1.1.0 | none | fixed |\n| SA-3 (202609.0) | spryker/a: 1.1.0 | none | fixed |\n";
sec_md($state, $rowsAll, '202603.0, 202606.0, 202609.0', '202512.0 -> 202610.0');
[$code] = run_script('check-security-fixes.php', [], $dir);
check('releases: every feed release in the range has a row, redirects and image releases are no releases', $code === 0);
sec_md($state, "| SA-2 (202606.0) | spryker/a: 1.1.0 | none | fixed |\n| SA-3 (202609.0) | spryker/a: 1.1.0 | none | fixed |\n", '202606.0, 202609.0', '202512.0 -> 202610.0');
[$code, $out] = run_script('check-security-fixes.php', [], $dir);
check('releases: a feed release in the range that is not listed fails', $code === 1 && str_contains($out, 'security release 202603.0 of the feed'));
sec_md($state, $rowsAll, '202603.0, 202606.0, 202609.0', '202606.0 -> 202610.0');
[$code, $out] = run_script('check-security-fixes.php', [], $dir);
check('releases: a range that starts after the Phase 0 release fails', $code === 1 && str_contains($out, 'composer.lock.before has spryker-feature/* 202512.0'));
sec_md($state, $rowsAll, '202603.0, 202606.0, 202609.0', '202512.0 -> 202609.0');
[$code, $out] = run_script('check-security-fixes.php', [], $dir);
check('releases: a range that ends before the installed target fails', $code === 1 && str_contains($out, 'composer.lock has spryker-feature/* 202610.0'));
sec_md($state, "| SA-1 (202603.0) | spryker/a: 1.1.0 | none | fixed |\n| SA-3 (202609.0) | spryker/a: 1.1.0 | none | fixed |\n", '202603.0, 202606.0, 202609.0', '202512.0 -> 202610.0');
[$code, $out] = run_script('check-security-fixes.php', [], $dir);
check('releases: a listed release without a row fails', $code === 1 && str_contains($out, 'security release 202606.0 has no row'));
sec_md($state, $rowsAll . "| No release | spryker/a: 1.1.0 | none | fixed |\n| Issue 202612.0 | spryker/a: 1.1.0 | none | fixed |\n", '202603.0, 202606.0, 202609.0', '202512.0 -> 202610.0');
[$code, $out] = run_script('check-security-fixes.php', [], $dir);
check('releases: a row without a release, or with an unlisted release, fails', $code === 1 && str_contains($out, 'names no release') && str_contains($out, 'release 202612.0 is not in the Security releases line'));
put($state . '/security-fixes.md', $rowsAll);
[$code, $out] = run_script('check-security-fixes.php', [], $dir);
check('releases: a table without the Security releases line fails', $code === 1 && str_contains($out, 'no line "Security releases'));
sec_md($state, $rowsAll, '202603.0, 202606.0, 202609.0', '202512.0 -> 202610.0');
unlink($state . '/feed-security.xml');
[$code, $out] = run_script('check-security-fixes.php', [], $dir);
check('releases: no saved security feed fails', $code === 1 && str_contains($out, 'no security feed'));
put($state . '/security-fixes.md', "Security releases 202512.0 -> 202610.0: not checked (offline)\n");
[$code] = run_script('check-security-fixes.php', [], $dir);
check('releases: offline without rows passes', $code === 0);
sec_md($state, '', 'none', '202512.0 -> 202602.0');
put($dir . '/composer.lock', json_encode(['packages' => [['name' => 'spryker-feature/spryker-core', 'version' => '202602.0']]]));
[$code] = run_script('check-security-fixes.php', [], $dir);
check('releases: "none" with no feed release in the range passes', $code === 0);

// npm packages and a status per part
$dir = project();
$state = $dir . '/.spryker-upgrade/state';
put($dir . '/composer.lock', json_encode(['packages' => [['name' => 'spryker/gui', 'version' => '5.3.2']]]));
put($dir . '/package-lock.json', json_encode(['lockfileVersion' => 3, 'packages' => [
    '' => ['name' => 'root'],
    'node_modules/@angular/common' => ['version' => '20.3.27'],
    'node_modules/hono' => ['version' => '4.12.34'],
    'node_modules/x/node_modules/hono' => ['version' => '4.12.30'],
]]));
sec_md($state, "| SA-1 | @angular/common: 20.3.27 | none | fixed |\n");
[$code] = run_script('check-security-fixes.php', [], $dir);
check('npm: a scoped npm package at the fixed version passes', $code === 0);
sec_md($state, "| SA-1 | hono: 4.12.34 | none | fixed |\n");
[$code, $out] = run_script('check-security-fixes.php', [], $dir);
check('npm: a nested npm copy below the fixed version fails', $code === 1 && str_contains($out, 'hono 4.12.30 < 4.12.34'));
sec_md($state, "| SA-1 | spryker/gui: 5.3.2, hono: 4.12.34 | none | composer: fixed; npm: not fixed: package-lock not rebuilt |\n");
[$code] = run_script('check-security-fixes.php', [], $dir);
check('npm: a status per part passes', $code === 0);
sec_md($state, "| SA-1 | spryker/gui: 5.3.2, hono: 4.12.34 | none | composer: fixed |\n");
[$code, $out] = run_script('check-security-fixes.php', [], $dir);
check('npm: a status per part without the npm part fails', $code === 1 && str_contains($out, 'no npm part'));
unlink($dir . '/package-lock.json');
sec_md($state, "| SA-1 | @angular/common: 20.3.27 | none | fixed |\n");
[$code, $out] = run_script('check-security-fixes.php', [], $dir);
check('npm: an npm row without package-lock.json fails', $code === 1 && str_contains($out, 'package-lock.json not found'));

// --save-old-vendor: a copy of the old packages before the update
$dir = project();
$state = $dir . '/.spryker-upgrade/state';
put($dir . '/composer.lock', json_encode(['packages' => [['name' => 'spryker/a', 'version' => '1.0.0'], ['name' => 'spryker/b', 'version' => '2.0.0']]]));
put($state . '/security-fixes.md', "| SA-1 (202603.0) | spryker/a: 1.1.0, spryker/b: 2.1.0, spryker/zzz: 1.0.0, @x/y: 1.0.0 | none | |\n");
[$code, $out] = run_script('check-security-fixes.php', ['--save-old-vendor'], $dir);
check('save-old-vendor: no Phase 0 lock is exit 2', $code === 2 && str_contains($out, 'composer.lock.before'));
put($state . '/composer.lock.before', (string)file_get_contents($dir . '/composer.lock'));
put($dir . '/vendor/composer/installed.json', json_encode(['packages' => [['name' => 'spryker/a', 'version' => '1.0.0'], ['name' => 'spryker/b', 'version' => '2.1.0']]]));
put($dir . '/vendor/spryker/a/src/Spryker/Zed/A/Foo.php', "<?php // old\n");
put($dir . '/vendor/spryker/b/src/Spryker/Zed/B/Bar.php', "<?php // already new\n");
[$code, $out] = run_script('check-security-fixes.php', ['--save-old-vendor'], $dir);
check('save-old-vendor: the installed old package is copied', is_file($state . '/old-vendor/spryker/a/src/Spryker/Zed/A/Foo.php'));
check('save-old-vendor: a package that is not at the Phase 0 version is not copied and fails', $code === 1 && str_contains($out, 'spryker/b: vendor/ has 2.1.0') && !is_dir($state . '/old-vendor/spryker/b'));
put($dir . '/vendor/spryker/a/src/Spryker/Zed/A/Foo.php', "<?php // new\n");
put($dir . '/vendor/composer/installed.json', json_encode(['packages' => [['name' => 'spryker/a', 'version' => '1.1.0']]]));
run_script('check-security-fixes.php', ['--save-old-vendor'], $dir);
check('save-old-vendor: an existing copy is kept', (string)file_get_contents($state . '/old-vendor/spryker/a/src/Spryker/Zed/A/Foo.php') === "<?php // old\n");

// --overrides: only a project class that replaces a changed method or constant
$dir = project();
$state = $dir . '/.spryker-upgrade/state';
put($dir . '/composer.lock', json_encode(['packages' => [['name' => 'spryker/a', 'version' => '1.1.0']]]));
put($state . '/security-fixes.md', "| SA-1 (202603.0) | spryker/a: 1.1.0 | none | fixed |\n");
$old = "<?php\nnamespace Spryker\\Zed\\A;\nclass AConfig\n{\n    protected const LIMIT = 5;\n    /** old doc */\n    public function getName() { return 'a'; }\n    public function isSafe() { return false; }\n}\n";
$new = "<?php\nnamespace Spryker\\Zed\\A;\nclass AConfig\n{\n    protected const LIMIT = 3;\n    /** new doc */\n    public function getName()\n    {\n        return 'a';\n    }\n    public function isSafe() { return true; }\n    public function isStrict() { return true; }\n}\n";
put($state . '/old-vendor/spryker/a/src/Spryker/Zed/A/AConfig.php', $old);
put($dir . '/vendor/spryker/a/src/Spryker/Zed/A/AConfig.php', $new);
put($state . '/old-vendor/spryker/a/src/Spryker/Zed/A/ADependencyProvider.php', "<?php\nclass ADependencyProvider { public function getPlugins() { return []; } }\n");
put($dir . '/vendor/spryker/a/src/Spryker/Zed/A/ADependencyProvider.php', "<?php\nclass ADependencyProvider { public function getPlugins() { return [1]; } }\n");
$project = static fn (string $body): string => "<?php\nnamespace Pyz\\Zed\\A;\nuse Spryker\\Zed\\A\\AConfig as SprykerAConfig;\nclass AConfig extends SprykerAConfig\n{\n$body\n}\n";
$cases = [
    'an unchanged method (only layout and doc changed)' => ['public function getName() { return \'b\'; }', 0],
    'a changed method that calls its parent' => ['public function isSafe() { return parent::isSafe() && true; }', 0],
    'a changed method' => ['public function isSafe() { return false; }', 1],
    'a changed constant' => ['protected const LIMIT = 10;', 1],
    'a method the new version added' => ['public function isStrict() { return false; }', 1],
];
foreach ($cases as $case => [$body, $expected]) {
    put($dir . '/src/Pyz/Zed/A/AConfig.php', $project($body));
    [$code, $out] = run_script('check-security-fixes.php', ['--overrides'], $dir);
    check("overrides: $case is " . ($expected === 0 ? 'no problem' : 'an override'), $code === $expected);
}
check('overrides: the problem names the replaced member', str_contains((string)file_get_contents($state . '/security-check.txt'), 'replaces isStrict()'));
put($dir . '/src/Orm/Zed/A/Persistence/SpyA.php', "<?php\nnamespace Orm\\Zed\\A\\Persistence;\nclass SpyA extends \\Spryker\\Zed\\A\\AConfig { public function isSafe() { return false; } }\n");
put($dir . '/src/Pyz/Zed/A/ADependencyProvider.php', "<?php\nnamespace Pyz\\Zed\\A;\nclass ADependencyProvider extends \\Spryker\\Zed\\A\\ADependencyProvider { public function getPlugins() { return []; } }\n");
[$code, $out] = run_script('check-security-fixes.php', ['--overrides'], $dir);
check('overrides: generated Orm classes and DependencyProvider classes are left out', !str_contains($out, 'src/Orm/') && !str_contains($out, 'DependencyProvider'));
put($state . '/security-overrides.md', "| Issue | Override | Review |\n|---|---|---|\n| SA-1 (202603.0) | src/Pyz/Zed/A/AConfig.php | reviewed: isStrict() returns the stricter value of the fix |\n");
[$code] = run_script('check-security-fixes.php', ['--overrides'], $dir);
check('overrides: a reviewed override passes', $code === 0);
put($state . '/security-overrides.md', "| SA-1 (202603.0) | src/Pyz/Zed/A/AConfig.php | not hiding |\n");
[$code] = run_script('check-security-fixes.php', ['--overrides'], $dir);
check('overrides: a review without "reviewed: <why>" does not count', $code === 1);

// the range rule, shared with the release-notes check of check-upgrade-report.php
require_once SCRIPT_DIR . '/check-security-fixes.php';
$dir = project();
$state = $dir . '/.spryker-upgrade/state';
put($dir . '/composer.lock', json_encode(['packages' => [['name' => 'spryker-feature/spryker-core', 'version' => '202610.0']]]));
put($state . '/composer.lock.before', json_encode(['packages' => [['name' => 'spryker-feature/spryker-core', 'version' => '202512.0']]]));
check('range: a range that covers both lock files has no problem', sec_range_problems('Release notes', '202512.0', '202610.0', $state . '/composer.lock.before', $dir . '/composer.lock') === []);
check('range: a later start and an earlier end are both named, with the label', sec_range_problems('Release notes', '202602.0', '202606.0', $state . '/composer.lock.before', $dir . '/composer.lock') === [
    'Release notes start after 202602.0, but composer.lock.before has spryker-feature/* 202512.0',
    'Release notes end at 202606.0, but composer.lock has spryker-feature/* 202610.0',
]);
check('range: a release is in the range when it is after the start, up to and including the end', sec_in_range('202610.0', '202512.0', '202610.0') && sec_in_range('202602.0', '202512.0', '202610.0') && !sec_in_range('202512.0', '202512.0', '202610.0') && !sec_in_range('202611.0', '202512.0', '202610.0'));

exit($failures === 0 ? 0 : 1);

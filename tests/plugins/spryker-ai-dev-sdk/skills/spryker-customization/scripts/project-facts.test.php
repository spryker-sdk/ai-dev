<?php

declare(strict_types=1);

/** Tests for project-facts.php. Run: php tests/plugins/spryker-ai-dev-sdk/skills/spryker-customization/scripts/project-facts.test.php */

require __DIR__ . '/../../../../../../plugins/spryker-ai-dev-sdk/skills/spryker-customization/scripts/project-facts.php';

$failures = 0;
function check(string $name, bool $ok): void
{
    global $failures;
    echo ($ok ? '  ok   ' : '  FAIL ') . $name . "\n";
    $failures += $ok ? 0 : 1;
}

function put(string $file, string $text): void
{
    @mkdir(dirname($file), 0775, true);
    file_put_contents($file, $text);
}

$dir = sys_get_temp_dir() . '/facts-test-' . bin2hex(random_bytes(4));
put($dir . '/config/Shared/config_default.php', "<?php\n\$config[KernelConstants::PROJECT_NAMESPACES] = [\n    'Acme',\n    'Pyz',\n];\n");
put($dir . '/src/Acme/Zed/A/Foo.php', "<?php\nuse Pyz\\Zed\\A\\Foo as Base;\nclass Foo extends Base {}\n");
put($dir . '/src/Acme/Zed/A/Bar.php', "<?php\nclass Bar {}\n");
ob_start();
$code = pf_namespace($dir);
$out = (string) ob_get_clean();
check('list read: target Acme, 1 of 2 extend Pyz, exit 0', $code === 0 && str_contains($out, "PROJECT_NAMESPACES = ['Acme', 'Pyz']") && str_contains($out, 'src/Acme/') && str_contains($out, '1/2 are'));
check('the block is written to .ai-dev', is_file($dir . '/.ai-dev/namespace-resolution.md'));

$bare = sys_get_temp_dir() . '/facts-test-' . bin2hex(random_bytes(4));
put($bare . '/config/Shared/config_default.php', "<?php\n");
ob_start();
$code = pf_namespace($bare);
$out = (string) ob_get_clean();
check('no list in the config: Pyz target, exit 1', $code === 1 && str_contains($out, 'src/Pyz/'));

$facts = static function (string $config, array $folders = ['Acme']): array {
    $d = sys_get_temp_dir() . '/facts-test-' . bin2hex(random_bytes(4));
    put($d . '/config/Shared/config_default.php', $config);
    foreach ($folders as $f) {
        put($d . "/src/$f/Zed/A/Foo.php", "<?php\nclass Foo extends \\Pyz\\Zed\\A\\Foo {}\n");
    }
    ob_start();
    $c = pf_namespace($d);

    return [$c, (string) ob_get_clean(), $d];
};
[$code, $out] = $facts("<?php\n// \$config[KernelConstants::PROJECT_NAMESPACES] = ['Old'];\n\$config[KernelConstants::PROJECT_NAMESPACES] = ['Acme', 'Pyz'];\n", ['Acme', 'Old']);
check('a commented-out assignment does not count', $code === 0 && str_contains($out, "['Acme', 'Pyz']") && str_contains($out, 'src/Acme/'));
[$code, $out] = $facts("<?php\n/* \$config[KernelConstants::PROJECT_NAMESPACES] = ['Old']; */\n\$config[KernelConstants::PROJECT_NAMESPACES] = ['Acme', 'Pyz'];\n", ['Acme', 'Old']);
check('a block comment does not count', $code === 0 && str_contains($out, 'src/Acme/'));
[$code, $out] = $facts("<?php\n\$config[KernelConstants::PROJECT_NAMESPACES] = ['Pyz'];\n\$config[KernelConstants::PROJECT_NAMESPACES] = ['Acme', 'Pyz'];\n");
check('the last assignment counts', $code === 0 && str_contains($out, 'src/Acme/'));
[$code, $out] = $facts("<?php\n\$config[KernelConstants::PROJECT_NAMESPACES] = explode(',', getenv('NS'));\n");
check('a list built from getenv is exit 1, not readable', $code === 1 && str_contains($out, 'not readable'));
[$code, $out] = $facts("<?php\n\$config[KernelConstants::PROJECT_NAMESPACES] = ['Pyz', 'Acme'];\n", ['Pyz', 'Acme']);
check('Pyz first: the evidence names the other src/ folder', $code === 0 && str_contains($out, 'Pyz is listed first; src/Acme/'));
$sym = sys_get_temp_dir() . '/facts-test-' . bin2hex(random_bytes(4));
$outside = $sym . '-outside';
mkdir($outside, 0775, true);
put($sym . '/config/Shared/config_default.php', "<?php\n");
symlink($outside, $sym . '/.ai-dev');
ob_start();
$code = pf_namespace($sym);
ob_end_clean();
check('a .ai-dev symlink out of the project is refused', $code === 2 && !is_file($outside . '/namespace-resolution.md'));

// recheck: appended and conditional assignments, a file symlink
[$code, $out] = $facts("<?php\n\$config[KernelConstants::PROJECT_NAMESPACES] = ['Pyz'];\n\$config[KernelConstants::PROJECT_NAMESPACES][] = 'Acme';\n", ['Pyz', 'Acme']);
check('an appended name is in the list', $code === 0 && str_contains($out, "['Pyz', 'Acme']"));
[$code, $out] = $facts("<?php\n\$config[KernelConstants::PROJECT_NAMESPACES] = ['Acme', 'Pyz'];\nif (getenv('X')) {\n    \$config[KernelConstants::PROJECT_NAMESPACES] = ['Pyz'];\n}\n");
check('an assignment inside an if is exit 1 with its line', $code === 1 && str_contains($out, 'line 4') && str_contains($out, 'src/Pyz/'));
[$code, $out] = $facts("<?php\n\$config[KernelConstants::PROJECT_NAMESPACES] = array('Acme', 'Pyz');\n\$x = \$config[KernelConstants::PROJECT_NAMESPACES] ?? [];\n");
check('array() form and a later read of the list are read', $code === 0 && str_contains($out, 'src/Acme/'));
$fl = sys_get_temp_dir() . '/facts-test-' . bin2hex(random_bytes(4));
put($fl . '/config/Shared/config_default.php', "<?php\n");
mkdir($fl . '/.ai-dev');
put($fl . '-out/ns.md', 'outside');
symlink($fl . '-out/ns.md', $fl . '/.ai-dev/namespace-resolution.md');
ob_start();
$code = pf_namespace($fl);
ob_end_clean();
check('a namespace-resolution.md symlink out of the project is refused', $code === 2 && file_get_contents($fl . '-out/ns.md') === 'outside');

[$code, $out] = $facts("<?php\n\$config[KernelConstants::PROJECT_NAMESPACES] = ['Acme', 'Pyz'];\narray_unshift(\$config[KernelConstants::PROJECT_NAMESPACES], 'Old');\n", ['Acme', 'Old']);
check('array_unshift on the list is exit 1 with its line', $code === 1 && str_contains($out, 'line 3'));

exit($failures === 0 ? 0 : 1);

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

exit($failures === 0 ? 0 : 1);

<?php

declare(strict_types=1);

/** The script under test: the test lives in tests/plugins/, the script in the plugin. */
const SCRIPT_DIR = __DIR__ . '/../../../../../../plugins/spryker-ai-dev-sdk/skills/yves-atomic-frontend/scripts';

/** Zero-dependency tests for new-component.php: a fixture project per case. No Docker, no network, no real project. Run: php tests/plugins/spryker-ai-dev-sdk/skills/yves-atomic-frontend/scripts/new-component.test.php */

$failures = 0;
$count = 0;
function check(string $name, bool $ok): void
{
    global $failures, $count;
    $count++;
    echo ($ok ? '  ok   ' : '  FAIL ') . $name . "\n";
    if (!$ok) {
        $failures++;
    }
}

const FIXTURE_PROJECT = __DIR__ . '/fixtures/new-component/project';

function copy_tree(string $from, string $to): void
{
    @mkdir($to, 0777, true);
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($from, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
    foreach ($it as $item) {
        $target = $to . '/' . substr($item->getPathname(), strlen($from) + 1);
        $item->isDir() ? @mkdir($target, 0777, true) : copy($item->getPathname(), $target);
    }
}

/** A fixture copy; vendor.fixture/ becomes vendor/ (the repository ignores vendor/). */
function project(string $name): string
{
    global $tmp;
    $dir = $tmp . '/' . $name;
    copy_tree(FIXTURE_PROJECT, $dir);
    rename("{$dir}/vendor.fixture", "{$dir}/vendor");

    return $dir;
}

/** @return array{0: int, 1: string} */
function run(string $cwd, array $args): array
{
    $process = proc_open(array_merge([PHP_BINARY, SCRIPT_DIR . '/new-component.php'], $args), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cwd, ['PATH' => (string) getenv('PATH')]);
    $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return [proc_close($process), (string) $output];
}

$tmp = sys_get_temp_dir() . '/new_component_' . getmypid();
@mkdir($tmp, 0777, true);
$tmp = (string) realpath($tmp);

echo "help and usage\n";
[$code, $out] = run($tmp, ['--help']);
check('--help exits 0 and names the shadow check', $code === 0 && str_contains($out, 'shadow'));
[$code] = run($tmp, []);
check('no argument exits 2', $code === 2);
[$code, $out] = run($tmp, ['--module', 'ShopUi', '--tier', 'atoms', '--name', 'a-b']);
check('no composer.json exits 2', $code === 2 && str_contains($out, 'composer.json'));

echo "an interactive component in the custom namespace\n";
$p = project('ts');
[$code, $out] = run($p, ['--module', 'LoyaltyWidget', '--tier', 'molecules', '--name', 'loyalty-badge', '--ts']);
$dir = "{$p}/src/Acme/Yves/LoyaltyWidget/Theme/default/components/molecules/loyalty-badge";
check('exit 1: written, but ./src/Acme/Yves is not in the builder sources', $code === 1 && str_contains($out, 'builder: ./src/Acme/Yves is not in frontend/yves.settings.mts and tsconfig.yves.json'));
check('four files in the first project namespace', is_file("{$dir}/loyalty-badge.twig") && is_file("{$dir}/loyalty-badge.scss") && is_file("{$dir}/loyalty-badge.ts") && is_file("{$dir}/index.ts"));
$twig = (string) @file_get_contents("{$dir}/loyalty-badge.twig");
check("twig: config name == tag == the folder name", str_contains($twig, "{% define config = { name: 'loyalty-badge', tag: 'loyalty-badge' } %}"));
check('twig: extends model(component), qa and glossary from the name', str_contains($twig, "{% extends model('component') %}") && str_contains($twig, "qa('loyalty-badge-trigger')") && str_contains($twig, "'loyalty_badge.trigger' | trans"));
check('twig: Twig expressions untouched by the placeholders', str_contains($twig, '{{ config.name }}__trigger {{ config.jsName }}__trigger'));
$scss = (string) @file_get_contents("{$dir}/loyalty-badge.scss");
check('scss: mixin <module-kebab>-<name> with @content and the trailing @include', str_contains($scss, "@mixin loyalty-widget-loyalty-badge(\$name: '.loyalty-badge')") && str_contains($scss, '@content;') && str_ends_with(trim($scss), '@include loyalty-widget-loyalty-badge;'));
$ts = (string) @file_get_contents("{$dir}/loyalty-badge.ts");
check('ts: class LoyaltyBadge extends Component, setup in init()', str_contains($ts, 'export default class LoyaltyBadge extends Component') && str_contains($ts, 'protected init(): void'));
$index = (string) @file_get_contents("{$dir}/index.ts");
check('index.ts: imports the scss and registers the tag with a lazy import', str_contains($index, "import './loyalty-badge.scss';") && str_contains($index, "register('loyalty-badge', () => import(/* webpackMode: \"lazy\" */ './loyalty-badge'))"));
check('output names the glossary key and the build', str_contains($out, 'loyalty_badge.trigger') && str_contains($out, 'npm run yves'));
check('detail file written', is_file("{$p}/.ai-dev/yves-atomic-frontend/new-component.md"));
[$code, $out] = run($p, ['--module', 'LoyaltyWidget', '--tier', 'molecules', '--name', 'loyalty-badge', '--ts']);
check('the same component again: refused (exit 1)', $code === 1 && str_contains($out, 'exists'));
file_put_contents("{$dir}/loyalty-badge.scss", '// edited');
[$code] = run($p, ['--module', 'LoyaltyWidget', '--tier', 'molecules', '--name', 'loyalty-badge', '--ts', '--force']);
check('--force writes the files again', str_contains((string) file_get_contents("{$dir}/loyalty-badge.scss"), '@mixin'));

echo "a CSS-only component in Pyz\n";
$p = project('css');
[$code, $out] = run($p, ['--module', 'CartPage', '--tier', 'atoms', '--name', 'price-tag', '--namespace', 'Pyz']);
$dir = "{$p}/src/Pyz/Yves/CartPage/Theme/default/components/atoms/price-tag";
check('exit 0 (Pyz needs no builder check)', $code === 0);
check('no .ts file; index.ts imports only the scss', !is_file("{$dir}/price-tag.ts") && trim((string) file_get_contents("{$dir}/index.ts")) === "import './price-tag.scss';");
check('twig: no tag (default div)', str_contains((string) file_get_contents("{$dir}/price-tag.twig"), "{% define config = { name: 'price-tag' } %}"));

echo "the builder sources name the namespace\n";
$p = project('sources');
file_put_contents("{$p}/frontend/yves.settings.mts", str_replace("project: './src/Pyz/Yves',", "project: './src/Pyz/Yves',\n            acme: './src/Acme/Yves',", (string) file_get_contents("{$p}/frontend/yves.settings.mts")));
file_put_contents("{$p}/tsconfig.yves.json", '{"include": ["./src/Pyz/Yves/**/*", "./src/Acme/Yves/**/*"]}');
[$code, $out] = run($p, ['--module', 'ShopUi', '--tier', 'organisms', '--name', 'promo-strip']);
check('exit 0 when both files name ./src/Acme/Yves', $code === 0 && !str_contains($out, 'builder:'));

echo "shadowing and existing components\n";
$p = project('shadow');
$before = glob("{$p}/src/*/Yves/*/Theme/default/components/*/*", GLOB_ONLYDIR);
[$code, $out] = run($p, ['--module', 'ProductWidget', '--tier', 'molecules', '--name', 'product-item']);
check('a ShopUi core name in the same tier: refused (exit 1), the core path named', $code === 1 && str_contains($out, 'vendor/spryker-shop/shop-ui/src/SprykerShop/Yves/ShopUi/Theme/default/components/molecules/product-item'));
[$code, $out] = run($p, ['--module', 'AssetWidget', '--tier', 'organisms', '--name', 'asset-list']);
check('a spryker-feature name in the same tier: refused (exit 1)', $code === 1 && str_contains($out, 'spryker-feature'));
[$code] = run($p, ['--module', 'ProductWidget', '--tier', 'atoms', '--name', 'product-item', '--namespace', 'Pyz']);
check('the same name in another tier is allowed', $code === 0);
[$code, $out] = run($p, ['--module', 'CheckoutPage', '--tier', 'molecules', '--name', 'cart-summary']);
check('a name another project module already has: refused, edit those files', $code === 1 && str_contains($out, 'src/Pyz/Yves/CartPage/Theme/default/components/molecules/cart-summary'));
check('refused runs write no component folder', count(glob("{$p}/src/*/Yves/*/Theme/default/components/*/*", GLOB_ONLYDIR)) === count($before) + 1);

echo "input checks\n";
$p = project('input');
foreach ([['--name', 'badge'], ['--name', 'Loyalty-Badge'], ['--tier', 'templates'], ['--module', 'loyalty']] as $bad) {
    $args = ['--module', 'LoyaltyWidget', '--tier', 'molecules', '--name', 'loyalty-badge'];
    $at = array_search($bad[0], $args, true);
    $args[$at + 1] = $bad[1];
    [$code] = run($p, $args);
    check("{$bad[0]} {$bad[1]}: exit 2", $code === 2);
}

exec('rm -rf ' . escapeshellarg($tmp));
echo "\n{$count} checks, {$failures} failed\n";
exit($failures === 0 ? 0 : 1);

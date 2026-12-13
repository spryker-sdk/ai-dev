<?php

declare(strict_types=1);

/**
 * Tests for verifier-run.php against a fake shop (php -S with fixtures/verifier-run/router.php), no network.
 * Run: php tests/plugins/spryker-ai-dev-sdk/skills/boot-and-verify/scripts/verifier-run.test.php
 */

const SCRIPTS = __DIR__ . '/../../../../../../plugins/spryker-ai-dev-sdk/skills/boot-and-verify/scripts';
const ROUTER = __DIR__ . '/fixtures/verifier-run/router.php';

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

function write_file(string $path, string $contents): void
{
    if (!is_dir(dirname($path))) {
        mkdir(dirname($path), 0777, true);
    }
    file_put_contents($path, $contents);
}

/** @return array{0: int, 1: string} exit code, combined output */
function run_php(string $project, string $script, array $args): array
{
    $env = ['PATH' => (string)getenv('PATH'), 'HOME' => $project, 'SPRYKER_RUNTIME_PASSWORD' => 'secret'];
    $process = proc_open(array_merge([PHP_BINARY, SCRIPTS . '/' . $script], $args), [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $project, $env);
    $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return [proc_close($process), (string)$output];
}

/** @return array{0: int, 1: string} */
function run_verifier(string $project, array $args = []): array
{
    return run_php($project, 'verifier-run.php', $args);
}

/** @return array<string, mixed> */
function result(string $project): array
{
    return json_decode((string)@file_get_contents($project . '/.ai-dev/verifier-script.json'), true) ?: [];
}

function verdict(string $project, string $id): string
{
    $v = result($project)['verdicts'][$id] ?? null;

    return is_array($v) ? $v['verdict'] . ' ' . $v['reason'] : '(none)';
}

function mode(array $flags): void
{
    global $tmp;
    file_put_contents($tmp . '/mode.json', json_encode($flags));
}

/** The verifier data of verifier-data.php: store DE with de_DE and EUR, 5 product documents. */
function data_file(string $project, array $stores = ['DE' => ['locales' => ['de_DE'], 'currencies' => ['EUR']]], int $documents = 5, ?string $at = null): void
{
    write_file($project . '/.ai-dev/verifier-data.json', (string)json_encode(['at' => $at ?? gmdate('Y-m-d\TH:i:s\Z', time() + 5), 'stores' => $stores, 'search' => ['DE' => ['de_DE' => $documents]], 'errors' => []]));
}

check('verifier-run.php exists', is_file(SCRIPTS . '/verifier-run.php'));
if (!is_file(SCRIPTS . '/verifier-run.php')) {
    echo "\n{$count} checks, {$failures} failed\n";
    exit(1);
}

$tmp = sys_get_temp_dir() . '/verifier-run-test-' . getmypid();
@mkdir($tmp, 0777, true);
$socket = stream_socket_server('tcp://127.0.0.1:0');
$port = (int)substr((string)strrchr((string)stream_socket_get_name($socket, false), ':'), 1);
fclose($socket);
mode([]);
$server = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, ROUTER], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $serverPipes, null, ['PATH' => (string)getenv('PATH'), 'FAKE_SHOP_MODE' => $tmp . '/mode.json', 'PHP_CLI_SERVER_WORKERS' => '4']);
for ($i = 0; $i < 50 && @fsockopen('127.0.0.1', $port) === false; $i++) {
    usleep(100000);
}

/** A project of store DE (de_DE, EUR) with every product type, the home page blocks and the seeded accounts. */
function project(string $name, string $host): string
{
    global $tmp;
    $p = $tmp . '/' . $name;
    $applications = '';
    foreach (['yves_eu' => ['yves', 'store: DE'], 'boffice_eu' => ['backoffice', 'region: EU'], 'mportal_eu' => ['merchant-portal', 'region: EU'], 'glue_eu' => ['glue', 'store: DE'], 'gluebackend_eu' => ['glue-backend', 'region: EU']] as $key => [$app, $where]) {
        $applications .= "            {$key}:\n                application: {$app}\n                endpoints:\n                    {$host}:\n                        {$where}\n";
    }
    $files = [
        'composer.json' => '{}',
        '.ai-dev/project-setup.md' => "---\nproject: { purpose: project, name: shop }\nstores:\n  - { name: DE, locales: [de_DE], currencies: [EUR] }\nlocalize: { locales: [de_DE], scope: glossary }\n---\n\n| Step | Status |\n|---|---|\n| translate-content | done |\n",
        'deploy.dev.yml' => "namespace: shop\ngroups:\n    EU:\n        region: EU\n        applications:\n{$applications}docker:\n    ssl:\n        enabled: false\n",
        'src/Pyz/Zed/User/UserConfig.php' => "<?php\nreturn [[\n    'username' => 'admin@shop.local',\n    'password' => 'secret',\n]];\n",
        'data/import/common/common/customer.csv' => "customer_reference,email,password\nDE--1,buyer@shop.local,secret\n",
        'data/import/common/common/company_user.csv' => "company_user_key,customer_reference\nCU-1,DE--1\n",
        'data/import/common/common/marketplace/merchant_user.csv' => "merchant_reference,username\nMER1,merchant@shop.local\n",
        'data/import/common/common/glossary.csv' => "key,translation,locale\nglobal.search,Suche,de_DE\nglobal.search,Search,en_US\ncart.cart,Warenkorb,de_DE\ncart.cart,Cart,en_US\n",
        'data/import/common/common/cms_slot.csv' => "slot_key,is_active\nslt-2,1\nslt-3,1\n",
        'data/import/common/common/cms_slot_block.csv' => "slot_key,block_key,position,template_path\nslt-2,blck-9,1,@HomePage/views/home/home.twig\nslt-3,blck-10,1,@HomePage/views/home/home.twig\nslt-7,blck-7,1,@CatalogPage/views/catalog-with-cms-slot/catalog-with-cms-slot.twig\n",
        'data/import/common/common/cms_block.csv' => "block_key,active,placeholder.title.de_DE,placeholder.content.de_DE\nblck-9,1,,\"{{ content_banner('br-1', 'home-page') }}{{ content_banner('br-2', 'home-page') }}\"\nblck-10,1,<h2 class=\"\"section__title\"\">Empfohlene Produkte</h2>,\"{{ content_product_abstract_list('apl-1', 'slider') }}\"\nblck-7,1,<h2>Mitte</h2>,\n",
        'data/import/common/common/content_banner.csv' => "key,title.default,title.de_DE\nbr-1,First,Erste Folie\nbr-2,Second,Zweite Folie\n",
        'data/import/common/common/product_abstract.csv' => "abstract_sku,url.de_DE\nCFG,/de/cfg\nBND,/de/bnd\nOPT,/de/opt\nPU,/de/pu\nMU,/de/mu\nOF,/de/of\nGC,/de/gc\nA-1,/de/produkt-a-1\n",
        'data/import/common/common/product_concrete.csv' => "abstract_sku,concrete_sku,bundled\nCFG,CFG-1,\nBND,BND-1,A-1-1/1\nPU,PU-1,\nMU,MU-1,\nOF,OF-1,\nA-1,A-1-1,\n",
        'data/import/common/common/product_configuration.csv' => "concrete_sku,configurator_key\nCFG-1,DATE_TIME_CONFIGURATOR\n",
        'data/import/common/common/configurable_bundle_template.csv' => "configurable_bundle_template_key\nt1\n",
        'data/import/common/common/product_set.csv' => "product_set_key,url.de_DE\nset_1,/de/sets/set-1\n",
        'data/import/common/common/gift_card_abstract_configuration.csv' => "abstract_sku\nGC\n",
        'data/import/common/common/product_packaging_unit.csv' => "concrete_sku\nPU-1\n",
        'data/import/common/common/product_measurement_sales_unit.csv' => "concrete_sku\nMU-1\n",
        'data/import/common/common/product_option.csv' => "abstract_product_skus\nOPT\n",
        'data/import/common/common/merchant_product_offer.csv' => "concrete_sku\nOF-1\n",
    ];
    foreach ($files as $rel => $contents) {
        write_file($p . '/' . $rel, $contents);
    }
    run_php($p, 'verifier-acs.php', ['write']);

    return $p;
}

$host = '127.0.0.1:' . $port;
$p = project('shop', $host);
$list = (string)@file_get_contents($p . '/.ai-dev/verifier-acs.md');
$kinds = ['configurable', 'bundle', 'configurable-bundle', 'product-set', 'gift-card', 'packaging-unit', 'measurement-unit', 'product-option', 'product-offer'];
$scriptIds = array_merge(['storefront.DE.de_DE', 'listing.DE.de_DE', 'pdp-price.DE.EUR', 'home-blocks.DE.de_DE', 'auth.DE.de_DE', 'raw-keys.DE.de_DE', 'app.backoffice', 'app.merchant-portal', 'app.glue', 'app.glue-backend', 'db.stores', 'db.store.DE', 'search.DE.de_DE', 'translation.de_DE'], array_map(static fn (string $k): string => "type.{$k}.de_DE", $kinds));
check('the fixture list holds every script id once with the owner script', array_filter($scriptIds, static fn (string $id): bool => !str_contains($list, "`{$id}` | script |")) === []);

// --- usage and refusals ---
$none = $tmp . '/no-list';
write_file($none . '/composer.json', '{}');
[$code, $out] = run_verifier($none);
check('no .ai-dev/verifier-acs.md: exit 2, the write command named, nothing written', $code === 2 && str_contains($out, 'verifier-acs.php write') && !is_file($none . '/.ai-dev/verifier-script.json'));
[$code, $out] = run_verifier($p, ['--bogus']);
check('an unknown option: exit 2', $code === 2 && str_contains($out, 'Usage'));
[$code, $out] = run_verifier($p, ['--only', 'cart.DE']);
check('--only with a verifier id: exit 2, nothing written', $code === 2 && str_contains($out, 'not script ids') && !is_file($p . '/.ai-dev/verifier-script.json'));
$remote = project('remote', 'shop.example.com');
[$code, $out] = run_verifier($remote);
check('a deploy file host that is not local: refused (exit 2), nothing written', $code === 2 && str_contains($out, 'not local: shop.example.com') && str_contains($out, '--allow-remote') && !is_file($remote . '/.ai-dev/verifier-script.json'));

// --- every check passes ---
mode([]);
data_file($p);
[$code, $out] = run_verifier($p);
$r = result($p);
$notPass = array_filter($scriptIds, static fn (string $id): bool => !str_starts_with(verdict($p, $id), 'PASS'));
check('a healthy shop: every script id PASS, exit 0', $code === 0 && $notPass === []);
if ($notPass !== []) {
    foreach ($notPass as $id) {
        echo '       ' . $id . ': ' . verdict($p, $id) . "\n";
    }
}
check('the result file: verdict, reason and an ISO 8601 UTC time per id', is_array($r['verdicts'] ?? null) && preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', (string)($r['verdicts']['storefront.DE.de_DE']['at'] ?? '')) === 1);
check('the ids for the verifier: the verifier ids of the list only', ($r['forVerifier'] ?? null) === ['cart.DE', 'checkout.DE', 'configurator.de_DE', 'cypress.full']);
$report = (string)@file_get_contents($p . '/.ai-dev/verifier-script-report.md');
check('the report: one verdict line per script id in the form of verdict.php, and the ids for the verifier', substr_count($report, "\nVERDICT ") === count($scriptIds) && str_contains($report, 'VERDICT storefront.DE.de_DE: PASS /DE/de/ answers 200 with html lang de') && str_contains($report, '- `configurator.de_DE`'));
$detail = (string)@file_get_contents($p . '/.ai-dev/verifier-script-detail.md');
check('the detail: the URL and status per id', str_contains($detail, "## `storefront.DE.de_DE`") && str_contains($detail, "GET http://{$host}/DE/de/ → HTTP 200"));
check('the summary: counts per verdict and the ids for the verifier', str_contains($out, sprintf('%d script id(s): %d PASS, 0 FAIL, 0 BLOCKED', count($scriptIds), count($scriptIds))) && str_contains($out, 'For the verifier: 4 id(s): cart.DE, checkout.DE, configurator.de_DE, cypress.full'));
check('home-blocks PASS: the carousel slides counted and the block below it, from the import data', str_contains($detail, 'carousel blck-9 (slot slt-2): 2 slide(s) expected, 2 found') && str_contains(verdict($p, 'home-blocks.DE.de_DE'), '2 block(s) expected, 2 found') && !str_contains($detail, 'blck-7'));
check('listing PASS: the tiles and the first tile image (200, image type)', str_contains(verdict($p, 'listing.DE.de_DE'), '/DE/de/kategorie shows 2 product tile(s); the first tile image loads (200, image/png)'));
check('raw-keys: the evidence says the result covers the server-rendered HTML', str_contains($detail, 'scope: the server-rendered HTML') && str_contains(verdict($p, 'raw-keys.DE.de_DE'), 'home, listing, PDP, login, cart'));
check('pdp-price PASS: the price in the store currency', str_contains(verdict($p, 'pdp-price.DE.EUR'), 'shows a price in EUR (12,50 €)'));
check('type PASS: the page of the product opens and shows its element', str_contains(verdict($p, 'type.product-option.de_DE'), '/DE/de/opt answers 200 and shows the option select') && str_contains(verdict($p, 'type.configurable.de_DE'), 'the configure button'));
check('db and search PASS from verifier-data.json', str_contains(verdict($p, 'db.stores'), 'exactly the stores DE') && str_contains(verdict($p, 'search.DE.de_DE'), '5 product document(s)'));
check('the logins: runtime.php wrote the session and token files', is_file($p . '/.ai-dev/runtime/sessions/yves-buyer-shop-local.cookies') && is_file($p . '/.ai-dev/runtime/sessions/glue-backend-admin-shop-local.token'));

// --- each check fails ---
$f = project('shop-fail', $host);
mode(['wrongLang' => true, 'noAuthRedirect' => true, 'badImage' => true, 'missingBlock' => true, 'noMarkers' => true, 'wrongCurrency' => true, 'rawKeys' => true, 'noTranslation' => true, 'emptyProducts' => true, 'mpDown' => true, 'glueDown' => true, 'backendDown' => true]);
data_file($f, ['DE' => ['locales' => ['de_DE', 'en_US'], 'currencies' => ['EUR']], 'AT' => ['locales' => ['de_DE'], 'currencies' => ['EUR']]], 0);
[$code, $out] = run_verifier($f);
$notFail = array_filter($scriptIds, static fn (string $id) => !str_starts_with(verdict($f, $id), 'FAIL'));
check('a broken shop: every script id FAIL, exit 1', $code === 1 && $notFail === []);
foreach ($notFail as $id) {
    echo '       ' . $id . ': ' . verdict($f, $id) . "\n";
}
check('storefront FAIL: the html lang is named', str_contains(verdict($f, 'storefront.DE.de_DE'), 'html lang is en, not de'));
check('auth FAIL: no 302 to the login page', str_contains(verdict($f, 'auth.DE.de_DE'), 'gets HTTP 200'));
check('listing FAIL: the first tile image does not load', str_contains(verdict($f, 'listing.DE.de_DE'), 'answers HTTP 404'));
check('home-blocks FAIL: the missing block named', str_contains(verdict($f, 'home-blocks.DE.de_DE'), 'not in the HTML: blck-10 (slot slt-3)'));
check('type FAIL: the element of the type named', str_contains(verdict($f, 'type.bundle.de_DE'), 'does not show the bundled items'));
check('pdp-price FAIL: no price in the currency', str_contains(verdict($f, 'pdp-price.DE.EUR'), 'shows no price in EUR'));
check('raw-keys FAIL: the raw key in an attribute and in a text node', str_contains(verdict($f, 'raw-keys.DE.de_DE'), 'aria-label="cart.mini_cart.title"') && str_contains(verdict($f, 'raw-keys.DE.de_DE'), '"global.search"'));
check('translation FAIL: the keys whose text is missing', str_contains(verdict($f, 'translation.de_DE'), 'global.search, cart.cart'));
check('app FAIL: an empty product list, a dashboard 500, a token without a resource', str_contains(verdict($f, 'app.backoffice'), 'product list is empty') && str_contains(verdict($f, 'app.merchant-portal'), 'HTTP 500') && str_contains(verdict($f, 'app.glue'), 'none of /carts') && str_contains(verdict($f, 'app.glue-backend'), 'none of /categories, /customers'));
check('db and search FAIL: the store differences and the empty index', str_contains(verdict($f, 'db.stores'), 'not declared: AT') && str_contains(verdict($f, 'db.store.DE'), 'locales de_DE, en_US, declared de_DE') && str_contains(verdict($f, 'search.DE.de_DE'), '0 product documents'));

// --- BLOCKED ---
$b = project('shop-blocked', $host);
mode(['badLogin' => true, 'jsBlocks' => true, 'remoteImage' => true]);
[$code, $out] = run_verifier($b);
check('a login that fails: BLOCKED with the login command and its exit code', $code === 1 && str_starts_with(verdict($b, 'type.configurable.de_DE'), "BLOCKED the login `php <spryker-runtime>/scripts/runtime.php login yves buyer@shop.local --host {$host}` exited 1") && str_starts_with(verdict($b, 'pdp-price.DE.EUR'), 'BLOCKED the login') && str_starts_with(verdict($b, 'app.backoffice'), 'BLOCKED the login `php <spryker-runtime>/scripts/runtime.php login backoffice admin@shop.local'));
check('a BLOCKED script id is listed for the verifier', in_array('type.configurable.de_DE', result($b)['forVerifier'] ?? [], true) && str_contains((string)file_get_contents($b . '/.ai-dev/verifier-script-report.md'), '- `type.configurable.de_DE` (script: BLOCKED)'));
check('a block that only JavaScript renders: BLOCKED with that reason, not PASS', str_starts_with(verdict($b, 'home-blocks.DE.de_DE'), 'BLOCKED') && str_contains(verdict($b, 'home-blocks.DE.de_DE'), 'renders only by JavaScript: blck-9 (slot slt-2)'));
check('a tile image on a host that is not local: BLOCKED, not requested', str_contains(verdict($b, 'listing.DE.de_DE'), 'BLOCKED') && str_contains(verdict($b, 'listing.DE.de_DE'), 'images.example.com, not a local host: run again with --allow-remote'));
check('no verifier-data.json: BLOCKED with the copy and run command', str_starts_with(verdict($b, 'db.stores'), 'BLOCKED no .ai-dev/verifier-data.json') && str_contains(verdict($b, 'search.DE.de_DE'), 'script -q /dev/null docker/sdk cli php .ai-dev/verifier-data.php') && str_contains(verdict($b, 'db.store.DE'), 'mutagen sync flush --all'));
data_file($b, at: gmdate('Y-m-d\TH:i:s\Z', time() - 60));
write_file($b . '/.ai-dev/boot.log', "rebuild\n");
[$code] = run_verifier($b, ['--only', 'db.stores,search.DE.de_DE']);
check('verifier-data.json older than the last rebuild log: BLOCKED with the run command', $code === 1 && str_contains(verdict($b, 'db.stores'), 'older than the last rebuild or data import') && str_contains(verdict($b, 'search.DE.de_DE'), 'cp '));

// --- --only keeps the other entries ---
mode([]);
$before = result($p)['verdicts'];
sleep(1);
mode(['noAuthRedirect' => true]);
[$code, $out] = run_verifier($p, ['--only', 'auth.DE.de_DE']);
$after = result($p)['verdicts'];
check('--only: the named id checked again with a new time', str_starts_with(verdict($p, 'auth.DE.de_DE'), 'FAIL') && $after['auth.DE.de_DE']['at'] !== $before['auth.DE.de_DE']['at'] && $code === 1);
check('--only: the other entries stay with their own time and detail', count($after) === count($before) && $after['storefront.DE.de_DE'] === $before['storefront.DE.de_DE'] && str_contains((string)file_get_contents($p . '/.ai-dev/verifier-script-detail.md'), "GET http://{$host}/DE/de/ → HTTP 200"));

// --- unknown ids ---
write_file($p . '/.ai-dev/verifier-acs.md', $list . "99. `wording.basket` | verifier | guest | the cart says basket\n100. `type.hologram.de_DE` | script | guest | a hologram product\n");
mode([]);
[$code, $out] = run_verifier($p);
$r = result($p);
check('an id the script does not know and an added verifier id: listed for the verifier, no verdict', in_array('type.hologram.de_DE', $r['forVerifier'] ?? [], true) && in_array('wording.basket', $r['forVerifier'] ?? [], true) && !isset($r['verdicts']['type.hologram.de_DE']) && !isset($r['verdicts']['wording.basket']) && $code === 0);
check('the report names the unknown id', str_contains((string)file_get_contents($p . '/.ai-dev/verifier-script-report.md'), '- `type.hologram.de_DE` (the script does not know this id)'));

proc_terminate($server);
proc_close($server);
$cleanup = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
foreach ($cleanup as $entry) {
    $entry->isDir() && !$entry->isLink() ? @rmdir($entry->getPathname()) : @unlink($entry->getPathname());
}
@rmdir($tmp);

echo "\n{$count} checks, {$failures} failed\n";
exit($failures === 0 ? 0 : 1);

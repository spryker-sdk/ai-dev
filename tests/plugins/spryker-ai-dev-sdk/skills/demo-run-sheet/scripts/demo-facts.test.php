<?php

declare(strict_types=1);

/** Tests for demo-facts.php: a sqlite database with the Spryker tables it reads, a fixture deploy file. No Docker, no network. Run: php tests/plugins/spryker-ai-dev-sdk/skills/demo-run-sheet/scripts/demo-facts.test.php */

const SCRIPT = __DIR__ . '/../../../../../../plugins/spryker-ai-dev-sdk/skills/demo-run-sheet/scripts/demo-facts.php';

require SCRIPT;

$failures = 0;
function check(string $name, bool $ok): void
{
    global $failures;
    echo ($ok ? '  ok   ' : '  FAIL ') . $name . "\n";
    $failures += $ok ? 0 : 1;
}

/** @return array{0: int, 1: string} */
function facts(string $dir, array $args): array
{
    $process = proc_open(array_merge([PHP_BINARY, SCRIPT], $args), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $dir, ['PATH' => (string)getenv('PATH')]);
    $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return [proc_close($process), (string)$output];
}

$dir = sys_get_temp_dir() . '/demo-facts-test-' . bin2hex(random_bytes(4));
mkdir($dir, 0775, true);
file_put_contents($dir . '/composer.json', '{}');

if (!extension_loaded('pdo_sqlite')) {
    check('pdo_sqlite available', false);
    exit(1);
}
$pdo = new PDO('sqlite:' . $dir . '/db.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec(<<<'SQL'
CREATE TABLE spy_product_abstract (id_product_abstract INTEGER, sku TEXT);
CREATE TABLE spy_product (id_product INTEGER, sku TEXT, fk_product_abstract INTEGER);
CREATE TABLE spy_locale (id_locale INTEGER, locale_name TEXT);
CREATE TABLE spy_url (url TEXT, fk_locale INTEGER, fk_resource_product_abstract INTEGER, fk_resource_categorynode INTEGER);
CREATE TABLE spy_store (id_store INTEGER, name TEXT);
CREATE TABLE spy_currency (id_currency INTEGER, code TEXT);
CREATE TABLE spy_price_type (id_price_type INTEGER, name TEXT);
CREATE TABLE spy_price_product (id_price_product INTEGER, fk_product_abstract INTEGER, fk_product INTEGER, fk_price_type INTEGER);
CREATE TABLE spy_price_product_store (id_price_product_store INTEGER, fk_price_product INTEGER, fk_store INTEGER, fk_currency INTEGER, gross_price INTEGER);
CREATE TABLE spy_price_product_default (id_price_product_default INTEGER, fk_price_product_store INTEGER);
CREATE TABLE spy_price_product_merchant_relationship (fk_price_product_store INTEGER);
CREATE TABLE spy_stock (id_stock INTEGER, name TEXT);
CREATE TABLE spy_stock_product (fk_product INTEGER, fk_stock INTEGER, quantity REAL, is_never_out_of_stock INTEGER);
CREATE TABLE spy_category (id_category INTEGER, category_key TEXT);
CREATE TABLE spy_category_node (id_category_node INTEGER, fk_category INTEGER, is_main INTEGER);
CREATE TABLE spy_customer (id_customer INTEGER, email TEXT);
CREATE TABLE spy_company (id_company INTEGER, name TEXT);
CREATE TABLE spy_company_business_unit (id_company_business_unit INTEGER, name TEXT);
CREATE TABLE spy_company_user (id_company_user INTEGER, fk_customer INTEGER, fk_company INTEGER, fk_company_business_unit INTEGER);
CREATE TABLE spy_company_role (id_company_role INTEGER, name TEXT);
CREATE TABLE spy_company_role_to_company_user (fk_company_user INTEGER, fk_company_role INTEGER);
CREATE TABLE spy_permission (id_permission INTEGER, "key" TEXT);
CREATE TABLE spy_company_role_to_permission (fk_company_role INTEGER, fk_permission INTEGER);
INSERT INTO spy_product_abstract VALUES (1, '100'), (2, '200'), (3, '300'), (4, '400');
INSERT INTO spy_product VALUES (11, '100_1', 1), (12, '100_2', 1), (21, '200_1', 2), (31, '300_1', 3), (41, '400_1', 4);
INSERT INTO spy_locale VALUES (1, 'en_US'), (2, 'de_DE');
INSERT INTO spy_url VALUES ('/en/shirt-100', 1, 1, NULL), ('/en/shoes', 1, NULL, 5), ('/de/schuhe', 2, NULL, 5), ('/DE/en/hats', 1, NULL, 6), ('/en/drill-300', 1, 3, NULL), ('/en/saw-400', 1, 4, NULL);
INSERT INTO spy_store VALUES (1, 'DE');
INSERT INTO spy_currency VALUES (1, 'EUR');
INSERT INTO spy_price_type VALUES (1, 'DEFAULT');
INSERT INTO spy_price_product VALUES (1, 1, NULL, 1), (2, NULL, 12, 1), (3, NULL, 31, 1), (4, NULL, 41, 1);
INSERT INTO spy_price_product_store VALUES (1, 1, 1, 1, 2500), (2, 2, 1, 1, 2700), (300, 3, 1, 1, 1900), (301, 3, 1, 1, 2500), (400, 4, 1, 1, 1000), (401, 4, 1, 1, 1200);
INSERT INTO spy_price_product_default VALUES (1, 1), (2, 2), (3, 301), (4, 400), (5, 401);
INSERT INTO spy_price_product_merchant_relationship VALUES (300);
INSERT INTO spy_stock VALUES (1, 'Warehouse1');
INSERT INTO spy_stock_product VALUES (11, 1, 10, 0), (12, 1, 0, 0);
INSERT INTO spy_category VALUES (1, 'shoes'), (2, 'hats'), (3, 'ghost');
INSERT INTO spy_category_node VALUES (5, 1, 1), (6, 2, 1);
INSERT INTO spy_customer VALUES (1, 'anna@x.test'), (2, 'bob@x.test');
INSERT INTO spy_company VALUES (1, 'Acme');
INSERT INTO spy_company_business_unit VALUES (1, 'HQ');
INSERT INTO spy_company_user VALUES (1, 1, 1, 1), (2, 2, 1, 1);
INSERT INTO spy_company_role VALUES (1, 'Buyer'), (2, 'Viewer');
INSERT INTO spy_company_role_to_company_user VALUES (1, 1), (2, 2);
INSERT INTO spy_permission VALUES (1, 'PlaceOrderPermissionPlugin'), (2, 'SeeCartPermissionPlugin');
INSERT INTO spy_company_role_to_permission VALUES (1, 1), (1, 2), (2, 2);
SQL);
$dsn = ['--dsn', 'sqlite:' . $dir . '/db.sqlite'];

// products
$result = df2_products($pdo, ['100'], 'DE', 'EUR', 'en_US');
$byConcrete = array_column($result['rows'], null, 'sku');
check('products: an abstract SKU expands to its concretes with the URL from spy_url', array_keys($byConcrete) === ['100_1', '100_2'] && $byConcrete['100_1']['url'] === '/en/shirt-100');
check('products: concrete price wins over the abstract price; abstract price is the fallback', $byConcrete['100_2']['priceGross'] === 27.0 && $byConcrete['100_2']['priceSource'] === 'concrete' && $byConcrete['100_1']['priceGross'] === 25.0 && $byConcrete['100_1']['priceSource'] === 'abstract');
check('products: stock per warehouse per concrete; zero stock is not in stock', $byConcrete['100_1']['stock'] === ['Warehouse1' => '10'] && $byConcrete['100_1']['inStock'] && !$byConcrete['100_2']['inStock']);
check('products: a SKU with no URL and no price is named as missing', count(df2_products($pdo, ['200_1'], 'DE', 'EUR', 'en_US')['missing']) === 2 && df2_products($pdo, ['nope'], 'DE', 'EUR', 'en_US')['missing'] === ['nope: no such SKU']);
[$code, $out] = facts($dir, array_merge(['products', '--sku', '100_1,100_2', '--store', 'DE', '--currency', 'EUR'], $dsn));
check('products CLI: every fact found -> exit 0, one line per concrete, OUT OF STOCK marked', $code === 0 && str_contains($out, '100_1  /en/shirt-100  25.00 EUR  stock Warehouse1: 10') && str_contains($out, 'OUT OF STOCK') && is_file($dir . '/.ai-dev/demo-facts/products.json'));
check('a result file: .ai-dev/.gitignore `*` is written; the project .gitignore is not', (string) @file_get_contents($dir . '/.ai-dev/.gitignore') === "*\n" && !is_file($dir . '/.gitignore'));
file_put_contents($dir . '/.ai-dev/.gitignore', "*\n!keep\n");
facts($dir, array_merge(['products', '--sku', '100_1', '--store', 'DE', '--currency', 'EUR'], $dsn));
check('an existing .ai-dev/.gitignore is kept', file_get_contents($dir . '/.ai-dev/.gitignore') === "*\n!keep\n");
[$code, $out] = facts($dir, array_merge(['products', '--sku', '200_1', '--store', 'DE', '--currency', 'EUR'], $dsn));
check('products CLI: no URL, no price -> exit 1', $code === 1 && str_contains($out, 'NO URL') && str_contains($out, 'NO PRICE') && str_contains($out, 'MISSING'));

// categories
[$code, $out] = facts($dir, array_merge(['categories', '--key', 'shoes', '--locale', 'en_US', '--store', 'DE'], $dsn));
check('categories CLI: the URL from spy_url gets the store prefix -> exit 0', $code === 0 && str_contains($out, 'shoes  /DE/en/shoes'));
check('categories: a URL that already has the store prefix is not prefixed twice', df2_categories($pdo, ['hats'], 'en_US', 'DE')['rows'][0]['url'] === '/DE/en/hats');
[$code, $out] = facts($dir, array_merge(['categories', '--key', 'ghost', '--locale', 'en_US'], $dsn));
check('categories CLI: a key with no URL -> exit 1', $code === 1 && str_contains($out, 'ghost: no URL'));

// accounts
$accounts = df2_accounts($pdo, ['anna@x.test', 'bob@x.test', 'who@x.test']);
check('accounts: roles and permission keys; PlaceOrder flagged per account', $accounts['rows'][0]['roles'] === ['Buyer'] && $accounts['rows'][0]['placeOrder'] && !$accounts['rows'][1]['placeOrder'] && count($accounts['missing']) === 2);
[$code, $out] = facts($dir, array_merge(['accounts', '--email', 'anna@x.test'], $dsn));
check('accounts CLI: an account with the permission -> exit 0, no password column printed', $code === 0 && str_contains($out, 'place-order ok') && !stripos($out, 'password'));
[$code, $out] = facts($dir, array_merge(['accounts', '--email', 'bob@x.test'], $dsn));
check('accounts CLI: an account without PlaceOrderPermissionPlugin -> exit 1', $code === 1 && str_contains($out, 'place-order MISSING'));

// hosts
file_put_contents($dir . '/deploy.dev.yml', "version: '0.1'\nnamespace: shop\ngroups:\n    EU:\n        region: EU\n        applications:\n            yves_de:\n                application: yves\n                endpoints:\n                    yves.de.shop.local:\n                        store: DE\n            bo:\n                application: backoffice\n                endpoints:\n                    backoffice.eu.shop.local:\n                        primal: true\n");
[$code, $out] = facts($dir, ['hosts']);
check('hosts CLI: absolute URLs for the storefront per store and the Back Office -> exit 0', $code === 0 && str_contains($out, 'storefront DE') && str_contains($out, 'http://yves.de.shop.local') && str_contains($out, 'Back Office EU') && str_contains($out, 'http://backoffice.eu.shop.local'));
[$code, $out] = facts($dir, ['hosts', '--region', 'XX']);
check('hosts CLI: a region with no application -> exit 1', $code === 1 && str_contains($out, 'MISSING'));
[$code] = facts($dir, ['hosts', '--deploy-file', 'nope.yml']);
check('hosts CLI: no deploy file -> exit 2', $code === 2);

// usage
[$code] = facts($dir, ['products', '--store', 'DE']);
check('a mode without its flags -> exit 2', $code === 2);
[$code, $out] = facts($dir, ['products', '--sku', 'a', '--store', 'DE', '--currency', 'EUR', '--dsn', 'sqlite:' . $dir . '/none/db']);
check('a database that cannot be opened -> exit 2', $code === 2 && str_contains($out, 'Database error'));
[$code, $out] = facts($dir, ['--help']);
check('--help: exit 0, the modes and exit codes', $code === 0 && str_contains($out, 'Exit codes'));

// the CHECK-demo cases
[$code, $out] = facts($dir, array_merge(['products', '--sku', '300_1', '--store', 'DE', '--currency', 'EUR'], $dsn));
check('products: the default price row counts, not a merchant-relationship row of the same price product', $code === 0 && str_contains($out, '300_1  /en/drill-300  25.00 EUR'));
[$code, $out] = facts($dir, array_merge(['products', '--sku', '400_1', '--store', 'DE', '--currency', 'EUR'], $dsn));
check('products: two default rows with different prices -> exit 1, ambiguous', $code === 1 && str_contains($out, 'ambiguous (10.00, 12.00)'));
check('categories: the store prefix for every locale, also when the locale prefix spells the store', df2_categories($pdo, ['shoes'], 'de_DE', 'DE')['rows'][0]['url'] === '/DE/de/schuhe' && df2_categories($pdo, ['shoes'], 'en_US', 'de')['rows'][0]['url'] === '/DE/en/shoes');
[$code, $out] = facts($dir, array_merge(['categories', '--key=shoes', '--locale=de_DE', '--store=DE'], $dsn));
check('categories CLI with --name=value: /DE/de/schuhe', $code === 0 && str_contains($out, 'shoes  /DE/de/schuhe'));
[$code, $out] = facts($dir, array_merge(['products', '--sku', '100_1', '--store', 'DE', '--currancy', 'CHF', '--currency', 'EUR'], $dsn));
check('an unknown option -> exit 2', $code === 2 && str_contains($out, 'Unknown option --currancy'));
[$code] = facts($dir, ['hosts', '--region']);
check('an option without a value -> exit 2', $code === 2);
[$code, $out] = facts($dir, ['hosts', '--deploy-file', $dir . '/deploy.dev.yml']);
check('hosts: an absolute --deploy-file inside the project is read', $code === 0 && str_contains($out, 'storefront DE'));
$outside = sys_get_temp_dir() . '/demo-facts-outside-' . bin2hex(random_bytes(4));
mkdir($outside);
copy($dir . '/deploy.dev.yml', $outside . '/deploy.x.yml');
[$code, $out] = facts($dir, ['hosts', '--deploy-file', $outside . '/deploy.x.yml']);
check('hosts: a --deploy-file outside the project -> exit 2', $code === 2 && str_contains($out, 'outside the project'));
$noProject = $outside . '/np';
mkdir($noProject);
[$code] = facts($noProject, array_merge(['products', '--sku', '100_1', '--store', 'DE', '--currency', 'EUR'], $dsn));
check('no composer.json in the working folder -> exit 2, nothing written', $code === 2 && !is_dir($noProject . '/.ai-dev'));
$linked = $outside . '/linked';
mkdir($linked);
file_put_contents($linked . '/composer.json', '{}');
symlink($outside, $linked . '/.ai-dev');
[$code] = facts($linked, array_merge(['products', '--sku', '100_1', '--store', 'DE', '--currency', 'EUR'], $dsn));
check('a symlinked .ai-dev outside the project -> exit 2, nothing written', $code === 2 && !is_dir($outside . '/demo-facts'));
$deep = $outside . '/deep';
mkdir($deep . '/.ai-dev', 0777, true);
mkdir($outside . '/facts-target');
file_put_contents($deep . '/composer.json', '{}');
copy($dir . '/deploy.dev.yml', $deep . '/deploy.dev.yml');
symlink($outside . '/facts-target', $deep . '/.ai-dev/demo-facts');
[$code] = facts($deep, ['hosts']);
check('a symlinked .ai-dev/demo-facts outside the project -> exit 2, nothing written', $code === 2 && !is_file($outside . '/facts-target/hosts.json'));
unlink($deep . '/.ai-dev/demo-facts');
mkdir($deep . '/.ai-dev/demo-facts');
file_put_contents($outside . '/facts-target/target.json', 'keep');
symlink($outside . '/facts-target/target.json', $deep . '/.ai-dev/demo-facts/hosts.json');
[$code] = facts($deep, ['hosts']);
check('a symlinked result file -> exit 2, the target unchanged', $code === 2 && file_get_contents($outside . '/facts-target/target.json') === 'keep');
unlink($deep . '/.ai-dev/demo-facts/hosts.json');
[$code] = facts($deep, ['hosts']);
check('hosts in a plain .ai-dev/demo-facts folder: written', $code === 0 && is_file($deep . '/.ai-dev/demo-facts/hosts.json'));
exec('rm -rf ' . escapeshellarg($outside));

$pdo->exec("INSERT INTO spy_product_abstract VALUES (6, '600'); INSERT INTO spy_product VALUES (61, '600_1', 6); INSERT INTO spy_url VALUES ('/en/a-600', 1, 6, NULL); INSERT INTO spy_price_product VALUES (6, NULL, 61, 1); INSERT INTO spy_price_product_store VALUES (600, 6, 1, 1, NULL); INSERT INTO spy_price_product_default VALUES (6, 600);");
[$code, $out] = facts($dir, array_merge(['products', '--sku', '600_1', '--store', 'DE', '--currency', 'EUR'], $dsn));
check('products: a default row with no gross price -> exit 1, named, never 0.00', $code === 1 && str_contains($out, 'NO PRICE') && str_contains($out, 'no gross price') && !str_contains($out, '0.00'));

// The database modes run in the project container, which can have PHP 7.4. The checker needs the vendor/
// of this repository; the CI job without it runs the checker in the Validation job instead.
if (!is_file(__DIR__ . '/../../../../../../vendor/autoload.php')) {
    echo "  skip demo-facts.php runs on PHP 7.4: no vendor/autoload.php for bin/php74-check.php\n";
} else {
    $process = proc_open([PHP_BINARY, __DIR__ . '/../../../../../../bin/php74-check.php', SCRIPT], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    check('demo-facts.php runs on PHP 7.4 (bin/php74-check.php)', proc_close($process) === 0);
    str_contains((string)$out, 'php74-check: OK') || print($out);
}

exec('rm -rf ' . escapeshellarg($dir));
exit($failures === 0 ? 0 : 1);

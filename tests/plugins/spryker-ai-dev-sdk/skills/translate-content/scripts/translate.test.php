<?php

declare(strict_types=1);

/** Zero-dependency test for translate-content/scripts/translate.php. Run: php tests/plugins/spryker-ai-dev-sdk/skills/translate-content/scripts/translate.test.php */

require __DIR__ . '/../../../../../../plugins/spryker-ai-dev-sdk/skills/translate-content/scripts/translate.php';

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

$root = sys_get_temp_dir() . '/translate_' . getmypid();
@mkdir($root . '/data/import/common', 0777, true);
@mkdir($root . '/vendor/spryker/shop/data/import', 0777, true);
file_put_contents($root . '/data/import/common/category.csv', "category_key,name.en_US,name.pl_PL,url.en_US,url.pl_PL,attribute_key_1.en_US,attribute_key_1.pl_PL\nc1,Shoes,Buty,/en/shoes,/pl/shoes,material,material\nc2,Hats,Hats,/en/hats,/pl/hats,size,size\n");
file_put_contents($root . '/vendor/spryker/shop/data/import/glossary.csv', "key,translation,locale\nk1,Sign in,en_US\nk1,Zaloguj,pl_PL\nk2,Cart,en_US\nk2,Koszyk,pl_PL\nk3,Home,en_US\nk3,Dom,pl_PL\n");
$branchCsv = "key,translation,locale\nk1,Zaloguj sie,en_US\n";
$branchCsv = "key,translation,locale\nk1,Sign in,en_US\nk1,Logowanie,pl_PL\nk4,Wishlist,en_US\nk4,Lista zyczen,pl_PL\n";
$git = static function (array $a) use ($branchCsv): ?string {
    return match (true) {
        $a[0] === 'rev-parse' => "master\n",
        $a[0] === 'for-each-ref' => "master\nfeature/pl\norigin/HEAD\n",
        $a[0] === 'ls-tree' && $a[3] === 'feature/pl' => "data/import/glossary.csv\ndata/import/readme.md\n",
        $a[0] === 'show' && $a[1] === 'feature/pl:data/import/glossary.csv' => $branchCsv,
        default => null,
    };
};

$sources = translate_collect_sources($root, 'pl_PL', $git);
$origins = array_column($sources, 'origin');
check('harvest: sources come from the work tree, another branch and vendor, not the current branch', count($sources) === 3 && str_starts_with($origins[0], 'tree:') && str_starts_with($origins[1], 'branch:feature/pl:') && str_starts_with($origins[2], 'vendor:'));
$h = translate_harvest($sources, 'pl_PL', 'en_US');
check('harvest: column pairs and glossary pairs are harvested', ($h['map']['Shoes']['target'] ?? '') === 'Buty' && ($h['map']['Cart']['target'] ?? '') === 'Koszyk' && ($h['map']['Wishlist']['target'] ?? '') === 'Lista zyczen');
check('harvest: an untranslated cell, a url and attribute_key_N are not harvested', !isset($h['map']['Hats']) && !isset($h['map']['/en/shoes']) && !isset($h['map']['material']));
check('harvest: the first source wins, the disagreeing one is listed as a conflict', ($h['map']['Sign in']['target'] ?? '') === 'Logowanie' && count($h['conflicts']) === 1 && $h['conflicts'][0]['target'] === 'Zaloguj' && $h['conflicts'][0]['kept'] === 'Logowanie');

ob_start();
$code = translate_main(['translate.php', 'harvest', '--locale', 'pl_PL'], $root, ['git' => $git]);
$out = (string) ob_get_clean();
$map = translate_parse_csv((string) file_get_contents($root . '/.ai-dev/translation-harvest.pl_PL.csv'));
check('harvest CLI: exit 0, map under .ai-dev with source,target,origin, conflicts file, at most 12 lines', $code === 0 && $map['header'] === ['source', 'target', 'origin'] && count($map['rows']) === 5 && is_file($root . '/.ai-dev/translation-harvest.pl_PL.conflicts.csv') && substr_count($out, "\n") <= 12);
ob_start();
$none = translate_main(['translate.php', 'harvest', '--locale', 'xx_XX'], $root, ['git' => $git]);
ob_end_clean();
check('harvest CLI: no translation for the locale → exit 1', $none === 1);
check('harvest CLI: no --locale → exit 2', (static function () use ($root, $git): int { ob_start(); $c = translate_main(['translate.php', 'harvest'], $root, ['git' => $git]); ob_end_clean(); return $c; })() === 2);

// url-map
$redirects = [['url' => '/pl/buty-old', 'to_url' => '/pl/buty'], ['url' => '/pl/same', 'to_url' => '/pl/same'], ['url' => '', 'to_url' => '/pl/x']];
check('url-map: only a changed path is a mapping', translate_url_map($redirects) === [['/pl/buty-old', '/pl/buty']]);
check('url-map: the query is read-only and names the locale', str_starts_with(translate_redirect_sql("pl_PL'; DROP"), 'SELECT ') && str_contains(translate_redirect_sql("pl_PL'; DROP"), "locale_name = 'plPL'") === false && !str_contains(translate_redirect_sql("pl_PL'; DROP"), ';'));
$ran = [];
$run = static function (array $argv, ?string $cwd = null) use (&$ran): array {
    $ran[] = $argv;

    return ['code' => 0, 'out' => "/pl/a-old\t/pl/a\n/pl/b-old\t/pl/b\n"];
};
ob_start();
$c = translate_main(['translate.php', 'url-map', '--locale', 'pl_PL'], $root, ['run' => $run]);
$out = (string) ob_get_clean();
$um = translate_parse_csv((string) file_get_contents($root . '/.ai-dev/urlmap.pl_PL.csv'));
check('url-map CLI: reads through docker/sdk cli, writes source,target, prints the apply command and does not run it', $c === 0 && $ran[0][0] === 'docker/sdk' && count($ran) === 1 && $um['header'] === ['source', 'target'] && count($um['rows']) === 2 && str_contains($out, 'apply-translations') && !str_contains($out, 'secret'));
file_put_contents($root . '/red.csv', "url,to_url\n/pl/x,/pl/x\n");
ob_start();
$c1 = translate_main(['translate.php', 'url-map', '--locale', 'pl_PL', '--redirects', $root . '/red.csv', '--out', $root . '/m.csv'], $root, ['run' => $run]);
ob_end_clean();
check('url-map CLI: no changed redirect → exit 1', $c1 === 1);
$fail = static fn (array $a, ?string $c = null): array => ['code' => 1, 'out' => ''];
$c2 = (static function () use ($root, $fail): int { ob_start(); $r = @translate_main(['translate.php', 'url-map', '--locale', 'pl_PL'], $root, ['run' => $fail]); ob_end_clean(); return $r; })();
check('url-map CLI: a failed query → exit 2', $c2 === 2);

// kv-check
check('kv-check: the KV key lowercases the locale and the key', translate_kv_key('translation', 'en_GB', 'checkout.payment.provider.DummyPayment') === 'kv:translation:en_gb:checkout.payment.provider.dummypayment');
check('kv-check: a JSON entry is decoded to value and timestamp', translate_kv_decode('{"value":"Hi","_timestamp":1700}') === ['value' => 'Hi', 'ts' => 1700]);
$v = translate_kv_verdicts(['de_DE' => ['value' => 'Anmelden', 'ts' => 2000], 'pl_PL' => ['value' => 'Sign in', 'ts' => 2000], 'it_IT' => ['value' => 'Accedi', 'ts' => 100], 'fr_FR' => null], ['de_DE' => 'Anmelden', 'pl_PL' => 'Zaloguj', 'it_IT' => 'Accedi']);
check('kv-check: ok, value differs from the glossary, old timestamp, missing', $v['de_DE']['verdict'] === 'ok' && $v['pl_PL']['verdict'] === 'stale' && $v['it_IT']['verdict'] === 'stale' && str_contains($v['it_IT']['why'], 'timestamp') && $v['fr_FR']['verdict'] === 'missing');
mkdir($root . '/g');
file_put_contents($root . '/g/glossary.de_DE.csv', "key,translation,locale\nauth.login,Anmelden,de_DE\n");
$calls = [];
$kv = static function (array $argv, ?string $cwd = null) use (&$calls): array {
    $calls[] = $argv;
    if ($argv[0] === 'docker' && $argv[1] === 'ps') {
        return ['code' => 0, 'out' => "spryker_dev_1\nspryker_key_value_store_1\n"];
    }

    return ['code' => 0, 'out' => '{"value":"Anmelden","_timestamp":2000}'];
};
ob_start();
$k = translate_main(['translate.php', 'kv-check', '--resource', 'translation', '--key', 'auth.Login', '--locales', 'de_DE', '--db', '2', '--glossary', $root . '/g'], $root, ['run' => $kv]);
$kout = (string) ob_get_clean();
$get = end($calls);
check('kv-check CLI: reads GET on the lowercased key in the numbered db, only reads, exit 0', $k === 0 && $get === ['docker', 'exec', 'spryker_key_value_store_1', 'valkey-cli', '-n', '2', 'GET', 'kv:translation:de_de:auth.login'] && str_contains($kout, 'ok'));
$stale = static fn (array $a, ?string $c = null): array => $a[1] === 'ps' ? ['code' => 0, 'out' => "x_key_value_store_1\n"] : ['code' => 0, 'out' => '{"value":"Sign in","_timestamp":1}'];
ob_start();
$k2 = translate_main(['translate.php', 'kv-check', '--resource', 'translation', '--key', 'auth.login', '--locales', 'de_DE', '--db', '2', '--glossary', $root . '/g'], $root, ['run' => $stale]);
$k2out = (string) ob_get_clean();
check('kv-check CLI: a stale value → exit 1 with the publish command', $k2 === 1 && str_contains($k2out, 'publish:trigger-events -r translation'));
$k3 = (static function () use ($root, $kv): int { $r = @translate_main(['translate.php', 'kv-check', '--resource', 'translation', '--key', 'a', '--locales', 'de_DE'], $root, ['run' => $kv]); return $r; })();
check('kv-check CLI: no --db → exit 2', $k3 === 2);

$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
foreach ($it as $e) {
    $e->isDir() ? @rmdir($e->getPathname()) : @unlink($e->getPathname());
}
@rmdir($root);
echo "\n{$count} checks, {$failures} failed\n";
exit($failures === 0 ? 0 : 1);

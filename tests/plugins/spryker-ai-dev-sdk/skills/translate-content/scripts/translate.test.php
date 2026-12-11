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
        $a[0] === 'for-each-ref' && $a[1] === '--format=%(refname)' => "refs/heads/master\nrefs/heads/feature/pl\nrefs/remotes/origin/HEAD\n",
        $a[0] === 'ls-tree' && $a[3] === 'refs/heads/feature/pl' => "data/import/glossary.csv\ndata/import/readme.md\n",
        $a[0] === 'show' && $a[1] === 'refs/heads/feature/pl:./data/import/glossary.csv' => $branchCsv,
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
// a local branch and a remote-tracking branch whose names start with `-` are read as refs, not as options (real git)
$repo = $root . '/dashrepo';
@mkdir($repo . '/data/import', 0777, true);
file_put_contents($repo . '/data/import/glossary.csv', "key,translation,locale\nk1,Sign in,en_US\nk1,Logowanie,pl_PL\n");
exec('cd ' . escapeshellarg($repo) . ' && git -c init.defaultBranch=main init -q . && git add -A && git -c user.email=t@t -c user.name=t commit -q -m a && git update-ref refs/heads/-pl HEAD && git update-ref refs/remotes/origin/-de HEAD');
$realGit = static fn (array $a): ?string => (($r = translate_run(array_merge(['git', '-C', $repo], $a))) && $r['code'] === 0) ? $r['out'] : null;
$dashOrigins = array_column(translate_collect_sources($repo, 'pl_PL', $realGit), 'origin');
check('harvest: refs/heads/-pl and refs/remotes/origin/-de → read, origins name the branches as before', in_array('branch:-pl:data/import/glossary.csv', $dashOrigins, true) && in_array('branch:origin/-de:data/import/glossary.csv', $dashOrigins, true) && !in_array('branch:main:data/import/glossary.csv', $dashOrigins, true));
// a project in a subfolder of the git repository: the branch files are read from that subfolder (real git)
$mono = $root . '/monorepo';
@mkdir($mono . '/shop/data/import', 0777, true);
file_put_contents($mono . '/shop/data/import/glossary.csv', "key,translation,locale\nk9,Basket,en_US\nk9,Koszyk sklepu,pl_PL\n");
exec('cd ' . escapeshellarg($mono) . ' && git -c init.defaultBranch=main init -q . && git add -A && git -c user.email=t@t -c user.name=t commit -q -m a && git branch feature/pl');
$monoGit = static fn (array $a): ?string => (($r = translate_run(array_merge(['git', '-C', $mono . '/shop'], $a))) && $r['code'] === 0) ? $r['out'] : null;
$monoSources = array_values(array_filter(translate_collect_sources($mono . '/shop', 'pl_PL', $monoGit), static fn (array $s): bool => str_starts_with($s['origin'], 'branch:')));
check('harvest: project in a subfolder of the repository → the branch file is read', count($monoSources) === 1 && $monoSources[0]['origin'] === 'branch:feature/pl:data/import/glossary.csv' && (translate_harvest($monoSources, 'pl_PL', 'en_US')['map']['Basket']['target'] ?? '') === 'Koszyk sklepu');

ob_start();
$code = translate_main(['translate.php', 'harvest', '--locale', 'pl_PL'], $root, ['git' => $git]);
$out = (string) ob_get_clean();
$map = translate_parse_csv((string) file_get_contents($root . '/.ai-dev/translate/translation-harvest.pl_PL.csv'));
check('harvest CLI: exit 0, map under .ai-dev with source,target,origin, conflicts file, at most 12 lines', $code === 0 && $map['header'] === ['source', 'target', 'origin'] && count($map['rows']) === 5 && is_file($root . '/.ai-dev/translate/translation-harvest.pl_PL.conflicts.csv') && substr_count($out, "\n") <= 12);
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
$um = translate_parse_csv((string) file_get_contents($root . '/.ai-dev/translate/urlmap.pl_PL.csv'));
check('url-map CLI: reads through docker/sdk cli, writes source,target, prints the apply command and does not run it', $c === 0 && $ran[0][0] === 'docker/sdk' && count($ran) === 1 && $um['header'] === ['source', 'target'] && count($um['rows']) === 2 && str_contains($out, 'apply-translations') && !str_contains($out, 'secret'));
file_put_contents($root . '/red.csv', "url,to_url\n/pl/x,/pl/x\n");
ob_start();
$c1 = translate_main(['translate.php', 'url-map', '--locale', 'pl_PL', '--redirects', $root . '/red.csv', '--out', '.ai-dev/translate/m.csv'], $root, ['run' => $run]);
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

// --- defects of the check run ---
$q = static function (array $argv, string $cwd, array $probes = []): array { ob_start(); $c = @translate_main($argv, $cwd, $probes); $o = (string) ob_get_clean(); return [$c, $o]; };
$noGit = static fn (array $a): ?string => null;
// writes outside the project
$proj = $root . '/proj';
@mkdir($proj . '/data/import/common', 0777, true);
file_put_contents($proj . '/data/import/common/glossary.en_US.csv', "key,translation,locale\ncart.title,Shopping cart,en_US\n");
file_put_contents($proj . '/data/import/common/glossary.it_IT.csv', "key,translation,locale\ncart.title,Carrello,it_IT\n");
[$c] = $q(['t', 'harvest', '--locale', 'it_IT', '--out', '../outside-harvest.csv'], $proj, ['git' => $noGit]);
check('harvest: --out ../x outside the project → exit 2, nothing written', $c === 2 && !is_file($root . '/outside-harvest.csv'));
[$c] = $q(['t', 'harvest', '--locale', 'it_IT', '--out', $root . '/abs/h.csv'], $proj, ['git' => $noGit]);
check('harvest: absolute --out outside the project → exit 2', $c === 2 && !is_dir($root . '/abs'));
[$c] = $q(['t', 'url-map', '--locale', '/../../../url-escape', '--redirects', $root . '/red.csv'], $proj, []);
check('url-map: a locale that is not xx_XX → exit 2', $c === 2 && !is_file(dirname($root) . '/url-escape.csv'));
[$c] = $q(['t', 'harvest', '--locale', '../it'], $proj, ['git' => $noGit]);
check('harvest: a locale that is not xx_XX → exit 2', $c === 2);
@mkdir($root . '/linktarget');
$proj2 = $root . '/proj2';
@mkdir($proj2 . '/data/import', 0777, true);
copy($proj . '/data/import/common/glossary.en_US.csv', $proj2 . '/data/import/glossary.en_US.csv');
copy($proj . '/data/import/common/glossary.it_IT.csv', $proj2 . '/data/import/glossary.it_IT.csv');
symlink($root . '/linktarget', $proj2 . '/.ai-dev');
[$c] = $q(['t', 'harvest', '--locale', 'it_IT'], $proj2, ['git' => $noGit]);
check('harvest: .ai-dev is a symlink to a folder outside the project → exit 2, nothing written there', $c === 2 && glob($root . '/linktarget/*') === []);
// per-locale glossary files of the work tree
$oldIt = "key,translation,locale\ncart.title,Shopping cart,en_US\ncart.title,Carrello acquisti,it_IT\n";
$gitOld = static fn (array $a): ?string => match (true) {
    $a[0] === 'rev-parse' => "main\n",
    $a[0] === 'for-each-ref' => "refs/heads/main\nrefs/heads/old-it\n",
    $a[0] === 'ls-tree' => "data/import/glossary.csv\n",
    $a[0] === 'show' => $oldIt,
    default => null,
};
[$c] = $q(['t', 'harvest', '--locale', 'it_IT'], $proj, ['git' => $gitOld]);
$hm = translate_parse_csv((string) @file_get_contents($proj . '/.ai-dev/translate/translation-harvest.it_IT.csv'))['rows'];
check('harvest: glossary.en_US.csv + glossary.it_IT.csv of the work tree are joined by key, and the work tree wins', $c === 0 && ($hm[0]['target'] ?? '') === 'Carrello' && str_starts_with($hm[0]['origin'] ?? '', 'tree:'));
// not a project
@mkdir($root . '/empty');
[$c] = $q(['t', 'harvest', '--locale', 'it_IT'], $root . '/empty', ['git' => $noGit]);
check('harvest: no data/import and no git → exit 2', $c === 2);
// url-map: chains, other locales, header case
file_put_contents($proj . '/r.csv', "URL,TO_URL\n/it/a,/it/b\n/it/b,/it/c\n/en/components,/en/parts\n");
[$c, $o] = $q(['t', 'url-map', '--locale', 'it_IT', '--redirects', $proj . '/r.csv'], $proj, []);
$um = translate_parse_csv((string) @file_get_contents($proj . '/.ai-dev/translate/urlmap.it_IT.csv'))['rows'];
check('url-map: header case ignored, chains resolved to the end, other locale prefixes dropped', $c === 0 && $um === [['source' => '/it/a', 'target' => '/it/c'], ['source' => '/it/b', 'target' => '/it/c']]);
[$c] = $q(['t', 'url-map', '--locale', 'it_IT', '--redirects', $proj . '/r.csv', '--out', '../url-out.csv'], $proj, []);
check('url-map: --out outside the project → exit 2', $c === 2 && !is_file($root . '/url-out.csv'));
// url-map: --db-name into a shell string
$seen = [];
$probe = static function (array $argv, ?string $cwd = null) use (&$seen): array { $seen[] = $argv; return ['code' => 0, 'out' => "/it/a\t/it/b\n"]; };
[$c] = $q(['t', 'url-map', '--locale', 'it_IT', '--db-name', 'spryker; rm -rf data #'], $proj, ['run' => $probe]);
check('url-map: --db-name with shell characters → exit 2, nothing run', $c === 2 && $seen === []);
// url-map: the printed command works on demo-shop files
file_put_contents($proj . '/data/import/common/navigation_node.csv', "navigation_key,node_key,parent_node_key,node_type,title.en_US,url.en_US,css_class.en_US,title.it_IT,url.it_IT,css_class.it_IT,valid_from,valid_to\nMAIN,n1,,link,Furniture,/en/furniture,,Mobili,/it/a,,,\n");
file_put_contents($proj . '/data/import/common/content_banner.csv', "key,name,description,title.default,title.it_IT,subtitle.default,subtitle.it_IT,image_url.default,image_url.it_IT,click_url.default,click_url.it_IT,alt_text.default,alt_text.it_IT\nbr-1,B,D,T,T,S,S,/i.jpg,/i.jpg,/en/x,/it/a,A,A\n");
file_put_contents($proj . '/data/import/common/category.csv', "category_key,parent_category_key,name.it_IT\nc1,,Mobili\n");
[$c, $o] = $q(['t', 'url-map', '--locale', 'it_IT', '--redirects', $proj . '/r.csv'], $proj, []);
check('url-map: the printed apply commands name the column that holds the links in each file, and not category.csv', $c === 0 && str_contains($o, 'navigation_node.csv --source-column url.it_IT --target-column url.it_IT') && str_contains($o, 'content_banner.csv --source-column click_url.it_IT --target-column click_url.it_IT') && !str_contains($o, 'category.csv'));
$csvTool = __DIR__ . '/../../../../../../plugins/spryker-ai-dev-sdk/skills/spryker-import-tools/scripts/csv.php';
$ok = true;
foreach (explode("\n", $o) as $line) {
    if (preg_match('/^\s+php <CSV> (.*)$/', $line, $m)) {
        $cmd = 'cd ' . escapeshellarg($proj) . ' && php ' . escapeshellarg($csvTool) . ' ' . $m[1] . ' 2>&1';
        exec($cmd, $lines, $rc);
        $ok = $ok && $rc === 0;
    }
}
check('url-map: each printed command runs on the files (exit 0) and rewrites the banner link', $ok && str_contains((string) file_get_contents($proj . '/data/import/common/content_banner.csv'), '/it/c') && str_contains((string) file_get_contents($proj . '/data/import/common/navigation_node.csv'), '/it/c'));
// kv-check: --glossary that matches nothing
$kvIt = static fn (array $a, ?string $c = null): array => $a[1] === 'ps' ? ['code' => 0, 'out' => "x_key_value_store_1\n"] : ['code' => 0, 'out' => '{"value":"Shopping cart","_timestamp":1765270000}'];
[$c, $o] = $q(['t', 'kv-check', '--resource', 'translation', '--key', 'cart.title', '--locales', 'it_IT', '--db', '1', '--glossary', 'nosuchdir'], $proj, ['run' => $kvIt]);
check('kv-check: --glossary with no matching file → exit 2, not ok', $c === 2 && !preg_match('/it_IT\s+ok/', $o));
@mkdir($proj . '/gl');
file_put_contents($proj . '/gl/glossary.csv', "key,translation,locale\ncart.title,Carrello,it_IT\n");
[$c, $o] = $q(['t', 'kv-check', '--resource', 'translation', '--key', 'cart.title', '--locales', 'it_IT', '--db', '1', '--glossary', 'gl'], $proj, ['run' => $kvIt]);
check('kv-check: an interleaved glossary.csv is read too → stale, exit 1', $c === 1 && str_contains($o, 'value differs from the glossary'));
// --out only under .ai-dev/
$before = (string) file_get_contents($proj . '/data/import/common/category.csv');
[$c] = $q(['t', 'harvest', '--locale', 'it_IT', '--out', 'data/import/common/category.csv'], $proj, ['git' => $gitOld]);
check('harvest: --out onto a project data file → exit 2, the file is unchanged', $c === 2 && file_get_contents($proj . '/data/import/common/category.csv') === $before);
[$c] = $q(['t', 'harvest', '--locale', 'it_IT', '--out', 'data/import/x.csv'], $proj, ['git' => $gitOld]);
check('harvest: --out outside .ai-dev/ (new file under data/import) → exit 2', $c === 2 && !is_file($proj . '/data/import/x.csv'));
[$c] = $q(['t', 'harvest', '--locale', 'it_IT', '--out', '.ai-dev/translate/sub/h.csv'], $proj, ['git' => $gitOld]);
check('harvest: --out under .ai-dev/ → written', $c === 0 && is_file($proj . '/.ai-dev/translate/sub/h.csv'));
// --out: its own folder, never a state file it did not write
@mkdir($proj . '/.ai-dev', 0777, true);
file_put_contents($proj . '/.ai-dev/gate-baseline.json', '{"baseline":1}');
[$c] = $q(['t', 'harvest', '--locale', 'it_IT', '--out', '.ai-dev/gate-baseline.json'], $proj, ['git' => $gitOld]);
check('harvest: --out onto .ai-dev/gate-baseline.json → exit 2, the file is unchanged', $c === 2 && file_get_contents($proj . '/.ai-dev/gate-baseline.json') === '{"baseline":1}');
file_put_contents($proj . '/.ai-dev/translate/notes.csv', "a,b\n1,2\n");
[$c] = $q(['t', 'harvest', '--locale', 'it_IT', '--out', '.ai-dev/translate/notes.csv'], $proj, ['git' => $gitOld]);
check('harvest: --out onto an existing CSV it did not write → exit 2', $c === 2 && file_get_contents($proj . '/.ai-dev/translate/notes.csv') === "a,b\n1,2\n");
[$c] = $q(['t', 'harvest', '--locale', 'it_IT'], $proj, ['git' => $gitOld]);
[$c2] = $q(['t', 'harvest', '--locale', 'it_IT'], $proj, ['git' => $gitOld]);
check('harvest: run twice → its own map is overwritten, exit 0', $c === 0 && $c2 === 0);
// help length
[$c, $o] = $q(['t', '--help'], $proj, []);
check('--help: at most 12 lines', $c === 0 && substr_count($o, "\n") <= 12);

$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
foreach ($it as $e) {
    $e->isDir() ? @rmdir($e->getPathname()) : @unlink($e->getPathname());
}
@rmdir($root);
echo "\n{$count} checks, {$failures} failed\n";
exit($failures === 0 ? 0 : 1);

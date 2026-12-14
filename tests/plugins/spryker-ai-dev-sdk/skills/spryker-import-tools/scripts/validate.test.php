<?php

declare(strict_types=1);

/** The scripts under test, in the plugin folder. */
const SCRIPT_DIR = __DIR__ . '/../../../../../../plugins/spryker-ai-dev-sdk/skills/spryker-import-tools/scripts';

/** Zero-dependency test for scripts/validate.php. Run: php tests/plugins/spryker-ai-dev-sdk/skills/spryker-import-tools/scripts/validate.test.php */

require SCRIPT_DIR . '/validate.php';

$failures = 0;
$count = 0;
function check(string $name, bool $ok): void
{
    global $failures, $count;
    $count++;
    echo ($ok ? "  ok   " : "  FAIL ") . $name . "\n";
    if (!$ok) {
        $failures++;
    }
}

// --- refs: store references ⊆ declared stores (concept-free; AI passes column+allowed) ---
$storeData = ['header' => ['sku', 'store'], 'rows' => [
    ['sku' => 'A', 'store' => 'US'],
    ['sku' => 'B', 'store' => 'DE'],   // offending: DE not declared
    ['sku' => 'C', 'store' => ''],     // empty skipped
]];
$f = validate_refs($storeData, ['store'], ['US', 'CA']);
check('refs: 1 offending value', count($f) === 1);
check('refs: identifies DE at row 1', $f[0]['value'] === 'DE' && $f[0]['row'] === 1);
check('refs: empty cell skipped', validate_refs(['header' => ['store'], 'rows' => [['store' => '']]], ['store'], ['US']) === []);
check('refs: all valid → none', validate_refs(['header' => ['store'], 'rows' => [['store' => 'US']]], ['store'], ['US', 'CA']) === []);

// A wrong/missing column must not silently pass.
// currency_store.csv uses 'store_name', not 'store' — checking 'store' must be a finding, not ok.
$wrongCol = validate_refs(['header' => ['currency_code', 'store_name'], 'rows' => [['currency_code' => 'USD', 'store_name' => 'US']]], ['store'], ['US', 'CA']);
check('refs: missing column flagged (no false pass)', count($wrongCol) === 1 && $wrongCol[0]['value'] === 'MISSING COLUMN');
check('refs: correct column name passes', validate_refs(['header' => ['currency_code', 'store_name'], 'rows' => [['currency_code' => 'USD', 'store_name' => 'US']]], ['store_name'], ['US', 'CA']) === []);

// refs with --split (multi-value cell like included_store_names "US,CA")
$multi = ['header' => ['cat', 'included'], 'rows' => [['cat' => 'root', 'included' => 'US,CA'], ['cat' => 'x', 'included' => 'US,MX']]];
$fm = validate_refs($multi, ['included'], ['US', 'CA'], ',');
check('refs split: MX flagged, US/CA ok', count($fm) === 1 && $fm[0]['value'] === 'MX');

// --- required: no blank cells (is_searchable) ---
$data = ['header' => ['sku', 'is_searchable.en_US'], 'rows' => [
    ['sku' => 'A', 'is_searchable.en_US' => 'yes'],
    ['sku' => 'B', 'is_searchable.en_US' => ''],   // blank → silent-unsearchable
]];
$fr = validate_required($data, ['is_searchable.en_US']);
check('required: 1 blank found', count($fr) === 1 && $fr[0]['row'] === 1);
check('required: missing column flagged', validate_required($data, ['nope'])[0]['row'] === 'header');
check('required: all filled → none', validate_required(['header' => ['a'], 'rows' => [['a' => 'x']]], ['a']) === []);

// --- unique: no repeated values (URL uniqueness after prefix rewrite) ---
$uniq = ['header' => ['sku', 'url'], 'rows' => [
    ['sku' => 'A', 'url' => '/fr/widget'],
    ['sku' => 'B', 'url' => '/fr/widget'],   // collision
    ['sku' => 'C', 'url' => '/fr/gadget'],
    ['sku' => 'D', 'url' => ''],             // empty ignored
    ['sku' => 'E', 'url' => ''],
]];
$u = validate_unique($uniq, 'url');
check('unique: 1 duplicated value found', count($u) === 1 && $u[0]['value'] === '/fr/widget');
check('unique: reports colliding rows', $u[0]['rows'] === [0, 1]);
check('unique: empty cells ignored', validate_unique(['header' => ['url'], 'rows' => [['url' => ''], ['url' => '']]], 'url') === []);
check('unique: all distinct → none', validate_unique(['header' => ['u'], 'rows' => [['u' => 'a'], ['u' => 'b']]], 'u') === []);
check('unique: missing column flagged', validate_unique($uniq, 'nope')[0]['value'] === 'MISSING COLUMN');

// --- absent: literal sweep across text files ---
$tmp = sys_get_temp_dir() . '/validate_' . getmypid();
@mkdir($tmp, 0777, true);
file_put_contents($tmp . '/config.php', "<?php\nreturn ['store' => 'DE', 'locale' => 'de_DE'];\n");
file_put_contents($tmp . '/clean.php', "<?php\nreturn ['store' => 'US'];\n");
$fa = validate_absent([$tmp . '/config.php', $tmp . '/clean.php'], ['DE', 'de_DE']);
check('absent: 2 hits in config.php', count($fa) === 2);
check('absent: clean file no hits', count(array_filter($fa, fn ($x) => str_contains($x['file'], 'clean'))) === 0);
check('absent: reports line numbers', $fa[0]['line'] === 2);
check('absent: no strings present → none', validate_absent([$tmp . '/clean.php'], ['DE', 'de_DE']) === []);
check('absent: unreadable file flagged', validate_absent(['/no/such/file'], ['x'])[0]['string'] === 'CANNOT READ FILE');
// directory args must be recursed, not silently passed (fopen on a dir succeeds and fgets fails → a false ok)
@mkdir($tmp . '/sub', 0777, true);
file_put_contents($tmp . '/sub/nested.php', "<?php\n// store DE here\n");
$faDir = validate_absent([$tmp], ['DE']);
check('absent: directory arg is recursed (finds hit in top-level file)', count(array_filter($faDir, fn ($x) => str_contains($x['file'], 'config.php'))) === 1);
check('absent: directory arg recurses into subdirs', count(array_filter($faDir, fn ($x) => str_contains($x['file'], 'nested.php'))) === 1);
check('absent: directory with no match → clean (not a silent skip of a real scan)', validate_absent([$tmp . '/sub'], ['ZZZ_absent_token']) === []);
check('absent: empty needle set on a dir → no hits', validate_absent([$tmp], []) === []);

// --- paths: source: extraction + existence ---
file_put_contents($tmp . '/exists.csv', "a\n1\n");
file_put_contents($tmp . '/import.yml', implode("\n", [
    'version: 0',
    'actions:',
    '  - data_entity: store',
    '    source: exists.csv',
    '  - data_entity: currency',
    "    source: 'missing.csv'",
]) . "\n");
$fp = validate_paths($tmp . '/import.yml', $tmp);
check('paths: 1 missing source', count($fp) === 1);
check('paths: identifies missing.csv (quotes stripped)', $fp[0]['source'] === 'missing.csv');

// --- CLI round-trip ---
$php = PHP_BINARY;
$lib = escapeshellarg(SCRIPT_DIR . '/validate.php');
$csvFile = $tmp . '/rows.csv';
// self-contained fixture (no csv skill dependency)
file_put_contents($csvFile, "sku,store\nA,US\nB,DE\nC,\n");
$json = shell_exec("{$php} {$lib} refs " . escapeshellarg($csvFile) . " --column store --in US,CA 2>&1");
$rep = json_decode((string) $json, true);
check('CLI refs: status error (DE offends)', ($rep['status'] ?? '') === 'error');
check('CLI refs: findingCount 1', ($rep['findingCount'] ?? null) === 1);

$okJson = shell_exec("{$php} {$lib} refs " . escapeshellarg($csvFile) . " --column store --in US,CA,DE 2>&1");
$okRep = json_decode((string) $okJson, true);
check('CLI refs: status ok when all allowed', ($okRep['status'] ?? '') === 'ok');

// --quiet: no output, exit code carries the result (0 clean / 2 findings).
exec("{$php} {$lib} refs " . escapeshellarg($csvFile) . ' --column store --in US,CA --quiet 2>&1', $qOut, $qCode);
check('CLI --quiet: no output on findings', $qOut === []);
check('CLI --quiet: exit 2 on findings', $qCode === 2);
exec("{$php} {$lib} refs " . escapeshellarg($csvFile) . ' --column store --in US,CA,DE --quiet 2>&1', $qOut2, $qCode2);
check('CLI --quiet: exit 0 when clean', $qCode2 === 0 && $qOut2 === []);

// --- refs --composite: tuple (merchant,store) ⊆ merchant_store tuples ---
$childTuples = ['header' => ['merchant', 'store'], 'rows' => [
    ['merchant' => 'M1', 'store' => 'PL'],
    ['merchant' => 'M2', 'store' => 'PL'],   // offending: (M2,PL) not in ref
    ['merchant' => 'M1', 'store' => 'UA'],
]];
file_put_contents($tmp . '/mstore.csv', "merchant,store\nM1,PL\nM1,UA\n");
$refKeys = validate_ref_tuples($tmp . '/mstore.csv', ['merchant', 'store']);
$cf = validate_refs_composite($childTuples, ['merchant', 'store'], $refKeys);
check('refs composite: 1 offending tuple', count($cf) === 1 && $cf[0]['value'] === 'M2+PL');
check('refs composite: (M1,PL) and (M1,UA) pass', count(array_filter($cf, fn ($x) => str_contains($x['value'], 'M1'))) === 0);
$okComposite = validate_refs_composite(['header' => ['merchant', 'store'], 'rows' => [['merchant' => 'M1', 'store' => 'UA']]], ['merchant', 'store'], $refKeys);
check('refs composite: all valid → none', $okComposite === []);
check('refs composite: missing column flagged', validate_refs_composite(['header' => ['merchant'], 'rows' => []], ['merchant', 'store'], $refKeys)[0]['value'] === 'MISSING COLUMN');

// CLI composite round-trip
file_put_contents($tmp . '/child.csv', "merchant,store\nM1,PL\nM2,PL\n");
exec("{$php} {$lib} refs " . escapeshellarg($tmp . '/child.csv') . ' --column merchant --column store --ref-file ' . escapeshellarg($tmp . '/mstore.csv') . ' --ref-column merchant --ref-column store --composite --quiet 2>&1', $cOut, $cCode);
check('CLI refs --composite: exit 2 on missing tuple', $cCode === 2);

// --- product-refs: orphan SKUs across a CSV tree (catalog-removal coverage) ---
$abstractFile = $tmp . '/keep_abstract.csv';
$concreteFile = $tmp . '/keep_concrete.csv';
file_put_contents($abstractFile, "abstract_sku,name\nA1,Alpha\nA2,Beta\n");
file_put_contents($concreteFile, "concrete_sku\nC1\nC2\n");

// kept-set: union of two files + inline --keep-in
$kept = validate_build_kept_set([$abstractFile . ':abstract_sku', $concreteFile . ':concrete_sku'], ['EX1']);
check('product-refs: kept-set unions two files + keep-in', count($kept) === 5 && isset($kept['A1'], $kept['C2'], $kept['EX1']));
check('product-refs: keep-from missing column throws', (function () use ($abstractFile): bool {
    try {
        validate_collect_keep_from($abstractFile . ':nope', []);

        return false;
    } catch (RuntimeException) {
        return true;
    }
})());

// dirty tree: subdirs prove recursive discovery; a scalar orphan, a list orphan, a 100%-orphan column, an excludable file
$tree = $tmp . '/tree';
@mkdir($tree . '/a', 0777, true);
@mkdir($tree . '/b', 0777, true);
@mkdir($tree . '/c', 0777, true);
file_put_contents($tree . '/a/prices.csv', "sku,price\nA1,10\nX9,20\n");            // sku scalar: X9 orphan
file_put_contents($tree . '/b/bundles.csv', "id,component_skus\n1,\"A1,C1\"\n2,\"A1,ZZ\"\n"); // _skus list: ZZ orphan
file_put_contents($tree . '/b/options.csv', "sku,label\nOPT1,x\nOPT2,y\n");         // sku scalar: 100% orphan
file_put_contents($tree . '/c/combined_product.csv', "sku\nQQ\n");                  // excludable file: QQ orphan

$defaultPatterns = ['sku', 'abstract_sku', 'concrete_sku', 'product_sku', 'product'];

$allFiles = validate_discover_csvs($tree, []);
check('product-refs: discovers all csv in tree (recursive)', count($allFiles) === 4);
check('product-refs: --exclude substring skips a file', count(validate_discover_csvs($tree, ['combined_product'])) === 3);

$scan = validate_product_refs($allFiles, $kept, $defaultPatterns, '_skus', []);
check('product-refs: 5 orphans across tree', count($scan['findings']) === 5);
check('product-refs: scalar orphan X9 found', count(array_filter($scan['findings'], fn ($x) => $x['value'] === 'X9' && str_contains($x['column'], 'sku'))) === 1);
$zz = array_filter($scan['findings'], fn ($x) => $x['value'] === 'ZZ');
check('product-refs: list (_skus) orphan ZZ found', count($zz) === 1 && array_values($zz)[0]['column'] === 'component_skus');
$listSummary = array_values(array_filter($scan['columns'], fn ($c) => $c['column'] === 'component_skus'));
check('product-refs: _skus column flagged list=true', $listSummary !== [] && $listSummary[0]['list'] === true);
$optSummary = array_values(array_filter($scan['columns'], fn ($c) => str_contains($c['file'], 'options.csv')));
check('product-refs: 100%-orphan column in summary (orphan==total)', $optSummary !== [] && $optSummary[0]['orphanTokens'] === 2 && $optSummary[0]['totalTokens'] === 2);
$cleanColSummary = array_values(array_filter($scan['columns'], fn ($c) => str_contains($c['file'], 'bundles.csv')));
check('product-refs: summary lists columns with 0 orphans too (coverage view)', $cleanColSummary !== [] && $cleanColSummary[0]['totalTokens'] === 4 && $cleanColSummary[0]['orphanTokens'] === 1);

$dropped = validate_product_refs($allFiles, $kept, $defaultPatterns, '_skus', ['sku']);
check('product-refs: --exclude-column drops a column everywhere', count($dropped['findings']) === 1 && $dropped['findings'][0]['value'] === 'ZZ');

// clean tree: every token in the kept-set (incl. EX1 from --keep-in) → no orphans
$cleanTree = $tmp . '/clean';
@mkdir($cleanTree . '/x', 0777, true);
file_put_contents($cleanTree . '/x/ok.csv', "sku,bonus_skus\nA1,\"C1,A2\"\nEX1,\"C2\"\n");
$cleanScan = validate_product_refs(validate_discover_csvs($cleanTree, []), $kept, $defaultPatterns, '_skus', []);
check('product-refs: clean tree → no orphans', $cleanScan['findings'] === []);

// CLI round-trips
$keepArgs = '--keep-from ' . escapeshellarg($abstractFile . ':abstract_sku') . ' --keep-from ' . escapeshellarg($concreteFile . ':concrete_sku');
$prJson = shell_exec("{$php} {$lib} product-refs " . escapeshellarg($tree) . " {$keepArgs} --exclude combined_product 2>&1");
$prRep = json_decode((string) $prJson, true);
check('CLI product-refs: status error on orphans', ($prRep['status'] ?? '') === 'error');
check('CLI product-refs: findingCount 4 (combined_product excluded)', ($prRep['findingCount'] ?? null) === 4);
check('CLI product-refs: columns summary present', isset($prRep['columns']) && is_array($prRep['columns']));

exec("{$php} {$lib} product-refs " . escapeshellarg($cleanTree) . " {$keepArgs} --keep-in EX1 --quiet 2>&1", $prOut, $prCode);
check('CLI product-refs --quiet: exit 0 clean tree (--keep-in honored)', $prCode === 0 && $prOut === []);
exec("{$php} {$lib} product-refs " . escapeshellarg($tree) . " {$keepArgs} --quiet 2>&1", $prOut2, $prCode2);
check('CLI product-refs --quiet: exit 2 on orphans', $prCode2 === 2 && $prOut2 === []);

// unreadable keep-from → error exit 2 (never a silent empty keep-set)
exec("{$php} {$lib} product-refs " . escapeshellarg($tree) . ' --keep-from ' . escapeshellarg($tmp . '/no_such.csv:abstract_sku') . ' --quiet 2>&1', $prOut3, $prCode3);
check('CLI product-refs: unreadable --keep-from → exit 2', $prCode3 === 2);

// usage error: no keep source
exec("{$php} {$lib} product-refs " . escapeshellarg($tree) . ' --quiet 2>&1', $prOut4, $prCode4);
check('CLI product-refs: missing keep source → exit 2', $prCode4 === 2);

// --- preflight: one driver over a manifest, auto-discovering url/search/price/order ---
file_put_contents($tmp . '/pf_url.csv', "sku,url.en_US\nA,/en/x\nB,/en/x\nC,/en/y\n");        // dup /en/x
file_put_contents($tmp . '/pf_search.csv', "sku,is_searchable.en_US\nA,1\nB,\n");             // 1 blank
file_put_contents($tmp . '/pf_price.csv', "sku,value_gross,value_net\nA,0,10\nB,20,\n");      // gross 0, net empty
file_put_contents($tmp . '/pf.yml', implode("\n", [
    'version: 0',
    'actions:',
    '  - data_entity: currency-store',   // order violation: base 'currency' comes AFTER this
    '    source: pf_url.csv',
    '  - data_entity: currency',
    '    source: pf_search.csv',
    '  - data_entity: product-price',
    '    source: pf_price.csv',
    '  - data_entity: locale',
    '    source: pf_missing.csv',         // unreadable source
]) . "\n");
$pf = validate_preflight($tmp . '/pf.yml', $tmp);
check('preflight: sourcesChecked counts all manifest sources', $pf['sourcesChecked'] === 4);
check('preflight: unreadable source flagged', $pf['unreadableSources'] === ['pf_missing.csv']);
check('preflight: url.<locale> duplicate found', count($pf['urlDuplicates']) === 1 && $pf['urlDuplicates'][0]['value'] === '/en/x');
check('preflight: is_searchable blank found', count($pf['searchableBlanks']) === 1 && $pf['searchableBlanks'][0]['blanks'] === 1);
check('preflight: gross empty-or-0 is a hard problem (value_gross only)', count($pf['priceMissing']) === 1 && $pf['priceMissing'][0]['column'] === 'value_gross');
check('preflight: net empty beside present gross is a WARNING, not a problem', count($pf['priceNetWarnings']) === 1 && $pf['priceNetWarnings'][0]['column'] === 'value_net');
check('preflight: order violation (base currency after currency-store)', count(array_filter($pf['orderViolations'], fn ($v) => $v['entity'] === 'currency-store')) === 1);

$entries = validate_manifest_entries($tmp . '/pf.yml', $tmp);
check('preflight: manifest entries ordered + paired', $entries[0]['data_entity'] === 'currency-store' && $entries[0]['source'] === 'pf_url.csv');

// clean manifest → no problems, exit 0
file_put_contents($tmp . '/pf_clean_url.csv', "sku,url.en_US\nA,/en/x\nB,/en/y\n");
file_put_contents($tmp . '/pf_clean_search.csv', "sku,is_searchable.en_US\nA,1\nB,1\n");
file_put_contents($tmp . '/pf_clean_price.csv', "sku,value_gross,value_net\nA,10,8\nB,20,16\n");
file_put_contents($tmp . '/pf_clean.yml', implode("\n", [
    'version: 0',
    'actions:',
    '  - data_entity: currency',
    '    source: pf_clean_url.csv',
    '  - data_entity: currency-store',
    '    source: pf_clean_search.csv',
    '  - data_entity: product-price',
    '    source: pf_clean_price.csv',
]) . "\n");
$pfClean = validate_preflight($tmp . '/pf_clean.yml', $tmp);
check('preflight: clean manifest → zero problems', $pfClean['unreadableSources'] === [] && $pfClean['urlDuplicates'] === [] && $pfClean['searchableBlanks'] === [] && $pfClean['priceMissing'] === [] && $pfClean['orderViolations'] === []);

exec("{$php} {$lib} preflight " . escapeshellarg($tmp . '/pf.yml') . ' --base ' . escapeshellarg($tmp) . ' --quiet 2>&1', $pfOut, $pfCode);
check('CLI preflight --quiet: exit 2 on problems', $pfCode === 2 && $pfOut === []);
exec("{$php} {$lib} preflight " . escapeshellarg($tmp . '/pf_clean.yml') . ' --base ' . escapeshellarg($tmp) . ' --quiet 2>&1', $pfOut2, $pfCode2);
check('CLI preflight --quiet: exit 0 clean', $pfCode2 === 0 && $pfOut2 === []);
$pfJson = shell_exec("{$php} {$lib} preflight " . escapeshellarg($tmp . '/pf.yml') . ' --base ' . escapeshellarg($tmp) . ' 2>&1');
$pfRep = json_decode((string) $pfJson, true);
check('CLI preflight: problemCount aggregates gating groups only', ($pfRep['problemCount'] ?? null) === 5);
check('CLI preflight: warningCount carries the non-gating net warnings', ($pfRep['warningCount'] ?? null) === 1);
check('CLI preflight: a result with findings points to its help text', ($pfRep['help'] ?? '') === 'validate.php --help preflight');
$pfCleanRep = json_decode((string) shell_exec("{$php} {$lib} preflight " . escapeshellarg($tmp . '/pf_clean.yml') . ' --base ' . escapeshellarg($tmp) . ' 2>&1'), true);
check('CLI preflight: a clean result has no help key', is_array($pfCleanRep) && !isset($pfCleanRep['help']));

// preflight: shipment prices are legitimately free — net-empty/gross-0 not flagged
file_put_contents($tmp . '/shipment_price.csv', "shipment_method_key,store,currency,value_net,value_gross\nsm,PL,PLN,,0\n");
file_put_contents($tmp . '/pf_ship.yml', implode("\n", ['version: 0', 'actions:', '  - data_entity: shipment-price', '    source: shipment_price.csv']) . "\n");
check('preflight: free shipment price (net-empty/gross-0) not flagged', validate_preflight($tmp . '/pf_ship.yml', $tmp)['priceMissing'] === []);

// preflight: net-ONLY file (no value_gross column) — empty net IS the missing price (hard)
file_put_contents($tmp . '/pf_netonly.csv', "sku,value_net\nA,10\nB,\n");
file_put_contents($tmp . '/pf_netonly.yml', implode("\n", ['version: 0', 'actions:', '  - data_entity: product-price', '    source: pf_netonly.csv']) . "\n");
$pfNetOnly = validate_preflight($tmp . '/pf_netonly.yml', $tmp);
check('preflight: net-only file — empty net is a hard problem', count($pfNetOnly['priceMissing']) === 1 && $pfNetOnly['priceMissing'][0]['column'] === 'value_net' && $pfNetOnly['priceNetWarnings'] === []);

// preflight: url uniqueness is CROSS-FILE (the real spy_url constraint) — each file clean alone, colliding together
file_put_contents($tmp . '/pf_xf_a.csv', "sku,url.en_US\nA,/en/shared\n");
file_put_contents($tmp . '/pf_xf_b.csv', "key,url.en_US\nK,/en/shared\n");
file_put_contents($tmp . '/pf_xf.yml', implode("\n", ['version: 0', 'actions:', '  - data_entity: product-abstract', '    source: pf_xf_a.csv', '  - data_entity: category', '    source: pf_xf_b.csv']) . "\n");
$pfXf = validate_preflight($tmp . '/pf_xf.yml', $tmp);
check('preflight: cross-file url duplicate found', count($pfXf['urlDuplicates']) === 1 && $pfXf['urlDuplicates'][0]['value'] === '/en/shared' && $pfXf['urlDuplicates'][0]['rows'] === 2);
check('preflight: cross-file url duplicate names both files', str_contains((string) $pfXf['urlDuplicates'][0]['files'], 'pf_xf_a.csv') && str_contains((string) $pfXf['urlDuplicates'][0]['files'], 'pf_xf_b.csv'));

// preflight: navigation-node urls are link TARGETS — legitimately repeated, exempt from the url check
file_put_contents($tmp . '/navigation_node.csv', "navigation_key,node_key,url.en_US\nMAIN,n1,/en/cat\nFOOTER,n2,/en/cat\n");
file_put_contents($tmp . '/pf_nav.yml', implode("\n", ['version: 0', 'actions:', '  - data_entity: navigation-node', '    source: navigation_node.csv']) . "\n");
check('preflight: navigation-node url repeats not flagged', validate_preflight($tmp . '/pf_nav.yml', $tmp)['urlDuplicates'] === []);

// preflight: a store-definition entry APPENDED AFTER the catalog is an order violation
// (first occurrence sits at the top — the check must use the LAST occurrence)
file_put_contents($tmp . '/pf_ls1.csv', "locale_name,store_name\nen_US,PL\n");
file_put_contents($tmp . '/pf_cat.csv', "abstract_sku,name.en_US\nA,x\n");
file_put_contents($tmp . '/pf_ls2.csv', "locale_name,store_name\nuk_UA,UA\n");
file_put_contents($tmp . '/pf_late.yml', implode("\n", [
    'version: 0', 'actions:',
    '  - data_entity: locale-store', '    source: pf_ls1.csv',
    '  - data_entity: product-abstract', '    source: pf_cat.csv',
    '  - data_entity: locale-store', '    source: pf_ls2.csv',
]) . "\n");
$pfLate = validate_preflight($tmp . '/pf_late.yml', $tmp);
check('preflight: late store-definition entry (after catalog) flagged', count(array_filter($pfLate['orderViolations'], fn ($v) => $v['entity'] === 'locale-store' && str_contains($v['detail'], 'AFTER the catalog'))) === 1);

// preflight --baseline: findings present in a previous report are suppressed; only NEW findings gate
$baseJson = shell_exec("{$php} {$lib} preflight " . escapeshellarg($tmp . '/pf.yml') . ' --base ' . escapeshellarg($tmp) . ' 2>&1');
file_put_contents($tmp . '/pf_baseline.json', (string) $baseJson);
exec("{$php} {$lib} preflight " . escapeshellarg($tmp . '/pf.yml') . ' --base ' . escapeshellarg($tmp) . ' --baseline ' . escapeshellarg($tmp . '/pf_baseline.json') . ' --quiet 2>&1', $pfBlOut, $pfBlCode);
check('CLI preflight --baseline: identical findings suppressed → exit 0', $pfBlCode === 0);
// a NEW finding (fresh url dup not in the baseline) still gates
file_put_contents($tmp . '/pf_url.csv', "sku,url.en_US\nA,/en/x\nB,/en/x\nC,/en/y\nD,/en/y\n"); // adds dup /en/y
exec("{$php} {$lib} preflight " . escapeshellarg($tmp . '/pf.yml') . ' --base ' . escapeshellarg($tmp) . ' --baseline ' . escapeshellarg($tmp . '/pf_baseline.json') . ' --quiet 2>&1', $pfBl2Out, $pfBl2Code);
check('CLI preflight --baseline: NEW finding still gates → exit 2', $pfBl2Code === 2);
file_put_contents($tmp . '/pf_url.csv', "sku,url.en_US\nA,/en/x\nB,/en/x\nC,/en/y\n"); // restore fixture

// product-refs: sku-as-underscore-token headers are auto-discovered (otherwise a reduce reads falsely green)
$tokTree = $tmp . '/tok';
@mkdir($tokTree, 0777, true);
file_put_contents($tokTree . '/product_discontinued.csv', "sku_concrete,note\nZZ-GONE,x\n");
file_put_contents($tokTree . '/product_review.csv', "abstract_product_sku,rating\nZZ-GONE2,5\n");
$tokScan = validate_product_refs(validate_discover_csvs($tokTree, []), $kept, $defaultPatterns, '_skus', []);
$tokCols = array_map(fn ($c) => $c['column'], $tokScan['columns']);
check('product-refs: sku_concrete discovered via sku-token rule', in_array('sku_concrete', $tokCols, true));
check('product-refs: abstract_product_sku discovered via sku-token rule', in_array('abstract_product_sku', $tokCols, true));
check('product-refs: token-rule orphans found', count($tokScan['findings']) === 2);

// preflight --locales: foreign locale columns/rows flagged
file_put_contents($tmp . '/pf_loc_cols.csv', "sku,name.en_US,name.pl_PL,name.de_DE\nA,a,a2,x\n");
file_put_contents($tmp . '/pf_loc_rows.csv', "sku,locale\nA,pl_PL\nB,de_DE\n");
file_put_contents($tmp . '/pf_loc.yml', implode("\n", ['version: 0', 'actions:', '  - data_entity: x', '    source: pf_loc_cols.csv', '  - data_entity: y', '    source: pf_loc_rows.csv']) . "\n");
$pfNoLoc = validate_preflight($tmp . '/pf_loc.yml', $tmp);
check('preflight: no locale set → no foreign-locale findings', $pfNoLoc['foreignLocaleColumns'] === [] && $pfNoLoc['foreignLocaleRows'] === []);
$pfLoc = validate_preflight($tmp . '/pf_loc.yml', $tmp, ['en_US', 'pl_PL', 'uk_UA']);
check('preflight: foreign locale COLUMN (de_DE) flagged', count($pfLoc['foreignLocaleColumns']) === 1 && $pfLoc['foreignLocaleColumns'][0]['locale'] === 'de_DE');
check('preflight: foreign locale ROW (de_DE) flagged', count($pfLoc['foreignLocaleRows']) === 1 && $pfLoc['foreignLocaleRows'][0]['locale'] === 'de_DE');
check('preflight: project-locale column pl_PL not flagged', count(array_filter($pfLoc['foreignLocaleColumns'], fn ($x) => $x['locale'] === 'pl_PL')) === 0);
exec("{$php} {$lib} preflight " . escapeshellarg($tmp . '/pf_loc.yml') . ' --base ' . escapeshellarg($tmp) . ' --locales en_US,pl_PL,uk_UA --quiet 2>&1', $lcOut, $lcCode);
check('CLI preflight --locales: exit 2 on foreign locale', $lcCode === 2);

// preflight --locales: the en_US glossary is the translator fallback layer, imported even when no
// store serves en_US — its rows are not foreign; en_US rows in any other file still are.
file_put_contents($tmp . '/glossary.en_US.csv', "key,translation,locale\ncart.checkout,Checkout,en_US\n");
file_put_contents($tmp . '/glossary.de_DE.csv', "key,translation,locale\ncart.checkout,Zur Kasse,de_DE\n");
file_put_contents($tmp . '/pf_en_rows.csv', "sku,locale\nA,en_US\n");
file_put_contents($tmp . '/pf_gl.yml', implode("\n", ['version: 0', 'actions:', '  - data_entity: glossary', '    source: glossary.en_US.csv', '  - data_entity: glossary', '    source: glossary.de_DE.csv', '  - data_entity: y', '    source: pf_en_rows.csv']) . "\n");
$pfGl = validate_preflight($tmp . '/pf_gl.yml', $tmp, ['de_DE', 'pl_PL']);
$glFiles = array_map(fn ($x) => basename($x['file']) . ':' . $x['locale'], $pfGl['foreignLocaleRows']);
check('preflight: en_US glossary rows are NOT foreign on a de_DE+pl_PL project (fallback layer)', !in_array('glossary.en_US.csv:en_US', $glFiles, true));
check('preflight: en_US rows in a non-glossary file are still foreign', in_array('pf_en_rows.csv:en_US', $glFiles, true));
$pfGl2 = validate_preflight($tmp . '/pf_gl.yml', $tmp, ['pl_PL']);
check('preflight: a non-fallback foreign glossary locale (de_DE) is still flagged', in_array('glossary.de_DE.csv:de_DE', array_map(fn ($x) => basename($x['file']) . ':' . $x['locale'], $pfGl2['foreignLocaleRows']), true));

// preflight: a shipment-method / shipment-carrier discount clause compares the numeric id — a name never matches
file_put_contents($tmp . '/discount.csv', "discount_key,decision_rule_query_string,collector_query_string\n"
    . "free-by-name,sub-total >= '50',shipment-method = 'DHL Standard'\n"
    . "free-by-id,sub-total >= '50',shipment-method = '1'\n"
    . "carrier-mixed,shipment-carrier is in '2;DPD',sku = '*'\n");
file_put_contents($tmp . '/pf_disc.yml', implode("\n", ['version: 0', 'actions:', '  - data_entity: discount', '    source: discount.csv']) . "\n");
$pfDisc = validate_preflight($tmp . '/pf_disc.yml', $tmp);
$discVals = array_map(fn ($x) => $x['discount'] . '=' . $x['value'], $pfDisc['discountShipmentByName']);
check('preflight: shipment-method = \'<name>\' → discountShipmentByName', in_array('free-by-name=DHL Standard', $discVals, true));
check('preflight: shipment-method = \'<id>\' is fine; only the non-numeric item of an is-in list is flagged', count($discVals) === 2 && in_array('carrier-mixed=DPD', $discVals, true));
check('preflight: discountShipmentByName is a gating group', in_array('discountShipmentByName', validate_preflight_groups(), true));

// preflight: category_store — root-only rows are the shipped shape; once a store names any child, every child must be stated
file_put_contents($tmp . '/category.csv', "category_key,parent_category_key,is_in_menu\nroot,,1\nmen,root,1\nwomen,root,1\nmen-jackets,men,1\n");
file_put_contents($tmp . '/category_store.csv', "category_key,included_store_names,excluded_store_names\nroot,\"DE,PL\",\n");
file_put_contents($tmp . '/pf_cat.yml', implode("\n", ['version: 0', 'actions:', '  - data_entity: category', '    source: category.csv', '  - data_entity: category-store', '    source: category_store.csv']) . "\n");
check('preflight: root-only category_store (fresh-import propagation) → no categoryStoreIncomplete', validate_preflight($tmp . '/pf_cat.yml', $tmp)['categoryStoreIncomplete'] === []);
file_put_contents($tmp . '/category_store.csv', "category_key,included_store_names,excluded_store_names\nroot,\"DE,PL\",\nmen-jackets,DE,PL\nwomen,,DE\n");
$pfCat = validate_preflight($tmp . '/pf_cat.yml', $tmp);
$catByStore = array_column($pfCat['categoryStoreIncomplete'], 'sample', 'store');
check('preflight: a child added with its own row → siblings relying on propagation are flagged for that store', ($catByStore['DE'] ?? []) === ['men']);
check('preflight: an excluded store counts as stated; a store no child row names is not in explicit mode', !isset($catByStore['PL']));
file_put_contents($tmp . '/category_store.csv', "category_key,included_store_names,excluded_store_names\nroot,\"DE,PL\",\nmen-jackets,DE,PL\nwomen,,DE\nmen,,\n");
check('preflight: a child row with both store lists empty (take the parent\'s stores) counts as stated', validate_preflight($tmp . '/pf_cat.yml', $tmp)['categoryStoreIncomplete'] === []);

// manifest-diff: entities in old-not-new = missing (with row counts); new-not-old = added
file_put_contents($tmp . '/md_old.yml', implode("\n", ['version: 0', 'actions:', '  - data_entity: product-abstract', '    source: pf_price.csv', '  - data_entity: product-shipment-type', '    source: pf_url.csv', '  - data_entity: discount', '    source: pf_search.csv']) . "\n");
file_put_contents($tmp . '/md_new.yml', implode("\n", ['version: 0', 'actions:', '  - data_entity: product-abstract', '    source: pf_price.csv', '  - data_entity: cms-block', '    source: pf_url.csv']) . "\n");
$md = validate_manifest_diff($tmp . '/md_old.yml', $tmp . '/md_new.yml', $tmp);
check('manifest-diff: 2 missing entities', count($md['missing']) === 2);
check('manifest-diff: product-shipment-type flagged missing', count(array_filter($md['missing'], fn ($x) => $x['data_entity'] === 'product-shipment-type')) === 1);
check('manifest-diff: missing entity carries row count', array_values(array_filter($md['missing'], fn ($x) => $x['data_entity'] === 'product-shipment-type'))[0]['rows'] !== null);
check('manifest-diff: cms-block flagged added', count($md['added']) === 1 && $md['added'][0]['data_entity'] === 'cms-block');
exec("{$php} {$lib} manifest-diff " . escapeshellarg($tmp . '/md_old.yml') . ' ' . escapeshellarg($tmp . '/md_new.yml') . ' --base ' . escapeshellarg($tmp) . ' --quiet 2>&1', $mdOut, $mdCode);
check('CLI manifest-diff: exit 2 when entities missing', $mdCode === 2);

// preflight shape checks: C1 color_code, C4 visibility enum, C5 approval, C6 merchant-product, tax-set check
file_put_contents($tmp . '/sh_pa.csv', "abstract_sku,name.en_US,tax_set_name,visibility\nA,Alpha,Standard Tax,1\n"); // no color_code (C1); bad tax_set_name (tax-set check); bad visibility (C4)
file_put_contents($tmp . '/sh_tax.csv', "tax_set_name,rate\nStandard Taxes,19\n");
file_put_contents($tmp . '/sh.yml', implode("\n", ['version: 0', 'actions:', '  - data_entity: tax', '    source: sh_tax.csv', '  - data_entity: product-abstract', '    source: sh_pa.csv', '  - data_entity: merchant-product-offer', '    source: sh_pa.csv']) . "\n");
$shChecks = array_column(validate_preflight($tmp . '/sh.yml', $tmp)['shapeWarnings'], 'check');
check('preflight shape C1: color_code missing on product-abstract', in_array('color_code', $shChecks, true));
check('preflight shape C4: visibility enum violation', in_array('visibility_enum', $shChecks, true));
check('preflight shape tax-set: tax_set_name not in tax source', in_array('tax_set_name', $shChecks, true));
check('preflight shape C5: product-abstract without approval-status', in_array('product-approval-status', $shChecks, true));
check('preflight shape C6: merchant-product-offer without merchant-product', in_array('merchant-product', $shChecks, true));
file_put_contents($tmp . '/sh_pa_ok.csv', "abstract_sku,name.en_US,tax_set_name,color_code,visibility\nA,Alpha,Standard Taxes,#fff,PDP\n");
file_put_contents($tmp . '/sh_ok.yml', implode("\n", ['version: 0', 'actions:', '  - data_entity: tax', '    source: sh_tax.csv', '  - data_entity: product-abstract', '    source: sh_pa_ok.csv', '  - data_entity: product-approval-status', '    source: sh_tax.csv', '  - data_entity: merchant-product', '    source: sh_tax.csv', '  - data_entity: merchant-product-offer', '    source: sh_pa_ok.csv']) . "\n");
check('preflight shape: correct shapes → no shape warnings', validate_preflight($tmp . '/sh_ok.yml', $tmp)['shapeWarnings'] === []);

// refs multi-file: each column checked only against files that have it
file_put_contents($tmp . '/d3_a.csv', "key\nK1\n");
file_put_contents($tmp . '/d3_b.csv', "attribute_key\nK2\nZZ\n");
$d3 = json_decode((string) shell_exec("{$php} {$lib} refs " . escapeshellarg($tmp . '/d3_a.csv') . ' ' . escapeshellarg($tmp . '/d3_b.csv') . ' --column key --column attribute_key --in K1,K2 2>&1'), true);
check('refs multi-file: no false MISSING for per-file columns', ($d3['findingCount'] ?? null) === 1);
check('refs multi-file: the real orphan (ZZ) is found', ($d3['findings'][0]['value'] ?? '') === 'ZZ');
exec("{$php} {$lib} refs " . escapeshellarg($tmp . '/d3_a.csv') . ' ' . escapeshellarg($tmp . '/d3_b.csv') . ' --column nope --in K1 --quiet 2>&1', $d3n, $d3nCode);
check('refs multi-file: column absent from every file → exit 2 (MISSING)', $d3nCode === 2);

// recursively remove tree fixtures (glob below is non-recursive)
foreach ([$tree, $cleanTree] as $root) {
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($it as $entry) {
        $entry->isDir() ? @rmdir($entry->getPathname()) : @unlink($entry->getPathname());
    }
    @rmdir($root);
}

// --- manifest-refs: whole-FK-graph sweep by column-name convention ---
$mr = $tmp . '/mr';
@mkdir($mr, 0777, true);
file_put_contents($mr . '/product_abstract.csv', "abstract_sku,name\nA1,x\nA2,y\n");
file_put_contents($mr . '/product_concrete.csv', "concrete_sku,abstract_sku\nC1,A1\nC2,A2\n");
file_put_contents($mr . '/merchant.csv', "merchant_reference,name\nM1,Acme\n");
file_put_contents($mr . '/product_offer.csv', "product_offer_reference,concrete_sku,merchant_reference\nOFR1,C1,M1\nOFR2,C9,M9\n");
file_put_contents($mr . '/price_product_offer.csv', "product_offer_reference,value\nOFR1,10\nOFR3,20\n");
file_put_contents($mr . '/category_store.csv', "category_key,store\nCAT1,DE\n");
$mrManifest = $mr . '/full.yml';
file_put_contents(
    $mrManifest,
    "actions:\n"
    . "    - data_entity: product-abstract\n      source: product_abstract.csv\n"
    . "    - data_entity: product-concrete\n      source: product_concrete.csv\n"
    . "    - data_entity: merchant\n      source: merchant.csv\n"
    . "    - data_entity: merchant-product-offer\n      source: product_offer.csv\n"
    . "    - data_entity: price-product-offer\n      source: price_product_offer.csv\n"
    . "    - data_entity: category-store\n      source: category_store.csv\n"
);
$mrRes = validate_manifest_refs($mrManifest, $mr);
check('manifest-refs: 3 orphaned references found', count($mrRes['findings']) === 3);
check('manifest-refs: orphan concrete_sku C9 caught', count(array_filter($mrRes['findings'], fn ($f) => $f['value'] === 'C9' && $f['column'] === 'concrete_sku')) === 1);
check('manifest-refs: orphan merchant_reference M9 caught', count(array_filter($mrRes['findings'], fn ($f) => $f['value'] === 'M9' && $f['column'] === 'merchant_reference')) === 1);
check('manifest-refs: orphan product_offer_reference OFR3 caught', count(array_filter($mrRes['findings'], fn ($f) => $f['value'] === 'OFR3' && $f['column'] === 'product_offer_reference')) === 1);
check('manifest-refs: valid refs not flagged', count(array_filter($mrRes['findings'], fn ($f) => in_array($f['value'], ['A1', 'A2', 'C1', 'C2', 'M1', 'OFR1'], true))) === 0);
check('manifest-refs: category_key UNCHECKED (no producer entity), CAT1 not flagged', in_array('category_key', $mrRes['unchecked'], true) && count(array_filter($mrRes['findings'], fn ($f) => $f['value'] === 'CAT1')) === 0);
check('manifest-refs: checked families include merchant_reference + product_offer_reference', in_array('merchant_reference', $mrRes['checked'], true) && in_array('product_offer_reference', $mrRes['checked'], true));

$mrOut1 = [];
$mrCode1 = 0;
exec("{$php} {$lib} manifest-refs " . escapeshellarg($mrManifest) . ' --base ' . escapeshellarg($mr) . ' --quiet', $mrOut1, $mrCode1);
check('manifest-refs CLI: exit 2 on orphans', $mrCode1 === 2);
file_put_contents($mr . '/product_offer.csv', "product_offer_reference,concrete_sku,merchant_reference\nOFR1,C1,M1\n");
file_put_contents($mr . '/price_product_offer.csv', "product_offer_reference,value\nOFR1,10\n");
$mrOut2 = [];
$mrCode2 = 0;
exec("{$php} {$lib} manifest-refs " . escapeshellarg($mrManifest) . ' --base ' . escapeshellarg($mr) . ' --quiet', $mrOut2, $mrCode2);
check('manifest-refs CLI: exit 0 when clean', $mrCode2 === 0);

// sales_unit_key family: sales-unit-store references a sales unit that must exist
$su = $tmp . '/su';
@mkdir($su, 0777, true);
file_put_contents($su . '/sales_unit.csv', "sales_unit_key,concrete_sku\nos-su-1,C1\nos-su-2,C2\n");
file_put_contents($su . '/sales_unit_store.csv', "sales_unit_key,store_name\nos-su-1,NO\nsales_unit_9,NO\n"); // sales_unit_9 orphan
$suManifest = $su . '/full.yml';
file_put_contents(
    $suManifest,
    "actions:\n"
    . "    - data_entity: product-measurement-sales-unit\n      source: sales_unit.csv\n"
    . "    - data_entity: product-measurement-sales-unit-store\n      source: sales_unit_store.csv\n"
);
$suRes = validate_manifest_refs($suManifest, $su);
check('manifest-refs: sales_unit_key orphan caught', count(array_filter($suRes['findings'], fn ($f) => $f['value'] === 'sales_unit_9' && $f['column'] === 'sales_unit_key')) === 1);
check('manifest-refs: valid sales_unit_key not flagged', count(array_filter($suRes['findings'], fn ($f) => $f['value'] === 'os-su-1')) === 0);

// --- orphan-files: CSVs on disk under the roots that no manifest source references ---
file_put_contents($mr . '/stray_demo.csv', "sku\nX1\n");
$ofRes = validate_orphan_files($mrManifest, [$mr], $mr);
check('orphan-files: unreferenced stray file flagged', count(array_filter($ofRes['findings'], fn ($f) => str_ends_with($f['file'], 'stray_demo.csv'))) === 1);
check('orphan-files: referenced file not flagged', count(array_filter($ofRes['findings'], fn ($f) => str_ends_with($f['file'], 'product_abstract.csv'))) === 0);
$ofOut = [];
$ofCode = 0;
exec("{$php} {$lib} orphan-files " . escapeshellarg($mrManifest) . ' ' . escapeshellarg($mr) . ' --base ' . escapeshellarg($mr) . ' --quiet', $ofOut, $ofCode);
check('orphan-files CLI: exit 2 with an orphan present', $ofCode === 2);
unlink($mr . '/stray_demo.csv');
$ofOut2 = [];
$ofCode2 = 0;
exec("{$php} {$lib} orphan-files " . escapeshellarg($mrManifest) . ' ' . escapeshellarg($mr) . ' --base ' . escapeshellarg($mr) . ' --quiet', $ofOut2, $ofCode2);
check('orphan-files CLI: exit 0 when tree == manifest', $ofCode2 === 0);

// --- threshold-glossary: derived message key must resolve in every project locale ---
$tg = $tmp . '/tg';
@mkdir($tg . '/NO', 0777, true);
@mkdir($tg . '/common', 0777, true);
file_put_contents($tg . '/NO/sales_order_threshold.csv', "store,currency,threshold_type_key,threshold,fee,message_glossary_key\nNO,NOK,hard-minimum-threshold,4000,,\nNO,NOK,soft-minimum-threshold,100000,,\n");
// glossary carries nb_NO for hard-minimum only; soft-minimum + pl_PL are missing
file_put_contents(
    $tg . '/common/glossary.csv',
    "key,translation,locale\n"
    . "sales-order-threshold.hard-minimum-threshold.no.nok.message,Legg til varer,nb_NO\n"
    . "sales-order-threshold.hard-minimum-threshold.no.nok.message,Add items,pl_PL\n"
    . "sales-order-threshold.soft-minimum-threshold.no.nok.message,Legg til varer,nb_NO\n"
);
$tgManifest = $tg . '/full.yml';
file_put_contents(
    $tgManifest,
    "actions:\n"
    . "    - data_entity: sales-order-threshold\n      source: NO/sales_order_threshold.csv\n"
    . "    - data_entity: glossary\n      source: common/glossary.csv\n"
);
$tgRes = validate_threshold_glossary($tgManifest, $tg, ['nb_NO', 'pl_PL']);
// misses: hard-minimum×pl_PL is present (ok); soft-minimum×nb_NO present (ok); soft-minimum×pl_PL missing → 1
check('threshold-glossary: 1 missing (soft-minimum × pl_PL)', count($tgRes['findings']) === 1);
check('threshold-glossary: names the missing locale + derived key', $tgRes['findings'][0]['locale'] === 'pl_PL' && $tgRes['findings'][0]['key'] === 'sales-order-threshold.soft-minimum-threshold.no.nok.message');
check('threshold-glossary: counted both rows and found both files', $tgRes['thresholdRows'] === 2 && $tgRes['thresholdFiles'] === 1 && $tgRes['glossaryFiles'] === 1);
check('threshold-glossary: present key×locale not flagged', count(array_filter($tgRes['findings'], fn ($f) => $f['type'] === 'hard-minimum-threshold')) === 0);

// all locales present → clean
file_put_contents(
    $tg . '/common/glossary.csv',
    "key,translation,locale\n"
    . "sales-order-threshold.hard-minimum-threshold.no.nok.message,x,nb_NO\n"
    . "sales-order-threshold.hard-minimum-threshold.no.nok.message,x,pl_PL\n"
    . "sales-order-threshold.soft-minimum-threshold.no.nok.message,x,nb_NO\n"
    . "sales-order-threshold.soft-minimum-threshold.no.nok.message,x,pl_PL\n"
);
check('threshold-glossary: clean when every key×locale present', validate_threshold_glossary($tgManifest, $tg, ['nb_NO', 'pl_PL'])['findings'] === []);

// no glossary rows at all → every derived key×locale missing (4)
file_put_contents($tg . '/common/glossary.csv', "key,translation,locale\n");
check('threshold-glossary: no glossary → all 4 key×locale missing', count(validate_threshold_glossary($tgManifest, $tg, ['nb_NO', 'pl_PL'])['findings']) === 4);

// explicit message_glossary_key overrides the derived key
file_put_contents($tg . '/NO/sales_order_threshold.csv', "store,currency,threshold_type_key,threshold,fee,message_glossary_key\nNO,NOK,hard-minimum-threshold,4000,,custom.threshold.msg\n");
file_put_contents($tg . '/common/glossary.csv', "key,translation,locale\ncustom.threshold.msg,x,nb_NO\n");
check('threshold-glossary: explicit message_glossary_key checked instead of derived', validate_threshold_glossary($tgManifest, $tg, ['nb_NO'])['findings'] === []);

// merchant-relationship threshold entity is auto-generated → must not be checked (it would be a false positive)
@mkdir($tg . '/NO', 0777, true);
file_put_contents($tg . '/NO/sales_order_threshold_per_merchant_relationship.csv', "merchant_relation_key,store,currency,threshold_type_key,threshold,fee,message_glossary_key\nMR1,NO,NOK,soft-minimum-threshold-fixed-fee,4000,,\n");
file_put_contents($tg . '/NO/sales_order_threshold.csv', "store,currency,threshold_type_key,threshold,fee,message_glossary_key\nNO,NOK,hard-minimum-threshold,4000,,\n");
file_put_contents($tg . '/common/glossary.csv', "key,translation,locale\nsales-order-threshold.hard-minimum-threshold.no.nok.message,x,nb_NO\n");
$tgMrManifest = $tg . '/full_mr.yml';
file_put_contents(
    $tgMrManifest,
    "actions:\n"
    . "    - data_entity: sales-order-threshold\n      source: NO/sales_order_threshold.csv\n"
    . "    - data_entity: merchant-relationship-sales-order-threshold\n      source: NO/sales_order_threshold_per_merchant_relationship.csv\n"
    . "    - data_entity: glossary\n      source: common/glossary.csv\n"
);
$tgMrRes = validate_threshold_glossary($tgMrManifest, $tg, ['nb_NO']);
check('threshold-glossary: merchant-relationship entity excluded (only regular row counted)', $tgMrRes['thresholdRows'] === 1 && $tgMrRes['findings'] === []);

$tgOut = [];
$tgCode = 0;
exec("{$php} {$lib} threshold-glossary " . escapeshellarg($tgManifest) . ' --locales nb_NO,pl_PL --base ' . escapeshellarg($tg) . ' --quiet', $tgOut, $tgCode);
check('threshold-glossary CLI: exit 2 when a key×locale is missing (pl_PL)', $tgCode === 2);
$tgUsage = [];
$tgUsageCode = 0;
exec("{$php} {$lib} threshold-glossary " . escapeshellarg($tgManifest) . ' --base ' . escapeshellarg($tg) . ' --quiet', $tgUsage, $tgUsageCode);
check('threshold-glossary CLI: usage error (exit 2) when --locales omitted', $tgUsageCode === 2);

// manifest parser must pair data_entity/source within a list item regardless of key order
$po = $tmp . '/po';
@mkdir($po, 0777, true);
file_put_contents($po . '/a.csv', "x\n1\n");
file_put_contents($po . '/b.csv', "y\n2\n");
$poManifest = $po . '/full.yml';
file_put_contents(
    $poManifest,
    "actions:\n"
    . "    - source: a.csv\n      data_entity: entity-a\n"   // source BEFORE data_entity
    . "    - data_entity: entity-b\n      source: b.csv\n"
);
$poEntries = validate_manifest_entries($poManifest, $po);
check('manifest parser: source-before-data_entity paired correctly (A2)', count($poEntries) === 2
    && $poEntries[0]['data_entity'] === 'entity-a' && $poEntries[0]['source'] === 'a.csv'
    && $poEntries[1]['data_entity'] === 'entity-b' && $poEntries[1]['source'] === 'b.csv');

// derived key is fully lowercased — a mixed-case threshold type must still resolve
$b9 = $tmp . '/b9';
@mkdir($b9 . '/NO', 0777, true);
@mkdir($b9 . '/common', 0777, true);
file_put_contents($b9 . '/NO/sot.csv', "store,currency,threshold_type_key,threshold,fee,message_glossary_key\nNO,NOK,Hard-Minimum-Threshold,4000,,\n");
file_put_contents($b9 . '/common/g.csv', "key,translation,locale\nsales-order-threshold.hard-minimum-threshold.no.nok.message,x,nb_NO\n");
file_put_contents($b9 . '/full.yml', "actions:\n    - data_entity: sales-order-threshold\n      source: NO/sot.csv\n    - data_entity: glossary\n      source: common/g.csv\n");
$b9res = validate_threshold_glossary($b9 . '/full.yml', $b9, ['nb_NO']);
check('threshold-glossary: mixed-case type key fully lowercased (B9)', $b9res['findings'] === [] && $b9res['thresholdRows'] === 1);

// empty-threshold row is skipped (importer skips it), counted, and the 0-rows warning fires
$d1 = $tmp . '/d1';
@mkdir($d1 . '/NO', 0777, true);
@mkdir($d1 . '/common', 0777, true);
file_put_contents($d1 . '/NO/sot.csv', "store,currency,threshold_type_key,threshold,fee,message_glossary_key\nNO,NOK,hard-minimum-threshold,,,\n");
file_put_contents($d1 . '/common/g.csv', "key,translation,locale\n");
file_put_contents($d1 . '/full.yml', "actions:\n    - data_entity: sales-order-threshold\n      source: NO/sot.csv\n    - data_entity: glossary\n      source: common/g.csv\n");
$d1res = validate_threshold_glossary($d1 . '/full.yml', $d1, ['nb_NO']);
check('threshold-glossary: empty-threshold row skipped, no false missing key (D1/D2)', $d1res['findings'] === [] && $d1res['thresholdRows'] === 0 && $d1res['skippedRows'] === 1);
check('threshold-glossary: warns when files present but 0 checkable rows (D3)', count($d1res['warnings']) === 1);

// a threshold of 0 is skipped by Spryker's importer ('0' is falsy) → must not demand a glossary key
$b13 = $tmp . '/b13';
@mkdir($b13 . '/NO', 0777, true);
@mkdir($b13 . '/common', 0777, true);
file_put_contents($b13 . '/NO/sot.csv', "store,currency,threshold_type_key,threshold,fee,message_glossary_key\nNO,NOK,hard-minimum-threshold,0,,\n");
file_put_contents($b13 . '/common/g.csv', "key,translation,locale\n");
file_put_contents($b13 . '/full.yml', "actions:\n    - data_entity: sales-order-threshold\n      source: NO/sot.csv\n    - data_entity: glossary\n      source: common/g.csv\n");
$b13res = validate_threshold_glossary($b13 . '/full.yml', $b13, ['nb_NO']);
check('threshold-glossary: threshold=0 row skipped, no false missing key (B13)', $b13res['findings'] === [] && $b13res['thresholdRows'] === 0 && $b13res['skippedRows'] === 1);

// --- known-set: keep entity-map.yml honest against the manifest + count gate ---
$ks = $tmp . '/ks';
@mkdir($ks . '/skills', 0777, true);
@mkdir($ks . '/data', 0777, true);
// A manifest with a source-less declaration (return-reason): validate_manifest_entries drops it,
// and known-set must still not call it stale.
file_put_contents($ks . '/full.yml', "actions:\n"
    . "  - data_entity: store\n    source: data/store.csv\n"
    . "  - data_entity: stock\n    source: data/warehouse.csv\n"
    . "  - data_entity: product-abstract\n    source: data/product_abstract.csv\n"
    . "  - data_entity: return-reason\n");
@mkdir($ks . '/data', 0777, true);
file_put_contents($ks . '/data/store.csv', "name\nDE\n");
file_put_contents($ks . '/data/warehouse.csv', "warehouse_name\nW1\n");
file_put_contents($ks . '/data/product_abstract.csv', "abstract_sku\nC1\n");

// parse_entity_map basics
file_put_contents($ks . '/map-good.yml', "# header\n"
    . "- entity: store\n  source: store.csv\n  class: structural\n  why: \"stores\"\n"
    . "- entity: stock\n  source: warehouse.csv\n  class: structural\n  why: \"stock defs\"\n"
    . "- entity: product-abstract\n  source: product_abstract.csv\n  class: content\n  why: \"demo\"\n"
    . "- entity: return-reason\n  source: ~\n  class: structural\n  why: \"rma\"\n");
$parsed = validate_parse_entity_map($ks . '/map-good.yml');
check('known-set: parse_entity_map reads 4 rows', count($parsed) === 4);
check('known-set: parse reads class + why', $parsed[0]['class'] === 'structural' && $parsed[1]['why'] === 'stock defs');

// clean case: map matches manifest, source-less entity present → NO problems
$ksClean = validate_known_set($ks . '/full.yml', $ks . '/map-good.yml', $ks . '/skills', $ks);
check('known-set: clean map → no missing', $ksClean['missingFromMap'] === []);
check('known-set: source-less return-reason NOT stale', $ksClean['staleMapRows'] === []);
check('known-set: clean map → no badSource', $ksClean['badSource'] === []);
check('known-set: clean map → no unclassified/noWhy', $ksClean['unclassified'] === [] && $ksClean['structuralNoWhy'] === []);

// missing-from-map: drop product-abstract from the map
file_put_contents($ks . '/map-missing.yml', "- entity: store\n  source: store.csv\n  class: structural\n  why: \"s\"\n"
    . "- entity: stock\n  source: warehouse.csv\n  class: structural\n  why: \"s\"\n"
    . "- entity: return-reason\n  source: ~\n  class: structural\n  why: \"r\"\n");
$ksMiss = validate_known_set($ks . '/full.yml', $ks . '/map-missing.yml', $ks . '/skills', $ks);
check('known-set: manifest entity absent from map flagged', $ksMiss['missingFromMap'] === ['product-abstract']);

// stale map row: map names an entity the manifest no longer imports
file_put_contents($ks . '/map-stale.yml', "- entity: store\n  source: store.csv\n  class: structural\n  why: \"s\"\n"
    . "- entity: stock\n  source: warehouse.csv\n  class: structural\n  why: \"s\"\n"
    . "- entity: product-abstract\n  source: product_abstract.csv\n  class: content\n  why: \"d\"\n"
    . "- entity: return-reason\n  source: ~\n  class: structural\n  why: \"r\"\n"
    . "- entity: gone-entity\n  source: gone.csv\n  class: content\n  why: \"x\"\n");
$ksStale = validate_known_set($ks . '/full.yml', $ks . '/map-stale.yml', $ks . '/skills', $ks);
check('known-set: stale map row flagged', $ksStale['staleMapRows'] === ['gone-entity']);

// unclassified + structural-without-why both gate
file_put_contents($ks . '/map-bad.yml', "- entity: store\n  source: store.csv\n  class: unclassified\n  why: \"\"\n"
    . "- entity: stock\n  source: warehouse.csv\n  class: structural\n  why: \"\"\n"
    . "- entity: product-abstract\n  source: product_abstract.csv\n  class: content\n  why: \"d\"\n"
    . "- entity: return-reason\n  source: ~\n  class: structural\n  why: \"r\"\n");
$ksBad = validate_known_set($ks . '/full.yml', $ks . '/map-bad.yml', $ks . '/skills', $ks);
check('known-set: unclassified row flagged', $ksBad['unclassified'] === ['store']);
check('known-set: structural without why flagged', $ksBad['structuralNoWhy'] === ['stock']);

// badSource: map names a file the manifest does not import for that entity
file_put_contents($ks . '/map-src.yml', "- entity: store\n  source: store.csv\n  class: structural\n  why: \"s\"\n"
    . "- entity: stock\n  source: warehouse_WRONG.csv\n  class: structural\n  why: \"s\"\n"
    . "- entity: product-abstract\n  source: product_abstract.csv\n  class: content\n  why: \"d\"\n"
    . "- entity: return-reason\n  source: ~\n  class: structural\n  why: \"r\"\n");
$ksSrc = validate_known_set($ks . '/full.yml', $ks . '/map-src.yml', $ks . '/skills', $ks);
check('known-set: wrong source basename flagged', count($ksSrc['badSource']) === 1 && $ksSrc['badSource'][0]['entity'] === 'stock');

// count gate: flag real counts (incl. widened nouns + thousands separator),
// exempt zero + count-ok, and do NOT swallow a JSON list comma into a hit.
file_put_contents($ks . '/skills/a.md', "shipped 457 products across stores\n"      // caught
    . "the demo has ~44 nodes pointing at the old tree\n"                            // caught (widened noun)
    . "a stale state file says 1,178 docs long after cleanup\n"                      // caught (thousands sep)
    . "header-only files have 0 products\n"                                          // exempt (zero)
    . "product_count: 20, categories: [a, b]\n"                                      // NOT caught (JSON comma, not '20 categories')
    . "the target is ~20 products <!-- count-ok: illustrative -->\n");            // exempt (count-ok)
$ksCount = validate_scan_counts($ks . '/skills');
$matches = array_map(static fn ($c) => $c['match'], $ksCount);
check('known-set: count gate flags products + widened noun + thousands',
    count($matches) === 3
    && in_array('457 products', $matches, true)
    && in_array('~44 nodes', $matches, true)
    && in_array('1,178 docs', $matches, true));
check('known-set: count gate does not swallow a JSON list comma', !in_array('20, categories', $matches, true));

// emit-map: one row per data_entity INCLUDING source-less, preserving existing class/why
$emit = validate_emit_map($ks . '/full.yml', $ks . '/map-good.yml', $ks);
check('known-set: emit-map emits all 4 entities (incl source-less)', substr_count($emit, "- entity:") === 4);
check('known-set: emit-map preserves existing class', str_contains($emit, "class: content"));
check('known-set: emit-map marks source-less as ~', str_contains($emit, "source: ~"));
// --emit-map --out writes the skeleton itself (no shell redirect) and prints a short JSON status
$emitOut = $tmp . '/skeleton.yml';
$emitJson = json_decode((string) shell_exec("{$php} {$lib} known-set " . escapeshellarg($ks . '/full.yml') . ' --map ' . escapeshellarg($ks . '/map-good.yml') . ' --base ' . escapeshellarg($ks) . ' --emit-map --out ' . escapeshellarg($emitOut) . ' 2>&1'), true);
check('known-set: --emit-map --out writes the file', is_file($emitOut) && file_get_contents($emitOut) === $emit);
check('known-set: --emit-map --out reports path + entity count', ($emitJson['emitMap'] ?? null) === $emitOut && ($emitJson['entities'] ?? null) === 4);

// --- preflight: invariants the skills state that no other check covers ---
$g = $tmp . '/gate';
foreach (['stores/EU', 'stores/DE', 'stores/UK', 'shared', 'shared/workflow', 'catalog', 'local'] as $d) {
    @mkdir($g . '/' . $d, 0777, true);
}
file_put_contents($g . '/stores/EU/store.csv', "name\nDE\nUK\n");
file_put_contents($g . '/stores/DE/locale_store.csv', "locale_name,store_name\nde_DE,DE\nen_GB,DE\n");
file_put_contents($g . '/stores/UK/locale_store.csv', "locale_name,store_name\nen_GB,UK\n");
file_put_contents($g . '/stores/UK/cms_block_store.csv', "block_key,store_name\nb1,DE\nb2,DE\n");
file_put_contents($g . '/stores/UK/shipment_price.csv', "shipment_method_key,store,currency,value_net,value_gross\nstd,UK,GBP,0,0\n");
file_put_contents($g . '/stores/DE/cms_block_store.csv', "block_key,store_name\nb1,DE\n");
file_put_contents($g . '/shared/product_review.csv', "sku,rating\n");
file_put_contents($g . '/shared/glossary.csv', "key,translation,locale\nk1,a,en_GB\nk1,b,de_DE\n");
file_put_contents($g . '/shared/glossary_en_GB.csv', "key,translation,locale\nk2,a,en_GB\n");
file_put_contents($g . '/catalog/product_abstract.csv', "abstract_sku,category_key,color_code,template_name\nA1,models,#fff,Catalog (default)\nA2,models,#000,Default Category\n");
file_put_contents($g . '/catalog/product_abstract_extra.csv', "abstract_sku,category_key,color_code,template_name\nA3,models,#111,Catalog (default)\n");
file_put_contents($g . '/catalog/product_abstract_approval_status.csv', "sku,approval_status\nA1,approved\n");
file_put_contents($g . '/catalog/category_template.csv', "template_name,template_path\nCatalog (default),@CatalogPage/x.twig\n");
file_put_contents($g . '/catalog/category.csv', "category_key,parent_category_key,is_in_menu,template_name\nroot,,0,Catalog (default)\nmodels,root,1,Default Category\n");
file_put_contents($g . '/catalog/product_search_attribute_map.csv', "attribute_key,target_field\nfarbe,string-facet\n");
file_put_contents($g . '/catalog/product_search_attribute.csv', "key,filter_type,position\nfarbe,multi-select,1\ndelivery_time,multi-select,2\n");
file_put_contents($g . '/catalog/product_price.csv', "abstract_sku,store,currency,value_net,value_gross\nA1,UK,GBP,396.40,39640\nA2,UK,GBP,100,120\n");
file_put_contents($g . '/shared/budget.csv', "cost_center_key,amount,currency_iso_code\ncc1,2500.00,EUR\n");
file_put_contents($g . '/shared/workflow/company_onboarding.xml', "<workflow/>\n");
file_put_contents($g . '/shared/workflow.csv', "name,definition\nonboard,data/import/gate/shared/workflow/company_onboarding.xml\ngone,data/import/gate/shared/workflow/missing.xml\n");
file_put_contents($g . '/shared/terms.pdf', "%PDF-1.4\n");
file_put_contents($g . '/README.md', "readme\n");
file_put_contents($g . '/local/.gitkeep', '');
$gateYml = $g . '/local/full_EU.yml';
file_put_contents($gateYml, implode("\n", [
    'version: 0',
    'actions:',
    '  - data_entity: store',                      '    source: data/import/gate/stores/EU/store.csv',
    '  - data_entity: locale-store',               '    source: data/import/gate/stores/DE/locale_store.csv',
    '  - data_entity: locale-store',               '    source: data/import/gate/stores/UK/locale_store.csv',
    '  - data_entity: glossary',                   '    source: data/import/gate/shared/glossary.csv',
    '  - data_entity: glossary',                   '    source: data/import/gate/shared/glossary_en_GB.csv',
    '  - data_entity: category-template',          '    source: data/import/gate/catalog/category_template.csv',
    '  - data_entity: category',                   '    source: data/import/gate/catalog/category.csv',
    '  - data_entity: product-abstract',           '    source: data/import/gate/catalog/product_abstract.csv',
    '  - data_entity: product-abstract',           '    source: data/import/gate/catalog/product_abstract_extra.csv',
    '  - data_entity: product-abstract-approval-status', '    source: data/import/gate/catalog/product_abstract_approval_status.csv',
    '  - data_entity: product-price',              '    source: data/import/gate/catalog/product_price.csv',
    '  - data_entity: product-search-attribute-map', '    source: data/import/gate/catalog/product_search_attribute_map.csv',
    '  - data_entity: product-search-attribute',   '    source: data/import/gate/catalog/product_search_attribute.csv',
    '  - data_entity: product-review',             '    source: data/import/gate/shared/product_review.csv',
    '  - data_entity: cms-block-store',            '    source: data/import/gate/stores/DE/cms_block_store.csv',
    '  - data_entity: cms-block-store',            '    source: data/import/gate/stores/UK/cms_block_store.csv',
    '  - data_entity: shipment-price',             '    source: data/import/gate/stores/UK/shipment_price.csv',
    '  - data_entity: budget',                     '    source: data/import/gate/shared/budget.csv',
    '  - data_entity: workflow',                   '    source: data/import/gate/shared/workflow.csv',
]) . "\n");
@mkdir($tmp . '/data/import', 0777, true);
@rename($g, $tmp . '/data/import/gate');
$g = $tmp . '/data/import/gate';
$gateYml = $g . '/local/full_EU.yml';
$pg = validate_preflight($gateYml, $tmp);
check('preflight headerOnlySources: 0-row source flagged', count($pg['headerOnlySources']) === 1 && str_ends_with($pg['headerOnlySources'][0]['file'], 'product_review.csv'));
check('preflight glossaryMultiLocale: shared file flagged, per-locale file clean', count($pg['glossaryMultiLocale']) === 1 && str_ends_with($pg['glossaryMultiLocale'][0]['file'], '/glossary.csv') && $pg['glossaryMultiLocale'][0]['locales'] === ['de_DE', 'en_GB']);
check('preflight duplicateEntitySources: product-abstract from two files in one dir', count($pg['duplicateEntitySources']) === 1 && $pg['duplicateEntitySources'][0]['entity'] === 'product-abstract');
check('preflight duplicateEntitySources: per-store split (cms-block-store DE+UK) is NOT a finding', count(array_filter($pg['duplicateEntitySources'], fn ($d) => $d['entity'] === 'cms-block-store')) === 0);
check('preflight storeDirMismatch: UK dir carrying DE flagged with the column + count', count($pg['storeDirMismatch']) === 1 && $pg['storeDirMismatch'][0]['expected'] === 'UK' && $pg['storeDirMismatch'][0]['found'] === ['DE'] && $pg['storeDirMismatch'][0]['column'] === 'store_name' && $pg['storeDirMismatch'][0]['rows'] === 2);
check('preflight searchAttributeOverlap: farbe flagged, delivery_time not', count($pg['searchAttributeOverlap']) === 1 && $pg['searchAttributeOverlap'][0]['key'] === 'farbe');
check('preflight categoryTemplateUnknown: Default Category flagged in category.csv only (CMS templates are a different namespace)', count($pg['categoryTemplateUnknown']) === 1 && $pg['categoryTemplateUnknown'][0]['template'] === 'Default Category' && str_ends_with($pg['categoryTemplateUnknown'][0]['file'], 'category.csv'));
check('preflight undeclaredStore: clean when every store is declared', $pg['undeclaredStore'] === []);
@mkdir($tmp . '/config/install', 0777, true);
@mkdir($g . '/stripe', 0777, true);
file_put_contents($g . '/stripe/payment_method_store.csv', "payment_method_key,store\nstripe,DE\nstripe,AT\n");
file_put_contents($g . '/stripe/stripe.yml', "version: 0\nactions:\n  - data_entity: payment-method-store\n    source: data/import/gate/stripe/payment_method_store.csv\n");
file_put_contents($tmp . '/config/install/docker.yml', "sections:\n  demodata:\n    import:\n      command: 'vendor/bin/console data:import --config=data/import/local/full_\${SPRYKER_REGION}.yml'\n    stripe:\n      command: 'vendor/bin/console data:import --config=data/import/gate/stripe/stripe.yml -vvv'\n");
check('gate discovery: install-recipe --config= manifests are discovered, templated ones skipped', validate_discover_manifests($tmp, 'data/import/gate/local') === [realpath($gateYml), realpath($g . '/stripe/stripe.yml')]);
$gateS = validate_gate([$gateYml, $g . '/stripe/stripe.yml'], $tmp, [], null, [$g], false);
$undeclared = array_values(array_filter($gateS['checks']['preflight']['findings'], fn ($f) => $f['group'] === 'undeclaredStore'));
check('gate undeclaredStore: vendor config naming AT flagged against the catalogue manifest\'s stores', count($undeclared) === 1 && $undeclared[0]['values'] === ['AT'] && $gateS['stores'] === ['DE', 'UK']);
@mkdir($tmp . '/vendor/acme/pay/data/import', 0777, true);
file_put_contents($tmp . '/vendor/acme/pay/data/import/glossary.csv', "key,translation,locale\nk,a,en_US\nk,b,de_DE\n");
file_put_contents($tmp . '/vendor/acme/pay/data/import/payment_method_store.csv', "payment_method_key,store\np,DE\np,AT\n");
file_put_contents($tmp . '/vendor/acme/pay/data/import/pay.yml', "version: 0\nactions:\n  - data_entity: glossary\n    source: vendor/acme/pay/data/import/glossary.csv\n  - data_entity: payment-method-store\n    source: vendor/acme/pay/data/import/payment_method_store.csv\n");
$pfVendor = validate_preflight($tmp . '/vendor/acme/pay/data/import/pay.yml', $tmp, ['en_GB', 'de_DE'], ['DE', 'UK']);
check('preflight vendor sources: project-data groups skipped (foreign locale, multi-locale glossary), store refs still checked', $pfVendor['foreignLocaleRows'] === [] && $pfVendor['glossaryMultiLocale'] === [] && count($pfVendor['undeclaredStore']) === 1 && $pfVendor['undeclaredStore'][0]['values'] === ['AT']);
$noVendor = $tmp . '/novendor';
@mkdir($noVendor . '/data/import/local', 0777, true);
file_put_contents($noVendor . '/data/import/local/full_EU.yml', "version: 0\nactions:\n  - data_entity: glossary\n    source: vendor/spryker-eco/stripe/data/import/glossary.csv\n");
check('paths/preflight: a missing vendor/ source on an un-booted clone (no vendor dir) is not a finding', validate_paths($noVendor . '/data/import/local/full_EU.yml', $noVendor) === [] && validate_preflight($noVendor . '/data/import/local/full_EU.yml', $noVendor)['unreadableSources'] === []);
check('gate: stripe CSV referenced by the second manifest is not an orphan', count(array_filter($gateS['checks']['orphan-files']['findings'], fn ($f) => str_ends_with($f['file'], 'payment_method_store.csv'))) === 0);
check('preflight rootCategoryNotInMenu: root with is_in_menu=0 flagged', count($pg['rootCategoryNotInMenu']) === 1 && $pg['rootCategoryNotInMenu'][0]['key'] === 'root');
check('preflight approvalStatusMissing: A2 + A3 have no approval row', count($pg['approvalStatusMissing']) === 1 && $pg['approvalStatusMissing'][0]['missing'] === 2 && $pg['approvalStatusMissing'][0]['sample'] === ['A2', 'A3']);
check('preflight priceNonInteger: decimal value_net + budget amount flagged, integers not', count($pg['priceNonInteger']) === 2
    && count(array_filter($pg['priceNonInteger'], fn ($p) => $p['column'] === 'value_net' && $p['rows'] === 1)) === 1
    && count(array_filter($pg['priceNonInteger'], fn ($p) => $p['column'] === 'amount')) === 1);
check('preflight embeddedPathsMissing: missing.xml flagged, existing xml not', count($pg['embeddedPathsMissing']) === 1 && str_ends_with($pg['embeddedPathsMissing'][0]['path'], 'missing.xml'));
$pgJson = shell_exec("{$php} {$lib} preflight " . escapeshellarg($gateYml) . ' --base ' . escapeshellarg($tmp) . ' 2>&1');
$pgRep = json_decode((string) $pgJson, true);
check('CLI preflight: new groups are gating (problemCount includes them)', ($pgRep['problemCount'] ?? 0) >= 11 && isset($pgRep['storeDirMismatch']));
file_put_contents($tmp . '/gate-baseline.json', (string) $pgJson);
$pgBase = validate_preflight_apply_baseline($pg, $tmp . '/gate-baseline.json');
check('preflight --baseline: suppresses the new groups', $pgBase['storeDirMismatch'] === [] && $pgBase['headerOnlySources'] === [] && $pgBase['priceNonInteger'] === []);

$of = validate_orphan_files($gateYml, [$g], $tmp);
$ofFiles = array_map(fn ($f) => basename($f['file']), $of['findings']);
check('orphan-files: unreferenced PDF flagged', in_array('terms.pdf', $ofFiles, true));
check('orphan-files: XML referenced from a CSV value is NOT an orphan', !in_array('company_onboarding.xml', $ofFiles, true));
check('orphan-files: README/.gitkeep/manifest yml exempt', !in_array('README.md', $ofFiles, true) && !in_array('.gitkeep', $ofFiles, true) && !in_array('full_EU.yml', $ofFiles, true));
check('orphan-files: referenced count includes embedded paths', $of['referenced'] === 20);

check('gate discovery: finds data/import/local/full_*.yml under base (+ the install recipe\'s literal --config manifests)', validate_discover_manifests($tmp) === [realpath($g . '/stripe/stripe.yml')] && validate_discover_manifests($tmp, 'data/import/gate/local') === [realpath($gateYml), realpath($g . '/stripe/stripe.yml')]);
file_put_contents($tmp . '/deploy.dev.yml', "version: '0.1'\nregions:\n  EU:\n    stores:\n      DE: {}\n  US:\n    stores: {}\nx: y\n");
file_put_contents($g . '/local/full_ROBOT.yml', "version: 0\nactions: []\n");
check('gate discovery: only regions booted by deploy.dev.yml (full_ROBOT.yml skipped)', validate_deploy_regions($tmp . '/deploy.dev.yml') === ['EU', 'US'] && validate_discover_manifests($tmp, 'data/import/gate/local') === [realpath($gateYml), realpath($g . '/stripe/stripe.yml')]);
@unlink($g . '/local/full_ROBOT.yml');
file_put_contents($tmp . '/data/import/comment.yml', "actions:\n  - data_entity: store\n    source: data/import/gate/stores/EU/store.csv # add stores\n  - data_entity: x\n    source: 'data/import/gate/stores/EU/store.csv'\n");
check('manifest parsing: inline YAML comments and quotes stripped from source', validate_paths($tmp . '/data/import/comment.yml', $tmp) === [] && validate_manifest_entries($tmp . '/data/import/comment.yml', $tmp)[0]['source'] === 'data/import/gate/stores/EU/store.csv');
check('gate discovery: locales from locale-store sources, sorted unique', validate_discover_locales(validate_manifest_entries($gateYml, $tmp)) === ['de_DE', 'en_GB']);

$gate = validate_gate([$gateYml], $tmp, [], null, [$g], false);
check('gate: runs every check and names it', array_keys($gate['checks']) === ['paths', 'preflight', 'manifest-refs', 'threshold-glossary', 'orphan-files', 'sku-coverage', 'duplicate-keys', 'cms-block-store', 'store-coverage', 'locale-coverage', 'attribute-glossary', 'bundle-stock', 'tree-scope']);
check('gate: preflight findings gate', $gate['checks']['preflight']['status'] === 'error' && $gate['gatingCount'] > 0);
check('gate: locales auto-discovered when not given', $gate['locales'] === ['de_DE', 'en_GB']);
check('gate: orphan-files is a warning unless --strict', $gate['checks']['orphan-files']['status'] === 'warning');
$gateStrict = validate_gate([$gateYml], $tmp, [], null, [$g], true);
check('gate --strict: orphan-files gates', $gateStrict['checks']['orphan-files']['status'] === 'error');
exec("{$php} {$lib} gate " . escapeshellarg($gateYml) . ' --base ' . escapeshellarg($tmp) . ' --root ' . escapeshellarg($g) . ' --quiet 2>&1', $gOut, $gCode);
check('CLI gate --quiet: exit 2 on gating findings', $gCode === 2 && $gOut === []);
$gJson = json_decode((string) shell_exec("{$php} {$lib} gate " . escapeshellarg($gateYml) . ' --base ' . escapeshellarg($tmp) . ' --root ' . escapeshellarg($g) . ' 2>&1'), true);
check('CLI gate: JSON carries status/check/gatingCount/summary', ($gJson['check'] ?? '') === 'gate' && ($gJson['status'] ?? '') === 'error' && isset($gJson['gatingCount'], $gJson['summary']));
check('CLI gate: a result with findings points to its help text', str_starts_with((string) ($gJson['help'] ?? ''), 'validate.php --help gate'));
file_put_contents($tmp . '/gate-baseline.json', (string) json_encode(validate_gate([$gateYml, $g . '/stripe/stripe.yml'], $tmp, [], null, [$g], true)));
$gateB = validate_gate([$gateYml, $g . '/stripe/stripe.yml'], $tmp, [], $tmp . '/gate-baseline.json', [$g], true);
check('gate --baseline <gate report>: every known finding suppressed → ok', $gateB['status'] === 'ok' && $gateB['gatingCount'] === 0 && ($gateB['checks']['preflight']['baselined'] ?? 0) > 0);
file_put_contents($g . '/catalog/product_price.csv', "abstract_sku,store,currency,value_net,value_gross\nA1,UK,GBP,396.40,39640\nA2,UK,GBP,100,120\nA9,UK,GBP,1.5,2\n");
$gateB2 = validate_gate([$gateYml, $g . '/stripe/stripe.yml'], $tmp, [], $tmp . '/gate-baseline.json', [$g], true);
check('gate --baseline: a NEW finding still gates (new orphan abstract A9 in manifest-refs)', $gateB2['status'] === 'error' && $gateB2['checks']['manifest-refs']['findingCount'] === 1);
// --- relative embedded paths, list-valued category_key, CRLF, inventory
@mkdir($g . '/shared/files', 0777, true);
file_put_contents($g . '/shared/files/Acme_terms.pdf', "%PDF-1.4\n");
file_put_contents($g . '/shared/file.csv', "file_reference,path\nf1,gate/shared/files/Acme_terms.pdf\nf2,gate/shared/files/missing.pdf\n");
file_put_contents($g . '/shared/crlf.csv', "key,value\r\na,1\r\nb,2\r\n");
file_put_contents($g . '/catalog/product_abstract.csv', "abstract_sku,category_key,color_code,template_name\nA1,models,#fff,Catalog (default)\nA2,\"models,root\",#000,Default Category\nA3,\"models,ghost\",#111,Catalog (default)\nA4,models,#222,Catalog (default)\nA5,models,#333,Catalog (default)\n");
file_put_contents($g . '/catalog/product_concrete.csv', "abstract_sku,concrete_sku\nA1,A1-1\nA2,A2-1\nA3,A3-1\nA4,A4-1\nA5,A5-1\n");
file_put_contents($g . '/catalog/merchant_product.csv', "merchant_reference,sku\nm1,A1\nm1,A2\nm1,A4\nm1,A5\n");
file_put_contents($g . '/catalog/product_shipment_type.csv', "concrete_sku,shipment_type_key\nA1-1,delivery\nA2-1,delivery\nA4-1,delivery\nA5-1,delivery\n");
file_put_contents($gateYml, file_get_contents($gateYml)
    . "  - data_entity: file\n    source: data/import/gate/shared/file.csv\n"
    . "  - data_entity: crlf\n    source: data/import/gate/shared/crlf.csv\n"
    . "  - data_entity: product-concrete\n    source: data/import/gate/catalog/product_concrete.csv\n"
    . "  - data_entity: merchant-product\n    source: data/import/gate/catalog/merchant_product.csv\n"
    . "  - data_entity: product-shipment-type\n    source: data/import/gate/catalog/product_shipment_type.csv\n");
$pg2 = validate_preflight($gateYml, $tmp);
$embMissing = array_map(fn ($f) => $f['path'], $pg2['embeddedPathsMissing']);
check('embeddedPathsMissing: relative asset path resolved against the import root; the missing one flagged', in_array('gate/shared/files/missing.pdf', $embMissing, true) && !in_array('gate/shared/files/Acme_terms.pdf', $embMissing, true));
$of2 = validate_orphan_files($gateYml, [$g], $tmp);
check('orphan-files: a PDF referenced by a RELATIVE cell path is not an orphan', count(array_filter($of2['findings'], fn ($f) => str_ends_with($f['file'], 'Acme_terms.pdf'))) === 0);
check('preflight lineEndings: CRLF file flagged with a count', count($pg2['lineEndings']) === 1 && str_ends_with($pg2['lineEndings'][0]['file'], 'crlf.csv') && $pg2['lineEndings'][0]['crlfLines'] === 3);
$mr = validate_manifest_refs($gateYml, $tmp);
$catFindings = array_values(array_filter($mr['findings'], fn ($f) => $f['family'] === 'category_key'));
check('manifest-refs: list-valued category_key split on comma — only the unresolvable PART is a finding', count($catFindings) === 1 && $catFindings[0]['value'] === 'ghost');
$inv = validate_inventory($gateYml, $tmp);
$invByEntity = array_column($inv, null, 'source');
check('inventory: one line per manifest source with entity, rows and a text sample', count($inv) === count(validate_manifest_entries($gateYml, $tmp)) && $invByEntity['data/import/gate/catalog/category_template.csv']['rows'] === 1 && in_array('Catalog (default)', $invByEntity['data/import/gate/catalog/category_template.csv']['sample'], true));
$invPlain = shell_exec("{$php} {$lib} inventory " . escapeshellarg($gateYml) . ' --base ' . escapeshellarg($tmp) . ' --plain');
check('CLI inventory --plain: tab table headed entity/rows/source/sample', str_starts_with((string) $invPlain, "entity\trows\tsource\tsample\n") && str_contains((string) $invPlain, "product-abstract\t5\t"));
$sc = validate_sku_coverage($gateYml, $tmp);
$scA3 = array_values(array_filter($sc['findings'], fn ($f) => $f['sku'] === 'A3'));
$scA31 = array_values(array_filter($sc['findings'], fn ($f) => $f['sku'] === 'A3-1'));
check('sku-coverage: abstract A3 missing from merchant_product, concrete A3-1 missing from product_shipment_type', count($scA3) === 1 && $scA3[0]['missingFrom'] === ['merchant_product.csv'] && count($scA31) === 1 && $scA31[0]['missingFrom'] === ['product_shipment_type.csv']);
check('sku-coverage: SKUs present everywhere are not findings', count(array_filter($sc['findings'], fn ($f) => $f['sku'] === 'A1')) === 0);
$gateW = validate_gate([$gateYml], $tmp, [], null, [$g], false);
check('gate: sku-coverage runs as a WARNING check, never gating', $gateW['checks']['sku-coverage']['status'] === 'warning' && $gateW['checks']['sku-coverage']['findingCount'] === 2 && !str_contains(json_encode($gateW['summary']), 'sku-coverage: 2 finding(s)'));
check('gate: baselineSafe true when no errors', $gateW['baselineSafe'] === true);
file_put_contents($tmp . '/corrupt-baseline.json', json_encode(['check' => 'gate', 'errors' => ['gate: cannot read baseline'], 'checks' => ['preflight' => ['findings' => []]]]));
$gateC = validate_gate([$gateYml], $tmp, [], $tmp . '/corrupt-baseline.json', [$g], false);
check('gate: a corrupt baseline is a gating error naming the recapture command', $gateC['status'] === 'error' && count(array_filter($gateC['errors'], fn ($e) => str_contains($e, 'CORRUPT') && str_contains($e, '--save'))) === 1 && $gateC['baselineSafe'] === false);
exec("{$php} {$lib} gate " . escapeshellarg($gateYml) . ' --base ' . escapeshellarg($tmp) . ' --root ' . escapeshellarg($g) . ' --baseline ' . escapeshellarg($tmp . '/corrupt-baseline.json') . ' --save ' . escapeshellarg($tmp . '/should-not-exist.json') . ' 2>&1', $svOut, $svCode);
check('CLI gate --save: refused when the report is not baseline-safe', $svCode === 2 && !is_file($tmp . '/should-not-exist.json') && str_contains(implode("\n", $svOut), 'refused'));
$svJson = json_decode((string) shell_exec("{$php} {$lib} gate " . escapeshellarg($gateYml) . ' --base ' . escapeshellarg($tmp) . ' --root ' . escapeshellarg($g) . ' --save ' . escapeshellarg($tmp . '/saved-baseline.json')), true);
$saved = json_decode((string) file_get_contents($tmp . '/saved-baseline.json'), true);
check('CLI gate --save: writes the full report after the run, prints a compact summary', ($svJson['saved'] ?? '') === $tmp . '/saved-baseline.json' && !isset($svJson['checks']) && ($saved['check'] ?? '') === 'gate' && ($saved['baselineSafe'] ?? false) === true && ($saved['checks']['preflight']['findingCount'] ?? 0) > 0);
exec("{$php} {$lib} gate " . escapeshellarg($gateYml) . ' --base ' . escapeshellarg($tmp) . ' --root ' . escapeshellarg($g) . ' --baseline ' . escapeshellarg($tmp . '/saved-baseline.json') . ' --quiet 2>&1', $svOut2, $svCode2);
check('CLI gate with the saved baseline: every known finding suppressed → not exit 2', $svCode2 !== 2);
$c = $tmp . '/data/import/clean';
@mkdir($c . '/local', 0777, true);
file_put_contents($c . '/store.csv', "name\nDE\n");
file_put_contents($c . '/locale_store.csv', "locale_name,store_name\nde_DE,DE\n");
file_put_contents($c . '/local/full_EU.yml', "version: 0\nactions:\n  - data_entity: store\n    source: data/import/clean/store.csv\n  - data_entity: locale-store\n    source: data/import/clean/locale_store.csv\n");
$gateClean = validate_gate([$c . '/local/full_EU.yml'], $tmp, [], null, [$c], true);
check('gate: clean tree → status ok, 0 gating', $gateClean['status'] === 'ok' && $gateClean['gatingCount'] === 0);
exec("{$php} {$lib} gate " . escapeshellarg($c . '/local/full_EU.yml') . ' --base ' . escapeshellarg($tmp) . ' --root ' . escapeshellarg($c) . ' --strict --quiet 2>&1', $gcOut, $gcCode);
check('CLI gate --strict --quiet: exit 0 on a clean tree', $gcCode === 0);

// --- import-order, coverage, duplicate-keys,
$r = $tmp . '/data/import/r3';
foreach (['stores/GB', 'stores/DE', 'catalog', 'cms', 'shared', 'local'] as $sub) {
    @mkdir($r . '/' . $sub, 0777, true);
}
file_put_contents($r . '/stores/store.csv', "name\nGB\nDE\n");
file_put_contents($r . '/stores/GB/locale_store.csv', "locale_name,store_name\nen_GB,GB\n");
file_put_contents($r . '/stores/DE/locale_store.csv', "locale_name,store_name\nde_DE,DE\n");
file_put_contents($r . '/catalog/product_price.csv', "abstract_sku,store,currency,value_net,value_gross\nA1,GB,EUR,100,120\nA2,GB,EUR,100,120\n");
file_put_contents($r . '/stores/GB/payment_method_store.csv', "payment_method_key,store\npay,GB\n");
file_put_contents($r . '/stores/DE/payment_method_store.csv', "payment_method_key,store\npay,DE\n");
file_put_contents($r . '/catalog/product_image.csv', "image_set_name,locale,abstract_sku,external_url_large\ndefault,en_GB,A1,http://x/a.png\n");
file_put_contents($r . '/shared/glossary.csv', "key,translation,locale\nproduct.attribute.colour,Colour,en_GB\n");
file_put_contents($r . '/shared/glossary.de_DE.csv', "key,translation,locale\nproduct.attribute.colour,Farbe,de_DE\n");
file_put_contents($r . '/shared/company.csv', "key,name,is_active\nacme,Northwind Trading Ltd,true\nother,Other Ltd,true\nacme,Test Company,true\n");
file_put_contents($r . '/shared/company_role.csv', "company_role_key,company_role_name,company_key\nacme_Admin,Admin,acme\nacme_Admin,Admin,acme\n");
file_put_contents($r . '/catalog/product_abstract.csv', "abstract_sku,name.en_GB,name.de_DE,url.en_GB,url.de_DE,description.en_GB,description.de_DE\nA1,Product C,Produkt C,/ie/a1,/de/a1,Product Alpha,Product Alpha\nA2,Product Bs,Product Bs,/ie/a2,/de/a2,Product Beta,Stahlkappe\n");
file_put_contents($r . '/catalog/product_abstract_store.csv', "abstract_sku,store_name\nA1,GB\nA1,DE\nA2,GB\nA2,DE\n");
file_put_contents($r . '/cms/cms_block.csv', "block_key,block_name,active,placeholder.content.en_GB,placeholder.link.en_GB\nblck-a,A,1,hello,\nblck-b,B,1,hello,\nblck-b-de,B DE,1,hallo,\nblck-off,Off,0,x,\nblck-add,Add,1,content,\nblck-add,Add,1,,link\n");
file_put_contents($r . '/cms/cms_block_store.csv', "block_key,store_name\nblck-b,GB\nblck-b-de,DE\nblck-add,GB\nblck-add,DE\n");
file_put_contents($r . '/cms/cms_slot.csv', "slot_key,name\nslt-1,Slot 1\n");
file_put_contents($r . '/cms/cms_slot_block.csv', "slot_key,block_key,position\nslt-1,blck-b,1\nslt-1,blck-ghost,2\n");
file_put_contents($r . '/catalog/product_attribute_key.csv', "attribute_key,is_super\ncolour,0\nsize,1\n");
file_put_contents($r . '/catalog/configurable_bundle_template_slot.csv', "configurable_bundle_template_slot_key,configurable_bundle_template_key,product_list_key\ncbts-1,cbt-1,pl-1\n");
file_put_contents($r . '/catalog/product_list_to_concrete_product.csv', "product_list_key,concrete_sku\npl-1,A1-1\npl-1,A1-2\npl-1,A1-3\n");
file_put_contents($r . '/catalog/product_stock.csv', "concrete_sku,name,quantity,is_never_out_of_stock\nA1-1,Warehouse1,5,0\nA1-2,Warehouse1,0,1\nA1-3,Warehouse1,0,0\n");
$r3Actions = [
    ['store', 'stores/store.csv'], ['locale-store', 'stores/GB/locale_store.csv'], ['locale-store', 'stores/DE/locale_store.csv'],
    ['glossary', 'shared/glossary.csv'], ['glossary', 'shared/glossary.de_DE.csv'],
    ['payment-method-store', 'stores/GB/payment_method_store.csv'], ['payment-method-store', 'stores/DE/payment_method_store.csv'],
    ['company', 'shared/company.csv'], ['company-role', 'shared/company_role.csv'],
    ['product-attribute-key', 'catalog/product_attribute_key.csv'],
    ['product-abstract', 'catalog/product_abstract.csv'], ['product-abstract-store', 'catalog/product_abstract_store.csv'],
    ['product-image', 'catalog/product_image.csv'], ['product-price', 'catalog/product_price.csv'], ['product-stock', 'catalog/product_stock.csv'],
    ['cms-block', 'cms/cms_block.csv'], ['cms-slot', 'cms/cms_slot.csv'], ['cms-slot-block', 'cms/cms_slot_block.csv'], ['cms-block-store', 'cms/cms_block_store.csv'],
    ['configurable-bundle-template-slot', 'catalog/configurable_bundle_template_slot.csv'],
    ['product-list-product-concrete', 'catalog/product_list_to_concrete_product.csv'],
];
$r3Yml = $r . '/local/full_R3.yml';
$r3Body = "version: 0\nactions:\n";
foreach ($r3Actions as [$entity, $src]) {
    $r3Body .= "  - data_entity: {$entity}\n    source: data/import/r3/{$src}\n";
}
file_put_contents($r3Yml, $r3Body);
$r3Entries = validate_manifest_entries($r3Yml, $tmp);
$r3Stores = validate_discover_stores($r3Entries);
$r3Locales = validate_discover_locales($r3Entries);
check('r3 fixture: stores and locales discovered', $r3Stores === ['DE', 'GB'] && $r3Locales === ['de_DE', 'en_GB']);

$badOrderYml = $r . '/local/bad_order.yml';
file_put_contents($badOrderYml, implode('', array_map(
    static fn (array $a): string => "  - data_entity: {$a[0]}\n    source: data/import/r3/stores/store.csv\n",
    [['merchant-relationship'], ['company-business-unit'], ['merchant'], ['cms-slot-block'], ['cms-block'], ['cms-slot'], ['product-concrete'], ['product-abstract']],
)) . '');
file_put_contents($badOrderYml, "version: 0\nactions:\n" . file_get_contents($badOrderYml));
$ov = validate_preflight_order(validate_manifest_entries($badOrderYml, $tmp));
$ovBy = [];
foreach ($ov as $v) {
    $ovBy[$v['entity']] = ($ovBy[$v['entity']] ?? 0) + 1;
}
check('import-order: merchant-relationship before BOTH its parents → 2 violations', ($ovBy['merchant-relationship'] ?? 0) === 2);
check('import-order: cms-slot-block before cms-block and cms-slot → 2 violations', ($ovBy['cms-slot-block'] ?? 0) === 2);
check('import-order: product-concrete before product-abstract flagged, and the detail names both action numbers', ($ovBy['product-concrete'] ?? 0) === 1
    && count(array_filter($ov, fn ($v) => $v['entity'] === 'product-concrete' && str_contains($v['detail'], 'action #7') && str_contains($v['detail'], 'action #8'))) === 1);
$goodOrderYml = $r . '/local/good_order.yml';
file_put_contents($goodOrderYml, "version: 0\nactions:\n" . implode('', array_map(
    static fn (string $e): string => "  - data_entity: {$e}\n    source: data/import/r3/stores/store.csv\n",
    ['company-business-unit', 'merchant', 'merchant-relationship', 'cms-block', 'cms-slot', 'cms-slot-block', 'product-abstract', 'product-concrete', 'product-image', 'customer', 'customer-address'],
)));
check('import-order: a correctly ordered manifest → no violations', validate_preflight_order(validate_manifest_entries($goodOrderYml, $tmp)) === []);
check('import-order: a dependency ABSENT from the manifest is not a violation', validate_preflight_order([['data_entity' => 'merchant-relationship', 'source' => 's', 'file' => 's', 'exists' => false]]) === []);
$lateYml = $r . '/local/late_parent.yml';
file_put_contents($lateYml, "version: 0\nactions:\n" . implode('', array_map(
    static fn (string $e): string => "  - data_entity: {$e}\n    source: data/import/r3/stores/store.csv\n",
    ['merchant', 'merchant-relationship', 'merchant'],
)));
check('import-order: a SECOND merchant entry after the relation is still a violation (last occurrence)', count(validate_preflight_order(validate_manifest_entries($lateYml, $tmp))) === 1);

$sc2 = validate_store_coverage($r3Yml, $tmp, $r3Stores);
check('store-coverage: DE has zero product-price rows while GB has some', count($sc2['findings']) === 1 && $sc2['findings'][0]['value'] === 'DE' && $sc2['findings'][0]['group'] === 'product-price');
check('store-coverage: an entity SPLIT one-file-per-store is complete, not a finding', count(array_filter($sc2['findings'], fn ($f) => $f['group'] === 'payment-method-store')) === 0);
file_put_contents($r . '/catalog/product_price.csv', "abstract_sku,store,currency,value_net,value_gross\nA1,GB,EUR,100,120\nA2,DE,EUR,100,120\n");
check('store-coverage: both stores present → no finding', validate_store_coverage($r3Yml, $tmp, $r3Stores)['findings'] === []);
file_put_contents($r . '/catalog/product_price.csv', "abstract_sku,store,currency,value_net,value_gross\nA1,GB,EUR,100,120\nA2,GB,EUR,100,120\n");

$lc = validate_locale_coverage($r3Yml, $tmp, $r3Locales);
check('locale-coverage: de_DE has zero product-image rows while en_GB has some', count($lc['findings']) === 1 && $lc['findings'][0]['value'] === 'de_DE' && $lc['findings'][0]['group'] === 'product-image');
check('locale-coverage: the glossary split over one file per locale is complete', count(array_filter($lc['findings'], fn ($f) => $f['group'] === 'glossary')) === 0);
check('locale-coverage: no locales known → nothing checked (never a wall of false findings)', validate_locale_coverage($r3Yml, $tmp, [])['findings'] === []);

$tc = validate_translation_coverage([$r . '/catalog/product_abstract.csv'], 'en_GB', 'de_DE');
$tcBy = array_column($tc['findings'], null, 'base');
check('translation-coverage: the untranslated description row is found', isset($tcBy['description']) && $tcBy['description']['identical'] === 1 && $tcBy['description']['compared'] === 2);
check('translation-coverage: a translated name is not a finding, an identical short/proper name is', ($tcBy['name']['identical'] ?? 0) === 1 && $tcBy['name']['sample'] === ['Product Bs']);
check('translation-coverage: url columns are skipped by name (identical by design)', !isset($tcBy['url']));
check('translation-coverage: attribute_key_N columns are skipped (a key is not prose)', validate_translation_skip_base('attribute_key_1') && !validate_translation_skip_base('meta_keywords'));
check('translation-coverage: pure Twig/CSS markup is not "untranslated text"', validate_translatable_text("{{ content_navigation('main') }}") === '' && validate_translatable_text('<p>Waterproof</p>') === 'Waterproof');
file_put_contents($r . '/catalog/translated.csv', "sku,name.en_GB,name.de_DE\nA1,Product C,Produkt C\nA2,XL,XL\n");
$tcClean = validate_translation_coverage([$r . '/catalog/translated.csv'], 'en_GB', 'de_DE');
check('translation-coverage: fully translated file → no finding (and "XL" is below the 3-letter floor)', $tcClean['findings'] === [] && $tcClean['columnsCompared'] === 1);

$dk = validate_duplicate_keys($r3Yml, $tmp);
check('duplicate-keys: the contradicting company key is a gating finding naming the column', count($dk['findings']) === 1 && $dk['findings'][0]['value'] === 'acme' && $dk['findings'][0]['differing'] === ['name']);
check('duplicate-keys: rows that fill each other\'s blanks are ADDITIVE, not findings', count($dk['additive']) === 1 && $dk['additive'][0]['sample'] === ['blck-add']);
check('duplicate-keys: byte-identical repeats are reported separately, never gating', count($dk['identical']) === 1 && str_ends_with($dk['identical'][0]['file'], 'company_role.csv') && $dk['identical'][0]['duplicates'] === 1);
check('duplicate-keys: a relation file (product_abstract_store.csv) has no derivable key and is skipped', validate_duplicate_key_columns('/x/product_abstract_store.csv', ['abstract_sku', 'store_name']) === []);
check('duplicate-keys: the table covers the shipped primary keys', validate_duplicate_key_columns('/x/glossary.de_DE.csv', ['key', 'translation', 'locale']) === ['key', 'locale']
    && validate_duplicate_key_columns('/x/product_abstract.csv', ['abstract_sku']) === ['abstract_sku']
    && validate_duplicate_key_columns('/x/cms_block.csv', ['block_key']) === ['block_key']
    && validate_duplicate_key_columns('/x/product_list.csv', ['product_list_key', 'name']) === ['product_list_key']);
file_put_contents($r . '/shared/company.csv', "key,name,is_active\nacme,Northwind Trading Ltd,true\nother,Other Ltd,true\n");
check('duplicate-keys: unique keys → no gating finding', validate_duplicate_keys($r3Yml, $tmp)['findings'] === []);
file_put_contents($r . '/shared/company.csv', "key,name,is_active\nacme,Northwind Trading Ltd,true\nother,Other Ltd,true\nacme,Test Company,true\n");

$cb = validate_cms_block_store($r3Yml, $tmp, $r3Stores);
$cbKinds = array_count_values(array_column($cb['findings'], 'kind'));
check('cms-block-store: an active block with no store row is a finding', ($cbKinds['noStoreRow'] ?? 0) === 1 && count(array_filter($cb['findings'], fn ($f) => $f['block'] === 'blck-a')) === 1);
check('cms-block-store: a slot bound to a block that does not exist is a finding', ($cbKinds['unknownBlock'] ?? 0) === 1 && count(array_filter($cb['findings'], fn ($f) => $f['block'] === 'blck-ghost')) === 1);
check('cms-block-store: an INACTIVE block is not a finding', count(array_filter($cb['findings'], fn ($f) => $f['block'] === 'blck-off')) === 0);
check('cms-block-store: a per-store twin pair covers both stores, reported as twins not findings', ($cbKinds['storeMissing'] ?? 0) === 0 && count($cb['twins']) === 2);
check('cms-block-store: blck-1 and blck-10 are NOT twins (the separator is required)', !validate_cms_block_twin('blck-1', 'blck-10') && validate_cms_block_twin('blck-9', 'blck-9-de'));
file_put_contents($r . '/cms/cms_block_store.csv', "block_key,store_name\nblck-a,GB\nblck-b,GB\nblck-b-de,DE\nblck-add,GB\nblck-add,DE\n");
$cbPartial = validate_cms_block_store($r3Yml, $tmp, $r3Stores);
check('cms-block-store: a block assigned to ONE store with no twin is a storeMissing finding', count(array_filter($cbPartial['findings'], fn ($f) => $f['kind'] === 'storeMissing' && $f['block'] === 'blck-a' && $f['store'] === 'DE')) === 1);
file_put_contents($r . '/cms/cms_block_store.csv', "block_key,store_name\nblck-b,GB\nblck-b-de,DE\nblck-add,GB\nblck-add,DE\n");

$ag = validate_attribute_glossary($r3Yml, $tmp, $r3Locales);
check('attribute-glossary: the key with no product.attribute.<key> row is flagged once per locale', count($ag['findings']) === 2 && array_column($ag['findings'], 'key') === ['size', 'size'] && $ag['findings'][0]['glossaryKey'] === 'product.attribute.size');
check('attribute-glossary: a key present in every locale is not a finding', count(array_filter($ag['findings'], fn ($f) => $f['key'] === 'colour')) === 0);
check('attribute-glossary: a manifest with no glossary at all reports nothing (it cannot conclude)', validate_attribute_glossary($goodOrderYml, $tmp, $r3Locales)['findings'] === []);

$bs = validate_bundle_stock($r3Yml, $tmp);
check('bundle-stock: the zero-stock concrete of a bundle slot is a finding', count($bs['findings']) === 1 && $bs['findings'][0]['sku'] === 'A1-3' && $bs['concretes'] === 3);
check('bundle-stock: quantity>0 and is_never_out_of_stock both pass', count(array_filter($bs['findings'], fn ($f) => in_array($f['sku'], ['A1-1', 'A1-2'], true))) === 0);
check('bundle-stock: no bundle slots in the manifest → nothing reported', validate_bundle_stock($goodOrderYml, $tmp)['findings'] === []);

$absFinding = ['headerOnlySources' => [['file' => $r . '/catalog/product_price.csv', 'entity' => 'product-price']]];
file_put_contents($tmp . '/rel-baseline.json', (string) json_encode(['headerOnlySources' => [['file' => './data/import/r3/catalog/product_price.csv', 'entity' => 'product-price']]]));
check('baseline: a ./-prefixed relative baseline entry suppresses the absolute finding', validate_preflight_apply_baseline($absFinding, $tmp . '/rel-baseline.json', $tmp)['headerOnlySources'] === []);
check('baseline: a baseline entry for a DIFFERENT file suppresses nothing', count(validate_preflight_apply_baseline(['headerOnlySources' => [['file' => $r . '/catalog/product_image.csv', 'entity' => 'product-image']]], $tmp . '/rel-baseline.json', $tmp)['headerOnlySources']) === 1);
check('baseline: path normalisation is symmetric and ./-tolerant', validate_normalise_finding_path('./data/import/r3/catalog/product_price.csv', $tmp) === 'data/import/r3/catalog/product_price.csv'
    && validate_normalise_finding_path($r . '/catalog/product_price.csv', $tmp) === 'data/import/r3/catalog/product_price.csv'
    && validate_normalise_finding_path('data/import/r3/gone.csv', $tmp) === 'data/import/r3/gone.csv');
$gateR3 = validate_gate([$r3Yml], $tmp, [], null, [$r], false);
$relBaseline = $gateR3;
foreach ($relBaseline['checks'] as $name => $chk) {
    $relBaseline['checks'][$name]['findings'] = array_map(static function (array $f) use ($tmp): array {
        if (isset($f['file']) && is_string($f['file']) && str_starts_with($f['file'], $tmp . '/')) {
            $f['file'] = './' . substr($f['file'], strlen($tmp) + 1);
        }

        return $f;
    }, (array) $chk['findings']);
}
file_put_contents($tmp . '/rel-gate-baseline.json', (string) json_encode($relBaseline));
$gateRel = validate_gate([$r3Yml], $tmp, [], $tmp . '/rel-gate-baseline.json', [$r], false);
check('gate --baseline: a baseline whose paths are ./-relative still suppresses absolute findings', ($gateRel['checks']['duplicate-keys']['findingCount'] ?? -1) === 0 && ($gateRel['checks']['duplicate-keys']['baselined'] ?? 0) > 0);

check('tree-scope: a single top-level dir under data/import/ → no finding', validate_tree_scope([$r3Yml], $tmp)['findings'] === []);
$strayYml = $r . '/local/stray.yml';
file_put_contents($strayYml, "version: 0\nactions:\n  - data_entity: store\n    source: data/import/r3/stores/store.csv\n  - data_entity: currency\n    source: data/import/clean/store.csv\n  - data_entity: locale-store\n    source: data/import/r3/stores/GB/locale_store.csv\n");
$ts = validate_tree_scope([$strayYml], $tmp);
check('tree-scope: the source outside the majority directory is named, with the expected dir', count($ts['findings']) === 1 && $ts['findings'][0]['dir'] === 'clean' && $ts['expected'] === 'r3');
check('tree-scope: a vendor source is exempt', validate_tree_scope([$g . '/stripe/stripe.yml'], $tmp)['findings'] === []);

check('gate: duplicate-keys and cms-block-store GATE; coverage/attribute/bundle/tree-scope WARN', $gateR3['checks']['duplicate-keys']['status'] === 'error'
    && $gateR3['checks']['cms-block-store']['status'] === 'error'
    && $gateR3['checks']['store-coverage']['status'] === 'warning'
    && $gateR3['checks']['locale-coverage']['status'] === 'warning'
    && $gateR3['checks']['attribute-glossary']['status'] === 'warning'
    && $gateR3['checks']['bundle-stock']['status'] === 'warning'
    && $gateR3['checks']['tree-scope']['status'] === 'ok');
check('gate: a warning-only check never adds to gatingCount', $gateR3['checks']['store-coverage']['findingCount'] === 1 && $gateR3['warningCount'] >= 5);
$gateOrder = validate_gate([$badOrderYml], $tmp, [], null, [$r], false);
check('gate: the import-order dependency table gates through preflight\'s orderViolations', $gateOrder['checks']['preflight']['status'] === 'error'
    && count(array_filter($gateOrder['checks']['preflight']['findings'], fn ($f) => $f['group'] === 'orderViolations' && $f['entity'] === 'merchant-relationship')) === 2
    && count(array_filter($gateR3['checks']['preflight']['findings'], fn ($f) => $f['group'] === 'orderViolations')) === 0);

foreach ([
    'import-order' => 0,
    'store-coverage' => 1,
    'locale-coverage' => 1,
    'duplicate-keys' => 2,
    'cms-block-store' => 2,
    'attribute-glossary' => 1,
    'bundle-stock' => 1,
    'tree-scope' => 0,
] as $sub => $expected) {
    $out = [];
    $code = 0;
    exec("{$php} {$lib} {$sub} " . escapeshellarg($r3Yml) . ' --base ' . escapeshellarg($tmp) . ' 2>&1', $out, $code);
    $rep = json_decode(implode("\n", $out), true);
    check("CLI {$sub}: exit {$expected}, JSON names the check", $code === $expected && ($rep['check'] ?? '') === $sub);
}
exec("{$php} {$lib} translation-coverage " . escapeshellarg($r . '/catalog/product_abstract.csv') . ' --from en_GB --to de_DE 2>&1', $tcOut, $tcCode);
$tcRep = json_decode(implode("\n", $tcOut), true);
check('CLI translation-coverage: exit 1 (warning) and names both locales', $tcCode === 1 && ($tcRep['from'] ?? '') === 'en_GB' && ($tcRep['to'] ?? '') === 'de_DE' && ($tcRep['findingCount'] ?? 0) >= 1);
exec("{$php} {$lib} translation-coverage " . escapeshellarg($r3Yml) . ' --from en_GB 2>&1', $tcBad, $tcBadCode);
check('CLI translation-coverage: --to missing → usage, exit 2', $tcBadCode === 2 && str_contains(implode(' ', $tcBad), '--from <locale> --to <locale>'));
exec("{$php} {$lib} 2>&1", $usageOut, $usageCode);
$usage = implode(' ', $usageOut);
check('CLI: no arguments still prints usage, now listing every new subcommand', $usageCode === 2
    && count(array_filter(['import-order', 'store-coverage', 'locale-coverage', 'translation-coverage', 'duplicate-keys', 'cms-block-store', 'attribute-glossary', 'bundle-stock', 'tree-scope', 'demo-needs'], fn ($s) => str_contains($usage, $s))) === 10);

// --- demo-needs: does the data support the demo? ---
$sc = $tmp . '/data/import/sc';
foreach (['catalog', 'cms', 'shared', 'local'] as $sub) {
    @mkdir($sc . '/' . $sub, 0777, true);
}
file_put_contents($sc . '/catalog/product_abstract.csv', "abstract_sku,name.en_GB,attribute_key_1,value_1,attribute_key_2,value_2\nPROD-1,Product A,colour,black,attr-a,yes\nPROD-2,Product A green,colour,green,attr-a,yes\nPROD-3,Product B,colour,black,attr-a,no\nDEAD-1,Out-of-stock item,colour,navy,attr-a,yes\n");
file_put_contents($sc . '/catalog/product_concrete.csv', "concrete_sku,abstract_sku,name.en_GB\nPROD-1-S,PROD-1,S\nPROD-1-M,PROD-1,M\nPROD-2-S,PROD-2,S\nPROD-3-42,PROD-3,42\nDEAD-1-S,DEAD-1,S\n");
file_put_contents($sc . '/catalog/product_stock.csv', "concrete_sku,name,quantity,is_never_out_of_stock\nPROD-1-S,W1,4,0\nPROD-1-M,W1,0,0\nPROD-2-S,W1,3,0\nPROD-3-42,W1,0,1\nDEAD-1-S,W1,0,0\n");
file_put_contents($sc . '/catalog/category.csv', "category_key,parent_category_key,name.en_GB\ncategory-a,root,Category A\n");
file_put_contents($sc . '/catalog/product_attribute_key.csv', "attribute_key,is_super\ncolour,1\nattr-a,0\n");
file_put_contents($sc . '/cms/cms_block.csv', "block_key,block_name,active,placeholder.content.en_US\nblck-hero,Hero,1,Example headline\nblck-off,Off,0,Hidden panel\n");
file_put_contents($sc . '/shared/customer.csv', "customer_reference,email,first_name\nDE--1,buyer@example.com,Sonia\n");
$scYml = $sc . '/local/full_SC.yml';
file_put_contents($scYml, "version: 0\nactions:\n"
    . "  - data_entity: product-abstract\n    source: data/import/sc/catalog/product_abstract.csv\n"
    . "  - data_entity: product-concrete\n    source: data/import/sc/catalog/product_concrete.csv\n"
    . "  - data_entity: product-stock\n    source: data/import/sc/catalog/product_stock.csv\n"
    . "  - data_entity: category\n    source: data/import/sc/catalog/category.csv\n"
    . "  - data_entity: product-attribute-key\n    source: data/import/sc/catalog/product_attribute_key.csv\n"
    . "  - data_entity: cms-block\n    source: data/import/sc/cms/cms_block.csv\n"
    . "  - data_entity: customer\n    source: data/import/sc/shared/customer.csv\n");

$scFile = $tmp . '/demo-prep.md';
file_put_contents($scFile, "# Demo needs\n\n## S1 — Seasonal look\nstory: A site manager buys a complete bundle.\npersona: buyer@example.com\nproducts: PROD-1, PROD-2\ncategories: category-a\nfacets: colour\nblocks: blck-hero\nwording: \"Example headline\"\n");
file_put_contents($tmp . '/demo-prep-alt.md', "## S9 — Alt vocabulary\nactor: buyer@example.com\nskus: PROD-1\nattributes: colour\nstrings: \"Example headline\"\n");
$alt = validate_parse_needs($tmp . '/demo-prep-alt.md');
check('demo-needs parse: actor/skus/attributes/strings are the same fields', $alt['S9']['persona'] === ['buyer@example.com'] && $alt['S9']['products'] === ['PROD-1'] && $alt['S9']['facets'] === ['colour'] && $alt['S9']['wording'] === ['Example headline']);
$parsed = validate_parse_needs($scFile);
check('demo-needs parse: one section, keys collected', count($parsed) === 1 && $parsed['S1']['products'] === ['PROD-1', 'PROD-2'] && $parsed['S1']['wording'] === ['Example headline'] && $parsed['S1']['title'] === 'Seasonal look');
$res = validate_demo_needs($scFile, [$scYml], $tmp);
check('demo-needs: a satisfied beat produces no finding', $res['findings'] === []);

file_put_contents($scFile, "## S2 — Gaps\npersona: nobody@example.com\nproducts: DEAD-1, GHOST-1\ncategories: category-c\nfacets: attr-a, spec_class\nblocks: blck-off, blck-ghost\nwording: \"<campaign headline>\"\n");
$res2 = validate_demo_needs($scFile, [$scYml], $tmp);
$g2 = array_count_values(array_column($res2['findings'], 'group'));
check('demo-needs: a product no row carries → productMissing', ($g2['productMissing'] ?? 0) === 1);
check('demo-needs: every variant out of stock → productOutOfStock', ($g2['productOutOfStock'] ?? 0) === 1);
check('demo-needs: a category that does not exist → categoryMissing', ($g2['categoryMissing'] ?? 0) === 1);
check('demo-needs: a facet with no attribute key → facetMissing', ($g2['facetMissing'] ?? 0) === 1);
check('demo-needs: a facet whose own products carry one value → facetDoesNotNarrow', ($g2['facetDoesNotNarrow'] ?? 0) === 1);
check('demo-needs: an inactive block → blockInactive, a missing one → blockMissing', ($g2['blockInactive'] ?? 0) === 1 && ($g2['blockMissing'] ?? 0) === 1);
check('demo-needs: a persona with no customer row → personaMissing', ($g2['personaMissing'] ?? 0) === 1);
check('demo-needs: wording quoted in the brief but paraphrased in content → wordingMissing', ($g2['wordingMissing'] ?? 0) === 1);

exec("{$php} {$lib} demo-needs " . escapeshellarg($scFile) . ' ' . escapeshellarg($scYml) . ' --base ' . escapeshellarg($tmp) . ' 2>&1', $scOut, $scCode);
$scRep = json_decode(implode("\n", $scOut), true);
check('CLI demo-needs: gating exit 2 and names the needs file', $scCode === 2 && ($scRep['check'] ?? '') === 'demo-needs' && ($scRep['beats'] ?? []) === ['S2']);
exec("{$php} {$lib} demo-needs " . escapeshellarg($tmp . '/nope.md') . ' ' . escapeshellarg($scYml) . ' 2>&1', $scBad, $scBadCode);
check('CLI demo-needs: a missing needs file → usage, exit 2', $scBadCode === 2);

// demo-needs: prose values in the key lines are skipped, not a finding
file_put_contents($tmp . '/demo-prep-prose.md', "## S3 — Prose\nproducts: folding table (kit 109,99 € / 129,99 zł), PROD-1\ncategories: [category-a]   # the main tree\nfacets: colour (black, green), size\npersona: Sonia (buyer@example.com)\n");
$prose = validate_parse_needs($tmp . '/demo-prep-prose.md');
check('demo-needs parse: commas inside parentheses / between digits do not split; parenthesised text dropped', $prose['S3']['products'] === ['PROD-1'] && $prose['S3']['facets'] === ['colour', 'size']);
check('demo-needs parse: a prose value is recorded as skipped (not an identifier)', count($prose['S3']['skipped']) === 1 && $prose['S3']['skipped'][0]['value'] === 'folding table' && $prose['S3']['skipped'][0]['key'] === 'products');
check('demo-needs parse: outer [ ] and a trailing # comment are dropped; persona keeps the address inside prose', $prose['S3']['categories'] === ['category-a'] && $prose['S3']['persona'] === ['buyer@example.com']);
$resProse = validate_demo_needs($tmp . '/demo-prep-prose.md', [$scYml], $tmp);
check('demo-needs: prose produces no productMissing, and is reported under skipped', array_filter($resProse['findings'], fn ($f) => $f['group'] === 'productMissing') === [] && count($resProse['skipped']) === 1 && $resProse['skipped'][0]['beat'] === 'S3');

// demo-needs: shipment / payment method names are checkout wording — shipment.csv carries them verbatim
file_put_contents($sc . '/shared/shipment.csv', "shipment_method_key,name,carrier,taxSetName\nsc-standard,Carrier Standard,Carrier,Shipment Taxes\n");
file_put_contents($sc . '/shared/payment_method.csv', "payment_method_key,payment_method_name,payment_provider_key,payment_provider_name,is_active\nscInvoice,Pay by invoice,Dummy,Dummy,1\n");
file_put_contents($scYml, file_get_contents($scYml) . "  - data_entity: shipment\n    source: data/import/sc/shared/shipment.csv\n  - data_entity: payment-method\n    source: data/import/sc/shared/payment_method.csv\n");
file_put_contents($tmp . '/demo-prep-ship.md', "## S4 — Checkout\nwording: \"Carrier Standard\", \"Pay by invoice\", \"Overnight Express\"\n");
$resShip = validate_demo_needs($tmp . '/demo-prep-ship.md', [$scYml], $tmp);
$shipMissing = array_column(array_filter($resShip['findings'], fn ($f) => $f['group'] === 'wordingMissing'), 'subject');
check('demo-needs: a shipment method name / payment method name in the brief is found in shipment.csv / payment_method.csv', array_values($shipMissing) === ['Overnight Express']);

// recursive: $tmp now contains a subdir (sub/) from the absent directory-recursion tests
// --- CLI: --help / --help <check> ---
$helpRun = static function (string $args) use ($php, $lib): array {
    $out = [];
    $code = 0;
    exec("{$php} {$lib} {$args} 2>&1", $out, $code);

    return [implode("\n", $out), $code];
};
[$helpAll, $helpAllCode] = $helpRun('--help');
check('CLI --help: exit 0, lists the checks, the output format and points to --help <check>', $helpAllCode === 0 && str_contains($helpAll, 'usage: validate.php') && str_contains($helpAll, 'findingCount') && str_contains($helpAll, '--help <check>'));
[$helpGate, $helpGateCode] = $helpRun('--help gate');
check('CLI --help gate: exit 0, full explanation incl. --save instead of a redirect', $helpGateCode === 0 && str_contains($helpGate, 'the close-out command') && str_contains($helpGate, 'never') && str_contains($helpGate, '--save'));
[$helpGateAfter, $helpGateAfterCode] = $helpRun('gate --help');
[$helpRefsAfter, $helpRefsAfterCode] = $helpRun('refs a.csv --column x --help');
check('CLI <check> --help: same text as --help <check>, does not run the check', $helpGateAfterCode === 0 && $helpGateAfter === $helpGate && $helpRefsAfterCode === 0 && str_contains($helpRefsAfter, '--ref-file store.csv --ref-column name'));
[$helpRefs] = $helpRun('--help refs');
check('CLI --help refs: carries the worked example', str_contains($helpRefs, '--ref-file store.csv --ref-column name'));
[$helpBundle, $helpBundleCode] = $helpRun('--help bundle-stock');
check('CLI --help <check without long text>: prints its usage line', $helpBundleCode === 0 && str_starts_with($helpBundle, 'bundle-stock '));
preg_match('/<([a-z|-]+)>/', validate_usage_lines()[0], $m);
$undocumented = [];
foreach (explode('|', $m[1] ?? '') as $name) {
    [, $code] = $helpRun('--help ' . $name);
    if ($code !== 0) {
        $undocumented[] = $name;
    }
}
check('CLI --help: every check in the usage list has help', ($m[1] ?? '') !== '' && $undocumented === []);
[$helpBad, $helpBadCode] = $helpRun('--help zzz');
check('CLI --help <unknown>: exit 2 with a JSON error', $helpBadCode === 2 && str_contains((string) (json_decode($helpBad, true)['errors'][0] ?? ''), "unknown check 'zzz'"));

// --- boot-log: the verdict of a `script`-written boot or reset log (fixtures hold real control sequences) ---
$bootFixtures = __DIR__ . '/fixtures/boot-log';
$cleaned = validate_clean_log("\e[1A\e[0G\e[?25l[+] Building 1.0s (1/9)\r\n => [cli 1/8] FROM x 0.0s\r\n => ERROR [cli 2/8] RUN y\r\nWaiting [1/3]\rWaiting [2/3]\r\nport \e[1mis already\e[22m allocated\r\nsame\r\nsame\r\n");
$cleanedTexts = array_column($cleaned, 'text');
check('clean log: BuildKit frames dropped, `=> ERROR` kept', !in_array('[+] Building 1.0s (1/9)', $cleanedTexts, true) && !in_array(' => [cli 1/8] FROM x 0.0s', $cleanedTexts, true) && in_array(' => ERROR [cli 2/8] RUN y', $cleanedTexts, true));
check('clean log: \r rewrites split, both kept on their physical line', in_array('Waiting [1/3]', $cleanedTexts, true) && in_array('Waiting [2/3]', $cleanedTexts, true) && $cleaned[array_search('Waiting [2/3]', $cleanedTexts, true)]['line'] === 4);
check('clean log: a phrase split by ANSI sequences reads whole', in_array('port is already allocated', $cleanedTexts, true));
check('clean log: consecutive repeats collapsed', count(array_keys($cleanedTexts, 'same', true)) === 1);
foreach (glob($bootFixtures . '/*.log') ?: [] as $fixtureLog) {
    check('boot-log fixture ' . basename($fixtureLog) . ' holds control sequences', basename($fixtureLog) === 'empty.log' || (str_contains((string) file_get_contents($fixtureLog), "\e[") && str_contains((string) file_get_contents($fixtureLog), "\r")));
}
$green = validate_boot_log($bootFixtures . '/green.log', false);
check('boot-log green: Successful + demo data ran → green, no finding', $green['verdict'] === 'green' && $green['demodata'] === 'ran' && $green['importStatus'] === 'Successful' && $green['findings'] === []);
$failed = validate_boot_log($bootFixtures . '/import-failed.log', false);
$failedSignatures = array_column($failed['findings'], 'signature');
check('boot-log import failure: project failure, Overall Failed through the colour codes', $failed['verdict'] === 'project failure' && $failed['importStatus'] === 'Failed' && in_array('Overall Import status: Failed', $failedSignatures, true));
check('boot-log import failure: importer Failed, Product with SKU and Aborted each found once per line', in_array('Import status: Failed', $failedSignatures, true) && in_array('Product with SKU … not found', $failedSignatures, true) && in_array('Aborted', $failedSignatures, true) && count($failed['findings']) === 4);
$rawFailed = explode("\n", (string) file_get_contents($bootFixtures . '/import-failed.log'));
$overall = array_values(array_filter($failed['findings'], static fn (array $f): bool => $f['signature'] === 'Overall Import status: Failed'))[0];
check('boot-log: the line number points into the raw log', str_contains($rawFailed[$overall['line'] - 1], 'Overall Import status:'));
$loaded = validate_boot_log($bootFixtures . '/loaded.log', false);
check('boot-log [LOADED]: demo data skipped → project failure (re-initialize)', $loaded['verdict'] === 'project failure' && $loaded['demodata'] === 'skipped ([LOADED])' && str_contains($loaded['reason'], 'clean-data'));
check('boot-log [LOADED] with --demodata-loaded and a finished install → green', validate_boot_log($bootFixtures . '/loaded.log', true)['verdict'] === 'green');
$envLimit = validate_boot_log($bootFixtures . '/env-limit.log', false);
check('boot-log port allocated (split by ANSI): environment limit, decides over Aborted', $envLimit['verdict'] === 'environment limit' && str_contains($envLimit['reason'], 'port is already allocated'));
$timeout = validate_boot_log($bootFixtures . '/timeout.log', false);
check('boot-log timeout signature: project failure before the demo data section', $timeout['verdict'] === 'project failure' && $timeout['demodata'] === 'not reached' && in_array('timeout (exceeded the timeout / In Process.php)', array_column($timeout['findings'], 'signature'), true));
$incomplete = validate_boot_log($bootFixtures . '/incomplete.log', false);
$incompleteLines = validate_clean_log((string) file_get_contents($bootFixtures . '/incomplete.log'));
check('boot-log import without an Overall status: incomplete, with the last cleaned lines', $incomplete['verdict'] === 'incomplete' && $incomplete['tail'] !== [] && count($incomplete['tail']) <= 15 && end($incomplete['tail'])['line'] === end($incompleteLines)['line']);
check('boot-log: a verdict other than incomplete has no tail', $green['tail'] === [] && $failed['tail'] === []);
$compact = validate_boot_log($bootFixtures . '/compact.log', false);
check('boot-log compact format (no importer lines): the finished import command and install → green', $compact['verdict'] === 'green' && $compact['demodata'] === 'ran' && $compact['importStatus'] === null && str_contains($compact['reason'], 'compact'));
$empty = validate_boot_log($bootFixtures . '/empty.log', false);
check('boot-log empty log (control sequences only): environment limit', $empty['verdict'] === 'environment limit' && $empty['lines'] === 0);
$bootCli = static function (string $args): array {
    $out = [];
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(SCRIPT_DIR . '/validate.php') . ' ' . $args . ' 2>&1', $out, $code);

    return [json_decode(implode("\n", $out), true), $code, implode("\n", $out)];
};
[$bootJson, $bootCode] = $bootCli('boot-log ' . escapeshellarg($bootFixtures . '/import-failed.log') . ' --limit 2');
check('CLI boot-log: exit 2, verdict + reason, findings capped by --limit, findingCount is the total', $bootCode === 2 && ($bootJson['verdict'] ?? '') === 'project failure' && count($bootJson['findings'] ?? []) === 2 && ($bootJson['findingCount'] ?? 0) === 4);
check('CLI boot-log: the matching pitfalls.md entries are printed', ($bootJson['pitfallCount'] ?? 0) >= 1 && str_contains((string) ($bootJson['pitfalls'][0]['text'] ?? ''), '**'));
[$bootGreen, $bootGreenCode] = $bootCli('boot-log ' . escapeshellarg($bootFixtures . '/green.log'));
check('CLI boot-log green: exit 0, status ok', $bootGreenCode === 0 && ($bootGreen['status'] ?? '') === 'ok' && ($bootGreen['verdict'] ?? '') === 'green');
[$bootMissing, $bootMissingCode] = $bootCli('boot-log ' . escapeshellarg($tmp . '/no-such.log'));
check('CLI boot-log missing log: exit 2 with an error', $bootMissingCode === 2 && str_contains((string) ($bootMissing['errors'][0] ?? ''), 'cannot read'));
[, $bootHelpCode, $bootHelp] = $bootCli('--help boot-log');
check('CLI --help boot-log: exit 0, names the four verdicts', $bootHelpCode === 0 && str_contains($bootHelp, '`green`') && str_contains($bootHelp, '`project failure`') && str_contains($bootHelp, '`environment limit`') && str_contains($bootHelp, '`incomplete` (exit 2)'));
$bootComposer = $tmp . '/composer-conflict.log';
file_put_contents($bootComposer, "Building\n" . implode("\n", array_map(static fn (int $i): string => "step {$i}", range(1, 20))) . "\nYour requirements could not be resolved to an installable set of packages.\n  Problem 1\n");
[$bootComposerJson, $bootComposerCode] = $bootCli('boot-log ' . escapeshellarg($bootComposer));
check('CLI boot-log: a log that ends before the demo data section → incomplete, exit 2, the last 15 lines', $bootComposerCode === 2 && ($bootComposerJson['verdict'] ?? '') === 'incomplete' && count($bootComposerJson['tail'] ?? []) === 15 && ($bootComposerJson['tail'][14]['text'] ?? '') === 'Problem 1' && ($bootComposerJson['tail'][13]['line'] ?? 0) === 22);
$bootSuccessThenExit = $tmp . '/success-then-exit.log';
file_put_contents($bootSuccessThenExit, "Section demodata\nOverall Import status: Successful\nERROR: the post-install step broke\nexit code 1\n");
$successThenExit = validate_boot_log($bootSuccessThenExit, false);
check('boot-log success line, then an error, then exit code 1: project failure', $successThenExit['verdict'] === 'project failure' && in_array('non-zero exit code', array_column($successThenExit['findings'], 'signature'), true));
$bootParseError = $tmp . '/parse-error.log';
file_put_contents($bootParseError, "Section demodata\nOverall Import status: Successful\nPHP Parse error: syntax error, unexpected token \"}\" in /data/src/Pyz/Zed/Foo.php on line 3\n");
check('boot-log PHP parse error after a success line: project failure', validate_boot_log($bootParseError, false)['verdict'] === 'project failure');
$bootExitZero = $tmp . '/exit-zero.log';
file_put_contents($bootExitZero, "Section demodata\nOverall Import status: Successful\nexit code 0\nexit code: 0\n");
check('boot-log exit code 0 is no failure: green', validate_boot_log($bootExitZero, false)['verdict'] === 'green');
$bootExit137 = $tmp . '/exit-137.log';
file_put_contents($bootExit137, "Section demodata\nexit code 137\n");
check('boot-log exit code 137 stays an environment limit (OOM)', validate_boot_log($bootExit137, false)['verdict'] === 'environment limit');
file_put_contents($bootExit137, "Section demodata\nexit code: 137\n");
check('boot-log `exit code: 137` (with a colon) is an environment limit (OOM)', validate_boot_log($bootExit137, false)['verdict'] === 'environment limit');
[$bootBogus, $bootBogusCode] = $bootCli('boot-log ' . escapeshellarg($bootFixtures . '/green.log') . ' --bogus');
check('CLI boot-log unknown option --bogus: exit 2, usage error', $bootBogusCode === 2 && ($bootBogus['verdict'] ?? null) === null && str_contains((string) ($bootBogus['errors'][0] ?? ''), 'unknown option --bogus'));
[$uniqueBogus, $uniqueBogusCode] = $bootCli('unique ' . escapeshellarg($bootFixtures . '/green.log') . ' --column a --bogus x');
check('CLI unknown option in another check (unique): exit 2, usage error', $uniqueBogusCode === 2 && str_contains((string) ($uniqueBogus['errors'][0] ?? ''), 'unknown option --bogus'));


// --- predictability batch 3: translate-content, match-reference-design and import-tools checks ---
$b3 = $tmp . '/b3';
@mkdir($b3, 0777, true);
$w = static function (string $rel, string $body) use ($b3): string {
    @mkdir(dirname($b3 . '/' . $rel), 0777, true);
    file_put_contents($b3 . '/' . $rel, $body);

    return $b3 . '/' . $rel;
};
$cli = static function (string $args) use ($b3): array {
    $out = [];
    exec('cd ' . escapeshellarg($b3) . ' && ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(SCRIPT_DIR . '/validate.php') . ' ' . $args . ' 2>&1', $out, $code);

    return [json_decode(implode("\n", $out), true), $code, implode("\n", $out)];
};

// translation-targets
$w('t/product_management_attribute.csv', "key,values,key_translation.en_US,key_translation.pl_PL,value_translations.pl_PL,css_class.pl_PL,gizmo.pl_PL\ncolor,\"a,b\",Color,Color,\"a,b\",x,y\n");
$w('t/product_abstract.csv', "abstract_sku,name.pl_PL,attribute_key_1.pl_PL,url.pl_PL\n1,N,material,/pl/x\n");
[$tt, $ttc] = $cli('translation-targets --locale pl_PL t');
$ttCols = static fn (array $rows): array => array_map(static fn (array $r): string => basename($r['file']) . ':' . $r['column'], $rows);
check('translation-targets: key_translation and value_translations are translate', in_array('product_management_attribute.csv:key_translation.pl_PL', $ttCols($tt['translate']), true) && in_array('product_management_attribute.csv:value_translations.pl_PL', $ttCols($tt['translate']), true));
check('translation-targets: attribute_key_N, url, unsuffixed key/values and css_class are never', in_array('product_abstract.csv:attribute_key_1.pl_PL', $ttCols($tt['never']), true) && in_array('product_abstract.csv:url.pl_PL', $ttCols($tt['never']), true) && in_array('product_management_attribute.csv:key', $ttCols($tt['never']), true) && in_array('product_management_attribute.csv:values', $ttCols($tt['never']), true) && in_array('product_management_attribute.csv:css_class.pl_PL', $ttCols($tt['never']), true));
check('translation-targets: an unknown column is a finding, exit 1', $ttc === 1 && $ttCols($tt['findings']) === ['product_management_attribute.csv:gizmo.pl_PL']);
[, $ttc2] = $cli('translation-targets --locale pl_PL t/product_abstract.csv');
check('translation-targets: no unknown column → exit 0', $ttc2 === 0);
[, $ttc3] = $cli('translation-targets t');
check('translation-targets: no --locale → exit 2', $ttc3 === 2);

// locale-paths
$w('p/glossary.nb_NO.csv', "key,translation,locale\npage.terms.url,/nb/gtc,nb_NO\npage.imprint.url,/en/imprint,nb_NO\ncheckout.success.to_orders.url,/nb/customer/order,nb_NO\nlogo.url,/assets/x.png,nb_NO\nart,///// banner,nb_NO\nword,Hello there,nb_NO\n");
$w('p/navigation_node.csv', "node_key,title.nb_NO,url.nb_NO\na,A,/nb/a\nb,B,/en/b\nc,C,\nd,D,https://example.com/x\n");
[$lp, $lpc] = $cli('locale-paths --locale nb_NO p');
check('locale-paths: wrong prefixes found, /assets/, ASCII art, prose, external and empty exempt', $lpc === 2 && $lp['findingCount'] === 2 && array_column($lp['findings'], 'value') === ['/en/imprint', '/en/b']);
$w('p2/navigation_node.csv', "node_key,title.nb_NO,url.nb_NO\na,A,/nb/a\n");
[, $lpOk] = $cli('locale-paths --locale nb_NO p2');
check('locale-paths: all prefixed → exit 0', $lpOk === 0);
$w('r/locale_store.csv', "locale_name,store_name\nnb_NO,NO\n");
$w('r/cms_page.csv', "name.nb_NO,url.nb_NO\nTerms,/nb/gtc\n");
$w('r/glossary.nb_NO.csv', "key,translation,locale\npage.terms.url,/nb/gtc,nb_NO\npage.imprint.url,/nb/imprint,nb_NO\ncheckout.success.to_orders.url,/nb/customer/order,nb_NO\n");
[$lr, $lrc] = $cli('locale-paths --locale nb_NO --referents --store NO r');
check('locale-paths --referents: a page.* path without a cms_page row is a finding, other routes are listed for hand check', $lrc === 1 && array_column($lr['findings'], 'where') === ['page.imprint.url'] && array_column($lr['manualRoutes'], 'where') === ['checkout.success.to_orders.url']);
[$lr2, $lrc2] = $cli('locale-paths --locale it_IT --referents r');
check('locale-paths --referents: a locale not in locale_store is a finding', $lrc2 === 1 && $lr2['findings'][0]['value'] === 'it_IT');
$w('r2/locale_store.csv', "locale_name,store_name\nnb_NO,NO\n");
$w('r2/glossary.nb_NO.csv', "key,translation,locale\npage.terms.url,/nb/gtc,nb_NO\n");
$w('r2/cms_page.csv', "name.nb_NO,url.nb_NO\nTerms,/nb/gtc\n");
[, $lrOk] = $cli('locale-paths --locale nb_NO --referents --store NO r2');
check('locale-paths --referents: served locale and existing page → exit 0', $lrOk === 0);

// translation-done
$w('d/glossary.en_US.csv', "key,translation,locale\nk1,Sign in,en_US\nk2,Brand,en_US\nk3,Shop now,en_US\npage.terms.url,/en/gtc,en_US\n");
$w('d/glossary.it_IT.csv', "key,translation,locale\nk1,Accedi,it_IT\nk2,Brand,it_IT\nk3,Shop now,it_IT\npage.terms.url,/it/gtc,it_IT\n");
$w('d/navigation_node.csv', "node_key,title.en_US,url.en_US,title.it_IT,url.it_IT\nn,Home,/en/home,Casa,/it/casa\n");
$w('d/content_banner.csv', "key,title.en_US,subtitle.en_US,click_url.en_US,image_url.en_US,alt_text.en_US,title.it_IT,subtitle.it_IT,click_url.it_IT,image_url.it_IT,alt_text.it_IT\nb,Big sale,Now,/en/s,/a.png,Sale,Grande,Ora,/it/s,/a.png,Saldi\n");
$w('d/cms_page.csv', "name.en_US,url.en_US,name.it_IT,url.it_IT\nTerms,/en/gtc,Termini,/it/gtc\n");
$w('d/preserve.txt', "k2\nk3\n");
[$td, $tdc] = $cli('translation-done --locale it_IT --from en_US --preserve d/preserve.txt d');
check('translation-done: all four files done, preserve-list entries excepted → exit 0', $tdc === 0 && $td['findingCount'] === 0);
[$td2, $td2c] = $cli('translation-done --locale it_IT --from en_US d');
check('translation-done: identical glossary values are findings without the preserve list', $td2c === 2 && array_column($td2['findings'], 'where') === ['k2', 'k3']);
$w('d2/glossary.en_US.csv', "key,translation,locale\nk1,Sign in,en_US\n");
$w('d2/glossary.it_IT.csv', "key,translation,locale\nk1,Sign in,it_IT\n");
$w('d2/navigation_node.csv', "node_key,title.en_US,url.en_US,title.it_IT,url.it_IT\nn,Home,/en/home,Home,/en/home\n");
$w('d2/content_banner.csv', "key,title.en_US,subtitle.en_US,click_url.en_US,image_url.en_US,alt_text.en_US,title.it_IT,subtitle.it_IT,click_url.it_IT,image_url.it_IT,alt_text.it_IT\nb,Big sale,Now,/en/s,/a.png,Sale,Grande,Ora,,/a.png,Saldi\n");
[$td3, $td3c] = $cli('translation-done --locale it_IT d2');
$tdProblems = array_map(static fn (array $f): string => $f['problem'], $td3['findings'] ?? []);
check('translation-done: English left in glossary/navigation, empty banner URL, missing cms_page → exit 2', $td3c === 2 && in_array('identical to en_US', $tdProblems, true) && in_array('empty', $tdProblems, true) && in_array('not among the sources', $tdProblems, true));

// banner-locale-set
$w('bn/content_banner.csv', "key,title.it_IT,subtitle.it_IT,click_url.it_IT,image_url.it_IT,alt_text.it_IT\nok,T,S,/it/x,/i.png,A\nnone,,,,,\npartial,,,/it/x,,\n");
[$bn, $bnc] = $cli('banner-locale-set bn');
check('banner-locale-set: a partial locale set is a finding (all-filled and all-empty rows pass), exit 2', $bnc === 2 && $bn['findingCount'] === 1 && $bn['findings'][0]['row'] === 4 && $bn['findings'][0]['empty'] === 'title,subtitle,image_url,alt_text');
$w('bn2/content_banner.csv', "key,title.it_IT,subtitle.it_IT,click_url.it_IT,image_url.it_IT,alt_text.it_IT\nok,T,S,/it/x,/i.png,A\n");
[, $bnOk] = $cli('banner-locale-set bn2');
check('banner-locale-set: complete → exit 0', $bnOk === 0);

// importer-hazard and parent-refs (the git probe is replaced)
$base = $b3 . '/h';
@mkdir($base . '/data/import/local', 0777, true);
$w('h/data/import/cms_block.csv', "block_key,block_name,template_path,active\nb1,One,@Cms/new.twig,1\nb2,Two,@Cms/a.twig,1\n");
$w('h/data/import/cms_slot_block.csv', "template_path,slot_key,block_key,position\n@T/a.twig,slot-b,b1,1\n@T/a.twig,slot-a,b3,1\n");
$headBlock = "block_key,block_name,template_path,active\nb1,One,@Cms/old.twig,1\nb2,Two,@Cms/a.twig,1\nb9,Gone,@Cms/a.twig,1\n";
$headSlot = "template_path,slot_key,block_key,position\n@T/a.twig,slot-a,b1,1\n@T/a.twig,slot-a,b3,1\n";
$show = static fn (string $rel): ?string => match ($rel) {
    'data/import/cms_block.csv' => $headBlock,
    'data/import/cms_slot_block.csv' => $headSlot,
    default => null,
};
$srcs = [['entity' => 'cms-block', 'file' => $base . '/data/import/cms_block.csv'], ['entity' => 'cms-slot-block', 'file' => $base . '/data/import/cms_slot_block.csv']];
$hz = validate_importer_hazard($srcs, $base, $show);
$hzText = implode(' | ', array_map(static fn (array $f): string => $f['key'] . ': ' . $f['hazard'], $hz));
check('importer-hazard: changed template on an existing key, deleted row and cross-slot move are found', count($hz) === 3 && str_contains($hzText, 'b1: template_path changed') && str_contains($hzText, 'b9: row deleted') && str_contains($hzText, 'b1: block moved from @T/a.twig|slot-a to @T/a.twig|slot-b'));
check('importer-hazard: an unchanged file and a file not at the ref are clean', validate_importer_hazard($srcs, $base, static fn (string $rel): ?string => $rel === 'data/import/cms_block.csv' ? file_get_contents($base . '/' . $rel) : null) === []);
$w('h/data/import/local/full.yml', "data_import:\n  version: 1\n  actions:\n    - data_entity: cms-block\n      source: data/import/cms_block.csv\n    - data_entity: cms-slot-block\n      source: data/import/cms_slot_block.csv\n");
file_put_contents($base . '/data/import/cms_block.csv', "block_key,block_name,template_path,active\nb1,One,@Cms/old.twig,1\n");
exec('cd ' . escapeshellarg($base) . ' && git init -q . && git add -A && git -c user.email=t@t -c user.name=t commit -q -m a', $gitOut, $gitCode);
[$ih, $ihc] = $cli('importer-hazard h/data/import/local/full.yml --base h');
check('CLI importer-hazard: the working tree equals HEAD → exit 0', $ihc === 0 && ($ih['ref'] ?? '') === 'HEAD');
file_put_contents($base . '/data/import/cms_block.csv', "block_key,block_name,template_path,active\nb1,One,@Cms/other.twig,1\n");
[$ih2, $ih2c] = $cli('importer-hazard h/data/import/local/full.yml --base h');
check('CLI importer-hazard: a changed template against git HEAD → exit 1', $ih2c === 1 && $ih2['findingCount'] === 1);
// the project is a subfolder of the git repository
$w('hs/proj/data/import/local/full.yml', "data_import:\n  version: 1\n  actions:\n    - data_entity: cms-block\n      source: data/import/cms_block.csv\n");
$w('hs/proj/data/import/cms_block.csv', "block_key,block_name,template_path,active\nb1,One,@Cms/old.twig,1\n");
exec('cd ' . escapeshellarg($b3 . '/hs') . ' && git init -q . && git add -A && git -c user.email=t@t -c user.name=t commit -q -m a');
$w('hs/proj/data/import/cms_block.csv', "block_key,block_name,template_path,active\nb1,One,@Cms/other.twig,1\n");
[$ihs, $ihsc] = $cli('importer-hazard hs/proj/data/import/local/full.yml --base hs/proj');
check('CLI importer-hazard: a project below the repository top → the changed template is found (exit 1)', $ihsc === 1 && ($ihs['findingCount'] ?? 0) === 1);

$w('pr/labels.csv', "name,is_active\nNew,1\nSale,1\n");
$w('pr/label_store.csv', "name,store_name\nNew,DE\nOld,DE\n");
$w('pr/stock.csv', "name\nWarehouse1\n");
$w('pr/stock_address.csv', "warehouse_name,city\nWarehouse1,Berlin\nWarehouse2,Paris\n");
$entries = [
    ['data_entity' => 'product-label', 'file' => $b3 . '/pr/labels.csv', 'exists' => true],
    ['data_entity' => 'product-label-store', 'file' => $b3 . '/pr/label_store.csv', 'exists' => true],
    ['data_entity' => 'stock', 'file' => $b3 . '/pr/stock.csv', 'exists' => true],
    ['data_entity' => 'stock-address', 'file' => $b3 . '/pr/stock_address.csv', 'exists' => true],
];
$prShow = static fn (string $rel): ?string => match (basename($rel)) {
    'labels.csv' => "name,is_active\nNew,1\nOld,1\n",
    'stock.csv' => "name\nWarehouse1\n",
    default => (string) @file_get_contents($b3 . '/' . $rel),
};
$pr = validate_parent_refs($entries, $b3, $prShow, false);
check('parent-refs: a replaced parent is checked and its orphan found, an unchanged parent is skipped', array_column($pr['findings'], 'value') === ['Old'] && count($pr['checked']) === 1 && str_contains(implode(' ', $pr['skipped']), 'parent and child unchanged'));
$prAll = validate_parent_refs($entries, $b3, $prShow, true);
check('parent-refs --all: every relation in the manifest is checked', array_column($prAll['findings'], 'value') === ['Old', 'Warehouse2']);
check('parent-refs: children that all resolve → no finding', validate_parent_refs([$entries[2], $entries[2]], $b3, static fn (string $r): ?string => null, true)['findings'] === []);

// business-screens
$guarded = "{% if isCompanyUser %}\n  {% widget 'QuoteRequestCreateWidget' %}\n{% endif %}\n{% if can('SeeCompanyMenuPermissionPlugin') %}<a href=\"{{ url('quote-request') }}\">q</a>{% endif %}\n";
check('business-screens: guarded includes are clean', validate_business_screens($guarded, 'a.twig') === []);
$open = "<div>\n{% widget 'MenuItemCompanyWidget' %}\n{% if isCompanyUser %}{% widget 'QuoteApprovalWidget' %}{% else %}{{ url('quick-order') }}{% endif %}\n{% if not isCompanyUser %}{{ url('quote-request') }}{% endif %}\n</div>\n";
$bsf = validate_business_screens($open, 'b.twig');
check('business-screens: an unguarded include, a token in the else branch and a negated guard are found', array_map(static fn (array $f): string => $f['line'] . ':' . $f['token'], $bsf) === ['2:MenuItemCompanyWidget', "3:url('quick-order')", "4:url('quote-request')"]);
@mkdir($b3 . '/s/src/Pyz/Yves/Shop', 0777, true);
@mkdir($b3 . '/s/src/Pyz/Zed/Customer', 0777, true);
file_put_contents($b3 . '/s/src/Pyz/Yves/Shop/header.twig', $open);
file_put_contents($b3 . '/s/src/Pyz/Zed/Customer/CustomerDependencyProvider.php', '<?php return [new CustomerTransferCompanyUserExpanderPlugin()];');
[$bs, $bsc] = $cli('business-screens --base s');
check('CLI business-screens: unguarded includes → exit 1, expander registered', $bsc === 1 && $bs['findingCount'] === 3 && $bs['expanderRegistered'] === true);
file_put_contents($b3 . '/s/src/Pyz/Yves/Shop/header.twig', $guarded);
unlink($b3 . '/s/src/Pyz/Zed/Customer/CustomerDependencyProvider.php');
[$bs2, $bs2c] = $cli('business-screens --base s');
check('CLI business-screens: guarded Twig but no expander → exit 1 naming the plugin', $bs2c === 1 && str_contains($bs2['findings'][0]['token'], 'CustomerTransferCompanyUserExpanderPlugin'));
file_put_contents($b3 . '/s/src/Pyz/Zed/Customer/CustomerDependencyProvider.php', '<?php return [new CustomerTransferCompanyUserExpanderPlugin()];');
[, $bs3c] = $cli('business-screens --base s');
check('CLI business-screens: guarded and registered → exit 0', $bs3c === 0);

// translation-coverage on per-locale glossary files
$w('gd/glossary.en_US.csv', "key,translation,locale\nk1,Sign in,en_US\nk2,Brand,en_US\nk3,Cart,en_US\n");
$w('gd/glossary.pl_PL.csv', "key,translation,locale\nk1,Sign in,pl_PL\nk2,Brand,pl_PL\nk3,Koszyk,pl_PL\n");
$w('gd/preserve.txt', "k2\n");
[$gd, $gdc] = $cli('translation-coverage --from en_US --to pl_PL --preserve gd/preserve.txt gd');
check('translation-coverage: per-locale glossary files are compared by key, a preserve-list key is excepted, exit 1', $gdc === 1 && $gd['columnsCompared'] === 1 && $gd['findings'][0]['identical'] === 1 && $gd['findings'][0]['sample'] === ['k1']);
$w('gd2/glossary.en_US.csv', "key,translation,locale\nk1,Sign in,en_US\n");
$w('gd2/glossary.pl_PL.csv', "key,translation,locale\nk1,Zaloguj,pl_PL\n");
[, $gd2c] = $cli('translation-coverage --from en_US --to pl_PL gd2');
check('translation-coverage: a translated glossary → exit 0', $gd2c === 0);
$w('gd3/other.csv', "a,b\n1,2\n");
[$gd3, $gd3c] = $cli('translation-coverage --from en_US --to pl_PL gd3');
check('translation-coverage: columnsCompared 0 → exit 2, not a pass', $gd3c === 2 && str_contains(implode(' ', $gd3['errors']), 'columnsCompared is 0'));

// inventory --classify
$w('i/a.csv', "name\nAlpha product\n");
$w('i/b.csv', "name\nBeta product\n");
$w('i/c.csv', "name\nGamma product\n");
$w('i/full.yml', "data_import:\n  actions:\n    - data_entity: product-abstract\n      source: i/a.csv\n    - data_entity: glossary\n      source: i/b.csv\n    - data_entity: cms-block\n      source: i/c.csv\n");
$w('i/evidence.md', "- i/a.csv — project\n- i/b.csv: generic-plumbing\n");
[$ic, $icc] = $cli('inventory i/full.yml --classify i/evidence.md');
check('inventory --classify: an unclassified source is a finding, exit 2', $icc === 2 && $ic['findingCount'] === 1 && $ic['findings'][0]['source'] === 'i/c.csv');
$w('i/evidence.md', "- i/a.csv — project\n- i/b.csv: generic-plumbing\n- i/c.csv — demo-leftover\n");
[$ic2, $icc2] = $cli('inventory i/full.yml --classify i/evidence.md');
check('inventory --classify: a demo-leftover still in the manifest is a finding', $icc2 === 2 && str_contains($ic2['findings'][0]['problem'], 'demo-leftover'));
$w('i/evidence.md', "- i/a.csv — project\n- i/b.csv: generic-plumbing\n- i/c.csv — project\n");
[, $icc3] = $cli('inventory i/full.yml --classify i/evidence.md');
check('inventory --classify: every source classified → exit 0', $icc3 === 0);
[, $icc4] = $cli('inventory i/full.yml --classify i/none.md');
check('inventory --classify: evidence file missing → exit 2', $icc4 === 2);
[, , $help3] = $cli('--help parent-refs');
check('--help for the new checks prints the explanation', str_contains($help3, 'product-label') && str_contains($help3, 'Exit 2') || str_contains($help3, 'exit 2') || str_contains($help3, 'Exit'));

// --- defects of the check run (data checks) ---
$BH = 'key,name,description,title.default,title.en_US,title.it_IT,subtitle.default,subtitle.en_US,subtitle.it_IT,image_url.default,image_url.en_US,image_url.it_IT,click_url.default,click_url.en_US,click_url.it_IT,alt_text.default,alt_text.en_US,alt_text.it_IT';
// banner-locale-set: demo-shop column names
$w('bx/content_banner.csv', $BH . "\nbr-1,B,D,T,T,T,S,S,S,/i.jpg,/i.jpg,/i.jpg,/x,/en/x,/it/x,A,A,A\nbr-2,B2,D,T,T,,S,S,,/i.jpg,/i.jpg,https://x/b.jpg,/x,/en/x,,A,A,Bild\n");
[$bx, $bxc] = $cli('banner-locale-set bx');
check('banner-locale-set: image_url/alt_text (demo-shop names) only filled for it_IT → exit 2', $bxc === 2 && $bx['findingCount'] === 1 && $bx['findings'][0]['locale'] === 'it_IT' && $bx['findings'][0]['empty'] === 'title,subtitle,click_url');
$w('bx2/content_banner.csv', $BH . "\nbr-1,B,D,T,T,T,S,S,S,/i.jpg,/i.jpg,/i.jpg,/x,/en/x,/it/x,A,A,A\nbr-3,B,D,T,T,,S,S,,/i.jpg,/i.jpg,,/x,/en/x,,A,A,\n");
[, $bx2c] = $cli('banner-locale-set bx2');
check('banner-locale-set: complete rows and a fully empty locale with demo-shop names → exit 0', $bx2c === 0);
$w('bx3/content_banner.csv', "key,headline.it_IT,picture.it_IT\nb,H,P\n");
[$bx3, $bx3c] = $cli('banner-locale-set bx3');
check('banner-locale-set: a banner file with none of the known columns → exit 2, not ok', $bx3c === 2 && $bx3['status'] !== 'ok');
$w('bx4/cms_page.csv', "url.it_IT\n/it/x\n");
[$bx4, $bx4c] = $cli('banner-locale-set bx4/cms_page.csv');
check('banner-locale-set: no content_banner file → exit 2', $bx4c === 2 && str_contains(implode(' ', $bx4['errors'] ?? []), 'content_banner'));
// translation-done
$w('td/glossary.en_US.csv', "key,translation,locale\ncart.title,Shopping cart,en_US\n");
$w('td/glossary.it_IT.csv', "key,translation,locale\ncart.title,Carrello,it_IT\n");
$w('td/navigation_node.csv', "navigation_key,node_key,parent_node_key,node_type,title.en_US,url.en_US,css_class.en_US,title.it_IT,url.it_IT,css_class.it_IT,valid_from,valid_to\nM,n1,,category,Stationery,/en/stationery,,Cancelleria,/it/cancelleria,,,\nM,n2,,label,Brands,,,Marchi,,,,\n");
$w('td/content_banner.csv', $BH . "\nbr-1,B,D,T,Big sale,Saldi,S,Now,Ora,/i.jpg,/i.jpg,/i.jpg,/x,/en/x,/it/x,A,Sale,Svendita\nbr-3,B,D,T,T,,S,S,,/i.jpg,/i.jpg,,/x,/en/x,,A,A,\n");
$w('td/cms_page.csv', "template_name,is_searchable,is_active,publish,page_key,url.it_IT,url.en_US,name.it_IT,name.en_US\nt,1,1,1,p1,/it/termini,/en/terms,Termini,Terms\n");
[$tdx, $tdxc] = $cli('translation-done --locale it_IT --from en_US td');
check('translation-done: a complete locale with demo-shop names, a label node without URL and a banner row with the locale left out → exit 0', $tdxc === 0 && $tdx['findingCount'] === 0);
[$tdy, $tdyc] = $cli('translation-done --locale it_IT --from en_us td');
check('translation-done: a --from locale with no glossary rows and no column → exit 2 with an error, not ok', $tdyc === 2 && str_contains(implode(' ', $tdy['errors'] ?? []), 'en_us'));
[$tdz, $tdzc] = $cli('translation-done --locale it_IT --from fr_FR td');
check('translation-done: --from fr_FR (absent) → exit 2', $tdzc === 2 && str_contains(implode(' ', $tdz['errors'] ?? []), 'fr_FR'));
// translation-coverage glossary diff
$w('gx/glossary.en_US.csv', "key,translation,locale\nk1,Shopping cart,en_US\nk2,Sign in,en_US\nk3,Checkout,en_US\nk4,Wishlist,en_US\n");
$w('gx/glossary.it_IT.csv', "key,translation,locale\nk1,,it_IT\nk2,,it_IT\nk3,,it_IT\nk4,,it_IT\n");
[$gx, $gxc] = $cli('translation-coverage --from en_US --to it_IT gx/glossary.en_US.csv gx/glossary.it_IT.csv');
check('translation-coverage: a target glossary with only empty values → finding, not ok', $gxc !== 0 && $gx['findingCount'] >= 1);
$w('gy/glossary.en_US.csv', "key,translation,locale\nk1,Shopping cart,en_US\nk2,Sign in,en_US\nk3,Checkout,en_US\nk4,Wishlist,en_US\n");
$w('gy/glossary.it_IT.csv', "key,translation,locale\nk1,Carrello,it_IT\n");
[$gy, $gyc] = $cli('translation-coverage --from en_US --to it_IT gy');
check('translation-coverage: 3 of 4 keys missing in the target glossary → finding', $gyc !== 0 && str_contains(json_encode($gy['findings']), '"missing":3'));
$w('gz/glossary.en_US.csv', "key,translation,locale\nk1,Shopping cart,en_US\n");
$w('gz/glossary.it_IT.csv', "key,translation,locale\nk1,\"Shopping cart \",it_IT\n");
[$gz, $gzc] = $cli('translation-coverage --from en_US --to it_IT gz');
check('translation-coverage: an English copy with a trailing space counts as identical', $gzc !== 0 && ($gz['findings'][0]['identical'] ?? 0) === 1);
// locale-paths: upper case and trailing space
$w('lp/glossary.it_IT.csv', "key,translation,locale\npage.imprint.url,/IT/impronta,it_IT\ncheckout.success.to_orders.url,\"/en/customer/order \",it_IT\npage.ok.url,/it/ok,it_IT\n");
[$lpx, $lpxc] = $cli('locale-paths --locale it_IT lp');
check('locale-paths: /IT/… and a path with a trailing space are findings', $lpxc === 2 && array_column($lpx['findings'], 'where') === ['page.imprint.url', 'checkout.success.to_orders.url']);
// translation-targets: placeholder.link and is_searchable
$w('tt2/cms_block.csv', "block_key,block_name,template_name,template_path,active,placeholder.title.de_DE,placeholder.link.de_DE,placeholder.imageUrl.de_DE\nb,B,t,p,1,T,/de/x,/i.png\n");
$w('tt2/cms_page.csv', "template_name,is_searchable,page_key,is_searchable.de_DE,name.de_DE\nt,1,p,1,N\n");
[$ttx] = $cli('translation-targets --locale de_DE tt2');
check('translation-targets: placeholder.link and is_searchable.<l> are never', in_array('cms_block.csv:placeholder.link.de_DE', $ttCols($ttx['never']), true) && in_array('cms_page.csv:is_searchable.de_DE', $ttCols($ttx['never']), true) && !in_array('cms_block.csv:placeholder.link.de_DE', $ttCols($ttx['translate']), true));
// importer-hazard: wrong ref, no git
[$ihx, $ihxc] = $cli('importer-hazard h/data/import/local/full.yml --base h --ref nosuchref');
check('importer-hazard: a --ref that does not exist → exit 2', $ihxc === 2 && str_contains(implode(' ', $ihx['errors'] ?? []), 'nosuchref'));
@mkdir($b3 . '/hn/data/import/local', 0777, true);
copy($base . '/data/import/cms_block.csv', $b3 . '/hn/data/import/cms_block.csv');
copy($base . '/data/import/local/full.yml', $b3 . '/hn/data/import/local/full.yml');
copy($base . '/data/import/cms_slot_block.csv', $b3 . '/hn/data/import/cms_slot_block.csv');
putenv('GIT_CEILING_DIRECTORIES=' . $b3);
[$ihn, $ihnc] = $cli('importer-hazard hn/data/import/local/full.yml --base hn');
check('importer-hazard: no git repository → exit 2', $ihnc === 2);
// parent-refs: demo-shop column names
$w('px/product_label.csv', "name,is_active,is_dynamic,is_exclusive,front_end_reference,valid_from,valid_to,name.en_US,name.de_DE,product_abstract_skus,priority\nTOPX,1,0,0,,,,Top,Top,,1\n");
$w('px/product_label_store.csv', "name,store_name\nTOP,DE\n");
$w('px/warehouse.csv', "name,is_active\nWarehouse1,1\n");
$w('px/warehouse_store.csv', "\"warehouse_name\",\"store_name\"\nWarehouse1,DE\nWarehouse9,DE\n");
$w('px/product_attribute_key.csv', "attribute_key,is_super\ncolor,1\n");
$w('px/product_management_attribute.csv', "key,input_type,allow_input,is_multiple,values,key_translation.en_US,key_translation.de_DE,value_translations.en_US,value_translations.de_DE\nfarbe,text,no,no,,Color,Farbe,,\n");
$w('px/product_search_attribute.csv', "key,filter_type,position,key.en_US,key.de_DE\ncolor,multi-select,1,Color,Farbe\n");
$pxEntries = [];
foreach (['product-label' => 'product_label', 'product-label-store' => 'product_label_store', 'stock' => 'warehouse', 'stock-store' => 'warehouse_store', 'product-attribute-key' => 'product_attribute_key', 'product-management-attribute' => 'product_management_attribute', 'product-search-attribute' => 'product_search_attribute'] as $ent => $file) {
    $pxEntries[] = ['data_entity' => $ent, 'file' => $b3 . '/px/' . $file . '.csv', 'exists' => true];
}
$px = validate_parent_refs($pxEntries, $b3, static fn (string $r): ?string => null, true);
check('parent-refs: demo-shop columns (name, warehouse_name, attribute_key) → orphans TOP, Warehouse9, farbe found, nothing skipped for a column', array_column($px['findings'], 'value') === ['TOP', 'Warehouse9', 'farbe'] && !str_contains(implode(' ', $px['skipped']), 'absent'));
$w('pz/product_label.csv', "title,is_active\nTOP,1\n");
$w('pz/product_label_store.csv', "name,store_name\nTOP,DE\n");
$pz = validate_parent_refs([['data_entity' => 'product-label', 'file' => $b3 . '/pz/product_label.csv', 'exists' => true], ['data_entity' => 'product-label-store', 'file' => $b3 . '/pz/product_label_store.csv', 'exists' => true]], $b3, static fn (string $r): ?string => null, true);
check('parent-refs: a parent file with none of the known columns → finding, not a skip', count($pz['findings']) === 1 && str_contains((string) json_encode($pz['findings'][0]), 'column'));
$pc = validate_parent_refs($pxEntries, $b3, static fn (string $r): ?string => str_ends_with($r, 'product_label_store.csv') ? "name,store_name\nTOPX,DE\n" : (string) @file_get_contents($b3 . '/' . $r), false);
check('parent-refs: a changed child (parent unchanged) is checked too', in_array('TOP', array_column($pc['findings'], 'value'), true));
// business-screens: negated guards, else of a negated guard, multi-line tag, comment, set
$W = "{% widget 'QuoteApprovalWidget' %}";
foreach (['{% if not data.isCompanyUser %}', '{% if isCompanyUser == false %}', '{% if isCompanyUser is not defined or not isCompanyUser %}', '{% if not  isCompanyUser %}', '{% if not(isCompanyUser) %}', '{% set isCompanyUser = true %}{% if isCompanyUser %}'] as $i => $open) {
    check('business-screens: negated or constant guard ' . ($i + 1) . ' is a finding', count(validate_business_screens($open . $W . '{% endif %}', 'neg.twig')) === 1);
}
check('business-screens: the else branch of a negated guard is guarded', validate_business_screens('{% if not isCompanyUser %}x{% else %}' . $W . '{% endif %}', 'fa1.twig') === []);
check('business-screens: an if tag over two lines is read', validate_business_screens("{% if\n  isCompanyUser %}\n" . $W . "\n{% endif %}", 'fa2.twig') === []);
check('business-screens: a token in a twig comment is not a finding', validate_business_screens("{# {% widget 'QuoteApprovalWidget' %} #}", 'fa3.twig') === []);
check('business-screens: findWidget in a set that feeds a guard is not a finding', validate_business_screens("{% set w = findWidget('MenuItemCompanyWidget') %}\n{% if w and isCompanyUser %}{% widget w %}{% endif %}", 'fw.twig') === []);
check('business-screens: a template of the widget itself (@SprykerShop:X, molecule(…, X)) is not a finding', validate_business_screens("{% extends template('widget', '@SprykerShop:QuoteApprovalWidget') %}\n{% include molecule('quote-approval', 'QuoteApprovalWidget') only %}", 'src/Pyz/Yves/QuoteApprovalWidget/Theme/default/views/x.twig') === []);
check('business-screens: guarded is still clean, and the line of a finding after a multi-line tag is right', validate_business_screens("{% if\n isCompanyUser %}{% endif %}\n" . $W, 'l.twig')[0]['line'] === 3);
@mkdir($b3 . '/bx/src/Pyz/Zed/Customer', 0777, true);
@mkdir($b3 . '/bx/src/Pyz/Yves/Shop', 0777, true);
file_put_contents($b3 . '/bx/src/Pyz/Zed/Customer/CustomerDependencyProvider.php', '<?php // CustomerTransferCompanyUserExpanderPlugin removed');
[$bsx] = $cli('business-screens --base bx');
check('business-screens: the expander named only in a comment is not registered', ($bsx['expanderRegistered'] ?? null) === false);
[, $bsnc] = $cli('business-screens --base nonexist');
check('business-screens: a --base that is not a project → exit 2', $bsnc === 2);
// inventory --classify
$w('i/evidence.md', "- i/a.csv — project\n- i/b.csv: generic-plumbing\nNotes: i/c.csv still open, see project-data step 4.\n");
[$icx, $icxc] = $cli('inventory i/full.yml --classify i/evidence.md');
check('inventory --classify: `project-data` after the path is not the class project', $icxc === 2 && ($icx['findings'][0]['source'] ?? '') === 'i/c.csv');
$w('i/evidence.md', "| i/a.csv | project |\n| i/b.csv | generic-plumbing |\n| i/c.csv | TODO: project or demo-leftover? |\n");
[$icy, $icyc] = $cli('inventory i/full.yml --classify i/evidence.md');
check('inventory --classify: a question in the class cell is not a class', $icyc === 2 && ($icy['findings'][0]['source'] ?? '') === 'i/c.csv');
$w('i/evidence.md', "| i/a.csv | project |\n| i/b.csv | generic-plumbing |\n| i/c.csv | project |\n");
[, $icz] = $cli('inventory i/full.yml --classify i/evidence.md');
check('inventory --classify: a table with one class cell per source → exit 0', $icz === 0);
@mkdir($b3 . '/.ai-dev/evidence', 0777, true);
copy($b3 . '/i/evidence.md', $b3 . '/.ai-dev/evidence/project-data.md');
[, $icw] = $cli('inventory --classify i/full.yml');
check('inventory --classify <manifest>: the manifest is not read as the evidence file', $icw === 0);
[, , $helpInv] = $cli('--help inventory');
check('inventory --help states the path form (from the project root)', str_contains($helpInv, 'from the project root'));
// usage: the gate markers agree with validate_gate
[, , $usage] = $cli('');
check('usage: translation-done and banner-locale-set are not marked as part of the gate', !preg_match('/translation-done[^\n]*\(GATE/', $usage) && !preg_match('/banner-locale-set[^\n]*\(GATE/', $usage) && !preg_match('/import-order[^\n]*\(GATE/', $usage));

// business-screens recheck: guard forms (b* = a consumer reaches the widget, ok* = only a company user)
$bsCases = array (
  'b01' => '{% if isCompanyUser or isGuest %}{% widget \'AddToShoppingListWidget\' %}{% endwidget %}{% endif %}
',
  'b02' => '{% if isCompanyUser != true %}{% widget \'AddToShoppingListWidget\' %}{% endwidget %}{% endif %}
',
  'b03' => '{% if isCompanyUser is same as(false) %}{% widget \'AddToShoppingListWidget\' %}{% endwidget %}{% endif %}
',
  'b04' => '{% if isCompanyUser == 0 %}{% widget \'AddToShoppingListWidget\' %}{% endwidget %}{% endif %}
',
  'b05' => '{%- if not isCompanyUser -%}{% widget \'AddToShoppingListWidget\' %}{% endwidget %}{%- endif -%}
',
  'b06' => '{% if not isCompanyUser %}{% for i in items %}x{% else %}y{% endfor %}{% widget \'AddToShoppingListWidget\' %}{% endwidget %}{% endif %}
',
  'b07' => '{% set html %}{% widget \'AddToShoppingListWidget\' %}{% endwidget %}{% endset %}{{ html }}
',
  'b08' => '{% set w = findWidget(\'AddToShoppingListWidget\') %}{{ w }}
',
  'b09' => '{% if isCompanyUser|default(true) %}{% widget \'AddToShoppingListWidget\' %}{% endwidget %}{% endif %}
',
  'b10' => '{% if not isCompanyUser and items %}{% widget \'AddToShoppingListWidget\' %}{% endwidget %}{% endif %}
',
  'b11' => '{% if isCompanyUser is not empty %}{% widget \'AddToShoppingListWidget\' %}{% endwidget %}{% endif %}
',
  'b12' => '{% if isCompanyUser ? false : true %}{% widget \'AddToShoppingListWidget\' %}{% endwidget %}{% endif %}
',
  'ok1' => '{% if isCompanyUser %}{% for i in items %}x{% else %}y{% endfor %}{% widget \'AddToShoppingListWidget\' %}{% endwidget %}{% endif %}
',
  'ok2' => '{% if data.customer.isCompanyUser %}{% widget \'AddToShoppingListWidget\' %}{% endwidget %}{% endif %}
',
  'ok3' => '{% if is_granted(\'ROLE_USER\') and isCompanyUser %}{% widget \'AddToShoppingListWidget\' %}{% endwidget %}{% endif %}
',
  'ok4' => '{% if can(\'SeeCompanyMenuPermissionPlugin\') %}
  {% widget \'MenuItemCompanyWidget\' %}{% endwidget %}
{% elseif isCompanyUser %}
  {% widget \'AddToShoppingListWidget\' %}{% endwidget %}
{% endif %}
',
  'ok5' => '{% if isCompanyUser %}{% embed molecule(\'x\') %}{% block b %}{% widget \'AddToShoppingListWidget\' %}{% endwidget %}{% endblock %}{% endembed %}{% endif %}
',
  'ok6' => '{% if isCompanyUser %}{# a %} weird #}{% widget \'AddToShoppingListWidget\' %}{% endwidget %}{% endif %}
',
  'ok7' => '{% if isCompanyUser %}{{ \'{% endif %}\' }}{% widget \'AddToShoppingListWidget\' %}{% endwidget %}{% endif %}
',
);
foreach ($bsCases as $name => $twig) {
    $found = validate_business_screens($twig, 'src/Pyz/Yves/ShopUi/Theme/default/' . $name . '.twig');
    $isFinding = str_starts_with($name, 'b') && $name !== 'b11'; // b11: `is not empty` requires the company user
    check('business-screens recheck: ' . $name . ($isFinding ? ' is a finding' : ' passes'), $isFinding ? count($found) >= 1 : $found === []);
}
check('business-screens: `or` with another condition is no guard, the finding says so', count(validate_business_screens("{% if isCompanyUser or x %}{% widget 'QuoteApprovalWidget' %}{% endif %}", 'o.twig')) === 1);
$hand = validate_business_screens("{% if isCompanyUser in roles %}{% widget 'QuoteApprovalWidget' %}{% endif %}", 'h.twig');
check('business-screens: a guard shape that cannot be decided is a finding that says "check by hand"', count($hand) === 1 && str_contains((string) ($hand[0]['note'] ?? ''), 'check by hand'));
check('business-screens: the else of a for inside a negated guard is not a guard', count(validate_business_screens("{% if not isCompanyUser %}{% for a in b %}{% else %}{% widget 'QuoteApprovalWidget' %}{% endfor %}{% endif %}", 'f.twig')) === 1);
check('business-screens: a widget in a set variable printed later under a guard passes', validate_business_screens("{% set w = findWidget('QuoteApprovalWidget') %}{% if isCompanyUser %}{{ w }}{% endif %}", 'w.twig') === []);
$acc = validate_business_screens("{% set w = findWidget('MenuItemCompanyWidget') %}{% set has = w.hasCompanyAccess %}{% if is_granted('ROLE_USER') and has %}{% widget w %}{% endwidget %}{% endif %}", 'acc.twig');
check('business-screens: a guard on a value read from the widget is a check-by-hand finding', count($acc) === 1 && isset($acc[0]['note']));
check('business-screens: a widget in a set variable printed later outside a guard is a finding', count(validate_business_screens("{% set w = findWidget('QuoteApprovalWidget') %}{% if isCompanyUser %}{% endif %}{% widget w %}", 'w2.twig')) === 1);

// translation-done recheck: one file without the --from columns
$w('tf/glossary.en_US.csv', "key,translation,locale\ncart.title,Shopping cart,en_US\n");
$w('tf/glossary.it_IT.csv', "key,translation,locale\ncart.title,Carrello,it_IT\n");
$w('tf/navigation_node.csv', "navigation_key,node_key,parent_node_key,node_type,title.xx_XX,url.xx_XX,title.it_IT,url.it_IT\nM,n1,,category,Stationery,/xx/s,Stationery,/it/s\n");
$w('tf/content_banner.csv', $BH . "\nbr-1,B,D,T,Big sale,Saldi,S,Now,Ora,/i.jpg,/i.jpg,/i.jpg,/x,/en/x,/it/x,A,Sale,Svendita\n");
$w('tf/cms_page.csv', "url.it_IT,url.en_US,name.it_IT,name.en_US\n/it/t,/en/t,Termini,Terms\n");
[$tf, $tfc] = $cli('translation-done --locale it_IT --from en_US tf');
check('translation-done: a file with <base>.it_IT but no <base>.en_US column is a finding (not compared)', $tfc === 2 && in_array('navigation_node.csv', array_map(static fn (array $f): string => basename($f['file']), $tf['findings']), true) && str_contains(json_encode($tf['findings']), 'not compared'));
// translation-targets recheck: link labels are display text
$w('tt3/misc.csv', "id,link_text.de_DE,placeholder.link_title.de_DE,placeholder.linkText.de_DE,placeholder.link.de_DE\n1,a,b,c,/de/x\n");
[$tt3] = $cli('translation-targets --locale de_DE tt3/misc.csv');
check('translation-targets: link_text and link_title are translate, link is never', in_array('misc.csv:link_text.de_DE', $ttCols($tt3['translate']), true) && in_array('misc.csv:placeholder.link_title.de_DE', $ttCols($tt3['translate']), true) && in_array('misc.csv:placeholder.link.de_DE', $ttCols($tt3['never']), true));

// recheck 2: R5 a source column with only empty cells
$w('te/glossary.en_US.csv', "key,translation,locale\ncart.title,Shopping cart,en_US\n");
$w('te/glossary.it_IT.csv', "key,translation,locale\ncart.title,Carrello,it_IT\n");
$w('te/navigation_node.csv', "navigation_key,node_key,parent_node_key,node_type,title.en_US,url.en_US,title.it_IT,url.it_IT\nM,n1,,category,,/en/s,Stationery,/it/s\nM,n2,,category,,/en/t,Carta,/it/t\n");
$w('te/content_banner.csv', $BH . "\nbr-1,B,D,T,Big sale,Saldi,S,Now,Ora,/i.jpg,/i.jpg,/i.jpg,/x,/en/x,/it/x,A,Sale,Svendita\n");
$w('te/cms_page.csv', "url.it_IT,url.en_US,name.it_IT,name.en_US\n/it/t,/en/t,Termini,Terms\n");
[$te, $tec] = $cli('translation-done --locale it_IT --from en_US te');
check('translation-done: a source column whose cells are all empty is "not compared", exit 2', $tec === 2 && str_contains(json_encode($te['findings']), 'title.en_US') && str_contains(json_encode($te['findings']), 'not compared'));
// recheck 2: R3 a macro called inside a guard, a guard through a variable set from isCompanyUser
check('business-screens: a macro with the widget, called inside a guard → no consumer finding', array_filter(validate_business_screens("{% macro m() %}{% widget 'AddToShoppingListWidget' %}{% endwidget %}{% endmacro %}{% if isCompanyUser %}{{ _self.m() }}{% endif %}", 'g3.twig'), static fn (array $f): bool => !isset($f['note'])) === []);
check('business-screens: a macro with the widget, called outside a guard → finding', count(validate_business_screens("{% macro m() %}{% widget 'AddToShoppingListWidget' %}{% endwidget %}{% endmacro %}{{ _self.m() }}", 'g3b.twig')) === 1);
check('business-screens: `set showBusiness = isCompanyUser` then `if showBusiness` → no finding', validate_business_screens("{% set showBusiness = isCompanyUser %}{% if showBusiness %}{% widget 'AddToShoppingListWidget' %}{% endwidget %}{% endif %}", 'g6.twig') === []);
check('business-screens: `set guard = not isCompanyUser` then `if guard` → finding', count(validate_business_screens("{% set guard = not isCompanyUser %}{% if guard %}{% widget 'AddToShoppingListWidget' %}{% endwidget %}{% endif %}", 'c4.twig')) === 1);
check('business-screens: a guard variable set twice → check by hand', isset(validate_business_screens("{% set g = isCompanyUser %}{% set g = true %}{% if g %}{% widget 'AddToShoppingListWidget' %}{% endwidget %}{% endif %}", 'g7.twig')[0]['note']));

$tmpIt = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
foreach ($tmpIt as $entry) {
    $entry->isDir() ? @rmdir($entry->getPathname()) : @unlink($entry->getPathname());
}
@rmdir($tmp);

// --- preflight: a store inside a JSON cell, an iso2/iso3 pair that disagrees, a dotted glossary key is not a path
$cq = sys_get_temp_dir() . '/validate_cq_' . getmypid();
@mkdir($cq . '/data/import/local', 0777, true);
file_put_contents($cq . '/data/import/store.csv', "name\nDE\n");
file_put_contents($cq . '/data/import/product_configuration.csv', "concrete_sku,configurator_key,default_configuration\n"
    . 'S1,C,"{""groups"":[{""availableQuantity"":[{""condition"":{""store_name"":""DE""},""quantity"":3},{""condition"":{""store_name"":""AT""},""quantity"":1}]}]}"' . "\n"
    . 'S2,C,"{""stores"":[""FR""],""store"":{""name"":""DE""}}"' . "\n"
    . "S3,C,not json store_name AT\n");
file_put_contents($cq . '/data/import/merchant_profile_address.csv', "merchant_reference,country_iso2_code,country_iso3_code\nM1,DE,DEU\nM2,AT,DEU\nM3,QQ,QQQ\nM4,,\nM5,AT,DEU\n");
file_put_contents($cq . '/data/import/company_unit_address.csv', "address_key,iso2_code,iso3_code,region_iso2_code\nA1,fr,FRA,BY\nA2,US,USA,\n");
file_put_contents($cq . '/data/import/glossary.csv', "key,translation,locale\nsales_invoice.order_documents.pdf,Order documents,en_US\n");
file_put_contents($cq . '/data/import/file.csv', "file_reference,file_name,path\nF1,Manual.pdf,files/gone.pdf\nF2,Terms.pdf,missing_terms.pdf\n");
$cqYml = $cq . '/data/import/local/full_EU.yml';
file_put_contents($cqYml, "version: 0\nactions:\n"
    . "  - data_entity: store\n    source: data/import/store.csv\n"
    . "  - data_entity: product-configuration\n    source: data/import/product_configuration.csv\n"
    . "  - data_entity: merchant-profile-address\n    source: data/import/merchant_profile_address.csv\n"
    . "  - data_entity: company-unit-address\n    source: data/import/company_unit_address.csv\n"
    . "  - data_entity: glossary\n    source: data/import/glossary.csv\n"
    . "  - data_entity: file\n    source: data/import/file.csv\n");
$pq = validate_preflight($cqYml, $cq);
check('preflight undeclaredStore: a store_name/stores value inside a JSON cell is checked (AT, FR flagged; DE and a non-JSON cell not)', count($pq['undeclaredStore']) === 1
    && $pq['undeclaredStore'][0]['column'] === 'default_configuration' && $pq['undeclaredStore'][0]['values'] === ['AT', 'FR'] && $pq['undeclaredStore'][0]['jsonKeys'] === ['store_name', 'stores']);
$cqMismatch = $pq['countryCodeMismatch'] ?? [];
check('preflight countryCodeMismatch: AT beside DEU flagged once with the expected iso3 and the row count; a case-only difference is not a finding', count($cqMismatch) === 1
    && $cqMismatch[0]['iso2'] === 'AT' && $cqMismatch[0]['iso3'] === 'DEU' && $cqMismatch[0]['expectedIso3'] === 'AUT'
    && $cqMismatch[0]['columns'] === ['country_iso2_code', 'country_iso3_code'] && $cqMismatch[0]['rows'] === 2);
check('preflight countryCodeUnknown: QQ and QQQ flagged per column; region_iso2_code without an iso3 partner not checked', array_map(static fn ($f) => $f['column'] . '=' . $f['value'], $pq['countryCodeUnknown'] ?? []) === ['country_iso2_code=QQ', 'country_iso3_code=QQQ']);
$cqPaths = array_map(static fn ($f) => $f['path'], $pq['embeddedPathsMissing']);
sort($cqPaths);
check('preflight embeddedPathsMissing: a dotted glossary key and a file_name label are not paths; a missing path with a slash and a bare name in a path column are found', $cqPaths === ['files/gone.pdf', 'missing_terms.pdf']);
check('embedded paths: a dotted key without a slash is not a path candidate', validate_embedded_paths(['header' => ['key', 'translation'], 'rows' => [['key' => 'sales_invoice.order_documents.pdf', 'translation' => 'x']]]) === []);
$gq = validate_gate([$cqYml], $cq, [], null, [$cq . '/data/import'], true);
$gqGroups = array_unique(array_map(static fn ($f) => $f['group'], $gq['checks']['preflight']['findings']));
check('gate --strict: the JSON store and the country pair findings gate', $gq['status'] === 'error' && in_array('undeclaredStore', $gqGroups, true) && in_array('countryCodeMismatch', $gqGroups, true) && in_array('countryCodeUnknown', $gqGroups, true));
$cqIt = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($cq, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
foreach ($cqIt as $entry) {
    $entry->isDir() ? @rmdir($entry->getPathname()) : @unlink($entry->getPathname());
}
@rmdir($cq);

// --- gate baseline follows a moved file: a renamed store folder and a glossary split per locale ---
$mv = sys_get_temp_dir() . '/validate_mv_' . getmypid();
@mkdir($mv . '/data/import/common/DE', 0777, true);
@mkdir($mv . '/data/import/common/common', 0777, true);
@mkdir($mv . '/data/import/local', 0777, true);
$mvYml = $mv . '/data/import/local/full_EU.yml';
$mvManifest = static function (string $store, array $glossaries) use ($mvYml): void {
    $body = "version: 0\nactions:\n  - data_entity: product-abstract\n    source: data/import/common/{$store}/product_abstract.csv\n";
    foreach ($glossaries as $g) {
        $body .= "  - data_entity: glossary\n    source: data/import/common/common/{$g}\n";
    }
    file_put_contents($mvYml, $body);
};
// product_abstract.csv has no color_code column: a shipped preflight finding (shapeWarnings color_code) in the moved file.
file_put_contents($mv . '/data/import/common/DE/product_abstract.csv', "abstract_sku,name.en_US\nA1,One\nA1,Uno\nA2,Two\n");
file_put_contents($mv . '/data/import/common/common/glossary.csv', "key,translation,locale\ncart.title,Cart,en_US\ncart.title,Warenkorb,de_DE\ncart.title,Korb,de_DE\nnav.home,Home,en_US\nnav.home,Start,de_DE\n");
$mvManifest('DE', ['glossary.csv']);
$mvRoots = [$mv . '/data/import'];
$mvShipped = validate_gate([$mvYml], $mv, ['en_US', 'de_DE'], null, $mvRoots, false);
@mkdir($mv . '/.ai-dev', 0777, true);
file_put_contents($mv . '/.ai-dev/gate-baseline.json', (string) json_encode($mvShipped));
check('baseline move: the shipped fixture has two duplicate-keys findings (DE product_abstract A1, glossary cart.title|de_DE)', ($mvShipped['checks']['duplicate-keys']['findingCount'] ?? 0) === 2);
// The data step: rename common/DE to common/XX, split glossary.csv into one file per locale and delete the original.
rename($mv . '/data/import/common/DE', $mv . '/data/import/common/XX');
file_put_contents($mv . '/data/import/common/common/glossary.en_US.csv', "key,translation,locale\ncart.title,Cart,en_US\nnav.home,Home,en_US\n");
file_put_contents($mv . '/data/import/common/common/glossary.de_DE.csv', "key,translation,locale\ncart.title,Warenkorb,de_DE\ncart.title,Korb,de_DE\nnav.home,Start,de_DE\n");
unlink($mv . '/data/import/common/common/glossary.csv');
$mvManifest('XX', ['glossary.en_US.csv', 'glossary.de_DE.csv']);
$mvMoved = validate_gate([$mvYml], $mv, ['en_US', 'de_DE'], $mv . '/.ai-dev/gate-baseline.json', $mvRoots, false);
$mvShippedGroups = static fn (array $gate): array => array_values(array_map(static fn ($f) => $f['group'], $gate['checks']['preflight']['findings']));
check('preflight duplicateEntitySources: glossary.<locale>.csv files in one folder are locale-scoped, not a finding', array_filter($mvMoved['checks']['preflight']['findings'], static fn ($f) => $f['group'] === 'duplicateEntitySources') === []);
check('baseline move: shipped findings in the renamed folder and in the split glossary do not gate', ($mvMoved['checks']['duplicate-keys']['findingCount'] ?? -1) === 0
    && ($mvMoved['checks']['duplicate-keys']['baselined'] ?? 0) === 2 && $mvShippedGroups($mvMoved) === [] && ($mvMoved['checks']['preflight']['baselined'] ?? 0) === 2);
$mvCli = json_decode((string) shell_exec("{$php} {$lib} gate " . escapeshellarg($mvYml) . ' --base ' . escapeshellarg($mv) . ' --locales en_US,de_DE --root ' . escapeshellarg($mv . '/data/import') . ' 2>/dev/null'), true);
check('CLI gate: the auto-discovered baseline follows the moved files', ($mvCli['checks']['duplicate-keys']['findingCount'] ?? -1) === 0
    && ($mvCli['checks']['duplicate-keys']['baselined'] ?? 0) === 2 && $mvShippedGroups($mvCli) === []);
// New findings in the moved files still gate.
file_put_contents($mv . '/data/import/common/XX/product_abstract.csv', "abstract_sku,name.en_US\nA1,One\nA1,Uno\nA2,Two\nA2,Dos\n");
file_put_contents($mv . '/data/import/common/common/glossary.de_DE.csv', "key,translation,locale\ncart.title,Warenkorb,de_DE\ncart.title,Korb,de_DE\nnav.home,Start,de_DE\nnav.home,Heim,de_DE\n");
$mvNew = validate_gate([$mvYml], $mv, ['en_US', 'de_DE'], $mv . '/.ai-dev/gate-baseline.json', $mvRoots, false);
$mvNewValues = array_map(static fn ($f) => basename($f['file']) . ':' . $f['value'], $mvNew['checks']['duplicate-keys']['findings']);
sort($mvNewValues);
check('baseline move: a new finding in the renamed folder and in the split glossary still gates', $mvNew['status'] === 'error'
    && $mvNewValues === ['glossary.de_DE.csv:nav.home|de_DE', 'product_abstract.csv:A2'] && ($mvNew['checks']['duplicate-keys']['baselined'] ?? 0) === 2);
check('baseline move: the moved signature drops folder and row, keeps the file stem and the content', validate_finding_moved_signature(['file' => '/p/data/import/common/DE/glossary.csv', 'row' => 3, 'value' => 'k'])
    === validate_finding_moved_signature(['file' => 'data/import/common/XX/glossary.de_DE.csv', 'row' => 9, 'value' => 'k'])
    && validate_finding_moved_signature(['file' => 'a/glossary.csv', 'value' => 'k']) !== validate_finding_moved_signature(['file' => 'a/glossary.csv', 'value' => 'other'])
    && validate_finding_moved_signature(['file' => 'a/glossary.csv', 'value' => 'k']) !== validate_finding_moved_signature(['file' => 'a/cms_block.csv', 'value' => 'k'])
    && validate_finding_moved_signature(['entity' => 'x']) === null);
file_put_contents($mv . '/pf-baseline.json', (string) json_encode(['headerOnlySources' => [['file' => 'data/import/common/DE/product_price.csv', 'entity' => 'product-price']]]));
check('preflight --baseline: a header-only source in a renamed folder is suppressed; another entity is not', validate_preflight_apply_baseline(['headerOnlySources' => [
    ['file' => $mv . '/data/import/common/XX/product_price.csv', 'entity' => 'product-price'],
    ['file' => $mv . '/data/import/common/XX/product_stock.csv', 'entity' => 'product-stock'],
]], $mv . '/pf-baseline.json', $mv)['headerOnlySources'] === [['file' => $mv . '/data/import/common/XX/product_stock.csv', 'entity' => 'product-stock']]);
$mvIt = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($mv, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
foreach ($mvIt as $entry) {
    $entry->isDir() ? @rmdir($entry->getPathname()) : @unlink($entry->getPathname());
}
@rmdir($mv);

// --- gate --scope define-stores: the data rows of a removed store or locale and the threshold glossary are deferred ---
check('scope: foreignLocaleColumns and foreignLocaleRows in a data file are deferred', validate_gate_defers('preflight', ['group' => 'foreignLocaleColumns', 'file' => './data/import/common/common/category.csv'])
    && validate_gate_defers('preflight', ['group' => 'foreignLocaleRows', 'file' => './data/import/common/common/glossary.csv']));
check('scope: undeclaredStore outside the directory of its store is deferred; inside it, it gates', validate_gate_defers('preflight', ['group' => 'undeclaredStore', 'file' => './data/import/common/common/comment.csv', 'values' => ['AT']])
    && !validate_gate_defers('preflight', ['group' => 'undeclaredStore', 'file' => './data/import/common/AT/product_price.csv', 'values' => ['AT']]));
check('scope: a finding in a store-definition source gates', !validate_gate_defers('preflight', ['group' => 'undeclaredStore', 'file' => './data/import/common/DE/locale_store.csv', 'values' => ['AT']])
    && !validate_gate_defers('preflight', ['group' => 'foreignLocaleRows', 'file' => './data/import/common/DE/store.csv']));
check('scope: every threshold-glossary finding is deferred; another check or group gates', validate_gate_defers('threshold-glossary', ['file' => './data/import/common/DE/sales_order_threshold.csv', 'locale' => 'en_GB'])
    && !validate_gate_defers('preflight', ['group' => 'storeDirMismatch', 'file' => './data/import/common/DE/shipment_price.csv'])
    && !validate_gate_defers('paths', ['manifest' => 'x.yml', 'source' => 'data/import/common/AT/x.csv'])
    && !validate_gate_defers('cms-block-store', ['file' => './data/import/common/common/cms_block.csv']));
$sc = sys_get_temp_dir() . '/validate_scope_' . getmypid();
foreach ([
    'data/import/local/full_EU.yml' => "version: 0\nactions:\n"
        . "  - data_entity: store\n    source: data/import/common/EU/store.csv\n"
        . "  - data_entity: locale-store\n    source: data/import/common/DE/locale_store.csv\n"
        . "  - data_entity: sales-order-threshold\n    source: data/import/common/DE/sales_order_threshold.csv\n"
        . "  - data_entity: glossary\n    source: data/import/common/common/glossary_en_US.csv\n"
        . "  - data_entity: glossary\n    source: data/import/common/common/glossary_de_DE.csv\n"
        . "  - data_entity: category\n    source: data/import/common/common/category.csv\n"
        . "  - data_entity: comment\n    source: data/import/common/common/comment.csv\n",
    'data/import/common/EU/store.csv' => "name\nDE\n",
    'data/import/common/DE/locale_store.csv' => "locale_name,store_name\nen_US,DE\nen_GB,DE\n",
    'data/import/common/DE/sales_order_threshold.csv' => "store,currency,threshold_type_key,threshold,threshold_fee,message_glossary_key\nDE,EUR,hard-minimum-threshold,1000,,\n",
    'data/import/common/common/glossary_en_US.csv' => "key,translation,locale\nsales-order-threshold.hard-minimum-threshold.de.eur.message,Minimum,en_US\n",
    'data/import/common/common/glossary_de_DE.csv' => "key,translation,locale\nsales-order-threshold.hard-minimum-threshold.de.eur.message,Mindest,de_DE\n",
    'data/import/common/common/category.csv' => "category_key,parent_category_key,name.en_US,name.de_DE\nroot,,Root,Wurzel\n",
    'data/import/common/common/comment.csv' => "comment_key,store,message\nc1,DE,Hello\nc2,AT,Servus\n",
] as $rel => $content) {
    @mkdir(dirname($sc . '/' . $rel), 0777, true);
    file_put_contents($sc . '/' . $rel, $content);
}
$plainGate = validate_gate([], $sc, [], null, [], true);
check('gate without --scope after a locale change: the de_DE and AT rows and the threshold glossary gate (4), nothing deferred', $plainGate['gatingCount'] === 4 && $plainGate['deferredCount'] === 0 && $plainGate['scope'] === null);
$scoped = validate_gate([], $sc, [], null, [], false, 'define-stores');
check('gate --scope define-stores: 0 gating, 4 deferred by group, status warning', $scoped['gatingCount'] === 0 && $scoped['deferredCount'] === 4 && $scoped['status'] === 'warning'
    && $scoped['deferred'] === ['preflight/foreignLocaleColumns' => 1, 'preflight/foreignLocaleRows' => 1, 'preflight/undeclaredStore' => 1, 'threshold-glossary' => 1]);
check('gate --scope define-stores: deferred findings move to deferredFindings, with a summary line', $scoped['checks']['preflight']['findingCount'] === 0 && $scoped['checks']['preflight']['deferredCount'] === 3
    && count($scoped['checks']['threshold-glossary']['deferredFindings']) === 1 && str_contains(implode("\n", $scoped['summary']), 'deferred to project-data: 4 finding(s)'));
file_put_contents($sc . '/data/import/common/DE/locale_store.csv', "locale_name,store_name\nen_US,DE\nen_GB,DE\nen_GB,AT\n");
$ownedGate = validate_gate([], $sc, [], null, [], false, 'define-stores');
check('gate --scope define-stores: a removed store in a store-definition source still gates', $ownedGate['status'] === 'error' && in_array('undeclaredStore', array_column($ownedGate['checks']['preflight']['findings'], 'group'), true));
exec(PHP_BINARY . ' ' . escapeshellarg(SCRIPT_DIR . '/validate.php') . ' gate --base ' . escapeshellarg($sc) . ' --scope other 2>&1', $scOut, $scCode);
check('CLI gate --scope with an unknown scope: exit 2, the known scopes named', $scCode === 2 && str_contains(implode("\n", $scOut), "unknown scope 'other' (known: define-stores)"));
$scIt = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($sc, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
foreach ($scIt as $entry) {
    $entry->isDir() ? @rmdir($entry->getPathname()) : @unlink($entry->getPathname());
}
@rmdir($sc);

echo "\n{$count} checks, {$failures} failed\n";
exit($failures === 0 ? 0 : 1);

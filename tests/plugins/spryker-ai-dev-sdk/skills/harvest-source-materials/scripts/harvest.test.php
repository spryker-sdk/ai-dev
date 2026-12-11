<?php

declare(strict_types=1);

/** The script under test: the test lives in tests/plugins/, the script in the plugin. */
const SCRIPT_DIR = __DIR__ . '/../../../../../../plugins/spryker-ai-dev-sdk/skills/harvest-source-materials/scripts';

/**
 * Zero-dependency tests for harvest.php: a fixture site served through SPRYKER_HARVEST_HTTP, a fixture
 * harvest root with its adapter. No network, no Docker, no real project. The test images are drawn with
 * the gd extension. Run: php tests/plugins/spryker-ai-dev-sdk/skills/harvest-source-materials/scripts/harvest.test.php
 */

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

const FIXTURES = __DIR__ . '/fixtures/harvest';

function copy_tree(string $from, string $to): void
{
    @mkdir($to, 0777, true);
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($from, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
    foreach ($it as $item) {
        $target = $to . '/' . substr($item->getPathname(), strlen($from) + 1);
        $item->isDir() ? @mkdir($target, 0777, true) : copy($item->getPathname(), $target);
    }
}

/** @return array{0: int, 1: string} */
function run(string $cwd, array $args, ?string $http): array
{
    $env = ['PATH' => (string) getenv('PATH')];
    if ($http !== null) {
        $env['SPRYKER_HARVEST_HTTP'] = $http;
        $env['AIDEV_HOOK_TEST'] = '1';
    }
    $process = proc_open(array_merge([PHP_BINARY, SCRIPT_DIR . '/harvest.php'], $args), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cwd, $env);
    $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return [proc_close($process), (string) $output];
}

/** Run PHP code with harvest.php loaded, in a child process; the code prints JSON. @return mixed */
function harvest_eval(string $code, ?string $http, array $extraEnv = []): mixed
{
    $env = ['PATH' => (string) getenv('PATH')] + $extraEnv;
    if ($http !== null) {
        $env['SPRYKER_HARVEST_HTTP'] = $http;
        $env['AIDEV_HOOK_TEST'] = '1';
    }
    $script = '<?php require ' . var_export(SCRIPT_DIR . '/harvest.php', true) . ";\n" . $code;
    $file = tempnam(sys_get_temp_dir(), 'hv_eval_');
    file_put_contents($file, $script);
    $process = proc_open([PHP_BINARY, $file], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, sys_get_temp_dir(), $env);
    $out = (string) stream_get_contents($pipes[1]);
    stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($process);
    unlink($file);

    return json_decode($out, true);
}

function lint(string $file): bool
{
    exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($file) . ' 2>&1', $out, $code);

    return $code === 0;
}

/** @return list<array<string, string>> */
function csv_rows(string $file): array
{
    $rows = array_map(static fn (string $l): array => str_getcsv($l, ',', '"', ''), array_values(array_filter(explode("\n", (string) @file_get_contents($file)))));
    $header = array_shift($rows) ?? [];

    return array_map(static fn (array $r): array => array_combine($header, $r), $rows);
}

if (!extension_loaded('gd')) {
    echo "the gd extension is needed to draw the test images\n";
    exit(1);
}

$tmp = sys_get_temp_dir() . '/harvest_' . getmypid();
@mkdir($tmp, 0777, true);
$tmp = (string) realpath($tmp);
copy_tree(FIXTURES . '/site', "{$tmp}/site");
@mkdir("{$tmp}/site/img", 0777, true);
$large = imagecreatetruecolor(1200, 800);
imagefill($large, 0, 0, imagecolorallocate($large, 200, 30, 30));
imagejpeg($large, "{$tmp}/site/img/large.jpg", 80);
$small = imagecreatetruecolor(200, 100);
imagepng($small, "{$tmp}/site/img/small.png");
// A noisy image well above the 0.1 MB limit of the refused-cases root.
$noise = imagecreatetruecolor(500, 500);
mt_srand(7);
for ($x = 0; $x < 500; $x++) {
    for ($y = 0; $y < 500; $y++) {
        imagesetpixel($noise, $x, $y, mt_rand(0, 0xFFFFFF));
    }
}
imagejpeg($noise, "{$tmp}/site/img/noise.jpg", 95);
$http = "{$tmp}/site/http.json";
// A project clone and the harvest root beside it.
@mkdir("{$tmp}/work/clone/public", 0777, true);
file_put_contents("{$tmp}/work/clone/composer.json", '{}');
copy_tree(FIXTURES . '/root', "{$tmp}/work/acme-harvest");
$clone = "{$tmp}/work/clone";
$root = "{$tmp}/work/acme-harvest";

echo "help and usage\n";
[$code, $out] = run($tmp, ['--help'], null);
check('--help exits 0 and names the three modes', $code === 0 && str_contains($out, 'init') && str_contains($out, 'select') && str_contains($out, '--export-only'));
[$code] = run($tmp, [], null);
check('no argument exits 2', $code === 2);
[$code] = run($tmp, ['fetch'], null);
check('unknown mode exits 2', $code === 2);
[$code, $out] = run($clone, ['run'], null);
check('run without --root exits 2', $code === 2 && str_contains($out, '--root'));

echo "the root stays outside the project clone\n";
[$code, $out] = run($clone, ['init', '--root', 'harvest', '--base-url', 'https://shop.example.test'], null);
check('a root inside the clone: exit 2, the sibling path named', $code === 2 && str_contains($out, 'inside the project clone') && str_contains($out, '<customer>-harvest'));
check('a root inside the clone: no harvest.json written', !is_file("{$clone}/harvest/harvest.json"));
[$code, $out] = run($tmp, ['init', '--root', "{$clone}/public/harvest", '--base-url', 'https://shop.example.test'], null);
check('a root under public/: exit 2', $code === 2);

echo "init\n";
[$code, $out] = run($clone, ['init', '--customer', 'Beta Shop', '--base-url', 'https://beta.example.test/en-gb'], null);
$beta = "{$tmp}/work/beta-shop-harvest";
check('--customer from the clone: root <parent>/beta-shop-harvest (exit 0)', $code === 0 && is_dir($beta) && str_contains($out, 'beta-shop-harvest'));
check('init writes harvest.json, source.php, README.md, fetch-list.md', is_file("{$beta}/harvest.json") && is_file("{$beta}/source.php") && is_file("{$beta}/README.md") && is_file("{$beta}/fetch-list.md"));
$config = json_decode((string) @file_get_contents("{$beta}/harvest.json"), true);
check('harvest.json parses; base_url and storefront from --base-url', is_array($config) && $config['source']['base_url'] === 'https://beta.example.test' && $config['source']['storefront'] === '/en-gb');
check('the adapter template passes php -l', lint("{$beta}/source.php"));
check('harvest.json: a user agent that names the tool, robots.txt obeyed', $config['fetch']['user_agent'] === 'spryker-ai-dev-harvest/1.0 (+https://github.com/spryker-sdk/ai-dev)' && $config['fetch']['ignore_robots'] === false);
check('README opens with the illustrative-demo-data paragraph', str_contains((string) file_get_contents("{$beta}/README.md"), '**illustrative demo data**'));
file_put_contents("{$beta}/README.md", "# kept\n");
[$code, $out] = run($clone, ['init', '--customer', 'Beta Shop', '--base-url', 'https://beta.example.test'], null);
check('a second init keeps existing files', $code === 0 && (string) file_get_contents("{$beta}/README.md") === "# kept\n" && str_contains($out, 'kept: harvest.json, source.php, README.md, fetch-list.md'));

echo "the template adapter on a JSON-LD source\n";
$config['listings'] = [['slug' => '/c/basics', 'max_masters' => 5, 'why' => 'beat 1']];
$config['source']['base_url'] = 'https://shop.example.test';
$config['source']['storefront'] = '/de-de';
$config['fetch']['delay_ms'] = 0;
file_put_contents("{$beta}/harvest.json", json_encode($config));
[$code, $out] = run($clone, ['run', '--root', $beta], $http);
$rows = csv_rows("{$beta}/out/products.csv");
check('template adapter: the JSON-LD product B1 with its price (exit 0)', $code === 0 && count($rows) === 1 && $rows[0]['master'] === 'B1' && $rows[0]['priceGross'] === '19.9' && $rows[0]['currency'] === 'EUR');
check('template adapter: no colour axis, so no variant folder', is_file("{$beta}/out/images/B1/main-1.png"));
check('the report records robots.txt as obeyed by default', str_contains((string) @file_get_contents("{$beta}/out/report.md"), '- robots.txt: obeyed'));
$config['fetch']['ignore_robots'] = true;
file_put_contents("{$beta}/harvest.json", json_encode($config));
[$code, $out] = run($clone, ['run', '--root', $beta], $http);
check('fetch.ignore_robots true: the report and coverage.json record the choice', $code === 0 && str_contains((string) @file_get_contents("{$beta}/out/report.md"), '- robots.txt: ignored (harvest.json fetch.ignore_robots is true)') && (json_decode((string) @file_get_contents("{$beta}/out/coverage.json"), true)['robots']['ignored'] ?? null) === true);
$config['fetch']['ignore_robots'] = 'yes';
file_put_contents("{$beta}/harvest.json", json_encode($config));
[$code, $out] = run($clone, ['run', '--root', $beta], $http);
check('fetch.ignore_robots that is not true or false: exit 2', $code === 2 && str_contains($out, 'fetch.ignore_robots'));

echo "run against the fixture site\n";
[$code, $out] = run($clone, ['run', '--root', $root], $http);
check('exit 1: anomalies to read', $code === 1);
check('output at most 12 lines', count(explode("\n", trim($out))) <= 12);
check('output: masters, records and images', str_contains($out, '4 master(s), 6 record(s)') && str_contains($out, 'images 7 fetched + 0 cached'));
check('output: both heroes found', str_contains($out, 'heroes: 2 of 2 found'));
foreach (['products.json', 'products.csv', 'sizes.csv', 'categories.json', 'relations.json', 'coverage.json', 'report.md', 'editorial/manifest.csv', 'brand/source.csv'] as $file) {
    check("out/{$file} written", is_file("{$root}/out/{$file}"));
}
check('harvest.log holds the requests and the retry', str_contains((string) @file_get_contents("{$root}/harvest.log"), 'retry 1/2 503 https://shop.example.test/de-de/p/J300'));
check('nothing written into the project clone', !is_dir("{$clone}/out") && !is_file("{$clone}/harvest.log") && count(scandir($clone)) === 4);
$rows = csv_rows("{$root}/out/products.csv");
$byKey = array_column($rows, null, 'key');
check('products.csv header is the fixed column list', array_keys($rows[0] ?? []) === ['key', 'master', 'variant', 'name', 'colourCode', 'colourName', 'categoryPath', 'priceGross', 'priceNet', 'currency', 'sizeCount', 'imageCount', 'imageMain', 'hero', 'why', 'inherited', 'url']);
check('hero J100: both colours, the red one from its own page with its own price', ($byKey['J100-red']['priceGross'] ?? '') === '259' && ($byKey['J100-red']['url'] ?? '') === 'https://shop.example.test/de-de/p/J100?c=red');
check('hero J100 navy: two images, main and action roles', ($byKey['J100-navy']['imageCount'] ?? '') === '2' && is_file("{$root}/out/images/J100/navy/main-1.jpg") && is_file("{$root}/out/images/J100/navy/action-1.jpg"));
check('supporting J200: the second colour inherits sizes and price (inherited=1)', ($byKey['J200-grey']['inherited'] ?? '') === '1' && ($byKey['J200-grey']['priceGross'] ?? '') === '129' && ($byKey['J200-grey']['sizeCount'] ?? '') === '1');
check('supporting J200: the third colour is cut by supporting_colours', !isset($byKey['J200-olive']));
check('J300 after one 503: the record is there, no variant level', isset($byKey['J300']) && is_file("{$root}/out/images/J300/main-1.jpg"));
check('J400 (over max_masters) is not fetched', !isset($byKey['J400-x']) && count(array_filter($rows, static fn (array $r): bool => $r['master'] === 'J400')) === 0);
check('hero J900 from hero_urls', isset($byKey['J900-sand']) && $byKey['J900-sand']['hero'] === '1' && str_contains($byKey['J900-sand']['why'], 'the parka'));
$records = json_decode((string) file_get_contents("{$root}/out/products.json"), true);
$navy = array_values(array_filter($records, static fn (array $r): bool => $r['master'] === 'J100' && $r['variant'] === 'navy'))[0];
check('products.json keeps the source label next to the role', $navy['images'][1]['label'] === 'Lifestyle' && $navy['images'][1]['role'] === 'action');
check('products.json: the largest variant is fetched (image_size_rewrite)', str_ends_with($navy['images'][0]['fetched_url'], '_2000.jpg') && str_ends_with($navy['images'][0]['source_url'], '_400.jpg'));
$sizes = csv_rows("{$root}/out/sizes.csv");
check("sizes.csv keyed by the source's variant key", in_array('J100-navy-M', array_column($sizes, 'variantKey'), true));
check('categories.json holds the breadcrumb chains', in_array(['Women', 'Coats'], json_decode((string) file_get_contents("{$root}/out/categories.json"), true), true));
check('relations.json holds J100 → J200', (json_decode((string) file_get_contents("{$root}/out/relations.json"), true)['J100'] ?? []) === ['J200']);
$coverage = json_decode((string) file_get_contents("{$root}/out/coverage.json"), true);
check('coverage: source with storefront, tax basis and date', $coverage['source']['storefront'] === '/de-de' && $coverage['source']['tax_basis'] === 'gross, incl. 19% DE VAT' && $coverage['source']['date'] === date('Y-m-d'));
check('coverage: the listing visited 2 pages', $coverage['visited']['listings'][0]['pages'] === 2);
$caps = array_column($coverage['caps'], 'hit', 'name');
check('coverage: hit caps flagged apart from configured ones', $caps['max_pages_per_listing'] === true && $caps['supporting_colours'] === true && $caps['max_masters /c/jackets'] === true && $caps['images_per_role'] === false);
check('coverage: skipped from harvest.json, failed with the 404 image', $coverage['skipped'][0]['what'] === 'kids range' && in_array('https://cdn.example.test/img/j300-detail_2000.jpg', array_column($coverage['failed'], 'url'), true));
$report = (string) file_get_contents("{$root}/out/report.md");
check('report: anomalies list the hero_urls fallback, the 404 and the hit caps', str_contains($report, 'hero J900 not in any configured listing') && str_contains($report, 'image 404') && str_contains($report, 'cap hit: supporting_colours'));
check('report: the handoff block with the column names of the written files', str_contains($report, '  sku: products.csv:key') && str_contains($report, '  price: products.csv:priceGross (gross, incl. 19% DE VAT)') && str_contains($report, 'variant_axis: colour=products.csv:colourCode, size=sizes.csv:size'));
$manifest = csv_rows("{$root}/out/editorial/manifest.csv");
check('editorial: the wide og:image stored, the 200 px teaser skipped', count($manifest) === 1 && $manifest[0]['url'] === 'https://cdn.example.test/campaign/hero-wide.jpg' && $manifest[0]['width'] === '1200' && str_contains($out, '1 below 800 px skipped'));
check('brand: logo.svg below the origin, source.csv names its URL', is_file("{$root}/out/brand/logo.svg") && str_contains((string) file_get_contents("{$root}/out/brand/source.csv"), 'https://shop.example.test/brand/logo.svg'));
check('report: robots.txt obeyed, with the hosts read and the user agent', str_contains($report, '- robots.txt: obeyed, read for 2 host(s), 0 URL(s) refused') && str_contains($report, '- user agent: spryker-ai-dev-harvest/1.0 (+https://github.com/spryker-sdk/ai-dev)'));
check('coverage: the robots.txt choice and the status of each host', ($coverage['robots']['ignored'] ?? null) === false && ($coverage['robots']['hosts']['https://shop.example.test'] ?? null) === 404);
check('output: the robots.txt choice', str_contains($out, 'robots.txt: obeyed'));

echo "a re-run uses the image cache; --export-only uses no network\n";
[$code, $out] = run($clone, ['run', '--root', $root], $http);
check('second run: every image from the cache', str_contains($out, 'images 0 fetched + 7 cached'));
unlink("{$root}/out/products.csv");
unlink("{$root}/out/report.md");
[$code, $out] = run($clone, ['run', '--root', $root, '--export-only'], "{$tmp}/no-such-map.json");
check('--export-only rebuilds products.csv and report.md', is_file("{$root}/out/products.csv") && is_file("{$root}/out/report.md") && str_contains($out, 'export only: no network request'));
check('--export-only gives the same rows', csv_rows("{$root}/out/products.csv") === $rows);
check('--export-only does not rewrite harvest.log', !str_contains((string) file_get_contents("{$root}/harvest.log"), 'export'));

echo "select\n";
$file = $manifest[0]['file'];
[$code, $out] = run($clone, ['select', '--root', $root, '--file', "editorial/{$file}", '--beat', '01-hero-banner', '--as', 'hero-banner'], null);
$target = "{$root}/out/editorial/selected/01-hero-banner/hero-banner_1200x800.jpg";
check('select: copied with its size in the name (exit 0)', $code === 0 && is_file($target));
$index = csv_rows("{$root}/out/editorial/selected/01-hero-banner/index.csv");
check('select: index.csv maps the file to its page and source URL', count($index) === 1 && $index[0]['url'] === 'https://cdn.example.test/campaign/hero-wide.jpg' && $index[0]['page'] === 'https://shop.example.test/de-de/' && $index[0]['source_file'] === "editorial/{$file}");
[$code] = run($clone, ['select', '--root', $root, '--file', "editorial/{$file}", '--beat', '01-hero-banner', '--as', 'hero-banner'], null);
check('select again: refused (exit 1)', $code === 1);
[$code] = run($clone, ['select', '--root', $root, '--file', "editorial/{$file}", '--beat', '01-hero-banner', '--as', 'hero-banner', '--force'], null);
check('select --force: index.csv still one row', $code === 0 && count(csv_rows("{$root}/out/editorial/selected/01-hero-banner/index.csv")) === 1);
[$code] = run($clone, ['select', '--root', $root, '--file', 'editorial/unknown.jpg', '--beat', '01-hero-banner', '--as', 'x'], null);
check('select of a file not in the manifest: exit 1', $code === 1);
[$code] = run($clone, ['select', '--root', $root, '--file', "editorial/{$file}", '--beat', 'hero', '--as', 'x'], null);
check('select with a beat not <NN>-<slug>: exit 2', $code === 2);

echo "only http and https are fetched\n";
$secret = "{$tmp}/secret.txt";
file_put_contents($secret, 'SECRET-MARKER');
$fileUrl = 'file://' . $secret;
$r = harvest_eval('$state = ["requests" => 0, "budget" => 10, "budget_hit" => false, "log" => [], "anomalies" => [], "failed" => [], "caps_hit" => []];'
    . ' $a = hv_fetch([' . var_export($fileUrl, true) . ', "ftp://cdn.example.test/x.jpg", "https://cdn.example.test/img/r1-main.jpg"], ["delay_ms" => 0], $state);'
    . ' echo json_encode(["requests" => $state["requests"], "anomalies" => $state["anomalies"], "answers" => array_map(static fn (array $x): array => ["status" => $x["status"], "body" => strlen($x["body"]) > 0 && !mb_check_encoding($x["body"], "UTF-8") ? "(binary)" : $x["body"]], $a)]);', $http);
check('hv_fetch: a file:// and an ftp:// URL cost no request of the budget', ($r['requests'] ?? null) === 1);
check('hv_fetch: each refused URL gives an anomaly line with the URL', count(array_filter($r['anomalies'] ?? [], static fn (string $l): bool => str_contains($l, $fileUrl))) === 1 && count(array_filter($r['anomalies'] ?? [], static fn (string $l): bool => str_contains($l, 'ftp://cdn.example.test/x.jpg'))) === 1);
check('hv_fetch: a refused URL answers with no body', ($r['answers'][$fileUrl]['body'] ?? 'x') === '' && ($r['answers'][$fileUrl]['status'] ?? -1) === 0);
check('hv_fetch: the https URL is still fetched', ($r['answers']['https://cdn.example.test/img/r1-main.jpg']['status'] ?? 0) === 200);
$r = harvest_eval('echo json_encode(hv_fetch_network([' . var_export($fileUrl, true) . '], []));', null);
check('hv_fetch_network (curl): a file:// URL is not read', !str_contains((string) ($r[$fileUrl]['body'] ?? 'SECRET-MARKER'), 'SECRET-MARKER') && ($r[$fileUrl]['error'] ?? null) !== null);
$r = harvest_eval('echo json_encode(hv_fetch_stream([' . var_export($fileUrl, true) . '], []));', null);
check('hv_fetch_stream (no curl): a file:// URL is not read', !str_contains((string) ($r[$fileUrl]['body'] ?? 'SECRET-MARKER'), 'SECRET-MARKER') && ($r[$fileUrl]['error'] ?? null) !== null);
// A local server on 127.0.0.1. Each request appends "<path> <user agent>" to hits.log.
$port = 18000 + getmypid() % 1000;
@mkdir("{$tmp}/server", 0777, true);
$hits = "{$tmp}/server/hits.log";
file_put_contents("{$tmp}/server/router.php", '<?php
$uri = $_SERVER["REQUEST_URI"];
file_put_contents(' . var_export($hits, true) . ', $uri . " " . ($_SERVER["HTTP_USER_AGENT"] ?? "") . "\n", FILE_APPEND);
$redirects = ["/redirect" => ' . var_export($fileUrl, true) . ', "/hop" => "/page", "/to-metadata" => "http://169.254.169.254/latest/meta-data/", "/to-private" => "http://10.0.0.1/", "/to-ula" => "http://[fd00::1]/", "/hop-to-secret" => "/secret"];
if (isset($redirects[$uri])) {
    header("Location: " . $redirects[$uri], true, 302);
    return true;
}
if ($uri === "/robots.txt") {
    echo "User-agent: *\nDisallow: /page\n\nUser-agent: spryker-ai-dev-harvest\nDisallow: /secret\n";
    return true;
}
if ($uri === "/big") {
    // 5 MB of text; gzip-encoded (about 5 KB on the wire) when the client accepts it.
    $body = str_repeat("a", 5 * 1048576);
    if (str_contains($_SERVER["HTTP_ACCEPT_ENCODING"] ?? "", "gzip")) {
        header("Content-Encoding: gzip");
        $body = gzencode($body);
    }
    echo $body;
    return true;
}
echo "PAGE";
return true;
');
// A raw server that sends the headers at once and then one byte each 0.2 s for 4 s (php -S buffers the body).
file_put_contents("{$tmp}/server/drip.php", '<?php
$server = stream_socket_server("tcp://127.0.0.1:" . $argv[1]);
while ($client = @stream_socket_accept($server, 60)) {
    fread($client, 8192);
    fwrite($client, "HTTP/1.0 200 OK\r\nContent-Type: text/plain\r\n\r\n");
    for ($i = 0; $i < 20 && @fwrite($client, "x") !== false; $i++) {
        usleep(200000);
    }
    fclose($client);
}
');
file_put_contents($hits, '');
$server = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, "{$tmp}/server/router.php"], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $serverPipes, null, ['PATH' => (string) getenv('PATH'), 'PHP_CLI_SERVER_WORKERS' => '4']);
$drip = proc_open([PHP_BINARY, "{$tmp}/server/drip.php", (string) ($port + 1)], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $dripPipes);
for ($i = 0; $i < 50 && (@fsockopen('127.0.0.1', $port) === false || @fsockopen('127.0.0.1', $port + 1) === false); $i++) {
    usleep(100000);
}
$local = "http://127.0.0.1:{$port}";
$dripUrl = 'http://127.0.0.1:' . ($port + 1) . '/drip';
$allowLoopback = ['AIDEV_HOOK_TEST' => '1', 'SPRYKER_HARVEST_ALLOW_LOOPBACK' => '1'];
$hitCount = static fn (): int => count(file($hits, FILE_IGNORE_NEW_LINES) ?: []);

echo "loopback, private and link-local addresses are refused at every hop\n";
foreach (['no seam variable' => [], 'AIDEV_HOOK_TEST=1 only' => ['AIDEV_HOOK_TEST' => '1'], 'the loopback flag only' => ['SPRYKER_HARVEST_ALLOW_LOOPBACK' => '1']] as $label => $env) {
    foreach (['hv_fetch_network' => 'curl', 'hv_fetch_stream' => 'no curl'] as $fn => $kind) {
        $before = $hitCount();
        $r = harvest_eval('echo json_encode(' . $fn . '([' . var_export("{$local}/page", true) . ', "http://localhost:' . $port . '/page"], ["timeout_s" => 5]));', null, $env);
        check("{$fn} ({$kind}), {$label}: 127.0.0.1 and localhost are refused before a request", str_contains((string) ($r["{$local}/page"]['error'] ?? ''), 'a loopback address') && str_contains((string) ($r["http://localhost:{$port}/page"]['error'] ?? ''), 'a loopback address') && ($r["{$local}/page"]['refused'] ?? false) === true && $hitCount() === $before);
    }
}
foreach (['hv_fetch_network' => 'curl', 'hv_fetch_stream' => 'no curl'] as $fn => $label) {
    $redirect = "{$local}/redirect";
    $hop = "{$local}/hop";
    $r = harvest_eval('echo json_encode(' . $fn . '([' . var_export($redirect, true) . ', ' . var_export($hop, true) . '], ["timeout_s" => 5]));', null, $allowLoopback);
    check("{$fn} ({$label}): a redirect to file:// is not followed", !str_contains((string) ($r[$redirect]['body'] ?? 'SECRET-MARKER'), 'SECRET-MARKER') && ($r[$redirect]['status'] ?? 200) !== 200 && ($r[$redirect]['refused'] ?? false) === true);
    check("{$fn} ({$label}): a redirect to http is followed", ($r[$hop]['status'] ?? 0) === 200 && ($r[$hop]['body'] ?? '') === 'PAGE');
    $urls = ["{$local}/to-metadata" => 'a link-local address', "{$local}/to-private" => 'a private address', "{$local}/to-ula" => 'a private address'];
    $r = harvest_eval('echo json_encode(' . $fn . '(' . var_export(array_keys($urls), true) . ', ["timeout_s" => 5]));', null, $allowLoopback);
    foreach ($urls as $url => $kind) {
        check("{$fn} ({$label}): a redirect from the allowed loopback server to " . substr($url, strlen($local)) . " is refused at the hop ({$kind})", ($r[$url]['refused'] ?? false) === true && str_contains((string) ($r[$url]['error'] ?? ''), $kind) && ($r[$url]['body'] ?? 'x') === '');
    }
}

echo "a download stops at the byte cap and at the total timeout\n";
foreach (['hv_fetch_network' => 'curl', 'hv_fetch_stream' => 'no curl'] as $fn => $label) {
    $r = harvest_eval('$a = ' . $fn . '([' . var_export("{$local}/big", true) . '], ["timeout_s" => 10, "max_bytes" => 100000]); echo json_encode(["a" => $a, "peak" => memory_get_peak_usage()]);', null, $allowLoopback);
    check("{$fn} ({$label}): a 5 MB body (gzip for curl) over a 100 KB cap is refused, no body kept", ($r['a']["{$local}/big"]['refused'] ?? false) === true && str_contains((string) ($r['a']["{$local}/big"]['error'] ?? ''), 'larger than') && ($r['a']["{$local}/big"]['body'] ?? 'x') === '');
    check("{$fn} ({$label}): the capped download stays small in memory", ($r['peak'] ?? PHP_INT_MAX) < 4 * 1048576);
    $start = microtime(true);
    $r = harvest_eval('echo json_encode(' . $fn . '([' . var_export($dripUrl, true) . '], ["timeout_s" => 1]));', null, $allowLoopback);
    $elapsed = microtime(true) - $start;
    check("{$fn} ({$label}): a server that sends one byte each 0.2 s stops at the total timeout of 1 s", $elapsed < 3.0 && ($r[$dripUrl]['status'] ?? -1) === 0 && str_contains((string) ($r[$dripUrl]['error'] ?? ''), 'total timeout'));
}

echo "robots.txt and the user agent on the network path\n";
file_put_contents($hits, '');
$r = harvest_eval('$state = ["requests" => 0, "budget" => 10, "budget_hit" => false, "log" => [], "anomalies" => [], "failed" => [], "caps_hit" => []];'
    . ' $a = hv_fetch([' . var_export("{$local}/page", true) . ', ' . var_export("{$local}/secret", true) . ', ' . var_export("{$local}/hop-to-secret", true) . '], ["delay_ms" => 0, "timeout_s" => 5], $state);'
    . ' echo json_encode(["answers" => $a, "state" => $state]);', null, $allowLoopback);
$log = (string) @file_get_contents($hits);
check('robots.txt: the group of the tool name is used, not "*" (/page is fetched)', ($r['answers']["{$local}/page"]['status'] ?? 0) === 200);
check('robots.txt: /secret, disallowed for the tool name, is refused with no request', ($r['answers']["{$local}/secret"]['refused'] ?? false) === true && !str_contains($log, "/secret "));
check('robots.txt: a redirect to a disallowed path is refused at the hop', str_contains((string) ($r['answers']["{$local}/hop-to-secret"]['error'] ?? ''), "a redirect to {$local}/secret: disallowed by"));
check('robots.txt: read once for the host', substr_count($log, '/robots.txt ') === 1);
check('robots.txt: refused URLs are anomalies', count(array_filter($r['state']['anomalies'] ?? [], static fn (string $l): bool => str_contains($l, 'robots.txt'))) === 2);
check('user agent: the default names the tool and the repository', str_contains($log, '/page spryker-ai-dev-harvest/1.0 (+https://github.com/spryker-sdk/ai-dev)'));
proc_terminate($server);
proc_close($server);
proc_terminate($drip);
proc_close($drip);

echo "robots.txt through the test seam\n";
$robotsMap = "{$tmp}/robots-http.json";
file_put_contents($robotsMap, json_encode([
    'https://r.example.test/robots.txt' => ['body' => "# shop\nUser-agent: *\nDisallow: /account\nDisallow: /search?\nAllow: /account/public\nDisallow: /*.pdf$\n", 'type' => 'text/plain'],
    'https://r.example.test/p/1' => ['body' => 'P1'],
    'https://r.example.test/account/orders' => ['body' => 'ORDERS'],
    'https://r.example.test/account/public' => ['body' => 'PUBLIC'],
    'https://r.example.test/search?q=x' => ['body' => 'SEARCH'],
    'https://r.example.test/doc.pdf' => ['body' => 'PDF'],
    'https://down.example.test/robots.txt' => ['status' => 503, 'fail' => 9],
    'https://down.example.test/p/1' => ['body' => 'P1'],
    'https://open.example.test/p/1' => ['body' => 'P1'],
]));
$robotsCall = static fn (string $ignore): mixed => harvest_eval('$state = ["requests" => 0, "budget" => 20, "budget_hit" => false, "log" => [], "anomalies" => [], "failed" => [], "caps_hit" => []];'
    . ' $a = hv_fetch(["https://r.example.test/p/1", "https://r.example.test/account/orders", "https://r.example.test/account/public", "https://r.example.test/search?q=x", "https://r.example.test/doc.pdf", "https://down.example.test/p/1", "https://open.example.test/p/1"], ["delay_ms" => 0, "retries" => 0, "ignore_robots" => ' . $ignore . '], $state);'
    . ' echo json_encode(["status" => array_map(static fn (array $x): int => $x["status"], $a), "requests" => $state["requests"], "anomalies" => $state["anomalies"]]);', $robotsMap);
$r = $robotsCall('false');
check('robots: an allowed path is fetched; Allow of a longer path wins over Disallow', ($r['status']['https://r.example.test/p/1'] ?? 0) === 200 && ($r['status']['https://r.example.test/account/public'] ?? 0) === 200);
check('robots: Disallow of a path, of a query and of a $ pattern refuses the URL', ($r['status']['https://r.example.test/account/orders'] ?? -1) === 0 && ($r['status']['https://r.example.test/search?q=x'] ?? -1) === 0 && ($r['status']['https://r.example.test/doc.pdf'] ?? -1) === 0);
check('robots: a robots.txt that answers 503 refuses every path of the host; a 404 allows every path', ($r['status']['https://down.example.test/p/1'] ?? -1) === 0 && ($r['status']['https://open.example.test/p/1'] ?? 0) === 200);
check('robots: the refused URLs cost no request of the budget and are anomalies', ($r['requests'] ?? 0) === 3 && count(array_filter($r['anomalies'] ?? [], static fn (string $l): bool => str_contains($l, 'robots.txt'))) === 4);
$r = $robotsCall('true');
check('robots: fetch.ignore_robots true fetches every URL', count(array_filter($r['status'] ?? [], static fn (int $s): bool => $s === 200)) === 7);

echo "fetched files are checked before they are written\n";
$refused = "{$tmp}/work/refused-harvest";
copy_tree(FIXTURES . '/root-refused', $refused);
copy(FIXTURES . '/root/source.php', "{$refused}/source.php");
[$code, $out] = run($clone, ['run', '--root', $refused], $http);
$report = (string) @file_get_contents("{$refused}/out/report.md");
$coverage = json_decode((string) @file_get_contents("{$refused}/out/coverage.json"), true);
check('run with refused files: exit 1', $code === 1);
check('the readable image under the limit is written', is_file("{$refused}/out/images/R1/main-1.jpg"));
check('an image URL whose body is not an image: not written, anomaly with the reason', !is_file("{$refused}/out/images/R1/main-2.jpg") && str_contains($report, 'not a readable image') && str_contains($report, 'https://cdn.example.test/img/r1-fake.jpg'));
check('an image above max_file_mb: not written, anomaly with the size', !is_file("{$refused}/out/images/R1/main-3.jpg") && preg_match('/larger than 0\.1 MB[^\n]*r1-noise\.jpg/', $report) === 1);
check('file:// and ftp:// image URLs from the page: anomaly, no request', str_contains($report, 'file:///etc/hosts') && str_contains($report, 'ftp://cdn.example.test/img/r1-ftp.jpg') && count(glob("{$refused}/out/images/R1/*") ?: []) === 1);
check('the refused URLs are in coverage.json failed', count(array_filter($coverage['failed'] ?? [], static fn (array $f): bool => in_array($f['url'], ['file:///etc/hosts', 'https://cdn.example.test/img/r1-fake.jpg'], true))) === 2);
check('the request count leaves the refused schemes out', ($coverage['requests'] ?? 0) === 12);
check('an editorial file that is not an image: not written, not in the manifest', !is_dir("{$refused}/out/editorial") || count(glob("{$refused}/out/editorial/*.jpg") ?: []) === 0);
check('an editorial file that is not an image: anomaly with the URL', str_contains($report, 'https://cdn.example.test/campaign/fake-hero.jpg') && str_contains($report, 'file:///etc/passwd'));
check('brand: a plain SVG and a WOFF2 font are written', is_file("{$refused}/out/brand/logo-safe.svg") && is_file("{$refused}/out/brand/brand.woff2"));
check('brand: an SVG with a script or an event attribute is refused', !is_file("{$refused}/out/brand/logo-script.svg") && !is_file("{$refused}/out/brand/logo-onload.svg") && substr_count($report, 'SVG with a script') === 2);
check('brand: a text file is refused', !is_file("{$refused}/out/brand/readme.txt") && str_contains($report, 'https://shop.example.test/brand/readme.txt'));
check('brand: source.csv lists only the written files', ($rows = csv_rows("{$refused}/out/brand/source.csv")) !== [] && array_column($rows, 'file') === ['logo-safe.svg', 'brand.woff2']);
check('the run output names the anomalies', str_contains($out, 'anomalies:'));

echo "configuration errors\n";
$bad = "{$tmp}/work/bad-harvest";
@mkdir($bad, 0777, true);
[$code, $out] = run($clone, ['run', '--root', $bad], $http);
check('no harvest.json: exit 2', $code === 2 && str_contains($out, 'harvest.json'));
file_put_contents("{$bad}/harvest.json", '{"source": {"base_url": "https://shop.example.test"}}');
[$code, $out] = run($clone, ['run', '--root', $bad], $http);
check('no source.php: exit 2', $code === 2 && str_contains($out, 'source.php'));
file_put_contents("{$bad}/source.php", "<?php return ['listing' => 1];");
[$code] = run($clone, ['run', '--root', $bad], $http);
check('an adapter without callables: exit 2', $code === 2);
file_put_contents("{$bad}/harvest.json", '{"source": {"base_url": "ftp://x"}}');
[$code] = run($clone, ['run', '--root', $bad], $http);
check('a base_url that is not http(s): exit 2', $code === 2);

echo "verify\n";
$vRoot = $tmp . '/verify-root';
$vCwd = $tmp . '/verify-cwd';
@mkdir($vRoot . '/out/editorial/selected/01-hero', 0777, true);
@mkdir($vCwd . '/.ai-dev', 0777, true);
file_put_contents($vRoot . '/out/products.json', '[{"name":"Trail Runner Pro","colourName":"Red"}]');
file_put_contents($vRoot . '/out/categories.json', '[["Shoes","Running"]]');
file_put_contents($vRoot . '/out/editorial/manifest.csv', "file,page,url\nhero.jpg,home,https://x/hero.jpg\n");
file_put_contents($vRoot . '/out/editorial/selected/01-hero/index.csv', "file,url\nhero-banner_1200x400.jpg,https://x/hero.jpg\n");
file_put_contents($vRoot . '/README.md', "# Harvest\n\n## Gaps\n- Blue colour of Trail Runner Pro: the source has only red.\n\n## Coverage\nx\n");
file_put_contents($vCwd . '/.ai-dev/demo-prep.md', "## Needs\n### B1 — Show a runner\nproducts: Trail Runner Pro\ncategories: Running\nfacets: Red\nblocks: \"Run further\"\nimagery: hero-banner\n\n## Decision log\n");
file_put_contents($vRoot . '/out/products.json', '[{"name":"Trail Runner Pro","colourName":"Red","copy":"Run further"}]');
[$code, $out] = run($vCwd, ['verify', '--root', $vRoot], null);
check('verify: product, category, facet, block and image all in the harvest -> exit 0', $code === 0 && str_contains($out, '5 need item(s)') && str_contains($out, '0 uncovered'));
file_put_contents($vCwd . '/.ai-dev/demo-prep.md', "## Needs\n### B1 — Show a runner\nproducts: Trail Runner Pro, Blue colour of Trail Runner Pro, Summer Sandal\ncategories: Running, Sandals\n");
[$code, $out] = run($vCwd, ['verify', '--root', $vRoot], null);
check('verify: an item on the gap list is covered; items in neither place are named, exit 1', $code === 1 && str_contains($out, '1 on the gap list') && str_contains($out, 'uncovered product (beat B1): Summer Sandal') && str_contains($out, 'uncovered category (beat B1): Sandals') && is_file($vRoot . '/out/coverage-check.txt'));
file_put_contents($vCwd . '/.ai-dev/demo-prep.md', "## Needs\nno beats\n");
[$code] = run($vCwd, ['verify', '--root', $vRoot], null);
check('verify: a needs list with no items -> exit 2', $code === 2);

$needs = static fn (string $body) => file_put_contents($vCwd . '/.ai-dev/demo-prep.md', "## Needs\n### B1 — x\n" . $body . "\n");
$hv = $tmp . '/verify-exact';
@mkdir($hv . '/out/editorial/selected/01-home', 0777, true);
file_put_contents($hv . '/out/products.json', '[{"key":"J100","name":"Trail Runner Kids","url":"https://shop.example/trail-runner-kids","categoryPath":"Shoes > Kids"}]');
file_put_contents($hv . '/out/categories.json', '[{"name":"Kids shoes","path":"shoes/kids"}]');
foreach (["products: Trail Runner\ncategories: Shoes", "products: Kids", "facets: name", "categories: Kids"] as $body) {
    $needs($body);
    [$code, $out] = run($vCwd, ['verify', '--root', $hv], null);
    check('verify: a part of a value or a JSON key is not covered (' . str_replace("\n", ' / ', $body) . ')', $code === 1 && str_contains($out, '0 covered'));
}
$needs("products: Trail Runner Kids, J100\ncategories: Kids shoes, shoes/kids, Shoes > Kids");
[$code, $out] = run($vCwd, ['verify', '--root', $hv], null);
check('verify: whole values of name, key, category name and path, and a product breadcrumb are covered', $code === 0 && str_contains($out, '5 covered'));
$needs("products: Trail Runner Kids\n**categories:** Hiking boots");
[$code, $out] = run($vCwd, ['verify', '--root', $hv], null);
check('verify: a bold key `**categories:**` is read and its item checked', $code === 1 && str_contains($out, 'uncovered category (beat B1): Hiking boots'));
$needs("- **products**: Hiking boots");
[$code, $out] = run($vCwd, ['verify', '--root', $hv], null);
check('verify: a bold list key `- **products**:` is read', $code === 1 && str_contains($out, 'uncovered product (beat B1): Hiking boots'));
file_put_contents($hv . '/README.md', "# Harvest\n\n## gaps\n- Hiking boots: not on the source site\n");
$needs("products: Hiking boots");
[$code, $out] = run($vCwd, ['verify', '--root', $hv], null);
check('verify: a lower-case `## gaps` heading is read', $code === 0 && str_contains($out, '1 on the gap list'));
$needs("products: Hiking");
[$code] = run($vCwd, ['verify', '--root', $hv], null);
check('verify: a part of a gap name is not on the gap list', $code === 1);
file_put_contents($hv . '/out/editorial/selected/01-home/index.csv', "file,url\nhero_1600x900.jpg,https://x/hero.jpg\n");
$needs("imagery: hero 16:9");
[$code, $out] = run($vCwd, ['verify', '--root', $hv], null);
check('verify: an image need with a ratio is compared by its what part', $code === 0);
$needs("imagery: hero banner 16:9");
[$code] = run($vCwd, ['verify', '--root', $hv], null);
check('verify: an image need whose what differs from the selected file is uncovered', $code === 1);
file_put_contents($vCwd . '/.ai-dev/demo-prep.md', "## Needs\n### B1: x\nproducts: Trail Runner Kids\n");
[$code, $out] = run($vCwd, ['verify', '--root', $hv], null);
check('verify: the beat id without a trailing colon', $code === 0 && is_file($hv . '/out/coverage-check.txt'));
$needs("products: Bolt boot, \"Trail Runner Kids\" (navy), Summer Sandal");
[$code, $out] = run($vCwd, ['verify', '--root', $hv], null);
check('verify: one quoted part does not drop the unquoted items', $code === 1 && str_contains($out, '1 covered') && str_contains($out, 'uncovered product (beat B1): Bolt boot') && str_contains($out, 'uncovered product (beat B1): Summer Sandal'));
$needs("blocks: \"Kids, run further\"");
file_put_contents($hv . '/out/categories.json', '[{"name":"Kids shoes","path":"shoes/kids","copy":"Kids, run further today"}]');
[$code, $out] = run($vCwd, ['verify', '--root', $hv], null);
check('verify: a comma inside quotes stays in the item', $code === 0 && str_contains($out, '1 need item(s)'));
file_put_contents($hv . '/out/products.json', '[{"key":"J100","name":"Trail Runner Kids"},{"key":"K200","name":"Куртка Герой"},{"key":"T300","name":"山 ジャケット"}]');
$needs("products: Куртка Герой, 山 ジャケット\ncategories: Kids shoes");
[$code, $out] = run($vCwd, ['verify', '--root', $hv], null);
check('verify: items in Cyrillic and CJK are compared by their letters', $code === 0 && str_contains($out, '3 covered'));
$needs("products: Куртка Злодей");
[$code, $out] = run($vCwd, ['verify', '--root', $hv], null);
check('verify: a Cyrillic item not in the harvest is named', $code === 1 && str_contains($out, 'uncovered product (beat B1): Куртка Злодей'));
file_put_contents($hv . '/out/products.json', '[{"key":"J100","name":"Trail Runner Kids","url":"https://shop.example/trail-runner-kids","categoryPath":"Shoes > Kids"}]');
file_put_contents($hv . '/out/categories.json', '[{"name":"Kids shoes","path":"shoes/kids"}]');

// the harvest output as the run writes it: master, variant, breadcrumb, sizes; products.csv key = master-variant
$rh = $tmp . '/verify-real';
@mkdir($rh . '/out', 0777, true);
file_put_contents($rh . '/out/products.json', json_encode([['master' => 'J100', 'variant' => 'navy', 'name' => 'Hero Jacket', 'colourName' => 'Navy', 'breadcrumb' => ['Women', 'Jackets'], 'details' => ['Material' => 'Wool'], 'currency' => 'EUR', 'sizes' => [['key' => 'J100-navy-S', 'size' => 'S']], 'images' => [['label' => 'Lifestyle', 'role' => 'action']]]]));
file_put_contents($rh . '/out/products.csv', "key,master,variant,name\nJ100-navy,J100,navy,Hero Jacket\n");
file_put_contents($rh . '/out/categories.json', '[["Women","Jackets"],["Men","Jackets"]]');
$cases = [
    'before phase 5 (names)' => "story: Anna buys a jacket\nproducts: Hero Jacket\ncategories: Jackets\nfacets: Navy, S, Wool",
    'after phase 5 (SKUs, keys, paths)' => "actor: anna@acme.example\nproducts: J100, J100-navy\ncategories: Women > Jackets, women/jackets",
    'prose lines around the key lines' => "Important: show the cart first\nSource: https://shop.example.test/p/J100\nproducts: Hero Jacket",
];
foreach ($cases as $name => $body) {
    $needs($body);
    [$code, $out] = run($vCwd, ['verify', '--root', $rh], null);
    check("verify, harvest as written by the run: {$name} -> exit 0", $code === 0 && str_contains($out, '0 uncovered') && !str_contains($out, 'not read'));
}
foreach (['facets: Lifestyle' => 'an image label as facet', 'facets: EUR' => 'the currency as facet', 'products: J100-navy-S' => 'a size key as product'] as $body => $name) {
    $needs($body);
    [$code] = run($vCwd, ['verify', '--root', $rh], null);
    check("verify: {$name} is not covered", $code === 1);
}
$needs("products: Hero Jacket\nStock: 5 per size\nPage: the product page\nKey facts: warm\nProduct list: see above\nprodcts: x");
[$code, $out] = run($vCwd, ['verify', '--root', $rh], null);
check('verify: lines with other keys are prose, read in silence', $code === 0 && str_contains($out, '1 need item(s)'));
foreach ([
    'products: Hero Jacket (navy and red, sizes S–M, €249)' => '1 covered',
    "categories: Jackets (2 products), Women > Jackets" => '2 covered',
    'facets: colour: Navy; size: S' => '2 covered',
    'facets: Colour (Navy), Size (S)' => '2 covered',
    'products: Hero Jacket (navy, red); J100-navy' => '2 covered',
] as $body => $want) {
    $needs($body);
    [$code, $out] = run($vCwd, ['verify', '--root', $rh], null);
    check("verify: an item with attributes in brackets or a facet with values: {$body}", $code === 0 && str_contains($out, $want));
}
$needs('facets: colour: Navy, Purple');
[$code, $out] = run($vCwd, ['verify', '--root', $rh], null);
check('verify: a facet value not harvested is uncovered, named by its value', $code === 1 && str_contains($out, 'uncovered facet (beat B1): Purple'));
foreach (["- B1 needs Hiking boots — the source has none; options: …", "Hiking boots: the source has none", "- Hiking boots: none; 1. drop 2. change 3. state"] as $line) {
    file_put_contents($rh . '/README.md', "# Harvest\n\n## Gaps\n{$line}\n");
    $needs('products: Hiking boots');
    [$code, $out] = run($vCwd, ['verify', '--root', $rh], null);
    check('verify: gap line form "' . mb_substr($line, 0, 30) . '…" is on the gap list', $code === 0 && str_contains($out, '1 on the gap list'));
}

echo "the script itself\n";
$script = (string) file_get_contents(SCRIPT_DIR . '/harvest.php');
check('the test seam is named in the script header', str_contains($script, 'SPRYKER_HARVEST_HTTP'));
// Only the seam function runs in the child process: no fetch, no network.
check('SPRYKER_HARVEST_HTTP without AIDEV_HOOK_TEST=1 is ignored', harvest_eval('echo json_encode(hv_fixture() === null);', null, ['SPRYKER_HARVEST_HTTP' => $http]) === true);
check('SPRYKER_HARVEST_HTTP with AIDEV_HOOK_TEST=1 is used', harvest_eval('echo json_encode(hv_fixture() !== null);', null, ['SPRYKER_HARVEST_HTTP' => $http, 'AIDEV_HOOK_TEST' => '1']) === true);
check('no cookie or authorization header is sent', stripos($script, 'Cookie:') === false && stripos($script, 'Authorization:') === false);
require_once SCRIPT_DIR . '/harvest.php';
check('gap list: a name with "Å" (byte 0x85) stays one line', hv_gap_names("## Gaps\n- Århus: none\n") === ['århus']);

echo "address kinds\n";
$kinds = [
    '127.0.0.1' => 'loopback', '127.8.9.10' => 'loopback', '::1' => 'loopback', '::ffff:127.0.0.1' => 'loopback',
    '10.1.2.3' => 'private', '172.16.0.1' => 'private', '172.31.255.255' => 'private', '192.168.1.1' => 'private', '100.64.0.1' => 'private', 'fd00::1' => 'private', '::ffff:10.0.0.1' => 'private', '64:ff9b::a00:1' => 'private', '2002:c0a8:101::1' => 'private',
    '169.254.169.254' => 'link-local', 'fe80::1' => 'link-local',
    '0.0.0.0' => 'reserved', '::' => 'reserved', '224.0.0.1' => 'reserved', '255.255.255.255' => 'reserved', 'ff02::1' => 'reserved',
    '93.184.216.34' => null, '172.32.0.1' => null, '8.8.8.8' => null, '2606:4700::1111' => null, '::ffff:8.8.8.8' => null,
];
$wrong = array_filter($kinds, static fn (?string $kind, string $ip): bool => hv_address_kind($ip) !== $kind, ARRAY_FILTER_USE_BOTH);
check('hv_address_kind: IPv4 and IPv6 loopback, private, link-local and reserved ranges; public addresses pass' . ($wrong === [] ? '' : ' (wrong: ' . implode(', ', array_keys($wrong)) . ')'), $wrong === []);
putenv('AIDEV_HOOK_TEST=1');
putenv('SPRYKER_HARVEST_ALLOW_LOOPBACK=1');
check('the loopback seam allows loopback only, not a private or link-local address', hv_address_refusal('http://127.0.0.1/') === null && hv_address_refusal('http://[::1]/') === null && hv_address_refusal('http://10.0.0.1/') !== null && hv_address_refusal('http://169.254.169.254/') !== null);
putenv('AIDEV_HOOK_TEST');
putenv('SPRYKER_HARVEST_ALLOW_LOOPBACK');
check('hv_address_refusal: an IPv6 literal in brackets is checked', str_contains((string) hv_address_refusal('http://[::1]:8080/x'), 'a loopback address') && str_contains((string) hv_address_refusal('https://[fe80::1]/'), 'a link-local address'));

echo "SVG and pixel checks\n";
$svg = static fn (string $inner): string => '<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink">' . $inner . '</svg>';
foreach ([
    '<a href="&#106;avascript:alert(1)"><text>x</text></a>' => 'an entity-encoded javascript: href',
    '<a><animate attributeName="href" values="&#x6A;avascript:alert(1)"/></a>' => 'an entity-encoded javascript: in animate values',
    '<a href="java&#x09;script:alert(1)">x</a>' => 'a tab inside the scheme',
    '<use href="https://evil.example/x.svg#a"/>' => 'an external use href',
    '<use xlink:href="//evil.example/x.svg#a"/>' => 'an external xlink:href',
    '<image href="data:image/svg+xml;base64,AAAA"/>' => 'a data: image href',
    '<rect o&#110;load="x"/>' => 'an encoded event attribute name',
    '&#x3C;script>alert(1)&#x3C;/script>' => 'an encoded script element',
] as $inner => $name) {
    check("SVG refused: {$name}", hv_refuse_reason($svg($inner), 1048576, true) !== null);
}
check('SVG kept: fragment links (href and xlink:href) and plain shapes', hv_refuse_reason($svg('<defs><path id="a" d="M0 0h1"/></defs><use href="#a"/><use xlink:href="#a"/><rect width="1" height="1"/>'), 1048576, true) === null);
$pngChunk = static fn (string $type, string $data): string => pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
$hugePng = "\x89PNG\r\n\x1a\n" . $pngChunk('IHDR', pack('NNCCCCC', 30000, 30000, 8, 2, 0, 0, 0)) . $pngChunk('IDAT', (string) gzcompress('')) . $pngChunk('IEND', '');
check('an image whose header says 30000x30000 is refused before it is written (GD would need about 3.6 GB)', str_contains((string) hv_refuse_reason($hugePng, 1048576, false), '30000x30000 pixels, more than 40 million'));

exec('rm -rf ' . escapeshellarg($tmp));
echo "\n{$count} checks, {$failures} failed\n";
exit($failures === 0 ? 0 : 1);

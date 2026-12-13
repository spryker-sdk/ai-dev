<?php

declare(strict_types=1);

/** Zero-dependency tests for verifier-data.php. Run: php tests/plugins/spryker-ai-dev-sdk/skills/boot-and-verify/scripts/verifier-data.test.php */

const SCRIPT = __DIR__ . '/../../../../../../plugins/spryker-ai-dev-sdk/skills/boot-and-verify/scripts/verifier-data.php';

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

function read_json(string $file): array
{
    return is_file($file) && !is_link($file) ? (json_decode((string)file_get_contents($file), true) ?: []) : [];
}

/**
 * Runs the copy of the script in <project>/<folder>/verifier-data.php with only the given environment.
 *
 * @return array{0: int, 1: string} exit code, combined output
 */
function run_data(string $scriptFile, array $env, array $args = []): array
{
    $process = proc_open(
        array_merge([PHP_BINARY, $scriptFile], $args),
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        dirname($scriptFile, 2),
        array_merge(['PATH' => (string)getenv('PATH')], $env)
    );
    $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return [proc_close($process), (string)$output];
}

/**
 * Runs the script from stdin as in the cli container: `php -- <args> < verifier-data.php`.
 *
 * @return array{0: int, 1: string, 2: string} exit code, stdout, stderr
 */
function run_stdin(string $cwd, array $env, array $args): array
{
    $process = proc_open(
        array_merge([PHP_BINARY, '--'], $args),
        [0 => ['file', SCRIPT, 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        $cwd,
        array_merge(['PATH' => (string)getenv('PATH')], $env)
    );
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return [proc_close($process), (string)$stdout, (string)$stderr];
}

/** A SQLite database with the store tables of the dynamic-store schema, or of a schema without the relation tables. */
function make_database(string $file, bool $relations): void
{
    @unlink($file);
    $pdo = new PDO('sqlite:' . $file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->exec('CREATE TABLE spy_locale (id_locale INTEGER PRIMARY KEY, locale_name VARCHAR(5), is_active BOOLEAN)');
    $pdo->exec("INSERT INTO spy_locale VALUES (1, 'de_DE', 1), (2, 'en_US', 1), (3, 'fr_FR', 1)");
    $pdo->exec('CREATE TABLE spy_currency (id_currency INTEGER PRIMARY KEY, name VARCHAR(255), code VARCHAR(5), symbol VARCHAR(255))');
    $pdo->exec("INSERT INTO spy_currency VALUES (1, 'Euro', 'EUR', 'E'), (2, 'Swiss Franc', 'CHF', 'F'), (3, 'Dollar', 'USD', 'D')");
    if (!$relations) {
        $pdo->exec('CREATE TABLE spy_store (id_store INTEGER PRIMARY KEY, name VARCHAR(255))');
        $pdo->exec("INSERT INTO spy_store VALUES (1, 'DE'), (2, 'AT')");

        return;
    }
    $pdo->exec('CREATE TABLE spy_store (id_store INTEGER PRIMARY KEY, name VARCHAR(255), fk_locale INTEGER, fk_currency INTEGER)');
    // The default locale and currency of AT are not in the relation tables: they count too.
    $pdo->exec("INSERT INTO spy_store VALUES (1, 'DE', 1, 1), (2, 'AT', 3, 3)");
    $pdo->exec('CREATE TABLE spy_locale_store (id_locale_store INTEGER PRIMARY KEY, fk_locale INTEGER, fk_store INTEGER)');
    $pdo->exec('INSERT INTO spy_locale_store VALUES (1, 2, 1), (2, 1, 1), (3, 1, 2)');
    $pdo->exec('CREATE TABLE spy_currency_store (id_currency_store INTEGER PRIMARY KEY, fk_currency INTEGER, fk_store INTEGER)');
    $pdo->exec('INSERT INTO spy_currency_store VALUES (1, 2, 1), (2, 1, 1), (3, 1, 2)');
}

$tmp = sys_get_temp_dir() . '/verifier_data_' . getmypid();
@mkdir($tmp, 0777, true);
$tmp = (string)realpath($tmp);

// --- the fake search engine: GET <index>/_count?q=type:product_abstract AND locale:<locale> AND is-active:true ---
// Each index also holds 100 inactive product documents per locale: a query without is-active:true counts them.
$socket = stream_socket_server('tcp://127.0.0.1:0');
$port = (int)substr((string)strrchr((string)stream_socket_get_name($socket, false), ':'), 1);
fclose($socket);
$serverDir = $tmp . '/server';
write_file($serverDir . '/router.php', '<?php
$path = (string)parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH);
$q = (string)($_GET["q"] ?? "");
file_put_contents(__DIR__ . "/requests.log", $_SERVER["REQUEST_METHOD"] . " " . $path . " " . $q . "\n", FILE_APPEND);
header("Content-Type: application/json");
$counts = ["/de_page/_count" => ["de_DE" => 12, "en_US" => 10], "/at_page/_count" => ["de_DE" => 7, "fr_FR" => 0], "/shop_de_page/_count" => ["de_DE" => 3, "en_US" => 4], "/shop_at_page/_count" => ["de_DE" => 5, "fr_FR" => 6]];
if ($_SERVER["REQUEST_METHOD"] !== "GET" || !preg_match("/^type:product_abstract AND locale:([a-z]{2}_[A-Z]{2})( AND is-active:true)?$/", $q, $m) || !isset($counts[$path][$m[1]])) {
    http_response_code(404);
    echo json_encode(["error" => ["type" => "index_not_found_exception"], "status" => 404]);
    return true;
}
if ($path === "/at_page/_count" && is_file(__DIR__ . "/fail-at")) {
    http_response_code(500);
    echo json_encode(["error" => ["type" => "search_phase_execution_exception"], "status" => 500]);
    return true;
}
echo json_encode(["count" => $counts[$path][$m[1]] + (($m[2] ?? "") === "" ? 100 : 0), "_shards" => ["total" => 1, "successful" => 1]]);
return true;
');
$server = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $serverDir . '/router.php'], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $serverPipes);
for ($i = 0; $i < 50 && @fsockopen('127.0.0.1', $port) === false; $i++) {
    usleep(100000);
}

$project = $tmp . '/project';
write_file($project . '/composer.json', "{}\n");
$copy = $project . '/.ai-dev/verifier-data.php';
write_file($copy, (string)@file_get_contents(SCRIPT));
$result = $project . '/.ai-dev/verifier-data.json';
$database = $tmp . '/shop.sqlite';
make_database($database, true);
$env = ['AIDEV_HOOK_TEST' => '1', 'AIDEV_VERIFIER_DATA_DSN' => 'sqlite:' . $database, 'SPRYKER_SEARCH_HOST' => '127.0.0.1', 'SPRYKER_SEARCH_PORT' => (string)$port];

// --- every part read ---
[$code, $out] = run_data($copy, $env);
$data = read_json($result);
check('all parts read -> exit 0, errors empty', $code === 0 && ($data['errors'] ?? null) === []);
check('the stores of spy_store, by name', array_keys($data['stores'] ?? []) === ['AT', 'DE']);
check('locales: the store-locale relation plus the default locale of the store, sorted', ($data['stores']['DE']['locales'] ?? null) === ['de_DE', 'en_US'] && ($data['stores']['AT']['locales'] ?? null) === ['de_DE', 'fr_FR']);
check('currencies: the store-currency relation plus the default currency of the store, sorted', ($data['stores']['DE']['currencies'] ?? null) === ['CHF', 'EUR'] && ($data['stores']['AT']['currencies'] ?? null) === ['EUR', 'USD']);
check('search: the active product documents per store and locale, from <store>_page/_count with is-active:true',($data['search'] ?? null) === ['AT' => ['de_DE' => 7, 'fr_FR' => 0], 'DE' => ['de_DE' => 12, 'en_US' => 10]]);
check('at: an ISO 8601 UTC time', preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', (string)($data['at'] ?? '')) === 1);
$requests = array_filter(explode("\n", (string)@file_get_contents($serverDir . '/requests.log')));
check('search: GET _count requests only, one per store and locale', count($requests) === 4 && array_filter($requests, static fn (string $r): bool => strpos($r, 'GET /') !== 0 || strpos($r, '/_count ') === false) === []);
check('the output names the result file', strpos($out, '.ai-dev/verifier-data.json') !== false);

[$code] = run_data($copy, $env + ['SPRYKER_SEARCH_INDEX_PREFIX' => 'Shop']);
$data = read_json($result);
check('search: SPRYKER_SEARCH_INDEX_PREFIX goes before the store, lowercase', $code === 0 && ($data['search'] ?? null) === ['AT' => ['de_DE' => 5, 'fr_FR' => 6], 'DE' => ['de_DE' => 3, 'en_US' => 4]]);

// --- the search engine answers 500 for one index ---
touch($serverDir . '/fail-at');
[$code] = run_data($copy, $env);
$data = read_json($result);
$errors = implode("\n", (array)($data['errors'] ?? []));
check('search 500 -> exit 1, the count of that store and locale is missing', $code === 1 && !isset($data['search']['AT']['de_DE']) && !isset($data['search']['AT']['fr_FR']));
check('search 500 -> the error names the index, the locale and the status', strpos($errors, 'at_page') !== false && strpos($errors, 'de_DE') !== false && strpos($errors, '500') !== false);
check('search 500 -> the other counts and the database data stay', ($data['search']['DE'] ?? null) === ['de_DE' => 12, 'en_US' => 10] && ($data['stores']['AT']['locales'] ?? null) === ['de_DE', 'fr_FR']);
unlink($serverDir . '/fail-at');

// --- no search engine answers ---
[$code] = run_data($copy, ['SPRYKER_SEARCH_PORT' => '1'] + $env);
$data = read_json($result);
check('no answer from the search host -> exit 1, no counts, an error per store and locale', $code === 1 && ($data['search'] ?? null) === ['AT' => [], 'DE' => []] && count($data['errors'] ?? []) === 4);
$noHost = $env;
unset($noHost['SPRYKER_SEARCH_HOST']);
[$code] = run_data($copy, $noHost);
$data = read_json($result);
check('no SPRYKER_SEARCH_HOST -> exit 1, the error names the variable', $code === 1 && strpos(implode("\n", (array)($data['errors'] ?? [])), 'SPRYKER_SEARCH_HOST') !== false && ($data['stores']['DE']['locales'] ?? null) === ['de_DE', 'en_US']);

// --- database errors ---
$broken = $tmp . '/broken.sqlite';
file_put_contents($broken, "this is no database file, it is text and more text\n");
[$code] = run_data($copy, ['AIDEV_VERIFIER_DATA_DSN' => 'sqlite:' . $broken] + $env);
$data = read_json($result);
check('database error -> exit 1, the file is written with the error, no stores', $code === 1 && ($data['stores'] ?? null) === [] && strpos(implode("\n", (array)($data['errors'] ?? [])), 'database') !== false);
check('database error -> no search request without stores', ($data['search'] ?? null) === []);

$older = $tmp . '/older.sqlite';
make_database($older, false);
[$code] = run_data($copy, ['AIDEV_VERIFIER_DATA_DSN' => 'sqlite:' . $older] + $env);
$data = read_json($result);
$errors = implode("\n", (array)($data['errors'] ?? []));
check('a schema without a store-locale and store-currency relation -> exit 1, both named in errors', $code === 1 && strpos($errors, 'spy_locale_store') !== false && strpos($errors, 'spy_currency_store') !== false);
check('a schema without the relations -> the stores with empty lists', ($data['stores'] ?? null) === ['AT' => ['locales' => [], 'currencies' => []], 'DE' => ['locales' => [], 'currencies' => []]]);

// --- the test seam counts only with AIDEV_HOOK_TEST=1 ---
$noSeam = $env;
unset($noSeam['AIDEV_HOOK_TEST']);
[$code] = run_data($copy, $noSeam);
$data = read_json($result);
check('the DSN seam without AIDEV_HOOK_TEST=1 -> ignored: the Docker SDK variables are missing, exit 1', $code === 1 && ($data['stores'] ?? null) === [] && strpos(implode("\n", (array)($data['errors'] ?? [])), 'SPRYKER_DB_HOST') !== false);

// --- where it writes ---
@unlink($result);
$outside = $tmp . '/outside.json';
file_put_contents($outside, "keep\n");
symlink($outside, $result);
[$code, $out] = run_data($copy, $env);
check('the result file is a symlink -> exit 2, nothing written through it', $code === 2 && (string)file_get_contents($outside) === "keep\n" && is_link($result) && strpos($out, 'symlink') !== false);
unlink($result);

$elsewhere = $project . '/other/verifier-data.php';
write_file($elsewhere, (string)@file_get_contents(SCRIPT));
[$code, $out] = run_data($elsewhere, $env);
check('the script is not in .ai-dev -> exit 2, nothing written', $code === 2 && !is_file($project . '/other/verifier-data.json') && strpos($out, '.ai-dev') !== false);

$noProject = $tmp . '/bare/.ai-dev/verifier-data.php';
write_file($noProject, (string)@file_get_contents(SCRIPT));
[$code] = run_data($noProject, $env);
check('.ai-dev without composer.json next to it -> exit 2, nothing written', $code === 2 && !is_file($tmp . '/bare/.ai-dev/verifier-data.json'));

// --- usage ---
[$code] = run_data($copy, $env, ['--write']);
check('an unknown argument -> exit 2, nothing written', $code === 2 && !is_file($result));
[$code, $out] = run_data($copy, $env, ['--help']);
check('--help -> exit 0, the usage names the run command', $code === 0 && strpos($out, 'docker/sdk cli php .ai-dev/verifier-data.php') !== false && !is_file($result));
check('--help names --stdout', strpos($out, '--stdout') !== false);

// --- --stdout: the JSON on stdout, no file, no .ai-dev folder needed ---
[$code, $stdout, $stderr] = run_stdin($tmp, $env, ['--stdout']);
$data = json_decode($stdout, true) ?: [];
check('from stdin (php -- --stdout < script) -> exit 0, the JSON alone on stdout', $code === 0 && ($data['search'] ?? null) === ['AT' => ['de_DE' => 7, 'fr_FR' => 0], 'DE' => ['de_DE' => 12, 'en_US' => 10]] && ($data['errors'] ?? null) === []);
check('--stdout -> the summary on stderr, no result file written', strpos($stderr, '-> stdout') !== false && !is_file($result) && !is_file($tmp . '/verifier-data.json'));
[$code, $stdout, $stderr] = run_stdin($tmp, ['SPRYKER_SEARCH_PORT' => '1'] + $env, ['--stdout']);
$data = json_decode($stdout, true) ?: [];
check('--stdout with a part not read -> exit 1, the errors in the JSON and on stderr', $code === 1 && count($data['errors'] ?? []) === 4 && strpos($stderr, 'ERROR search') !== false);
[$code, $stdout] = run_stdin($tmp, $env, []);
check('from stdin without --stdout -> exit 2, nothing written: the default needs the .ai-dev copy', $code === 2 && $stdout === '' && !is_file($tmp . '/verifier-data.json'));
[$code, $out] = run_data($elsewhere, $env, ['--stdout']);
check('--stdout from a copy outside .ai-dev -> exit 0, nothing written next to it', $code === 0 && strpos($out, '"stores"') !== false && !is_file($project . '/other/verifier-data.json'));

if (is_resource($server)) {
    proc_terminate($server);
    proc_close($server);
}
$cleanup = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
foreach ($cleanup as $entry) {
    $entry->isDir() && !$entry->isLink() ? @rmdir($entry->getPathname()) : @unlink($entry->getPathname());
}
@rmdir($tmp);

echo "\n{$count} checks, {$failures} failed\n";
exit($failures === 0 ? 0 : 1);

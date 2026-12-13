<?php

/**
 * Database and search data for the mechanical verifier checks db.* and search.*: the locales and
 * currencies of each store, and the number of product documents in the search index per store and
 * locale. verifier-run.php reads the result file.
 *
 * The database and the search engine are reachable only from the cli container, so the script is
 * standalone: copy it into .ai-dev/ of the project and run it there (PHP 7.4 or later).
 *
 * Usage (from the project root):
 *   cp $B/scripts/verifier-data.php .ai-dev/verifier-data.php
 *   script -q /dev/null docker/sdk cli php .ai-dev/verifier-data.php
 *
 * --stdout prints the JSON to stdout and the summary to stderr, and writes no file. The script then
 * needs no copy in the project: it runs from stdin, with the Docker SDK environment of the cli
 * container (`~/env/<region>.env`, which `docker/sdk cli` loads the same way):
 *   docker exec -i <namespace>_cli_1 bash -c 'set -a; . ~/env/<region>.env; set +a; php -- --stdout' \
 *     < $B/scripts/verifier-data.php > <file>
 *
 * Writes .ai-dev/verifier-data.json:
 *   {"at": "<ISO 8601 UTC>", "stores": {"<STORE>": {"locales": [..], "currencies": [..]}},
 *    "search": {"<STORE>": {"<locale>": <product document count>}}, "errors": [".."]}
 *
 * Stores: each row of spy_store, by name. Locales: the locale names of spy_locale_store (the
 * store-locale relation) and the default locale spy_store.fk_locale, when the schema has them.
 * Currencies: the codes of spy_currency_store and the default currency spy_store.fk_currency, the same
 * way. A schema without a relation table and without the default column (Spryker versions that keep
 * the store locales and currencies in config/Shared/stores.php) gives empty lists and an error.
 *
 * Search: for each store and each of its locales, `GET <index>/_count` with the query
 * `type:product_abstract AND locale:<locale> AND is-active:true`: the active product documents, as the
 * catalog search of the storefront filters them. The publisher writes a product abstract only when it
 * has an active, searchable concrete product, so the index has no field for "searchable"; the date
 * range (active-from, active-to) is not checked. The index is the page index of the store, as the
 * SearchElasticsearch index name resolver builds it: `<prefix>_<store>_page` in lowercase, without the
 * prefix when SPRYKER_SEARCH_INDEX_PREFIX is empty. A count that is not read is missing, with an error.
 *
 * Connection: SPRYKER_DB_ENGINE (mysql|pgsql), SPRYKER_DB_HOST, SPRYKER_DB_PORT, SPRYKER_DB_DATABASE,
 * SPRYKER_DB_USERNAME and SPRYKER_DB_PASSWORD as the Docker SDK sets them in the cli container;
 * SPRYKER_SEARCH_HOST, SPRYKER_SEARCH_PORT (default 9200), SPRYKER_SEARCH_PROTOCOL (default http) and
 * SPRYKER_SEARCH_INDEX_PREFIX for the search engine.
 *
 * The script only reads: SELECT queries and GET `_count` requests.
 *
 * It writes only next to itself, in the .ai-dev folder of a project (composer.json in the folder
 * above), and never through a symlink.
 *
 * Test seam: AIDEV_VERIFIER_DATA_DSN (a PDO DSN in place of the Docker SDK variables) counts only when
 * AIDEV_HOOK_TEST=1 is set too.
 *
 * Exit: 0 written, every part read; 1 written, a part could not be read (listed in "errors");
 * 2 usage, the script is not in the .ai-dev folder of a project, or the result file is a symlink or
 * cannot be written. With --stdout: 0 and 1 the same, for the printed JSON.
 */

declare(strict_types=1);

const VD_FILE = 'verifier-data.json';
const VD_DSN_SEAM = 'AIDEV_VERIFIER_DATA_DSN';
const VD_USAGE = "Usage (from the project root):\n"
    . "  cp <boot-and-verify>/scripts/verifier-data.php .ai-dev/verifier-data.php\n"
    . "  script -q /dev/null docker/sdk cli php .ai-dev/verifier-data.php\n"
    . "Writes .ai-dev/verifier-data.json: the locales and currencies of each store and the product documents\n"
    . "of the search index per store and locale. Exit 0 all read, 1 a part not read (see \"errors\"), 2 usage.\n"
    . "--stdout: print the JSON to stdout, write no file; runs from stdin with no copy in the project:\n"
    . "  docker exec -i <namespace>_cli_1 bash -c 'set -a; . ~/env/<region>.env; set +a; php -- --stdout' < verifier-data.php > <file>\n";
const VD_ENV_HINT = 'run the script in the cli container with the Docker SDK environment (docker/sdk cli, or `set -a; . ~/env/<region>.env` before php)';

/**
 * The engine name for a PDO DSN or a Docker SDK engine value: mysql, pgsql or sqlite.
 *
 * Copied from spryker-upgrade/scripts/storage-search-counts.php (ssc_engine): this script runs alone
 * in .ai-dev/ and cannot require it.
 */
function vd_engine(string $dsnOrEngine): string
{
    $prefix = strtolower(explode(':', $dsnOrEngine)[0]);

    if (in_array($prefix, ['pgsql', 'postgres', 'postgresql'], true)) {
        return 'pgsql';
    }

    return $prefix === 'sqlite' ? 'sqlite' : 'mysql';
}

/**
 * DSN, user and password from the options and the Docker SDK environment.
 *
 * Copied from spryker-upgrade/scripts/storage-search-counts.php (ssc_connection).
 *
 * @param array<string, string> $options
 * @param array<string, string> $env
 *
 * @return array{dsn: string, user: ?string, password: ?string, engine: string, database: string, host: string}
 */
function vd_connection(array $options, array $env): array
{
    $engine = vd_engine($options['dsn'] ?? ($env['SPRYKER_DB_ENGINE'] ?? 'mysql'));
    $database = (string)($env['SPRYKER_DB_DATABASE'] ?? '');
    $host = (string)($env['SPRYKER_DB_HOST'] ?? '');
    if (isset($options['dsn'])) {
        $dsn = $options['dsn'];
        if (preg_match('/dbname=([^;]+)/', $dsn, $m)) {
            $database = $m[1];
        } elseif ($engine === 'sqlite') {
            $database = (string)substr($dsn, 7);
        }
        $host = preg_match('/host=([^;]+)/', $dsn, $m) ? $m[1] : $host;
    } else {
        $port = (string)($env['SPRYKER_DB_PORT'] ?? ($engine === 'pgsql' ? '5432' : '3306'));
        $dsn = $engine === 'pgsql'
            ? sprintf('pgsql:host=%s;port=%s;dbname=%s', $host, $port, $database)
            : sprintf('mysql:host=%s;port=%s;dbname=%s', $host, $port, $database);
    }
    $passwordVariable = $options['password-env'] ?? 'SPRYKER_DB_PASSWORD';

    return [
        'dsn' => $dsn,
        'user' => $options['user'] ?? ($env['SPRYKER_DB_USERNAME'] ?? null),
        'password' => $env[$passwordVariable] ?? null,
        'engine' => $engine,
        'database' => $database,
        'host' => $host,
    ];
}

/**
 * The base tables of the database. The list queries come from storage-search-counts.php (ssc_count_tables).
 *
 * @return list<string>
 */
function vd_tables(PDO $pdo, string $engine): array
{
    if ($engine === 'sqlite') {
        $listQuery = "SELECT name FROM sqlite_master WHERE type = 'table'";
    } elseif ($engine === 'pgsql') {
        $listQuery = "SELECT table_name FROM information_schema.tables WHERE table_schema = current_schema() AND table_type = 'BASE TABLE'";
    } else {
        $listQuery = "SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE'";
    }

    return array_map('strval', $pdo->query($listQuery)->fetchAll(PDO::FETCH_COLUMN));
}

/**
 * The columns of one table, from the schema. The queries come from dump-state.php (ds_table_columns).
 *
 * @return list<string>
 */
function vd_columns(PDO $pdo, string $engine, string $table): array
{
    if ($engine === 'sqlite') {
        return array_map(static function (array $info): string {
            return (string)$info['name'];
        }, $pdo->query('PRAGMA table_info("' . $table . '")')->fetchAll(PDO::FETCH_ASSOC));
    }
    $sql = $engine === 'pgsql'
        ? 'SELECT column_name FROM information_schema.columns WHERE table_schema = current_schema() AND table_name = ?'
        : 'SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?';
    $statement = $pdo->prepare($sql);
    $statement->execute([$table]);

    return array_map('strval', $statement->fetchAll(PDO::FETCH_COLUMN));
}

/**
 * The values of one store relation per store name: the relation table and the default column of
 * spy_store, each when the schema has it.
 *
 * @param array{table: string, fk: string, target: string, id: string, value: string} $relation
 * @param list<string> $tables
 * @param list<string> $storeColumns
 *
 * @return array<string, list<string>>|null store name => sorted values; null when the schema has neither
 */
function vd_store_values(PDO $pdo, array $relation, array $tables, array $storeColumns): ?array
{
    $queries = [];
    if (in_array($relation['table'], $tables, true)) {
        $queries[] = sprintf(
            'SELECT s.name, t.%s FROM %s r JOIN spy_store s ON s.id_store = r.fk_store JOIN %s t ON t.%s = r.%s',
            $relation['value'],
            $relation['table'],
            $relation['target'],
            $relation['id'],
            $relation['fk']
        );
    }
    if (in_array($relation['fk'], $storeColumns, true)) {
        $queries[] = sprintf('SELECT s.name, t.%s FROM spy_store s JOIN %s t ON t.%s = s.%s', $relation['value'], $relation['target'], $relation['id'], $relation['fk']);
    }
    if ($queries === []) {
        return null;
    }
    $values = [];
    foreach ($queries as $query) {
        foreach ($pdo->query($query)->fetchAll(PDO::FETCH_NUM) as $row) {
            $values[(string)$row[0]][(string)$row[1]] = true;
        }
    }
    $result = [];
    foreach ($values as $store => $set) {
        $list = array_keys($set);
        $list = array_map('strval', $list);
        sort($list);
        $result[$store] = $list;
    }

    return $result;
}

/**
 * The stores of spy_store with their locales and currencies. Every part that is not read adds an error.
 *
 * @param array<string, string> $env
 * @param list<string> $errors
 *
 * @return array<string, array{locales: list<string>, currencies: list<string>}>
 */
function vd_read_stores(array $env, array &$errors): array
{
    $options = [];
    $seam = (string)($env[VD_DSN_SEAM] ?? '');
    if (($env['AIDEV_HOOK_TEST'] ?? '') === '1' && $seam !== '') {
        $options['dsn'] = $seam;
    }
    $connection = vd_connection($options, $env);
    if (!isset($options['dsn']) && ($connection['host'] === '' || $connection['database'] === '')) {
        $errors[] = 'database: SPRYKER_DB_HOST / SPRYKER_DB_DATABASE are not set; ' . VD_ENV_HINT;

        return [];
    }
    try {
        $pdo = new PDO($connection['dsn'], $connection['user'], $connection['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 10]);
        $tables = vd_tables($pdo, $connection['engine']);
        $storeColumns = vd_columns($pdo, $connection['engine'], 'spy_store');
        $names = array_map('strval', $pdo->query('SELECT name FROM spy_store')->fetchAll(PDO::FETCH_COLUMN));
    } catch (Throwable $exception) {
        $errors[] = 'database: ' . trim($exception->getMessage());

        return [];
    }
    sort($names);
    $stores = [];
    foreach ($names as $name) {
        $stores[$name] = ['locales' => [], 'currencies' => []];
    }
    $relations = [
        'locales' => ['table' => 'spy_locale_store', 'fk' => 'fk_locale', 'target' => 'spy_locale', 'id' => 'id_locale', 'value' => 'locale_name'],
        'currencies' => ['table' => 'spy_currency_store', 'fk' => 'fk_currency', 'target' => 'spy_currency', 'id' => 'id_currency', 'value' => 'code'],
    ];
    foreach ($relations as $part => $relation) {
        try {
            $values = vd_store_values($pdo, $relation, $tables, $storeColumns);
        } catch (Throwable $exception) {
            $errors[] = sprintf('database %s: %s', $part, trim($exception->getMessage()));

            continue;
        }
        if ($values === null) {
            $errors[] = sprintf(
                'database %s: the schema has no table %s and no column spy_store.%s; this Spryker version keeps the store %s in config/Shared/stores.php',
                $part,
                $relation['table'],
                $relation['fk'],
                $part
            );

            continue;
        }
        foreach ($values as $store => $list) {
            if (isset($stores[$store])) {
                $stores[$store][$part] = $list;
            }
        }
    }

    return $stores;
}

/**
 * GET a URL: the HTTP status (0 for no answer) and the body. No redirect is followed.
 *
 * Based on ds_http_get of spryker-feature-install/scripts/dump-state.php; it also returns the status.
 *
 * @return array{0: int, 1: string}
 */
function vd_http_get(string $url): array
{
    $context = stream_context_create(['http' => ['method' => 'GET', 'timeout' => 20, 'ignore_errors' => true, 'follow_location' => 0]]);
    $body = @file_get_contents($url, false, $context);
    $headers = function_exists('http_get_last_response_headers') ? http_get_last_response_headers() : ($http_response_header ?? null);
    $status = 0;
    foreach ((array)$headers as $header) {
        if (preg_match('~^HTTP/\S+\s+(\d{3})~', (string)$header, $m)) {
            $status = (int)$m[1];
        }
    }

    return [$body === false ? 0 : $status, $body === false ? '' : (string)$body];
}

/**
 * The product documents per store and locale. Every count that is not read adds an error.
 *
 * @param array<string, array{locales: list<string>, currencies: list<string>}> $stores
 * @param array<string, string> $env
 * @param list<string> $errors
 * @param (callable(string): array{0: int, 1: string})|null $get replaceable probe: url => [status, body]
 *
 * @return array<string, array<string, int>>
 */
function vd_read_search(array $stores, array $env, array &$errors, ?callable $get = null): array
{
    if ($stores === []) {
        return [];
    }
    $host = (string)($env['SPRYKER_SEARCH_HOST'] ?? '');
    if ($host === '') {
        $errors[] = 'search: SPRYKER_SEARCH_HOST is not set; ' . VD_ENV_HINT;

        return [];
    }
    $get = $get ?? 'vd_http_get';
    $base = sprintf('%s://%s:%s/', $env['SPRYKER_SEARCH_PROTOCOL'] ?? 'http', $host, $env['SPRYKER_SEARCH_PORT'] ?? '9200');
    $prefix = (string)($env['SPRYKER_SEARCH_INDEX_PREFIX'] ?? '');
    $search = [];
    foreach ($stores as $store => $data) {
        $search[$store] = [];
        // The index name as the SearchElasticsearch IndexNameResolver builds it.
        $index = strtolower(implode('_', array_filter([$prefix, (string)$store, 'page'], static function (string $part): bool {
            return $part !== '';
        })));
        foreach ($data['locales'] as $locale) {
            $url = $base . rawurlencode($index) . '/_count?q=' . rawurlencode('type:product_abstract AND locale:' . $locale . ' AND is-active:true');
            [$status, $body] = $get($url);
            $reply = json_decode($body, true);
            if ($status === 200 && is_array($reply) && is_int($reply['count'] ?? null)) {
                $search[$store][$locale] = $reply['count'];

                continue;
            }
            $errors[] = sprintf(
                'search %s %s: %s/_count %s',
                $store,
                $locale,
                $index,
                $status === 0 ? sprintf('got no answer from %s:%s', $host, $env['SPRYKER_SEARCH_PORT'] ?? '9200') : sprintf('answered HTTP %d without a count', $status)
            );
        }
        ksort($search[$store]);
    }

    return $search;
}

/**
 * The result file next to this script, or the reason it cannot be written there.
 *
 * @return array{0: ?string, 1: string} file, refusal reason
 */
function vd_target(string $dir): array
{
    if (basename($dir) !== '.ai-dev' || !is_file(dirname($dir) . '/composer.json')) {
        return [null, sprintf('the script is not in the .ai-dev folder of a project (%s): copy it to .ai-dev/verifier-data.php of the project root and run it there', $dir)];
    }
    $file = $dir . '/' . VD_FILE;
    if (is_link($file)) {
        return [null, '.ai-dev/' . VD_FILE . ' is a symlink'];
    }

    return [$file, ''];
}

/**
 * Writes the file through a temporary file in the same folder and a rename, so a reader never sees half a file.
 */
function vd_write(string $file, string $contents): bool
{
    $temporary = @tempnam(dirname($file), '.verifier-data');
    if ($temporary === false) {
        return false;
    }
    if (@file_put_contents($temporary, $contents) === false || !@chmod($temporary, 0644) || is_link($file) || !@rename($temporary, $file)) {
        @unlink($temporary);

        return false;
    }

    return true;
}

function vd_main(array $argv): int
{
    $arguments = array_slice($argv, 1);
    if ($arguments === ['--help'] || $arguments === ['-h']) {
        fwrite(STDOUT, VD_USAGE);

        return 0;
    }
    $toStdout = $arguments === ['--stdout'];
    if ($arguments !== [] && !$toStdout) {
        fwrite(STDERR, 'Unknown argument: ' . $arguments[0] . "\n" . VD_USAGE);

        return 2;
    }
    $file = null;
    if (!$toStdout) {
        [$file, $refusal] = vd_target(__DIR__);
        if ($file === null) {
            fwrite(STDERR, 'refused: ' . $refusal . "; nothing written\n");

            return 2;
        }
    }
    $env = getenv();
    $errors = [];
    $stores = vd_read_stores($env, $errors);
    $search = vd_read_search($stores, $env, $errors);
    $result = [
        'at' => gmdate('Y-m-d\TH:i:s\Z'),
        // An empty map stays a JSON object.
        'stores' => $stores === [] ? new stdClass() : $stores,
        'search' => $search === [] ? new stdClass() : array_map(static function (array $counts) {
            return $counts === [] ? new stdClass() : $counts;
        }, $search),
        'errors' => $errors,
    ];
    $json = json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
    if ($toStdout) {
        fwrite(STDOUT, $json);
    } elseif (!vd_write((string)$file, $json)) {
        fwrite(STDERR, 'refused: cannot write .ai-dev/' . VD_FILE . " (or it became a symlink); nothing written\n");

        return 2;
    }
    $counts = 0;
    foreach ($search as $byLocale) {
        $counts += count($byLocale);
    }
    // With --stdout the JSON alone goes to stdout.
    $summary = $toStdout ? STDERR : STDOUT;
    fwrite($summary, sprintf("verifier-data: %d store(s), %d search count(s), %d error(s) -> %s\n", count($stores), $counts, count($errors), $toStdout ? 'stdout' : '.ai-dev/' . VD_FILE));
    foreach ($errors as $error) {
        fwrite($summary, '  ERROR ' . $error . "\n");
    }

    return $errors === [] ? 0 : 1;
}

// Run as a file, or from stdin (`php -- --stdout < verifier-data.php`: argv[0] and __FILE__ are both "Standard input code").
if (PHP_SAPI === 'cli' && (realpath($argv[0] ?? '') === __FILE__ || ($argv[0] ?? '') === __FILE__)) {
    exit(vd_main($argv));
}

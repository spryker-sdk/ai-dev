<?php

/**
 * State dump and compare for the release-step proof: is a deployed environment the same as a fresh
 * install?
 *
 * The proof (references/release-steps.md) compares the state after the normal deploy with the state
 * of a fresh install of the same branch. This script makes both dumps the same way, and compares
 * them, so the comparison is repeatable and every difference is named.
 *
 * Per database table: the row count and a hash of the rows, with identifiers and timestamps left
 * out (columns `id_*`, `*_at`, `uuid`, `key` of `*_storage` and `*_search` tables, and the same keys
 * inside JSON values), so that the same data imported in another order or under other ids compares
 * equal. A relation column `fk_<name>` is compared by the natural key of the row it points to, with
 * its own relations resolved the same way. So a product moved to another category, or a node moved
 * under another parent, is a difference. The target is the foreign key that the database declares
 * (also for closure tables); without one, the table with the column `id_<name>` (or, with the leading
 * words dropped, `id_category_node` for `fk_parent_category_node`). `fk_resource_categorynode` maps to
 * `id_category_node` (the name without `_`), `fk_resource_page` to `id_cms_page` (the one id column
 * that ends with the name). Columns come from the schema, so an empty table is a target too. An
 * `fk_*` column without a target is left out and listed as "not compared" in the dump output, the
 * dump file and the compare report; it is no difference. A cycle of relations is keyed by the row
 * content, in any row order. Columns whose values differ on every install (salted password hashes,
 * random secrets) are left out: DS_IGNORE_COLUMNS, plus each `--ignore-column <table.column>` of
 * --dump; the dump records the list, and --compare refuses two dumps with different lists.
 * Per search index: the document count (`_count`, which also counts the documents of a shard that
 * was not refreshed yet) and a hash of the mappings and settings (creation date, uuid, version and
 * name left out); an index whose mappings or settings are not read has no hash, and --compare names
 * it as not compared (exit 1, never EQUAL). Per key-value storage (Redis): the number of keys for
 * each key prefix (the first two segments, so the ids in the keys do not matter), in the database
 * SPRYKER_KEY_VALUE_STORE_NAMESPACE (default 0); SPRYKER_KEY_VALUE_STORE_HOST,
 * SPRYKER_KEY_VALUE_STORE_PORT and SPRYKER_KEY_VALUE_STORE_PASSWORD, left out when the host is not
 * set. The script only reads: SELECT, SCAN, GET of index metadata and counts. Tables that hold
 * runtime state, not data (sessions, locks, queue and OAuth tokens, migrations, change logs), are
 * left out.
 *
 * The database is reachable only from the cli container, so the script is standalone: copy it into
 * the state directory (inside the project, so the container sees it) and run it there.
 *
 * Usage:
 *   cp $FI/dump-state.php $STATE/
 *   docker/sdk cli php $STATE/dump-state.php --dump deployed      writes state-deployed.json next to it
 *   docker/sdk cli php $STATE/dump-state.php --dump fresh
 *   php $STATE/dump-state.php --compare deployed fresh             (labels or file paths)
 *   --dump options: [--dsn <pdo dsn>] [--user <name>] [--password-env <VAR>]
 *       [--ignore-column <table.column>]... (in addition to DS_IGNORE_COLUMNS; the same in both dumps)
 *
 * Connection: SPRYKER_DB_ENGINE (mysql|pgsql), SPRYKER_DB_HOST, SPRYKER_DB_PORT, SPRYKER_DB_DATABASE,
 * SPRYKER_DB_USERNAME, SPRYKER_DB_PASSWORD as the Docker SDK sets them; SPRYKER_SEARCH_HOST and
 * SPRYKER_SEARCH_PORT for the search engine (left out when not set). --dsn, --user and
 * --password-env override the database settings.
 *
 * --compare also writes state-compare-report.json next to this file: {createdAt, dumps: [{file, label,
 * createdAt}] x 2, verdict: equal|different, differences: [...], notCompared: [...], ignoredColumns:
 * [...]} — notCompared names the relation columns without a target and the parts (database,
 * key-value storage, search engine) that a dump does not hold. It is the evidence that
 * check-upgrade-report.php needs for a `verified` release step.
 *
 * Exit: --dump 0 written, 2 usage, a label that is not [A-Za-z0-9_.-]+, an --ignore-column that is
 * not <table>.<column>, a connection error, a configured search or key-value host that does not
 * answer (or refuses AUTH or SELECT), or a failed write. --compare 0 equal, 1 differences (listed),
 * 2 usage, a dump without tables, the same file twice, or two dumps with different ignored columns.
 */

declare(strict_types=1);

const DS_SKIP_TABLES = '/^(propel_migration|spy_queue_process|spy_.*_lock|spy_oauth_(access|refresh)_token|spy_session.*|spy_event_behavior_entity_change|spy_.*_log|spy_customer_session|spy_.*_history_log)$/';
const DS_SKIP_COLUMN = '/^(id_.*|.*_at|uuid|created|updated|reference)$/';
const DS_COMPARE_REPORT = 'state-compare-report.json';
const DS_PUBLISH_TABLE = '/_(storage|search)$/';
const DS_SKIP_JSON_KEY = '/^(id|uuid|fk.*|id[A-Z_].*|.*Id|.*_id|.*At|.*_at|_timestamp|key)$/';
// Values that differ on every install: salted password hashes and generated secrets.
const DS_IGNORE_COLUMNS = ['spy_customer.password', 'spy_oauth_client.secret', 'spy_user.password'];

// The script runs in the project container, which can have PHP 7.4: the PHP 8 functions it uses.
if (!function_exists('str_starts_with')) {
    function str_starts_with(string $haystack, string $needle): bool
    {
        return strncmp($haystack, $needle, strlen($needle)) === 0;
    }
}
if (!function_exists('str_ends_with')) {
    function str_ends_with(string $haystack, string $needle): bool
    {
        return $needle === '' || (strlen($needle) <= strlen($haystack) && substr_compare($haystack, $needle, -strlen($needle)) === 0);
    }
}
if (!function_exists('str_contains')) {
    function str_contains(string $haystack, string $needle): bool
    {
        return $needle === '' || strpos($haystack, $needle) !== false;
    }
}
if (!function_exists('array_is_list')) {
    function array_is_list(array $array): bool
    {
        $index = 0;
        foreach ($array as $key => $value) {
            if ($key !== $index++) {
                return false;
            }
        }

        return true;
    }
}

/**
 * The order of two array keys as ksort() of PHP 8.2 and later sorts them: an integer key and a
 * non-numeric string key compare as two strings. ksort() of PHP 7.4 to 8.1 compares them as two
 * numbers, so the key order, and with it the hash, can depend on the input order.
 *
 * @param int|string $a
 * @param int|string $b
 */
function ds_compare_keys($a, $b): int
{
    if (is_int($a) !== is_int($b) && !is_numeric(is_int($a) ? $b : $a)) {
        return strcmp((string)$a, (string)$b) <=> 0;
    }

    return $a <=> $b;
}

/**
 * @param mixed $value
 *
 * @return mixed
 */
function ds_strip_json($value)
{
    if (!is_array($value)) {
        return $value;
    }
    $clean = [];
    foreach ($value as $key => $item) {
        if (is_string($key) && preg_match(DS_SKIP_JSON_KEY, $key)) {
            continue;
        }
        $clean[$key] = ds_strip_json($item);
    }
    if (array_is_list($clean)) {
        $encoded = array_map(static fn ($item) => json_encode($item), $clean);
        sort($encoded);

        return $encoded;
    }
    uksort($clean, 'ds_compare_keys');

    return $clean;
}

/**
 * The row as compared: identifier, timestamp and ignored columns removed, JSON values normalised the
 * same way.
 *
 * @param list<string> $ignored `table.column` of the columns to leave out
 */
function ds_normalise_row(array $row, string $table = '', ?callable $resolve = null, array $ignored = []): string
{
    $clean = [];
    foreach ($row as $column => $value) {
        $column = (string)$column;
        if (preg_match(DS_SKIP_COLUMN, $column) || ($column === 'key' && preg_match(DS_PUBLISH_TABLE, $table)) || in_array($table . '.' . $column, $ignored, true)) {
            continue;
        }
        if (str_starts_with($column, 'fk_')) {
            // A relation compares by the natural key of the row it points to; unresolved, it is left out.
            $mapped = $resolve === null ? false : $resolve($column, $value);
            if ($mapped === false) {
                continue;
            }
            $value = $mapped;
        }
        if (is_string($value) && $value !== '' && ($value[0] === '{' || $value[0] === '[')) {
            $decoded = json_decode($value, true);
            if (is_array($decoded)) {
                $value = json_encode(ds_strip_json($decoded));
            }
        }
        $clean[$column] = $value;
    }
    uksort($clean, 'ds_compare_keys');

    return (string)json_encode($clean, JSON_INVALID_UTF8_SUBSTITUTE);
}

/**
 * The id column that a relation column points to: `fk_<name>` -> `id_<name>`; when no table has that
 * column, the leading words are dropped (`fk_parent_category_node` -> `id_category_node`).
 *
 * @param array<string, string> $idColumns id column => table
 */
function ds_fk_target(string $column, array $idColumns): ?string
{
    $flat = [];
    foreach (array_keys($idColumns) as $idColumn) {
        $flat[str_replace('_', '', substr($idColumn, 3))][] = $idColumn;
    }
    $words = explode('_', substr($column, 3));
    while ($words !== []) {
        $name = implode('_', $words);
        // `id_<name>`; the same without `_` (`categorynode` -> `id_category_node`); else the one id
        // column that ends with the name (`page` -> `id_cms_page`).
        if (isset($idColumns['id_' . $name])) {
            return 'id_' . $name;
        }
        $key = str_replace('_', '', $name);
        if (count($flat[$key] ?? []) === 1) {
            return $flat[$key][0];
        }
        $ending = array_values(array_filter(array_keys($idColumns), static fn (string $c): bool => str_ends_with($c, '_' . $name)));
        if (count($ending) === 1) {
            return $ending[0];
        }
        array_shift($words);
    }

    return null;
}

/**
 * The columns of each table, from the schema (an empty table has columns too).
 *
 * @param list<string> $tables
 *
 * @return array<string, list<string>>
 */
function ds_table_columns(PDO $pdo, string $engine, array $tables, callable $quote): array
{
    $columns = array_fill_keys($tables, []);
    if ($engine === 'sqlite') {
        foreach ($tables as $table) {
            foreach ($pdo->query('PRAGMA table_info(' . $quote($table) . ')')->fetchAll(PDO::FETCH_ASSOC) as $info) {
                $columns[$table][] = (string)$info['name'];
            }
        }

        return $columns;
    }
    $sql = $engine === 'pgsql'
        ? "SELECT table_name, column_name FROM information_schema.columns WHERE table_schema = 'public' ORDER BY table_name, ordinal_position"
        : 'SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() ORDER BY TABLE_NAME, ORDINAL_POSITION';
    foreach ($pdo->query($sql)->fetchAll(PDO::FETCH_NUM) as [$table, $column]) {
        if (isset($columns[(string)$table])) {
            $columns[(string)$table][] = (string)$column;
        }
    }

    return $columns;
}

/**
 * The foreign keys that the database declares, single-column.
 *
 * @param list<string> $tables
 *
 * @return array<string, array<string, array{0: string, 1: string}>> table => column => [target table, target column]
 */
function ds_declared_foreign_keys(PDO $pdo, string $engine, array $tables, callable $quote): array
{
    $keys = [];
    try {
        if ($engine === 'sqlite') {
            foreach ($tables as $table) {
                foreach ($pdo->query('PRAGMA foreign_key_list(' . $quote($table) . ')')->fetchAll(PDO::FETCH_ASSOC) as $key) {
                    $keys[$table][(string)$key['from']] = [(string)$key['table'], (string)$key['to']];
                }
            }

            return $keys;
        }
        $sql = $engine === 'pgsql'
            ? "SELECT kcu.table_name, kcu.column_name, ccu.table_name, ccu.column_name FROM information_schema.table_constraints tc
                JOIN information_schema.key_column_usage kcu ON kcu.constraint_name = tc.constraint_name AND kcu.table_schema = tc.table_schema
                JOIN information_schema.constraint_column_usage ccu ON ccu.constraint_name = tc.constraint_name AND ccu.table_schema = tc.table_schema
                WHERE tc.constraint_type = 'FOREIGN KEY' AND tc.table_schema = 'public'"
            : 'SELECT TABLE_NAME, COLUMN_NAME, REFERENCED_TABLE_NAME, REFERENCED_COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE
                WHERE TABLE_SCHEMA = DATABASE() AND REFERENCED_TABLE_NAME IS NOT NULL';
        foreach ($pdo->query($sql)->fetchAll(PDO::FETCH_NUM) as [$table, $column, $targetTable, $targetColumn]) {
            $keys[(string)$table][(string)$column] = [(string)$targetTable, (string)$targetColumn];
        }
    } catch (Throwable $exception) {
        // Without the declared keys the relation columns are resolved by their names.
    }

    return $keys;
}

/**
 * @param list<string> $skipped receives `table.column` of each relation column that was left out
 * @param list<string> $ignored `table.column` of the columns to leave out
 *
 * @return array<string, array{rows: int, hash: string}>
 */
function ds_dump_tables(PDO $pdo, string $engine, array &$skipped = [], array $ignored = []): array
{
    if ($engine === 'sqlite') {
        $tables = $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%'")->fetchAll(PDO::FETCH_COLUMN);
    } elseif ($engine === 'pgsql') {
        $tables = $pdo->query("SELECT table_name FROM information_schema.tables WHERE table_schema = 'public' AND table_type = 'BASE TABLE'")->fetchAll(PDO::FETCH_COLUMN);
    } else {
        $tables = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
    }
    $tables = array_map('strval', $tables);
    sort($tables);
    $tables = array_values(array_filter($tables, static fn (string $table): bool => !preg_match(DS_SKIP_TABLES, $table)));
    $quote = static fn (string $table): string => $engine === 'mysql' ? '`' . $table . '`' : '"' . $table . '"';
    // The id column of each table (`id_<table without spy_>`), and the columns of each table.
    $columns = ds_table_columns($pdo, $engine, $tables, $quote);
    $declared = ds_declared_foreign_keys($pdo, $engine, $tables, $quote);
    $idColumns = [];
    foreach ($columns as $table => $cols) {
        $idColumn = 'id_' . preg_replace('/^spy_/', '', $table);
        if (in_array($idColumn, $cols, true)) {
            $idColumns[$idColumn] = $table;
        }
    }
    // The target of each relation column: the declared foreign key, else the id column by name.
    $relations = [];
    $targets = [];
    foreach ($columns as $table => $cols) {
        foreach ($cols as $col) {
            if (!str_starts_with($col, 'fk_')) {
                continue;
            }
            [$targetTable, $targetColumn] = $declared[$table][$col] ?? [null, null];
            if ($targetTable === null || !in_array($targetColumn, $columns[$targetTable] ?? [], true)) {
                $targetColumn = ds_fk_target($col, $idColumns);
                $targetTable = $targetColumn === null ? null : $idColumns[$targetColumn];
            }
            if ($targetTable === null) {
                $skipped[] = $table . '.' . $col;

                continue;
            }
            $relations[$table][$col] = [$targetTable, $targetColumn];
            $targets[$targetTable . '.' . $targetColumn] = [$targetTable, $targetColumn];
        }
    }
    // The rows of each table that a relation points to, by the target column.
    $rowsByKey = [];
    foreach ($targets as $target => [$table, $column]) {
        $rowsByKey[$target] = [];
        $statement = $pdo->query('SELECT * FROM ' . $quote($table));
        while (($row = $statement->fetch(PDO::FETCH_ASSOC)) !== false) {
            $rowsByKey[$target][(string)$row[$column]] = $row;
        }
    }
    // The natural key of a row: its content with every relation replaced by the natural key of the
    // row it points to, resolved recursively (a node by its category and its parent node).
    $memo = [];
    $resolve = null;
    // $path: the rows on the way; a row met again is a cycle, keyed by its own content (without
    // relations), and no result below a cycle is cached, so the key does not depend on the row order.
    // The result is the natural key (string), false for a column that is no relation, or null for a null value.
    $resolve = static function (string $table, string $column, $value, array $path = [], bool &$cyclic = false) use (&$resolve, &$memo, $relations, $rowsByKey, $ignored) {
        if (!isset($relations[$table][$column])) {
            return false;
        }
        if ($value === null) {
            return null;
        }
        [$targetTable, $targetColumn] = $relations[$table][$column];
        $target = $targetTable . '.' . $targetColumn;
        $id = (string)$value;
        $row = $rowsByKey[$target][$id] ?? null;
        if ($row === null) {
            return 'missing';
        }
        $node = $target . '#' . $id;
        if (isset($path[$node])) {
            $cyclic = true;
            $own = array_filter($row, static fn ($c): bool => !str_starts_with((string)$c, 'fk_'), ARRAY_FILTER_USE_KEY);

            return 'cycle:' . md5(ds_normalise_row($own, $targetTable, null, $ignored));
        }
        if (isset($memo[$node])) {
            return $memo[$node];
        }
        $path[$node] = true;
        $below = false;
        $key = md5(ds_normalise_row($row, $targetTable, static function (string $c, $v) use (&$resolve, $targetTable, $path, &$below) {
            return $resolve($targetTable, $c, $v, $path, $below);
        }, $ignored));
        if ($below) {
            $cyclic = true;
        } else {
            $memo[$node] = $key;
        }

        return $key;
    };
    $result = [];
    foreach ($tables as $table) {
        $hashes = [];
        $resolveIn = static fn (string $c, $v) => $resolve($table, $c, $v);
        $statement = $pdo->query('SELECT * FROM ' . $quote($table));
        while (($row = $statement->fetch(PDO::FETCH_ASSOC)) !== false) {
            $hashes[] = md5(ds_normalise_row($row, $table, $resolveIn, $ignored));
        }
        sort($hashes);
        $result[(string)$table] = ['rows' => count($hashes), 'hash' => md5(implode('', $hashes))];
    }
    sort($skipped);

    return $result;
}

function ds_http_get(string $url): ?string
{
    $body = @file_get_contents($url, false, stream_context_create(['http' => ['timeout' => 20, 'ignore_errors' => true]]));
    if ($body === false) {
        return null;
    }
    // An HTTP error status is no answer.
    foreach ($http_response_header ?? [] as $header) {
        if (preg_match('~^HTTP/\S+\s+(\d{3})~', $header, $m) && (int)$m[1] >= 400) {
            return null;
        }
    }

    return $body;
}

/**
 * @param (callable(string): ?string)|null $get replaceable probe: url => response body
 *
 * The count comes from `_count`: a search request refreshes a shard that was not refreshed yet, and
 * `docs.count` of `_cat/indices` does not.
 *
 * @return array<string, int>|null index => document count; empty when no search engine is configured,
 *                                  null when the configured host gives no list of indices or no count
 */
function ds_dump_search(array $env, ?callable $get = null): ?array
{
    $host = $env['SPRYKER_SEARCH_HOST'] ?? '';
    if ($host === '') {
        return [];
    }
    $get ??= 'ds_http_get';
    $base = sprintf('http://%s:%s/', $host, $env['SPRYKER_SEARCH_PORT'] ?? '9200');
    $body = $get($base . '_cat/indices?format=json');
    $indices = $body === null ? null : json_decode($body, true);
    if (!is_array($indices) || !array_is_list($indices)) {
        return null;
    }
    $counts = [];
    foreach ($indices as $index) {
        if (isset($index['index']) && !str_starts_with((string)$index['index'], '.')) {
            $reply = json_decode((string)$get($base . rawurlencode((string)$index['index']) . '/_count'), true);
            if (!is_array($reply) || !is_int($reply['count'] ?? null)) {
                return null;
            }
            $counts[(string)$index['index']] = $reply['count'];
        }
    }
    uksort($counts, 'ds_compare_keys');

    return $counts;
}

/**
 * Hash of the mappings and settings of each index, without the values that differ per install.
 *
 * @param (callable(string): ?string)|null $get
 *
 * @return array<string, string|null> index => hash; null when its mappings or settings could not be read
 */
function ds_dump_search_schema(array $env, array $indexNames, ?callable $get = null): array
{
    $get ??= 'ds_http_get';
    $base = sprintf('http://%s:%s/', $env['SPRYKER_SEARCH_HOST'] ?? '', $env['SPRYKER_SEARCH_PORT'] ?? '9200');
    $drop = ['creation_date', 'uuid', 'version', 'provided_name'];
    $result = [];
    foreach ($indexNames as $index) {
        $parts = [];
        foreach (['_mapping', '_settings'] as $part) {
            $decoded = json_decode((string)$get($base . rawurlencode($index) . '/' . $part), true);
            $body = is_array($decoded) ? reset($decoded) : null;
            if (!is_array($body)) {
                $parts = null;

                break;
            }
            $parts[$part] = ds_strip_keys($body, $drop);
        }
        $result[$index] = $parts === null ? null : md5((string)json_encode($parts));
    }
    uksort($result, 'ds_compare_keys');

    return $result;
}

/**
 * @param mixed $value
 *
 * @return mixed
 */
function ds_strip_keys($value, array $drop)
{
    if (!is_array($value)) {
        return $value;
    }
    $clean = [];
    foreach ($value as $key => $item) {
        if (!in_array($key, $drop, true)) {
            $clean[$key] = ds_strip_keys($item, $drop);
        }
    }
    uksort($clean, 'ds_compare_keys');

    return $clean;
}

/**
 * Key count per key prefix (first two segments of the key). Reads with SCAN only.
 *
 * @param (callable(): list<string>)|null $keys replaceable probe returning all key names
 *
 * @return array<string, int>|null null when the configured host does not answer or refuses AUTH
 */
function ds_dump_redis(array $env, ?callable $keys = null): ?array
{
    $host = $env['SPRYKER_KEY_VALUE_STORE_HOST'] ?? '';
    if ($keys === null && $host === '') {
        return [];
    }
    $names = $keys !== null ? $keys() : ds_redis_scan(
        $host,
        (int)($env['SPRYKER_KEY_VALUE_STORE_PORT'] ?? 6379),
        $env['SPRYKER_KEY_VALUE_STORE_PASSWORD'] ?? '',
        (int)($env['SPRYKER_KEY_VALUE_STORE_NAMESPACE'] ?? 0),
    );
    if ($names === null) {
        return null;
    }
    $counts = [];
    foreach ($names as $name) {
        $prefix = implode(':', array_slice(explode(':', $name), 0, 2));
        $counts[$prefix] = ($counts[$prefix] ?? 0) + 1;
    }
    uksort($counts, 'ds_compare_keys');

    return $counts;
}

/**
 * @param int $database the database of the key-value store (SPRYKER_KEY_VALUE_STORE_NAMESPACE)
 *
 * @return list<string>|null null when the host does not answer, refuses AUTH or SELECT, or gives an error
 */
function ds_redis_scan(string $host, int $port, string $password, int $database = 0): ?array
{
    $socket = @fsockopen($host, $port, $errorCode, $errorMessage, 5);
    if ($socket === false) {
        return null;
    }
    stream_set_timeout($socket, 10);
    $send = static function (array $arguments) use ($socket) {
        $command = '*' . count($arguments) . "\r\n";
        foreach ($arguments as $argument) {
            $command .= '$' . strlen((string)$argument) . "\r\n" . $argument . "\r\n";
        }
        fwrite($socket, $command);
        $read = static function () use (&$read, $socket) {
            $line = rtrim((string)fgets($socket), "\r\n");
            $type = $line[0] ?? '';
            $payload = (string)substr($line, 1);
            if ($type === '$') {
                if ((int)$payload < 0) {
                    return null;
                }
                $data = stream_get_contents($socket, (int)$payload + 2);

                return substr((string)$data, 0, (int)$payload);
            }
            if ($type === '*') {
                $items = [];
                for ($i = 0; $i < (int)$payload; $i++) {
                    $items[] = $read();
                }

                return $items;
            }

            if ($type === '-' || $type === '') {
                return false;
            }

            return $type === ':' ? (int)$payload : $payload;
        };

        return $read();
    };
    if ($password !== '' && $send(['AUTH', $password]) !== 'OK') {
        fclose($socket);

        return null;
    }
    if ($database !== 0 && $send(['SELECT', (string)$database]) !== 'OK') {
        fclose($socket);

        return null;
    }
    $names = [];
    $cursor = '0';
    do {
        $reply = $send(['SCAN', $cursor, 'COUNT', '1000']);
        if (!is_array($reply) || count($reply) < 2) {
            fclose($socket);

            return null;
        }
        $cursor = (string)$reply[0];
        foreach ((array)$reply[1] as $name) {
            $names[(string)$name] = (string)$name;
        }
    } while ($cursor !== '0');
    fclose($socket);

    return array_values($names);
}

/**
 * @return list<string> one line per difference
 */
function ds_compare(array $a, array $b): array
{
    $differences = [];
    $tables = array_unique(array_merge(array_keys($a['tables'] ?? []), array_keys($b['tables'] ?? [])));
    sort($tables);
    foreach ($tables as $table) {
        $left = $a['tables'][$table] ?? null;
        $right = $b['tables'][$table] ?? null;
        if ($left === null || $right === null) {
            $differences[] = sprintf('table %s exists only in %s', $table, $left === null ? 'the second dump' : 'the first dump');
        } elseif ($left['rows'] !== $right['rows']) {
            $differences[] = sprintf('table %s: %d rows vs %d rows', $table, $left['rows'], $right['rows']);
        } elseif ($left['hash'] !== $right['hash']) {
            $differences[] = sprintf('table %s: same row count (%d), different content', $table, $left['rows']);
        }
    }
    $indices = array_unique(array_merge(array_keys($a['search'] ?? []), array_keys($b['search'] ?? [])));
    sort($indices);
    foreach ($indices as $index) {
        $left = $a['search'][$index] ?? null;
        $right = $b['search'][$index] ?? null;
        if ($left !== $right) {
            $differences[] = sprintf('search index %s: %s vs %s documents', $index, $left ?? 'none', $right ?? 'none');
        }
    }

    foreach (['redis' => 'key-value prefix %s: %s vs %s keys', 'searchSchema' => 'search index %s mappings/settings: hash %s vs %s'] as $section => $format) {
        if (!isset($a[$section]) && !isset($b[$section])) {
            continue;
        }
        $names = array_unique(array_merge(array_keys($a[$section] ?? []), array_keys($b[$section] ?? [])));
        sort($names);
        foreach ($names as $name) {
            $left = $a[$section][$name] ?? null;
            $right = $b[$section][$name] ?? null;
            // A schema hash that is null was not read: the index cannot be compared, also when both are null.
            $unread = array_filter([
                'the first dump' => array_key_exists($name, $a[$section] ?? []) && $left === null,
                'the second dump' => array_key_exists($name, $b[$section] ?? []) && $right === null,
            ]);
            if ($unread !== []) {
                $differences[] = sprintf('search index %s mappings/settings: not read in %s, not compared', $name, implode(' and ', array_keys($unread)));
            } elseif ($left !== $right) {
                $differences[] = sprintf($format, $name, $left ?? 'none', $right ?? 'none');
            }
        }
    }

    return $differences;
}

function ds_file(string $labelOrPath): string
{
    return is_file($labelOrPath) ? $labelOrPath : __DIR__ . '/state-' . $labelOrPath . '.json';
}

function ds_main(array $argv): int
{
    $usage = "usage: php dump-state.php --dump <label> [--dsn <dsn>] [--user <name>] [--password-env <VAR>] [--ignore-column <table.column>]...\n       php dump-state.php --compare <label|file> <label|file>\n";
    $mode = $argv[1] ?? '';
    if ($mode === '--compare' && isset($argv[2], $argv[3])) {
        $fileA = realpath(ds_file($argv[2]));
        $fileB = realpath(ds_file($argv[3]));
        if ($fileA !== false && $fileA === $fileB) {
            fwrite(STDERR, "both arguments name the same dump: $fileA\n");

            return 2;
        }
        $a = $fileA === false ? null : json_decode((string)file_get_contents($fileA), true);
        $b = $fileB === false ? null : json_decode((string)file_get_contents($fileB), true);
        if (!is_array($a) || !is_array($b)) {
            fwrite(STDERR, "cannot read both dumps\n");

            return 2;
        }
        foreach ([$argv[2] => $a, $argv[3] => $b] as $name => $dump) {
            if (!is_array($dump['tables'] ?? null) || $dump['tables'] === []) {
                fwrite(STDERR, "$name is not a dump of this script: no tables\n");

                return 2;
            }
        }
        // A row hash without a column cannot be compared with a row hash with it.
        $ignored = [$a['ignoredColumns'] ?? null, $b['ignoredColumns'] ?? null];
        if ($ignored[0] !== $ignored[1]) {
            fwrite(STDERR, sprintf(
                "the dumps leave out other columns (%s: %s; %s: %s): dump both with the same --ignore-column options\n",
                $argv[2],
                implode(', ', (array)$ignored[0]) ?: 'none',
                $argv[3],
                implode(', ', (array)$ignored[1]) ?: 'none',
            ));

            return 2;
        }
        $differences = ds_compare($a, $b);
        // A relation column without a target is left out of both dumps: listed, no difference.
        $notCompared = array_values(array_unique(array_merge((array)($a['notCompared'] ?? []), (array)($b['notCompared'] ?? []))));
        sort($notCompared);
        // The result as evidence for the release-step proof, next to the dumps.
        $partsMissing = [];
        foreach ([$argv[2] => $a, $argv[3] => $b] as $name => $dump) {
            foreach (['database' => 'the database', 'keyValue' => 'the key-value storage', 'search' => 'the search engine'] as $part => $what) {
                if (($dump['parts'][$part] ?? false) !== true) {
                    $partsMissing[] = "{$what} not dumped in {$name}" . ($part === 'database' ? '' : ' (its host was not set)');
                }
            }
        }
        $report = [
            'createdAt' => date('c'),
            'dumps' => array_map(static fn (string $file, array $dump): array => ['file' => basename($file), 'label' => $dump['label'] ?? null, 'createdAt' => $dump['createdAt'] ?? null], [$fileA, $fileB], [$a, $b]),
            'verdict' => $differences === [] ? 'equal' : 'different',
            'differences' => $differences,
            'notCompared' => array_merge($notCompared, $partsMissing),
            'ignoredColumns' => (array)$ignored[0],
        ];
        if (@file_put_contents(__DIR__ . '/' . DS_COMPARE_REPORT, json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n") === false) {
            fwrite(STDERR, 'cannot write ' . DS_COMPARE_REPORT . "\n");

            return 2;
        }
        fwrite(STDOUT, $differences === []
            ? sprintf("EQUAL: %s and %s hold the same data (%d tables, %d search indices, %d key prefixes).\n", $argv[2], $argv[3], count($a['tables'] ?? []), count($a['search'] ?? []), count($a['redis'] ?? []))
            : sprintf("%d difference(s) between %s and %s:\n  %s\n", count($differences), $argv[2], $argv[3], implode("\n  ", $differences)));
        if ($notCompared !== []) {
            fwrite(STDOUT, 'not compared (no target table found), no difference: ' . implode(', ', $notCompared) . "\n");
        }
        if ((array)$ignored[0] !== []) {
            fwrite(STDOUT, 'left out (differ on every install): ' . implode(', ', (array)$ignored[0]) . "\n");
        }

        return $differences === [] ? 0 : 1;
    }
    if ($mode !== '--dump' || !isset($argv[2]) || str_starts_with($argv[2], '-')) {
        fwrite(STDERR, $usage);

        return 2;
    }
    $label = $argv[2];
    if (!preg_match('/^[A-Za-z0-9_.-]+$/', $label) || str_contains($label, '..')) {
        fwrite(STDERR, "the label must be letters, digits, _ . - (no path)\n" . $usage);

        return 2;
    }
    $options = ['dsn' => null, 'user' => null, 'password-env' => null];
    $ignored = DS_IGNORE_COLUMNS;
    for ($i = 3; $i < count($argv); $i++) {
        $key = (string)substr((string)$argv[$i], 2);
        if ($key === 'ignore-column') {
            $column = (string)($argv[++$i] ?? '');
            if (!preg_match('/^\w+\.\w+$/', $column)) {
                fwrite(STDERR, "--ignore-column needs <table>.<column>\n" . $usage);

                return 2;
            }
            $ignored[] = $column;

            continue;
        }
        if (!array_key_exists($key, $options)) {
            fwrite(STDERR, $usage);

            return 2;
        }
        $options[$key] = $argv[++$i] ?? null;
    }
    $ignored = array_values(array_unique($ignored));
    sort($ignored);
    $env = getenv();
    $engine = (string)($env['SPRYKER_DB_ENGINE'] ?? 'mysql');
    $dsn = $options['dsn'] ?? sprintf('%s:host=%s;port=%s;dbname=%s', $engine === 'pgsql' ? 'pgsql' : 'mysql', $env['SPRYKER_DB_HOST'] ?? 'localhost', $env['SPRYKER_DB_PORT'] ?? ($engine === 'pgsql' ? '5432' : '3306'), $env['SPRYKER_DB_DATABASE'] ?? '');
    $engine = strtolower((string)strtok($dsn, ':'));
    try {
        $pdo = new PDO($dsn, $options['user'] ?? ($env['SPRYKER_DB_USERNAME'] ?? null), $options['password-env'] !== null ? (getenv($options['password-env']) ?: null) : ($env['SPRYKER_DB_PASSWORD'] ?? null), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    } catch (PDOException $exception) {
        fwrite(STDERR, 'cannot connect: ' . $exception->getMessage() . "\n");

        return 2;
    }
    $search = ds_dump_search($env);
    if ($search === null) {
        fwrite(STDERR, sprintf("the search host %s:%s gives no list of indices or no document count; no dump written\n", $env['SPRYKER_SEARCH_HOST'], $env['SPRYKER_SEARCH_PORT'] ?? '9200'));

        return 2;
    }
    $redis = ds_dump_redis($env);
    if ($redis === null) {
        fwrite(STDERR, sprintf("the key-value host %s:%s does not answer or refuses AUTH or SELECT %s; no dump written\n", $env['SPRYKER_KEY_VALUE_STORE_HOST'], $env['SPRYKER_KEY_VALUE_STORE_PORT'] ?? '6379', $env['SPRYKER_KEY_VALUE_STORE_NAMESPACE'] ?? '0'));

        return 2;
    }
    $skipped = [];
    $dump = ['label' => $label, 'createdAt' => date('c'), 'tables' => ds_dump_tables($pdo, $engine, $skipped, $ignored), 'search' => $search];
    $dump['notCompared'] = $skipped;
    $dump['ignoredColumns'] = $ignored;
    $dump['searchSchema'] = $search === [] ? [] : ds_dump_search_schema($env, array_keys($search));
    $dump['redis'] = $redis;
    // Which parts were dumped: a part whose host is not set is not dumped.
    $dump['parts'] = ['database' => true, 'keyValue' => ($env['SPRYKER_KEY_VALUE_STORE_HOST'] ?? '') !== '', 'search' => ($env['SPRYKER_SEARCH_HOST'] ?? '') !== ''];
    $file = __DIR__ . '/state-' . $label . '.json';
    if (@file_put_contents($file, json_encode($dump, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n") === false) {
        fwrite(STDERR, "cannot write $file\n");

        return 2;
    }
    fwrite(STDOUT, sprintf("%s: %d tables, %d search indices, %d key prefixes -> %s\n", $label, count($dump['tables']), count($dump['search']), count($dump['redis']), $file));
    if ($skipped !== []) {
        fwrite(STDOUT, sprintf("not compared (no target table found), no difference: %s\n", implode(', ', $skipped)));
    }
    $unreadSchemas = array_keys(array_filter($dump['searchSchema'], static fn (?string $hash): bool => $hash === null));
    if ($unreadSchemas !== []) {
        fwrite(STDOUT, sprintf("not compared (mappings/settings not read): %s\n", implode(', ', $unreadSchemas)));
    }

    return 0;
}

if (realpath($argv[0] ?? '') === __FILE__) {
    exit(ds_main($argv));
}

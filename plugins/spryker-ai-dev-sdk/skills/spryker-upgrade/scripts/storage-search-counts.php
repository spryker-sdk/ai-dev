<?php

/**
 * Storage and search row counts: the number of rows in every `*_storage` and `*_search` table (the
 * Spryker publish tables), recorded before and after the upgrade on the same data.
 *
 * A publisher, a storage or search plugin, or an event subscriber lost in the upgrade leaves its
 * publish table with fewer rows, or none, after the same import. Counting the tables shows it
 * without opening a page.
 *
 * The database is reachable only from the cli container, so the script is standalone: copy it into
 * the state directory (inside the project, so the container sees it) and run it there.
 *
 * Usage:
 *   cp $UP/storage-search-counts.php .spryker-upgrade/state/
 *   docker/sdk cli php .spryker-upgrade/state/storage-search-counts.php --snapshot <label>
 *       [--dsn <pdo dsn>] [--user <name>] [--password-env <VAR>]
 *   php .spryker-upgrade/state/storage-search-counts.php --compare <before> <after>
 *
 * Connection: SPRYKER_DB_ENGINE (mysql|pgsql), SPRYKER_DB_HOST, SPRYKER_DB_PORT,
 * SPRYKER_DB_DATABASE, SPRYKER_DB_USERNAME and SPRYKER_DB_PASSWORD, as the Docker SDK sets them in the
 * cli container; --dsn, --user and --password-env (the name of the variable holding the password)
 * override them.
 *
 * --snapshot writes storage-search-counts-<label>.json next to this file. --compare takes two labels
 * or two file paths and writes storage-search-counts-report.json next to the <after> file.
 *
 * The comparison is valid only when both snapshots ran on the same data/import set and the same
 * stores, after a full import, with the publish queues drained (worker idle, queue lengths 0).
 *
 * --snapshot refuses (exit 1, nothing written) when a RabbitMQ queue holds messages. A `*.error` queue
 * with messages is no refusal: workers do not process it, so the snapshot names it in a NOTE line and
 * in `errorQueues`. Queues are keyed `<vhost>/<name>`. It reads the queue lengths from the management
 * API (SPRYKER_BROKER_API_HOST or SPRYKER_BROKER_HOST, port SPRYKER_BROKER_API_PORT or 15672; user and
 * password from SPRYKER_BROKER_API_USERNAME / SPRYKER_BROKER_API_PASSWORD, else SPRYKER_BROKER_USERNAME /
 * SPRYKER_BROKER_PASSWORD). --broker-url overrides the base URL: http or https only; it gets the user
 * and password of its own user info, else those of the environment only when its host and port are the
 * broker host and API port of the environment, else none. An answer that is not a non-empty JSON list of queues with a
 * count (`messages`, else `messages_ready` + `messages_unacknowledged`) is exit 2. A redirect is not
 * followed: it is exit 2, and the message names the host of the URL. It also records a
 * hash of data/import/**\/*.yml (any depth) and config/Shared/stores.php (the project root is two
 * folders above this file, or --project); no yml file there is exit 2. --compare refuses (exit 1)
 * when the hashes differ.
 *
 * Exit: --snapshot 0 written, 1 a queue is not empty, 2 usage, no data/import yml file, connection
 * or broker error. --compare
 * 0 no table lost rows, 1 a table lost rows, was emptied or disappeared, or the inputs hash differs,
 * 2 usage error or a missing snapshot. A snapshot written in the container is on the host only after
 * the file sync copied it: the missing-snapshot message names `mutagen sync flush --all`.
 */

declare(strict_types=1);

error_reporting(E_ALL & ~E_DEPRECATED);

const SSC_TABLE_PATTERN = '/^[A-Za-z0-9_]+_(storage|search)$/';
const SSC_CONDITIONS = [
    'same data/import set and same stores as the other snapshot',
    'a full import (data:import with the same configuration)',
    'publish queues drained before the snapshot (worker idle, queue lengths 0)',
];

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
 * The engine name for a PDO DSN or a Docker SDK engine value: mysql, pgsql or sqlite.
 */
function ssc_engine(string $dsnOrEngine): string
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
 * @param array<string, string> $options
 * @param array<string, string> $env
 *
 * @return array{dsn: string, user: ?string, password: ?string, engine: string, database: string, host: string}
 */
function ssc_connection(array $options, array $env): array
{
    $engine = ssc_engine($options['dsn'] ?? ($env['SPRYKER_DB_ENGINE'] ?? 'mysql'));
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
 * Row count of every `*_storage` and `*_search` base table, by table name.
 *
 * @return array<string, int>
 */
function ssc_count_tables(PDO $pdo, string $engine): array
{
    if ($engine === 'sqlite') {
        $listQuery = "SELECT name FROM sqlite_master WHERE type = 'table'";
    } elseif ($engine === 'pgsql') {
        $listQuery = "SELECT table_name FROM information_schema.tables WHERE table_schema = current_schema() AND table_type = 'BASE TABLE'";
    } else {
        $listQuery = "SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE'";
    }
    $quote = $engine === 'mysql' ? '`' : '"';
    $counts = [];
    foreach ($pdo->query($listQuery)->fetchAll(PDO::FETCH_COLUMN) as $table) {
        $table = (string)$table;
        if (preg_match(SSC_TABLE_PATTERN, $table) !== 1) {
            continue;
        }
        $counts[$table] = (int)$pdo->query('SELECT COUNT(*) FROM ' . $quote . $table . $quote)->fetchColumn();
    }
    ksort($counts);

    return $counts;
}

/**
 * The broker URL without its user info and the "user:password" to send to it: the user info of the URL,
 * else the credentials from the environment, but only when the URL host and port are the broker host
 * and API port of the environment (no port in the URL: 80 for http, 443 for https). Null when the URL
 * is not http or https.
 *
 * @param array<string, string> $env
 *
 * @return array{url: string, credentials: ?string}|null
 */
function ssc_broker_target(array $env, string $baseUrl): ?array
{
    $parts = parse_url($baseUrl);
    if (!is_array($parts) || !in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true) || ($parts['host'] ?? '') === '') {
        return null;
    }
    $scheme = strtolower($parts['scheme']);
    $url = $scheme . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '') . ($parts['path'] ?? '');
    if (isset($parts['user'])) {
        return ['url' => $url, 'credentials' => rawurldecode($parts['user']) . ':' . rawurldecode($parts['pass'] ?? '')];
    }
    $envHosts = array_filter([$env['SPRYKER_BROKER_API_HOST'] ?? '', $env['SPRYKER_BROKER_HOST'] ?? '']);
    $port = (int)($parts['port'] ?? ($scheme === 'https' ? 443 : 80));
    $envPort = (int)($env['SPRYKER_BROKER_API_PORT'] ?? 15672);
    if (!in_array(strtolower($parts['host']), array_map('strtolower', $envHosts), true) || $port !== $envPort) {
        return ['url' => $url, 'credentials' => null];
    }
    $credentials = ($env['SPRYKER_BROKER_API_USERNAME'] ?? ($env['SPRYKER_BROKER_USERNAME'] ?? 'guest')) . ':' . ($env['SPRYKER_BROKER_API_PASSWORD'] ?? ($env['SPRYKER_BROKER_PASSWORD'] ?? 'guest'));

    return ['url' => $url, 'credentials' => $credentials];
}

/**
 * Messages per queue (key: `<vhost>/<name>`, or the name when the API gives no vhost) from the RabbitMQ
 * management API. Read-only.
 *
 * @param array<string, string> $env
 * @param (callable(string, ?string): ?string)|null $fetch replaceable probe: (url, "user:password" or null) => body
 *
 * @return array<string, int>|null null when the broker cannot be read or the URL is not http or https
 */
function ssc_queue_lengths(array $env, ?string $baseUrl = null, ?callable $fetch = null): ?array
{
    $host = $env['SPRYKER_BROKER_API_HOST'] ?? ($env['SPRYKER_BROKER_HOST'] ?? '');
    $baseUrl ??= $host === '' ? '' : sprintf('http://%s:%s', $host, $env['SPRYKER_BROKER_API_PORT'] ?? '15672');
    $target = $baseUrl === '' ? null : ssc_broker_target($env, $baseUrl);
    if ($target === null) {
        return null;
    }
    $fetch ??= static function (string $url, ?string $userPassword): ?string {
        $header = $userPassword === null ? '' : 'Authorization: Basic ' . base64_encode($userPassword) . "\r\n";
        // No redirect is followed: a redirect would send the Authorization header to the new URL.
        $context = stream_context_create(['http' => ['timeout' => 15, 'header' => $header, 'ignore_errors' => true, 'follow_location' => 0]]);
        $body = @file_get_contents($url, false, $context);
        $status = (string)((function_exists('http_get_last_response_headers') ? http_get_last_response_headers() : ($http_response_header ?? null))[0] ?? '');
        if (preg_match('#^HTTP/\S+\s+(3\d\d)#', $status, $m) === 1) {
            fwrite(STDERR, sprintf("The broker at %s answered a redirect (HTTP %s). Redirects are not followed: pass the final URL with --broker-url.\n", (string)parse_url($url, PHP_URL_HOST), $m[1]));

            return null;
        }

        return $body === false ? null : $body;
    };
    $body = $fetch(rtrim($target['url'], '/') . '/api/queues', $target['credentials']);
    $queues = $body === null ? null : json_decode($body, true);
    // The API answers a JSON list of queue objects; an error body ({"error": ...}), an empty list or a
    // queue without a known count means the lengths are not known.
    if (!is_array($queues) || $queues === [] || !array_is_list($queues)) {
        return null;
    }
    $lengths = [];
    foreach ($queues as $queue) {
        if (!is_array($queue) || !isset($queue['name'])) {
            return null;
        }
        if (is_numeric($queue['messages'] ?? null)) {
            $count = (int)$queue['messages'];
        } elseif (is_numeric($queue['messages_ready'] ?? null) || is_numeric($queue['messages_unacknowledged'] ?? null)) {
            $count = (int)($queue['messages_ready'] ?? 0) + (int)($queue['messages_unacknowledged'] ?? 0);
        } else {
            return null;
        }
        $lengths[(isset($queue['vhost']) ? $queue['vhost'] . '/' : '') . $queue['name']] = $count;
    }
    ksort($lengths);

    return $lengths;
}

/**
 * Hash of the import manifests (data/import/**\/*.yml, at any depth) and the store list: two snapshots
 * are comparable only when equal. Null when data/import holds no yml file (a wrong project root).
 */
function ssc_inputs_hash(string $projectRoot): ?string
{
    $files = [];
    if (is_dir($projectRoot . '/data/import')) {
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($projectRoot . '/data/import', FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file->isFile() && strtolower($file->getExtension()) === 'yml') {
                $files[] = $file->getPathname();
            }
        }
    }
    if ($files === []) {
        return null;
    }
    $files[] = $projectRoot . '/config/Shared/stores.php';
    sort($files);
    $parts = [];
    foreach ($files as $file) {
        $parts[] = substr($file, strlen($projectRoot)) . ':' . (is_file($file) ? md5_file($file) : 'missing');
    }

    return md5(implode("\n", $parts));
}

/**
 * The snapshot document for a set of counts.
 *
 * @param array<string, int> $counts
 *
 * @return array<string, mixed>
 */
function ssc_snapshot(string $label, string $engine, string $database, string $host, array $counts): array
{
    return [
        'label' => $label,
        'createdAt' => date('c'),
        'engine' => $engine,
        'database' => $database,
        'host' => $host,
        'tableCount' => count($counts),
        'totalRows' => array_sum($counts),
        'validWhen' => SSC_CONDITIONS,
        'tables' => $counts,
    ];
}

/**
 * Per-table comparison of two snapshots. Status: same, grew, dropped, emptied, disappeared, appeared.
 * dropped, emptied and disappeared fail the comparison.
 *
 * @param array<string, int> $before
 * @param array<string, int> $after
 *
 * @return list<array{table: string, before: ?int, after: ?int, delta: ?int, status: string, failing: bool}>
 */
function ssc_compare(array $before, array $after): array
{
    $tables = array_unique(array_merge(array_keys($before), array_keys($after)));
    sort($tables);
    $rows = [];
    foreach ($tables as $table) {
        $old = $before[$table] ?? null;
        $new = $after[$table] ?? null;
        if ($new === null) {
            $status = 'disappeared';
        } elseif ($old === null) {
            $status = 'appeared';
        } elseif ($old > 0 && $new === 0) {
            $status = 'emptied';
        } elseif ($new < $old) {
            $status = 'dropped';
        } elseif ($new > $old) {
            $status = 'grew';
        } else {
            $status = 'same';
        }
        $rows[] = [
            'table' => $table,
            'before' => $old,
            'after' => $new,
            'delta' => $old !== null && $new !== null ? $new - $old : null,
            'status' => $status,
            'failing' => in_array($status, ['disappeared', 'emptied', 'dropped'], true),
        ];
    }

    return $rows;
}

/**
 * The snapshot file for a label or path: the path itself, next to this script, or in the project's
 * state directory.
 */
function ssc_snapshot_file(string $labelOrPath): ?string
{
    if (is_file($labelOrPath)) {
        return $labelOrPath;
    }
    $name = 'storage-search-counts-' . $labelOrPath . '.json';
    $stateDir = getenv('SPRYKER_UPGRADE_STATE_DIR');
    $candidates = [__DIR__ . '/' . $name, getcwd() . '/.spryker-upgrade/state/' . $name];
    if (is_string($stateDir) && $stateDir !== '') {
        array_unshift($candidates, $stateDir . '/' . $name);
    }
    foreach ($candidates as $candidate) {
        if (is_file($candidate)) {
            return $candidate;
        }
    }

    return null;
}

/**
 * @return array{0: ?string, 1: array<string, string>, 2: list<string>} mode, options, positional arguments
 */
function ssc_parse_arguments(array $arguments): array
{
    $mode = null;
    $options = [];
    $positional = [];
    for ($i = 0; $i < count($arguments); $i++) {
        $argument = $arguments[$i];
        if (in_array($argument, ['--snapshot', '--compare', '--help'], true)) {
            $mode = substr($argument, 2);
        } elseif (in_array($argument, ['--dsn', '--user', '--password-env', '--project', '--broker-url'], true) && isset($arguments[$i + 1])) {
            $options[substr($argument, 2)] = $arguments[++$i];
        } elseif (preg_match('/^--(dsn|user|password-env|project|broker-url)=(.*)$/', $argument, $m)) {
            $options[$m[1]] = $m[2];
        } elseif (str_starts_with($argument, '--')) {
            return [null, [], [$argument]];
        } else {
            $positional[] = $argument;
        }
    }

    return [$mode, $options, $positional];
}

function ssc_main(array $argv): int
{
    $usage = "Usage: php storage-search-counts.php --snapshot <label> [--dsn <dsn>] [--user <name>] [--password-env <VAR>] [--project <dir>] [--broker-url <url>]\n"
        . "       php storage-search-counts.php --compare <before> <after>\n";
    [$mode, $options, $positional] = ssc_parse_arguments(array_slice($argv, 1));
    if ($mode === 'help') {
        fwrite(STDOUT, $usage);

        return 0;
    }

    if ($mode === 'snapshot') {
        $label = $positional[0] ?? '';
        if (count($positional) !== 1 || preg_match('/^[A-Za-z0-9_.-]+$/', $label) !== 1) {
            fwrite(STDERR, "--snapshot needs one label (letters, digits, _ . -).\n" . $usage);

            return 2;
        }
        $projectRoot = $options['project'] ?? dirname(__DIR__, 2);
        $inputsHash = ssc_inputs_hash($projectRoot);
        if ($inputsHash === null) {
            fwrite(STDERR, "No data/import/**/*.yml file under $projectRoot: pass the project root with --project. No snapshot written.\n");

            return 2;
        }
        if (isset($options['broker-url']) && ssc_broker_target([], $options['broker-url']) === null) {
            fwrite(STDERR, "--broker-url must be an http:// or https:// URL with a host. No snapshot written.\n");

            return 2;
        }
        $connection = ssc_connection($options, getenv());
        $lengths = ssc_queue_lengths(getenv(), $options['broker-url'] ?? null);
        if ($lengths === null) {
            fwrite(STDERR, "Cannot read the queue lengths: no broker host (set SPRYKER_BROKER_API_HOST or pass --broker-url), no answer, a redirect, an error answer, no queue, or a queue without a message count. No snapshot written.\n");

            return 2;
        }
        // Workers do not process *.error queues: their messages are reported, never a refusal.
        $busy = array_filter($lengths, static fn (int $n, $name): bool => $n > 0 && !str_ends_with((string)$name, '.error'), ARRAY_FILTER_USE_BOTH);
        if ($busy !== []) {
            fwrite(STDOUT, sprintf("REFUSED: %d queue(s) are not empty; let the workers process them and run again. No snapshot written.\n", count($busy)));
            foreach (array_slice($busy, 0, 8, true) as $name => $n) {
                fwrite(STDOUT, "  $name: $n\n");
            }

            return 1;
        }
        $errorQueues = array_filter($lengths, static fn (int $n): bool => $n > 0);
        if (!isset($options['dsn']) && ($connection['host'] === '' || $connection['database'] === '')) {
            fwrite(STDERR, "SPRYKER_DB_HOST / SPRYKER_DB_DATABASE are not set: run inside the cli container (docker/sdk cli php …) or pass --dsn.\n");

            return 2;
        }
        try {
            $pdo = new PDO($connection['dsn'], $connection['user'], $connection['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $counts = ssc_count_tables($pdo, $connection['engine']);
        } catch (Throwable $exception) {
            fwrite(STDERR, 'Database error: ' . $exception->getMessage() . "\n");

            return 2;
        }
        $snapshot = ssc_snapshot($label, $connection['engine'], $connection['database'], $connection['host'], $counts);
        $snapshot['inputsHash'] = $inputsHash;
        $snapshot['errorQueues'] = $errorQueues;
        $file = __DIR__ . '/storage-search-counts-' . $label . '.json';
        file_put_contents($file, json_encode($snapshot, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
        fwrite(STDOUT, sprintf(
            "Snapshot '%s' written: %s\n  %s database %s: %d storage/search tables, %d rows.\n",
            $label,
            $file,
            $connection['engine'],
            $connection['database'],
            $snapshot['tableCount'],
            $snapshot['totalRows']
        ));
        if ($snapshot['totalRows'] === 0) {
            fwrite(STDOUT, "  NOTE: no rows — the environment holds no published data, so this snapshot cannot detect a loss.\n");
        }
        foreach ($errorQueues as $name => $n) {
            fwrite(STDOUT, "  NOTE: error queue $name holds $n message(s); workers do not process it. Report it; do not purge it.\n");
        }

        return 0;
    }

    if ($mode === 'compare') {
        if (count($positional) !== 2) {
            fwrite(STDERR, $usage);

            return 2;
        }
        $files = array_map('ssc_snapshot_file', $positional);
        foreach ($files as $index => $file) {
            if ($file === null) {
                fwrite(STDERR, "No snapshot found for '{$positional[$index]}' (storage-search-counts-{$positional[$index]}.json).\n"
                    . "A snapshot written in the container reaches the host through the file sync. Run `mutagen sync flush --all` (or wait for the sync), then run --compare again; or run --compare in the container too.\n");

                return 2;
            }
        }
        [$before, $after] = array_map(static fn(string $f): array => json_decode((string)file_get_contents($f), true) ?: [], $files);
        $rows = ssc_compare((array)($before['tables'] ?? []), (array)($after['tables'] ?? []));
        $failing = array_values(array_filter($rows, static fn(array $r): bool => $r['failing']));
        $notes = [];
        foreach (['engine', 'database'] as $field) {
            if (($before[$field] ?? null) !== ($after[$field] ?? null)) {
                $notes[] = sprintf('%s differs: %s vs %s', $field, $before[$field] ?? '-', $after[$field] ?? '-');
            }
        }
        if (isset($before['inputsHash'], $after['inputsHash']) && $before['inputsHash'] !== $after['inputsHash']) {
            fwrite(STDOUT, "REFUSED: the data/import manifests or the store list changed between the snapshots. Take both on the same data.\n");

            return 1;
        }
        $reportFile = dirname((string)$files[1]) . '/storage-search-counts-report.json';
        file_put_contents($reportFile, json_encode([
            'createdAt' => date('c'),
            'before' => ['label' => $before['label'] ?? null, 'createdAt' => $before['createdAt'] ?? null, 'tableCount' => $before['tableCount'] ?? null, 'totalRows' => $before['totalRows'] ?? null],
            'after' => ['label' => $after['label'] ?? null, 'createdAt' => $after['createdAt'] ?? null, 'tableCount' => $after['tableCount'] ?? null, 'totalRows' => $after['totalRows'] ?? null],
            'validWhen' => SSC_CONDITIONS,
            'notes' => $notes,
            'failing' => count($failing),
            'rows' => $rows,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");

        fwrite(STDOUT, sprintf("Storage/search rows: %s (%d rows) -> %s (%d rows)\n\n", $before['label'] ?? '?', $before['totalRows'] ?? 0, $after['label'] ?? '?', $after['totalRows'] ?? 0));
        foreach ($rows as $row) {
            if ($row['status'] === 'same') {
                continue;
            }
            fwrite(STDOUT, sprintf(
                "  %-11s %-60s %8s -> %-8s %s\n",
                strtoupper($row['status']),
                $row['table'],
                $row['before'] ?? '-',
                $row['after'] ?? '-',
                $row['delta'] === null ? '' : sprintf('%+d', $row['delta'])
            ));
        }
        foreach ($notes as $note) {
            fwrite(STDOUT, "  NOTE: $note\n");
        }
        fwrite(STDOUT, "\nValid only when: " . implode('; ', SSC_CONDITIONS) . ".\n");
        fwrite(STDOUT, $failing === []
            ? "OK: no storage/search table lost rows.\n"
            : sprintf("FOUND %d table(s) that lost rows or disappeared: trace each to its publisher and storage/search plugin wiring.\n", count($failing)));
        fwrite(STDOUT, "Full report: $reportFile\n");

        return $failing === [] ? 0 : 1;
    }

    fwrite(STDERR, $positional !== [] && str_starts_with($positional[0], '--') ? "Unknown argument: {$positional[0]}\n" . $usage : $usage);

    return 2;
}

if (realpath($argv[0] ?? '') === __FILE__) {
    exit(ssc_main($argv));
}

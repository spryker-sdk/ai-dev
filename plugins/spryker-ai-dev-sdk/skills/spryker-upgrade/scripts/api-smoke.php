<?php

/**
 * Glue API smoke check: calls every GET route of the project's Glue applications without credentials
 * and, with --user, with a token; records the status code and the top-level response keys of each
 * call; compares them with the Phase 0 baseline.
 *
 * The route list of an application is the union of the GET paths in its OpenAPI documents:
 *   glue             src/Generated/Glue/Specification/spryker_rest_api.schema.yml
 *                    (console rest-api:generate:documentation: the REST API resource route plugins)
 *   glue-storefront  src/Generated/GlueStorefront/Specification/spryker_storefront_api.schema.yml
 *   glue-backend     src/Generated/GlueBackend/Specification/spryker_backend_api.schema.yml
 *                    (glue api:generate:documentation: the Storefront API and Backend API applications)
 *   every app        <state dir>/openapi-<app>.json (glue api:openapi:export: the API Platform resources)
 *   --spec <app>=<file>  one more OpenAPI file (JSON, or YAML in the block style these commands write)
 * A comparing run also calls every route of the baseline, so a route that left the list is still called.
 *
 * Usage:
 *   php $UP/api-smoke.php [--app glue,glue-backend] [--user <app>=<user>]... [--spec <app>=<file>]...
 *                         [--deploy-file deploy.dev.yml] [--region <region or store>] [--max 300]
 *                         [--timeout 30] [--insecure] [--baseline [--force]] [--limit N] [--category <name>]
 *
 *   --app       the Glue applications to call (default: each of glue, glue-storefront, glue-backend
 *               that the deploy file names)
 *   --user      log in to <app> with spryker-runtime's login (runtime.php login <app> <user>); the
 *               password comes from SPRYKER_RUNTIME_PASSWORD or the project's seeded accounts
 *   --baseline  write api-smoke-baseline.json (Phase 0) instead of api-smoke-report.json
 *
 * GET only. A path with a parameter is called with the id of the first item (`data[0].id`) of the
 * collection route before the parameter (`/carts/{id}` with the first id of `/carts`); a path with a
 * second parameter, or without such an id, is skipped and named in the report. Only hosts the deploy
 * file names, and only when each of them is local (df_is_local_host()); redirects are not followed.
 *
 * Findings: a 5xx (new against the baseline), a changed status code, changed top-level response keys,
 * no answer. A route that answers 200 without credentials is a NOTE, not a finding.
 *
 * Not applicable: when the deploy file names no Glue application (and --app is not given), or no
 * OpenAPI document of the applications exists, --baseline writes a baseline with the reason in
 * "notApplicable" and no calls, and exits 0. A later run without --baseline against that baseline
 * says so, writes no report and exits 0.
 *
 * Exit 0 no new finding, or not applicable; 1 a new finding (with --baseline: any 5xx or no answer);
 * 2 usage error, no deploy file, no route list (without --baseline), a failed login, an application
 * that answers no call, or an existing baseline without --force; exit 2 writes no report and no
 * baseline.
 */

declare(strict_types=1);

error_reporting(E_ALL & ~E_DEPRECATED);

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/../../spryker-runtime/scripts/runtime.php';

const AS_NAME = 'api-smoke';
const AS_DEFAULT_MAX = 300;

/** The Glue applications: the login of spryker-runtime and the generated OpenAPI documents. */
const AS_APPS = [
    'glue' => ['login' => 'glue', 'specs' => ['src/Generated/Glue/Specification/spryker_rest_api.schema.yml']],
    'glue-storefront' => ['login' => 'glue-storefront', 'specs' => ['src/Generated/GlueStorefront/Specification/spryker_storefront_api.schema.yml']],
    'glue-backend' => ['login' => 'glue-backend', 'specs' => ['src/Generated/GlueBackend/Specification/spryker_backend_api.schema.yml']],
];

const AS_ACTIONS = [
    '[5xx]' => 'find the exception of the call in the application log (docker/sdk logs) and fix the cause; a new 5xx is upgrade damage.',
    '[status]' => 'find the change in the migration guide or the tag diff of the module that owns the route: an intended change goes into the report as a behaviour change, any other change is upgrade damage.',
    '[keys]' => 'find the change in the migration guide or the tag diff of the module that owns the route: an intended change goes into the report as a behaviour change, any other change is upgrade damage.',
    '[no-answer]' => 'check that the application container runs and answers, then run the check again.',
];

const AS_HELP = <<<'HELP'
Usage: php api-smoke.php [--app glue,glue-backend] [--user <app>=<user>]... [--spec <app>=<file>]...
                         [--deploy-file deploy.dev.yml] [--region <region or store>] [--max 300]
                         [--timeout 30] [--insecure] [--baseline [--force]] [--limit N] [--category <name>]
Local hosts only: localhost, 127.0.0.0/8, ::1, *.local, *.localhost, *.test, or a name with loopback addresses only.
Not local: a private address, host.docker.internal, a name that does not resolve. Requests go to the checked address, no proxy.
Calls every GET route of the Glue applications without credentials and, with --user, with a token.
--baseline writes api-smoke-baseline.json; a run without it compares with that file.
No Glue application in the deploy file, or no OpenAPI document: --baseline records "not applicable"
with the reason (exit 0); a later compare says so (exit 0).
Exit 0 no new finding or not applicable, 1 a new finding, 2 usage, no route list, failed login, no answer.

HELP;

/**
 * The values of a repeatable option `--name value` / `--name=value`, removed from $argv.
 *
 * @param list<string> $argv
 *
 * @return list<string>|null null when the option has no value
 */
function as_take_option(array &$argv, string $name): ?array
{
    $values = [];
    $kept = [];
    for ($i = 0; $i < count($argv); $i++) {
        $arg = $argv[$i];
        if ($arg === '--' . $name) {
            if (!isset($argv[$i + 1]) || str_starts_with($argv[$i + 1], '--')) {
                return null;
            }
            $values[] = $argv[++$i];
            continue;
        }
        if (str_starts_with($arg, '--' . $name . '=')) {
            $values[] = substr($arg, strlen($name) + 3);
            continue;
        }
        $kept[] = $arg;
    }
    $argv = $kept;

    return $values;
}

/**
 * The GET paths of an OpenAPI document: JSON, or YAML in block style (path keys one level under
 * `paths:`, the methods one level deeper). A string with the reason when the document has no `paths`.
 *
 * @return list<string>|string
 */
function as_spec_get_paths(string $contents): array|string
{
    $json = json_decode($contents, true);
    if (is_array($json)) {
        if (!array_key_exists('paths', $json) || !is_array($json['paths'])) {
            return 'no `paths` in the document';
        }
        $paths = [];
        foreach ($json['paths'] as $path => $operations) {
            if (is_array($operations) && array_key_exists('get', array_change_key_case($operations, CASE_LOWER))) {
                $paths[] = (string)$path;
            }
        }
        sort($paths);

        return $paths;
    }

    $lines = preg_split('/\r?\n/', $contents) ?: [];
    $start = null;
    foreach ($lines as $index => $line) {
        if (preg_match('/^paths:\s*(.*)$/', $line, $m)) {
            if (preg_match('/^\{\s*\}$/', trim($m[1]))) {
                return [];
            }
            $start = $index + 1;
            break;
        }
    }
    if ($start === null) {
        return 'no `paths:` key at the start of a line (the YAML is not in block style, or not OpenAPI)';
    }
    $pathIndent = null;
    $methodIndent = null;
    $current = null;
    $paths = [];
    for ($i = $start; $i < count($lines); $i++) {
        $line = rtrim($lines[$i]);
        if (trim($line) === '' || str_starts_with(ltrim($line), '#')) {
            continue;
        }
        $indent = strlen($line) - strlen(ltrim($line, ' '));
        if ($indent === 0) {
            break;
        }
        $pathIndent ??= $indent;
        if ($indent === $pathIndent) {
            $current = preg_match('/^\s*([\'"]?)(\/.*?)\1\s*:\s*(\{\s*\})?$/', $line, $m) ? $m[2] : null;
            $methodIndent = null;
            continue;
        }
        if ($current === null || $indent < $pathIndent) {
            continue;
        }
        $methodIndent ??= $indent;
        if ($indent === $methodIndent && preg_match('/^\s*[\'"]?get[\'"]?\s*:/i', $line)) {
            $paths[$current] = true;
        }
    }
    $list = array_keys($paths);
    sort($list);

    return $list;
}

/**
 * The top-level keys of a JSON response, sorted; `(list)` for a JSON array; null when the body is not JSON.
 *
 * @return list<string>|null
 */
function as_top_keys(string $body): ?array
{
    $decoded = json_decode($body);
    if (is_array($decoded)) {
        return ['(list)'];
    }
    if (!is_object($decoded)) {
        return null;
    }
    $keys = array_map('strval', array_keys(get_object_vars($decoded)));
    sort($keys);

    return $keys;
}

/**
 * The id of the first item of a JSON:API collection response (`data[0].id`), or null.
 */
function as_first_id(string $body): ?string
{
    $decoded = json_decode($body, true);
    $id = is_array($decoded) && isset($decoded['data']) && is_array($decoded['data']) && array_is_list($decoded['data'])
        ? ($decoded['data'][0]['id'] ?? null)
        : null;

    return is_string($id) || is_int($id) ? (string)$id : null;
}

/**
 * The path to call for a route template. A template with one parameter takes the first id of the
 * collection route before the parameter.
 *
 * @param array<string, string> $ids collection path → first id, of the same application and credentials
 *
 * @return array{path: ?string, idFrom: ?string, skipped: ?string}
 */
function as_fill_path(string $template, array $ids): array
{
    $open = strpos($template, '{');
    if ($open === false) {
        return ['path' => $template, 'idFrom' => null, 'skipped' => null];
    }
    $collection = rtrim(substr($template, 0, $open), '/');
    if (substr_count($template, '{') > 1) {
        return ['path' => null, 'idFrom' => null, 'skipped' => 'more than one path parameter'];
    }
    if (!isset($ids[$collection])) {
        return ['path' => null, 'idFrom' => null, 'skipped' => sprintf('path parameter: no id from GET %s', $collection === '' ? '/' : $collection)];
    }

    return [
        'path' => (string)preg_replace('/\{[^}]*\}/', rawurlencode($ids[$collection]), $template, 1),
        'idFrom' => $collection,
        'skipped' => null,
    ];
}

/**
 * One GET without redirects, only to a local host, at the address its check saw, without a proxy
 * (df_curl_options()); else no request and the reason in 'error'.
 *
 * @param list<string> $headers
 *
 * @return array{status: int, body: string, error: ?string}
 */
function as_request(string $url, array $headers, int $timeout, bool $insecure): array
{
    $pin = df_curl_options($url);
    if (is_string($pin)) {
        return ['status' => 0, 'body' => '', 'error' => $pin];
    }
    static $handle = null;
    $handle ??= curl_init();
    curl_setopt_array($handle, [
        CURLOPT_URL => $url,
        CURLOPT_HTTPGET => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_SSL_VERIFYPEER => !$insecure,
        CURLOPT_SSL_VERIFYHOST => $insecure ? 0 : 2,
        CURLOPT_USERAGENT => 'spryker-upgrade-api-smoke',
        CURLOPT_HTTPHEADER => $headers,
    ] + $pin);
    $body = curl_exec($handle);

    return [
        'status' => (int)curl_getinfo($handle, CURLINFO_RESPONSE_CODE),
        'body' => is_string($body) ? $body : '',
        'error' => $body === false ? curl_error($handle) : null,
    ];
}

/**
 * The key of a call: application, credentials, route template.
 *
 * @param array<string, mixed> $row
 */
function as_key(array $row): string
{
    return $row['app'] . ' ' . $row['mode'] . ' ' . $row['path'];
}

/**
 * The findings of the calls. Without a baseline: every 5xx and every call without an answer. With
 * one: a 5xx (inBaseline when the baseline call answered 5xx too), a changed status code, changed
 * top-level keys, no answer.
 *
 * @param list<array<string, mixed>> $rows
 * @param list<array<string, mixed>>|null $baselineRows
 *
 * @return list<array<string, mixed>>
 */
function as_findings(array $rows, ?array $baselineRows): array
{
    $before = [];
    foreach ($baselineRows ?? [] as $row) {
        if (($row['skipped'] ?? null) === null && isset($row['app'], $row['mode'], $row['path'])) {
            $before[as_key($row)] = $row;
        }
    }
    $findings = [];
    foreach ($rows as $row) {
        if ($row['skipped'] !== null) {
            continue;
        }
        $old = $before[as_key($row)] ?? null;
        $oldStatus = $old === null ? null : (int)($old['status'] ?? 0);
        $finding = ['app' => $row['app'], 'mode' => $row['mode'], 'path' => $row['path'], 'idFrom' => $row['idFrom'], 'status' => $row['status'], 'before' => $oldStatus];
        $inBaseline = static fn (bool $same): ?bool => $baselineRows === null ? null : $same;
        if ($row['status'] === 0) {
            $findings[] = $finding + ['category' => '[no-answer]', 'error' => $row['error'], 'inBaseline' => $inBaseline($oldStatus === 0)];
            continue;
        }
        if ($row['status'] >= 500) {
            $findings[] = $finding + ['category' => '[5xx]', 'inBaseline' => $inBaseline($oldStatus !== null && $oldStatus >= 500)];
            continue;
        }
        if ($old === null) {
            continue;
        }
        if ($row['status'] !== $oldStatus) {
            $findings[] = $finding + ['category' => '[status]', 'inBaseline' => false];
            continue;
        }
        $oldKeys = $old['keys'] ?? null;
        if ($row['keys'] !== null && is_array($oldKeys) && $row['keys'] !== $oldKeys) {
            $findings[] = $finding + [
                'category' => '[keys]',
                'added' => array_values(array_diff($row['keys'], $oldKeys)),
                'removed' => array_values(array_diff($oldKeys, $row['keys'])),
                'inBaseline' => false,
            ];
        }
    }

    return $findings;
}

/**
 * The one-line text of a finding.
 *
 * @param array<string, mixed> $finding
 */
function as_finding_text(array $finding): string
{
    $call = sprintf('%s GET %s (%s)%s', $finding['app'], $finding['path'], $finding['mode'] === 'token' ? 'token' : 'no credentials', $finding['idFrom'] !== null ? ' [id from ' . $finding['idFrom'] . ']' : '');
    $phase0 = $finding['before'] !== null ? ', Phase 0 HTTP ' . $finding['before'] : '';

    return match ($finding['category']) {
        '[no-answer]' => $call . ': ' . (string)($finding['error'] ?? 'no answer') . $phase0,
        '[keys]' => sprintf('%s: HTTP %d, keys %s', $call, $finding['status'], trim(implode(' ', array_merge(
            array_map(static fn (string $k): string => '+' . $k, $finding['added']),
            array_map(static fn (string $k): string => '-' . $k, $finding['removed'])
        )))),
        default => sprintf('%s: HTTP %d%s', $call, $finding['status'], $phase0),
    };
}

/**
 * The calls of one application: the routes without a parameter first, so the collections give the ids.
 *
 * @param list<string> $routes
 * @param array<string, string> $modes credentials mode → Authorization header ('' for none)
 * @param array{timeout: int, insecure: bool, max: int} $settings
 *
 * @return list<array<string, mixed>>
 */
function as_call_app(string $app, string $baseUrl, array $routes, array $modes, array $deploy, array $settings, int &$requested, bool &$truncated): array
{
    usort($routes, static fn (string $a, string $b): int => [str_contains($a, '{'), $a] <=> [str_contains($b, '{'), $b]);
    $rows = [];
    $ids = [];
    foreach ($routes as $template) {
        foreach ($modes as $mode => $authorization) {
            $fill = as_fill_path($template, $ids[$mode] ?? []);
            $row = ['app' => $app, 'path' => $template, 'mode' => $mode, 'url' => null, 'idFrom' => $fill['idFrom'], 'status' => 0, 'keys' => null, 'skipped' => $fill['skipped'], 'error' => null];
            if ($fill['path'] === null) {
                $rows[] = $row;
                continue;
            }
            $url = $baseUrl . $fill['path'];
            $row['url'] = $url;
            if (!sr_host_allowed($deploy, $url)) {
                $row['skipped'] = 'host outside the deploy file';
                $rows[] = $row;
                continue;
            }
            if ($requested >= $settings['max']) {
                $truncated = true;

                return $rows;
            }
            $headers = ['Accept: application/vnd.api+json, application/json'];
            if ($authorization !== '') {
                $headers[] = $authorization;
            }
            $response = as_request($url, $headers, $settings['timeout'], $settings['insecure']);
            $requested++;
            $row['status'] = $response['status'];
            $row['error'] = $response['error'];
            $row['keys'] = $response['error'] === null ? as_top_keys($response['body']) : null;
            if ($response['status'] >= 200 && $response['status'] < 300 && !str_contains($template, '{')) {
                $id = as_first_id($response['body']);
                if ($id !== null) {
                    $ids[$mode][$template] = $id;
                }
            }
            $rows[] = $row;
        }
    }

    return $rows;
}

/**
 * The reason of a not-applicable baseline ("notApplicable"), or null when the file does not exist or
 * holds calls.
 */
function as_not_applicable_reason(string $baselineFile): ?string
{
    $baseline = is_file($baselineFile) ? json_decode((string)file_get_contents($baselineFile), true) : null;
    $reason = is_array($baseline) ? ($baseline['notApplicable'] ?? null) : null;

    return is_string($reason) && trim($reason) !== '' ? trim($reason) : null;
}

/**
 * Write the Phase 0 baseline of a project without a Glue API to check: the reason, no calls.
 */
function as_record_not_applicable(string $root, string $reason, string $deployFile, bool $force): int
{
    $stateDir = spryker_upgrade_state_dir($root);
    spryker_upgrade_guard_baseline($stateDir, AS_NAME, $force);
    $file = $stateDir . '/' . AS_NAME . '-baseline.json';
    file_put_contents($file, json_encode([
        'createdAt' => date('c'),
        'deployFile' => $deployFile,
        'notApplicable' => $reason,
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
    echo "api-smoke: not applicable: {$reason}.\n";
    echo 'Baseline: ' . spryker_upgrade_rel($file, $root) . "\n";

    return 0;
}

function as_main(array $argv): int
{
    $output = spryker_upgrade_output_options($argv, true);
    if (in_array('--help', $argv, true) || in_array('-h', $argv, true)) {
        echo AS_HELP;

        return 0;
    }
    if (!function_exists('curl_init')) {
        fwrite(STDERR, "api-smoke.php needs the PHP curl extension.\n");

        return 2;
    }
    $options = [];
    foreach (['app', 'user', 'spec', 'deploy-file', 'region', 'max', 'timeout'] as $name) {
        $values = as_take_option($argv, $name);
        if ($values === null) {
            fwrite(STDERR, "--{$name} needs a value.\n");

            return 2;
        }
        $options[$name] = $values;
    }
    $insecure = in_array('--insecure', $argv, true);
    $unknown = array_values(array_filter(array_slice($argv, 1), static fn (string $a): bool => $a !== '--insecure'));
    if ($unknown !== []) {
        fwrite(STDERR, 'Unknown argument: ' . $unknown[0] . "\n" . AS_HELP);

        return 2;
    }
    $max = (int)(end($options['max']) ?: AS_DEFAULT_MAX);
    $timeout = (int)(end($options['timeout']) ?: 30);
    if ($max < 1 || $timeout < 1) {
        fwrite(STDERR, "--max and --timeout must be positive integers.\n");

        return 2;
    }
    $deployFile = (string)(end($options['deploy-file']) ?: 'deploy.dev.yml');
    $region = end($options['region']) ?: null;
    $pairs = static function (array $values, string $option): array|string {
        $result = [];
        foreach ($values as $value) {
            [$app, $item] = array_pad(explode('=', $value, 2), 2, '');
            if (!isset(AS_APPS[$app]) || trim($item) === '') {
                return sprintf('--%s takes <app>=<value> with <app> one of %s: %s', $option, implode(', ', array_keys(AS_APPS)), $value);
            }
            $result[$app][] = trim($item);
        }

        return $result;
    };
    $users = $pairs($options['user'], 'user');
    $specs = $pairs($options['spec'], 'spec');
    foreach ([$users, $specs] as $parsed) {
        if (is_string($parsed)) {
            fwrite(STDERR, $parsed . "\n");

            return 2;
        }
    }

    $root = spryker_upgrade_project_root();
    $statePath = spryker_upgrade_state_path($root);
    $isBaseline = $output['baseline'];
    $baselineFile = $statePath . '/' . AS_NAME . '-baseline.json';
    $notApplicable = !$isBaseline ? as_not_applicable_reason($baselineFile) : null;
    if ($notApplicable !== null) {
        echo "api-smoke: not applicable (Phase 0 baseline): {$notApplicable}; nothing to compare, no report written.\n";

        return 0;
    }
    $deploy = df_load($root, $deployFile);
    if (!is_array($deploy)) {
        fwrite(STDERR, ($deploy ?? "No deploy file {$deployFile} in the project root: name the active one with --deploy-file") . ".\n");

        return 2;
    }
    $remote = df_remote_refusal($deploy, $deployFile);
    if ($remote !== null) {
        fwrite(STDERR, $remote . ".\n");

        return 2;
    }
    $endpoints = [];
    foreach (df_applications($deploy) as $row) {
        if (isset(AS_APPS[$row['application']]) && ($region === null || strcasecmp((string)$row['region'], $region) === 0 || strcasecmp((string)$row['store'], $region) === 0)) {
            $endpoints[$row['application']][] = $row;
        }
    }
    $apps = [];
    foreach ($options['app'] as $value) {
        array_push($apps, ...array_values(array_filter(array_map('trim', explode(',', $value)), static fn (string $a): bool => $a !== '')));
    }
    $apps = $apps === [] ? array_values(array_intersect(array_keys(AS_APPS), array_keys($endpoints))) : array_values(array_unique($apps));
    if ($apps === []) {
        $reason = sprintf('%s names no Glue application (%s)%s', $deployFile, implode(', ', array_keys(AS_APPS)), $region === null ? '' : ' in ' . $region);
        if ($isBaseline && $options['app'] === []) {
            return as_record_not_applicable($root, $reason, $deployFile, $output['force']);
        }
        fwrite(STDERR, $reason . ".\n");

        return 2;
    }
    foreach (array_merge($apps, array_keys($users), array_keys($specs)) as $app) {
        if (!isset(AS_APPS[$app]) || !isset($endpoints[$app])) {
            fwrite(STDERR, sprintf("%s: %s.\n", $app, isset(AS_APPS[$app]) ? "{$deployFile} has no such application" . ($region === null ? '' : ' in ' . $region) : 'not a Glue application: ' . implode(', ', array_keys(AS_APPS))));

            return 2;
        }
        if (!in_array($app, $apps, true)) {
            fwrite(STDERR, "{$app}: given in --user or --spec, but not in --app.\n");

            return 2;
        }
    }
    if ($isBaseline) {
        spryker_upgrade_guard_baseline($statePath, AS_NAME, $output['force']);
    }
    $baseline = !$isBaseline && is_file($baselineFile) ? json_decode((string)file_get_contents($baselineFile), true) : null;
    $baselineRows = is_array($baseline) && is_array($baseline['results'] ?? null) ? $baseline['results'] : null;

    // The route list of each application.
    $routes = [];
    $sources = [];
    $notes = [];
    foreach ($apps as $app) {
        $candidates = [];
        foreach (AS_APPS[$app]['specs'] as $file) {
            $candidates[$file] = $root . '/' . $file;
        }
        $export = $statePath . '/openapi-' . $app . '.json';
        $candidates[spryker_upgrade_rel($export, $root)] = $export;
        foreach ($specs[$app] ?? [] as $file) {
            $candidates[$file] = str_starts_with($file, '/') ? $file : $root . '/' . $file;
            if (!is_file($candidates[$file])) {
                fwrite(STDERR, "--spec {$app}={$file}: no such file.\n");

                return 2;
            }
        }
        $routes[$app] = [];
        $sources[$app] = [];
        foreach ($candidates as $file => $path) {
            if (!is_file($path)) {
                continue;
            }
            $paths = as_spec_get_paths((string)file_get_contents($path));
            if (is_string($paths)) {
                fwrite(STDERR, "{$file}: {$paths}. Export the document as JSON (references/api-smoke.md).\n");

                return 2;
            }
            $sources[$app][$file] = count($paths);
            array_push($routes[$app], ...$paths);
        }
        foreach ($baselineRows ?? [] as $row) {
            if (($row['app'] ?? null) === $app && is_string($row['path'] ?? null)) {
                $routes[$app][] = $row['path'];
            }
        }
        $routes[$app] = array_values(array_unique($routes[$app]));
        if ($sources[$app] === []) {
            $notes[] = sprintf('NOTE: no route list for %s: generate its OpenAPI document first (references/api-smoke.md § The route list).', $app);
        }
    }
    if (array_merge(...array_values($routes)) === []) {
        if ($isBaseline) {
            return as_record_not_applicable($root, sprintf('no OpenAPI document of %s exists. When the project serves one of these APIs, generate the documents (references/api-smoke.md § The route list) and record the baseline again with --baseline --force', implode(', ', $apps)), $deployFile, $output['force']);
        }
        fwrite(STDERR,"No route list: no OpenAPI document of " . implode(', ', $apps) . " exists. Generate them first (references/api-smoke.md § The route list). No report or baseline written.\n");

        return 2;
    }

    // Log in, then call.
    $settings = ['timeout' => $timeout, 'insecure' => $insecure, 'max' => $max];
    $requested = 0;
    $truncated = false;
    $results = [];
    $appInfo = [];
    foreach ($apps as $app) {
        usort($endpoints[$app], static fn (array $a, array $b): int => $b['primal'] <=> $a['primal']);
        $baseUrl = $endpoints[$app][0]['url'];
        $modes = ['none' => ''];
        $user = isset($users[$app]) ? end($users[$app]) : null;
        if ($user !== null) {
            ob_start();
            $loginExit = sr_login($root, $deploy, $deployFile, AS_APPS[$app]['login'], $user, $region, null, null, $insecure);
            $loginOutput = (string)ob_get_clean();
            $tokenFile = $loginExit === 0 ? sr_session_file($root, AS_APPS[$app]['login'], $user, 'token') : '';
            $token = $tokenFile !== '' && is_file($tokenFile) ? trim((string)file_get_contents($tokenFile)) : '';
            if ($token === '') {
                fwrite(STDERR, trim($loginOutput) . "\n{$app}: no token for {$user} (runtime.php login exit {$loginExit}). No report or baseline written.\n");

                return 2;
            }
            $modes['token'] = 'Authorization: Bearer ' . $token;
        }
        $rows = as_call_app($app, $baseUrl, $routes[$app], $modes, $deploy, $settings, $requested, $truncated);
        $called = array_filter($rows, static fn (array $r): bool => $r['skipped'] === null);
        if ($called !== [] && array_filter($called, static fn (array $r): bool => $r['status'] !== 0) === []) {
            $first = reset($called);
            fwrite(STDERR, sprintf("%s at %s answered no call (%s). No report or baseline written.\n", $app, $baseUrl, (string)$first['error']));

            return 2;
        }
        array_push($results, ...$rows);
        $appInfo[$app] = ['url' => $baseUrl, 'user' => $user, 'routes' => count($routes[$app]), 'specs' => $sources[$app]];
        if ($truncated) {
            break;
        }
    }

    return as_finish($results, $appInfo, $baselineRows, $isBaseline, $truncated, $root, spryker_upgrade_state_dir($root), $output['limit'], $notes, $deployFile);
}

/**
 * Write the report or the baseline, print the summary, return the exit code.
 *
 * @param list<array<string, mixed>> $results
 * @param array<string, array<string, mixed>> $appInfo
 * @param list<array<string, mixed>>|null $baselineRows
 * @param list<string> $notes
 */
function as_finish(array $results, array $appInfo, ?array $baselineRows, bool $isBaseline, bool $truncated, string $root, string $stateDir, int $limit, array $notes, string $deployFile): int
{
    $findings = as_findings($results, $baselineRows);
    $called = array_values(array_filter($results, static fn (array $r): bool => $r['skipped'] === null));
    $skipped = array_values(array_filter($results, static fn (array $r): bool => $r['skipped'] !== null));
    $reportFile = $stateDir . '/' . AS_NAME . ($isBaseline ? '-baseline.json' : '-report.json');
    file_put_contents($reportFile, json_encode([
        'createdAt' => date('c'),
        'deployFile' => $deployFile,
        'applications' => $appInfo,
        'calls' => count($called),
        'skipped' => count($skipped),
        'truncated' => $truncated,
        'baseline' => $baselineRows === null ? null : AS_NAME . '-baseline.json',
        'findings' => $findings,
        'results' => $results,
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");

    // Calls of the baseline that this run did not make (skipped, no --user, cut by --max).
    if ($baselineRows !== null) {
        $now = [];
        foreach ($called as $row) {
            $now[as_key($row)] = true;
        }
        $missing = array_values(array_filter($baselineRows, static fn (array $r): bool => ($r['skipped'] ?? null) === null && isset($r['app'], $r['mode'], $r['path']) && !isset($now[as_key($r)])));
        if ($missing !== []) {
            $notes[] = sprintf('NOTE: %d call(s) of the baseline were not made in this run (skipped, no --user for the application, or --max); they are not compared. Run with the --user options of Phase 0. First: %s', count($missing), implode(', ', array_map(static fn (array $r): string => $r['app'] . ' ' . $r['path'] . ' (' . $r['mode'] . ')', array_slice($missing, 0, 3))));
        }
    }
    // Routes that answer 200 without credentials: from the baseline when this run compares with one.
    $open = array_values(array_filter($baselineRows ?? $results, static fn (array $r): bool => ($r['mode'] ?? '') === 'none' && ($r['skipped'] ?? null) === null && (int)($r['status'] ?? 0) === 200));
    if ($open !== []) {
        $notes[] = sprintf('NOTE: %d route(s) answer HTTP 200 without credentials%s (information, not a finding; public storefront routes do). Check that each is meant to be public:', count($open), $baselineRows !== null ? ' in the baseline' : '');
        foreach (array_slice($open, 0, max($limit, 1)) as $row) {
            $notes[] = '  ' . $row['app'] . ' GET ' . $row['path'];
        }
        if (count($open) > max($limit, 1)) {
            $notes[] = sprintf('  ... %d more in %s', count($open) - max($limit, 1), $baselineRows !== null ? AS_NAME . '-baseline.json' : basename($reportFile));
        }
    }
    if ($skipped !== []) {
        $notes[] = sprintf('NOTE: %d call(s) skipped: a path parameter without an id from its collection route, or more than one path parameter. They are listed with the reason in %s.', count($skipped), basename($reportFile));
    }
    if ($truncated) {
        $notes[] = 'NOTE: stopped at --max; raise it to call the remaining routes.';
    }
    $baselineNote = spryker_upgrade_baseline_note($stateDir, AS_NAME, $isBaseline, $findings !== []);
    if ($baselineNote !== null) {
        $notes[] = $baselineNote;
    }

    $counts = ['5xx' => 0, 'changed status' => 0, 'changed keys' => 0, 'no answer' => 0];
    $labels = ['[5xx]' => '5xx', '[status]' => 'changed status', '[keys]' => 'changed keys', '[no-answer]' => 'no answer'];
    foreach ($findings as $finding) {
        $counts[$labels[$finding['category']]]++;
    }
    $new = array_filter($findings, static fn (array $f): bool => $f['inBaseline'] !== true);
    spryker_upgrade_print_summary(
        sprintf('api-smoke (%d call(s) on %s, %d skipped)', count($called), implode(', ', array_keys($appInfo)), count($skipped)),
        $new !== [],
        $counts,
        array_map(static fn (array $f): array => spryker_upgrade_finding($f['category'], as_finding_text($f), $baselineRows === null ? [] : $f), $findings),
        $reportFile,
        $root,
        $limit,
        $notes,
        AS_ACTIONS,
        array_keys(AS_ACTIONS)
    );

    return $new === [] ? 0 : 1;
}

if (realpath($argv[0] ?? '') === __FILE__) {
    exit(as_main($argv));
}

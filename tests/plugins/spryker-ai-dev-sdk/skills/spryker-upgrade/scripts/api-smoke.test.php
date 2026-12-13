<?php

declare(strict_types=1);

/** Zero-dependency tests for api-smoke.php. Run: php tests/plugins/spryker-ai-dev-sdk/skills/spryker-upgrade/scripts/api-smoke.test.php */

const SCRIPT_DIR = __DIR__ . '/../../../../../../plugins/spryker-ai-dev-sdk/skills/spryker-upgrade/scripts';

require SCRIPT_DIR . '/api-smoke.php';
require SCRIPT_DIR . '/check-baselines.php';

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
    return is_file($file) ? (json_decode((string)file_get_contents($file), true) ?: []) : [];
}

/**
 * @return array{0: int, 1: string} exit code, combined output
 */
function smoke(string $project, string $state, array $args, array $env = []): array
{
    $process = proc_open(
        array_merge([PHP_BINARY, SCRIPT_DIR . '/api-smoke.php'], $args),
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        $project,
        array_merge(getenv(), ['SPRYKER_PROJECT_ROOT' => $project, 'SPRYKER_UPGRADE_STATE_DIR' => $state, 'SPRYKER_RUNTIME_PASSWORD' => 'karl-secret'], $env)
    );
    $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return [proc_close($process), (string)$output];
}

$tmp = sys_get_temp_dir() . '/api_smoke_' . getmypid();
@mkdir($tmp, 0777, true);
$tmp = (string)realpath($tmp);

// --- the route list ---
$yaml = "openapi: 3.0.0\npaths:\n  /stores:\n    get:\n      summary: x\n  '/stores/{name}':\n    parameters:\n      - name: name\n    get:\n      summary: y\n"
    . "  /checkout:\n    post:\n      summary: z\n  /carts:\n    get:\n      tags:\n        - get\n    post:\n      summary: w\ncomponents:\n  schemas:\n    /fake:\n      get: {}\n";
check('route list: GET paths of a block-style YAML document, quoted keys too; POST-only paths and components left out', as_spec_get_paths($yaml) === ['/carts', '/stores', '/stores/{name}']);
check('route list: `paths: {  }` is an empty list', as_spec_get_paths("openapi: 3.0.0\npaths: {  }\ncomponents: {}\n") === []);
check('route list: a document without paths is refused with the reason', is_string(as_spec_get_paths("openapi: 3.0.0\ninfo:\n  title: x\n")));
check('route list: GET paths of a JSON document', as_spec_get_paths((string)json_encode(['paths' => ['/b' => ['get' => []], '/a' => ['GET' => []], '/c' => ['post' => []]]])) === ['/a', '/b']);

// --- responses ---
check('keys: the sorted top-level keys of a JSON object', as_top_keys('{"links":{},"data":[]}') === ['data', 'links']);
check('keys: an empty JSON object has no keys, a JSON array is (list), HTML is null', as_top_keys('{}') === [] && as_top_keys('[]') === ['(list)'] && as_top_keys('<html>') === null);
check('id: the first item of a JSON:API collection', as_first_id('{"data":[{"id":"DE"},{"id":"AT"}]}') === 'DE' && as_first_id('{"data":{"id":"DE"}}') === null);
check('path: a template without a parameter is called as is', as_fill_path('/stores', [])['path'] === '/stores');
$filled = as_fill_path('/carts/{cartId}/items', ['/carts' => 'a b']);
check('path: one parameter takes the first id of the collection route before it', $filled['path'] === '/carts/a%20b/items' && $filled['idFrom'] === '/carts');
check('path: no id from the collection -> skipped with the reason', as_fill_path('/carts/{cartId}', [])['skipped'] === 'path parameter: no id from GET /carts');
check('path: a second parameter -> skipped', as_fill_path('/carts/{cartId}/items/{itemId}', ['/carts' => '1'])['skipped'] === 'more than one path parameter');

// --- findings ---
$row = static fn (string $path, int $status, ?array $keys = ['data'], string $mode = 'none'): array => ['app' => 'glue', 'path' => $path, 'mode' => $mode, 'url' => 'http://g' . $path, 'idFrom' => null, 'status' => $status, 'keys' => $keys, 'skipped' => null, 'error' => $status === 0 ? 'refused' : null];
$categories = static fn (array $findings): array => array_map(static fn (array $f): string => $f['category'] . ' ' . $f['path'] . ' ' . json_encode($f['inBaseline']), $findings);
check('findings without a baseline: only 5xx and no answer', $categories(as_findings([$row('/a', 200), $row('/b', 500), $row('/c', 0), $row('/d', 404)], null)) === ['[5xx] /b null', '[no-answer] /c null']);
$before = [$row('/a', 200), $row('/b', 500), $row('/c', 200), $row('/d', 200, ['data', 'links']), $row('/e', 200), $row('/f', 403, null, 'token')];
$after = [$row('/a', 500), $row('/b', 500), $row('/c', 404), $row('/d', 200, ['data', 'included']), $row('/e', 200), $row('/new', 503), $row('/f', 403, null)];
$found = as_findings($after, $before);
check('findings with a baseline: new 5xx, 5xx in Phase 0, changed status, changed keys, new route with 5xx; the same call with other credentials is not compared', $categories($found) === ['[5xx] /a false', '[5xx] /b true', '[status] /c false', '[keys] /d false', '[5xx] /new false']);
check('findings: the keys line names the added and the removed keys', as_finding_text($found[3]) === 'glue GET /d (no credentials): HTTP 200, keys +included -links');
check('findings: the status line names the Phase 0 status', as_finding_text($found[2]) === 'glue GET /c (no credentials): HTTP 404, Phase 0 HTTP 200');

// --- CLI against a local Glue server ---
$socket = stream_socket_server('tcp://127.0.0.1:0');
$port = (int)substr((string)strrchr((string)stream_socket_get_name($socket, false), ':'), 1);
fclose($socket);
$token = 'token-value-4e5f6a';
$serverDir = $tmp . '/server';
write_file($serverDir . '/router.php', '<?php
$path = (string)parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH);
$auth = $_SERVER["HTTP_AUTHORIZATION"] ?? "";
$after = is_file(__DIR__ . "/after");
file_put_contents(__DIR__ . "/requests.log", $_SERVER["REQUEST_METHOD"] . " " . $path . " " . ($auth === "" ? "-" : "auth") . "\n", FILE_APPEND);
header("Content-Type: application/vnd.api+json");
$send = static function (int $status, array $body): bool { http_response_code($status); echo json_encode($body); return true; };
if ($path === "/access-tokens" && $_SERVER["REQUEST_METHOD"] === "POST") {
    $data = json_decode((string)file_get_contents("php://input"), true)["data"]["attributes"] ?? [];
    return ($data["username"] ?? "") === "karl@shop.local" && ($data["password"] ?? "") === "karl-secret"
        ? $send(201, ["data" => ["type" => "access-tokens", "attributes" => ["accessToken" => ' . var_export($token, true) . ', "expiresIn" => 3600]]])
        : $send(401, ["errors" => [["status" => 401]]]);
}
$authorized = $auth === "Bearer " . ' . var_export($token, true) . ';
if ($path === "/stores") {
    return $after ? $send(500, ["errors" => [["status" => 500]]]) : $send(200, ["data" => [["type" => "stores", "id" => "DE"]], "links" => []]);
}
if ($path === "/carts") {
    return $authorized ? $send(200, ["data" => [["type" => "carts", "id" => "cart-1"]], "links" => []]) : $send(403, ["errors" => [["status" => 403]]]);
}
if ($path === "/carts/cart-1") {
    return $authorized ? $send(200, $after ? ["data" => [], "included" => []] : ["data" => [], "links" => []]) : $send(403, ["errors" => []]);
}
if ($path === "/dynamic-entity/stores") {
    return $after ? $send(401, ["errors" => []]) : $send(200, ["data" => []]);
}
return $send(404, ["errors" => [["status" => 404]]]);
');
$server = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $serverDir . '/router.php'], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $serverPipes);
for ($i = 0; $i < 50 && @fsockopen('127.0.0.1', $port) === false; $i++) {
    usleep(100000);
}

$project = $tmp . '/project';
$state = $project . '/.spryker-upgrade/state';
$deploy = static fn (string $endpoint): string => "namespace: test_dev\ngroups:\n    EU:\n        region: EU\n        applications:\n"
    . "            glue:\n                application: glue\n                endpoints:\n                    $endpoint:\n                        region: EU\n"
    . "            gluebackend:\n                application: glue-backend\n                endpoints:\n                    $endpoint:\n                        region: EU\n"
    . "docker:\n    ssl:\n        enabled: false\n";
write_file($project . '/composer.json', "{}\n");
write_file($project . '/deploy.dev.yml', $deploy('127.0.0.1:' . $port));
write_file($project . '/deploy.down.yml', $deploy('127.0.0.1:1'));
$files = static fn (): bool => is_file($state . '/api-smoke-report.json') || is_file($state . '/api-smoke-baseline.json');

[$allowCode, $allowOut] = smoke($project, $state, ['--allow-remote']);
check('CLI: --allow-remote is an unknown argument -> exit 2, nothing written', $allowCode === 2 && str_contains($allowOut, 'Unknown argument: --allow-remote') && !$files());
[$noListCode, $noListOut] = smoke($project, $state, []);
check('CLI compare: no OpenAPI document and no baseline -> exit 2, nothing written', $noListCode === 2 && str_contains($noListOut, 'No route list') && !$files());
[$naDocCode, $naDocOut] = smoke($project, $state, ['--baseline']);
$naDoc = read_json($state . '/api-smoke-baseline.json');
check('CLI baseline: no OpenAPI document -> exit 0, the verdict line says not applicable, the baseline records the reason', $naDocCode === 0 && str_starts_with($naDocOut, 'api-smoke: not applicable')
    && str_contains((string)($naDoc['notApplicable'] ?? ''), 'no OpenAPI document of glue, glue-backend') && !is_file($state . '/api-smoke-report.json'));
check('CLI baseline: check-baselines accepts the not-applicable baseline', bl_content_problem('api-smoke-baseline.json', (string)@file_get_contents($state . '/api-smoke-baseline.json')) === null);
[$naCmpCode, $naCmpOut] = smoke($project, $state, []);
check('CLI compare with a not-applicable baseline -> exit 0, says so, no report', $naCmpCode === 0 && str_starts_with($naCmpOut, 'api-smoke: not applicable') && str_contains($naCmpOut, 'nothing to compare') && !is_file($state . '/api-smoke-report.json'));
@unlink($state . '/api-smoke-baseline.json');
write_file($project . '/deploy.noglue.yml', "namespace: test_dev\ngroups:\n    EU:\n        region: EU\n        applications:\n"
    . "            yves_eu:\n                application: yves\n                endpoints:\n                    127.0.0.1:1:\n                        region: EU\n"
    . "docker:\n    ssl:\n        enabled: false\n");
[$noGlueCode, $noGlueOut] = smoke($project, $state, ['--deploy-file', 'deploy.noglue.yml', '--baseline']);
check('CLI baseline: a deploy file without a Glue application -> exit 0, a not-applicable baseline with the reason', $noGlueCode === 0 && str_contains($noGlueOut, 'not applicable')
    && str_contains((string)(read_json($state . '/api-smoke-baseline.json')['notApplicable'] ?? ''), 'deploy.noglue.yml names no Glue application'));
@unlink($state . '/api-smoke-baseline.json');

write_file($project . '/src/Generated/Glue/Specification/spryker_rest_api.schema.yml', "openapi: 3.0.0\npaths:\n  /stores:\n    get:\n      x: 1\n  /carts:\n    get:\n      x: 1\n    post:\n      x: 1\n"
    . "  '/carts/{cartId}':\n    get:\n      x: 1\n    delete:\n      x: 1\n  '/carts/{cartId}/items/{itemId}':\n    get:\n      x: 1\n  /checkout:\n    post:\n      x: 1\n");
write_file($state . '/openapi-glue-backend.json', (string)json_encode(['openapi' => '3.1.0', 'paths' => ['/dynamic-entity/stores' => ['get' => [], 'post' => []]]]));

[$badUserCode] = smoke($project, $state, ['--user', 'yves=karl@shop.local']);
check('CLI: --user for an application that is not a Glue application -> exit 2', $badUserCode === 2 && !$files());
[$noAppCode, $noAppOut] = smoke($project, $state, ['--app', 'glue-storefront']);
check('CLI: an application the deploy file does not name -> exit 2', $noAppCode === 2 && str_contains($noAppOut, 'deploy.dev.yml has no such application') && !$files());
/** The test seam of the resolver (deploy-file.php): a name the map does not hold does not resolve. */
$resolveEnv = ['AIDEV_HOOK_TEST' => '1', 'AIDEV_RESOLVE_MAP' => (string)json_encode(['glue.example.com' => ['93.184.216.34'], 'glue.mixed' => ['127.0.0.1', '93.184.216.34'], 'glue.custom' => ['127.0.0.1']])];
@unlink($serverDir . '/requests.log');
foreach (['a public address' => ['glue.example.com', 'glue.example.com (resolves to 93.184.216.34)'], 'loopback and a public address' => ["glue.mixed:{$port}", 'glue.mixed (resolves to 127.0.0.1, 93.184.216.34)'], 'a name that does not resolve' => ['glue.nowhere', 'glue.nowhere (does not resolve)']] as $case => [$remoteHost, $text]) {
    write_file($project . '/deploy.remote.yml', $deploy($remoteHost));
    [$remoteCode, $remoteOut] = smoke($project, $state, ['--deploy-file', 'deploy.remote.yml', '--user', 'glue=karl@shop.local', '--baseline'], $resolveEnv);
    check("CLI: a deploy file with a host that is not local ({$case}) -> exit 2 before any request, the host and what it resolves to, nothing written", $remoteCode === 2
        && str_contains($remoteOut, "deploy.remote.yml names a host that is not local: {$text}") && str_contains($remoteOut, 'local shop only') && !$files() && !is_file($serverDir . '/requests.log'));
}
$customState = $tmp . '/custom-state';
write_file($project . '/deploy.custom.yml', $deploy("glue.custom:{$port}"));
[$customCode, $customOut] = smoke($project, $customState, ['--deploy-file', 'deploy.custom.yml', '--user', 'glue=karl@shop.local', '--baseline'], $resolveEnv);
$customRequests = (string)@file_get_contents($serverDir . '/requests.log');
check('CLI: a custom name that resolves to 127.0.0.1 -> local; the token request and the calls connect to the checked address', $customCode === 0 && is_file($customState . '/api-smoke-baseline.json')
    && str_contains($customRequests, 'POST /access-tokens -') && str_contains($customRequests, 'GET /carts auth'));
@unlink($serverDir . '/requests.log');
[$downCode, $downOut] = smoke($project, $state, ['--deploy-file', 'deploy.down.yml', '--timeout', '2', '--baseline']);
check('CLI: an application that answers no call -> exit 2, nothing written', $downCode === 2 && str_contains($downOut, 'answered no call') && !$files());
[$badLoginCode, $badLoginOut] = smoke($project, $state, ['--user', 'glue=karl@shop.local', '--baseline'], ['SPRYKER_RUNTIME_PASSWORD' => 'wrong']);
check('CLI: a failed login -> exit 2, nothing written', $badLoginCode === 2 && str_contains($badLoginOut, 'no token for karl@shop.local') && !$files());
@unlink($serverDir . '/requests.log');

[$baseCode, $baseOut] = smoke($project, $state, ['--user', 'glue=karl@shop.local', '--baseline']);
$baseline = read_json($state . '/api-smoke-baseline.json');
$byCall = [];
foreach ($baseline['results'] ?? [] as $result) {
    $byCall[$result['app'] . ' ' . $result['mode'] . ' ' . $result['path']] = $result;
}
check('CLI baseline: exit 0, the verdict line first, the baseline written', $baseCode === 0 && str_starts_with($baseOut, 'api-smoke (') && str_contains($baseOut, ': OK 5xx 0') && is_file($state . '/api-smoke-baseline.json'));
check('CLI baseline: every GET route of both documents, without and with credentials', isset($byCall['glue none /stores'], $byCall['glue token /stores'], $byCall['glue-backend none /dynamic-entity/stores']) && !isset($byCall['glue none /checkout']) && !isset($byCall['glue-backend token /dynamic-entity/stores']));
check('CLI baseline: the status and the top-level keys of each call', ($byCall['glue none /stores']['status'] ?? 0) === 200 && ($byCall['glue none /stores']['keys'] ?? []) === ['data', 'links'] && ($byCall['glue none /carts']['status'] ?? 0) === 403);
check('CLI baseline: a path parameter takes the id of the collection, with the token only', ($byCall['glue token /carts/{cartId}']['url'] ?? '') === 'http://127.0.0.1:' . $port . '/carts/cart-1' && ($byCall['glue token /carts/{cartId}']['idFrom'] ?? '') === '/carts'
    && ($byCall['glue none /carts/{cartId}']['skipped'] ?? '') === 'path parameter: no id from GET /carts' && ($byCall['glue token /carts/{cartId}/items/{itemId}']['skipped'] ?? '') === 'more than one path parameter');
$requests = (string)@file_get_contents($serverDir . '/requests.log');
check('CLI baseline: GET only, besides the token request; the token only in the token calls', preg_match_all('/^POST /m', $requests) === 1 && str_contains($requests, 'POST /access-tokens -') && preg_match('/^(PATCH|DELETE|PUT) /m', $requests) === 0
    && str_contains($requests, 'GET /carts auth') && str_contains($requests, 'GET /carts -'));
check('CLI baseline: routes that answer 200 without credentials are a NOTE, not a finding', str_contains($baseOut, 'NOTE: 2 route(s) answer HTTP 200 without credentials') && str_contains($baseOut, '  glue GET /stores') && str_contains($baseOut, '  glue-backend GET /dynamic-entity/stores'));
check('CLI baseline: the skipped calls are counted, the file that names them too', str_contains($baseOut, 'NOTE: 3 call(s) skipped') && str_contains($baseOut, 'with the reason in api-smoke-baseline.json'));
check('CLI: the token and the password are never printed', !str_contains($baseOut . $badLoginOut, $token) && !str_contains($baseOut . $badLoginOut, 'karl-secret'));
[$againCode, $againOut] = smoke($project, $state, ['--user', 'glue=karl@shop.local', '--baseline']);
check('CLI: --baseline with an existing baseline -> exit 2 without --force', $againCode === 2 && str_contains($againOut, 'api-smoke-baseline.json exists'));

touch($serverDir . '/after');
[$cmpCode, $cmpOut] = smoke($project, $state, ['--user', 'glue=karl@shop.local']);
$report = read_json($state . '/api-smoke-report.json');
check('CLI compare: exit 1 with the new 5xx, the changed status and the changed keys', $cmpCode === 1 && str_contains($cmpOut, 'FOUND 5xx 2, changed status 1, changed keys 1')
    && str_contains($cmpOut, '[new] [5xx] glue GET /stores (no credentials): HTTP 500, Phase 0 HTTP 200')
    && str_contains($cmpOut, '[status] glue-backend GET /dynamic-entity/stores (no credentials): HTTP 401, Phase 0 HTTP 200')
    && str_contains($cmpOut, '[keys] glue GET /carts/{cartId} (token) [id from /carts]: HTTP 200, keys +included -links'));
check('CLI compare: one action line per printed category', str_contains($cmpOut, 'For each 5xx: find the exception') && str_contains($cmpOut, 'For each keys: find the change'));
check('CLI compare: the report marks the findings and names the baseline', count($report['findings'] ?? []) === 4 && ($report['baseline'] ?? '') === 'api-smoke-baseline.json');
check('CLI compare: the NOTE on routes without credentials comes from the baseline', str_contains($cmpOut, 'answer HTTP 200 without credentials in the baseline'));
[$noUserCode, $noUserOut] = smoke($project, $state, []);
check('CLI compare without --user: the token calls of the baseline are named as not compared', $noUserCode === 1 && str_contains($noUserOut, 'call(s) of the baseline were not made in this run'));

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

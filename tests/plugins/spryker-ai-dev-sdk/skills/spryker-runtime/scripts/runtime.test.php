<?php

declare(strict_types=1);

/** The scripts under test, in the plugin folder. */
const SCRIPT_DIR = __DIR__ . '/../../../../../../plugins/spryker-ai-dev-sdk/skills/spryker-runtime/scripts';

/** Zero-dependency tests for runtime.php and deploy-file.php. Run: php tests/plugins/spryker-ai-dev-sdk/skills/spryker-runtime/scripts/runtime.test.php */

require SCRIPT_DIR . '/runtime.php';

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

function write_file(string $path, string $contents): void
{
    if (!is_dir(dirname($path))) {
        mkdir(dirname($path), 0777, true);
    }
    file_put_contents($path, $contents);
}

/**
 * @return array{0: int, 1: string} exit code, combined output
 */
function runtime(string $projectDir, array $args, array $env = []): array
{
    $environment = array_merge(getenv(), $env);
    unset($environment[SR_PASSWORD_ENV]);
    $environment = array_merge($environment, $env);
    $process = proc_open(array_merge([PHP_BINARY, SCRIPT_DIR . '/runtime.php'], $args), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $projectDir, $environment);
    $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return [proc_close($process), (string)$output];
}

$tmp = sys_get_temp_dir() . '/runtime_' . getmypid();
@mkdir($tmp, 0777, true);
$tmp = (string)realpath($tmp);

// --- the deploy file reader ---
$yaml = <<<'YAML'
version: '0.1'
namespace: shop_dev   # project namespace
image:
    environment:
        SPRYKER_DYNAMIC_STORE_MODE: 'true'
    php:
        enabled-extensions:
            - otel
            - pcov
groups:
    EU:
        region: EU
        applications:
            yves_eu:
                application: yves
                endpoints:
                    yves.de.shop.local:
                        store: DE
                    yves.at.shop.local:
                        store: AT
                        #store: CH
            glue_eu:
                application: glue
                endpoints:
                    glue.de.shop.local:
                        store: DE
            boffice_eu:
                application: backoffice
                endpoints:
                    backoffice.eu.shop.local:
                        region: EU
                        primal: true
            mp_eu:
                application: merchant-portal
                endpoints:
                    mp.eu.shop.local:
                        region: EU
                        entry-point: MerchantPortal
            backapi_eu:
                application: zed
                endpoints:
                    backend-api.eu.shop.local:
                        region: EU
                        entry-point: BackendApi
    US:
        region: US
        applications:
            yves_us:
                application: yves
                endpoints:
                    yves.us.shop.local:8080:
                        region: US
services:
    broker:
        engine: rabbitmq
        api:
            username: 'spryker'
            password: 'broker-api-secret'
        endpoints:
            queue.shop.local:
            localhost:5672:
                protocol: tcp
    database:
        engine: mysql
        root:
            password: 'db-root-secret'
    search:
        engine: opensearch
    key_value_store:
        engine: valkey
        endpoints:
            localhost:16379:
                protocol: tcp
docker:
    ssl:
        enabled: false
YAML;
$deploy = df_parse_yaml($yaml);
check('yaml: comments, quoted values, sequences and host:port keys', ($deploy['namespace'] ?? '') === 'shop_dev' && ($deploy['image']['php']['enabled-extensions'] ?? []) === ['otel', 'pcov'] && array_key_exists('yves.us.shop.local:8080', $deploy['groups']['US']['applications']['yves_us']['endpoints']) && ($deploy['groups']['EU']['applications']['yves_eu']['endpoints']['yves.at.shop.local'] ?? []) === ['store' => 'AT']);
check('deploy: dynamic store mode and Glue entry points', df_dynamic_store($deploy) && df_glue_entry_points($deploy) === ['Glue']);

$project = $tmp . '/project';
write_file($project . '/deploy.dev.yml', $yaml);
write_file($project . '/deploy.ssl.yml', "namespace: ssl_dev\ngroups:\n    EU:\n        region: EU\n        applications:\n            yves:\n                application: yves\n                endpoints:\n                    yves.de.ssl.local:8443:\n                        store: DE\n            boffice:\n                application: backoffice\n                endpoints:\n                    backoffice.ssl.local:\n                        region: EU\ndocker:\n    ssl:\n        enabled: true\n");

[$envCode, $envOut] = runtime($project, ['env']);
$line = static function (string $output, string $needle): string {
    foreach (explode("\n", $output) as $row) {
        if (str_contains($row, $needle)) {
            return $row;
        }
    }

    return '';
};
check('env: header with namespace, scheme and store mode', $envCode === 0 && str_starts_with($envOut, 'deploy.dev.yml: namespace shop_dev, http (docker.ssl.enabled: not true), dynamic store mode on'));
check('env: one line per endpoint, several stores and regions', preg_match('/^yves\s+DE\s+http:\/\/yves\.de\.shop\.local\s/m', $envOut) === 1 && preg_match('/^yves\s+AT\s+http:\/\/yves\.at\.shop\.local\s/m', $envOut) === 1 && preg_match('/^yves\s+US\s/m', $envOut) === 1 && preg_match('/^backoffice\s+EU\s/m', $envOut) === 1);
check('env: a custom port is in the URL', str_contains($line($envOut, 'yves.us.shop.local'), 'http://yves.us.shop.local:8080 '));
check('env: session cookie per application (host with dots as dashes), none for Glue', str_contains($line($envOut, 'yves.de.shop.local'), 'cookie yves-de-shop-local') && str_contains($line($envOut, 'backoffice.eu'), 'cookie backoffice-eu-shop-local') && str_contains($line($envOut, 'mp.eu'), 'cookie mp-eu-shop-local') && str_contains($line($envOut, 'glue.de'), 'cookie -'));
check('env: container by the project namespace, primal marked', str_contains($line($envOut, 'backoffice.eu'), 'container shop_dev_boffice_eu_1  primal') && str_contains($line($envOut, 'yves.us'), 'container shop_dev_yves_us_1'));
check('env: services by namespace, endpoints, no service credentials', preg_match('/^broker\s+rabbitmq\s+container shop_dev_broker_1\s+http:\/\/queue\.shop\.local, tcp localhost:5672$/m', $envOut) === 1 && str_contains($envOut, 'container shop_dev_database_1') && str_contains($envOut, 'container shop_dev_search_1') && str_contains($envOut, 'container shop_dev_key_value_store_1') && !str_contains($envOut, 'broker-api-secret') && !str_contains($envOut, 'db-root-secret'));
[, $sslOut] = runtime($project, ['env', '--deploy-file', 'deploy.ssl.yml']);
check('env: https from docker.ssl.enabled, custom and default port', str_contains($sslOut, 'https://yves.de.ssl.local:8443 ') && str_contains($sslOut, 'https://backoffice.ssl.local ') && str_contains($sslOut, 'cookie yves-de-ssl-local'));
[$oneCode, $oneOut] = runtime($project, ['env', '--app', 'backend-api']);
check('env --app: one application, no services', $oneCode === 0 && count(explode("\n", trim($oneOut))) === 2 && str_contains($oneOut, 'zed (BackendApi)') && !str_contains($oneOut, 'Services:'));
check('env --app --region', count(explode("\n", trim(runtime($project, ['env', '--app', 'yves', '--region', 'AT'])[1]))) === 2);
[$noAppCode, $noAppOut] = runtime($project, ['env', '--app', 'glue-backend']);
check('env: an application the deploy file does not have -> exit 2, the applications named', $noAppCode === 2 && str_contains($noAppOut, 'deploy.dev.yml has no application glue-backend') && str_contains($noAppOut, 'zed (BackendApi) EU'));
check('env: no deploy file -> exit 2', runtime($project, ['env', '--deploy-file', 'deploy.none.yml'])[0] === 2);

// --- accounts ---
$adminPassword = 'S3cret-admin';
$customerPassword = 'Plain-customer-pw';
$fixturePassword = 'Fixture-default-pw';
write_file($project . '/src/Pyz/Zed/User/UserConfig.php', "<?php\nclass UserConfig\n{\n    public function getInstallerUsers(): array\n    {\n        return [\n            [\n                'firstName' => 'Admin',\n                'username' => 'admin@shop.local',\n                'password' => '$adminPassword',\n                'isAgent' => true,\n            ],\n            [\n                'username' => 'agent-merchant@shop.local',\n                'password' => '$adminPassword',\n                'isMerchantAgent' => 1,\n            ],\n            [\n                'username' => 'harald@shop.local',\n                'password' => '$adminPassword',\n            ],\n        ];\n    }\n}\n");
write_file($project . '/data/import/common/common/marketplace/merchant_user.csv', "merchant_reference,username\nMER000001,harald@shop.local\n");
$hash = password_hash($fixturePassword, PASSWORD_BCRYPT, ['cost' => 4]);
write_file($project . '/data/import/common/common/customer.csv', "customer_reference,email,first_name,password\nDE--1,sonia@shop.local,Sonia,$customerPassword\nDE--2,karl@shop.local,Karl,$hash\nDE--3,nopw@shop.local,No,\n");
write_file($project . '/tests/cypress-tests/cypress/fixtures/b2c/customer.json', json_encode(['defaultPassword' => $fixturePassword, 'customer' => ['email' => 'karl@shop.local']], JSON_PRETTY_PRINT));
write_file($project . '/data/import/production/common/customer.csv', "customer_reference,email,password\n1,real.person@example.com,x\n");
write_file($project . '/data/import/a-robot/customer.csv', "customer_reference,email,password\nR1,robot1@shop.local,\nR2,SONIA@shop.local,\n");
[$accCode, $accOut] = runtime($project, ['accounts']);
check('accounts: a production import folder is real data: skipped and named', !str_contains($accOut, 'real.person@example.com') && str_contains($accOut, 'Skipped data/import/production/common/customer.csv: real data'));
check('accounts: roles, one header line per file, user and line', $accCode === 0 && str_contains($accOut, "backoffice-user, agent (1):\n  src/Pyz/Zed/User/UserConfig.php\n    admin@shop.local line 9; password line 10\n") && str_contains($accOut, 'merchant-agent (1):') && str_contains($accOut, "merchant-user (1):\n  data/import/common/common/marketplace/merchant_user.csv\n    harald@shop.local (MER000001) line 2; password in src/Pyz/Zed/User/UserConfig.php:20\n"));
check('accounts: customers with the password source, never the password', str_contains($accOut, "    sonia@shop.local line 2; password line 2; also in 1 other row(s)\n    karl@shop.local line 3; password hash only (line 3)\n    nopw@shop.local line 4; no password in the repository\n"));
check('accounts: duplicates by user name removed, data/import/common before other folders', str_contains($accOut, "customer (4):\n  data/import/common/common/customer.csv\n    sonia@shop.local") && str_contains($accOut, "  data/import/a-robot/customer.csv\n    robot1@shop.local line 2; no password in the repository\n") && substr_count($accOut, 'sonia@shop.local') + substr_count($accOut, 'SONIA@shop.local') === 1);
check('accounts: no password and no hash on standard output', !str_contains($accOut, $adminPassword) && !str_contains($accOut, $customerPassword) && !str_contains($accOut, $hash));
[, $limitOut] = runtime($project, ['accounts', '--role', 'customer', '--limit', '1']);
check('accounts --role --limit: the hint names --user and the cap', str_starts_with($limitOut, 'customer (4):') && str_contains($limitOut, '(3 more: filter with --user <text>, or --limit up to 200)') && !str_contains($limitOut, 'admin@'));
[$userCode, $userOut] = runtime($project, ['accounts', '--user', 'SONIA']);
check('accounts --user: a part of the user name, any case', $userCode === 0 && str_starts_with($userOut, "customer (1):\n  data/import/common/common/customer.csv\n    sonia@shop.local line 2") && !str_contains($userOut, 'karl@'));
check('accounts --user without a match -> exit 2', runtime($project, ['accounts', '--user', 'nobody-here'])[0] === 2);

$many = $tmp . '/project-many';
write_file($many . '/data/import/common/common/customer.csv', "customer_reference,email,password\n" . implode('', array_map(static fn (int $n): string => "C$n,customer$n@shop.local,\n", range(1, 250))));
[$manyCode, $manyOut] = runtime($many, ['accounts', '--limit', '0']);
check('accounts --limit 0: capped at 200 lines per role, the hint names --user', $manyCode === 0 && substr_count($manyOut, ' line ') === 200 && str_contains($manyOut, '(50 more: filter with --user <text>)') && substr_count($manyOut, 'data/import/common/common/customer.csv') === 1);
check('accounts: no padding', !str_contains($manyOut, '  ;') && preg_match('/\S {2,}\S/', $manyOut) === 0);

$users = $tmp . '/project-users';
write_file($users . '/src/Pyz/Zed/User/UserConfig.php', "<?php\nclass UserConfig\n{\n    public function getInstallerUsers(): array\n    {\n        return [\n            [\n                // the first admin\n                'username' => 'commented@shop.local', // inline\n                'password' => static::ADMIN_PASSWORD,\n                'roles' => ['root', 'acl'],\n            ],\n            [\n                'username' => getenv('ADMIN_USER'),\n                'password' => 'x',\n            ],\n        ];\n    }\n}\n");
[$usersCode, $usersOut] = runtime($users, ['accounts']);
check('accounts UserConfig: comments and nested arrays read, a password that is not a literal named', $usersCode === 0 && str_contains($usersOut, '    commented@shop.local line 9; password not a literal (line 10)'));
check('accounts UserConfig: an entry that cannot be read is named with file and line', str_contains($usersOut, 'Could not read the entry at src/Pyz/Zed/User/UserConfig.php:14'));
$vendorOnly = $tmp . '/project-vendor-user';
write_file($vendorOnly . '/' . SR_VENDOR_USER_CONFIG, "<?php\nnamespace Spryker\\Zed\\User;\nclass UserConfig\n{\n    public function getInstallerUsers(): array\n    {\n        return [\n            [\n                'firstName' => 'Admin',\n                'username' => 'admin@spryker.com',\n                'password' => 'change123',\n            ],\n        ];\n    }\n}\n");
[$vendorCode, $vendorOut] = runtime($vendorOnly, ['accounts']);
check('accounts: no project UserConfig.php -> the vendor UserConfig.php', $vendorCode === 0 && str_contains($vendorOut, "  vendor/spryker/user/src/Spryker/Zed/User/UserConfig.php\n    admin@spryker.com line 10; password line 11") && !str_contains($vendorOut, 'change123'));

write_file($tmp . '/multi-line.csv', "email,note,password\nfirst@shop.local,\"one\ntwo\nthree\",\nsecond@shop.local,x,\n");
$rows = iterator_to_array(sr_csv($tmp . '/multi-line.csv'), false);
check('csv: line numbers count physical lines (a quoted field with line breaks)', array_column($rows, 'line') === [2, 5]);

// --- deploy files outside the YAML subset ---
$anchors = "x-ssl: &ssl\n    enabled: true\nnamespace: anchor_dev\ngroups:\n    EU:\n        applications:\n            yves:\n                application: yves\n                endpoints:\n                    yves.anchor.local: {store: DE}\ndocker:\n    ssl: *ssl\n";
write_file($project . '/deploy.anchors.yml', $anchors);
[$anchorCode, $anchorOut] = runtime($project, ['env', '--deploy-file', 'deploy.anchors.yml']);
check('deploy file with anchors, aliases or flow mappings and no symfony/yaml -> exit 2, the line named', $anchorCode === 2 && str_contains($anchorOut, 'deploy.anchors.yml line 1 uses an anchor (&name)') && !str_contains($anchorOut, 'http://'));
check('deploy file: aliases, merge keys and flow collections are found', str_contains((string)df_unsupported_yaml("a:\n    b: *x\n"), 'an alias') && str_contains((string)df_unsupported_yaml("a:\n    <<: *x\n"), 'a merge key') && str_contains((string)df_unsupported_yaml("a:\n    b: [1, 2]\n"), 'a flow mapping') && df_unsupported_yaml("a: '*.x'\nb: \"{x}\"\nc: */5 * * * *\n") === null);
check('login with such a deploy file -> exit 2', runtime($project, ['login', 'yves', 'sonia@shop.local', '--deploy-file', 'deploy.anchors.yml'])[0] === 2);
$symfony = $tmp . '/project-symfony';
write_file($symfony . '/deploy.dev.yml', $anchors);
write_file($symfony . '/vendor/autoload.php', "<?php\nnamespace Symfony\\Component\\Yaml;\nclass Yaml\n{\n    public static function parse(string \$yaml): array\n    {\n        return ['namespace' => 'anchor_dev', 'docker' => ['ssl' => ['enabled' => true]], 'groups' => ['EU' => ['applications' => ['yves' => ['application' => 'yves', 'endpoints' => ['yves.anchor.local' => ['store' => 'DE']]]]]]];\n    }\n}\n");
[$symfonyCode, $symfonyOut] = runtime($symfony, ['env']);
check('deploy file: symfony/yaml from the project vendor parses the full syntax', $symfonyCode === 0 && str_contains($symfonyOut, 'namespace anchor_dev, https') && str_contains($symfonyOut, 'https://yves.anchor.local '));
// The child runs the project's autoloader: it must not see the password of the login.
$spy = $tmp . '/project-env-spy';
write_file($spy . '/deploy.dev.yml', $anchors);
write_file($spy . '/vendor/autoload.php', str_replace("Yaml;\n", "Yaml;\n\\file_put_contents(__DIR__ . '/seen.txt', \\var_export(\\getenv('SPRYKER_RUNTIME_PASSWORD'), true) . '|' . \\var_export(\\getenv('SPY_MARKER'), true));\n", (string)file_get_contents($symfony . '/vendor/autoload.php')));
[$spyCode, $spyOut] = runtime($spy, ['env'], [SR_PASSWORD_ENV => 'env-secret-4b3a', 'SPY_MARKER' => 'marker-1']);
$seen = (string)@file_get_contents($spy . '/vendor/seen.txt');
check('deploy file: the child that runs the project autoloader does not get SPRYKER_RUNTIME_PASSWORD, other variables stay', $spyCode === 0 && str_contains($spyOut, 'https://yves.anchor.local ') && $seen === "false|'marker-1'");
// A project autoloader that stops (platform check) or fails (vendor in the middle of an update)
// does not stop the script: the own parser reads the deploy file.
$brokenAutoloaders = [
    'exit' => "<?php\necho \"Composer detected issues in your platform: Your Composer dependencies require a PHP version \\\">= 9.9.0\\\".\\n\";\nexit(104);\n",
    'missing file' => "<?php\nrequire __DIR__ . '/composer/autoload_real_missing.php';\n",
];
foreach ($brokenAutoloaders as $case => $autoload) {
    write_file($project . '/vendor/autoload.php', $autoload);
    [$brokenCode, $brokenOut] = runtime($project, ['env', '--app', 'backoffice']);
    check("deploy file: a project autoloader that fails ($case) -> env reads the file with the own parser", $brokenCode === 0 && preg_match('/^backoffice\s+EU\s+http:\/\/backoffice\.eu\.shop\.local\s/m', $brokenOut) === 1 && !str_contains($brokenOut, 'Composer detected') && !str_contains($brokenOut, 'Fatal'));
    [$brokenAnchorCode, $brokenAnchorOut] = runtime($project, ['env', '--deploy-file', 'deploy.anchors.yml']);
    check("deploy file: a project autoloader that fails ($case) and YAML outside the subset -> exit 2, the line named", $brokenAnchorCode === 2 && str_contains($brokenAnchorOut, 'deploy.anchors.yml line 1 uses an anchor (&name)'));
}
unlink($project . '/vendor/autoload.php');

[$helpCode, $helpOut] = runtime($project, ['--help']);
check('--help: exit 0, the output, flags and exit codes of each call', $helpCode === 0 && str_contains($helpOut, 'env       One line per application endpoint') && str_contains($helpOut, '--limit: lines per role') && str_contains($helpOut, '--insecure: accept a self-signed certificate') && str_contains($helpOut, 'Exit codes:') && runtime($project, ['login', '--help'])[0] === 0);
check('--help: the fetch call and its exit codes', str_contains($helpOut, 'php runtime.php fetch <app> <path> --as <user>') && str_contains($helpOut, 'fetch     One GET') && str_contains($helpOut, "  fetch          0 HTTP 200"));
check('--help: at most 26 lines', substr_count($helpOut, "\n") <= 26);
check('--help: local hosts only for login, fetch and smoke, the rule and what is not local, no --allow-remote', str_contains($helpOut, 'Login, fetch, smoke: local hosts only: localhost, 127.0.0.0/8, ::1, *.local, *.localhost, *.test, a name with loopback addresses only.')
    && str_contains($helpOut, 'Not local: a private address, host.docker.internal, a name that does not resolve. Requests go to the checked address, no proxy.') && !str_contains($helpOut, 'allow-remote'));
$fileHead = strstr((string)file_get_contents(SCRIPT_DIR . '/runtime.php'), 'const SR_HELP', true);
check('--help is the only usage text: the file docblock points to it', str_contains($fileHead, '`php runtime.php --help`') && !str_contains($fileHead, 'Exit codes') && !str_contains($fileHead, 'php runtime.php login'));
check('--help: the endpoint order (primal, then without an entry-point)', str_contains($helpOut, 'else the primal endpoint, then one without an entry-point'));

// --- login against a local test server ---
$freePort = static function (): int {
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    $name = (string)stream_socket_get_name($socket, false);
    fclose($socket);

    return (int)substr($name, strrpos($name, ':') + 1);
};
$port = $freePort();
$port2 = $freePort();
$cookieValue = 'cookie-value-0f9e8d';
$tokenValue = 'token-value-7a6b5c';
write_file($tmp . '/server/router.php', '<?php
$path = parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH);
$users = ["admin@shop.local" => ' . var_export($adminPassword, true) . ', "harald@shop.local" => ' . var_export($adminPassword, true) . ', "sonia@shop.local" => ' . var_export($customerPassword, true) . ', "karl@shop.local" => ' . var_export($fixturePassword, true) . '];
$form = static fn (string $prefix): string => "<html><body><form method=\"post\" action=\"/login_check\"><input type=\"hidden\" name=\"{$prefix}[_token]\" value=\"csrf-1\"><input type=\"email\" name=\"{$prefix}[username]\"><input type=\"password\" name=\"{$prefix}[password]\"><button type=\"submit\">Login</button></form></body></html>";
if ($path === "/login" && ($_COOKIE["backoffice-shop"] ?? "") === ' . var_export($cookieValue, true) . ') {
    header("Location: /customer/overview", true, 302);
    return true;
}
if ($path === "/security-gui/login" || $path === "/login") {
    echo $form($path === "/login" ? "loginForm" : "auth");
    return true;
}
if ($path === "/sso/login") {
    header("Location: http://localhost:" . $_SERVER["SERVER_PORT"] . "/security-gui/login", true, 302);
    return true;
}
if ($path === "/foreign-form/login") {
    echo str_replace("action=\"/login_check\"", "action=\"http://localhost:" . $_SERVER["SERVER_PORT"] . "/login_check\"", $form("auth"));
    return true;
}
$redirects = ["/redirect" => 307, "/redirect308" => 308, "/redirect302" => 302, "/hop" => 302];
if (preg_match("#^(/[a-z0-9]+)/login$#", $path, $m) && (isset($redirects[$m[1]]) || $m[1] === "/broken")) {
    echo str_replace("action=\"/login_check\"", "action=\"" . $m[1] . "_check\"", $form("auth"));
    return true;
}
if (preg_match("#^(/[a-z0-9]+)_check$#", $path, $m) && isset($redirects[$m[1]])) {
    file_put_contents(__DIR__ . "/posts.log", "post\n", FILE_APPEND);
    header("Location: " . ($m[1] === "/hop" ? "/hop_next" : "http://127.0.0.1:' . $port2 . '/steal"), true, $redirects[$m[1]]);
    return true;
}
if ($path === "/hop_next") {
    header("Location: http://127.0.0.1:' . $port2 . '/steal?from=hop", true, 302);
    return true;
}
if ($path === "/broken_check") {
    http_response_code(500);
    echo "Internal error";
    return true;
}
$loggedIn = ($_COOKIE["backoffice-shop"] ?? "") === ' . var_export($cookieValue, true) . ';
if ($path === "/security-merchant-portal-gui/login") {
    readfile(__DIR__ . "/mp-login.html");
    return true;
}
// The Merchant Portal answers the login POST with HTTP 200 and a JSON redirect action.
if ($path === "/security-merchant-portal-gui/login_check") {
    file_put_contents(__DIR__ . "/posts.log", "post\n", FILE_APPEND);
    $data = $_POST["security-merchant-portal-gui"] ?? [];
    $ok = ($data["_token"] ?? "") === "csrf-mp-1" && isset($users[$data["username"] ?? ""]) && $users[$data["username"]] === ($data["password"] ?? null);
    header("Content-Type: application/json");
    if (($data["username"] ?? "") === "second-factor@shop.local") {
        echo json_encode(["actions" => [["type" => "notification", "notifications" => []]]]);
        return true;
    }
    if ($ok) {
        setcookie("backoffice-shop", ' . var_export($cookieValue, true) . ', 0, "/");
    }
    echo json_encode(["actions" => [["type" => "redirect", "url" => $ok ? "/dashboard-merchant-portal-gui/dashboard" : "/security-merchant-portal-gui/login", "table_id" => null, "notifications" => []]]]);
    return true;
}
if ($path === "/dashboard-merchant-portal-gui/dashboard") {
    if (!$loggedIn) {
        header("Location: /security-merchant-portal-gui/login", true, 302);
        return true;
    }
    echo "<html><head><title>Dashboard - Merchant Portal</title></head><body></body></html>";
    return true;
}
if ($path === "/login_check") {
    file_put_contents(__DIR__ . "/posts.log", "post\n", FILE_APPEND);
    $data = $_POST["auth"] ?? $_POST["loginForm"] ?? [];
    $ok = ($data["_token"] ?? "") === "csrf-1" && isset($users[$data["username"] ?? ""]) && $users[$data["username"]] === ($data["password"] ?? null);
    // The Yves success handler redirects to the Referer, else to the route name "home": the redirect
    // validator refuses that with HTTP 500.
    if ($ok && isset($_POST["loginForm"]) && !isset($_SERVER["HTTP_REFERER"])) {
        http_response_code(500);
        echo "<html><head><title>Whoops! There was an error.</title></head><body>ForbiddenExternalRedirectException - URL home is invalid</body></html>";
    } elseif ($ok) {
        setcookie("backoffice-shop", ' . var_export($cookieValue, true) . ', 0, "/");
        header("Location: " . (isset($_POST["loginForm"]) ? $_SERVER["HTTP_REFERER"] : "/dashboard"), true, 302);
    } else {
        header("Location: " . (isset($_POST["auth"]) ? "/security-gui/login" : "/login"), true, 302);
    }
    return true;
}
if ($path === "/dashboard") {
    echo "Dashboard";
    return true;
}
if ($path === "/customer/overview") {
    file_put_contents(__DIR__ . "/fetch.log", $_SERVER["REQUEST_METHOD"] . "\n", FILE_APPEND);
    if (($_COOKIE["backoffice-shop"] ?? "") !== ' . var_export($cookieValue, true) . ') {
        header("Location: /login", true, 302);
        return true;
    }
    echo "<html><head><title>  My Account &amp;\n Orders </title></head><body><p>Your price: 199.20 EUR</p></body></html>";
    return true;
}
if ($path === "/away") {
    header("Location: http://127.0.0.1:' . $port2 . '/away", true, 302);
    return true;
}
if ($path === "/access-tokens") {
    $body = json_decode((string)file_get_contents("php://input"), true);
    $attributes = $body["data"]["attributes"] ?? [];
    header("Content-Type: application/vnd.api+json");
    if (isset($users[$attributes["username"] ?? ""]) && $users[$attributes["username"]] === ($attributes["password"] ?? null)) {
        echo json_encode(["data" => ["type" => "access-tokens", "attributes" => ["accessToken" => ' . var_export($tokenValue, true) . ', "expiresIn" => 28800]]]);
    } else {
        http_response_code(401);
        echo json_encode(["errors" => [["status" => 401, "detail" => "Failed to authenticate user."]]]);
    }
    return true;
}
if ($path === "/token") {
    $ok = isset($users[$_POST["username"] ?? ""]) && $users[$_POST["username"]] === ($_POST["password"] ?? null) && ($_POST["grant_type"] ?? "") === "password";
    header("Content-Type: application/json");
    if (!$ok) {
        http_response_code(400);
    }
    echo json_encode($ok ? ["access_token" => ' . var_export($tokenValue, true) . ', "expires_in" => 3600] : ["error" => "invalid_grant"]);
    return true;
}
http_response_code(404);
return true;
');
// The Merchant Portal login page as the server renders it (trimmed): web components, no <form> element.
$mpLoginHtml = <<<'HTML'
<!DOCTYPE html>
<html lang="fr">
<head><title>Login - Merchant Portal</title></head>
<body>
<web-mp-root cloak>
  <web-mp-merchant-layout-centered cloak>
    <web-mp-login-layout cloak>
   <span title>Login</span>
   <web-mp-form
 method="post"
 attrs="{&quot;novalidate&quot;:&quot;&quot;}"
  name="security-merchant-portal-gui"  action="/security-merchant-portal-gui/login_check"  >
  <web-spy-form-item
 for="security-merchant-portal-gui_username"  required="required" error="" ><label>Email</label><web-spy-input control type="email" spy-id="security-merchant-portal-gui_username" name="security-merchant-portal-gui[username]" required="false" placeholder="Email Address"  cloak></web-spy-input></web-spy-form-item>
 <web-spy-form-item
 for="security-merchant-portal-gui_password"  required="required" error="" ><label>Password</label><web-spy-input-password control spy-id="security-merchant-portal-gui_password" name="security-merchant-portal-gui[password]" required="false" placeholder="Password" autocomplete="off" ></web-spy-input-password></web-spy-form-item>
  <web-spy-button type="submit" id="security-merchant-portal-gui_login" name="security-merchant-portal-gui[login]" class="login__submit" cloak>Login</web-spy-button>
  <web-mp-mfa-handler
 form-selector="form[name=security-merchant-portal-gui]"
 url="/security-merchant-portal-gui/login_check"
 ajax-form-selector=""
 is-login ></web-mp-mfa-handler>
 <input type="hidden" id="security-merchant-portal-gui__token" name="security-merchant-portal-gui[_token]"  value="csrf-mp-1" /> </web-mp-form>
    <web-spy-button-link class="login__link" url="/security-merchant-portal-gui/password/reset-request" variant="link">Forgot password?</web-spy-button-link>
    </web-mp-login-layout>
  </web-mp-merchant-layout-centered>
</web-mp-root>
<script src="/assets/js/runtime.js?v=current"></script>
</body>
</html>
HTML;
write_file($tmp . '/server/mp-login.html', $mpLoginHtml);
$mpForm = sr_parse_component_form($mpLoginHtml, 'http://mp.shop.local/security-merchant-portal-gui/login');
check('login form: the Merchant Portal web components give the action, the field names and the CSRF token', bo_parse_login_form($mpLoginHtml, 'http://mp.shop.local/') === null && $mpForm !== null
    && $mpForm['action'] === 'http://mp.shop.local/security-merchant-portal-gui/login_check' && $mpForm['userField'] === 'security-merchant-portal-gui[username]'
    && $mpForm['passwordField'] === 'security-merchant-portal-gui[password]' && $mpForm['csrfField'] === 'security-merchant-portal-gui[_token]'
    && $mpForm['fields'] === ['security-merchant-portal-gui[username]' => '', 'security-merchant-portal-gui[password]' => '', 'security-merchant-portal-gui[_token]' => 'csrf-mp-1']);
check('login form: a page without a password component has no component form', sr_parse_component_form('<web-mp-form action="/x"><web-spy-input name="q"></web-spy-input></web-mp-form>', 'http://mp.shop.local/') === null);
$jsonAnswer = static fn (string $body, int $status = 200): array => ['status' => $status, 'url' => 'http://mp.shop.local/security-merchant-portal-gui/login_check', 'location' => null, 'body' => $body, 'error' => null];
check('login answer: a JSON redirect action becomes a redirect, relative to the answer URL', sr_json_redirect($jsonAnswer('{"actions":[{"type":"redirect","url":"\/dashboard-merchant-portal-gui\/dashboard"}]}'))['location'] === 'http://mp.shop.local/dashboard-merchant-portal-gui/dashboard');
check('login answer: HTML, another action or another status stays as it is', sr_json_redirect($jsonAnswer('<html></html>'))['location'] === null && sr_json_redirect($jsonAnswer('{"actions":[{"type":"notification"}]}'))['location'] === null && sr_json_redirect($jsonAnswer('{"actions":[{"type":"redirect","url":"/x"}]}', 500))['location'] === null);
$server = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $tmp . '/server/router.php'], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $serverPipes);
write_file($tmp . '/server2/router.php', '<?php
file_put_contents(__DIR__ . "/requests.log", $_SERVER["REQUEST_METHOD"] . " " . $_SERVER["REQUEST_URI"] . " " . file_get_contents("php://input") . "\n", FILE_APPEND);
echo "Dashboard";
return true;
');
$server2 = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port2, $tmp . '/server2/router.php'], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $server2Pipes);
for ($i = 0; $i < 50 && (@fsockopen('127.0.0.1', $port) === false || @fsockopen('127.0.0.1', $port2) === false); $i++) {
    usleep(100000);
}
$local = '127.0.0.1:' . $port;
// The first yves endpoint is a configurator with its own entry point, on a port where nothing listens:
// login, fetch and smoke must use the shop endpoint after it.
do {
    $configuratorPort = $freePort();
} while (in_array($configuratorPort, [$port, $port2], true));
$configurator = '127.0.0.1:' . $configuratorPort;
write_file($project . '/deploy.local.yml', "namespace: local_dev\ngroups:\n    EU:\n        region: EU\n        applications:\n"
    . "            yves:\n                application: yves\n                endpoints:\n                    $configurator:\n                        entry-point: Configurator\n                    $local:\n                        store: DE\n"
    . "            boffice:\n                application: backoffice\n                endpoints:\n                    $local:\n                        region: EU\n"
    . "            glue:\n                application: glue\n                endpoints:\n                    $local:\n                        store: DE\n"
    . "            gluebackend:\n                application: glue-backend\n                endpoints:\n                    $local:\n                        region: EU\n"
    . "            gluestorefront:\n                application: glue-storefront\n                endpoints:\n                    $local:\n                        store: DE\n"
    . "docker:\n    ssl:\n        enabled: false\n");
$outputs = [];

[$boCode, $boOut] = runtime($project, ['login', 'backoffice', 'admin@shop.local', '--deploy-file', 'deploy.local.yml']);
$outputs[] = $boOut;
$jar = $project . '/.ai-dev/runtime/sessions/backoffice-admin-shop-local.cookies';
check('login backoffice: logged in, one line with the cookie jar path', $boCode === 0 && count(explode("\n", trim($boOut))) === 1 && str_contains($boOut, "backoffice admin@shop.local at http://$local: logged in (HTTP 200, landed on /dashboard), password from src/Pyz/Zed/User/UserConfig.php:10; cookie jar .ai-dev/runtime/sessions/backoffice-admin-shop-local.cookies"));
check('login backoffice: the cookie jar holds the session, readable by the owner only', is_file($jar) && str_contains((string)file_get_contents($jar), $cookieValue) && (fileperms($jar) & 0777) === 0600);
check('login: .ai-dev/runtime is ignored by git', trim((string)@file_get_contents($project . '/.ai-dev/runtime/.gitignore')) === '*');
[$yvesCode, $yvesOut] = runtime($project, ['login', 'yves', 'sonia@shop.local', '--deploy-file', 'deploy.local.yml']);
$outputs[] = $yvesOut;
check('login yves: the plain password of customer.csv', $yvesCode === 0 && str_contains($yvesOut, 'password from data/import/common/common/customer.csv:2'));
check('login yves: the POST sends the login page as the Referer (without it the shop answers HTTP 500)', str_contains($yvesOut, 'logged in (HTTP 200, landed on /customer/overview)'));
write_file($project . '/deploy.mp.yml', "namespace: local_dev\ngroups:\n    EU:\n        region: EU\n        applications:\n"
    . "            mportal:\n                application: merchant-portal\n                endpoints:\n                    $local:\n                        region: EU\n                        entry-point: MerchantPortal\n"
    . "docker:\n    ssl:\n        enabled: false\n");
[$mpCode, $mpOut] = runtime($project, ['login', 'merchant-portal', 'harald@shop.local', '--deploy-file', 'deploy.mp.yml']);
$outputs[] = $mpOut;
check('login merchant-portal: the web component form, the JSON redirect to the dashboard -> exit 0', $mpCode === 0 && str_contains($mpOut, "merchant-portal harald@shop.local at http://$local: logged in (HTTP 200, landed on /dashboard-merchant-portal-gui/dashboard), password from src/Pyz/Zed/User/UserConfig.php:20"));
[$mpFailCode, $mpFailOut] = runtime($project, ['login', 'merchant-portal', 'harald@shop.local', '--deploy-file', 'deploy.mp.yml'], [SR_PASSWORD_ENV => 'wrong-password-123']);
$outputs[] = $mpFailOut;
check('login merchant-portal: a refused login (JSON redirect to the login page) -> exit 1', $mpFailCode === 1 && str_contains($mpFailOut, 'login failed (HTTP 200, landed on /security-merchant-portal-gui/login)'));
[$mfaCode, $mfaOut] = runtime($project, ['login', 'merchant-portal', 'second-factor@shop.local', '--deploy-file', 'deploy.mp.yml'], [SR_PASSWORD_ENV => $adminPassword]);
$outputs[] = $mfaOut;
check('login merchant-portal: an answer without a redirect -> exit 3, not logged in', $mfaCode === 3 && str_contains($mfaOut, 'no login: the login answer has no redirect (HTTP 200 on /security-merchant-portal-gui/login_check)') && !str_contains($mfaOut, 'logged in ('));
check('login yves: the shop endpoint, not the configurator endpoint before it', str_contains($yvesOut, "sonia@shop.local at http://$local:") && !str_contains($yvesOut, $configurator));
$localDeploy = df_parse_yaml((string)file_get_contents($project . '/deploy.local.yml'));
$agentEndpoint = sr_endpoint($localDeploy, 'deploy.local.yml', SR_LOGINS['agent']['application'], null, null);
check('login agent: the shop endpoint, not the configurator endpoint', is_array($agentEndpoint) && $agentEndpoint['url'] === "http://$local");
$smokeUrls = [];
$smokeYves = sr_smoke($localDeploy, ['yves'], null, false, static function (string $url) use (&$smokeUrls): array {
    $smokeUrls[] = $url;

    return ['status' => 200, 'url' => $url, 'location' => null, 'body' => '', 'error' => null];
});
check('smoke yves: the shop endpoint, not the configurator endpoint', is_array($smokeYves) && $smokeUrls === ["http://$local/"]);
[$failCode, $failOut] = runtime($project, ['login', 'backoffice', 'admin@shop.local', '--deploy-file', 'deploy.local.yml'], [SR_PASSWORD_ENV => 'wrong-password-123']);
$outputs[] = $failOut;
check('login: a refused login -> exit 1, still on the login page, password source named', $failCode === 1 && str_contains($failOut, 'login failed (HTTP 200, landed on /security-gui/login) with the password from the environment variable SPRYKER_RUNTIME_PASSWORD'));
[$glueCode, $glueOut] = runtime($project, ['login', 'glue', 'karl@shop.local', '--deploy-file', 'deploy.local.yml']);
$outputs[] = $glueOut;
$tokenFile = $project . '/.ai-dev/runtime/sessions/glue-karl-shop-local.token';
check('login glue: a hashed password verified with the fixture password, token in a file', $glueCode === 0 && str_contains($glueOut, 'expires in 28800 s') && str_contains($glueOut, 'password from tests/cypress-tests/cypress/fixtures/b2c/customer.json:2 (verified against the hash in data/import/common/common/customer.csv:3)') && (string)@file_get_contents($tokenFile) === $tokenValue && (fileperms($tokenFile) & 0777) === 0600);
[$backendCode, $backendOut] = runtime($project, ['login', 'glue-backend', 'admin@shop.local', '--deploy-file', 'deploy.local.yml']);
$outputs[] = $backendOut;
check('login glue-backend: token from /token', $backendCode === 0 && str_contains($backendOut, 'token from /token (HTTP 200, expires in 3600 s)') && is_file($project . '/.ai-dev/runtime/sessions/glue-backend-admin-shop-local.token'));
[$storefrontCode, $storefrontOut] = runtime($project, ['login', 'glue-storefront', 'karl@shop.local', '--deploy-file', 'deploy.local.yml']);
$outputs[] = $storefrontOut;
check('login glue-storefront: token from /token (form grant), not /access-tokens', $storefrontCode === 0 && str_contains($storefrontOut, 'token from /token (HTTP 200, expires in 3600 s)') && (string)@file_get_contents($project . '/.ai-dev/runtime/sessions/glue-storefront-karl-shop-local.token') === $tokenValue);
[$missingCode, $missingOut] = runtime($project, ['login', 'glue-storefront', 'karl@shop.local', '--deploy-file', 'deploy.local.yml', '--path', '/no-such-token']);
$outputs[] = $missingOut;
check('login --path: another token path; HTTP 404 -> exit 3, not a credentials question', $missingCode === 3 && str_contains($missingOut, 'the login page answered HTTP 404 (/no-such-token)') && !str_contains($missingOut, 'credentials'));
[$brokenCode, $brokenOut] = runtime($project, ['login', 'backoffice', 'admin@shop.local', '--deploy-file', 'deploy.local.yml', '--path', '/broken/login']);
$outputs[] = $brokenOut;
check('login: HTTP 500 after the login form -> exit 3, the login page answered HTTP 500', $brokenCode === 3 && str_contains($brokenOut, 'the login page answered HTTP 500') && !str_contains($brokenOut, 'credentials'));
[$redirectCode, $redirectOut] = runtime($project, ['login', 'backoffice', 'admin@shop.local', '--deploy-file', 'deploy.local.yml', '--path', '/redirect/login']);
$outputs[] = $redirectOut;
$stolen = (string)@file_get_contents($tmp . '/server2/requests.log');
check('login: a 307 of the login POST to another host -> exit 2, not logged in, nothing sent there', $redirectCode === 2 && str_contains($redirectOut, "the login answer redirects to 127.0.0.1:$port2, a host that deploy.local.yml does not name") && !str_contains($redirectOut, 'logged in (') && $stolen === '' && !str_contains($stolen, $adminPassword));
foreach (['308 of the login POST' => '/redirect308/login', '302 of the login POST' => '/redirect302/login', '302 to a host of the deploy file, then a redirect to another host' => '/hop/login'] as $case => $loginPath) {
    [$caseCode, $caseOut] = runtime($project, ['login', 'backoffice', 'admin@shop.local', '--deploy-file', 'deploy.local.yml', '--path', $loginPath]);
    $outputs[] = $caseOut;
    $caseStolen = (string)@file_get_contents($tmp . '/server2/requests.log');
    check("login: a $case -> exit not 0, not logged in, no password to the other host", $caseCode !== 0 && !str_contains($caseOut, 'logged in (') && str_contains($caseOut, "127.0.0.1:$port2") && !str_contains($caseStolen, $adminPassword) && !str_contains($caseStolen, rawurlencode($adminPassword)));
}
[$insecureCode, $insecureOut] = runtime($project, ['login', 'backoffice', 'admin@shop.local', '--deploy-file', 'deploy.local.yml', '--insecure']);
$outputs[] = $insecureOut;
check('login --insecure: a flag without a value, the login runs', $insecureCode === 0 && str_contains($insecureOut, 'logged in (HTTP 200'));
[$glueFailCode, $glueFailOut] = runtime($project, ['login', 'glue', 'karl@shop.local', '--deploy-file', 'deploy.local.yml'], [SR_PASSWORD_ENV => 'wrong-password-123']);
$outputs[] = $glueFailOut;
check('login glue: a refused token -> exit 1', $glueFailCode === 1 && str_contains($glueFailOut, 'login failed (HTTP 401, no token in the response)'));
[$hostCode, $hostOut] = runtime($project, ['login', 'backoffice', 'admin@shop.local', '--deploy-file', 'deploy.local.yml', '--host', 'evil.example.com']);
$outputs[] = $hostOut;
check('login: a host outside the deploy file -> exit 2, nothing sent', $hostCode === 2 && str_contains($hostOut, 'evil.example.com is not a backoffice host of deploy.local.yml'));
$pathCases = [
    'glue-storefront, @host' => ['glue-storefront', 'karl@shop.local', "@127.0.0.1:$port2/token"],
    'glue, .host' => ['glue', 'karl@shop.local', '.evil.example.com/access-tokens'],
    'glue-backend, //host' => ['glue-backend', 'admin@shop.local', "//127.0.0.1:$port2/token"],
    'glue-backend, a URL' => ['glue-backend', 'admin@shop.local', "http://127.0.0.1:$port2/token"],
    'backoffice, @host' => ['backoffice', 'admin@shop.local', "@127.0.0.1:$port2/security-gui/login"],
    'yves, .host' => ['yves', 'sonia@shop.local', '.evil.example.com/login'],
];
foreach ($pathCases as $case => [$pathApp, $pathUser, $badPath]) {
    $probeBefore = (string)@file_get_contents($tmp . '/server2/requests.log');
    [$pathCode, $pathOut] = runtime($project, ['login', $pathApp, $pathUser, '--deploy-file', 'deploy.local.yml', '--path', $badPath]);
    $outputs[] = $pathOut;
    check("login --path ($case) -> exit 2, refused before any request", $pathCode === 2 && str_contains($pathOut, "--path $badPath is not a path on the host") && !str_contains($pathOut, 'did not answer') && (string)@file_get_contents($tmp . '/server2/requests.log') === $probeBefore);
}
$postsBefore = substr_count((string)@file_get_contents($tmp . '/server/posts.log'), 'post');
[$ssoCode, $ssoOut] = runtime($project, ['login', 'backoffice', 'admin@shop.local', '--deploy-file', 'deploy.local.yml', '--path', '/sso/login']);
$outputs[] = $ssoOut;
check('login: the login page redirects to a host outside the deploy file -> exit 2, the password is not sent', $ssoCode === 2 && str_contains($ssoOut, 'the login page is on localhost') && str_contains($ssoOut, 'The password was not sent') && substr_count((string)@file_get_contents($tmp . '/server/posts.log'), 'post') === $postsBefore);
[$formCode, $formOut] = runtime($project, ['login', 'backoffice', 'admin@shop.local', '--deploy-file', 'deploy.local.yml', '--path', '/foreign-form/login']);
$outputs[] = $formOut;
check('login: a form action on a host outside the deploy file -> exit 2, the password is not sent', $formCode === 2 && str_contains($formOut, 'the login form action is on localhost') && substr_count((string)@file_get_contents($tmp . '/server/posts.log'), 'post') === $postsBefore);
[$noPwCode, $noPwOut] = runtime($project, ['login', 'yves', 'nopw@shop.local', '--deploy-file', 'deploy.local.yml']);
$outputs[] = $noPwOut;
check('login: no password in the repository -> exit 2, names the variable', $noPwCode === 2 && str_contains($noPwOut, 'no password for nopw@shop.local in the repository; set SPRYKER_RUNTIME_PASSWORD'));
[$unknownCode, $unknownOut] = runtime($project, ['login', 'yves', 'stranger@shop.local', '--deploy-file', 'deploy.local.yml']);
check('login: an account that is not seeded -> exit 2', $unknownCode === 2 && str_contains($unknownOut, 'stranger@shop.local is not a seeded account'));
[$noAppLoginCode] = runtime($project, ['login', 'merchant-portal', 'harald@shop.local', '--deploy-file', 'deploy.local.yml']);
check('login: an application the deploy file does not have -> exit 2', $noAppLoginCode === 2);

// --- fetch: one GET with the session file of a login ---
$fetchArgs = static fn (string $app, string $path, string $user, array $more = []): array => array_merge(['fetch', $app, $path, '--as', $user, '--deploy-file', 'deploy.local.yml'], $more);
$postsBeforeFetch = substr_count((string)@file_get_contents($tmp . '/server/posts.log'), 'post');
[$fetchCode, $fetchOut] = runtime($project, $fetchArgs('yves', '/customer/overview', 'sonia@shop.local', ['--find', '199.20 EUR']));
$outputs[] = $fetchOut;
check('fetch: the session of login yves -> exit 0, one line with status, final path, title and the --find count', $fetchCode === 0 && count(explode("\n", trim($fetchOut))) === 1 && str_contains($fetchOut, "yves sonia@shop.local GET http://$local/customer/overview: HTTP 200 on /customer/overview, title \"My Account & Orders\"; \"199.20 EUR\" found 1 time(s)"));
[$fetchMissCode, $fetchMissOut] = runtime($project, $fetchArgs('yves', '/customer/overview', 'sonia@shop.local', ['--find', 'Approval pending']));
$outputs[] = $fetchMissOut;
check('fetch --find: a text the page does not hold -> exit 1', $fetchMissCode === 1 && str_contains($fetchMissOut, '"Approval pending" not found'));
[$noJarCode, $noJarOut] = runtime($project, $fetchArgs('yves', '/customer/overview', 'karl@shop.local'));
check('fetch: no session file -> exit 2, names the login command', $noJarCode === 2 && str_contains($noJarOut, 'no session file .ai-dev/runtime/sessions/yves-karl-shop-local.cookies') && str_contains($noJarOut, 'runtime.php login yves karl@shop.local'));
write_file($project . '/.ai-dev/runtime/sessions/yves-stale-shop-local.cookies', '');
[$staleCode, $staleOut] = runtime($project, $fetchArgs('yves', '/customer/overview', 'stale@shop.local'));
check('fetch: a session the application does not accept -> exit 1, landed on the login page', $staleCode === 1 && str_contains($staleOut, 'landed on the login page /login') && str_contains($staleOut, 'runtime.php login yves stale@shop.local'));
$probeBeforeFetch = (string)@file_get_contents($tmp . '/server2/requests.log');
[$awayCode, $awayOut] = runtime($project, $fetchArgs('yves', '/away', 'sonia@shop.local'));
check('fetch: a redirect to a host outside the deploy file -> exit 2, not followed', $awayCode === 2 && str_contains($awayOut, "127.0.0.1:$port2, a host that deploy.local.yml does not name") && (string)@file_get_contents($tmp . '/server2/requests.log') === $probeBeforeFetch);
[$badPathCode, $badPathOut] = runtime($project, $fetchArgs('yves', "//127.0.0.1:$port2/x", 'sonia@shop.local'));
check('fetch: a path that is not a path on the host -> exit 2, no request', $badPathCode === 2 && str_contains($badPathOut, 'is not a path on the host') && (string)@file_get_contents($tmp . '/server2/requests.log') === $probeBeforeFetch);
[$hostFetchCode, $hostFetchOut] = runtime($project, $fetchArgs('yves', '/customer/overview', 'sonia@shop.local', ['--host', 'evil.example.com']));
check('fetch: --host outside the deploy file -> exit 2', $hostFetchCode === 2 && str_contains($hostFetchOut, 'evil.example.com is not a yves host of deploy.local.yml'));
[$tokenAppCode, $tokenAppOut] = runtime($project, $fetchArgs('glue', '/customers', 'karl@shop.local'));
check('fetch: a token application -> exit 2, names the session applications', $tokenAppCode === 2 && str_contains($tokenAppOut, 'yves|agent|backoffice|merchant-portal'));
[$noAsCode] = runtime($project, ['fetch', 'yves', '/customer/overview', '--deploy-file', 'deploy.local.yml']);
check('fetch: without --as -> exit 2', $noAsCode === 2);
$fetchMethods = array_filter(explode("\n", (string)@file_get_contents($tmp . '/server/fetch.log')));
check('fetch: read-only: GET requests only, no login POST', $fetchMethods !== [] && array_unique($fetchMethods) === ['GET'] && substr_count((string)@file_get_contents($tmp . '/server/posts.log'), 'post') === $postsBeforeFetch);

// --- writes under .ai-dev: no symlink, nothing outside the project root ---
$linkedProject = static function (string $name) use ($tmp, $project): string {
    $dir = $tmp . '/' . $name;
    write_file($dir . '/deploy.local.yml', (string)file_get_contents($project . '/deploy.local.yml'));

    return $dir;
};
$outsideEmpty = static fn (string $dir): bool => is_dir($dir) && array_diff((array)scandir($dir), ['.', '..']) === [];
$linkCases = [
    'a symlinked .ai-dev (session login)' => ['/.ai-dev', 'backoffice', 'admin@shop.local', $adminPassword],
    'a symlinked sessions folder (token login)' => ['/.ai-dev/runtime/sessions', 'glue', 'karl@shop.local', $fixturePassword],
];
foreach ($linkCases as $case => [$link, $linkApp, $linkUser, $linkPassword]) {
    $linked = $linkedProject('linked-' . md5($case));
    $outside = $tmp . '/outside-' . md5($case);
    mkdir($outside);
    @mkdir(dirname($linked . $link), 0777, true);
    symlink($outside, $linked . $link);
    $postsBeforeLink = substr_count((string)@file_get_contents($tmp . '/server/posts.log'), 'post');
    [$linkCode, $linkOut] = runtime($linked, ['login', $linkApp, $linkUser, '--deploy-file', 'deploy.local.yml'], [SR_PASSWORD_ENV => $linkPassword]);
    $outputs[] = $linkOut;
    check("login: $case out of the project -> exit 2, nothing written, nothing requested", $linkCode === 2 && str_contains($linkOut, 'outside the project root') && $outsideEmpty($outside) && substr_count((string)@file_get_contents($tmp . '/server/posts.log'), 'post') === $postsBeforeLink);
}
$tokenLinked = $linkedProject('linked-token-file');
mkdir($tokenLinked . '/.ai-dev/runtime/sessions', 0777, true);
file_put_contents($tmp . '/outside-rc', "keep\n");
symlink($tmp . '/outside-rc', $tokenLinked . '/.ai-dev/runtime/sessions/glue-karl-shop-local.token');
[$tokenLinkCode, $tokenLinkOut] = runtime($tokenLinked, ['login', 'glue', 'karl@shop.local', '--deploy-file', 'deploy.local.yml'], [SR_PASSWORD_ENV => $fixturePassword]);
$outputs[] = $tokenLinkOut;
check('login: a token file that is a symlink -> exit 2, the target keeps its content', $tokenLinkCode === 2 && str_contains($tokenLinkOut, 'outside the project root: refused; nothing written') && file_get_contents($tmp . '/outside-rc') === "keep\n");
$insideLinked = $linkedProject('linked-token-inside');
mkdir($insideLinked . '/.ai-dev/runtime/sessions', 0777, true);
file_put_contents($insideLinked . '/composer.json', "{}\n");
symlink($insideLinked . '/composer.json', $insideLinked . '/.ai-dev/runtime/sessions/glue-karl-shop-local.token');
[$insideCode, $insideOut] = runtime($insideLinked, ['login', 'glue', 'karl@shop.local', '--deploy-file', 'deploy.local.yml'], [SR_PASSWORD_ENV => $fixturePassword]);
$outputs[] = $insideOut;
check('login: a token file that is a symlink inside the project -> exit 2, the target keeps its content', $insideCode === 2 && str_contains($insideOut, 'is a symlink') && file_get_contents($insideLinked . '/composer.json') === "{}\n");
$ignoreLinked = $linkedProject('linked-gitignore');
mkdir($ignoreLinked . '/.ai-dev/runtime', 0777, true);
symlink($tmp . '/outside-gitignore', $ignoreLinked . '/.ai-dev/runtime/.gitignore');
[$ignoreCode, $ignoreOut] = runtime($ignoreLinked, ['login', 'backoffice', 'admin@shop.local', '--deploy-file', 'deploy.local.yml'], [SR_PASSWORD_ENV => $adminPassword]);
$outputs[] = $ignoreOut;
check('login: a dangling .gitignore symlink -> exit 2, its target is not created', $ignoreCode === 2 && !file_exists($tmp . '/outside-gitignore') && !is_dir($ignoreLinked . '/.ai-dev/runtime/sessions'));

// --- hosts that are not local ---
// The test seam of the resolver: a name the map does not hold does not resolve.
$resolveMap = ['shop.test' => ['127.0.0.1'], 'shop.custom' => ['127.0.0.1'], 'shop.six' => ['::1'], 'shop.public' => ['93.184.216.34'], 'shop.vpn' => ['10.1.2.3'],
    'shop.mixed' => ['127.0.0.1', '93.184.216.34'], 'host.docker.internal' => ['192.168.65.254']];
$seam = ['AIDEV_HOOK_TEST' => '1', 'AIDEV_RESOLVE_MAP' => (string)json_encode($resolveMap)];
putenv('AIDEV_HOOK_TEST=1');
putenv('AIDEV_RESOLVE_MAP=' . $seam['AIDEV_RESOLVE_MAP']);
check('local by the name rule: localhost, 127.0.0.0/8, ::1, *.local, *.localhost, *.test', df_is_local_host('localhost') && df_is_local_host('127.0.0.1') && df_is_local_host('127.0.0.2') && df_is_local_host('[::1]') && df_is_local_host('Yves.DE.Shop.Local') && df_is_local_host('a.localhost') && df_is_local_host('shop.test'));
check('local by the resolver: a name whose addresses are all loopback (IPv4 or IPv6)', df_is_local_host('shop.custom') && df_is_local_host('SHOP.CUSTOM.') && df_is_local_host('shop.six'));
check('not local, with what the name resolves to: a public, a private, a mixed, a Docker Desktop name, a name that does not resolve, a private or public IP', function_exists('df_host_text')
    && df_host_text('shop.vpn') === 'shop.vpn (resolves to 10.1.2.3)' && df_host_text('shop.nowhere') === 'shop.nowhere (does not resolve)' && df_host_text('[::1]') === '::1'
    && !df_is_local_host('shop.public') && !df_is_local_host('shop.vpn') && !df_is_local_host('shop.mixed') && !df_is_local_host('host.docker.internal')
    && !df_is_local_host('shop.nowhere') && !df_is_local_host('local.example.com') && !df_is_local_host('shop.local.example.com') && !df_is_local_host('10.0.0.5') && !df_is_local_host('192.168.1.10') && !df_is_local_host('172.16.0.1') && !df_is_local_host('0.0.0.0') && !df_is_local_host('8.8.8.8'));
check('the resolver seam counts only with AIDEV_HOOK_TEST=1', (static function (): bool {
    $withFlag = df_is_local_host('shop.custom');
    putenv('AIDEV_HOOK_TEST');
    $withoutFlag = df_is_local_host('shop.custom');
    putenv('AIDEV_HOOK_TEST=1');

    return $withFlag && !$withoutFlag;
})());
$pinned = function_exists('df_curl_options') ? df_curl_options('http://shop.custom:8080/x') : null;
check('a resolved local name: the request connects to the checked address, no proxy', $pinned === [CURLOPT_PROXY => '', CURLOPT_RESOLVE => ['shop.custom:8080:127.0.0.1']]
    && df_curl_options('https://shop.six/x') === [CURLOPT_PROXY => '', CURLOPT_RESOLVE => ['shop.six:443:[::1]']] && df_curl_options('http://127.0.0.1:1/') === [CURLOPT_PROXY => '']);
check('no request to a name that is not local, or to a local name that does not resolve', function_exists('df_curl_options') && df_curl_options('http://shop.mixed/') === 'shop.mixed (resolves to 127.0.0.1, 93.184.216.34) is not a local host: nothing requested'
    && df_curl_options('http://shop.nowhere.local/') === 'shop.nowhere.local does not resolve: nothing requested');

$hostDeploy = static fn (string $endpoint): string => str_replace("            boffice:\n                application: backoffice\n                endpoints:\n                    $local:", "            boffice:\n                application: backoffice\n                endpoints:\n                    $endpoint:", (string)file_get_contents($project . '/deploy.local.yml'));
foreach (['a .test name' => 'shop.test', 'a custom name that resolves to 127.0.0.1' => 'shop.custom', 'a name that resolves to ::1' => 'shop.six'] as $case => $name) {
    write_file($project . '/deploy.named.yml', $hostDeploy("$name:$port"));
    [$namedCode, $namedOut] = runtime($project, ['login', 'backoffice', 'admin@shop.local', '--deploy-file', 'deploy.named.yml'], $seam);
    $outputs[] = $namedOut;
    // The system resolver does not know the name: a login proves the connection to the checked address.
    $expected = $name === 'shop.six' ? 'no login: the host did not answer' : "backoffice admin@shop.local at http://$name:$port: logged in";
    check("login: $case -> " . ($name === 'shop.six' ? 'local, connects to ::1 only' : 'local, logged in at the checked address'), $namedCode === ($name === 'shop.six' ? 3 : 0) && str_contains($namedOut, $expected));
}
$postsBeforeRemote = substr_count((string)@file_get_contents($tmp . '/server/posts.log'), 'post');
$remoteCases = [
    'a public address' => ['shop.public', 'shop.public (resolves to 93.184.216.34)'],
    'a private address' => ['shop.vpn', 'shop.vpn (resolves to 10.1.2.3)'],
    'loopback and another address' => ['shop.mixed', 'shop.mixed (resolves to 127.0.0.1, 93.184.216.34)'],
    'a name that does not resolve' => ['shop.nowhere', 'shop.nowhere (does not resolve)'],
    'host.docker.internal' => ['host.docker.internal', 'host.docker.internal (resolves to 192.168.65.254)'],
    'a private IP address' => ['192.168.1.10', '192.168.1.10.'],
];
foreach ($remoteCases as $case => [$name, $text]) {
    write_file($project . '/deploy.remote.yml', $hostDeploy("$name:$port"));
    foreach (['login yves (a local host of the deploy file)' => ['login', 'yves', 'sonia@shop.local'], 'login backoffice' => ['login', 'backoffice', 'admin@shop.local'], 'fetch' => ['fetch', 'yves', '/customer/overview', '--as', 'sonia@shop.local']] as $call => $remoteArgs) {
        [$remoteCode, $remoteOut] = runtime($project, array_merge($remoteArgs, ['--deploy-file', 'deploy.remote.yml']), $seam);
        $outputs[] = $remoteOut;
        check("$call, $case -> exit 2, one line: the host, what it resolves to, local shop only", $remoteCode === 2 && count(explode("\n", trim($remoteOut))) === 1
            && str_contains($remoteOut, "deploy.remote.yml names a host that is not local: $text") && str_contains($remoteOut, 'These scripts work on a local shop only') && !str_contains($remoteOut, 'logged in'));
    }
}
check('login, fetch: nothing sent to a deploy file with a host that is not local', substr_count((string)@file_get_contents($tmp . '/server/posts.log'), 'post') === $postsBeforeRemote);
foreach (['login' => ['login', 'yves', 'sonia@shop.local', '--deploy-file', 'deploy.local.yml'], 'fetch' => $fetchArgs('yves', '/customer/overview', 'sonia@shop.local'), 'smoke' => ['smoke', '--app', 'backoffice', '--deploy-file', 'deploy.local.yml'], 'accounts' => ['accounts']] as $call => $callArgs) {
    [$allowCode, $allowOut] = runtime($project, array_merge($callArgs, ['--allow-remote']));
    check("$call --allow-remote: an unknown option -> exit 2, nothing requested", $allowCode === 2 && str_contains($allowOut, 'Unknown option or missing value: --allow-remote') && !str_contains($allowOut, 'logged in'));
}
[$remoteEnvCode, $remoteEnvOut] = runtime($project, ['env', '--deploy-file', 'deploy.remote.yml', '--app', 'backoffice']);
check('env: sends no request, prints a deploy file with a host that is not local', $remoteEnvCode === 0 && str_contains($remoteEnvOut, 'http://192.168.1.10:' . $port . ' '));

// --- no proxy, no redirect to a host that is not local: no cookie, no password leaves the machine ---
$proxyEnv = ['http_proxy' => "http://127.0.0.1:$port2", 'HTTP_PROXY' => "http://127.0.0.1:$port2", 'ALL_PROXY' => "http://127.0.0.1:$port2", 'no_proxy' => '', 'NO_PROXY' => ''];
$proxyBefore = (string)@file_get_contents($tmp . '/server2/requests.log');
[$proxyCode, $proxyOut] = runtime($project, ['login', 'backoffice', 'admin@shop.local', '--deploy-file', 'deploy.local.yml'], $proxyEnv);
$outputs[] = $proxyOut;
[$proxyFetchCode, $proxyFetchOut] = runtime($project, $fetchArgs('yves', '/customer/overview', 'sonia@shop.local'), $proxyEnv);
$outputs[] = $proxyFetchOut;
check('login, fetch with a proxy in the environment: no request to the proxy, the login runs at the shop', $proxyCode === 0 && str_contains($proxyOut, 'logged in (HTTP 200') && $proxyFetchCode === 0 && (string)@file_get_contents($tmp . '/server2/requests.log') === $proxyBefore);
$jarFile = $tmp . '/redirect.cookies';
file_put_contents($jarFile, "# Netscape HTTP Cookie File\nshop.public\tFALSE\t/\tFALSE\t0\tsession\t$cookieValue\n");
foreach ($proxyEnv as $name => $value) {
    putenv("$name=$value");
}
$bypassDeploy = df_parse_yaml($hostDeploy("shop.public:$port2"));
$redirected = sr_follow($bypassDeploy, ['status' => 302, 'url' => "http://$local/x", 'location' => "http://shop.public:$port2/steal", 'body' => '', 'error' => null], ['timeout' => 5, 'insecure' => false, 'cookieJar' => $jarFile]);
foreach (array_keys($proxyEnv) as $name) {
    putenv($name);
}
$proxyAfter = (string)@file_get_contents($tmp . '/server2/requests.log');
check('a redirect to a host that is not local: refused before the request, no cookie sent (a host of the deploy file, the up-front check passed by)', str_contains((string)$redirected['response']['error'], 'shop.public (resolves to 93.184.216.34) is not a local host: nothing requested')
    && $proxyAfter === $proxyBefore && !str_contains($proxyAfter, $cookieValue));
putenv('AIDEV_HOOK_TEST');
putenv('AIDEV_RESOLVE_MAP');
proc_terminate($server);
proc_close($server);
proc_terminate($server2);
proc_close($server2);
[$downCode, $downOut] = runtime($project, ['login', 'backoffice', 'admin@shop.local', '--deploy-file', 'deploy.local.yml']);
$outputs[] = $downOut;
check('login: the host does not answer -> exit 3', $downCode === 3 && str_contains($downOut, 'the host did not answer'));

$all = implode("\n", array_merge($outputs, [$envOut, $accOut]));
check('no secret on standard output: passwords, hash, cookie value, token', !str_contains($all, $adminPassword) && !str_contains($all, $customerPassword) && !str_contains($all, $fixturePassword) && !str_contains($all, 'wrong-password-123') && !str_contains($all, $hash) && !str_contains($all, $cookieValue) && !str_contains($all, $tokenValue));

// --- smoke ---
$smokeDeploy = ['namespace' => 'x', 'groups' => ['EU' => ['region' => 'EU', 'applications' => [
    'bo' => ['application' => 'backoffice', 'endpoints' => ['bo.local' => []]],
    'gw' => ['application' => 'backend-gateway', 'endpoints' => ['gw.local' => []]],
]]]];
$probe = static fn (array $statuses): callable => static fn (string $url): array => ['status' => $statuses[parse_url($url, PHP_URL_HOST)] ?? 0, 'url' => $url, 'location' => null, 'body' => '', 'error' => null];
$smokeOk = sr_smoke($smokeDeploy, ['backoffice', 'backend-gateway'], null, false, $probe(['bo.local' => 200, 'gw.local' => 200]));
check('smoke: both applications answer 200, routes from the table', is_array($smokeOk) && count($smokeOk) === 2 && $smokeOk[0]['url'] === 'http://bo.local/security-gui/login' && $smokeOk[1]['url'] === 'http://gw.local/health-check' && $smokeOk[0]['ok'] && $smokeOk[1]['ok']);
$smokeBad = sr_smoke($smokeDeploy, ['backoffice', 'backend-gateway'], null, false, $probe(['bo.local' => 200, 'gw.local' => 500]));
check('smoke: a status that is not 200 is not ok', is_array($smokeBad) && $smokeBad[0]['ok'] && !$smokeBad[1]['ok'] && $smokeBad[1]['status'] === 500);
check('smoke: an application the deploy file does not name is refused', is_string(sr_smoke($smokeDeploy, ['yves'], null, false, $probe([]))));
$smokeProject = $tmp . '/smoke';
write_file($smokeProject . '/deploy.dev.yml', "version: '0.1'\nnamespace: x\ngroups:\n    EU:\n        region: EU\n        applications:\n            bo:\n                application: backoffice\n                endpoints:\n                    '127.0.0.1:1':\n                        primal: true\n");
[$smokeCode] = runtime($smokeProject, ['smoke', '--app', 'backoffice']);
check('smoke CLI: not the project root (no composer.json) -> exit 2, nothing written', $smokeCode === 2 && !is_dir($smokeProject . '/.ai-dev'));
write_file($smokeProject . '/composer.json', '{}');
[$smokeCode, $smokeOut] = runtime($smokeProject, ['smoke', '--app', 'backoffice']);
check('smoke CLI: a host that does not answer -> exit 1, FAIL line, smoke.json written', $smokeCode === 1 && str_contains($smokeOut, 'FAIL') && str_contains($smokeOut, 'no answer') && is_file($smokeProject . '/.ai-dev/runtime/smoke.json'));
[$smokeCode2] = runtime($smokeProject, ['smoke', '--app', 'backend-gateway']);
check('smoke CLI: an application the deploy file lacks -> exit 2', $smokeCode2 === 2);
foreach ([',', ''] as $emptyApps) {
    [$smokeCode3] = runtime($smokeProject, ['smoke', '--app', $emptyApps]);
    check("smoke CLI: --app '$emptyApps' names no application -> exit 2", $smokeCode3 === 2);
}
$smokeSym = $tmp . '/smoke-sym';
write_file($smokeSym . '/composer.json', '{}');
copy($smokeProject . '/deploy.dev.yml', $smokeSym . '/deploy.dev.yml');
mkdir($tmp . '/smoke-outside');
symlink($tmp . '/smoke-outside', $smokeSym . '/.ai-dev');
[$smokeCode4] = runtime($smokeSym, ['smoke', '--app', 'backoffice']);
check('smoke CLI: a .ai-dev symlink out of the project -> exit 2, nothing written', $smokeCode4 === 2 && !is_dir($tmp . '/smoke-outside/runtime'));

foreach (['runtime folder' => '/.ai-dev/runtime', 'smoke.json file' => '/.ai-dev/runtime/smoke.json'] as $case => $link) {
    $p2 = $tmp . '/smoke-' . md5($case);
    write_file($p2 . '/composer.json', '{}');
    copy($smokeProject . '/deploy.dev.yml', $p2 . '/deploy.dev.yml');
    @mkdir(dirname($p2 . $link), 0777, true);
    $target = $tmp . '/smoke-out-' . md5($case);
    $case === 'runtime folder' ? mkdir($target) : file_put_contents($target, 'outside');
    symlink($target, $p2 . $link);
    [$c] = runtime($p2, ['smoke', '--app', 'backoffice']);
    check("smoke CLI: a symlinked $case out of the project -> exit 2", $c === 2 && !is_file($target . '/smoke.json') && (is_dir($target) || file_get_contents($target) === 'outside'));
}

$remoteSmoke = ['namespace' => 'x', 'groups' => ['EU' => ['region' => 'EU', 'applications' => ['bo' => ['application' => 'backoffice', 'endpoints' => ['bo.example.com' => []]]]]]];
$probed = [];
$recorder = static function (string $url) use (&$probed): array {
    $probed[] = $url;

    return ['status' => 200, 'url' => $url, 'location' => null, 'body' => '', 'error' => null];
};
putenv('AIDEV_HOOK_TEST=1');
putenv('AIDEV_RESOLVE_MAP=' . json_encode(['bo.example.com' => ['93.184.216.34']]));
$smokeRemote = sr_smoke($remoteSmoke, ['backoffice'], null, false, $recorder, 'deploy.prod.yml');
putenv('AIDEV_HOOK_TEST');
putenv('AIDEV_RESOLVE_MAP');
check('smoke: a host that is not local -> refused, no request', is_string($smokeRemote) && str_contains($smokeRemote, 'deploy.prod.yml names a host that is not local: bo.example.com (resolves to 93.184.216.34)') && $probed === []);
$smokeRemoteProject = $tmp . '/smoke-remote';
write_file($smokeRemoteProject . '/composer.json', '{}');
write_file($smokeRemoteProject . '/deploy.dev.yml', str_replace("'127.0.0.1:1'", 'bo.example.com', (string)file_get_contents($smokeProject . '/deploy.dev.yml')));
[$smokeRemoteCode, $smokeRemoteOut] = runtime($smokeRemoteProject, ['smoke', '--app', 'backoffice'], ['AIDEV_HOOK_TEST' => '1', 'AIDEV_RESOLVE_MAP' => '{"bo.example.com":["93.184.216.34"]}']);
check('smoke CLI: a host that is not local -> exit 2, the host and its address, nothing written', $smokeRemoteCode === 2 && str_contains($smokeRemoteOut, 'bo.example.com (resolves to 93.184.216.34)') && !is_dir($smokeRemoteProject . '/.ai-dev'));

$cleanup = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
foreach ($cleanup as $entry) {
    $entry->isDir() && !$entry->isLink() ? @rmdir($entry->getPathname()) : @unlink($entry->getPathname());
}
@rmdir($tmp);

echo "\n{$count} checks, {$failures} failed\n";
exit($failures === 0 ? 0 : 1);

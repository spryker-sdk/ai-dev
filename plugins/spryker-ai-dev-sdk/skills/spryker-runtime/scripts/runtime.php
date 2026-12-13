<?php

/**
 * The runtime environment of a Spryker project, its seeded accounts, and a login that leaves a
 * session or a token in a file. Usage, output and exit codes: `php runtime.php --help` (SR_HELP).
 */

declare(strict_types=1);

require_once __DIR__ . '/deploy-file.php';
require_once __DIR__ . '/../../spryker-upgrade/scripts/backoffice-smoke.php';
require_once __DIR__ . '/../../spryker-upgrade/scripts/bootstrap.php';

const SR_STATE = '.ai-dev/runtime';
const SR_HELP = <<<'HELP'
Usage (from the project root; env, login, fetch, smoke take --deploy-file <file>, default deploy.dev.yml):
  php runtime.php env [--app <application>] [--region <region or store>]
  php runtime.php accounts [--role <role>] [--user <text>] [--limit N]
  php runtime.php login <app> <user> [--region <region or store>] [--host <host>] [--path <path>] [--insecure] [--allow-remote]
  php runtime.php fetch <app> <path> --as <user> [--find <text>] [--region <region>] [--host <host>] [--insecure] [--allow-remote]
  php runtime.php smoke [--app backoffice,backend-gateway] [--region <region or store>] [--insecure] [--allow-remote]
Hosts: only those of the deploy file. --region or --host picks one; else the primal endpoint, then one without an entry-point.
Login, fetch, smoke: only local hosts (localhost, 127.0.0.1, ::1, *.local, *.localhost, *.test); others with --allow-remote.
Redirects: GET only, at most 5. --insecure: accept a self-signed certificate. No call prints a password, cookie value or token.
env       One line per application endpoint: store or region, URL, session cookie, container; then the services, no credentials.
accounts  The seeded Back Office users and agents (UserConfig.php), merchant users and customers (merchant_user.csv,
          customer.csv; data/import/common first), one header line per file: the file line and where the password is (a line, a
          hash only, none). --role: one role. --user: the names that contain the text. --limit: lines per role (20; 0 or >200: 200).
login     <app>: yves, agent, backoffice, merchant-portal (cookie jar); glue, glue-storefront, glue-backend (token), written to
          .ai-dev/runtime/sessions/<app>-<user>.cookies or .token. --path: another login or token path on that host (one
          leading /, no host, scheme or space). The password: SPRYKER_RUNTIME_PASSWORD, else the project's files. Prints one line.
fetch     One GET of <path> with the cookie jar of `login <app> <user>`, no POST. One line: status, final path, title, --find count.
smoke     One GET without login per application, no redirects (backoffice and merchant-portal: the login page; backend-gateway
          and glue-backend: /health-check; yves: /). HTTP 500: a DI or wiring error. One line each, and .ai-dev/runtime/smoke.json.
Exit codes: 2 is also usage, no deploy file or one the reader cannot parse, a host not local, an .ai-dev symlink or outside path.
  env, accounts  0; 2 env: an application the deploy file does not name; accounts: no seeded account matches.
  login          0 logged in; 1 the application refused the login (a credentials question); 2 no password, a bad --path, a
                 host outside the deploy file (given, a redirect or a form action); 3 no answer, no login form, HTTP 4xx/5xx, no redirect.
  fetch          0 HTTP 200 (and the --find text); 1 the login page (log in again), another status, no --find text;
                 2 no session file, a path or a host outside the deploy file; 3 no answer.
  smoke          0 all answer 200; 1 another status or no answer; 2 an empty --app, no composer.json, an app the deploy file lacks.
HELP;
const SR_PASSWORD_ENV = 'SPRYKER_RUNTIME_PASSWORD';
const SR_DEFAULT_LIMIT = 20;
const SR_MAX_LINES = 200;
const SR_MAX_REDIRECTS = 5;
const SR_VENDOR_USER_CONFIG = 'vendor/spryker/user/src/Spryker/Zed/User/UserConfig.php';

/**
 * Data import files larger than this, or under a `production` folder, hold real data, not seeded
 * accounts: the accounts call skips them and names them.
 */
const SR_MAX_SEED_FILE_BYTES = 5 * 1024 * 1024;

/**
 * Login applications: the deploy application, the login or token path, and the kind of login.
 * json-token: JSON:API body to /access-tokens (the legacy Glue REST API). form-token: an OAuth form
 * (grant_type=password) to /token (the Storefront API and the Backend API).
 */
const SR_LOGINS = [
    'yves' => ['application' => 'yves', 'path' => '/login', 'kind' => 'session'],
    'agent' => ['application' => 'yves', 'path' => '/agent/login', 'kind' => 'session'],
    'backoffice' => ['application' => 'backoffice', 'path' => '/security-gui/login', 'kind' => 'session'],
    'merchant-portal' => ['application' => 'merchant-portal', 'path' => '/security-merchant-portal-gui/login', 'kind' => 'session'],
    'glue' => ['application' => 'glue', 'path' => '/access-tokens', 'kind' => 'json-token'],
    'glue-storefront' => ['application' => 'glue-storefront', 'path' => '/token', 'kind' => 'form-token'],
    'glue-backend' => ['application' => 'glue-backend', 'path' => '/token', 'kind' => 'form-token'],
];

const SR_SMOKE_ROUTES = [
    'backoffice' => ['application' => 'backoffice', 'path' => '/security-gui/login'],
    'backend-gateway' => ['application' => 'backend-gateway', 'path' => '/health-check'],
    'yves' => ['application' => 'yves', 'path' => '/'],
    'merchant-portal' => ['application' => 'merchant-portal', 'path' => '/security-merchant-portal-gui/login'],
    'glue-backend' => ['application' => 'glue-backend', 'path' => '/health-check'],
];

/**
 * One GET without login to each named application. Read-only.
 *
 * @param list<string> $apps
 * @param (callable(string, ?string, ?string, array): array)|null $request replaceable probe, as sr_request
 *
 * @return list<array{app: string, url: string, status: int, ok: bool}>|string the rows, or why the call cannot run
 */
function sr_smoke(array $deploy, array $apps, ?string $region, bool $insecure, ?callable $request = null, string $deployFile = 'the deploy file', bool $allowRemote = false): array|string
{
    $request ??= 'sr_request';
    $apps = array_values(array_filter(array_map('trim', $apps), static fn (string $a): bool => $a !== ''));
    if ($apps === []) {
        return 'no application named: --app <application>[,<application>]';
    }
    $remote = sr_remote_refusal($deploy, $deployFile, $allowRemote);
    if ($remote !== null) {
        return $remote;
    }
    $rows = [];
    foreach ($apps as $app) {
        if (!isset(SR_SMOKE_ROUTES[$app])) {
            return "unknown application {$app}: " . implode(', ', array_keys(SR_SMOKE_ROUTES));
        }
        $endpoints = array_values(array_filter(
            df_applications($deploy),
            static fn (array $row): bool => $row['application'] === SR_SMOKE_ROUTES[$app]['application']
                && ($region === null || strcasecmp((string)$row['region'], $region) === 0 || strcasecmp((string)$row['store'], $region) === 0)
        ));
        if ($endpoints === []) {
            return "the deploy file has no {$app} application" . ($region === null ? '' : ' in ' . $region);
        }
        usort($endpoints, 'sr_endpoint_order');
        $url = $endpoints[0]['url'] . SR_SMOKE_ROUTES[$app]['path'];
        $response = $request($url, null, null, ['timeout' => 30, 'insecure' => $insecure]);
        $rows[] = ['app' => $app, 'url' => $url, 'status' => (int)$response['status'], 'ok' => (int)$response['status'] === 200];
    }

    return $rows;
}

/**
 * @return list<string> files under $dir (relative to $root) whose name matches $name
 */
function sr_find_files(string $root, string $dir, string $name): array
{
    if (!is_dir($root . '/' . $dir)) {
        return [];
    }
    $found = [];
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/' . $dir, FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $file) {
        if (fnmatch($name, $file->getFilename())) {
            $found[] = substr($file->getPathname(), strlen($root) + 1);
        }
    }
    sort($found);

    return $found;
}

/**
 * The data import files of seeded accounts (data/import/common first), and the files skipped as
 * real data.
 *
 * @return array{0: list<string>, 1: list<string>}
 */
function sr_seed_files(string $root, string $name): array
{
    $files = [];
    $skipped = [];
    foreach (sr_find_files($root, 'data/import', $name) as $file) {
        if (preg_match('#(^|/)production(/|$)#', $file) || filesize($root . '/' . $file) > SR_MAX_SEED_FILE_BYTES) {
            $skipped[] = $file;
            continue;
        }
        $files[] = $file;
    }
    usort($files, static fn (string $a, string $b): int => [!str_starts_with($a, 'data/import/common/'), $a] <=> [!str_starts_with($b, 'data/import/common/'), $b]);

    return [$files, $skipped];
}

/**
 * The rows of a CSV, keyed by the header, with the physical line where each row starts (a quoted
 * field can hold line breaks).
 *
 * @return iterable<array{line: int, row: array<string, string>}>
 */
function sr_csv(string $path): iterable
{
    $handle = @fopen($path, 'r');
    if ($handle === false) {
        return;
    }
    $header = null;
    $next = 1;
    while (($fields = fgetcsv($handle, 0, ',', '"', '\\')) !== false) {
        $line = $next;
        $next += 1 + array_sum(array_map(static fn ($field): int => substr_count((string)$field, "\n"), $fields));
        if ($header === null) {
            $header = array_map(static fn ($h): string => strtolower(trim((string)$h, " \t\xEF\xBB\xBF")), $fields);
            continue;
        }
        if ($fields === [null]) {
            continue;
        }
        yield ['line' => $line, 'row' => array_combine($header, array_pad(array_slice($fields, 0, count($header)), count($header), ''))];
    }
    fclose($handle);
}

function sr_is_hash(string $password): bool
{
    return (bool)preg_match('/^\$(2[aby]|argon2i|argon2id)\$/', $password);
}

/**
 * A password entry: plain (usable), hash (verify a candidate), unreadable (not a literal) or none.
 * The value never leaves the script.
 *
 * @return array{kind: string, value: ?string, source: ?string}
 */
function sr_password(?string $value, ?string $source): array
{
    $value = $value === null ? '' : trim($value);
    if ($value === '') {
        return ['kind' => 'none', 'value' => null, 'source' => null];
    }

    return ['kind' => sr_is_hash($value) ? 'hash' : 'plain', 'value' => $value, 'source' => $source];
}

/**
 * The offsets of the `[` and the `]` of the innermost array literal around $offset, or null.
 *
 * @return array{0: int, 1: int}|null
 */
function sr_enclosing_array(string $code, int $offset): ?array
{
    $start = null;
    for ($i = $offset, $depth = 0; $i >= 0; $i--) {
        if ($code[$i] === ']') {
            $depth++;
        } elseif ($code[$i] === '[') {
            if ($depth === 0) {
                $start = $i;
                break;
            }
            $depth--;
        }
    }
    if ($start === null) {
        return null;
    }
    for ($i = $start + 1, $depth = 0, $n = strlen($code); $i < $n; $i++) {
        if ($code[$i] === '[') {
            $depth++;
        } elseif ($code[$i] === ']') {
            if ($depth === 0) {
                return [$start, $i];
            }
            $depth--;
        }
    }

    return null;
}

/**
 * The installer users of src/<Ns>/Zed/User/UserConfig.php, or of the vendor UserConfig.php when the
 * project has none: username, flags, password, lines; and the entries that cannot be read (a user
 * name that is not a literal string), as file:line.
 *
 * @return array{users: list<array{user: string, flags: array<string, mixed>, password: array, source: string}>, unreadable: list<string>}
 */
function sr_installer_users(string $root): array
{
    $files = glob($root . '/src/*/Zed/User/UserConfig.php') ?: [];
    if ($files === [] && is_file($root . '/' . SR_VENDOR_USER_CONFIG)) {
        $files = [$root . '/' . SR_VENDOR_USER_CONFIG];
    }
    $users = [];
    $unreadable = [];
    foreach ($files as $file) {
        $code = (string)file_get_contents($file);
        $relative = substr($file, strlen($root) + 1);
        $lineOf = static fn (int $offset): int => substr_count($code, "\n", 0, $offset) + 1;
        preg_match_all('/[\'"]username[\'"]\s*=>/', $code, $matches, PREG_OFFSET_CAPTURE);
        foreach ($matches[0] as [, $offset]) {
            $array = sr_enclosing_array($code, $offset);
            if ($array === null) {
                $unreadable[] = $relative . ':' . $lineOf($offset);
                continue;
            }
            $body = substr($code, $array[0] + 1, $array[1] - $array[0] - 1);
            preg_match_all('/[\'"](\w+)[\'"]\s*=>\s*/', $body, $keys, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
            $values = [];
            $lines = [];
            foreach ($keys as $key) {
                $name = $key[1][0];
                $lines[$name] = $lineOf($array[0] + 1 + $key[0][1]);
                $rest = substr($body, $key[0][1] + strlen($key[0][0]));
                if (!preg_match('/^(\'[^\'\\\\]*\'|"[^"\\\\$]*"|true|false|\d+)\s*(?:,|$|\/\/|#|\/\*)/i', $rest, $literal)) {
                    $values[$name] = null;
                    continue;
                }
                $raw = $literal[1];
                $values[$name] = match (true) {
                    $raw[0] === '\'' || $raw[0] === '"' => substr($raw, 1, -1),
                    strtolower($raw) === 'true' => true,
                    strtolower($raw) === 'false' => false,
                    default => (int)$raw,
                };
            }
            if (!is_string($values['username'] ?? null)) {
                $unreadable[] = $relative . ':' . $lineOf($offset);
                continue;
            }
            $passwordSource = isset($lines['password']) ? $relative . ':' . $lines['password'] : null;
            $password = array_key_exists('password', $values) && !is_string($values['password'])
                ? ['kind' => 'unreadable', 'value' => null, 'source' => $passwordSource]
                : sr_password($values['password'] ?? null, $passwordSource);
            $users[] = [
                'user' => $values['username'],
                'flags' => $values,
                'password' => $password,
                'source' => $relative . ':' . $lines['username'],
            ];
        }
    }

    return ['users' => $users, 'unreadable' => $unreadable];
}

/**
 * The accounts the repository seeds, every source of each (duplicates included).
 *
 * @return list<array{role: string, user: string, source: string, password: array{kind: string, value: ?string, source: ?string}}>
 */
function sr_accounts(string $root): array
{
    $accounts = [];
    $installer = [];
    foreach (sr_installer_users($root)['users'] as $user) {
        $installer[strtolower($user['user'])] = $user;
        $flags = $user['flags'];
        $role = match (true) {
            df_is_true($flags['isMerchantAgent'] ?? false) => 'merchant-agent',
            df_is_true($flags['isAgent'] ?? false) => 'backoffice-user, agent',
            default => 'backoffice-user',
        };
        $accounts[] = ['role' => $role, 'user' => $user['user'], 'source' => $user['source'], 'password' => $user['password']];
    }
    [$merchantFiles] = sr_seed_files($root, 'merchant_user.csv');
    foreach ($merchantFiles as $file) {
        foreach (sr_csv($root . '/' . $file) as ['line' => $line, 'row' => $row]) {
            $user = trim($row['username'] ?? '');
            if ($user === '') {
                continue;
            }
            $password = sr_password($row['password'] ?? null, $file . ':' . $line);
            if ($password['kind'] !== 'plain' && isset($installer[strtolower($user)]) && $installer[strtolower($user)]['password']['kind'] === 'plain') {
                $password = $installer[strtolower($user)]['password'];
            }
            $reference = trim($row['merchant_reference'] ?? '');
            $accounts[] = ['role' => 'merchant-user' . ($reference !== '' ? ' (' . $reference . ')' : ''), 'user' => $user, 'source' => $file . ':' . $line, 'password' => $password];
        }
    }
    [$customerFiles] = sr_seed_files($root, 'customer.csv');
    foreach ($customerFiles as $file) {
        foreach (sr_csv($root . '/' . $file) as ['line' => $line, 'row' => $row]) {
            $email = trim($row['email'] ?? '');
            if ($email !== '') {
                $accounts[] = ['role' => 'customer', 'user' => $email, 'source' => $file . ':' . $line, 'password' => sr_password($row['password'] ?? null, $file . ':' . $line)];
            }
        }
    }

    return $accounts;
}

/**
 * Plain passwords the project's files hold: the accounts' plain passwords and the E2E fixtures'
 * `password` / `defaultPassword` values, each with its source.
 *
 * @return array<string, string> password => source
 */
function sr_password_candidates(string $root, array $accounts): array
{
    $candidates = [];
    foreach ($accounts as $account) {
        if ($account['password']['kind'] === 'plain') {
            $candidates[$account['password']['value']] ??= (string)$account['password']['source'];
        }
    }
    foreach (sr_find_files($root, 'tests', '*.json') as $file) {
        if (!str_contains($file, '/fixtures/')) {
            continue;
        }
        $code = (string)file_get_contents($root . '/' . $file);
        if (preg_match_all('/"(?:defaultPassword|password)"\s*:\s*"([^"]+)"/', $code, $m, PREG_OFFSET_CAPTURE)) {
            foreach ($m[1] as [$value, $offset]) {
                $candidates[$value] ??= $file . ':' . (substr_count($code, "\n", 0, $offset) + 1);
            }
        }
    }

    return $candidates;
}

function sr_print_env(array $deploy, string $deployFile, ?string $app, ?string $region): int
{
    $rows = df_applications($deploy);
    $matches = static fn (array $row): bool => ($app === null || strcasecmp($row['application'], $app) === 0 || strcasecmp((string)$row['entryPoint'], $app) === 0
            || ($app === 'backend-api' && $row['entryPoint'] === 'BackendApi'))
        && ($region === null || strcasecmp((string)$row['region'], $region) === 0 || strcasecmp((string)$row['store'], $region) === 0);
    $selected = array_values(array_filter($rows, $matches));
    if ($selected === []) {
        fwrite(STDERR, sprintf(
            "%s has no application %s%s. Applications: %s\n",
            $deployFile,
            $app ?? '(any)',
            $region === null ? '' : ' in ' . $region,
            implode(', ', array_unique(array_map(static fn (array $r): string => $r['application'] . ($r['entryPoint'] !== null ? ' (' . $r['entryPoint'] . ')' : '') . ' ' . ($r['store'] ?? $r['region']), $rows)))
        ));

        return 2;
    }
    printf(
        "%s: namespace %s, %s (docker.ssl.enabled: %s), dynamic store mode %s\n",
        $deployFile,
        $deploy['namespace'] ?? '(none)',
        df_scheme($deploy),
        df_scheme($deploy) === 'https' ? 'true' : 'not true',
        df_dynamic_store($deploy) ? 'on' : 'off'
    );
    foreach ($selected as $row) {
        printf(
            "%-33s %-6s %-48s cookie %-34s container %s%s\n",
            $row['application'] . ($row['entryPoint'] !== null ? ' (' . $row['entryPoint'] . ')' : ''),
            $row['store'] ?? $row['region'] ?? '-',
            $row['url'],
            $row['cookie'] ?? '-',
            $row['container'],
            $row['primal'] ? '  primal' : ''
        );
    }
    if ($app === null) {
        echo "Services:\n";
        foreach (df_services($deploy) as $service) {
            printf("%-16s %-16s container %-40s %s\n", $service['name'], $service['engine'] ?? '-', $service['container'], implode(', ', $service['endpoints']) ?: '-');
        }
    }

    return 0;
}

/**
 * Where the password of an account is, relative to the file of the account.
 */
function sr_password_text(array $password, string $file): string
{
    $source = (string)$password['source'];
    $where = str_starts_with($source, $file . ':') ? 'line ' . substr($source, strlen($file) + 1) : $source;

    return match ($password['kind']) {
        'plain' => 'password ' . ($where === $source ? 'in ' : '') . $where,
        'hash' => 'password hash only (' . $where . ')',
        'unreadable' => 'password not a literal (' . $where . ')',
        default => 'no password in the repository',
    };
}

function sr_print_accounts(string $root, array $accounts, ?string $role, ?string $user, int $limit): int
{
    $limit = $limit === 0 || $limit > SR_MAX_LINES ? SR_MAX_LINES : $limit;
    $skipped = array_merge(sr_seed_files($root, 'merchant_user.csv')[1], sr_seed_files($root, 'customer.csv')[1]);
    $unique = [];
    foreach ($accounts as $account) {
        if (($role !== null && !str_contains($account['role'], $role)) || ($user !== null && stripos($account['user'], $user) === false)) {
            continue;
        }
        $group = (string)preg_replace('/ \(.*\)$/', '', $account['role']);
        $key = $group . '|' . strtolower($account['user']);
        if (isset($unique[$key])) {
            $unique[$key]['others']++;
            continue;
        }
        $unique[$key] = $account + ['group' => $group, 'others' => 0];
    }
    $byRole = [];
    foreach ($unique as $account) {
        $byRole[$account['group']][] = $account;
    }
    foreach (sr_installer_users($root)['unreadable'] as $entry) {
        printf("Could not read the entry at %s: the user name is not a literal string.\n", $entry);
    }
    if ($byRole === []) {
        fwrite(STDERR, match (true) {
            $role === null && $user === null => "No seeded accounts found (UserConfig.php, merchant_user.csv, customer.csv).\n",
            default => sprintf("No seeded account%s%s.\n", $role !== null ? ' has the role ' . $role : '', $user !== null ? ($role !== null ? ' and' : '') . ' matches ' . $user : ''),
        });

        return 2;
    }
    foreach ($byRole as $name => $list) {
        printf("%s (%d):\n", $name, count($list));
        $file = null;
        foreach (array_slice($list, 0, $limit) as $account) {
            [$accountFile, $line] = explode(':', $account['source'], 2) + [1 => ''];
            if ($accountFile !== $file) {
                printf("  %s\n", $accountFile);
                $file = $accountFile;
            }
            $reference = preg_match('/ (\(.*\))$/', $account['role'], $m) ? ' ' . $m[1] : '';
            $roleNote = $account['role'] !== $name && $reference === '' ? ' ' . $account['role'] : '';
            printf(
                "    %s%s%s line %s; %s%s\n",
                $account['user'],
                $reference,
                $roleNote,
                $line,
                sr_password_text($account['password'], $accountFile),
                $account['others'] > 0 ? sprintf('; also in %d other row(s)', $account['others']) : ''
            );
        }
        if (count($list) > $limit) {
            printf("  (%d more: filter with --user <text>%s)\n", count($list) - $limit, $limit < SR_MAX_LINES ? ', or --limit up to ' . SR_MAX_LINES : '');
        }
    }
    foreach ($skipped as $skippedFile) {
        printf("Skipped %s: real data, not seeded accounts (a production folder, or over %d MB).\n", $skippedFile, SR_MAX_SEED_FILE_BYTES / 1024 / 1024);
    }

    return 0;
}

/**
 * The password to log in with, and where it comes from; null with the reason when there is none.
 *
 * @return array{0: ?string, 1: string}
 */
function sr_login_password(string $root, string $user): array
{
    $fromEnv = getenv(SR_PASSWORD_ENV);
    if (is_string($fromEnv) && $fromEnv !== '') {
        return [$fromEnv, 'the environment variable ' . SR_PASSWORD_ENV];
    }
    $accounts = sr_accounts($root);
    $own = array_values(array_filter($accounts, static fn (array $a): bool => strcasecmp($a['user'], $user) === 0));
    foreach ($own as $account) {
        if ($account['password']['kind'] === 'plain') {
            return [$account['password']['value'], (string)$account['password']['source']];
        }
    }
    foreach ($own as $account) {
        if ($account['password']['kind'] === 'hash') {
            foreach (sr_password_candidates($root, $accounts) as $candidate => $source) {
                if (password_verify($candidate, (string)$account['password']['value'])) {
                    return [$candidate, $source . ' (verified against the hash in ' . $account['password']['source'] . ')'];
                }
            }

            return [null, sprintf('no password in the project\'s files verifies against the hash in %s; set %s', $account['password']['source'], SR_PASSWORD_ENV)];
        }
    }

    return [null, $own === []
        ? sprintf('%s is not a seeded account; set %s', $user, SR_PASSWORD_ENV)
        : sprintf('no password for %s in the repository; set %s', $user, SR_PASSWORD_ENV)];
}

/**
 * One HTTP request that does not follow redirects; cookies stay in the handle and go to the cookie
 * jar. A POST sends $body with $contentType, and $settings['referer'] as the Referer header when it is set.
 *
 * @return array{status: int, url: string, location: ?string, body: string, error: ?string}
 */
function sr_request(string $url, ?string $body, ?string $contentType, array $settings): array
{
    $headers = $contentType !== null ? ['Content-Type: ' . $contentType, 'Accept: application/json'] : [];
    if (isset($settings['referer'])) {
        $headers[] = 'Referer: ' . $settings['referer'];
    }
    static $handles = [];
    $key = (string)($settings['cookieJar'] ?? '');
    if (!isset($handles[$key])) {
        $handles[$key] = curl_init();
        if ($key !== '') {
            curl_setopt($handles[$key], CURLOPT_COOKIEFILE, $key);
            curl_setopt($handles[$key], CURLOPT_COOKIEJAR, $key);
        }
    }
    $handle = $handles[$key];
    curl_setopt_array($handle, [
        CURLOPT_URL => $url,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_TIMEOUT => $settings['timeout'],
        CURLOPT_SSL_VERIFYPEER => !$settings['insecure'],
        CURLOPT_SSL_VERIFYHOST => $settings['insecure'] ? 0 : 2,
        CURLOPT_USERAGENT => 'spryker-runtime-login',
        CURLOPT_HTTPHEADER => $headers,
    ]);
    if ($body !== null) {
        curl_setopt($handle, CURLOPT_POST, true);
        curl_setopt($handle, CURLOPT_POSTFIELDS, $body);
    } else {
        curl_setopt($handle, CURLOPT_HTTPGET, true);
    }
    $response = curl_exec($handle);
    $status = (int)curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
    $location = curl_getinfo($handle, CURLINFO_REDIRECT_URL);
    if ($key !== '') {
        curl_setopt($handle, CURLOPT_COOKIELIST, 'FLUSH');
    }

    return [
        'status' => $status,
        'url' => $url,
        'location' => $status >= 300 && $status < 400 && is_string($location) && $location !== '' ? $location : null,
        'body' => is_string($response) ? $response : '',
        'error' => $response === false ? curl_error($handle) : null,
    ];
}

/**
 * The login form of the Merchant Portal, in the shape of bo_parse_login_form(), or null. The server
 * renders it as web components with the action and the field names of a form (web-mp-form,
 * web-spy-input, web-spy-input-password, a hidden input for the CSRF token); there is no <form>
 * element before the JavaScript runs.
 *
 * @return array{action: string, fields: array<string, string>, userField: ?string, passwordField: ?string, csrfField: ?string}|null
 */
function sr_parse_component_form(string $html, string $pageUrl): ?array
{
    $endsWith = static fn (string $suffix): string => sprintf('substring(local-name(), string-length(local-name()) - %d) = "%s"', strlen($suffix) - 1, $suffix);
    $xpath = bo_dom($html);
    $form = $xpath?->query(sprintf('//*[%s][.//*[%s]]', $endsWith('-form'), $endsWith('-input-password')))->item(0);
    if (!$form instanceof DOMElement) {
        return null;
    }
    $fields = [];
    $userField = null;
    $passwordField = null;
    $csrfField = null;
    foreach ($xpath->query('.//*[@name]', $form) as $element) {
        if (!$element instanceof DOMElement) {
            continue;
        }
        $tag = strtolower($element->localName);
        $name = $element->getAttribute('name');
        $type = strtolower($element->getAttribute('type') ?: 'text');
        if (str_ends_with($tag, '-input-password')) {
            $fields[$name] = '';
            $passwordField ??= $name;
        } elseif (str_ends_with($tag, '-input') && in_array($type, ['text', 'email'], true)) {
            $fields[$name] = $element->getAttribute('value');
            $userField ??= $name;
        } elseif ($tag === 'input' && $type === 'hidden') {
            $fields[$name] = $element->getAttribute('value');
            if (preg_match('/token|csrf/i', $name)) {
                $csrfField ??= $name;
            }
        }
    }
    $action = $form->getAttribute('action');

    return [
        'action' => $action === '' ? $pageUrl : (bo_resolve_url($action, $pageUrl) ?? $pageUrl),
        'fields' => $fields,
        'userField' => $userField,
        'passwordField' => $passwordField,
        'csrfField' => $csrfField,
    ];
}

/**
 * The Merchant Portal answers the login POST with HTTP 200 and a JSON redirect action
 * ({"actions":[{"type":"redirect","url":"/dashboard-merchant-portal-gui/dashboard"}]}), a login page
 * URL when the login fails. That answer as a redirect for sr_follow(); any other answer unchanged.
 */
function sr_json_redirect(array $response): array
{
    if ($response['status'] !== 200 || $response['location'] !== null || $response['error'] !== null) {
        return $response;
    }
    foreach ((array)(json_decode($response['body'], true)['actions'] ?? []) as $action) {
        if (is_array($action) && ($action['type'] ?? null) === 'redirect' && is_string($action['url'] ?? null)) {
            $target = bo_resolve_url($action['url'], $response['url']);

            return $target === null ? $response : ['location' => $target] + $response;
        }
    }

    return $response;
}

/**
 * Follows the redirects of $response as GET requests, at most SR_MAX_REDIRECTS, and only to hosts
 * the deploy file names. 'refused' holds the first URL on another host; the script does not request it.
 *
 * @return array{response: array, refused: ?string, tooMany: bool}
 */
function sr_follow(array $deploy, array $response, array $settings): array
{
    for ($hops = 0; $response['location'] !== null && $response['error'] === null; $hops++) {
        if (!sr_host_allowed($deploy, $response['location'])) {
            return ['response' => $response, 'refused' => $response['location'], 'tooMany' => false];
        }
        if ($hops >= SR_MAX_REDIRECTS) {
            return ['response' => $response, 'refused' => null, 'tooMany' => true];
        }
        $response = sr_request($response['location'], null, null, $settings);
    }

    return ['response' => $response, 'refused' => null, 'tooMany' => false];
}

/**
 * Are the host and the port of $url the host and the port of an application endpoint of the deploy file?
 */
function sr_host_allowed(array $deploy, string $url): bool
{
    $host = strtolower((string)parse_url($url, PHP_URL_HOST));
    if ($host === '') {
        return false;
    }
    $port = parse_url($url, PHP_URL_PORT) ?? (strtolower((string)parse_url($url, PHP_URL_SCHEME)) === 'https' ? 443 : 80);
    foreach (df_applications($deploy) as $row) {
        if (strtolower((string)$row['host']) === $host && $row['port'] === $port) {
            return true;
        }
    }

    return false;
}

function sr_host_of(string $url): string
{
    $host = (string)parse_url($url, PHP_URL_HOST);
    $port = parse_url($url, PHP_URL_PORT);

    return $host === '' ? '(no host)' : $host . ($port !== null ? ':' . $port : '');
}

/**
 * The absolute path of the session or token file of `login <app> <user>`. It writes nothing.
 */
function sr_session_file(string $root, string $app, string $user, string $extension): string
{
    return $root . '/' . sr_session_path($app, $user, $extension);
}

/**
 * Why $file under .ai-dev/runtime must not be written, or null. The rule of
 * spryker_upgrade_outside_root(): the file is not a symlink, and the file and every folder on the
 * way, with symlinks resolved, stay inside the project root. The same rule for the .gitignore of
 * .ai-dev/runtime.
 */
function sr_state_refusal(string $root, string $file): ?string
{
    return spryker_upgrade_outside_root($root, $root . '/' . SR_STATE . '/.gitignore')
        ?? spryker_upgrade_outside_root($root, $file);
}

/**
 * Writes $contents to $file under .ai-dev/runtime, readable by the owner only, and the .gitignore
 * that keeps .ai-dev/runtime out of git. The only writer of files under .ai-dev/runtime: it applies
 * sr_state_refusal(), writes a temporary file in the same folder, then renames it to the file.
 *
 * @return string|null why nothing was written, or null
 */
function sr_write(string $root, string $file, string $contents): ?string
{
    $refusal = sr_state_refusal($root, $file);
    if ($refusal !== null) {
        return $refusal . ': refused; nothing written';
    }
    $gitignore = $root . '/' . SR_STATE . '/.gitignore';
    $writes = is_file($gitignore) || $file === $gitignore ? [$file => $contents] : [$gitignore => "*\n", $file => $contents];
    foreach ($writes as $path => $text) {
        $dir = dirname($path);
        if (!is_dir($dir) && !@mkdir($dir, 0700, true)) {
            return "cannot create {$dir}";
        }
        $temp = @tempnam($dir, '.write-');
        if ($temp === false || realpath(dirname($temp)) !== realpath($dir) || file_put_contents($temp, $text) === false || !chmod($temp, 0600) || !rename($temp, $path)) {
            is_string($temp) && @unlink($temp);

            return "cannot write {$path}";
        }
    }

    return null;
}

/**
 * Why login, fetch and smoke must not send requests to the hosts of the deploy file, or null: a host
 * that is not local, without --allow-remote.
 */
function sr_remote_refusal(array $deploy, string $deployFile, bool $allowRemote): ?string
{
    $remote = $allowRemote ? [] : df_remote_hosts($deploy);

    return $remote === [] ? null : sprintf(
        '%s names hosts that are not local: %s. Nothing was requested. Give --allow-remote to send requests to them',
        $deployFile,
        implode(', ', $remote)
    );
}

/**
 * The session or token file of `login <app> <user>`, relative to the project root.
 */
function sr_session_path(string $app, string $user, string $extension): string
{
    return SR_STATE . '/sessions/' . $app . '-' . trim((string)preg_replace('/[^a-z0-9]+/', '-', strtolower($user)), '-') . '.' . $extension;
}

/**
 * Is $path a path on the endpoint host? It goes after the endpoint URL: one leading slash keeps the
 * host of the endpoint.
 */
function sr_is_host_path(string $path): bool
{
    return preg_match('#^/(?![/\\\\])[^\x00-\x20\x7f\\\\]*$#', $path) === 1;
}

/**
 * The endpoint of $application (in the order of sr_endpoint_order), or why there is none.
 *
 * @return array<string, mixed>|string
 */
function sr_endpoint(array $deploy, string $deployFile, string $application, ?string $region, ?string $host): array|string
{
    $endpoints = array_values(array_filter(
        df_applications($deploy),
        static fn (array $row): bool => $row['application'] === $application
            && ($region === null || strcasecmp((string)$row['region'], $region) === 0 || strcasecmp((string)$row['store'], $region) === 0)
    ));
    if ($host !== null) {
        $endpoints = array_values(array_filter($endpoints, static fn (array $row): bool => strcasecmp($row['host'], $host) === 0 || strcasecmp($row['host'] . ':' . $row['port'], $host) === 0));
        if ($endpoints === []) {
            return sprintf('%s is not a %s host of %s: this script sends requests only to hosts the deploy file names', $host, $application, $deployFile);
        }
    }
    if ($endpoints === []) {
        return sprintf('%s has no %s application%s', $deployFile, $application, $region === null ? '' : ' in ' . $region);
    }
    usort($endpoints, 'sr_endpoint_order');

    return $endpoints[0];
}

/**
 * The order of the endpoints of one application: a primal endpoint first, then an endpoint without
 * an entry point. An endpoint with its own `entry-point` (for example a Yves `Configurator`) is not
 * the shop.
 */
function sr_endpoint_order(array $a, array $b): int
{
    return [$b['primal'], $a['entryPoint'] !== null] <=> [$a['primal'], $b['entryPoint'] !== null];
}

/**
 * One GET of $path with the cookie jar that `login <app> <user>` wrote. Read-only: no form, no POST;
 * redirects are followed as GET requests to hosts of the deploy file only.
 */
function sr_fetch(string $root, array $deploy, string $deployFile, string $app, string $user, string $path, ?string $find, ?string $region, ?string $host, bool $insecure, bool $allowRemote = false): int
{
    $login = SR_LOGINS[$app];
    if (!sr_is_host_path($path)) {
        fwrite(STDERR, sprintf("%s is not a path on the host: give an absolute path that starts with one /, without a host, a scheme or a space.\n", $path));

        return 2;
    }
    $remote = sr_remote_refusal($deploy, $deployFile, $allowRemote);
    if ($remote !== null) {
        fwrite(STDERR, $remote . ".\n");

        return 2;
    }
    $endpoint = sr_endpoint($deploy, $deployFile, $login['application'], $region, $host);
    if (is_string($endpoint)) {
        fwrite(STDERR, $endpoint . ".\n");

        return 2;
    }
    $relogin = sprintf('php <runtime>/scripts/runtime.php login %s %s', $app, $user);
    $jar = sr_session_path($app, $user, 'cookies');
    if (!is_file($root . '/' . $jar)) {
        fwrite(STDERR, sprintf("%s %s: no session file %s: log in first with %s.\n", $app, $user, $jar, $relogin));

        return 2;
    }
    // curl writes the cookie jar back: the rule of sr_write() applies to it.
    $unsafe = sr_state_refusal($root, $root . '/' . $jar);
    if ($unsafe !== null) {
        fwrite(STDERR, $unsafe . ": refused; nothing requested.\n");

        return 2;
    }
    $url = $endpoint['url'] . $path;
    if (!sr_host_allowed($deploy, $url)) {
        fwrite(STDERR, sprintf("%s is on %s, a host that %s does not name. Nothing was requested.\n", $path, sr_host_of($url), $deployFile));

        return 2;
    }
    $settings = ['timeout' => 30, 'insecure' => $insecure, 'cookieJar' => $root . '/' . $jar];
    $result = sr_follow($deploy, sr_request($url, null, null, $settings), $settings);
    $final = $result['response'];
    $label = sprintf('%s %s GET %s', $app, $user, $url);
    if ($result['refused'] !== null) {
        printf("%s: redirects to %s, a host that %s does not name. The script did not follow it.\n", $label, sr_host_of($result['refused']), $deployFile);

        return 2;
    }
    if ($final['error'] !== null || $result['tooMany']) {
        printf("%s: no answer: %s\n", $label, $final['error'] !== null ? 'the host did not answer (' . $final['error'] . ')' : sprintf('more than %d redirects', SR_MAX_REDIRECTS));

        return 3;
    }
    $landed = (string)(parse_url($final['url'], PHP_URL_PATH) ?: '/');
    if (bo_is_login_url($final['url'], $login['path']) && !bo_is_login_url($url, $login['path'])) {
        printf("%s: landed on the login page %s (HTTP %d): the session is not valid. Log in again with %s.\n", $label, $landed, $final['status'], $relogin);

        return 1;
    }
    $title = preg_match('#<title[^>]*>(.*?)</title>#is', $final['body'], $m) ? trim((string)preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($m[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8'))) : '';
    $count = $find === null ? null : substr_count($final['body'], $find);
    printf(
        "%s: HTTP %d on %s, title \"%s\"%s\n",
        $label,
        $final['status'],
        $landed,
        mb_substr($title, 0, 120),
        $find === null ? '' : ($count > 0 ? sprintf('; "%s" found %d time(s)', $find, $count) : sprintf('; "%s" not found', $find))
    );

    return $final['status'] === 200 && $count !== 0 ? 0 : 1;
}

function sr_login(string $root, array $deploy, string $deployFile, string $app, string $user, ?string $region, ?string $host, ?string $path, bool $insecure, bool $allowRemote = false): int
{
    $login = SR_LOGINS[$app];
    if ($path !== null && !sr_is_host_path($path)) {
        fwrite(STDERR, sprintf("--path %s is not a path on the host: give an absolute path that starts with one /, without a host, a scheme or a space.\n", $path));

        return 2;
    }
    $remote = sr_remote_refusal($deploy, $deployFile, $allowRemote);
    if ($remote !== null) {
        fwrite(STDERR, $remote . ".\n");

        return 2;
    }
    $endpoint = sr_endpoint($deploy, $deployFile, $login['application'], $region, $host);
    if (is_string($endpoint)) {
        fwrite(STDERR, $endpoint . ".\n");

        return 2;
    }
    // The session or token file: refused before any request, so the password is not sent for nothing.
    $file = sr_session_file($root, $app, $user, $login['kind'] === 'session' ? 'cookies' : 'token');
    $unsafe = sr_state_refusal($root, $file);
    if ($unsafe !== null) {
        fwrite(STDERR, $unsafe . ": refused; nothing written, nothing requested.\n");

        return 2;
    }
    [$password, $passwordSource] = sr_login_password($root, $user);
    if ($password === null) {
        fwrite(STDERR, "$app $user: not logged in: $passwordSource.\n");

        return 2;
    }
    $label = sprintf('%s %s at %s', $app, $user, $endpoint['url']);
    $settings = ['timeout' => 30, 'insecure' => $insecure];
    $loginPath = $path ?? $login['path'];
    $loginUrl = $endpoint['url'] . $loginPath;
    if (!sr_host_allowed($deploy, $loginUrl)) {
        printf("%s: no login: %s is on %s, a host that %s does not name. The password was not sent.\n", $label, $loginPath, sr_host_of($loginUrl), $deployFile);

        return 2;
    }

    if ($login['kind'] === 'session') {
        $jar = $file;
        $written = sr_write($root, $jar, '');
        if ($written !== null) {
            fwrite(STDERR, $written . ".\n");

            return 2;
        }
        $settings['cookieJar'] = $jar;
        $page = sr_follow($deploy, sr_request($loginUrl, null, null, $settings), $settings);
        $loginPage = $page['response'];
        if ($page['refused'] !== null) {
            printf("%s: no login: the login page is on %s, a host that %s does not name. The password was not sent.\n", $label, sr_host_of($page['refused']), $deployFile);

            return 2;
        }
        $form = $loginPage['error'] === null && !$page['tooMany']
            ? bo_parse_login_form($loginPage['body'], $loginPage['url']) ?? sr_parse_component_form($loginPage['body'], $loginPage['url'])
            : null;
        if ($form === null || $form['userField'] === null || $form['passwordField'] === null) {
            printf("%s: no login: %s\n", $label, match (true) {
                $loginPage['error'] !== null => 'the host did not answer (' . $loginPage['error'] . ')',
                $page['tooMany'] => sprintf('more than %d redirects from %s', SR_MAX_REDIRECTS, $loginPath),
                default => sprintf('no login form at %s (HTTP %d)', $loginPath, $loginPage['status']),
            });

            return 3;
        }
        if (!sr_host_allowed($deploy, $form['action'])) {
            printf("%s: no login: the login form action is on %s, a host that %s does not name. The password was not sent.\n", $label, sr_host_of($form['action']), $deployFile);

            return 2;
        }
        $formPath = (string)(parse_url($loginPage['url'], PHP_URL_PATH) ?: $loginPath);
        $fields = $form['fields'];
        $fields[$form['userField']] = $user;
        $fields[$form['passwordField']] = $password;
        // The POST is not redirected: a redirect is followed below as a GET, without the form. The
        // Referer is the login page, as a browser sends it: without it the Yves login answers HTTP 500
        // (its success handler redirects to the route name "home", which the redirect validator refuses).
        $answer = sr_request($form['action'], http_build_query($fields), 'application/x-www-form-urlencoded', $settings + ['referer' => $loginPage['url']]);
        $after = sr_follow($deploy, sr_json_redirect($answer), $settings);
        $final = $after['response'];
        if ($after['refused'] !== null) {
            printf("%s: not logged in: the login answer redirects to %s, a host that %s does not name. The script did not follow it.\n", $label, sr_host_of($after['refused']), $deployFile);

            return 2;
        }
        $landed = (string)(parse_url($final['url'], PHP_URL_PATH) ?: '/');
        if ($final['error'] !== null || $after['tooMany']) {
            printf("%s: no login: %s\n", $label, $final['error'] !== null ? 'the host did not answer (' . $final['error'] . ')' : sprintf('more than %d redirects after the login form', SR_MAX_REDIRECTS));

            return 3;
        }
        if (bo_is_login_url($final['url'], $formPath)) {
            printf("%s: login failed (HTTP %d, landed on %s) with the password from %s. A failed login is a credentials question: see the skill's rule.\n", $label, $final['status'], $landed, $passwordSource);

            return 1;
        }
        if ($final['status'] >= 400) {
            printf("%s: no login: the login page answered HTTP %d (on %s).\n", $label, $final['status'], $landed);

            return 3;
        }
        if ($final['url'] === $form['action']) {
            printf("%s: no login: the login answer has no redirect (HTTP %d on %s): a second factor or another step that this script cannot do.\n", $label, $final['status'], $landed);

            return 3;
        }
        if (!sr_host_allowed($deploy, $final['url'])) {
            printf("%s: not logged in: the login ended on %s, a host that %s does not name.\n", $label, sr_host_of($final['url']), $deployFile);

            return 2;
        }
        printf("%s: logged in (HTTP %d, landed on %s), password from %s; cookie jar %s, session cookie %s\n", $label, $final['status'], $landed, $passwordSource, substr($jar, strlen($root) + 1), $endpoint['cookie'] ?? '-');

        return 0;
    }

    $response = $login['kind'] === 'json-token'
        ? sr_request($loginUrl, (string)json_encode(['data' => ['type' => 'access-tokens', 'attributes' => ['username' => $user, 'password' => $password]]]), 'application/vnd.api+json', $settings)
        : sr_request($loginUrl, http_build_query(['grant_type' => 'password', 'username' => $user, 'password' => $password]), 'application/x-www-form-urlencoded', $settings);
    if ($response['error'] !== null) {
        printf("%s: no token: the host did not answer (%s)\n", $label, $response['error']);

        return 3;
    }
    $json = json_decode($response['body'], true);
    $token = $login['kind'] === 'json-token' ? ($json['data']['attributes']['accessToken'] ?? null) : ($json['access_token'] ?? null);
    $expires = $login['kind'] === 'json-token' ? ($json['data']['attributes']['expiresIn'] ?? null) : ($json['expires_in'] ?? null);
    if ($response['status'] >= 300 && !in_array($response['status'], [400, 401, 403], true)) {
        printf("%s: no token: the login page answered HTTP %d (%s).\n", $label, $response['status'], $loginPath);

        return 3;
    }
    if (!is_string($token) || $token === '' || $response['status'] >= 400) {
        printf("%s: login failed (HTTP %d, no token in the response) with the password from %s. A failed login is a credentials question: see the skill's rule.\n", $label, $response['status'], $passwordSource);

        return 1;
    }
    $written = sr_write($root, $file, $token);
    if ($written !== null) {
        printf("%s: got a token, not written: %s.\n", $label, $written);

        return 2;
    }
    printf("%s: token from %s (HTTP %d%s), password from %s; token file %s — send it as: -H \"Authorization: Bearer \$(cat %s)\"\n", $label, $loginPath, $response['status'], $expires !== null ? ', expires in ' . $expires . ' s' : '', $passwordSource, substr($file, strlen($root) + 1), substr($file, strlen($root) + 1));

    return 0;
}

function sr_main(array $argv): int
{
    $mode = $argv[1] ?? '';
    if (array_intersect(array_slice($argv, 1), ['--help', '-h', 'help']) !== []) {
        echo SR_HELP;

        return 0;
    }
    $positional = [];
    $options = ['deploy-file' => 'deploy.dev.yml'];
    $args = array_slice($argv, 2);
    for ($i = 0; $i < count($args); $i++) {
        if ($args[$i] === '--insecure' || $args[$i] === '--allow-remote') {
            $options[substr($args[$i], 2)] = true;
            continue;
        }
        if (str_starts_with($args[$i], '--')) {
            $name = substr($args[$i], 2);
            if (!in_array($name, ['deploy-file', 'app', 'region', 'role', 'user', 'limit', 'host', 'path', 'as', 'find'], true) || !isset($args[$i + 1])) {
                fwrite(STDERR, "Unknown option or missing value: {$args[$i]}\n");

                return 2;
            }
            $options[$name] = $args[++$i];
            continue;
        }
        $positional[] = $args[$i];
    }
    $root = (string)realpath((string)getcwd());

    if ($mode === 'accounts') {
        if (isset($options['limit']) && !ctype_digit($options['limit'])) {
            fwrite(STDERR, "--limit takes a number\n");

            return 2;
        }

        return sr_print_accounts($root, sr_accounts($root), $options['role'] ?? null, $options['user'] ?? null, (int)($options['limit'] ?? SR_DEFAULT_LIMIT));
    }
    $sessionApps = implode('|', array_keys(array_filter(SR_LOGINS, static fn (array $l): bool => $l['kind'] === 'session')));
    $fetchUsage = "php runtime.php fetch <{$sessionApps}> <path> --as <user> [--find <text>] [--deploy-file <file>] [--region <region>] [--host <host>] [--insecure] [--allow-remote]\n";
    if (!in_array($mode, ['env', 'login', 'fetch', 'smoke'], true)) {
        fwrite(STDERR, "Usage: php runtime.php env [--deploy-file <file>] [--app <application>] [--region <region>]\n"
            . "       php runtime.php accounts [--role <role>] [--user <text>] [--limit N]\n"
            . "       php runtime.php login <" . implode('|', array_keys(SR_LOGINS)) . "> <user> [--deploy-file <file>] [--region <region>] [--host <host>] [--path <login or token path>] [--insecure] [--allow-remote]\n"
            . '       ' . $fetchUsage
            . "       php runtime.php smoke [--app backoffice,backend-gateway] [--region <region>] [--deploy-file <file>] [--insecure] [--allow-remote]\n"
            . "       php runtime.php --help\n");

        return 2;
    }
    if ($mode === 'smoke' && !is_file($root . '/composer.json')) {
        fwrite(STDERR, "No composer.json in {$root}: run from the project root.\n");

        return 2;
    }
    $deploy = df_load($root, $options['deploy-file']);
    if ($deploy === null) {
        fwrite(STDERR, "No deploy file {$options['deploy-file']} in the project root: name the active one with --deploy-file.\n");

        return 2;
    }
    if (is_string($deploy)) {
        fwrite(STDERR, $deploy . ".\n");

        return 2;
    }
    if ($mode === 'smoke') {
        $rows = sr_smoke($deploy, array_filter(explode(',', $options['app'] ?? 'backoffice,backend-gateway')), $options['region'] ?? null, isset($options['insecure']), null, $options['deploy-file'], isset($options['allow-remote']));
        if (is_string($rows)) {
            fwrite(STDERR, $rows . ".\n");

            return 2;
        }
        $failed = array_filter($rows, static fn (array $r): bool => !$r['ok']);
        foreach ($rows as $row) {
            printf("%s %s: %s\n", $row['ok'] ? 'ok  ' : 'FAIL', $row['url'], $row['status'] === 0 ? 'no answer' : 'HTTP ' . $row['status']);
        }
        $written = sr_write($root, $root . '/' . SR_STATE . '/smoke.json', json_encode(['createdAt' => date('c'), 'rows' => $rows], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
        if ($written !== null) {
            fwrite(STDERR, $written . ".\n");

            return 2;
        }
        echo $failed === [] ? "Smoke: every application answers 200.\n" : sprintf("Smoke: %d application(s) do not answer 200: check the last DependencyProvider or ApplicationServices.php edit. Detail: %s/smoke.json\n", count($failed), SR_STATE);

        return $failed === [] ? 0 : 1;
    }
    if ($mode === 'env') {
        return sr_print_env($deploy, $options['deploy-file'], $options['app'] ?? null, $options['region'] ?? null);
    }
    if ($mode === 'fetch') {
        if (count($positional) !== 2 || !isset($options['as']) || (SR_LOGINS[$positional[0]]['kind'] ?? null) !== 'session') {
            fwrite(STDERR, 'Usage: ' . $fetchUsage . "A token application (glue, glue-storefront, glue-backend): send the token file of login with curl.\n");

            return 2;
        }

        return sr_fetch($root, $deploy, $options['deploy-file'], $positional[0], $options['as'], $positional[1], $options['find'] ?? null, $options['region'] ?? null, $options['host'] ?? null, isset($options['insecure']), isset($options['allow-remote']));
    }
    if (count($positional) !== 2 || !isset(SR_LOGINS[$positional[0]])) {
        fwrite(STDERR, 'Usage: php runtime.php login <' . implode('|', array_keys(SR_LOGINS)) . "> <user> [--region <region>] [--host <host>] [--path <login or token path>] [--insecure] [--allow-remote]\n");

        return 2;
    }

    return sr_login($root, $deploy, $options['deploy-file'], $positional[0], $positional[1], $options['region'] ?? null, $options['host'] ?? null, $options['path'] ?? null, isset($options['insecure']), isset($options['allow-remote']));
}

if (realpath($argv[0] ?? '') === __FILE__) {
    exit(sr_main($argv));
}

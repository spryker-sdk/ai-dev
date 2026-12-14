<?php

/**
 * The facts of a Spryker deploy file (deploy.*.yml), read with the project's symfony/yaml in a child
 * process or, without a result from it, with a YAML subset that refuses syntax outside the subset: the applications
 * with their hosts, scheme, port, session cookie name and container, the services, the Glue entry
 * points, the dynamic multi-store mode, the rule for a local shop host, and the curl options that
 * connect a request to the checked address of its host. Shared by spryker-runtime, spryker-refresher,
 * spryker-upgrade and boot-and-verify.
 */

declare(strict_types=1);

/**
 * The applications whose session cookie the skill uses; the cookie name is the host with every `.`
 * replaced by `-`.
 */
const DF_SESSION_APPLICATIONS = ['yves', 'backoffice', 'merchant-portal'];

/**
 * A YAML subset: nested mappings, sequences of scalars, quoted and plain scalars, comments, block
 * scalars (kept as text). Enough for deploy files.
 *
 * @return array<string, mixed>
 */
function df_parse_yaml(string $yaml): array
{
    $lines = [];
    foreach (preg_split('/\r?\n/', $yaml) ?: [] as $raw) {
        $text = df_strip_comment($raw);
        if (trim($text) === '') {
            continue;
        }
        $lines[] = [strlen($text) - strlen(ltrim($text, ' ')), trim($text)];
    }
    $i = 0;
    $result = df_parse_block($lines, $i, $lines[0][0] ?? 0);

    return is_array($result) ? $result : [];
}

function df_strip_comment(string $line): string
{
    $quote = null;
    for ($i = 0, $n = strlen($line); $i < $n; $i++) {
        $char = $line[$i];
        if ($quote !== null) {
            $quote = $char === $quote ? null : $quote;
        } elseif ($char === '"' || $char === "'") {
            $quote = $char;
        } elseif ($char === '#' && ($i === 0 || $line[$i - 1] === ' ')) {
            return rtrim(substr($line, 0, $i));
        }
    }

    return rtrim($line);
}

/**
 * @param list<array{0: int, 1: string}> $lines
 */
function df_parse_block(array $lines, int &$i, int $indent): mixed
{
    $result = [];
    while ($i < count($lines)) {
        [$lineIndent, $text] = $lines[$i];
        if ($lineIndent < $indent) {
            break;
        }
        if ($lineIndent > $indent) {
            $i++;
            continue;
        }
        if ($text === '-' || str_starts_with($text, '- ')) {
            $result[] = df_scalar(trim(substr($text, 1)));
            $i++;
            continue;
        }
        [$key, $value] = df_split_key($text);
        $i++;
        if ($value === '|' || $value === '>' || $value === '|-' || $value === '>-') {
            $block = [];
            while ($i < count($lines) && $lines[$i][0] > $indent) {
                $block[] = $lines[$i][1];
                $i++;
            }
            $result[$key] = implode("\n", $block);
        } elseif ($value !== '') {
            $result[$key] = df_scalar($value);
        } elseif ($i < count($lines) && $lines[$i][0] > $indent) {
            $result[$key] = df_parse_block($lines, $i, $lines[$i][0]);
        } elseif ($i < count($lines) && $lines[$i][0] === $indent && str_starts_with($lines[$i][1], '- ')) {
            $result[$key] = df_parse_block($lines, $i, $indent);
        } else {
            $result[$key] = null;
        }
    }

    return $result;
}

/**
 * `key: value`, `key:`, `host:port:`, `'quoted key': value`.
 *
 * @return array{0: string, 1: string}
 */
function df_split_key(string $text): array
{
    if (preg_match('/^([\'"])(.*?)\1\s*:\s*(.*)$/', $text, $m)) {
        return [$m[2], $m[3]];
    }
    if (str_ends_with($text, ':') && !str_contains(substr($text, 0, -1), ': ')) {
        return [substr($text, 0, -1), ''];
    }
    $position = strpos($text, ': ');

    return $position === false ? [$text, ''] : [substr($text, 0, $position), trim(substr($text, $position + 2))];
}

function df_scalar(string $value): mixed
{
    if (preg_match('/^([\'"])(.*)\1$/', $value, $m)) {
        return $m[2];
    }

    return match (strtolower($value)) {
        'true' => true,
        'false' => false,
        'null', '~' => null,
        default => $value,
    };
}

/**
 * The first line that uses YAML the subset does not parse: anchors (`&name`), aliases (`*name`),
 * merge keys (`<<:`) and flow mappings or sequences as values (`{...}`, `[...]`). Null when there is none.
 */
function df_unsupported_yaml(string $yaml): ?string
{
    foreach (preg_split('/\r?\n/', $yaml) ?: [] as $number => $raw) {
        $text = trim(df_strip_comment($raw));
        $feature = match (true) {
            (bool)preg_match('/^<<\s*:/', $text) => 'a merge key (<<:)',
            (bool)preg_match('/(?:^|:\s|^-\s)\s*&[\w-]+/', $text) => 'an anchor (&name)',
            (bool)preg_match('/(?:^|:\s|^-\s)\s*\*[\w-]+/', $text) => 'an alias (*name)',
            (bool)preg_match('/(?::\s|^-\s)\s*[{\[]/', $text) => 'a flow mapping or sequence ({...} or [...])',
            default => null,
        };
        if ($feature !== null) {
            return sprintf('line %d uses %s', $number + 1, $feature);
        }
    }

    return null;
}

/**
 * The parsed deploy file; null when it does not exist; a string with the reason when it cannot be
 * read. The project's symfony/yaml parses it in a child process (df_parse_with_project()), so a
 * project autoloader that stops or fails does not stop this process; when the child gives no result,
 * the subset of df_parse_yaml() parses it, and YAML outside the subset is an error with its line.
 *
 * @return array<string, mixed>|string|null
 */
function df_load(string $root, string $deployFile): array|string|null
{
    $path = $root . '/' . $deployFile;
    if (!is_file($path)) {
        return null;
    }
    $parsed = df_parse_with_project($root, $path);
    if (is_array($parsed)) {
        return $parsed['error'] !== null
            ? sprintf('%s cannot be parsed: %s', $deployFile, $parsed['error'])
            : $parsed['data'];
    }
    $yaml = (string)file_get_contents($path);
    $unsupported = df_unsupported_yaml($yaml);
    if ($unsupported !== null) {
        return sprintf('%s %s: without a working symfony/yaml in the project\'s vendor folder, the deploy file reader does not parse this syntax', $deployFile, $unsupported);
    }

    return df_parse_yaml($yaml);
}

/** The marker of the child's result line: the autoloader may print before it. */
const DF_CHILD_MARKER = 'DEPLOY-FILE-RESULT ';

/** Seconds the child process may take. */
const DF_CHILD_TIMEOUT = 20;

/** Environment variables that the child process does not get: it runs the project's code. */
const DF_CHILD_HIDDEN_ENV = ['SPRYKER_RUNTIME_PASSWORD'];

/**
 * Parse $path with Symfony\Component\Yaml\Yaml from the project's vendor/autoload.php in a child
 * PHP process. The child gets the environment without DF_CHILD_HIDDEN_ENV. Null when the child gives
 * no result: no autoloader, no symfony/yaml, an autoloader that exits or fails, a timeout.
 *
 * @return array{data: array<string, mixed>, error: ?string}|null
 */
function df_parse_with_project(string $root, string $path): ?array
{
    $autoload = $root . '/vendor/autoload.php';
    if (!is_file($autoload)) {
        return null;
    }
    $code = <<<'CHILD'
        require $argv[1];
        if (!class_exists('Symfony\Component\Yaml\Yaml')) {
            exit(3);
        }
        try {
            $parsed = \Symfony\Component\Yaml\Yaml::parse((string)file_get_contents($argv[2]));
            $result = ['data' => is_array($parsed) ? $parsed : [], 'error' => null];
        } catch (Throwable $exception) {
            $result = ['data' => [], 'error' => $exception->getMessage()];
        }
        $json = json_encode($result, JSON_PARTIAL_OUTPUT_ON_ERROR);
        if (!is_string($json)) {
            exit(3);
        }
        echo "\n" . $argv[3] . $json . "\n";
        exit(0);
        CHILD;
    $process = @proc_open(
        [PHP_BINARY, '-d', 'display_errors=stderr', '-r', $code, $autoload, $path, DF_CHILD_MARKER],
        [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
        $pipes,
        $root,
        array_diff_key(getenv(), array_flip(DF_CHILD_HIDDEN_ENV))
    );
    if (!is_resource($process)) {
        return null;
    }
    stream_set_blocking($pipes[1], false);
    $output = '';
    $deadline = microtime(true) + DF_CHILD_TIMEOUT;
    while (true) {
        $chunk = stream_get_contents($pipes[1]);
        $output .= is_string($chunk) ? $chunk : '';
        $status = proc_get_status($process);
        if (!$status['running']) {
            $output .= (string)stream_get_contents($pipes[1]);
            break;
        }
        if (microtime(true) > $deadline) {
            proc_terminate($process, 9);
            fclose($pipes[1]);
            proc_close($process);

            return null;
        }
        usleep(10000);
    }
    fclose($pipes[1]);
    proc_close($process);
    if ($status['exitcode'] !== 0) {
        return null;
    }
    $start = strrpos($output, "\n" . DF_CHILD_MARKER);
    if ($start === false) {
        return null;
    }
    $result = json_decode(trim(substr($output, $start + 1 + strlen(DF_CHILD_MARKER))), true);
    if (!is_array($result) || !array_key_exists('data', $result) || !is_array($result['data'])) {
        return null;
    }

    return ['data' => $result['data'], 'error' => is_string($result['error'] ?? null) ? $result['error'] : null];
}

/**
 * Every scalar value stored under $key anywhere in the tree.
 *
 * @return list<mixed>
 */
function df_values(array $tree, string $key): array
{
    $values = [];
    foreach ($tree as $name => $value) {
        if (is_array($value)) {
            $values = array_merge($values, df_values($value, $key));
        } elseif ((string)$name === $key) {
            $values[] = $value;
        }
    }

    return $values;
}

function df_is_true(mixed $value): bool
{
    return $value === true || $value === 1 || (is_string($value) && in_array(strtolower($value), ['true', '1', 'yes', 'on'], true));
}

function df_scheme(array $deploy): string
{
    return df_is_true($deploy['docker']['ssl']['enabled'] ?? false) ? 'https' : 'http';
}

/**
 * Dynamic multi-store mode: SPRYKER_DYNAMIC_STORE_MODE set to true anywhere in the file.
 */
function df_dynamic_store(array $deploy): bool
{
    foreach (df_values($deploy, 'SPRYKER_DYNAMIC_STORE_MODE') as $value) {
        if (df_is_true($value)) {
            return true;
        }
    }

    return false;
}

/**
 * The Glue entry points the deploy file declares: `entry-point: Glue*`, and `application: glue*`
 * as the entry point of that name (`glue-backend` → `GlueBackend`).
 *
 * @return list<string>
 */
function df_glue_entry_points(array $deploy): array
{
    $points = array_filter(df_values($deploy, 'entry-point'), static fn ($v): bool => is_string($v) && str_starts_with($v, 'Glue'));
    foreach (df_values($deploy, 'application') as $application) {
        if (is_string($application) && str_starts_with($application, 'glue')) {
            $points[] = str_replace(' ', '', ucwords(str_replace('-', ' ', $application)));
        }
    }

    return array_values(array_unique($points));
}

/**
 * One line per application endpoint.
 *
 * @return list<array{group: string, region: ?string, store: ?string, key: string, application: string, entryPoint: ?string, host: string, port: int, url: string, cookie: ?string, container: string, primal: bool}>
 */
function df_applications(array $deploy): array
{
    $scheme = df_scheme($deploy);
    $namespace = (string)($deploy['namespace'] ?? '');
    $rows = [];
    foreach ((array)($deploy['groups'] ?? []) as $group => $groupConfig) {
        foreach ((array)($groupConfig['applications'] ?? []) as $key => $application) {
            if (!is_array($application) || !isset($application['application'])) {
                continue;
            }
            foreach ((array)($application['endpoints'] ?? []) as $endpoint => $settings) {
                $settings = is_array($settings) ? $settings : [];
                [$host, $port] = str_contains((string)$endpoint, ':') ? explode(':', (string)$endpoint, 2) : [(string)$endpoint, null];
                $port = $port === null ? ($scheme === 'https' ? 443 : 80) : (int)$port;
                $default = ($scheme === 'https' && $port === 443) || ($scheme === 'http' && $port === 80);
                $rows[] = [
                    'group' => (string)$group,
                    'region' => isset($settings['region']) ? (string)$settings['region'] : (isset($groupConfig['region']) ? (string)$groupConfig['region'] : null),
                    'store' => isset($settings['store']) ? (string)$settings['store'] : null,
                    'key' => (string)$key,
                    'application' => (string)$application['application'],
                    'entryPoint' => isset($settings['entry-point']) ? (string)$settings['entry-point'] : null,
                    'host' => $host,
                    'port' => $port,
                    'url' => $scheme . '://' . $host . ($default ? '' : ':' . $port),
                    'cookie' => in_array($application['application'], DF_SESSION_APPLICATIONS, true) ? str_replace('.', '-', $host) : null,
                    'container' => $namespace . '_' . $key . '_1',
                    'primal' => df_is_true($settings['primal'] ?? false),
                ];
            }
        }
    }

    return $rows;
}

/**
 * Test seam: a JSON object, host name => list of addresses, in place of the system resolver. It counts
 * only when AIDEV_HOOK_TEST=1 is set too. A name that the map does not hold does not resolve.
 */
const DF_RESOLVE_SEAM = 'AIDEV_RESOLVE_MAP';

/** The rule of df_is_local_host(), for help texts and refusals. */
const DF_LOCAL_RULE = 'localhost, 127.0.0.0/8, ::1, a name under .local, .localhost or .test, or a name whose addresses are all loopback addresses';

/**
 * Is $address a loopback address: 127.0.0.0/8, ::1, or 127.0.0.0/8 mapped to IPv6 (::ffff:127.x.x.x)?
 */
function df_is_loopback(string $address): bool
{
    $packed = @inet_pton(trim($address, '[]'));
    if (!is_string($packed)) {
        return false;
    }
    if (strlen($packed) === 4) {
        return $packed[0] === "\x7f";
    }

    return $packed === inet_pton('::1') || (substr($packed, 0, 12) === str_repeat("\0", 10) . "\xff\xff" && $packed[12] === "\x7f");
}

/**
 * Is $host local by its name alone: localhost, a loopback address, or a name under .local, .localhost
 * or .test? The name rule does not resolve the name.
 */
function df_is_local_name(string $host): bool
{
    $host = rtrim(strtolower(trim($host, '[]')), '.');

    return $host === 'localhost' || df_is_loopback($host) || preg_match('/\.(local|localhost|test)$/', $host) === 1;
}

/**
 * The addresses of $host, IPv4 and IPv6, sorted, without duplicates; [] when the name does not
 * resolve. An IP address is its own address. The system resolver answers: getaddrinfo() through
 * socket_addrinfo_lookup() (ext-sockets) reads /etc/hosts and DNS for both families. Without
 * ext-sockets, gethostbynamel() gives IPv4 (it reads /etc/hosts) and dns_get_record(DNS_AAAA) gives
 * IPv6: on Linux it asks DNS only, so an IPv6 line of /etc/hosts is not seen. The answer is cached per
 * name: the check and the connection use the same addresses (df_curl_options()).
 *
 * @return list<string>
 */
function df_resolve(string $host): array
{
    static $cache = [];
    $host = rtrim(strtolower(trim($host, '[]')), '.');
    if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
        return [$host];
    }
    $seam = getenv('AIDEV_HOOK_TEST') === '1' ? getenv(DF_RESOLVE_SEAM) : false;
    $key = (is_string($seam) ? $seam : '') . '|' . $host;
    if (isset($cache[$key])) {
        return $cache[$key];
    }
    $addresses = [];
    if (is_string($seam) && $seam !== '') {
        $map = json_decode($seam, true);
        $addresses = is_array($map) ? array_map('strval', (array)($map[$host] ?? [])) : [];
    } elseif ($host !== '' && function_exists('socket_addrinfo_lookup')) {
        foreach (@socket_addrinfo_lookup($host, null, ['ai_socktype' => SOCK_STREAM]) ?: [] as $info) {
            $address = socket_addrinfo_explain($info)['ai_addr'] ?? [];
            $addresses[] = (string)($address['sin_addr'] ?? $address['sin6_addr'] ?? '');
        }
    } elseif ($host !== '') {
        $addresses = array_merge(gethostbynamel($host) ?: [], array_column(@dns_get_record($host, DNS_AAAA) ?: [], 'ipv6'));
    }
    $addresses = array_values(array_unique(array_filter($addresses, static fn (string $a): bool => filter_var($a, FILTER_VALIDATE_IP) !== false)));
    sort($addresses);

    return $cache[$key] = $addresses;
}

/**
 * Is $host a shop host on the developer's machine? Local: the name rule (df_is_local_name()), or every
 * address of the name is a loopback address. Not local: a name that does not resolve, a name with one
 * address that is not loopback, a private address (10/8, 172.16/12, 192.168/16: a staging host in a
 * VPN has one too), and Docker Desktop names such as host.docker.internal (a private or special address).
 */
function df_is_local_host(string $host): bool
{
    if (df_is_local_name($host)) {
        return true;
    }
    $addresses = df_resolve($host);

    return $addresses !== [] && array_filter($addresses, static fn (string $a): bool => !df_is_loopback($a)) === [];
}

/**
 * $host with what it resolves to: `shop.example.com (resolves to 10.0.0.5)`, `shop.example.com (does
 * not resolve)`, or the address alone.
 */
function df_host_text(string $host): string
{
    $host = trim($host, '[]');
    if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
        return $host;
    }
    $addresses = df_resolve($host);

    return $host . ($addresses === [] ? ' (does not resolve)' : ' (resolves to ' . implode(', ', $addresses) . ')');
}

/**
 * The application hosts of the deploy file that are not local (df_is_local_host()).
 *
 * @return list<string>
 */
function df_remote_hosts(array $deploy): array
{
    $hosts = array_filter(array_column(df_applications($deploy), 'host'), static fn (string $host): bool => !df_is_local_host($host));

    return array_values(array_unique($hosts));
}

/**
 * Why a script must not send requests to the hosts of the deploy file, or null: one line with each
 * host that is not local and what it resolves to.
 */
function df_remote_refusal(array $deploy, string $deployFile): ?string
{
    $remote = df_remote_hosts($deploy);

    return $remote === [] ? null : sprintf(
        '%s names a host that is not local: %s. These scripts work on a local shop only (%s). Nothing was requested',
        $deployFile,
        implode(', ', array_map('df_host_text', $remote)),
        DF_LOCAL_RULE
    );
}

/**
 * The curl options of a request to $url: CURLOPT_RESOLVE with the checked addresses of the host, so
 * curl connects to the address that the check saw (a DNS change between the check and the request
 * has no effect), and no proxy (a proxy from the environment would receive the request, its cookies
 * and its credentials). A string with the reason when the host is not local or does not resolve:
 * then send nothing.
 *
 * @return array<int, mixed>|string
 */
function df_curl_options(string $url): array|string
{
    $parts = parse_url($url);
    $host = is_array($parts) ? trim((string)($parts['host'] ?? ''), '[]') : '';
    if ($host === '') {
        return sprintf('%s has no host: nothing requested', $url);
    }
    if (!df_is_local_host($host)) {
        return sprintf('%s is not a local host: nothing requested', df_host_text($host));
    }
    $options = [CURLOPT_PROXY => ''];
    if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
        return $options;
    }
    $addresses = df_resolve($host);
    if ($addresses === []) {
        return sprintf('%s does not resolve: nothing requested', $host);
    }
    $port = $parts['port'] ?? (strtolower((string)($parts['scheme'] ?? '')) === 'https' ? 443 : 80);
    $list = implode(',', array_map(static fn (string $a): string => str_contains($a, ':') ? '[' . $a . ']' : $a, $addresses));

    return $options + [CURLOPT_RESOLVE => array_values(array_unique([$host . ':' . $port . ':' . $list, strtolower($host) . ':' . $port . ':' . $list]))];
}

/**
 * The services: name, engine, container, endpoints (`http://host` for a web endpoint,
 * `tcp host:port` for a TCP one). Credentials are left out.
 *
 * @return list<array{name: string, engine: ?string, container: string, endpoints: list<string>}>
 */
function df_services(array $deploy): array
{
    $scheme = df_scheme($deploy);
    $namespace = (string)($deploy['namespace'] ?? '');
    $rows = [];
    foreach ((array)($deploy['services'] ?? []) as $name => $service) {
        $service = is_array($service) ? $service : [];
        $endpoints = [];
        foreach ((array)($service['endpoints'] ?? []) as $endpoint => $settings) {
            $endpoints[] = (is_array($settings) && ($settings['protocol'] ?? null) === 'tcp') ? 'tcp ' . $endpoint : $scheme . '://' . $endpoint;
        }
        $rows[] = [
            'name' => (string)$name,
            'engine' => isset($service['engine']) ? (string)$service['engine'] : null,
            'container' => $namespace . '_' . $name . '_1',
            'endpoints' => $endpoints,
        ];
    }

    return $rows;
}

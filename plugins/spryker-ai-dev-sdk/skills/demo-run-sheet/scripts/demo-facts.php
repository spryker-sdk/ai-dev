<?php

/**
 * The facts of a demo handover report, read from the project and not from memory.
 *
 * Usage (from the project root):
 *   php demo-facts.php hosts [--deploy-file <file>] [--region <region or store>]
 *   docker/sdk cli php .ai-dev/demo-facts.php products --sku <a,b> --store <S> --currency <C> [--locale <l>]
 *   docker/sdk cli php .ai-dev/demo-facts.php categories --key <k,k> --locale <l> [--store <S>]
 *   docker/sdk cli php .ai-dev/demo-facts.php accounts --email <e,e>
 *
 * hosts       the storefront per store, the Back Office, the Merchant Portal and the Glue endpoints of the
 *             deploy file (deploy.dev.yml by default) as absolute URLs. Reads the file through
 *             ../../spryker-runtime/scripts/deploy-file.php, so it runs on the host.
 * products    per SKU (concrete, or abstract = all its concretes): the URL of the abstract from `spy_url`
 *             (--locale, default en_US), the DEFAULT gross price for --store and --currency (concrete row,
 *             else the abstract row), the stock per warehouse of each concrete, and the concretes with no
 *             stock. A price is shown in major units. Only the default price row counts (a row of
 *             spy_price_product_store linked in spy_price_product_default); merchant-relationship and
 *             offer prices are left out. Two default rows with different prices, or a default row with
 *             no gross price (NULL): exit 1.
 * categories  per category key: the URL of the category node from `spy_url` in --locale. With --store the
 *             URL is prefixed with /<STORE> (upper case) unless it starts with /<STORE>/ in upper case;
 *             a locale prefix such as /de/ is not a store prefix.
 * accounts    per customer e-mail: company, business unit, roles, the permission keys of the roles, and
 *             a MISSING flag when PlaceOrderPermissionPlugin is not among them. No password is read or printed.
 *
 * products, categories and accounts read the database with SELECT only. The database is reachable from the
 * cli container, so copy this file into the project (.ai-dev/) and run it with `docker/sdk cli php`. It
 * connects with SPRYKER_DB_ENGINE, SPRYKER_DB_HOST, SPRYKER_DB_PORT, SPRYKER_DB_DATABASE,
 * SPRYKER_DB_USERNAME and SPRYKER_DB_PASSWORD; --dsn, --user and --password-env override them.
 *
 * Prints at most 12 lines; the full result is .ai-dev/demo-facts/<mode>.json under the working folder. The
 * working folder must hold composer.json; --deploy-file must resolve inside it; an unknown option is a usage
 * error. The result file must resolve inside the project and must not be a symlink; else exit 2,
 * nothing written. .ai-dev/.gitignore (`*`) is written when absent; the project's own .gitignore is
 * not changed.
 *
 * Exit codes: 0 every fact was found; 1 something asked for is missing (unknown SKU, key or e-mail, no
 * URL, no price for the store and currency, no PlaceOrderPermissionPlugin, no application in the deploy
 * file); 2 usage, no deploy file, the database cannot be read, or the result file is not safe to write.
 */

declare(strict_types=1);

const DF2_PLACE_ORDER = 'PlaceOrderPermissionPlugin';
const DF2_MAX_LINES = 12;
const DF2_OPTIONS = ['deploy-file', 'region', 'sku', 'store', 'currency', 'locale', 'key', 'email', 'dsn', 'user', 'password-env'];

const DF2_HELP = <<<'HELP'
Usage (from the project root):
  php demo-facts.php hosts [--deploy-file <file>] [--region <region or store>]
  docker/sdk cli php .ai-dev/demo-facts.php products --sku <a,b> --store <S> --currency <C> [--locale <l>]
  docker/sdk cli php .ai-dev/demo-facts.php categories --key <k,k> --locale <l> [--store <S>]
  docker/sdk cli php .ai-dev/demo-facts.php accounts --email <e,e>
Database options: [--dsn <pdo dsn>] [--user <name>] [--password-env <VAR>]

hosts       Absolute URLs of the storefront per store, the Back Office, the Merchant Portal and Glue.
products    URL (spy_url), gross price for the store and currency, stock per warehouse per concrete.
categories  URL of the category node (spy_url) in the locale.
accounts    Company, business unit, roles, permission keys; MISSING when PlaceOrderPermissionPlugin is not there.

Run from the project root (composer.json). An unknown option, an option without a value, or a
--deploy-file outside the project is a usage error (exit 2).
Copy this file into the project before a database mode: the database is reachable from the cli
container only. The database is read with SELECT; no password is read or printed.
The result file (.ai-dev/demo-facts/<mode>.json) and each folder on its path must resolve inside the
project, and the file must not be a symlink; else exit 2, nothing written. .ai-dev/.gitignore (*)
is written when absent, so git does not track the result files.
Exit codes: 0 all facts found; 1 a fact is missing; 2 usage, no deploy file, database not readable,
or a result path that leaves the project.

HELP;

// The database modes run in the project container, which can have PHP 7.4: the PHP 8 functions this file uses.
if (!function_exists('str_starts_with')) {
    function str_starts_with(string $haystack, string $needle): bool
    {
        return strncmp($haystack, $needle, strlen($needle)) === 0;
    }
}
if (!function_exists('str_contains')) {
    function str_contains(string $haystack, string $needle): bool
    {
        return $needle === '' || strpos($haystack, $needle) !== false;
    }
}

/**
 * @param list<string> $args
 *
 * @return array{0: array<string, string>, 1: list<string>}|string options, positional arguments; or the usage error
 */
function df2_parse(array $args)
{
    $options = [];
    $positional = [];
    for ($i = 0; $i < count($args); $i++) {
        if (!str_starts_with($args[$i], '--')) {
            $positional[] = $args[$i];
            continue;
        }
        [$name, $value] = str_contains($args[$i], '=') ? explode('=', substr($args[$i], 2), 2) : [substr($args[$i], 2), $args[++$i] ?? null];
        if (!in_array($name, DF2_OPTIONS, true)) {
            return "Unknown option --{$name}";
        }
        if ($value === null || $value === '' || str_starts_with($value, '--')) {
            return "--{$name} needs a value";
        }
        $options[$name] = $value;
    }

    return [$options, $positional];
}

/**
 * @return list<string>
 */
function df2_list(?string $value): array
{
    return array_values(array_filter(array_map('trim', explode(',', (string)$value)), static fn (string $v): bool => $v !== ''));
}

/**
 * @param array<string, string> $options
 * @param array<string, string|false> $env
 */
function df2_connect(array $options, array $env): PDO
{
    $engine = (string)($env['SPRYKER_DB_ENGINE'] ?? 'mysql');
    $dsn = $options['dsn'] ?? sprintf('%s:host=%s;port=%s;dbname=%s', $engine === 'pgsql' ? 'pgsql' : 'mysql', $env['SPRYKER_DB_HOST'] ?? 'localhost', ($env['SPRYKER_DB_PORT'] ?? '') ?: ($engine === 'pgsql' ? '5432' : '3306'), $env['SPRYKER_DB_DATABASE'] ?? '');
    $password = isset($options['password-env']) ? (getenv($options['password-env']) ?: null) : ($env['SPRYKER_DB_PASSWORD'] ?? null);

    return new PDO($dsn, $options['user'] ?? ($env['SPRYKER_DB_USERNAME'] ?? null), $password ?: null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
}

/**
 * @param list<mixed> $params
 *
 * @return list<array<string, mixed>>
 */
function df2_rows(PDO $pdo, string $sql, array $params = []): array
{
    $statement = $pdo->prepare($sql);
    $statement->execute($params);

    return $statement->fetchAll(PDO::FETCH_ASSOC);
}

function df2_in(array $values): string
{
    return implode(',', array_fill(0, count($values), '?'));
}

/**
 * @param list<string> $skus
 *
 * @return array{rows: list<array<string, mixed>>, missing: list<string>}
 */
function df2_products(PDO $pdo, array $skus, string $store, string $currency, string $locale): array
{
    $missing = [];
    $concretes = [];
    foreach ($skus as $sku) {
        $found = df2_rows($pdo, 'SELECT p.sku, p.id_product, a.id_product_abstract, a.sku AS abstract_sku FROM spy_product p JOIN spy_product_abstract a ON a.id_product_abstract = p.fk_product_abstract WHERE p.sku = ? OR a.sku = ? ORDER BY p.sku', [$sku, $sku]);
        if ($found === []) {
            $missing[] = "{$sku}: no such SKU";
        }
        foreach ($found as $row) {
            $concretes[$row['sku']] = $row;
        }
    }
    $rows = [];
    foreach ($concretes as $sku => $concrete) {
        $abstractId = (int)$concrete['id_product_abstract'];
        $urls = df2_rows($pdo, 'SELECT u.url FROM spy_url u JOIN spy_locale l ON l.id_locale = u.fk_locale WHERE u.fk_resource_product_abstract = ? AND l.locale_name = ?', [$abstractId, $locale]);
        $ambiguous = null;
        $price = static function (string $column, int $id) use ($pdo, $store, $currency, &$ambiguous): ?int {
            $found = df2_rows($pdo, "SELECT ps.gross_price FROM spy_price_product_store ps JOIN spy_price_product_default ppd ON ppd.fk_price_product_store = ps.id_price_product_store JOIN spy_price_product pp ON pp.id_price_product = ps.fk_price_product JOIN spy_price_type pt ON pt.id_price_type = pp.fk_price_type JOIN spy_store s ON s.id_store = ps.fk_store JOIN spy_currency c ON c.id_currency = ps.fk_currency WHERE pp.{$column} = ? AND pt.name = 'DEFAULT' AND s.name = ? AND c.code = ? ORDER BY ps.id_price_product_store", [$id, $store, $currency]);
            if (array_filter($found, static fn (array $r): bool => $r['gross_price'] === null) !== []) {
                $ambiguous = 'no gross price in a default row (net only?)';

                return null;
            }
            $prices = array_values(array_unique(array_map(static fn (array $r): int => (int)$r['gross_price'], $found)));
            if (count($prices) > 1) {
                $ambiguous = implode(', ', array_map(static fn (int $p): string => number_format($p / 100, 2, '.', ''), $prices));

                return null;
            }

            return $prices[0] ?? null;
        };
        $gross = $price('fk_product', (int)$concrete['id_product']);
        $source = 'concrete';
        if ($gross === null && $ambiguous === null) {
            $gross = $price('fk_product_abstract', $abstractId);
            $source = 'abstract';
        }
        $stock = df2_rows($pdo, 'SELECT st.name, sp.quantity, sp.is_never_out_of_stock FROM spy_stock_product sp JOIN spy_stock st ON st.id_stock = sp.fk_stock WHERE sp.fk_product = ? ORDER BY st.name', [(int)$concrete['id_product']]);
        $stockOut = [];
        foreach ($stock as $line) {
            $stockOut[(string)$line['name']] = ((int)$line['is_never_out_of_stock'] === 1) ? 'never out of stock' : (string)(int)$line['quantity'];
        }
        $inStock = array_filter($stock, static fn (array $l): bool => (int)$l['is_never_out_of_stock'] === 1 || (float)$l['quantity'] > 0) !== [];
        $rows[] = [
            'sku' => (string)$sku,
            'abstractSku' => (string)$concrete['abstract_sku'],
            'url' => $urls[0]['url'] ?? null,
            'priceGross' => $gross === null ? null : $gross / 100.0,
            'priceSource' => $gross === null ? null : $source,
            'currency' => $currency,
            'store' => $store,
            'stock' => $stockOut,
            'inStock' => $inStock,
        ];
        $urls === [] && $missing[] = "{$sku}: no URL for the abstract in {$locale}";
        if ($ambiguous !== null) {
            $missing[] = str_starts_with($ambiguous, 'no gross')
                ? "{$sku}: the DEFAULT price for {$store} {$currency} has {$ambiguous}"
                : "{$sku}: the default DEFAULT price for {$store} {$currency} is ambiguous ({$ambiguous})";
        } elseif ($gross === null) {
            $missing[] = "{$sku}: no DEFAULT price for {$store} {$currency}";
        }
    }

    return ['rows' => $rows, 'missing' => $missing];
}

/**
 * @param list<string> $keys
 *
 * @return array{rows: list<array<string, mixed>>, missing: list<string>}
 */
function df2_categories(PDO $pdo, array $keys, string $locale, ?string $store): array
{
    $rows = [];
    $missing = [];
    foreach ($keys as $key) {
        $found = df2_rows($pdo, 'SELECT u.url FROM spy_url u JOIN spy_locale l ON l.id_locale = u.fk_locale JOIN spy_category_node n ON n.id_category_node = u.fk_resource_categorynode JOIN spy_category c ON c.id_category = n.fk_category WHERE c.category_key = ? AND l.locale_name = ? ORDER BY n.is_main DESC, u.url', [$key, $locale]);
        if ($found === []) {
            $missing[] = "{$key}: no URL in {$locale}";
            continue;
        }
        $url = (string)$found[0]['url'];
        if ($store !== null && !str_starts_with($url, '/' . strtoupper($store) . '/')) {
            $url = '/' . strtoupper($store) . $url;
        }
        $rows[] = ['key' => $key, 'url' => $url, 'locale' => $locale];
    }

    return ['rows' => $rows, 'missing' => $missing];
}

/**
 * @param list<string> $emails
 *
 * @return array{rows: list<array<string, mixed>>, missing: list<string>}
 */
function df2_accounts(PDO $pdo, array $emails): array
{
    $quote = str_starts_with((string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME), 'mysql') ? '`' : '"';
    $rows = [];
    $missing = [];
    foreach ($emails as $email) {
        $users = df2_rows($pdo, 'SELECT cu.id_company_user, c.name AS company, bu.name AS unit FROM spy_customer cust JOIN spy_company_user cu ON cu.fk_customer = cust.id_customer JOIN spy_company c ON c.id_company = cu.fk_company LEFT JOIN spy_company_business_unit bu ON bu.id_company_business_unit = cu.fk_company_business_unit WHERE cust.email = ?', [$email]);
        if ($users === []) {
            $missing[] = "{$email}: no company user";
            continue;
        }
        foreach ($users as $user) {
            $roles = df2_rows($pdo, 'SELECT r.id_company_role, r.name FROM spy_company_role_to_company_user ru JOIN spy_company_role r ON r.id_company_role = ru.fk_company_role WHERE ru.fk_company_user = ? ORDER BY r.name', [(int)$user['id_company_user']]);
            $permissions = [];
            foreach ($roles as $role) {
                foreach (df2_rows($pdo, "SELECT p.{$quote}key{$quote} AS permission_key FROM spy_company_role_to_permission rp JOIN spy_permission p ON p.id_permission = rp.fk_permission WHERE rp.fk_company_role = ?", [(int)$role['id_company_role']]) as $permission) {
                    $permissions[(string)$permission['permission_key']] = true;
                }
            }
            $keys = array_keys($permissions);
            sort($keys);
            $placeOrder = in_array(DF2_PLACE_ORDER, $keys, true);
            $rows[] = ['email' => $email, 'company' => (string)$user['company'], 'unit' => $user['unit'], 'roles' => array_column($roles, 'name'), 'permissions' => $keys, 'placeOrder' => $placeOrder];
            $placeOrder || $missing[] = "{$email}: " . DF2_PLACE_ORDER . ' is not a permission of its roles';
        }
    }

    return ['rows' => $rows, 'missing' => $missing];
}

/**
 * @return list<array{label: string, url: string}>
 */
function df2_hosts(array $deploy, ?string $region): array
{
    $rows = [];
    foreach (df_applications($deploy) as $app) {
        if ($region !== null && strcasecmp((string)$app['region'], $region) !== 0 && strcasecmp((string)$app['store'], $region) !== 0) {
            continue;
        }
        if ($app['application'] === 'yves') {
            $label = 'storefront ' . ($app['store'] ?? $app['region'] ?? '');
        } elseif ($app['application'] === 'backoffice') {
            $label = 'Back Office ' . ($app['region'] ?? '');
        } elseif ($app['application'] === 'merchant-portal') {
            $label = 'Merchant Portal ' . ($app['region'] ?? '');
        } elseif (str_starts_with($app['application'], 'glue') || $app['entryPoint'] !== null) {
            $label = 'Glue ' . ($app['entryPoint'] ?? $app['application']) . ' ' . ($app['store'] ?? $app['region'] ?? '');
        } else {
            $label = null;
        }
        if ($label !== null) {
            $rows[] = ['label' => trim($label), 'url' => $app['url']];
        }
    }

    return $rows;
}

/**
 * Why the result file is not safe to write, or null: each existing part of its path must resolve inside
 * the project, and the file must not be a symlink. This is the rule of spryker_upgrade_outside_root()
 * (spryker-upgrade/scripts/bootstrap.php). The database modes run a copy of this file alone in the cli
 * container, so the file does not load bootstrap.php.
 */
function df2_unsafe_target(string $root, string $file): ?string
{
    if (is_link($file)) {
        return "{$file} is a symlink";
    }
    for ($path = $file; strlen($path) > strlen($root); $path = dirname($path)) {
        if (is_link($path) || file_exists($path)) {
            $real = realpath($path);
            if ($real === false || ($real !== $root && !str_starts_with($real . '/', $root . '/'))) {
                return "{$path} resolves outside the project root";
            }
        }
    }

    return null;
}

/**
 * Writes .ai-dev/.gitignore (`*`) when absent, so git does not track the result files (customer
 * e-mails and roles). The project's own .gitignore is not changed; an existing file or a symlink is kept.
 */
function df2_ignore_ai_dev(string $root): void
{
    $file = $root . '/.ai-dev/.gitignore';
    if (is_dir($root . '/.ai-dev') && !is_link($root . '/.ai-dev') && !file_exists($file) && !is_link($file)) {
        @file_put_contents($file, "*\n");
    }
}

/**
 * @param list<string> $lines one line per fact
 * @param list<string> $missing
 */
function df2_finish(string $mode, array $lines, array $rows, array $missing, string $root): int
{
    $dir = $root . '/.ai-dev/demo-facts';
    $file = $dir . '/' . $mode . '.json';
    $unsafe = df2_unsafe_target($root, $file);
    if ($unsafe !== null) {
        fwrite(STDERR, "Refused: {$unsafe}; nothing written.\n");

        return 2;
    }
    @mkdir($dir, 0777, true);
    df2_ignore_ai_dev($root);
    file_put_contents($file, json_encode(['createdAt' => date('c'), 'rows' => $rows, 'missing' => $missing], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
    $shown = array_slice($lines, 0, DF2_MAX_LINES - 2);
    foreach ($shown as $line) {
        echo $line . "\n";
    }
    if (count($lines) > count($shown)) {
        echo '… ' . (count($lines) - count($shown)) . " more\n";
    }
    echo ($missing === [] ? 'OK: every fact found' : 'MISSING: ' . count($missing) . ' (' . implode('; ', array_slice($missing, 0, 3)) . ')') . '. Detail: .ai-dev/demo-facts/' . $mode . ".json\n";

    return $missing === [] ? 0 : 1;
}

function df2_main(array $argv): int
{
    $mode = $argv[1] ?? '';
    if ($mode === '' || in_array('--help', $argv, true)) {
        echo DF2_HELP;

        return $mode === '' ? 2 : 0;
    }
    $parsed = df2_parse(array_slice($argv, 2));
    if (is_string($parsed)) {
        fwrite(STDERR, "{$parsed}. Run: php demo-facts.php --help\n");

        return 2;
    }
    [$options] = $parsed;
    $root = (string)realpath((string)getcwd());
    if (!is_file($root . '/composer.json')) {
        fwrite(STDERR, "Not a project root (no composer.json in {$root}): run from the project root. Nothing written.\n");

        return 2;
    }
    if (file_exists($root . '/.ai-dev') && realpath($root . '/.ai-dev') !== $root . '/.ai-dev') {
        fwrite(STDERR, "Refused: .ai-dev is a symlink outside the project; nothing written.\n");

        return 2;
    }
    if ($mode === 'hosts') {
        require_once __DIR__ . '/../../spryker-runtime/scripts/deploy-file.php';
        $file = $options['deploy-file'] ?? 'deploy.dev.yml';
        $real = realpath(str_starts_with($file, '/') ? $file : $root . '/' . $file);
        if ($real !== false) {
            if (!str_starts_with($real, $root . '/')) {
                fwrite(STDERR, "Refused: the deploy file {$file} is outside the project root.\n");

                return 2;
            }
            $file = substr($real, strlen($root) + 1);
        }
        $deploy = df_load($root, $file);
        if (!is_array($deploy)) {
            fwrite(STDERR, (is_string($deploy) ? $deploy : "No deploy file {$file} in the project root") . ".\n");

            return 2;
        }
        $rows = df2_hosts($deploy, $options['region'] ?? null);

        return df2_finish('hosts', array_map(static fn (array $r): string => sprintf('%-32s %s', $r['label'], $r['url']), $rows), $rows, $rows === [] ? ['no application in ' . $file] : [], $root);
    }
    if (!in_array($mode, ['products', 'categories', 'accounts'], true)) {
        fwrite(STDERR, "Unknown mode {$mode}. Run: php demo-facts.php --help\n");

        return 2;
    }
    $need = ['products' => ['sku', 'store', 'currency'], 'categories' => ['key', 'locale'], 'accounts' => ['email']][$mode];
    foreach ($need as $name) {
        if (!isset($options[$name]) || df2_list($options[$name]) === []) {
            fwrite(STDERR, "{$mode} needs --{$name}. Run: php demo-facts.php --help\n");

            return 2;
        }
    }
    try {
        $pdo = df2_connect($options, getenv());
        if ($mode === 'products') {
            $result = df2_products($pdo, df2_list($options['sku']), $options['store'], $options['currency'], $options['locale'] ?? 'en_US');
        } elseif ($mode === 'categories') {
            $result = df2_categories($pdo, df2_list($options['key']), $options['locale'], $options['store'] ?? null);
        } else {
            $result = df2_accounts($pdo, df2_list($options['email']));
        }
    } catch (Throwable $exception) {
        fwrite(STDERR, 'Database error: ' . $exception->getMessage() . "\nRun inside the cli container (docker/sdk cli php .ai-dev/demo-facts.php …) or pass --dsn.\n");

        return 2;
    }
    $lines = array_map(static function (array $r) use ($mode): string {
        if ($mode === 'products') {
            return sprintf(
                '%s  %s  %s %s  stock %s%s',
                $r['sku'],
                $r['url'] ?? 'NO URL',
                $r['priceGross'] === null ? 'NO PRICE' : number_format((float)$r['priceGross'], 2, '.', ''),
                $r['currency'],
                $r['stock'] === [] ? 'none' : implode(', ', array_map(static fn ($w, $q) => "{$w}: {$q}", array_keys($r['stock']), $r['stock'])),
                $r['inStock'] ? '' : '  OUT OF STOCK'
            );
        }
        if ($mode === 'categories') {
            return sprintf('%s  %s', $r['key'], $r['url']);
        }

        return sprintf('%s  %s / %s  roles %s  %s  %d permission(s)', $r['email'], $r['company'], $r['unit'] ?? '-', implode('+', $r['roles']) ?: 'none', $r['placeOrder'] ? 'place-order ok' : 'place-order MISSING', count($r['permissions']));
    }, $result['rows']);

    return df2_finish($mode, $lines, $result['rows'], $result['missing'], $root);
}

if (realpath($argv[0] ?? '') === __FILE__) {
    exit(df2_main($argv));
}

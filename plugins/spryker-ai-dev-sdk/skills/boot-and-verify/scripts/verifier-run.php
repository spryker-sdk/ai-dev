<?php

/**
 * Runs the mechanical ACs of .ai-dev/verifier-acs.md: the ids with the owner `script` (verifier-acs.php
 * va_owner()). spryker-verifier checks the other ids. Usage, output and exit codes: VR_HELP.
 *
 * Read-only: GET requests, and the logins of runtime.php (a login form or a token request). Hosts: only those
 * of deploy.dev.yml, local ones only unless --allow-remote; the first tile image also from the host of its img
 * src (vr_image()). The database and search facts come from
 * .ai-dev/verifier-data.json (verifier-data.php in the project container).
 */

declare(strict_types=1);

require_once __DIR__ . '/verifier-acs.php';
require_once __DIR__ . '/../../spryker-runtime/scripts/runtime.php';
require_once __DIR__ . '/../../spryker-upgrade/scripts/api-smoke.php';

const VR_JSON = '.ai-dev/verifier-script.json';
const VR_REPORT = '.ai-dev/verifier-script-report.md';
const VR_DETAIL = '.ai-dev/verifier-script-detail.md';
const VR_DATA = '.ai-dev/verifier-data.json';

/** The rebuild logs of wizard-step.php (ws_last_rebuild()): data older than the newest one is out of date. */
const VR_REBUILD_LOGS = ['.ai-dev/boot.log', '.ai-dev/reset.log'];

/** Navigation links tried for a category listing, at most. */
const VR_LISTING_TRIES = 8;

/** The bytes of the first tile image that the listing check reads, at most (a ranged GET). */
const VR_IMAGE_BYTES = 1024;

/** Test seam: CURLOPT_RESOLVE entries (`host:port:address`, comma-separated) for the image request; counts only with AIDEV_HOOK_TEST=1. */
const VR_RESOLVE_SEAM = 'AIDEV_VERIFIER_RESOLVE';

/** The shortest text of a glossary key that the translation check takes in place of a sample key the pages do not use. */
const VR_MIN_NEEDLE = 5;

/** Paths under /<store>/<lang>/ that are not a category listing. */
const VR_NOT_CATEGORY = '#^/(login|logout|register|cart|customer|search|checkout|currency|language|catalog|configurable-bundle|quick-order|shopping-list|product-sets?|company|multi-cart|agent|password|comparison|compare|wishlist|quote-request|cms|contact|ssp|order|return|business-on-behalf|cart-to-shopping-list|availability-notification|merchant)(/|$|\?)#';

/** The element of each product type in the server HTML: kind => [what it is, pattern]. */
const VR_TYPE_MARKERS = [
    'configurable' => ['the configure button (configuration-form)', '/configuration-form|product-configurator-gateway/'],
    'bundle' => ['the bundled items (bundle-items)', '/bundle-items/'],
    'configurable-bundle' => ['a template of the template list (template-list__item)', '/template-list__item/'],
    'product-set' => ['the set products (product-set-details)', '/product-set-details/'],
    'gift-card' => ['the value choices (variant-configurator)', '/variant-configurator/'],
    'packaging-unit' => ['the packaging unit amount (name="amount[...]")', '/\sname\s*=\s*["\']amount\[/'],
    'measurement-unit' => ['the sales unit selector (measurement-quantity-selector or name="id-product-measurement-sales-unit")', '/measurement-quantity-selector|\sname\s*=\s*["\']id-product-measurement-sales-unit["\']/'],
    'product-option' => ['the option select (name="product-option[...]")', '/\sname\s*=\s*["\']product-option\[/'],
    'product-offer' => ['a merchant offer (merchant-product-offer-item, or an offer reference in the seller list)', '/merchant-product-offer-item|\soffer-reference\s*=\s*["\'][^"\']+["\']|\sname\s*=\s*["\']product_offer_reference["\'][^>]*\svalue\s*=\s*["\'][^"\']+["\']/'],
];

/** Currency symbols for the PDP price check; the ISO code itself always counts. */
const VR_SYMBOLS = ['EUR' => '€', 'USD' => '$', 'GBP' => '£', 'JPY' => '¥', 'CNY' => '¥', 'PLN' => 'zł', 'CZK' => 'Kč', 'SEK' => 'kr', 'DKK' => 'kr', 'NOK' => 'kr', 'CHF' => 'Fr.', 'INR' => '₹', 'RUB' => '₽', 'TRY' => '₺', 'UAH' => '₴', 'KRW' => '₩', 'BRL' => 'R$'];

/** The last segment of a dotted word that is a host or a file name, not a glossary key. */
const VR_NOT_KEY_ENDS = ['com', 'net', 'org', 'de', 'at', 'ch', 'nl', 'fr', 'uk', 'io', 'eu', 'html', 'htm', 'php', 'png', 'jpg', 'jpeg', 'gif', 'svg', 'webp', 'js', 'css', 'json', 'xml', 'pdf', 'local', 'test', 'localhost', 'twig'];

const VR_HELP = <<<'HELP'
Usage (from the project root):
  php verifier-run.php [--only <id,...>] [--allow-remote] [--insecure]

Reads .ai-dev/verifier-acs.md (verifier-acs.php write) and checks every id with the owner `script`:
storefront, auth, listing, home-blocks, type.<kind>, pdp-price, translation, raw-keys and app.* over HTTP
(GET, and the logins of spryker-runtime/scripts/runtime.php); db.stores, db.store.<S> and search.<S>.<L>
from .ai-dev/verifier-data.json. Writes .ai-dev/verifier-script.json (verdict, reason and time per id, and
the ids for the verifier), .ai-dev/verifier-script-report.md (`VERDICT <id>: PASS|FAIL|BLOCKED <reason>`)
and .ai-dev/verifier-script-detail.md (the evidence per id: URL, status, the value found).
--only        check these ids again; the other verdicts stay with their own time.
--allow-remote  send requests to deploy file hosts that are not local. The first tile image of the listing
              check comes from the host that its img src names (a CDN is normal), with or without this
              option: a GET of its first 1 KiB, no cookies, no redirect to another host.
--insecure    accept a self-signed certificate.
The ids for the verifier: the ids with the owner `verifier`, the ids the script does not know, and the
script ids with BLOCKED. Hand them to spryker-verifier.
Exit codes: 0 every script id PASS; 1 a FAIL or a BLOCKED; 2 usage, no list, no setup, no deploy file, a
host that is not local without --allow-remote, or a symlinked .ai-dev folder or output file (nothing written).

HELP;

/**
 * A result: verdict, one-line reason, evidence lines.
 *
 * @param list<string> $evidence
 *
 * @return array{verdict: string, reason: string, evidence: list<string>}
 */
function vr_result(string $verdict, string $reason, array $evidence = []): array
{
    return ['verdict' => $verdict, 'reason' => trim((string)preg_replace('/\s+/', ' ', $reason)), 'evidence' => $evidence];
}

function vr_now(): string
{
    return gmdate('Y-m-d\TH:i:s\Z');
}

/** The newest mtime of the rebuild logs, 0 without one (the rule of wizard-step.php ws_last_rebuild()). */
function vr_last_rebuild(string $root): int
{
    $newest = 0;
    foreach (VR_REBUILD_LOGS as $log) {
        if (is_file($root . '/' . $log)) {
            $newest = max($newest, (int)filemtime($root . '/' . $log));
        }
    }

    return $newest;
}

/** Text of HTML without tags, entities decoded, white space collapsed, lower case. */
function vr_text(string $html): string
{
    $text = html_entity_decode(strip_tags((string)preg_replace('/<[^>]*>/', ' $0 ', $html)), ENT_QUOTES | ENT_HTML5, 'UTF-8');

    return mb_strtolower(trim((string)preg_replace('/[\s\x{00A0}]+/u', ' ', $text)));
}

/**
 * The server-rendered part of a page and the part that only JavaScript uses.
 *
 * @return array{0: string, 1: string} HTML without scripts, styles, templates and comments; the scripts, templates and attribute values
 */
function vr_split_html(string $html): array
{
    preg_match_all('#<(script|template)\b[^>]*>(.*?)</\1>#is', $html, $m);
    $server = (string)preg_replace(['#<(script|style|template)\b[^>]*>.*?</\1>#is', '#<!--.*?-->#s'], ' ', $html);
    preg_match_all('/=\s*"([^"]*)"|=\s*\'([^\']*)\'/', $server, $attributes);

    return [$server, implode(' ', $m[2]) . ' ' . implode(' ', $attributes[1]) . ' ' . implode(' ', $attributes[2])];
}

/** An absolute URL for a link of a page. */
function vr_absolute(string $base, string $href): string
{
    $href = html_entity_decode($href, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    if (preg_match('#^https?://#i', $href)) {
        return $href;
    }
    $scheme = (string)parse_url($base, PHP_URL_SCHEME);
    if (str_starts_with($href, '//')) {
        return $scheme . ':' . $href;
    }
    $origin = $scheme . '://' . sr_host_of($base);

    return $origin . (str_starts_with($href, '/') ? '' : '/') . $href;
}

/** The path of a URL with its query. */
function vr_path(string $url): string
{
    $query = parse_url($url, PHP_URL_QUERY);

    return (string)(parse_url($url, PHP_URL_PATH) ?: '/') . ($query !== null && $query !== false ? '?' . $query : '');
}

/**
 * The run context: project facts and the caches of pages and logins.
 *
 * @return array<string, mixed>
 */
function vr_context(string $root, ?array $deploy, array $setup, bool $insecure, bool $allowRemote): array
{
    $stores = [];
    $locales = [];
    $storeOf = [];
    foreach ($setup['stores'] as $store) {
        $stores[va_part($store['name'])] = $store;
        foreach ($store['locales'] as $locale) {
            $locales[va_part($locale)] = $locale;
            $storeOf[$locale] ??= $store['name'];
        }
    }

    return ['root' => $root, 'deploy' => $deploy, 'setup' => $setup, 'stores' => $stores, 'locales' => $locales, 'storeOf' => $storeOf,
        'insecure' => $insecure, 'allowRemote' => $allowRemote, 'files' => null, 'rows' => [], 'pages' => [], 'logins' => [], 'listing' => []];
}

/** @return array<string, string> the import files: path => entity (cached) */
function vr_files(array &$ctx): array
{
    return $ctx['files'] ??= va_import_files($ctx['root']);
}

/**
 * The rows of the import files whose entity matches $pattern (cached per file).
 *
 * @return list<array<string, string>>
 */
function vr_rows(array &$ctx, string $pattern): array
{
    $rows = [];
    foreach (vr_files($ctx) as $path => $entity) {
        if (preg_match($pattern, $entity) === 1) {
            $ctx['rows'][$path] ??= va_rows($path);
            array_push($rows, ...$ctx['rows'][$path]);
        }
    }

    return $rows;
}

/** The URL of the storefront (yves) endpoint of a store, or why there is none. */
function vr_yves(array $ctx, string $store): string
{
    $endpoint = sr_endpoint($ctx['deploy'], VA_DEPLOY, 'yves', $store, null);
    $endpoint = is_string($endpoint) ? sr_endpoint($ctx['deploy'], VA_DEPLOY, 'yves', null, null) : $endpoint;

    return is_string($endpoint) ? 'ERROR ' . $endpoint : $endpoint['url'];
}

/**
 * One GET with the redirects followed (hosts of the deploy file only); cached per URL and session.
 *
 * @return array{url: string, status: int, final: string, body: string, error: ?string}
 */
function vr_get(array &$ctx, string $url, ?string $jar = null): array
{
    $key = ($jar ?? '') . '|' . $url;
    if (isset($ctx['pages'][$key])) {
        return $ctx['pages'][$key];
    }
    $settings = ['timeout' => 30, 'insecure' => $ctx['insecure']] + ($jar !== null ? ['cookieJar' => $jar] : []);
    $followed = sr_follow($ctx['deploy'], sr_request($url, null, null, $settings), $settings);
    $response = $followed['response'];
    $error = $response['error'] ?? ($followed['refused'] !== null ? 'redirect to ' . sr_host_of($followed['refused']) . ', a host the deploy file does not name' : ($followed['tooMany'] ? 'too many redirects' : null));

    return $ctx['pages'][$key] = ['url' => $url, 'status' => (int)$response['status'], 'final' => (string)$response['url'], 'body' => (string)$response['body'], 'error' => $error];
}

/** One evidence line of a page. */
function vr_page_line(array $page): string
{
    return sprintf('GET %s → %s%s', $page['url'], $page['error'] !== null ? 'no answer (' . $page['error'] . ')' : 'HTTP ' . $page['status'], $page['final'] !== $page['url'] ? ' at ' . vr_path($page['final']) : '');
}

/**
 * The seeded account of a role: the first company user with a password for yves and glue, the first Back
 * Office user for backoffice and glue-backend, the first merchant user for merchant-portal.
 */
function vr_user(array &$ctx, string $app): ?string
{
    $accounts = $ctx['accounts'] ??= sr_accounts($ctx['root']);
    $role = match ($app) {
        'backoffice', 'glue-backend' => 'backoffice-user',
        'merchant-portal' => 'merchant-user',
        default => 'customer',
    };
    $users = array_values(array_unique(array_map(static fn (array $a): string => $a['user'], array_filter($accounts, static fn (array $a): bool => str_starts_with($a['role'], $role)))));
    if ($role !== 'customer') {
        return $users[0] ?? null;
    }
    $references = array_flip(array_filter(array_map(static fn (array $row): string => trim($row['customer_reference'] ?? ''), vr_rows($ctx, '/^company-user$/'))));
    $emails = [];
    foreach (vr_rows($ctx, '/^customer$/') as $row) {
        if (isset($references[trim($row['customer_reference'] ?? '')])) {
            $emails[] = strtolower(trim($row['email'] ?? ''));
        }
    }
    $company = array_values(array_filter($users, static fn (string $u): bool => in_array(strtolower($u), $emails, true)));
    foreach (array_slice($company !== [] ? $company : $users, 0, 5) as $user) {
        if (sr_login_password($ctx['root'], $user)[0] !== null) {
            return $user;
        }
    }

    return $company[0] ?? $users[0] ?? null;
}

/**
 * Logs in with `runtime.php login <app> <user>` once per application and host.
 *
 * @return array{ok: bool, file: string, reason: string, user: string}
 */
function vr_login(array &$ctx, string $app, ?string $store = null): array
{
    $application = SR_LOGINS[$app]['application'];
    $endpoint = sr_endpoint($ctx['deploy'], VA_DEPLOY, $application, $store, null);
    $endpoint = is_string($endpoint) && $store !== null ? sr_endpoint($ctx['deploy'], VA_DEPLOY, $application, null, null) : $endpoint;
    if (is_string($endpoint)) {
        return ['ok' => false, 'file' => '', 'reason' => $endpoint, 'user' => ''];
    }
    $host = $endpoint['host'] . ':' . $endpoint['port'];
    if (isset($ctx['logins'][$app . '|' . $host])) {
        return $ctx['logins'][$app . '|' . $host];
    }
    $user = vr_user($ctx, $app);
    if ($user === null) {
        return $ctx['logins'][$app . '|' . $host] = ['ok' => false, 'file' => '', 'reason' => "no seeded account for the {$app} login (see `runtime.php accounts`)", 'user' => ''];
    }
    $args = ['login', $app, $user, '--host', $host];
    $args = array_merge($args, $ctx['insecure'] ? ['--insecure'] : [], $ctx['allowRemote'] ? ['--allow-remote'] : []);
    $runtime = (string)realpath(__DIR__ . '/../../spryker-runtime/scripts/runtime.php');
    $process = proc_open(array_merge([PHP_BINARY, $runtime], $args), [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $ctx['root']);
    $output = is_resource($process) ? stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]) : '';
    if (is_resource($process)) {
        fclose($pipes[1]);
        fclose($pipes[2]);
    }
    $exit = is_resource($process) ? proc_close($process) : -1;
    $file = sr_session_file($ctx['root'], $app, $user, SR_LOGINS[$app]['kind'] === 'session' ? 'cookies' : 'token');
    $command = 'php <spryker-runtime>/scripts/runtime.php ' . implode(' ', $args);
    $line = trim((string)strtok(trim((string)$output), "\n"));

    return $ctx['logins'][$app . '|' . $host] = $exit === 0 && is_file($file)
        ? ['ok' => true, 'file' => $file, 'reason' => $command, 'user' => $user]
        : ['ok' => false, 'file' => '', 'reason' => "the login `{$command}` exited {$exit}: " . mb_substr($line, 0, 200), 'user' => $user];
}

/**
 * The storefront URL of /<store>/<lang><path>.
 */
function vr_store_url(array $ctx, string $store, string $locale, string $path): string
{
    return vr_yves($ctx, $store) . '/' . $store . '/' . va_lang($locale) . $path;
}

function vr_storefront(array &$ctx, string $store, string $locale): array
{
    $page = vr_get($ctx, vr_store_url($ctx, $store, $locale, '/'));
    $lang = va_lang($locale);
    $found = preg_match('/<html\b[^>]*\blang\s*=\s*["\']([^"\']*)/i', $page['body'], $m) === 1 ? $m[1] : null;
    $evidence = [vr_page_line($page), '`<html lang>`: ' . ($found ?? '(none)')];
    if ($page['status'] !== 200) {
        return vr_result('FAIL', "/{$store}/{$lang}/ answers " . ($page['error'] ?? 'HTTP ' . $page['status']), $evidence);
    }

    return $found !== null && str_starts_with(strtolower($found), $lang)
        ? vr_result('PASS', "/{$store}/{$lang}/ answers 200 with html lang {$found}", $evidence)
        : vr_result('FAIL', "/{$store}/{$lang}/ answers 200, but html lang is " . ($found ?? 'missing') . ", not {$lang}", $evidence);
}

function vr_auth(array &$ctx, string $store, string $locale): array
{
    $url = vr_store_url($ctx, $store, $locale, '/customer/overview');
    $response = sr_request($url, null, null, ['timeout' => 30, 'insecure' => $ctx['insecure']]);
    $location = (string)($response['location'] ?? '');
    $evidence = [sprintf('GET %s (no session, redirects not followed) → %s%s', $url, $response['error'] !== null ? 'no answer (' . $response['error'] . ')' : 'HTTP ' . $response['status'], $location !== '' ? ', Location ' . $location : '')];
    $path = (string)parse_url($location, PHP_URL_PATH);

    return $response['status'] === 302 && preg_match('#/login(/|$)#', $path) === 1
        ? vr_result('PASS', "an anonymous visitor gets 302 to {$path}", $evidence)
        : vr_result('FAIL', 'an anonymous visitor gets ' . ($response['error'] !== null ? 'no answer' : 'HTTP ' . $response['status']) . ($location !== '' ? " to {$location}" : '') . ', not 302 to the login page', $evidence);
}

/** The number of product tiles of a page. */
function vr_tiles(string $html): int
{
    $count = preg_match_all('/data-qa="component product-item"/', $html);

    return $count > 0 ? $count : (int)preg_match_all('/<product-item\b/', $html);
}

/**
 * The first category listing of the store and locale: a navigation link of the home page whose page has
 * product tiles and a catalog element (view mode switch, sort, filter). Cached.
 *
 * @return array{page: ?array, evidence: list<string>, reason: string}
 */
function vr_listing(array &$ctx, string $store, string $locale): array
{
    $key = $store . '|' . $locale;
    if (isset($ctx['listing'][$key])) {
        return $ctx['listing'][$key];
    }
    $home = vr_get($ctx, vr_store_url($ctx, $store, $locale, '/'));
    $evidence = [vr_page_line($home)];
    $prefix = '/' . $store . '/' . va_lang($locale);
    preg_match_all('#<nav\b.*?</nav>#is', $home['body'], $navs);
    $links = [];
    foreach ([implode(' ', $navs[0]), $home['body']] as $html) {
        preg_match_all('/href\s*=\s*["\']([^"\'#]+)["\']/i', $html, $m);
        foreach ($m[1] as $href) {
            $path = vr_path(vr_absolute($home['final'], $href));
            $rest = substr($path, strlen($prefix));
            if (str_starts_with($path, $prefix . '/') && strlen($rest) > 1 && !str_contains($rest, '?') && preg_match(VR_NOT_CATEGORY, $rest) !== 1) {
                $links[$path] = true;
            }
        }
    }
    foreach (array_slice(array_keys($links), 0, VR_LISTING_TRIES) as $path) {
        $page = vr_get($ctx, vr_absolute($home['final'], $path));
        $tiles = vr_tiles($page['body']);
        $catalog = preg_match('/data-qa="component (view-mode-switch|sort|filter-[a-z-]+)"/', $page['body']) === 1;
        $evidence[] = vr_page_line($page) . ": {$tiles} product tile(s)" . ($catalog ? ', a catalog page' : ', not a catalog page');
        if ($page['status'] === 200 && $tiles > 0 && $catalog) {
            return $ctx['listing'][$key] = ['page' => $page, 'evidence' => $evidence, 'reason' => ''];
        }
    }

    return $ctx['listing'][$key] = ['page' => null, 'evidence' => $evidence, 'reason' => $links === []
        ? "the home page /{$store}/" . va_lang($locale) . '/ has no navigation link to a category'
        : 'no category page with product tiles among the first ' . min(count($links), VR_LISTING_TRIES) . ' navigation link(s)'];
}

/**
 * The first bytes of a tile image, from the host that the img src of the page names (a CDN is normal): a GET
 * with `Range: bytes=0-<VR_IMAGE_BYTES - 1>`, no cookies, no credentials, a short timeout. A redirect is followed
 * on the same host only (at most 3); a redirect to another host is not followed (`redirect` names it).
 *
 * @return array{url: string, status: int, type: string, bytes: int, error: ?string, redirect: ?string}
 */
function vr_image(array $ctx, string $url): array
{
    $resolve = getenv('AIDEV_HOOK_TEST') === '1' ? array_values(array_filter(explode(',', (string)getenv(VR_RESOLVE_SEAM)))) : [];
    for ($hop = 0; ; $hop++) {
        $result = ['url' => $url, 'status' => 0, 'type' => '', 'bytes' => 0, 'error' => null, 'redirect' => null];
        $parts = parse_url($url);
        if (!is_array($parts) || !in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true) || isset($parts['user']) || isset($parts['pass'])) {
            return ['error' => 'not an http or https URL without credentials'] + $result;
        }
        $insecure = $ctx['insecure'] && df_is_local_host((string)$parts['host']);
        $body = '';
        $handle = curl_init($url);
        curl_setopt_array($handle, [CURLOPT_FOLLOWLOCATION => false, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 10,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS, CURLOPT_HTTPHEADER => ['Range: bytes=0-' . (VR_IMAGE_BYTES - 1)],
            CURLOPT_WRITEFUNCTION => static function ($curl, string $chunk) use (&$body): int {
                $body .= $chunk;

                return strlen($body) > VR_IMAGE_BYTES ? 0 : strlen($chunk);
            },
            CURLOPT_SSL_VERIFYPEER => !$insecure, CURLOPT_SSL_VERIFYHOST => $insecure ? 0 : 2, CURLOPT_USERAGENT => 'boot-and-verify-verifier-run'] + ($resolve !== [] ? [CURLOPT_RESOLVE => $resolve] : []));
        $ok = curl_exec($handle) !== false || (curl_errno($handle) === CURLE_WRITE_ERROR && strlen($body) > VR_IMAGE_BYTES);
        $result = ['status' => (int)curl_getinfo($handle, CURLINFO_RESPONSE_CODE), 'type' => strtolower((string)curl_getinfo($handle, CURLINFO_CONTENT_TYPE)),
            'bytes' => min(strlen($body), VR_IMAGE_BYTES), 'error' => $ok ? null : curl_error($handle)] + $result;
        $target = (string)curl_getinfo($handle, CURLINFO_REDIRECT_URL);
        if ($result['status'] < 300 || $result['status'] >= 400 || $target === '') {
            return $result;
        }
        if (sr_host_of($target) !== sr_host_of($url) || $hop >= 3) {
            return ['redirect' => $target] + $result;
        }
        $url = $target;
    }
}

function vr_listing_check(array &$ctx, string $store, string $locale): array
{
    $listing = vr_listing($ctx, $store, $locale);
    if ($listing['page'] === null) {
        return vr_result('FAIL', $listing['reason'], $listing['evidence']);
    }
    $page = $listing['page'];
    $evidence = $listing['evidence'];
    $html = $page['body'];
    $start = strpos($html, 'data-qa="component product-item"') ?: (strpos($html, '<product-item') ?: 0);
    $next = strpos($html, 'data-qa="component product-item"', $start + 10);
    $tile = substr($html, $start, $next === false ? 20000 : $next - $start);
    $src = null;
    if (preg_match_all('/<img\b[^>]*>/i', $tile, $images)) {
        foreach ($images[0] as $img) {
            foreach (['data-src', 'src'] as $attribute) {
                if (preg_match('/\s' . $attribute . '\s*=\s*["\']([^"\']+)["\']/i', $img, $m) && !str_starts_with($m[1], 'data:')) {
                    $src = $src ?? vr_absolute($page['final'], $m[1]);
                }
            }
        }
    }
    $tiles = vr_tiles($html);
    if ($src === null) {
        return vr_result('FAIL', vr_path($page['url']) . " shows {$tiles} product tile(s), but the first tile has no image", $evidence);
    }
    $image = vr_image($ctx, $src);
    $host = sr_host_of($image['url']);
    $from = $host !== sr_host_of($page['final']) ? " from {$host}" : '';
    $evidence[] = "first tile image on {$host} (the host of the img src): GET {$image['url']} (Range bytes=0-" . (VR_IMAGE_BYTES - 1) . ', no cookies) → '
        . ($image['error'] !== null ? 'no answer (' . $image['error'] . ')' : 'HTTP ' . $image['status'] . ', Content-Type ' . ($image['type'] ?: '(none)') . ", {$image['bytes']} byte(s) read");
    $shows = vr_path($page['url']) . " shows {$tiles} product tile(s); the first tile image";
    if ($image['redirect'] !== null) {
        $evidence[] = "redirect to {$image['redirect']}: not followed (another host)";

        return vr_result('BLOCKED', "{$shows} on {$host} redirects to " . sr_host_of($image['redirect']) . ', another host: not followed (check in a browser)', $evidence);
    }

    return in_array($image['status'], [200, 206], true) && str_starts_with($image['type'], 'image/') && $image['bytes'] > 0
        ? vr_result('PASS', "{$shows} loads{$from} ({$image['status']}, {$image['type']})", $evidence)
        : vr_result('FAIL', "{$shows}{$from} answers " . ($image['error'] !== null ? 'nothing' : 'HTTP ' . $image['status'] . ' ' . ($image['type'] ?: 'without a content type') . ($image['bytes'] === 0 ? ', no bytes' : '')), $evidence);
}

/** The text of a CMS placeholder: tags and Twig expressions removed, lower case. */
function vr_marker_text(string $value): string
{
    return vr_text((string)preg_replace('/\{\{.*?\}\}|\{%.*?%\}/s', ' ', $value));
}

/**
 * The content slot blocks of the home page in the import data for a store and locale: per block its key,
 * the text to find, and the carousel slides (content_banner keys with their title).
 *
 * @return list<array{block: string, slot: string, marker: ?string, raw: ?string, slides: array<string, ?string>}>
 */
function vr_home_blocks(array &$ctx, string $store, string $locale): array
{
    $inactiveSlots = [];
    foreach (vr_rows($ctx, '/^cms-slot$/') as $row) {
        if (trim($row['is_active'] ?? '1') === '0') {
            $inactiveSlots[$row['slot_key'] ?? ''] = true;
        }
    }
    $blocks = [];
    foreach (vr_rows($ctx, '/^cms-block$/') as $row) {
        $blocks[$row['block_key'] ?? ''] = $row;
    }
    $storeRows = vr_rows($ctx, '/^cms-block-store$/');
    $inStore = [];
    foreach ($storeRows as $row) {
        $inStore[($row['block_key'] ?? '') . '|' . ($row['store_name'] ?? '')] = true;
    }
    $banners = [];
    foreach (vr_rows($ctx, '/^content-banner$/') as $row) {
        $title = trim($row['title.' . $locale] ?? '') !== '' ? $row['title.' . $locale] : ($row['title.default'] ?? '');
        $banners[$row['key'] ?? ''] = vr_marker_text((string)$title) ?: null;
    }
    $assignments = array_filter(vr_rows($ctx, '/^cms-slot-block$/'), static fn (array $r): bool => preg_match('#^@HomePage/views/home/home\.twig$#', trim($r['template_path'] ?? '')) === 1);
    $out = [];
    foreach ($assignments as $row) {
        $key = trim($row['block_key'] ?? '');
        $slot = trim($row['slot_key'] ?? '');
        $block = $blocks[$key] ?? null;
        if ($key === '' || isset($inactiveSlots[$slot]) || ($block !== null && trim($block['active'] ?? '1') === '0') || ($storeRows !== [] && !isset($inStore[$key . '|' . $store]))) {
            continue;
        }
        $pick = static fn (string $name): string => (string)($block[$name . '.' . $locale] ?? $block[$name . '.default'] ?? '');
        $content = $pick('placeholder.content');
        preg_match_all('/content_banner\(\s*[\'"]([^\'"]+)[\'"]/', $content, $calls);
        $slides = [];
        foreach ($calls[1] as $banner) {
            $slides[$banner] = $banners[$banner] ?? null;
        }
        $marker = null;
        foreach ([$pick('placeholder.title'), $content] as $value) {
            $text = vr_marker_text($value);
            if (mb_strlen($text) >= 3) {
                $marker = mb_substr($text, 0, 60);
                break;
            }
        }
        $raw = null;
        foreach (['placeholder.imageUrl', 'placeholder.link'] as $name) {
            if ($marker === null && trim($pick($name)) !== '') {
                $raw = trim($pick($name));
                break;
            }
        }
        $out[] = ['block' => $key, 'slot' => $slot, 'marker' => $marker, 'raw' => $raw, 'slides' => $slides];
    }

    return $out;
}

/**
 * Where a text is on a page: `server` (in the server-rendered HTML), `script` (only in scripts, templates
 * or attribute values: JavaScript renders it), or null.
 */
function vr_find(string $needle, array $parts): ?string
{
    if (str_contains($parts['server'], $needle)) {
        return 'server';
    }

    return str_contains($parts['script'], $needle) ? 'script' : null;
}

function vr_home_check(array &$ctx, string $store, string $locale): array
{
    $page = vr_get($ctx, vr_store_url($ctx, $store, $locale, '/'));
    $evidence = [vr_page_line($page)];
    if ($page['status'] !== 200) {
        return vr_result('FAIL', "the home page /{$store}/" . va_lang($locale) . '/ answers ' . ($page['error'] ?? 'HTTP ' . $page['status']), $evidence);
    }
    $expected = vr_home_blocks($ctx, $store, $locale);
    if ($expected === []) {
        return vr_result('BLOCKED', "the import data assigns no block to the home page slots for store {$store} (cms-slot-block rows of @HomePage/views/home/home.twig)", $evidence);
    }
    [$server, $script] = vr_split_html($page['body']);
    $parts = ['server' => vr_text($server), 'script' => vr_text($script), 'rawServer' => $server, 'rawScript' => $script];
    $found = [];
    $missing = [];
    $scriptOnly = [];
    $unknown = [];
    foreach ($expected as $block) {
        $label = "{$block['block']} (slot {$block['slot']})";
        if ($block['slides'] !== []) {
            $states = [];
            $where = [];
            foreach ($block['slides'] as $banner => $title) {
                $state = $title === null ? 'unknown' : (vr_find($title, $parts) ?? 'missing');
                $states[] = $state;
                $where[] = $banner . ' "' . ($title ?? '(no title in the import data)') . '": ' . ['server' => 'found', 'script' => 'only in a script or an attribute', 'missing' => 'not found', 'unknown' => 'not checked'][$state];
            }
            $evidence[] = sprintf('carousel %s: %d slide(s) expected, %d found (%s)', $label, count($states), count(array_keys($states, 'server', true)), implode('; ', $where));
            $state = in_array('missing', $states, true) ? 'missing' : (in_array('script', $states, true) ? 'script' : (in_array('unknown', $states, true) ? 'unknown' : 'server'));
        } elseif ($block['marker'] === null && $block['raw'] === null) {
            $state = 'unknown';
            $evidence[] = "block {$label}: no text, image or link in the import data to look for";
        } else {
            $state = ($block['marker'] !== null ? vr_find($block['marker'], $parts) : vr_find((string)$block['raw'], ['server' => $parts['rawServer'], 'script' => $parts['rawScript']])) ?? 'missing';
            $evidence[] = sprintf('block %s: "%s" %s', $label, $block['marker'] ?? $block['raw'], ['server' => 'found', 'script' => 'only in a script, a template or an attribute (JavaScript renders it)', 'missing' => 'not found'][$state]);
        }
        if ($state === 'server') {
            $found[] = $label;
        } elseif ($state === 'script') {
            $scriptOnly[] = $label;
        } elseif ($state === 'unknown') {
            $unknown[] = $label;
        } else {
            $missing[] = $label;
        }
    }
    $summary = sprintf('%d block(s) expected, %d found', count($expected), count($found));
    if ($missing !== []) {
        return vr_result('FAIL', "{$summary}; not in the HTML: " . implode(', ', $missing), $evidence);
    }
    if ($scriptOnly !== [] || $unknown !== []) {
        return vr_result('BLOCKED', $summary . ($scriptOnly !== [] ? '; renders only by JavaScript: ' . implode(', ', array_unique($scriptOnly)) : '') . ($unknown !== [] ? '; no marker to look for: ' . implode(', ', $unknown) : '') . ' (check in a browser)', $evidence);
    }

    return vr_result('PASS', "{$summary}: " . implode(', ', $found), $evidence);
}

/**
 * The storefront path of a product (/<url of the import data>), or null.
 */
function vr_product_path(array &$ctx, string $sku, string $locale, bool $concrete): ?string
{
    $abstract = $sku;
    if ($concrete) {
        foreach (vr_rows($ctx, '/product-concrete|combined-product|merchant-combined-product/') as $row) {
            if (trim($row['concrete_sku'] ?? '') === $sku && trim($row['abstract_sku'] ?? '') !== '') {
                $abstract = trim($row['abstract_sku']);
                break;
            }
        }
    }
    foreach (vr_rows($ctx, '/product-abstract|combined-product|merchant-combined-product/') as $row) {
        if (trim($row['abstract_sku'] ?? '') === $abstract && trim($row['url.' . $locale] ?? '') !== '') {
            return '/' . ltrim(trim($row['url.' . $locale]), '/');
        }
    }

    return null;
}

/**
 * The URL of a product page for a store: the import URL, else the first tile of a storefront search.
 *
 * @return array{0: ?string, 1: string} URL, or null with the reason; how it was found
 */
function vr_product_url(array &$ctx, string $store, string $locale, string $sku, bool $concrete, ?string $jar): array
{
    $path = vr_product_path($ctx, $sku, $locale, $concrete);
    if ($path !== null) {
        return [vr_yves($ctx, $store) . '/' . $store . $path, "the url.{$locale} of {$sku} in the import data"];
    }
    $search = vr_get($ctx, vr_store_url($ctx, $store, $locale, '/search?q=' . rawurlencode($sku)), $jar);
    if (preg_match('/data-qa="component product-item".*?href\s*=\s*["\']([^"\']+)["\']/is', $search['body'], $m) === 1) {
        return [vr_absolute($search['final'], $m[1]), "the first tile of the search for {$sku}"];
    }

    return [null, "{$sku} has no url.{$locale} in the import data, and the storefront search finds no product tile (" . vr_page_line($search) . ')'];
}

/**
 * The URL of the page of a concrete product when its abstract page shows a variant choice: the page URL with
 * `attribute[<key>]=<value>` for each variant select, the value from the attribute columns of the concrete row
 * (the locale value or the plain value, whichever the select offers). Null without a variant choice, or when a
 * select offers no value of the concrete.
 */
function vr_variant_url(array &$ctx, array $page, string $sku, string $locale): ?string
{
    [$server] = vr_split_html($page['body']);
    preg_match_all('/<select\b[^>]*\sname\s*=\s*["\']attribute\[([^\]"\']+)\]["\'][^>]*>(.*?)<\/select>/is', $server, $selects, PREG_SET_ORDER);
    $row = null;
    foreach (vr_rows($ctx, '/product-concrete|combined-product|merchant-combined-product/') as $candidate) {
        $row = $row ?? (trim($candidate['concrete_sku'] ?? '') === $sku ? $candidate : null);
    }
    if ($selects === [] || $row === null) {
        return null;
    }
    $values = [];
    for ($i = 1; isset($row['attribute_key_' . $i]); $i++) {
        $values[trim($row['attribute_key_' . $i])] = array_filter([trim($row['value_' . $i . '.' . $locale] ?? ''), trim($row['value_' . $i] ?? '')], 'strlen');
    }
    $query = [];
    foreach ($selects as [, $key, $options]) {
        $key = html_entity_decode($key, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        preg_match_all('/<option\b[^>]*\svalue\s*=\s*["\']([^"\']*)["\']/i', $options, $offered);
        $offered = array_map(static fn (string $v): string => html_entity_decode($v, ENT_QUOTES | ENT_HTML5, 'UTF-8'), $offered[1]);
        $value = array_values(array_intersect($values[$key] ?? [], $offered))[0] ?? null;
        if ($value === null) {
            return null;
        }
        $query[] = rawurlencode('attribute[' . $key . ']') . '=' . rawurlencode($value);
    }

    return $page['final'] . (str_contains($page['final'], '?') ? '&' : '?') . implode('&', $query);
}

function vr_type(array &$ctx, string $kind, string $locale): array
{
    $store = $ctx['storeOf'][$locale] ?? null;
    if ($store === null) {
        return vr_result('BLOCKED', "{$locale} is not a locale of a store of the setup: write the list again");
    }
    $types = $ctx['types'] ??= va_types(vr_files($ctx), $ctx['root']);
    if (!isset($types[$kind])) {
        return vr_result('BLOCKED', "the import data has no {$kind} product any more: write the list again");
    }
    [$sku, $file] = $types[$kind];
    $login = vr_login($ctx, 'yves', $store);
    if (!$login['ok']) {
        return vr_result('BLOCKED', $login['reason']);
    }
    $evidence = ["logged in as {$login['user']} ({$login['reason']})", "{$kind} `{$sku}` from {$file}"];
    if ($kind === 'configurable-bundle') {
        $url = vr_store_url($ctx, $store, $locale, '/configurable-bundle/configurator/template-selection');
    } elseif ($kind === 'product-set') {
        $url = null;
        foreach (vr_rows($ctx, '/^product-set$/') as $row) {
            if (trim($row['product_set_key'] ?? '') === $sku && trim($row['url.' . $locale] ?? '') !== '') {
                $url = vr_yves($ctx, $store) . '/' . $store . '/' . ltrim(trim($row['url.' . $locale]), '/');
                break;
            }
        }
        if ($url === null) {
            return vr_result('FAIL', "the product set {$sku} has no url.{$locale} in the import data", $evidence);
        }
    } else {
        $concrete = !in_array($kind, ['product-option', 'gift-card'], true);
        [$url, $how] = vr_product_url($ctx, $store, $locale, $sku, $concrete, $login['file']);
        if ($url === null) {
            return vr_result('FAIL', $how, $evidence);
        }
        $evidence[] = "page from {$how}";
        $page = vr_get($ctx, $url, $login['file']);
        $variant = $concrete && $page['status'] === 200 ? vr_variant_url($ctx, $page, $sku, $locale) : null;
        if ($variant !== null) {
            $evidence[] = vr_page_line($page) . ": a variant choice; the page of `{$sku}` is " . vr_path($variant);
            $url = $variant;
        }
    }
    $page = vr_get($ctx, $url, $login['file']);
    $evidence[] = vr_page_line($page);
    [$label, $pattern] = VR_TYPE_MARKERS[$kind];
    [$server] = vr_split_html($page['body']);
    $where = vr_path($page['url']);
    if ($page['status'] !== 200) {
        return vr_result('FAIL', "{$where} answers " . ($page['error'] ?? 'HTTP ' . $page['status']), $evidence);
    }
    if (bo_is_login_url($page['final'], '/login')) {
        return vr_result('BLOCKED', "{$where} shows the login page: the session of {$login['user']} is not valid", $evidence);
    }
    $count = preg_match_all($pattern, $server);
    $evidence[] = "{$label}: " . ($count > 0 ? "found {$count} time(s)" : 'not found');

    return $count > 0
        ? vr_result('PASS', "{$where} answers 200 and shows {$label}", $evidence)
        : vr_result('FAIL', "{$where} answers 200 but does not show {$label}", $evidence);
}

function vr_price(array &$ctx, string $store, string $currency): array
{
    $storeRow = null;
    foreach ($ctx['stores'] as $row) {
        $storeRow = $row['name'] === $store ? $row : $storeRow;
    }
    $locale = $storeRow['locales'][0] ?? null;
    if ($locale === null) {
        return vr_result('BLOCKED', "store {$store} has no locale in the setup");
    }
    $login = vr_login($ctx, 'yves', $store);
    if (!$login['ok']) {
        return vr_result('BLOCKED', $login['reason']);
    }
    $evidence = ["logged in as {$login['user']} ({$login['reason']})"];
    $listing = vr_listing($ctx, $store, $locale);
    $url = null;
    if ($listing['page'] !== null && preg_match('/data-qa="component product-item".*?href\s*=\s*["\']([^"\']+)["\']/is', $listing['page']['body'], $m) === 1) {
        $url = vr_absolute($listing['page']['final'], $m[1]);
    }
    if ($url === null) {
        return vr_result('BLOCKED', 'no PDP to check: ' . ($listing['reason'] ?: 'the listing tile has no link'), array_merge($evidence, $listing['evidence']));
    }
    $switch = vr_get($ctx, vr_store_url($ctx, $store, $locale, '/currency/switch?currency-iso-code=' . rawurlencode($currency) . '&referrer-url=' . rawurlencode(vr_path($url))), $login['file']);
    $evidence[] = vr_page_line($switch) . ' (currency switch)';
    unset($ctx['pages'][$login['file'] . '|' . $url]);
    $page = vr_get($ctx, $url, $login['file']);
    $evidence[] = vr_page_line($page);
    if ($page['status'] !== 200) {
        return vr_result('FAIL', vr_path($url) . ' answers ' . ($page['error'] ?? 'HTTP ' . $page['status']), $evidence);
    }
    [$server] = vr_split_html($page['body']);
    $text = html_entity_decode(strip_tags((string)preg_replace('/<[^>]*>/', ' $0 ', $server)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $marks = array_values(array_unique(array_filter([$currency, VR_SYMBOLS[$currency] ?? null])));
    $pattern = implode('|', array_map(static fn (string $s): string => preg_quote($s, '/'), $marks));
    $meta = preg_match('/itemprop\s*=\s*["\']priceCurrency["\'][^>]*content\s*=\s*["\']' . preg_quote($currency, '/') . '["\']/i', $server) === 1;
    $price = preg_match('/(?:' . $pattern . ')\s?\d[\d.,\x{00A0}\s]*\d|\d[\d.,\x{00A0}\s]*\d\s?(?:' . $pattern . ')/u', $text, $pm) === 1 ? trim($pm[0]) : null;
    $evidence[] = 'price in ' . $currency . ': ' . ($price !== null ? '"' . $price . '"' : 'not found') . ($meta ? '; priceCurrency ' . $currency : '');

    return $price !== null || $meta
        ? vr_result('PASS', vr_path($url) . " shows a price in {$currency}" . ($price !== null ? " ({$price})" : ' (priceCurrency)'), $evidence)
        : vr_result('FAIL', vr_path($url) . " shows no price in {$currency}", $evidence);
}

/**
 * The pages of the raw key sweep: home, listing, PDP and login as a guest, the cart as the company user.
 *
 * @return array{pages: array<string, array>, missing: array<string, string>, evidence: list<string>}
 */
function vr_key_pages(array &$ctx, string $store, string $locale): array
{
    $pages = ['home' => vr_get($ctx, vr_store_url($ctx, $store, $locale, '/'))];
    $missing = [];
    $listing = vr_listing($ctx, $store, $locale);
    if ($listing['page'] !== null) {
        $pages['listing'] = $listing['page'];
        if (preg_match('/data-qa="component product-item".*?href\s*=\s*["\']([^"\']+)["\']/is', $listing['page']['body'], $m) === 1) {
            $pages['PDP'] = vr_get($ctx, vr_absolute($listing['page']['final'], $m[1]));
        } else {
            $missing['PDP'] = 'the first listing tile has no link';
        }
    } else {
        $missing['listing'] = $listing['reason'];
        $missing['PDP'] = 'no listing';
    }
    $pages['login'] = vr_get($ctx, vr_store_url($ctx, $store, $locale, '/login'));
    $login = vr_login($ctx, 'yves', $store);
    if ($login['ok']) {
        $pages['cart'] = vr_get($ctx, vr_store_url($ctx, $store, $locale, '/cart'), $login['file']);
    } else {
        $missing['cart'] = $login['reason'];
    }
    foreach ($pages as $name => $page) {
        if ($page['status'] !== 200) {
            $missing[$name] = vr_page_line($page);
            unset($pages[$name]);
        }
    }
    $evidence = array_map(static fn (string $name, array $page): string => "{$name}: " . vr_page_line($page), array_keys($pages), $pages);
    foreach ($missing as $name => $why) {
        $evidence[] = "{$name}: not checked ({$why})";
    }

    return ['pages' => $pages, 'missing' => $missing, 'evidence' => $evidence];
}

/** Is a text a bare dotted glossary key (`cart.cart`), not a host or a file name? */
function vr_is_key(string $text): bool
{
    return preg_match('/^[a-z][a-z0-9_-]*(\.[a-z0-9_-]+)+$/', $text) === 1 && !in_array(substr((string)strrchr($text, '.'), 1), VR_NOT_KEY_ENDS, true);
}

/** @return list<string> the raw keys and printf placeholders in the text and the attributes of server HTML */
function vr_raw_keys(string $html): array
{
    [$server] = vr_split_html($html);
    $found = [];
    $values = preg_split('/<[^>]*>/', $server) ?: [];
    preg_match_all('/\s(aria-label|title|alt|placeholder|value)\s*=\s*(?:"([^"]*)"|\'([^\']*)\')/i', $server, $attributes, PREG_SET_ORDER);
    foreach ($attributes as $attribute) {
        $values[] = $attribute[1] . '=' . ($attribute[2] !== '' ? $attribute[2] : ($attribute[3] ?? ''));
    }
    foreach ($values as $value) {
        $name = null;
        if (preg_match('/^(aria-label|title|alt|placeholder|value)=(.*)$/is', $value, $m) === 1) {
            [$name, $value] = [strtolower($m[1]), $m[2]];
        }
        $text = trim(html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        if ($text === '') {
            continue;
        }
        if (vr_is_key($text) || preg_match('/(?<![\w%])%[sd](?!\w)/', $text) === 1) {
            $found[] = ($name !== null ? $name . '="' : '"') . mb_substr($text, 0, 60) . '"';
        }
    }

    return array_values(array_unique($found));
}

function vr_raw_keys_check(array &$ctx, string $store, string $locale): array
{
    $sweep = vr_key_pages($ctx, $store, $locale);
    $evidence = array_merge(['scope: the server-rendered HTML (text nodes and the attributes aria-label, title, alt, placeholder, value); text that JavaScript adds later is not covered'], $sweep['evidence']);
    $hits = [];
    foreach ($sweep['pages'] as $name => $page) {
        $keys = vr_raw_keys($page['body']);
        if ($keys !== []) {
            $hits[] = $name . ': ' . implode(', ', array_slice($keys, 0, 5)) . (count($keys) > 5 ? ' and ' . (count($keys) - 5) . ' more' : '');
            $evidence[] = "{$name} raw keys: " . implode(', ', array_slice($keys, 0, 20));
        }
    }
    if ($hits !== []) {
        return vr_result('FAIL', 'raw glossary keys or placeholders in the server HTML: ' . implode('; ', $hits), $evidence);
    }
    if ($sweep['missing'] !== []) {
        return vr_result('BLOCKED', 'no raw key on ' . implode(', ', array_keys($sweep['pages'])) . ' (server HTML); not checked: ' . implode('; ', array_map(static fn (string $n, string $w): string => "{$n} ({$w})", array_keys($sweep['missing']), $sweep['missing'])), $evidence);
    }

    return vr_result('PASS', 'no raw glossary key or placeholder in the server HTML of ' . implode(', ', array_keys($sweep['pages'])), $evidence);
}

function vr_translation(array &$ctx, string $locale): array
{
    $store = $ctx['storeOf'][$locale] ?? null;
    if ($store === null) {
        return vr_result('BLOCKED', "{$locale} is not a locale of a store of the setup: write the list again");
    }
    $glossary = va_glossary(vr_files($ctx));
    $sample = va_sample($glossary, $locale);
    if ($sample === []) {
        return vr_result('BLOCKED', "the import data holds no {$locale} glossary text that differs from en_US: the sample is not known (check in a browser)");
    }
    $sweep = vr_key_pages($ctx, $store, $locale);
    $texts = [];
    foreach ($sweep['pages'] as $name => $page) {
        $server = vr_split_html($page['body'])[0];
        preg_match_all('/\s(?:aria-label|title|alt|placeholder|value)\s*=\s*(?:"([^"]*)"|\'([^\']*)\')/i', $server, $attributes);
        $texts[$name] = vr_text($server) . ' ' . vr_text(implode(' ', array_merge($attributes[1], $attributes[2])));
    }
    $english = $glossary['en_US'] ?? [];
    $evidence = $sweep['evidence'];
    $checked = [];
    $missing = [];
    $unused = [];
    foreach ($sample as $key => $translation) {
        $needle = vr_needle($translation);
        $where = vr_pages_with($needle, $texts);
        $englishNeedle = isset($english[$key]) ? vr_needle($english[$key]) : '';
        $englishWhere = $where === [] && $englishNeedle !== '' && $englishNeedle !== $needle ? vr_pages_with($englishNeedle, $texts) : [];
        $evidence[] = sprintf('%s "%s": %s', $key, $needle, $where !== [] ? 'found on ' . implode(', ', $where)
            : ($englishWhere !== [] ? "not found; the en_US text \"{$englishNeedle}\" is on " . implode(', ', $englishWhere) : 'not found, and the en_US text neither: the pages do not use this key'));
        if ($where !== []) {
            $checked[] = $key;
        } elseif ($englishWhere !== []) {
            $missing[] = $key;
        } else {
            $unused[] = $key;
        }
    }
    $replaced = [];
    if ($unused !== []) {
        $candidates = [];
        foreach ($glossary[$locale] ?? [] as $key => $translation) {
            $needle = vr_needle((string)$translation);
            if (!isset($sample[$key]) && mb_strlen($needle) >= VR_MIN_NEEDLE && $needle !== vr_needle((string)($english[$key] ?? ''))) {
                $candidates[(string)$key] = $needle;
            }
        }
        uksort($candidates, static fn (string $a, string $b): int => [mb_strlen($candidates[$b]), $a] <=> [mb_strlen($candidates[$a]), $b]);
        foreach ($candidates as $key => $needle) {
            if (count($replaced) >= count($unused)) {
                break;
            }
            $where = vr_pages_with($needle, $texts);
            if ($where !== []) {
                $replaced[] = $key;
                $evidence[] = sprintf('in place of a key the pages do not use: %s "%s": found on %s', $key, $needle, implode(', ', $where));
            }
        }
    }
    $left = array_slice($unused, count($replaced));
    $notChecked = $sweep['missing'] !== [] ? '; pages not checked: ' . implode(', ', array_keys($sweep['missing'])) : '';
    if ($missing !== []) {
        return vr_result('FAIL', "the {$locale} text is not on the pages for: " . implode(', ', $missing) . ' (the en_US text is)', $evidence);
    }
    $passed = array_merge($checked, $replaced);
    if ($passed === []) {
        return vr_result('BLOCKED', "no sample key can be checked: the pages show neither the {$locale} nor the en_US text of " . implode(', ', $unused) . ', and no other key text' . $notChecked, $evidence);
    }

    return vr_result('PASS', count($passed) . " key(s) show their {$locale} text: " . implode(', ', $checked)
        . ($replaced !== [] ? '; in place of ' . implode(', ', array_slice($unused, 0, count($replaced))) . ' (not used on the pages): ' . implode(', ', $replaced) : '')
        . ($left !== [] ? '; not used on the pages, no other key found: ' . implode(', ', $left) : '') . $notChecked, $evidence);
}

/** The longest part of a glossary text without its placeholders (`%name%`, `{{ x }}`), as vr_text() gives it. */
function vr_needle(string $translation): string
{
    $segments = preg_split('/%\w+%?|\{\{.*?\}\}/', vr_marker_text($translation)) ?: [];
    usort($segments, static fn (string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));

    return trim($segments[0] ?? '');
}

/**
 * The pages whose text holds the needle as whole words.
 *
 * @param array<string, string> $texts page name => text
 *
 * @return list<string>
 */
function vr_pages_with(string $needle, array $texts): array
{
    $pattern = '/(?<![\p{L}\p{N}])' . preg_quote($needle, '/') . '(?![\p{L}\p{N}])/u';

    return $needle === '' ? [] : array_keys(array_filter($texts, static fn (string $text): bool => preg_match($pattern, $text) === 1));
}

/**
 * .ai-dev/verifier-data.json, or why it cannot be used (missing, not JSON, older than the last rebuild).
 *
 * @return array<string, mixed>|string
 */
function vr_data(array &$ctx): array|string
{
    if (isset($ctx['data'])) {
        return $ctx['data'];
    }
    $command = 'run `cp ' . __DIR__ . '/verifier-data.php .ai-dev/verifier-data.php`, then `script -q /dev/null docker/sdk cli php .ai-dev/verifier-data.php`';
    $path = $ctx['root'] . '/' . VR_DATA;
    if (!is_file($path)) {
        return $ctx['data'] = 'no ' . VR_DATA . ": {$command} (with mutagen, run `mutagen sync flush --all` before this script reads the file)";
    }
    $data = json_decode((string)file_get_contents($path), true);
    if (!is_array($data) || !is_array($data['stores'] ?? null)) {
        return $ctx['data'] = VR_DATA . " is not the JSON of verifier-data.php: {$command}";
    }
    $at = is_string($data['at'] ?? null) ? strtotime($data['at']) : false;
    $at = $at === false ? (int)filemtime($path) : $at;
    $rebuild = vr_last_rebuild($ctx['root']);
    if ($rebuild > 0 && $at < $rebuild) {
        return $ctx['data'] = VR_DATA . ' (' . ($data['at'] ?? 'no time') . ') is older than the last rebuild or data import (' . gmdate('Y-m-d\TH:i:s\Z', $rebuild) . "): {$command}";
    }

    return $ctx['data'] = $data;
}

/** The first errors of verifier-data.json, as one text. */
function vr_data_errors(array $data): string
{
    $errors = array_map('strval', array_filter((array)($data['errors'] ?? []), 'is_scalar'));

    return implode('; ', array_slice($errors, 0, 2));
}

function vr_db(array &$ctx, string $id, ?string $store, ?string $locale): array
{
    $data = vr_data($ctx);
    if (is_string($data)) {
        return vr_result('BLOCKED', $data);
    }
    $evidence = [VR_DATA . ' at ' . (string)($data['at'] ?? '(no time)') . (vr_data_errors($data) !== '' ? '; errors: ' . vr_data_errors($data) : '')];
    $declared = array_column($ctx['setup']['stores'], null, 'name');
    $actual = (array)$data['stores'];
    if ($actual === [] && vr_data_errors($data) !== '') {
        return vr_result('BLOCKED', 'verifier-data.php read no store: ' . vr_data_errors($data), $evidence);
    }
    if ($id === 'db.stores') {
        $missing = array_values(array_diff(array_keys($declared), array_keys($actual)));
        $extra = array_values(array_diff(array_keys($actual), array_keys($declared)));
        $evidence[] = 'stores in the database: ' . implode(', ', array_keys($actual)) . '; declared: ' . implode(', ', array_keys($declared));

        return $missing === [] && $extra === []
            ? vr_result('PASS', 'the database holds exactly the stores ' . implode(', ', array_keys($declared)), $evidence)
            : vr_result('FAIL', 'the stores differ from the setup' . ($missing !== [] ? '; missing: ' . implode(', ', $missing) : '') . ($extra !== [] ? '; not declared: ' . implode(', ', $extra) : ''), $evidence);
    }
    if ($locale === null) {
        $row = $actual[$store] ?? null;
        if (!is_array($row)) {
            return vr_result('FAIL', "store {$store} is not in the database", $evidence);
        }
        $problems = [];
        foreach (['locales', 'currencies'] as $field) {
            $want = $declared[$store][$field];
            $have = array_map('strval', (array)($row[$field] ?? []));
            $evidence[] = "{$field}: database " . implode(', ', $have) . '; declared ' . implode(', ', $want);
            if (array_diff($want, $have) !== [] || array_diff($have, $want) !== []) {
                $problems[] = "{$field} " . (implode(', ', $have) ?: 'none') . ', declared ' . implode(', ', $want);
            }
        }

        return $problems === []
            ? vr_result('PASS', "store {$store} has exactly the locales " . implode(', ', $declared[$store]['locales']) . ' and the currencies ' . implode(', ', $declared[$store]['currencies']), $evidence)
            : vr_result('FAIL', "store {$store}: " . implode('; ', $problems), $evidence);
    }
    $count = $data['search'][$store][$locale] ?? null;
    $evidence[] = "active product documents of {$store} {$locale}: " . ($count === null ? '(no count)' : (string)$count);
    if (!is_numeric($count)) {
        return vr_errors_or_fail($data, "verifier-data.json has no search count for {$store} {$locale}", $evidence);
    }

    return (int)$count > 0
        ? vr_result('PASS', "the search index of {$store} holds {$count} active product document(s) for {$locale}", $evidence)
        : vr_result('FAIL', "the search index of {$store} holds 0 active product documents for {$locale}", $evidence);
}

/** BLOCKED with the errors of verifier-data.json when it has some, else FAIL. */
function vr_errors_or_fail(array $data, string $reason, array $evidence): array
{
    return vr_data_errors($data) !== '' ? vr_result('BLOCKED', $reason . ': ' . vr_data_errors($data), $evidence) : vr_result('FAIL', $reason, $evidence);
}

/**
 * The GET paths of the Glue backend to try: the paths without a parameter of the generated OpenAPI
 * document, else two common resources.
 *
 * @return list<string>
 */
function vr_backend_paths(string $root): array
{
    $spec = $root . '/' . AS_APPS['glue-backend']['specs'][0];
    $paths = is_file($spec) ? as_spec_get_paths((string)file_get_contents($spec)) : [];
    $paths = is_array($paths) ? array_values(array_filter($paths, static fn (string $p): bool => !str_contains($p, '{'))) : [];

    return array_slice($paths !== [] ? $paths : ['/categories', '/customers'], 0, 5);
}

function vr_app(array &$ctx, string $app): array
{
    $login = vr_login($ctx, $app);
    if (!$login['ok']) {
        return vr_result('BLOCKED', $login['reason']);
    }
    $endpoint = sr_endpoint($ctx['deploy'], VA_DEPLOY, SR_LOGINS[$app]['application'], null, null);
    $base = is_array($endpoint) ? $endpoint['url'] : '';
    $evidence = ["logged in as {$login['user']} ({$login['reason']})"];
    if ($app === 'backoffice' || $app === 'merchant-portal') {
        $path = $app === 'backoffice' ? '/product-management/index/table?draw=1&start=0&length=10' : '/dashboard-merchant-portal-gui/dashboard';
        $page = vr_get($ctx, $base . $path, $login['file']);
        $evidence[] = vr_page_line($page);
        if ($page['status'] !== 200 || bo_is_login_url($page['final'], SR_LOGINS[$app]['path'])) {
            return vr_result('FAIL', "{$path} answers " . ($page['error'] ?? 'HTTP ' . $page['status']) . (bo_is_login_url($page['final'], SR_LOGINS[$app]['path']) ? ' on the login page' : '') . " after the login of {$login['user']}", $evidence);
        }
        if ($app === 'merchant-portal') {
            return vr_result('PASS', "{$login['user']} logs in; the dashboard answers 200", $evidence);
        }
        $json = json_decode($page['body'], true);
        $total = is_array($json) ? (int)($json['recordsTotal'] ?? count((array)($json['data'] ?? []))) : 0;
        $evidence[] = "product list: recordsTotal {$total}";

        return $total > 0
            ? vr_result('PASS', "{$login['user']} logs in; the product list holds {$total} product(s)", $evidence)
            : vr_result('FAIL', "{$login['user']} logs in, but the product list is empty", $evidence);
    }
    $token = trim((string)file_get_contents($login['file']));
    $paths = $app === 'glue' ? ['/carts'] : vr_backend_paths($ctx['root']);
    foreach ($paths as $path) {
        if (!sr_host_allowed($ctx['deploy'], $base . $path)) {
            continue;
        }
        $response = as_request($base . $path, ['Authorization: Bearer ' . $token, 'Accept: application/vnd.api+json'], 30, $ctx['insecure']);
        $evidence[] = sprintf('GET %s%s with the token → %s', $base, $path, $response['error'] !== null ? 'no answer (' . $response['error'] . ')' : 'HTTP ' . $response['status']);
        if ($response['status'] === 200) {
            return vr_result('PASS', "the token of {$login['user']} works: {$path} answers 200", $evidence);
        }
    }

    return vr_result('FAIL', "the token of {$login['user']} works on none of " . implode(', ', $paths) . ' (no 200)', $evidence);
}

/**
 * The check of one id, or null when the script does not know it.
 *
 * @return array{verdict: string, reason: string, evidence: list<string>}|null
 */
function vr_check(array &$ctx, string $id): ?array
{
    $parts = explode('.', $id);
    $store = static fn (string $part): ?string => isset($ctx['stores'][$part]) ? $ctx['stores'][$part]['name'] : null;
    $locale = static fn (string $part): ?string => $ctx['locales'][$part] ?? null;
    if ($id === 'db.stores') {
        return vr_db($ctx, $id, null, null);
    }
    if (count($parts) === 3 && $parts[0] === 'db' && $parts[1] === 'store') {
        return $store($parts[2]) === null ? vr_result('BLOCKED', "store {$parts[2]} is not in the setup: write the list again") : vr_db($ctx, $id, $store($parts[2]), null);
    }
    if (count($parts) === 2 && $parts[0] === 'app' && isset(SR_LOGINS[$parts[1]]) && in_array($parts[1], ['backoffice', 'merchant-portal', 'glue', 'glue-backend'], true)) {
        return vr_app($ctx, $parts[1]);
    }
    if (count($parts) === 2 && $parts[0] === 'translation') {
        return $locale($parts[1]) === null ? vr_result('BLOCKED', "{$parts[1]} is not a locale of the setup: write the list again") : vr_translation($ctx, $locale($parts[1]));
    }
    if (count($parts) === 3 && $parts[0] === 'type' && isset(VR_TYPE_MARKERS[$parts[1]])) {
        return $locale($parts[2]) === null ? vr_result('BLOCKED', "{$parts[2]} is not a locale of the setup: write the list again") : vr_type($ctx, $parts[1], $locale($parts[2]));
    }
    if (count($parts) === 3 && $parts[0] === 'pdp-price') {
        return $store($parts[1]) === null ? vr_result('BLOCKED', "store {$parts[1]} is not in the setup: write the list again") : vr_price($ctx, $store($parts[1]), $parts[2]);
    }
    $checks = ['storefront' => 'vr_storefront', 'auth' => 'vr_auth', 'listing' => 'vr_listing_check', 'home-blocks' => 'vr_home_check', 'raw-keys' => 'vr_raw_keys_check'];
    if (count($parts) === 3 && (isset($checks[$parts[0]]) || $parts[0] === 'search')) {
        if ($store($parts[1]) === null || $locale($parts[2]) === null) {
            return vr_result('BLOCKED', "store {$parts[1]} or locale {$parts[2]} is not in the setup: write the list again");
        }
        if ($parts[0] === 'search') {
            return vr_db($ctx, $id, $store($parts[1]), $locale($parts[2]));
        }
        $yves = vr_yves($ctx, $store($parts[1]));
        if (str_starts_with($yves, 'ERROR ')) {
            return vr_result('BLOCKED', substr($yves, 6));
        }

        return $checks[$parts[0]]($ctx, $store($parts[1]), $locale($parts[2]));
    }

    return null;
}

/** Does the check of an id send HTTP requests? */
function vr_needs_http(string $id): bool
{
    return !preg_match('/^(db\.|search\.)/', $id);
}

/**
 * The `## <id>` sections of the detail file.
 *
 * @return array<string, string> id => section text
 */
function vr_read_detail(string $path): array
{
    $sections = [];
    $text = is_file($path) ? (string)file_get_contents($path) : '';
    foreach (preg_split('/^(?=## `)/m', $text) ?: [] as $part) {
        if (preg_match('/^## `([A-Za-z0-9._-]+)`/', $part, $m) === 1) {
            $sections[$m[1]] = rtrim($part) . "\n";
        }
    }

    return $sections;
}

/** @param list<string> $argv */
function vr_main(array $argv): int
{
    $args = array_slice($argv, 1);
    if (array_intersect($args, ['--help', '-h', 'help']) !== []) {
        echo VR_HELP;

        return 0;
    }
    $only = null;
    $insecure = false;
    $allowRemote = false;
    for ($i = 0; $i < count($args); $i++) {
        if ($args[$i] === '--insecure' || $args[$i] === '--allow-remote') {
            $args[$i] === '--insecure' ? $insecure = true : $allowRemote = true;
        } elseif ($args[$i] === '--only' && isset($args[$i + 1]) && trim($args[$i + 1]) !== '') {
            $only = array_values(array_filter(array_map('trim', explode(',', $args[++$i])), 'strlen'));
        } else {
            fwrite(STDERR, "Unknown option or missing value: {$args[$i]}. Usage: php verifier-run.php [--only <id,...>] [--allow-remote] [--insecure]\n");

            return 2;
        }
    }
    $root = (string)realpath((string)getcwd());
    if (!is_file($root . '/' . VA_FILE)) {
        fwrite(STDERR, 'No ' . VA_FILE . ' in ' . $root . ': run `php ' . __DIR__ . "/verifier-acs.php write` from the project root first. Nothing written.\n");

        return 2;
    }
    $owners = va_read_owners((string)file_get_contents($root . '/' . VA_FILE));
    $scriptIds = array_keys(array_filter($owners, static fn (string $owner): bool => $owner === VA_OWNER_SCRIPT));
    $foreign = $only === null ? [] : array_values(array_diff($only, $scriptIds));
    if ($foreign !== []) {
        fwrite(STDERR, '--only names ids that are not script ids of ' . VA_FILE . ': ' . implode(', ', $foreign) . ". Nothing written.\n");

        return 2;
    }
    $setup = va_setup($root);
    if (is_string($setup)) {
        fwrite(STDERR, $setup . ". Nothing written.\n");

        return 2;
    }
    $run = $only ?? $scriptIds;
    $deploy = null;
    if (array_filter($run, 'vr_needs_http') !== []) {
        $deploy = df_load($root, VA_DEPLOY);
        $refusal = $deploy === null ? 'no ' . VA_DEPLOY . ' in the project root' : (is_string($deploy) ? $deploy : sr_remote_refusal($deploy, VA_DEPLOY, $allowRemote));
        if ($refusal !== null) {
            fwrite(STDERR, $refusal . ". Nothing written.\n");

            return 2;
        }
    }
    foreach ([$root . '/.ai-dev', $root . '/' . VR_JSON, $root . '/' . VR_REPORT, $root . '/' . VR_DETAIL] as $path) {
        if (is_link($path)) {
            fwrite(STDERR, "refused: {$path} is a symlink. Nothing written.\n");

            return 2;
        }
    }

    $previous = json_decode((string)@file_get_contents($root . '/' . VR_JSON), true);
    $previousVerdicts = $only !== null && is_array($previous['verdicts'] ?? null) ? $previous['verdicts'] : [];
    $previousDetail = $only !== null ? vr_read_detail($root . '/' . VR_DETAIL) : [];
    $ctx = vr_context($root, is_array($deploy) ? $deploy : null, $setup, $insecure, $allowRemote);
    $verdicts = [];
    $detail = [];
    $unknown = [];
    foreach ($scriptIds as $id) {
        if (!in_array($id, $run, true)) {
            if (isset($previousVerdicts[$id])) {
                $verdicts[$id] = $previousVerdicts[$id];
                $detail[$id] = $previousDetail[$id] ?? "## `{$id}`\n\n- (no detail kept)\n";
            }
            continue;
        }
        $result = vr_check($ctx, $id);
        if ($result === null) {
            $unknown[] = $id;
            continue;
        }
        $at = vr_now();
        $verdicts[$id] = ['verdict' => $result['verdict'], 'reason' => $result['reason'], 'at' => $at];
        $detail[$id] = "## `{$id}`\n\n- {$result['verdict']} at {$at}: {$result['reason']}\n" . implode('', array_map(static fn (string $line): string => '- ' . $line . "\n", $result['evidence']));
    }
    $blocked = array_keys(array_filter($verdicts, static fn (array $v): bool => ($v['verdict'] ?? '') === 'BLOCKED'));
    $forVerifier = array_values(array_unique(array_merge(array_keys(array_filter($owners, static fn (string $owner): bool => $owner !== VA_OWNER_SCRIPT)), $unknown, $blocked)));

    $json = json_encode(['verdicts' => (object)$verdicts, 'forVerifier' => $forVerifier], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
    $report = "# Verifier script verdicts\n\nWritten by `verifier-run.php` from " . VA_FILE . ". Evidence: " . VR_DETAIL . ".\n\n## Verdicts\n\n"
        . implode('', array_map(static fn (string $id, array $v): string => "VERDICT {$id}: {$v['verdict']} {$v['reason']}\n", array_keys($verdicts), $verdicts))
        . "\n## For the verifier\n\nHand these ids to spryker-verifier (owner `verifier`, an id the script does not know, or a script verdict BLOCKED):\n\n"
        . ($forVerifier === [] ? "- none\n" : implode('', array_map(static fn (string $id): string => "- `{$id}`" . (in_array($id, $blocked, true) ? ' (script: BLOCKED)' : (in_array($id, $unknown, true) ? ' (the script does not know this id)' : '')) . "\n", $forVerifier)));
    $detailText = "# Verifier script evidence\n\nWritten by `verifier-run.php`. The HTTP checks read the server-rendered HTML; text that JavaScript adds later is not covered.\n\n" . implode("\n", $detail);
    @mkdir($root . '/.ai-dev', 0777, true);
    foreach ([VR_JSON => $json, VR_REPORT => $report, VR_DETAIL => $detailText] as $file => $contents) {
        if (@file_put_contents($root . '/' . $file, $contents) === false) {
            fwrite(STDERR, "Cannot write {$file}.\n");

            return 2;
        }
    }

    $counts = array_count_values(array_column($verdicts, 'verdict'));
    printf("verifier-run: %d script id(s): %d PASS, %d FAIL, %d BLOCKED%s\n", count($verdicts), $counts['PASS'] ?? 0, $counts['FAIL'] ?? 0, $counts['BLOCKED'] ?? 0, $only !== null ? ' (checked now: ' . implode(', ', $only) . ')' : '');
    foreach ($verdicts as $id => $verdict) {
        if ($verdict['verdict'] !== 'PASS') {
            printf("  %s %s: %s\n", $verdict['verdict'], $id, mb_substr($verdict['reason'], 0, 160));
        }
    }
    printf("For the verifier: %d id(s)%s\nFiles: %s, %s, %s\n", count($forVerifier), $forVerifier === [] ? '' : ': ' . implode(', ', $forVerifier), VR_JSON, VR_REPORT, VR_DETAIL);

    return ($counts['FAIL'] ?? 0) + ($counts['BLOCKED'] ?? 0) === 0 ? 0 : 1;
}

if (realpath($argv[0] ?? '') === __FILE__) {
    exit(vr_main($argv));
}

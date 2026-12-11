<?php

/**
 * The fetcher of the harvest-source-materials skill. It does the fixed part of Pass B: polite parallel
 * fetches with retries, the caps, the hero/supporting asymmetry, image roles in the path, the image cache,
 * the editorial and brand sets, coverage.json, the CSV exports, report.md and the handoff block. The
 * source-specific part (how a listing page and a product page are read) is the adapter source.php in the
 * harvest root; its configuration is harvest.json in the harvest root.
 *
 * Usage:
 *   php harvest.php init --root <dir> --base-url <url> [--customer <name>]   (or --customer without --root)
 *   php harvest.php run --root <dir> [--export-only]
 *   php harvest.php select --root <dir> --file editorial/<file> --beat <NN-slug> --as <what> [--force]
 *   php harvest.php verify --root <dir> [--needs .ai-dev/demo-prep.md]
 *
 * The harvest root is beside the project clone, never inside it: the script refuses a root inside the
 * working folder when that folder is a project (composer.json), and a root under a public/ folder. It
 * writes only inside the harvest root (harvest.log, out/), never into the project, and runs no import.
 *
 * Test seam: SPRYKER_HARVEST_HTTP names a JSON file that maps each URL to {"status", "file" (relative to
 * the JSON file) or "body", "type", "fail" (the first n requests answer 503)}. When it is set the script
 * never uses the network; an unmapped URL answers 404.
 *
 * Only http and https URLs are fetched (also on a redirect), and a fetched file is written only after a
 * check: a readable image (brand files: also a plain SVG or a font) at most fetch.max_file_mb in size.
 *
 * Exit codes: 0 good; 1 anomalies (a failed fetch, a refused URL or file, a hero not found, a cap hit,
 * an adapter error) or a refused select; 2 the script could not run (usage, the root inside the project,
 * no harvest.json or source.php, an invalid configuration).
 */

declare(strict_types=1);

const HV_TEMPLATES = __DIR__ . '/../templates';
const HV_HTTP_ENV = 'SPRYKER_HARVEST_HTTP';
const HV_MAX_LINES = 12;
const HV_DEFAULT_ROLES = [
    '/pack|main|front|product|default|primary/i' => 'main',
    '/life|action|model|mood|look|outfit|campaign/i' => 'action',
    '/back|rear|side/i' => 'secondary',
    '/detail|zoom|close|macro/i' => 'detail',
    '/swatch|colou?r/i' => 'swatch',
];
const HV_IMAGE_TYPES = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif', 'image/svg+xml' => 'svg', 'image/avif' => 'avif', 'image/x-icon' => 'ico', 'image/vnd.microsoft.icon' => 'ico'];
const HV_SCHEMES = ['http', 'https'];
const HV_MAX_REDIRECTS = 5;
const HV_DEFAULT_MAX_FILE_MB = 20;
const HV_FONT_SIGNATURES = ['wOFF', 'wOF2', "\x00\x01\x00\x00", 'OTTO', 'true'];
const HV_PRODUCT_COLUMNS = ['key', 'master', 'variant', 'name', 'colourCode', 'colourName', 'categoryPath', 'priceGross', 'priceNet', 'currency', 'sizeCount', 'imageCount', 'imageMain', 'hero', 'why', 'inherited', 'url'];
const HV_SIZE_COLUMNS = ['key', 'master', 'variant', 'size', 'variantKey', 'available', 'priceGross'];

const HV_HELP = <<<'HELP'
Usage:
  php harvest.php init --root <dir> --base-url <url> [--customer <name>]
  php harvest.php init --customer <name> --base-url <url>      (root: <parent of the project>/<customer>-harvest/)
  php harvest.php run --root <dir> [--export-only]
  php harvest.php select --root <dir> --file editorial/<file> --beat <NN-slug> --as <what> [--force]
  php harvest.php verify --root <dir> [--needs .ai-dev/demo-prep.md]

init    creates the harvest root and writes harvest.json (configuration), source.php (the adapter that
        reads this source's pages), README.md and fetch-list.md from the skill's templates. An existing
        file is kept.
run     reads harvest.json and source.php and fetches: the listings (pages up to
        caps.max_pages_per_listing, supporting masters up to each listing's max_masters), every hero
        (from a listing, else from hero_urls), the product pages, the images, the editorial pages and
        the brand files. Heroes: every colour (caps.hero_colours, 0 = all), each on its own page when
        the adapter marks a variant incomplete. Supporting masters: the default colour in full, extra
        colours up to caps.supporting_colours with imagery only (sizes and prices taken from the default
        colour, inherited=1). Images keep the largest variant (image_size_rewrite), land in
        out/images/<master>/<variant>/<role>-<n>.<ext>, and are not fetched again when the file exists.
        Writes out/products.json, coverage.json, products.csv, sizes.csv, categories.json,
        relations.json, report.md (totals, heroes, anomalies, the handoff block),
        editorial/manifest.csv, brand/source.csv and harvest.log.
        --export-only rebuilds the CSV files, categories.json, relations.json and report.md from
        out/products.json and out/coverage.json without the network.
select  copies one editorial file to out/editorial/selected/<NN-slug>/<what>_<W>x<H>.<ext> and appends
        it to that folder's index.csv with its page and source URL from manifest.csv.
verify  reads the needs list (`## Needs` of --needs, default .ai-dev/demo-prep.md: each `### <id>`
        beat with `products:`, `categories:`, `facets:`, `blocks:`/`strings:` and `imagery:` lines,
        also bold or as list items, items split on `,` and `;`). An item is covered when it equals,
        in lower case with letters and digits only: for a product the name, title, key, SKU or master
        of a record of out/products.json, its master-variant, or a key or SKU of products.csv; for a
        category a name, key, title or path (joined with `>` or `/`) of out/categories.json or of a
        product breadcrumb; for a facet a colour, size, detail, brand or material value of a product
        record; for a block a phrase of whole words in a product,
        category or manifest value; for an image its "what" (without a ratio such as 16:9 or a size
        such as 1600x900) equal to the what of a selected file (<what>_<W>x<H>), a selected folder
        (<NN>-<what>) or a manifest file. Else the item is on the gap list when it equals the name of
        a line of the README `## Gaps` section (any case): the text before the first `:` or dash, or
        the item of `<id> needs <item> — …`. Only these keys are read; every other line is prose. The
        text in brackets after an item is dropped; a facet is `name: values` or `name (values)`. Prints
        the counts and the first uncovered items; the full
        list is out/coverage-check.txt. Exit 0 every item covered or on the gap list,
         1 uncovered items, 2 no needs list, no items or no out/ folder.

URLs in harvest.json: a full http(s) URL is used as it is; listing slugs, hero_urls and editorial pages
are paths below source.base_url + source.storefront, brand URLs paths below source.base_url.

Only http and https URLs are fetched, also on a redirect; a URL with another scheme (from harvest.json or
from a fetched page) costs no request and is an anomaly. A fetched file is written only when it is at
most fetch.max_file_mb (default 20) and, for product and editorial images, a raster image that PHP reads
(JPEG, PNG, GIF, WebP and the other getimagesize() formats); a brand file may also be an SVG without a
script, an event attribute or embedded HTML, or a WOFF, WOFF2, TrueType or OpenType font. A refused file
is an anomaly with the URL and the reason.

The root must be outside the project clone (the working folder, when it has composer.json) and not under
a public/ folder. The script writes only inside the root.

Output: at most 12 lines; the detail is out/report.md, the full log harvest.log.

Exit codes: 0 good; 1 anomalies, a refused select, or uncovered items in verify; 2 the script could not run.

HELP;

// --- adapter helpers (also used by source.php) -----------------------------------------------------

function hv_dom(string $html): DOMXPath
{
    $doc = new DOMDocument();
    $previous = libxml_use_internal_errors(true);
    $doc->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NOWARNING | LIBXML_NOERROR);
    libxml_clear_errors();
    libxml_use_internal_errors($previous);

    return new DOMXPath($doc);
}

/** @return list<array<string, mixed>> every JSON-LD node, @graph entries flattened */
function hv_json_ld(string $html): array
{
    $nodes = [];
    if (preg_match_all('#<script[^>]+type=["\']application/ld\+json["\'][^>]*>(.*?)</script>#si', $html, $m) > 0) {
        foreach ($m[1] as $json) {
            $data = json_decode(html_entity_decode(trim($json)), true);
            if (!is_array($data)) {
                continue;
            }
            $list = isset($data['@graph']) && is_array($data['@graph']) ? $data['@graph'] : (array_is_list($data) ? $data : [$data]);
            foreach ($list as $node) {
                if (is_array($node)) {
                    $nodes[] = $node;
                }
            }
        }
    }

    return $nodes;
}

/** The JSON object after `<marker> =` or inside `<script id="<marker>">`. */
function hv_embedded_json(string $html, string $marker): ?array
{
    if (preg_match('#<script[^>]+id=["\']' . preg_quote($marker, '#') . '["\'][^>]*>(.*?)</script>#si', $html, $m) === 1) {
        $data = json_decode(trim($m[1]), true);

        return is_array($data) ? $data : null;
    }
    $pos = strpos($html, $marker);
    if ($pos === false || ($start = strpos($html, '{', $pos)) === false) {
        return null;
    }
    $depth = 0;
    $inString = false;
    for ($i = $start, $n = strlen($html); $i < $n; $i++) {
        $c = $html[$i];
        if ($inString) {
            if ($c === '\\') {
                $i++;
            } elseif ($c === '"') {
                $inString = false;
            }
        } elseif ($c === '"') {
            $inString = true;
        } elseif ($c === '{') {
            $depth++;
        } elseif ($c === '}' && --$depth === 0) {
            $data = json_decode(substr($html, $start, $i - $start + 1), true);

            return is_array($data) ? $data : null;
        }
    }

    return null;
}

function hv_abs(string $base, string $href): string
{
    $href = trim(html_entity_decode($href));
    if ($href === '' || preg_match('#^[a-z][a-z0-9+.-]*:#i', $href) === 1) {
        return $href;
    }
    $parts = parse_url($base);
    $origin = ($parts['scheme'] ?? 'https') . '://' . ($parts['host'] ?? '') . (isset($parts['port']) ? ':' . $parts['port'] : '');
    if (str_starts_with($href, '//')) {
        return ($parts['scheme'] ?? 'https') . ':' . $href;
    }
    if (str_starts_with($href, '/')) {
        return $origin . $href;
    }
    $path = $parts['path'] ?? '/';
    $dir = str_ends_with($path, '/') ? $path : (dirname($path) === '.' ? '/' : rtrim(dirname($path), '/') . '/');

    return $origin . $dir . $href;
}

// --- HTTP (replaceable through SPRYKER_HARVEST_HTTP) -----------------------------------------------

/** @return array{map: array<string, array<string, mixed>>, dir: string}|null */
function hv_fixture(): ?array
{
    static $fixture = false;
    if ($fixture === false) {
        $file = getenv(HV_HTTP_ENV);
        $fixture = null;
        if (is_string($file) && $file !== '' && is_file($file)) {
            $map = json_decode((string) file_get_contents($file), true);
            $fixture = ['map' => is_array($map) ? $map : [], 'dir' => dirname($file)];
        }
    }

    return $fixture;
}

/**
 * Fetch URLs, a few at a time, with a fixed delay between rounds and retries with backoff.
 *
 * @param list<string> $urls
 * @return array<string, array{status: int, body: string, type: string, error: ?string, attempts: int}>
 */
function hv_fetch(array $urls, array $fetch, array &$state): array
{
    $results = [];
    $queue = [];
    foreach (array_values(array_unique($urls)) as $url) {
        if (hv_scheme_allowed($url)) {
            $queue[] = $url;
            continue;
        }
        $results[$url] = ['status' => 0, 'body' => '', 'type' => '', 'error' => 'refused: only http and https are fetched', 'attempts' => 0, 'refused' => true];
        $state['failed'][] = ['url' => $url, 'status' => 0, 'error' => 'refused scheme'];
        $state['anomalies'][] = "URL refused, only http and https are fetched: {$url}";
        hv_log($state, "REFUSED {$url}");
    }
    $attempts = [];
    $workers = max(1, (int) ($fetch['workers'] ?? 4));
    $delay = max(0, (int) ($fetch['delay_ms'] ?? 400));
    $retries = max(0, (int) ($fetch['retries'] ?? 2));
    while ($queue !== []) {
        $batch = array_splice($queue, 0, $workers);
        $budgetLeft = $state['budget'] - $state['requests'];
        if ($budgetLeft <= 0) {
            foreach (array_merge($batch, $queue) as $url) {
                $results[$url] = ['status' => 0, 'body' => '', 'type' => '', 'error' => 'request budget reached', 'attempts' => $attempts[$url] ?? 0];
            }
            $state['budget_hit'] = true;
            break;
        }
        if (count($batch) > $budgetLeft) {
            $queue = array_merge(array_slice($batch, $budgetLeft), $queue);
            $batch = array_slice($batch, 0, $budgetLeft);
        }
        $state['requests'] += count($batch);
        $answers = hv_fixture() !== null ? hv_fetch_fixture($batch) : hv_fetch_network($batch, $fetch);
        $retry = false;
        foreach ($answers as $url => $answer) {
            $attempts[$url] = ($attempts[$url] ?? 0) + 1;
            $answer['attempts'] = $attempts[$url];
            $transient = $answer['status'] === 0 || $answer['status'] === 429 || $answer['status'] >= 500;
            if ($transient && $attempts[$url] <= $retries) {
                $queue[] = $url;
                $retry = true;
                hv_log($state, "retry {$attempts[$url]}/{$retries} {$answer['status']} {$url}");
                continue;
            }
            $results[$url] = $answer;
            hv_log($state, "GET {$answer['status']} {$url}" . ($answer['error'] !== null ? " ({$answer['error']})" : ''));
        }
        if ($queue !== [] && $delay > 0) {
            usleep(($retry ? $delay * 2 : $delay) * 1000);
        }
    }

    return $results;
}

/** @param list<string> $urls */
function hv_fetch_fixture(array $urls): array
{
    static $served = [];
    $fixture = (array) hv_fixture();
    $answers = [];
    foreach ($urls as $url) {
        $entry = $fixture['map'][$url] ?? null;
        $served[$url] = ($served[$url] ?? 0) + 1;
        if (!is_array($entry)) {
            $answers[$url] = ['status' => 404, 'body' => '', 'type' => 'text/html', 'error' => null];
            continue;
        }
        if (isset($entry['fail']) && $served[$url] <= (int) $entry['fail']) {
            $answers[$url] = ['status' => 503, 'body' => '', 'type' => 'text/html', 'error' => null];
            continue;
        }
        $body = isset($entry['file']) ? (string) @file_get_contents($fixture['dir'] . '/' . $entry['file']) : (string) ($entry['body'] ?? '');
        $answers[$url] = ['status' => (int) ($entry['status'] ?? 200), 'body' => $body, 'type' => (string) ($entry['type'] ?? 'text/html'), 'error' => null];
    }

    return $answers;
}

/** @param list<string> $urls */
function hv_fetch_network(array $urls, array $fetch): array
{
    $headers = ['Accept-Language: ' . ($fetch['language'] ?? 'en'), 'Accept: text/html,application/xhtml+xml,application/json,image/*;q=0.9,*/*;q=0.8'];
    $agent = (string) ($fetch['user_agent'] ?? 'Mozilla/5.0');
    $timeout = max(1, (int) ($fetch['timeout_s'] ?? 20));
    if (!function_exists('curl_multi_init')) {
        return hv_fetch_stream($urls, $fetch);
    }
    $answers = [];
    // HTTP and HTTPS only, for the request and for every redirect.
    $protocols = defined('CURLOPT_PROTOCOLS_STR')
        ? [CURLOPT_PROTOCOLS_STR => 'http,https', CURLOPT_REDIR_PROTOCOLS_STR => 'http,https']
        : [CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS, CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS];
    $multi = curl_multi_init();
    $handles = [];
    foreach ($urls as $url) {
        if (!hv_scheme_allowed($url)) {
            $answers[$url] = ['status' => 0, 'body' => '', 'type' => '', 'error' => 'refused: only http and https are fetched'];
            continue;
        }
        $h = curl_init($url);
        curl_setopt_array($h, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => HV_MAX_REDIRECTS, CURLOPT_TIMEOUT => $timeout, CURLOPT_USERAGENT => $agent, CURLOPT_HTTPHEADER => $headers, CURLOPT_ENCODING => ''] + $protocols);
        curl_multi_add_handle($multi, $h);
        $handles[$url] = $h;
    }
    do {
        $status = curl_multi_exec($multi, $running);
        if ($running) {
            curl_multi_select($multi, 1.0);
        }
    } while ($running && $status === CURLM_OK);
    foreach ($handles as $url => $h) {
        $error = curl_error($h);
        $answers[$url] = ['status' => (int) curl_getinfo($h, CURLINFO_RESPONSE_CODE), 'body' => (string) curl_multi_getcontent($h), 'type' => (string) curl_getinfo($h, CURLINFO_CONTENT_TYPE), 'error' => $error !== '' ? $error : null];
        curl_multi_remove_handle($multi, $h);
    }
    curl_multi_close($multi);

    return $answers;
}

/**
 * The fetch without the curl extension: one URL at a time, redirects followed by hand so that each hop is
 * checked to be http or https.
 *
 * @param list<string> $urls
 */
function hv_fetch_stream(array $urls, array $fetch): array
{
    $headers = ['Accept-Language: ' . ($fetch['language'] ?? 'en'), 'Accept: text/html,application/xhtml+xml,application/json,image/*;q=0.9,*/*;q=0.8', 'User-Agent: ' . (string) ($fetch['user_agent'] ?? 'Mozilla/5.0')];
    $timeout = max(1, (int) ($fetch['timeout_s'] ?? 20));
    $context = stream_context_create(['http' => ['method' => 'GET', 'header' => implode("\r\n", $headers), 'timeout' => $timeout, 'ignore_errors' => true, 'follow_location' => 0]]);
    $answers = [];
    foreach ($urls as $url) {
        $current = $url;
        $answer = ['status' => 0, 'body' => '', 'type' => '', 'error' => 'refused: only http and https are fetched'];
        for ($hop = 0; $hop <= HV_MAX_REDIRECTS && hv_scheme_allowed($current); $hop++) {
            $body = @file_get_contents($current, false, $context);
            $code = 0;
            $type = '';
            $location = null;
            foreach ($http_response_header ?? [] as $line) {
                if (preg_match('#^HTTP/\S+\s+(\d+)#', $line, $m) === 1) {
                    $code = (int) $m[1];
                } elseif (stripos($line, 'content-type:') === 0) {
                    $type = trim(substr($line, 13));
                } elseif (stripos($line, 'location:') === 0) {
                    $location = trim(substr($line, 9));
                }
            }
            $answer = ['status' => $code, 'body' => is_string($body) ? $body : '', 'type' => $type, 'error' => $body === false ? 'request failed' : null];
            if ($code < 300 || $code >= 400 || $location === null) {
                break;
            }
            $current = hv_abs($current, $location);
            $answer = ['status' => $code, 'body' => '', 'type' => '', 'error' => hv_scheme_allowed($current) ? 'too many redirects' : 'refused: a redirect to a scheme other than http or https'];
        }
        $answers[$url] = $answer;
    }

    return $answers;
}

function hv_scheme_allowed(string $url): bool
{
    return in_array(strtolower((string) parse_url($url, PHP_URL_SCHEME)), HV_SCHEMES, true);
}

/**
 * Why a fetched body is not written, or null when it may be written. Product and editorial files must be a
 * raster image that getimagesizefromstring() reads; a brand file may also be an SVG without script or event
 * attributes, or a font (WOFF, WOFF2, TrueType, OpenType). Every file must be at most the size limit.
 */
function hv_refuse_reason(string $body, int $maxBytes, bool $brand): ?string
{
    if (strlen($body) > $maxBytes) {
        return sprintf('larger than %s MB: %d bytes', rtrim(rtrim(number_format($maxBytes / 1048576, 3, '.', ''), '0'), '.'), strlen($body));
    }
    if (@getimagesizefromstring($body) !== false) {
        return null;
    }
    if (!$brand) {
        return 'not a readable image';
    }
    if (in_array(substr($body, 0, 4), HV_FONT_SIGNATURES, true)) {
        return null;
    }
    if (preg_match('/^\s*(<\?xml[^>]*>\s*)?(<!--.*?-->\s*)*(<!DOCTYPE[^>]*>\s*)?<svg[\s>]/si', $body) === 1) {
        if (preg_match('/<script|\son[a-z]+\s*=|javascript:|<foreignObject/i', $body) === 1) {
            return 'an SVG with a script, an event attribute or embedded HTML';
        }

        return null;
    }

    return 'not an image, an SVG or a font';
}

/** Record a failed fetch, unless hv_fetch() already recorded it as a refused URL. */
function hv_failed(array &$state, string $what, string $url, array $answer): void
{
    if ($answer['refused'] ?? false) {
        return;
    }
    $state['failed'][] = ['url' => $url, 'status' => $answer['status'] ?? 0, 'error' => $answer['error'] ?? null];
    $state['anomalies'][] = "{$what} " . ($answer['status'] ?? 0) . " {$url}";
}

/** Record a fetched file that is not written. */
function hv_refused_file(array &$state, string $what, string $url, string $reason): void
{
    $state['failed'][] = ['url' => $url, 'status' => 200, 'error' => "refused: {$reason}"];
    $state['anomalies'][] = "{$what} refused ({$reason}): {$url}";
}

// --- small helpers ---------------------------------------------------------------------------------

function hv_fail(string $message): int
{
    fwrite(STDERR, $message . "\n");

    return 2;
}

function hv_log(array &$state, string $line): void
{
    $state['log'][] = date('H:i:s') . ' ' . $line;
}

/** A path part that keeps the source's own id: only characters outside [A-Za-z0-9._-] are replaced. */
function hv_part(string $value): string
{
    $part = trim((string) preg_replace('/[^A-Za-z0-9._-]+/', '-', $value), '-.');

    return $part === '' ? 'x' : substr($part, 0, 80);
}

function hv_slug(string $value): string
{
    $slug = strtolower(trim((string) preg_replace('/[^A-Za-z0-9]+/', '-', $value), '-'));

    return $slug === '' ? 'x' : substr($slug, 0, 80);
}

/** Write a file under the harvest root; the relative path never leaves it. */
function hv_write(string $root, string $rel, string $content): void
{
    if (str_contains($rel, '..') || str_starts_with($rel, '/')) {
        throw new RuntimeException("refused path {$rel}");
    }
    @mkdir(dirname($root . '/' . $rel), 0777, true);
    file_put_contents($root . '/' . $rel, $content);
}

/** @param list<array<string, scalar|null>> $rows */
function hv_csv(array $columns, array $rows): string
{
    $handle = fopen('php://temp', 'r+');
    fputcsv($handle, $columns, ',', '"', '');
    foreach ($rows as $row) {
        fputcsv($handle, array_map(static fn (string $c): string => (string) ($row[$c] ?? ''), $columns), ',', '"', '');
    }
    rewind($handle);
    $csv = (string) stream_get_contents($handle);
    fclose($handle);

    return $csv;
}

/** @return list<array<string, string>> */
function hv_read_csv(string $file): array
{
    if (!is_file($file)) {
        return [];
    }
    $handle = fopen($file, 'r');
    $header = fgetcsv($handle, null, ',', '"', '');
    $rows = [];
    while (is_array($header) && ($line = fgetcsv($handle, null, ',', '"', '')) !== false) {
        if ($line !== [null]) {
            $rows[] = array_combine($header, array_pad($line, count($header), ''));
        }
    }
    fclose($handle);

    return $rows;
}

function hv_extension(string $url, string $type): string
{
    $type = strtolower(trim(explode(';', $type)[0]));
    if (isset(HV_IMAGE_TYPES[$type])) {
        return HV_IMAGE_TYPES[$type];
    }
    $ext = strtolower(pathinfo((string) parse_url($url, PHP_URL_PATH), PATHINFO_EXTENSION));

    return in_array($ext, ['jpg', 'jpeg', 'png', 'webp', 'gif', 'svg', 'avif', 'ico'], true) ? ($ext === 'jpeg' ? 'jpg' : $ext) : 'jpg';
}

function hv_largest(string $url, array $rewrites): string
{
    foreach ($rewrites as $rule) {
        if (isset($rule['pattern'], $rule['replacement']) && @preg_match((string) $rule['pattern'], '') !== false) {
            $url = (string) preg_replace((string) $rule['pattern'], (string) $rule['replacement'], $url);
        }
    }

    return $url;
}

function hv_role(array $image, array $roles): string
{
    if (isset($image['role']) && is_string($image['role']) && $image['role'] !== '') {
        return hv_slug($image['role']);
    }
    $label = (string) ($image['label'] ?? '');
    foreach ($roles + HV_DEFAULT_ROLES as $pattern => $role) {
        if (@preg_match((string) $pattern, $label) === 1) {
            return (string) $role;
        }
    }

    return 'other';
}

/** Resolve . and .. in an absolute path without touching the file system. */
function hv_normalize(string $path): string
{
    $parts = [];
    foreach (explode('/', $path) as $part) {
        if ($part === '' || $part === '.') {
            continue;
        }
        if ($part === '..') {
            array_pop($parts);
        } else {
            $parts[] = $part;
        }
    }

    return '/' . implode('/', $parts);
}

/**
 * Resolve the root and refuse one inside the project or under public/.
 *
 * @return array{root: ?string, error: ?string}
 */
function hv_root(?string $rootOption, ?string $customer, bool $create): array
{
    $cwd = (string) realpath((string) getcwd());
    $project = is_file($cwd . '/composer.json') ? $cwd : null;
    if ($rootOption === null) {
        if ($customer === null) {
            return ['root' => null, 'error' => 'give --root <dir> (or, for init, --customer <name>)'];
        }
        if ($project === null) {
            return ['root' => null, 'error' => '--customer without --root needs the project clone as the working folder (composer.json): the root is <parent of the clone>/<customer>-harvest/'];
        }
        $rootOption = dirname($project) . '/' . hv_slug($customer) . '-harvest';
    }
    $path = hv_normalize(str_starts_with($rootOption, '/') ? $rootOption : $cwd . '/' . $rootOption);
    // Check before anything is created: a root inside the project or under public/ is never made.
    foreach ([$path, (string) realpath(dirname($path)) . '/' . basename($path)] as $candidate) {
        if ($project !== null && ($candidate === $project || str_starts_with($candidate . '/', $project . '/'))) {
            return ['root' => null, 'error' => "the harvest root {$candidate} is inside the project clone {$project}: put it beside the clone, e.g. " . dirname($project) . '/<customer>-harvest'];
        }
        if (preg_match('#/public(/|$)#', $candidate) === 1) {
            return ['root' => null, 'error' => "the harvest root {$candidate} is under a public/ folder: put it beside the project clone"];
        }
    }
    if ($create) {
        @mkdir($path, 0777, true);
    }
    $real = realpath($path);
    if ($real === false || !is_dir($real)) {
        return ['root' => null, 'error' => "no harvest root {$rootOption}"];
    }
    if ($project !== null && ($real === $project || str_starts_with($real . '/', $project . '/'))) {
        return ['root' => null, 'error' => "the harvest root {$real} is inside the project clone {$project}: put it beside the clone"];
    }

    return ['root' => $real, 'error' => null];
}

/**
 * @param list<string> $lines
 */
function hv_print(array $lines): void
{
    if (count($lines) > HV_MAX_LINES) {
        $more = count($lines) - (HV_MAX_LINES - 1);
        $lines = array_slice($lines, 0, HV_MAX_LINES - 1);
        $lines[] = "… {$more} more line(s) in out/report.md";
    }
    echo implode("\n", $lines) . "\n";
}

// --- init ------------------------------------------------------------------------------------------

function hv_mode_init(string $root, ?string $baseUrl, ?string $customer): int
{
    if ($baseUrl === null || preg_match('#^https?://[^/\s]+#', $baseUrl) !== 1) {
        return hv_fail('init needs --base-url http(s)://…');
    }
    $parts = parse_url($baseUrl);
    $customer ??= (string) preg_replace('/^www\./', '', (string) ($parts['host'] ?? 'customer'));
    $values = [
        '{{BASE_URL}}' => rtrim(($parts['scheme'] ?? 'https') . '://' . ($parts['host'] ?? '') . (isset($parts['port']) ? ':' . $parts['port'] : ''), '/'),
        '{{STOREFRONT}}' => (string) ($parts['path'] ?? ''),
        '{{LANGUAGE}}' => '', '{{CURRENCY}}' => '', '{{TAX_BASIS}}' => '',
        '{{CUSTOMER}}' => $customer, '{{ROOT}}' => $root,
    ];
    $written = [];
    $kept = [];
    foreach (['harvest.json' => 'harvest.json.tpl', 'source.php' => 'source.php.tpl', 'README.md' => 'README.md.tpl', 'fetch-list.md' => 'fetch-list.md.tpl'] as $file => $template) {
        if (is_file("{$root}/{$file}")) {
            $kept[] = $file;
            continue;
        }
        hv_write($root, $file, strtr((string) file_get_contents(HV_TEMPLATES . '/' . $template), $values));
        $written[] = $file;
    }
    @mkdir("{$root}/out", 0777, true);
    hv_print([
        "harvest root: {$root} (outside the project clone; use it literally from now on)",
        'written: ' . ($written === [] ? 'none' : implode(', ', $written)) . ($kept === [] ? '' : '; kept: ' . implode(', ', $kept)),
        'next: the survey into README.md, the fetch list into fetch-list.md and harvest.json, the page reading into source.php; then run',
    ]);

    return 0;
}

// --- run -------------------------------------------------------------------------------------------

/**
 * @return array{config: array, adapter: array}|string
 */
function hv_load(string $root, bool $needAdapter): array|string
{
    $config = json_decode((string) @file_get_contents("{$root}/harvest.json"), true);
    if (!is_array($config)) {
        return "no valid harvest.json in {$root} (run init)";
    }
    $base = (string) ($config['source']['base_url'] ?? '');
    if (preg_match('#^https?://[^/\s]+#', $base) !== 1) {
        return 'harvest.json: source.base_url is not an http(s) URL';
    }
    foreach (['heroes', 'hero_urls', 'caps', 'roles', 'fetch'] as $key) {
        if (isset($config[$key]) && !is_array($config[$key])) {
            return "harvest.json: {$key} is not an object";
        }
    }
    foreach (['listings', 'image_size_rewrite', 'brand', 'skipped'] as $key) {
        if (isset($config[$key]) && !array_is_list((array) $config[$key])) {
            return "harvest.json: {$key} is not a list";
        }
    }
    $adapter = [];
    if ($needAdapter) {
        if (!is_file("{$root}/source.php")) {
            return "no source.php in {$root} (run init)";
        }
        $adapter = require "{$root}/source.php";
        if (!is_array($adapter) || !is_callable($adapter['listing'] ?? null) || !is_callable($adapter['product'] ?? null)) {
            return 'source.php must return [\'listing\' => callable, \'product\' => callable] (\'editorial\' optional)';
        }
    }

    return ['config' => $config, 'adapter' => $adapter];
}

/** An absolute URL as it is; a path below the storefront path (or, $storefront false, below the origin). */
function hv_url(array $config, string $pathOrUrl, bool $storefront = true): string
{
    if (preg_match('#^https?://#', $pathOrUrl) === 1) {
        return $pathOrUrl;
    }
    $base = rtrim((string) $config['source']['base_url'], '/');
    $front = $storefront ? trim((string) ($config['source']['storefront'] ?? ''), '/') : '';

    return $base . ($front !== '' && !str_starts_with(ltrim($pathOrUrl, '/'), $front) ? '/' . $front : '') . '/' . ltrim($pathOrUrl, '/');
}

/** Run an adapter function; an exception or a wrong shape is an anomaly, not a crash. */
function hv_call(array &$state, callable $fn, string $html, string $url, string $what): mixed
{
    try {
        return $fn($html, $url);
    } catch (Throwable $e) {
        $state['anomalies'][] = "adapter {$what} failed on {$url}: " . $e->getMessage();

        return null;
    }
}

function hv_mode_run(string $root, bool $exportOnly): int
{
    $loaded = hv_load($root, !$exportOnly);
    if (is_string($loaded)) {
        return hv_fail($loaded);
    }
    $config = $loaded['config'];
    if ($exportOnly) {
        $products = json_decode((string) @file_get_contents("{$root}/out/products.json"), true);
        $coverage = json_decode((string) @file_get_contents("{$root}/out/coverage.json"), true);
        if (!is_array($products) || !is_array($coverage)) {
            return hv_fail('--export-only needs out/products.json and out/coverage.json from an earlier run');
        }
        $lines = hv_export($root, $config, $products, $coverage);
        hv_print(array_merge(['export only: no network request'], $lines));

        return ($coverage['anomalies'] ?? []) === [] ? 0 : 1;
    }

    $adapter = $loaded['adapter'];
    $caps = $config['caps'] ?? [];
    $fetch = ($config['fetch'] ?? []) + ['language' => (string) ($config['source']['language'] ?? 'en')];
    $state = ['requests' => 0, 'budget' => max(1, (int) ($caps['request_budget'] ?? 500)), 'budget_hit' => false, 'log' => [], 'anomalies' => [], 'failed' => [], 'caps_hit' => []];
    $heroes = (array) ($config['heroes'] ?? []);
    $heroUrls = (array) ($config['hero_urls'] ?? []);
    $maxPages = max(1, (int) ($caps['max_pages_per_listing'] ?? 3));
    $maxFileMb = (float) ($config['fetch']['max_file_mb'] ?? HV_DEFAULT_MAX_FILE_MB);
    $maxBytes = (int) round(($maxFileMb > 0 ? $maxFileMb : HV_DEFAULT_MAX_FILE_MB) * 1048576);
    hv_log($state, "run {$root} — base {$config['source']['base_url']}");

    // 1. Listings.
    $masters = [];
    $listingCoverage = [];
    foreach ((array) ($config['listings'] ?? []) as $listing) {
        $slug = (string) ($listing['slug'] ?? '');
        $max = (int) ($listing['max_masters'] ?? 0);
        $url = hv_url($config, $slug);
        $pages = 0;
        $seen = [];
        $taken = 0;
        while ($url !== null && $pages < $maxPages) {
            $answer = hv_fetch([$url], $fetch, $state)[$url];
            $pages++;
            if ($answer['status'] !== 200) {
                if (!($answer['refused'] ?? false)) {
                    $state['failed'][] = ['url' => $url, 'status' => $answer['status'], 'error' => $answer['error']];
                }
                break;
            }
            $result = hv_call($state, $adapter['listing'], $answer['body'], $url, 'listing');
            if (!is_array($result) || !is_array($result['masters'] ?? null)) {
                break;
            }
            foreach ($result['masters'] as $m) {
                $id = (string) ($m['id'] ?? '');
                if ($id === '' || isset($seen[$id])) {
                    continue;
                }
                $seen[$id] = true;
                $isHero = isset($heroes[$id]);
                if ($isHero || $max === 0 || $taken < $max) {
                    $masters[$id] ??= ['id' => $id, 'url' => (string) ($m['url'] ?? ''), 'listing' => $slug, 'hero' => $isHero];
                    $taken += $isHero ? 0 : 1;
                } else {
                    $state['caps_hit']["max_masters {$slug}"] = ($state['caps_hit']["max_masters {$slug}"] ?? 0) + 1;
                }
            }
            $next = isset($result['next']) && is_string($result['next']) && $result['next'] !== '' ? $result['next'] : null;
            if ($next !== null && $pages >= $maxPages) {
                $state['caps_hit']['max_pages_per_listing'] = ($state['caps_hit']['max_pages_per_listing'] ?? 0) + 1;
            }
            $url = $next;
        }
        $listingCoverage[] = ['slug' => $slug, 'pages' => $pages, 'masters_seen' => count($seen), 'masters_taken' => $taken, 'why' => (string) ($listing['why'] ?? '')];
    }
    foreach ($heroes as $id => $why) {
        $id = (string) $id;
        if (isset($masters[$id])) {
            continue;
        }
        if (isset($heroUrls[$id])) {
            $masters[$id] = ['id' => $id, 'url' => hv_url($config, (string) $heroUrls[$id]), 'listing' => 'hero_urls', 'hero' => true];
            $state['anomalies'][] = "hero {$id} not in any configured listing — fetched from hero_urls";
        } else {
            $state['anomalies'][] = "hero {$id} not found: in no configured listing and not in hero_urls";
        }
    }

    // 2. Product pages, and the own pages of incomplete variants.
    $records = [];
    $visited = [];
    $pages = hv_fetch(array_values(array_filter(array_column($masters, 'url'))), $fetch, $state);
    $heroCap = max(0, (int) ($caps['hero_colours'] ?? 0));
    $supportCap = max(1, (int) ($caps['supporting_colours'] ?? 1));
    foreach ($masters as $id => $master) {
        $answer = $pages[$master['url']] ?? ['status' => 0, 'error' => 'no URL', 'body' => ''];
        if ($answer['status'] !== 200) {
            hv_failed($state, 'product page', $master['url'], $answer);
            continue;
        }
        $product = hv_call($state, $adapter['product'], $answer['body'], $master['url'], 'product');
        if (!is_array($product) || !is_array($product['variants'] ?? null) || $product['variants'] === []) {
            $state['anomalies'][] = "product page did not parse: {$master['url']}";
            continue;
        }
        $visited[] = $master['url'];
        $variants = array_values($product['variants']);
        $cap = $master['hero'] ? $heroCap : $supportCap;
        if ($cap > 0 && count($variants) > $cap) {
            $state['caps_hit'][$master['hero'] ? 'hero_colours' : 'supporting_colours'] = ($state['caps_hit'][$master['hero'] ? 'hero_colours' : 'supporting_colours'] ?? 0) + 1;
            $variants = array_slice($variants, 0, $cap);
        }
        $own = [];
        foreach ($variants as $i => $variant) {
            if (($variant['complete'] ?? true) === false && is_string($variant['url'] ?? null) && $variant['url'] !== '') {
                $own[$i] = hv_abs($master['url'], $variant['url']);
            }
        }
        $ownPages = $own === [] ? [] : hv_fetch(array_values($own), $fetch, $state);
        foreach ($own as $i => $url) {
            $a = $ownPages[$url] ?? ['status' => 0];
            if ($a['status'] !== 200) {
                hv_failed($state, 'variant page', $url, $a);
                continue;
            }
            $visited[] = $url;
            $page = hv_call($state, $adapter['product'], $a['body'], $url, 'product');
            foreach ((array) ($page['variants'] ?? []) as $candidate) {
                if ((string) ($candidate['code'] ?? '') === (string) ($variants[$i]['code'] ?? '')) {
                    $variants[$i] = array_merge($variants[$i], array_filter($candidate, static fn ($v): bool => $v !== null && $v !== [] && $v !== ''));
                    break;
                }
            }
        }
        $default = $variants[0];
        foreach ($variants as $i => $variant) {
            $inherited = !$master['hero'] && $i > 0;
            if ($inherited) {
                $variant['sizes'] = $default['sizes'] ?? [];
                $variant['price_gross'] = $default['price_gross'] ?? null;
                $variant['price_net'] = $default['price_net'] ?? null;
                $variant['currency'] = $default['currency'] ?? null;
            }
            $records[] = [
                'master' => $id,
                'variant' => (string) ($variant['code'] ?? ''),
                'name' => (string) ($product['name'] ?? ''),
                'colourName' => (string) ($variant['name'] ?? ''),
                'breadcrumb' => array_values(array_map('strval', (array) ($product['breadcrumb'] ?? []))),
                'copy' => (string) ($product['copy'] ?? ''),
                'details' => (array) ($product['details'] ?? []),
                'related' => array_values(array_map('strval', (array) ($product['related'] ?? []))),
                'price_gross' => isset($variant['price_gross']) ? (float) $variant['price_gross'] : null,
                'price_net' => isset($variant['price_net']) ? (float) $variant['price_net'] : null,
                'currency' => (string) ($variant['currency'] ?? ($config['source']['currency'] ?? '')),
                'sizes' => array_values((array) ($variant['sizes'] ?? [])),
                'images' => array_values((array) ($variant['images'] ?? [])),
                'hero' => $master['hero'],
                'why' => $master['hero'] ? (string) $heroes[$id] : (string) $master['listing'],
                'inherited' => $inherited,
                'url' => hv_abs($master['url'], (string) ($variant['url'] ?? $product['url'] ?? $master['url'])),
            ];
        }
    }

    // 3. Images: largest variant, role in the path, cached by destination.
    $imageCap = max(0, (int) ($caps['images_per_role'] ?? 6));
    $rewrites = (array) ($config['image_size_rewrite'] ?? []);
    $roles = (array) ($config['roles'] ?? []);
    $wanted = [];
    $cached = 0;
    foreach ($records as $r => $record) {
        $count = [];
        $kept = [];
        foreach ($record['images'] as $image) {
            $sourceUrl = (string) ($image['url'] ?? '');
            if ($sourceUrl === '') {
                continue;
            }
            $role = hv_role($image, $roles);
            $count[$role] = ($count[$role] ?? 0) + 1;
            if ($imageCap > 0 && $count[$role] > $imageCap) {
                $state['caps_hit']['images_per_role'] = ($state['caps_hit']['images_per_role'] ?? 0) + 1;
                continue;
            }
            $fetchUrl = hv_largest($sourceUrl, $rewrites);
            $dir = 'out/images/' . hv_part($record['master']) . ($record['variant'] !== '' ? '/' . hv_part($record['variant']) : '');
            $base = "{$dir}/{$role}-{$count[$role]}";
            $existing = glob("{$root}/{$base}.*") ?: [];
            $existing = array_values(array_filter($existing, static fn (string $f): bool => filesize($f) > 0));
            $entry = ['label' => (string) ($image['label'] ?? ''), 'role' => $role, 'source_url' => $sourceUrl, 'fetched_url' => $fetchUrl, 'path' => null];
            if ($existing !== []) {
                $entry['path'] = substr($existing[0], strlen($root) + 1);
                $cached++;
            } else {
                $wanted[$fetchUrl][] = [$r, count($kept), $base];
            }
            $kept[] = $entry;
        }
        $records[$r]['images'] = $kept;
    }
    $fetched = 0;
    $answers = $wanted === [] ? [] : hv_fetch(array_keys($wanted), $fetch, $state);
    foreach ($wanted as $url => $targets) {
        $a = $answers[$url] ?? ['status' => 0, 'error' => 'not fetched', 'body' => '', 'type' => ''];
        if ($a['status'] !== 200 || $a['body'] === '') {
            hv_failed($state, 'image', $url, $a);
            continue;
        }
        $reason = hv_refuse_reason($a['body'], $maxBytes, false);
        if ($reason !== null) {
            hv_refused_file($state, 'image', $url, $reason);
            continue;
        }
        foreach ($targets as [$r, $i, $base]) {
            $rel = $base . '.' . hv_extension($url, (string) $a['type']);
            hv_write($root, $rel, $a['body']);
            $records[$r]['images'][$i]['path'] = $rel;
            $fetched++;
        }
    }

    // 4. Editorial pages and brand files.
    $editorial = (array) ($config['editorial'] ?? []);
    $manifest = hv_read_csv("{$root}/out/editorial/manifest.csv");
    $known = array_column($manifest, 'file', 'url');
    $editorialVisited = [];
    $editorialStored = 0;
    $editorialSmall = 0;
    $minWidth = max(0, (int) ($editorial['min_width'] ?? 800));
    $perPage = max(1, (int) ($editorial['max_per_page'] ?? 12));
    foreach ((array) ($editorial['pages'] ?? []) as $page) {
        $url = hv_url($config, (string) ($page['url'] ?? '/'));
        $a = hv_fetch([$url], $fetch, $state)[$url];
        if ($a['status'] !== 200) {
            hv_failed($state, 'editorial page', $url, $a);
            continue;
        }
        $editorialVisited[] = $url;
        $images = is_callable($adapter['editorial'] ?? null) ? (array) hv_call($state, $adapter['editorial'], $a['body'], $url, 'editorial') : hv_page_images($a['body'], $url);
        $images = array_slice(array_values(array_unique(array_map(static fn ($i): string => hv_largest(is_array($i) ? (string) ($i['url'] ?? '') : (string) $i, $rewrites), $images))), 0, $perPage + 1);
        if (count($images) > $perPage) {
            $state['caps_hit']['editorial max_per_page'] = ($state['caps_hit']['editorial max_per_page'] ?? 0) + 1;
            $images = array_slice($images, 0, $perPage);
        }
        $todo = array_values(array_filter($images, static fn (string $u): bool => $u !== '' && !isset($known[$u])));
        $got = $todo === [] ? [] : hv_fetch($todo, $fetch, $state);
        $n = count(array_filter($manifest, static fn (array $row): bool => $row['page'] === $url));
        foreach ($todo as $imageUrl) {
            $g = $got[$imageUrl] ?? ['status' => 0];
            if ($g['status'] !== 200 || ($g['body'] ?? '') === '') {
                hv_failed($state, 'editorial image', $imageUrl, $g);
                continue;
            }
            $reason = hv_refuse_reason($g['body'], $maxBytes, false);
            if ($reason !== null) {
                hv_refused_file($state, 'editorial image', $imageUrl, $reason);
                continue;
            }
            $size = (array) getimagesizefromstring($g['body']);
            if ($size[0] < $minWidth) {
                $editorialSmall++;
                continue;
            }
            $n++;
            $rel = 'out/editorial/' . hv_slug((string) (parse_url($url, PHP_URL_PATH) ?: 'home')) . '-' . sprintf('%02d', $n) . '.' . hv_extension($imageUrl, (string) $g['type']);
            hv_write($root, $rel, $g['body']);
            $manifest[] = ['file' => substr($rel, strlen('out/editorial/')), 'page' => $url, 'url' => $imageUrl, 'width' => (string) $size[0], 'height' => (string) $size[1], 'why' => (string) ($page['why'] ?? '')];
            $known[$imageUrl] = true;
            $editorialStored++;
        }
    }
    if ($manifest !== []) {
        hv_write($root, 'out/editorial/manifest.csv', hv_csv(['file', 'page', 'url', 'width', 'height', 'why'], $manifest));
    }
    $brandRows = [];
    foreach ((array) ($config['brand'] ?? []) as $item) {
        $url = hv_url($config, (string) ($item['url'] ?? ''), false);
        $as = basename((string) ($item['as'] ?? basename((string) parse_url($url, PHP_URL_PATH))));
        if ($as === '' || $as === '.' || $as === '..') {
            continue;
        }
        if (!is_file("{$root}/out/brand/{$as}") || filesize("{$root}/out/brand/{$as}") === 0) {
            $a = hv_fetch([$url], $fetch, $state)[$url];
            if ($a['status'] !== 200 || $a['body'] === '') {
                hv_failed($state, 'brand file', $url, $a);
                continue;
            }
            $reason = hv_refuse_reason($a['body'], $maxBytes, true);
            if ($reason !== null) {
                hv_refused_file($state, 'brand file', $url, $reason);
                continue;
            }
            hv_write($root, "out/brand/{$as}", $a['body']);
        }
        $brandRows[] = ['file' => $as, 'url' => $url, 'why' => (string) ($item['why'] ?? '')];
    }
    if ($brandRows !== []) {
        hv_write($root, 'out/brand/source.csv', hv_csv(['file', 'url', 'why'], $brandRows));
    }

    // 5. Coverage, products.json, exports.
    if ($state['budget_hit']) {
        $state['caps_hit']['request_budget'] = 1;
    }
    foreach ($state['caps_hit'] as $cap => $times) {
        $state['anomalies'][] = "cap hit: {$cap} ({$times}x) — the harvest stops covering the source there";
    }
    $capList = [];
    foreach (['max_pages_per_listing' => $maxPages, 'hero_colours' => $heroCap, 'supporting_colours' => $supportCap, 'images_per_role' => $imageCap, 'request_budget' => $state['budget']] as $name => $value) {
        $capList[] = ['name' => $name, 'value' => $value, 'hit' => isset($state['caps_hit'][$name])];
    }
    foreach ((array) ($config['listings'] ?? []) as $listing) {
        $name = 'max_masters ' . (string) ($listing['slug'] ?? '');
        $capList[] = ['name' => $name, 'value' => (int) ($listing['max_masters'] ?? 0), 'hit' => isset($state['caps_hit'][$name])];
    }
    $capList[] = ['name' => 'editorial max_per_page', 'value' => $perPage, 'hit' => isset($state['caps_hit']['editorial max_per_page'])];
    $coverage = [
        'source' => [
            'base_url' => (string) $config['source']['base_url'],
            'storefront' => (string) ($config['source']['storefront'] ?? ''),
            'language' => (string) ($config['source']['language'] ?? ''),
            'currency' => (string) ($config['source']['currency'] ?? ''),
            'tax_basis' => (string) ($config['source']['tax_basis'] ?? ''),
            'date' => date('Y-m-d'),
        ],
        'visited' => ['listings' => $listingCoverage, 'products' => array_values(array_unique($visited)), 'editorial' => $editorialVisited],
        'caps' => $capList,
        'fetch_asymmetry' => 'heroes: every colour (cap ' . ($heroCap === 0 ? 'none' : $heroCap) . '), each with sizes, prices and every image role; supporting masters: the default colour in full, up to ' . $supportCap . ' colour(s), extra colours imagery only with the default colour\'s sizes and prices',
        'margin' => (string) ($config['margin'] ?? ''),
        'skipped' => array_values((array) ($config['skipped'] ?? [])),
        'failed' => $state['failed'],
        'anomalies' => $state['anomalies'],
        'requests' => $state['requests'],
        'images' => ['fetched' => $fetched, 'cached' => $cached],
        'editorial' => ['stored' => $editorialStored, 'below_min_width' => $editorialSmall, 'min_width' => $minWidth],
        'brand' => count($brandRows),
    ];
    hv_write($root, 'out/products.json', (string) json_encode($records, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
    hv_write($root, 'out/coverage.json', (string) json_encode($coverage, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
    $exportLines = hv_export($root, $config, $records, $coverage);
    hv_write($root, 'harvest.log', implode("\n", $state['log']) . "\n");

    $heroIds = array_keys($heroes);
    $found = array_values(array_filter($heroIds, static fn ($id): bool => isset($masters[(string) $id])));
    $lines = [
        'harvest: ' . count($masters) . ' master(s), ' . count($records) . ' record(s), ' . array_sum(array_map(static fn (array $r): int => count($r['sizes']), $records)) . " size row(s), images {$fetched} fetched + {$cached} cached — root {$root}",
        'heroes: ' . count($found) . ' of ' . count($heroIds) . ' found' . (count($found) < count($heroIds) ? ' (missing: ' . implode(', ', array_diff(array_map('strval', $heroIds), array_map('strval', $found))) . ')' : ''),
        "editorial: {$editorialStored} file(s) from " . count($editorialVisited) . " page(s), {$editorialSmall} below {$minWidth} px skipped; brand: " . count($brandRows) . ' file(s)',
        "requests: {$state['requests']} of budget {$state['budget']}",
        ...$exportLines,
    ];
    if ($state['anomalies'] !== []) {
        array_splice($lines, 4, 0, ['anomalies: ' . count($state['anomalies']) . ' — first: ' . $state['anomalies'][0] . ' (all in out/report.md; read each one)']);
    }
    $lines[] = 'log: ' . $root . '/harvest.log';
    hv_print($lines);

    return $state['anomalies'] === [] ? 0 : 1;
}

/** @return list<string> image URLs of a page: img src/srcset (largest), picture source, og:image */
function hv_page_images(string $html, string $url): array
{
    $xpath = hv_dom($html);
    $found = [];
    foreach ($xpath->query('//meta[@property="og:image"]/@content') ?: [] as $attr) {
        $found[] = hv_abs($url, $attr->nodeValue ?? '');
    }
    foreach ($xpath->query('//img | //picture/source') ?: [] as $node) {
        if (!$node instanceof DOMElement) {
            continue;
        }
        $srcset = $node->getAttribute('srcset') ?: $node->getAttribute('data-srcset');
        if ($srcset !== '') {
            $best = null;
            $bestWidth = -1;
            foreach (explode(',', $srcset) as $candidate) {
                $parts = preg_split('/\s+/', trim($candidate)) ?: [];
                $width = isset($parts[1]) ? (int) $parts[1] : 0;
                if (($parts[0] ?? '') !== '' && $width > $bestWidth) {
                    [$best, $bestWidth] = [$parts[0], $width];
                }
            }
            if ($best !== null) {
                $found[] = hv_abs($url, $best);
                continue;
            }
        }
        $src = $node->getAttribute('src') ?: $node->getAttribute('data-src');
        if ($src !== '' && !str_starts_with($src, 'data:')) {
            $found[] = hv_abs($url, $src);
        }
    }

    return array_values(array_unique($found));
}

/**
 * Write the CSV files, categories.json, relations.json and report.md from the records and the coverage.
 *
 * @return list<string>
 */
function hv_export(string $root, array $config, array $records, array $coverage): array
{
    $productRows = [];
    $sizeRows = [];
    $chains = [];
    $relations = [];
    foreach ($records as $record) {
        $key = $record['master'] . ($record['variant'] !== '' ? '-' . $record['variant'] : '');
        $main = null;
        foreach ($record['images'] as $image) {
            if ($image['role'] === 'main' && $image['path'] !== null) {
                $main = substr($image['path'], strlen('out/'));
                break;
            }
        }
        $chain = implode(' > ', $record['breadcrumb']);
        $productRows[] = [
            'key' => $key, 'master' => $record['master'], 'variant' => $record['variant'], 'name' => $record['name'],
            'colourCode' => $record['variant'], 'colourName' => $record['colourName'], 'categoryPath' => $chain,
            'priceGross' => $record['price_gross'], 'priceNet' => $record['price_net'], 'currency' => $record['currency'],
            'sizeCount' => count($record['sizes']), 'imageCount' => count(array_filter($record['images'], static fn (array $i): bool => $i['path'] !== null)),
            'imageMain' => $main, 'hero' => $record['hero'] ? '1' : '0', 'why' => $record['why'], 'inherited' => $record['inherited'] ? '1' : '0', 'url' => $record['url'],
        ];
        foreach ($record['sizes'] as $size) {
            $sizeRows[] = [
                'key' => $key, 'master' => $record['master'], 'variant' => $record['variant'],
                'size' => (string) ($size['size'] ?? ''), 'variantKey' => (string) ($size['key'] ?? ''),
                'available' => isset($size['available']) ? ($size['available'] ? '1' : '0') : '',
                'priceGross' => isset($size['price_gross']) ? (string) $size['price_gross'] : (string) $record['price_gross'],
            ];
        }
        if ($chain !== '') {
            $chains[$chain] = $record['breadcrumb'];
        }
        if ($record['related'] !== []) {
            $relations[$record['master']] = array_values(array_unique(array_merge($relations[$record['master']] ?? [], $record['related'])));
        }
    }
    hv_write($root, 'out/products.csv', hv_csv(HV_PRODUCT_COLUMNS, $productRows));
    hv_write($root, 'out/sizes.csv', hv_csv(HV_SIZE_COLUMNS, $sizeRows));
    hv_write($root, 'out/categories.json', (string) json_encode(array_values($chains), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
    if ($relations !== []) {
        hv_write($root, 'out/relations.json', (string) json_encode($relations, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
    } elseif (is_file("{$root}/out/relations.json")) {
        unlink("{$root}/out/relations.json");
    }

    // The handoff block, with the column names read back from the written files.
    $productHeader = str_getcsv(strtok((string) file_get_contents("{$root}/out/products.csv"), "\n"), ',', '"', '');
    $sizeHeader = str_getcsv(strtok((string) file_get_contents("{$root}/out/sizes.csv"), "\n"), ',', '"', '');
    $col = static fn (array $header, string $name, string $file): string => in_array($name, $header, true) ? "{$file}:{$name}" : "{$file}:<no {$name} column>";
    $hasVariants = count(array_filter($records, static fn (array $r): bool => $r['variant'] !== '')) > 0;
    $out = $root . '/out/';
    $taxBasis = (string) ($coverage['source']['tax_basis'] ?? '');
    $handoff = [
        "harvest: {$out}   ready for project-data  source: dataset: {$out}",
        '  sku: ' . $col($productHeader, 'key', 'products.csv') . '            name: ' . $col($productHeader, 'name', 'products.csv') . '        category: ' . $col($productHeader, 'categoryPath', 'products.csv'),
        '  price: ' . $col($productHeader, 'priceGross', 'products.csv') . ' (' . ($taxBasis !== '' ? $taxBasis : 'gross; state the tax basis in harvest.json source.tax_basis') . ')',
        '  image: images/<master>/' . ($hasVariants ? '<variant>/' : '') . '  small<-main-1, large<-main-1 at full size',
        '  variant_axis: ' . ($hasVariants ? 'colour=' . $col($productHeader, 'colourCode', 'products.csv') . ', ' : '') . 'size=' . $col($sizeHeader, 'size', 'sizes.csv'),
        '  editorial (separate deliverable): editorial/selected/   coverage: coverage.json',
    ];

    $report = ['# Harvest report — ' . ($coverage['source']['base_url'] ?? '') . ' — ' . ($coverage['source']['date'] ?? date('Y-m-d')), ''];
    $report[] = '## Totals';
    $report[] = '';
    $report[] = '- masters: ' . count(array_unique(array_column($productRows, 'master'))) . ', records: ' . count($productRows) . ', size rows: ' . count($sizeRows);
    $report[] = '- images: ' . (int) ($coverage['images']['fetched'] ?? 0) . ' fetched, ' . (int) ($coverage['images']['cached'] ?? 0) . ' cached; editorial: ' . (int) ($coverage['editorial']['stored'] ?? 0) . ' stored; brand: ' . (int) ($coverage['brand'] ?? 0);
    $report[] = '- requests: ' . (int) ($coverage['requests'] ?? 0);
    $report[] = '- fetch asymmetry: ' . (string) ($coverage['fetch_asymmetry'] ?? '');
    $report[] = '';
    $report[] = '## Heroes';
    $report[] = '';
    $report[] = '| master | variant | name | price | why | url |';
    $report[] = '|---|---|---|---|---|---|';
    foreach ($productRows as $row) {
        if ($row['hero'] === '1') {
            $report[] = '| ' . implode(' | ', array_map(static fn ($v): string => str_replace('|', '/', (string) $v), [$row['master'], $row['variant'], $row['name'], trim($row['priceGross'] . ' ' . $row['currency']), $row['why'], $row['url']])) . ' |';
        }
    }
    $report[] = '';
    $report[] = '## Anomalies';
    $report[] = '';
    foreach (($coverage['anomalies'] ?? []) ?: ['none'] as $anomaly) {
        $report[] = "- {$anomaly}";
    }
    $report[] = '';
    $report[] = '## Caps';
    $report[] = '';
    foreach ((array) ($coverage['caps'] ?? []) as $cap) {
        $report[] = "- {$cap['name']} = {$cap['value']}" . ($cap['hit'] ? ' — HIT' : '');
    }
    $report[] = '';
    $report[] = '## Handoff';
    $report[] = '';
    $report[] = '```';
    array_push($report, ...$handoff);
    $report[] = '```';
    hv_write($root, 'out/report.md', implode("\n", $report) . "\n");

    return [
        'written: out/products.json, products.csv, sizes.csv, categories.json, ' . ($relations !== [] ? 'relations.json, ' : '') . 'coverage.json, report.md',
        'handoff: out/report.md § Handoff — print it as the last lines of the run',
    ];
}

// --- select ----------------------------------------------------------------------------------------

function hv_mode_select(string $root, ?string $file, ?string $beat, ?string $as, bool $force): int
{
    if ($file === null || $beat === null || $as === null) {
        return hv_fail('select needs --file editorial/<file>, --beat <NN-slug> and --as <what>');
    }
    if (preg_match('/^\d{2}-[a-z0-9]+(-[a-z0-9]+)*$/', $beat) !== 1) {
        return hv_fail("--beat {$beat} is not <NN>-<slug>, e.g. 01-hero-banner");
    }
    if (preg_match('/^[a-z0-9]+(-[a-z0-9]+)*$/', $as) !== 1) {
        return hv_fail("--as {$as} is not kebab-case, e.g. hero-banner");
    }
    $name = preg_replace('#^(out/)?editorial/#', '', $file) ?? $file;
    $manifest = hv_read_csv("{$root}/out/editorial/manifest.csv");
    $row = null;
    foreach ($manifest as $entry) {
        if ($entry['file'] === $name) {
            $row = $entry;
            break;
        }
    }
    if ($row === null || !is_file("{$root}/out/editorial/{$name}")) {
        hv_print(["refused: {$name} is not in out/editorial/manifest.csv — select only harvested editorial files"]);

        return 1;
    }
    $size = @getimagesize("{$root}/out/editorial/{$name}");
    $dims = is_array($size) ? "{$size[0]}x{$size[1]}" : 'unknown';
    $target = "out/editorial/selected/{$beat}/{$as}_{$dims}." . pathinfo($name, PATHINFO_EXTENSION);
    if (is_file("{$root}/{$target}") && !$force) {
        hv_print(["refused: {$target} exists — --force replaces it"]);

        return 1;
    }
    hv_write($root, $target, (string) file_get_contents("{$root}/out/editorial/{$name}"));
    $indexFile = "{$root}/out/editorial/selected/{$beat}/index.csv";
    $index = array_values(array_filter(hv_read_csv($indexFile), static fn (array $r): bool => $r['file'] !== basename($target)));
    $index[] = ['file' => basename($target), 'source_file' => "editorial/{$name}", 'page' => $row['page'], 'url' => $row['url'], 'width' => is_array($size) ? (string) $size[0] : '', 'height' => is_array($size) ? (string) $size[1] : ''];
    hv_write($root, "out/editorial/selected/{$beat}/index.csv", hv_csv(['file', 'source_file', 'page', 'url', 'width', 'height'], $index));
    hv_print(["selected: {$target} (from editorial/{$name}, page {$row['page']})", "index: out/editorial/selected/{$beat}/index.csv — " . count($index) . ' file(s)']);

    return 0;
}

// --- verify ----------------------------------------------------------------------------------------

/** Lower case, letters (any script, with their marks) and digits; every other run of characters is one space. */
function hv_flat(string $text): string
{
    return trim((string) preg_replace('/[^\p{L}\p{M}\p{N}]+/u', ' ', mb_strtolower($text, 'UTF-8')));
}

/** Fields of a product record that name the product (after phase 5 the needs list names the import's SKUs and keys; `master`-`variant` is the key of products.csv). */
const HV_PRODUCT_FIELDS = ['name', 'title', 'key', 'sku', 'abstractSku', 'abstract_sku', 'concreteSku', 'concrete_sku', 'master', 'id'];

/** Fields of a product record that hold facet values (plus sizes[].size). */
const HV_FACET_FIELDS = ['colourname', 'colorname', 'colour', 'color', 'colourcode', 'size', 'details', 'brand', 'material', 'attributes'];

/** Keys of a needs-list line that are read as items; every other line of a beat is prose. */
const HV_NEED_KINDS = ['products' => 'product', 'categories' => 'category', 'facets' => 'facet', 'blocks' => 'block', 'strings' => 'block', 'imagery' => 'image'];

/**
 * The needs-list items: kind => list of [beat, item]. A beat id is the first word after `###`, without a
 * trailing `:` (as wizard-step.php reads it). Only the keys of HV_NEED_KINDS are read, also bold
 * (`**products:**`, `**products**:`) or as a list item (`- products:`); every other line is prose.
 * Items are split on `,` and `;` outside brackets and quotes; then the quotes of each item are removed
 * (`Hero Jacket, "Bolt" boots` -> `Hero Jacket`, `Bolt boots`). The text in brackets after an item is
 * an attribute and is dropped (`Hero Jacket (navy, €249)` -> `Hero Jacket`). A facet group is
 * `name: v1, v2` or `name (v1, v2)`, groups split on `;`: its values are the items.
 *
 * @return array{items: array<string, list<array{0: string, 1: string}>>, unread: list<string>}
 */
function hv_needs_items(string $markdown): array
{
    $items = [];
    $in = false;
    $beat = '';
    foreach (preg_split('/\r\n|\r|\n/', $markdown) ?: [] as $line) {
        if (preg_match('/^## (.+)$/', $line, $m)) {
            $in = strcasecmp(trim($m[1]), 'Needs') === 0;
            $beat = '';
            continue;
        }
        if ($in && preg_match('/^###\s+(\S+)/u', $line, $m)) {
            $beat = rtrim($m[1], ':');
            continue;
        }
        if (!$in || $beat === '' || !preg_match('/^\s*(?:[-*+]\s+)?[*_`]*([A-Za-z]+)[*_`]*\s*:[*_`]*\s*(.*)$/', $line, $m)) {
            continue;
        }
        $key = strtolower($m[1]);
        if (!isset(HV_NEED_KINDS[$key])) {
            continue;
        }
        $kind = HV_NEED_KINDS[$key];
        $value = trim($m[2]);
        if ($kind === 'facet') {
            $parts = [];
            foreach (hv_split_top($value, ';') as $group) {
                if (preg_match('/^[^:(]+:\s*(.+)$/u', $group, $g)) {
                    $parts = array_merge($parts, hv_split_top($g[1], ','));
                    continue;
                }
                foreach (hv_split_top($group, ',') as $piece) {
                    $parts = array_merge($parts, preg_match('/^[^(]+\((.+)\)\s*$/u', $piece, $g) ? hv_split_top($g[1], ',') : [$piece]);
                }
            }
        } else {
            $parts = hv_split_top($value, ',;');
        }
        foreach ($parts as $part) {
            $part = trim((string) preg_replace('/\s*[(\[].*$/u', '', str_replace(['"', '“', '”'], '', (string) $part)), " \t'`*_");
            if ($part !== '') {
                $items[$kind][] = [$beat, $part];
            }
        }
    }

    return ['items' => $items, 'unread' => []];
}

/**
 * The parts of a text split on the given characters outside round and square brackets and outside
 * quotes (`"…"`, `“…”`).
 *
 * @return list<string>
 */
function hv_split_top(string $text, string $separators): array
{
    $parts = [];
    $depth = 0;
    $quoted = false;
    $current = '';
    foreach (mb_str_split($text) as $char) {
        $quoted = $quoted ? !($char === '"' || $char === '”') : ($char === '"' || $char === '“');
        $depth += $quoted ? 0 : ($char === '(' || $char === '[' ? 1 : ($char === ')' || $char === ']' ? -1 : 0));
        if (!$quoted && $depth <= 0 && str_contains($separators, $char)) {
            $parts[] = trim($current);
            $current = '';
            $depth = 0;
            continue;
        }
        $current .= $char;
    }
    $parts[] = trim($current);

    return array_values(array_filter($parts, static fn (string $p): bool => $p !== ''));
}

/**
 * The string values of a decoded JSON tree, by field name (a list element has the name of its list).
 *
 * @return list<array{0: string, 1: string}> [field, value]
 */
function hv_values(mixed $node, string $field = ''): array
{
    if (is_array($node)) {
        $out = [];
        foreach ($node as $key => $child) {
            $out = array_merge($out, hv_values($child, is_string($key) ? $key : $field));
        }

        return $out;
    }

    return is_string($node) || is_int($node) || is_float($node) ? [[$field, (string) $node]] : [];
}

/** The "what" of an image name: without the extension, the `_<W>x<H>` size, a ratio and an `NN-` folder prefix. */
function hv_image_what(string $name): string
{
    $name = (string) preg_replace('/\.[a-z0-9]{2,4}$/i', '', basename($name));
    $name = (string) preg_replace(['/^\d+-/', '/[_ -]?\d+x\d+\b/i', '/\b\d+(\.\d+)?:\d+(\.\d+)?\b/'], '', $name);

    return hv_flat($name);
}

/**
 * The values a need item is compared with, per kind, each flattened (lower case, letters and digits):
 * product — the name, title, key or SKU of a product record; category — a category name, key, title or
 * path, or an element of a category path list; facet — any value of a product record; block — a phrase
 * (whole words) of any value of a product or category record or a manifest line; image — the "what" of
 * a selected file, folder or manifest file.
 *
 * @return array<string, list<string>>
 */
function hv_candidates(string $root): array
{
    $records = json_decode((string) @file_get_contents("{$root}/out/products.json"), true);
    $records = is_array($records) ? array_values(array_filter($records, 'is_array')) : [];
    $categoryTree = json_decode((string) @file_get_contents("{$root}/out/categories.json"), true);
    $categories = hv_values($categoryTree);
    $flat = static fn (array $l): array => array_map(static fn ($v): string => hv_flat((string) $v), $l);
    $product = [];
    $facet = [];
    foreach ($records as $record) {
        foreach (HV_PRODUCT_FIELDS as $field) {
            is_scalar($record[$field] ?? null) && $product[] = (string) $record[$field];
        }
        if (is_scalar($record['master'] ?? null) && is_scalar($record['variant'] ?? null)) {
            $product[] = $record['master'] . '-' . $record['variant'];
        }
        foreach ($record as $field => $value) {
            if (in_array(strtolower((string) $field), HV_FACET_FIELDS, true)) {
                $facet = array_merge($facet, array_column(hv_values($value), 1));
            }
        }
        foreach ((array) ($record['sizes'] ?? []) as $size) {
            is_array($size) && is_scalar($size['size'] ?? null) && $facet[] = (string) $size['size'];
        }
        foreach (['breadcrumb', 'categoryPath', 'category_path'] as $field) {
            $path = $record[$field] ?? null;
            is_array($path) && $categories[] = ['path', implode(' > ', array_filter($path, 'is_scalar'))];
            is_string($path) && $categories[] = ['path', $path];
        }
    }
    foreach (hv_read_csv("{$root}/out/products.csv") as $row) {
        foreach (['key', 'sku', 'master'] as $field) {
            ($row[$field] ?? '') !== '' && $product[] = $row[$field];
        }
    }
    foreach (is_array($categoryTree) ? $categoryTree : [] as $entry) {
        if (is_array($entry) && array_is_list($entry) && array_filter($entry, 'is_string') === $entry) {
            $categories[] = ['path', implode(' > ', $entry)];
        }
    }
    $nameFields = ['name', 'title', 'key', 'sku', 'id'];
    $pick = static fn (array $values, array $fields): array => array_map(static fn (array $v): string => hv_flat($v[1]), array_values(array_filter($values, static fn (array $v): bool => in_array(strtolower($v[0]), $fields, true))));
    $c = [
        'product' => $flat($product),
        'category' => array_merge($pick($categories, array_merge($nameFields, ['path', ''])), array_map(static fn (array $v): string => hv_flat(str_replace('/', ' ', $v[1])), array_filter($categories, static fn (array $v): bool => strtolower($v[0]) === 'path'))),
        'facet' => $flat($facet),
        'block' => array_map(static fn (array $v): string => ' ' . hv_flat($v[1]) . ' ', array_merge(hv_values($records), $categories)),
        'image' => [],
    ];
    foreach (hv_read_csv("{$root}/out/editorial/manifest.csv") as $row) {
        $c['block'][] = ' ' . hv_flat(implode(' ', $row)) . ' ';
        $c['image'][] = hv_image_what((string) ($row['file'] ?? reset($row)));
    }
    foreach (glob("{$root}/out/editorial/selected/*", GLOB_ONLYDIR) ?: [] as $dir) {
        $c['image'][] = hv_image_what(basename($dir));
        foreach (hv_read_csv($dir . '/index.csv') as $row) {
            $c['image'][] = hv_image_what((string) ($row['file'] ?? reset($row)));
        }
        foreach (glob($dir . '/*') ?: [] as $file) {
            basename($file) !== 'index.csv' && $c['image'][] = hv_image_what($file);
        }
    }

    return array_map(static fn (array $l): array => array_values(array_unique(array_filter($l, static fn (string $v): bool => trim($v) !== ''))), $c);
}

function hv_covered(string $kind, string $item, array $candidates): bool
{
    $needle = $kind === 'image' ? hv_image_what($item) : hv_flat($item);
    if ($needle === '') {
        return false;
    }
    if ($kind === 'block') {
        return array_filter($candidates['block'], static fn (string $v): bool => str_contains($v, " {$needle} ")) !== [];
    }

    return in_array($needle, $candidates[$kind] ?? [], true);
}

/**
 * The names of the README `## Gaps` lines (heading in any case): the text of a list line before its
 * first `:`, split on `,` and `;`, each flattened.
 *
 * @return list<string>
 */
function hv_gap_names(string $readme): array
{
    if (!preg_match('/^##\s+gaps\b[^\n]*\n(.*?)(?=^## |\z)/msi', $readme, $m)) {
        return [];
    }
    $names = [];
    foreach (preg_split('/\r\n|\r|\n/', $m[1]) ?: [] as $line) {
        $line = trim((string) preg_replace('/^\s*[-*+]\s+/', '', $line));
        if ($line === '' || str_starts_with($line, '<!--')) {
            continue;
        }
        // `<item>: <what the source has>; <options>` (SKILL §5), or `<id> needs <item> — <what the source has>`.
        $name = preg_match('/^\S+\s+needs\s+(.+?)\s*(?:[—–:;]|\s-\s|$)/u', $line, $n) ? $n[1] : (string) preg_split('/\s*(?:[:—–]|\s-\s)/u', $line, 2)[0];
        foreach (preg_split('/[,;]/', $name) ?: [] as $part) {
            $part = hv_flat($part);
            $part !== '' && $names[] = $part;
        }
    }

    return $names;
}

function hv_mode_verify(string $root, string $needsFile): int
{
    $cwd = (string) realpath((string) getcwd());
    $path = str_starts_with($needsFile, '/') ? $needsFile : $cwd . '/' . $needsFile;
    if (!is_file($path)) {
        return hv_fail("no needs file {$needsFile}");
    }
    if (!is_dir("{$root}/out")) {
        return hv_fail("no out/ folder in {$root}: run the harvest first");
    }
    ['items' => $items, 'unread' => $unread] = hv_needs_items((string) file_get_contents($path));
    if ($items === []) {
        return hv_fail("no items in `## Needs` of {$needsFile}: expected `### <id>` beats with products:, categories:, facets:, blocks: or imagery: lines" . ($unread !== [] ? '; ' . implode('; ', array_slice($unread, 0, 3)) : ''));
    }
    $candidates = hv_candidates($root);
    $gaps = hv_gap_names((string) @file_get_contents("{$root}/README.md"));
    $total = 0;
    $gap = 0;
    $missing = [];
    $perKind = [];
    foreach ($items as $kind => $list) {
        foreach ($list as [$beat, $item]) {
            $total++;
            $perKind[$kind] = ($perKind[$kind] ?? 0) + 1;
            if (hv_covered($kind, $item, $candidates)) {
                continue;
            }
            if (in_array(hv_flat($item), $gaps, true) || ($kind === 'image' && in_array(hv_image_what($item), $gaps, true))) {
                $gap++;
                continue;
            }
            $missing[] = "{$kind} (beat {$beat}): {$item}";
        }
    }
    hv_write($root, 'out/coverage-check.txt', ($missing === [] ? "all items covered\n" : implode("\n", $missing) . "\n") . ($unread !== [] ? implode("\n", $unread) . "\n" : ''));
    $lines = [sprintf('verify: %d need item(s) (%s): %d covered, %d on the gap list, %d uncovered', $total, implode(', ', array_map(static fn ($k, $v) => "{$v} {$k}", array_keys($perKind), $perKind)), $total - $gap - count($missing), $gap, count($missing))];
    foreach (array_slice($missing, 0, 8) as $line) {
        $lines[] = '  uncovered ' . $line;
    }
    if (count($missing) > 8) {
        $lines[] = '  … ' . (count($missing) - 8) . ' more: out/coverage-check.txt';
    }
    foreach (array_slice($unread, 0, 3) as $line) {
        $lines[] = '  not read: ' . $line;
    }
    hv_print($lines);

    return $missing === [] && $unread === [] ? 0 : 1;
}

// --- main ------------------------------------------------------------------------------------------

/**
 * @param list<string> $argv
 */
function hv_main(array $argv): int
{
    $args = array_slice($argv, 1);
    if ($args === [] || array_intersect($args, ['--help', '-h', 'help']) !== []) {
        echo HV_HELP;

        return $args === [] ? 2 : 0;
    }
    $mode = array_shift($args);
    if (!in_array($mode, ['init', 'run', 'select', 'verify'], true)) {
        return hv_fail("Unknown mode {$mode}. Run: php harvest.php --help");
    }
    $o = ['root' => null, 'base-url' => null, 'customer' => null, 'file' => null, 'beat' => null, 'as' => null, 'needs' => '.ai-dev/demo-prep.md', 'export-only' => false, 'force' => false];
    for ($i = 0, $n = count($args); $i < $n; $i++) {
        $key = substr($args[$i], 2);
        if (str_starts_with($args[$i], '--') && array_key_exists($key, $o) && is_bool($o[$key])) {
            $o[$key] = true;
        } elseif (str_starts_with($args[$i], '--') && array_key_exists($key, $o) && isset($args[$i + 1])) {
            $o[$key] = $args[++$i];
        } else {
            return hv_fail("Unknown or incomplete argument {$args[$i]}. Run: php harvest.php --help");
        }
    }
    $resolved = hv_root($o['root'], $mode === 'init' ? $o['customer'] : null, $mode === 'init');
    if ($resolved['root'] === null) {
        return hv_fail((string) $resolved['error']);
    }

    return match ($mode) {
        'init' => hv_mode_init($resolved['root'], $o['base-url'], $o['customer']),
        'run' => hv_mode_run($resolved['root'], (bool) $o['export-only']),
        'verify' => hv_mode_verify($resolved['root'], (string) $o['needs']),
        'select' => hv_mode_select($resolved['root'], $o['file'], $o['beat'], $o['as'], (bool) $o['force']),
    };
}

if (realpath($argv[0] ?? '') === __FILE__) {
    exit(hv_main($argv));
}

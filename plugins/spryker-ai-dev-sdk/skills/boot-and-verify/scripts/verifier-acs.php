<?php

/**
 * The acceptance criteria (ACs) that spryker-verifier checks at the end of boot-and-verify, built from
 * the setup decisions and the project, so that every run checks the same list.
 *
 * Usage (from the project root):
 *   php verifier-acs.php write
 *
 * Reads .ai-dev/project-setup.md (stores with their locales and currencies, purpose, audience, logo,
 * brand colours, services.applications_disabled, localize.locales, the translate-content row),
 * deploy.dev.yml (the applications), the import data (the manifests data/import/local/full_*.yml that
 * the validate.php gate reads; without one, every CSV under data/import) and the Cypress folder
 * (tests/cypress-boilerplate, else tests/cypress-tests). Writes .ai-dev/verifier-acs.md: one AC per line,
 * `<n>. \`<id>\` | <owner> | <actor> | <pass condition>`, and a `## Left out` list with the reason of each check
 * that does not apply. The id comes from the check and its store, locale or currency, never from the position:
 * letters, digits, `.`, `_` and `-` only (the verdict line form of verdict.php). The owner is `script`
 * (verifier-run.php checks it over HTTP or from .ai-dev/verifier-data.json) or `verifier` (spryker-verifier
 * checks it in a browser or with judgement): va_owner().
 *
 * `wizard-step.php done boot-and-verify` builds the list again and compares the ids with the file: the
 * file must hold the built ids, and each id needs a verdict of its owner or `AC <id>` in --deviations.
 *
 * Exit codes: 0 written; 2 usage, no composer.json, no or unreadable setup file, no store in it, or the
 * file cannot be written (.ai-dev or the file is a symlink).
 */

declare(strict_types=1);

require_once __DIR__ . '/../../spryker-import-tools/scripts/validate.php';

const VA_FILE = '.ai-dev/verifier-acs.md';
const VA_SETUP = '.ai-dev/project-setup.md';
const VA_DEPLOY = 'deploy.dev.yml';
const VA_CYPRESS_DIRS = ['tests/cypress-boilerplate', 'tests/cypress-tests'];

/** The applications with one functional probe each: deploy `application:` value => [actor, pass condition]. */
const VA_APPS = [
    'backoffice' => ['back-office user', 'logs in to the Back Office; the dashboard renders; the product list (/product-management) shows at least one product'],
    'merchant-portal' => ['merchant user', 'logs in to the Merchant Portal; the dashboard renders after the login'],
    'glue' => ['API client (customer)', '`POST /access-tokens` returns a JSON:API token (not the raw OAuth `/token`); one authenticated storefront resource (for example `GET /carts`) answers 200. A 406 on the Glue root is correct'],
    'glue-backend' => ['API client (back-office user)', 'the backend token endpoint returns a token; one authenticated, registered backend resource answers 200. A 404 on the Glue backend root is correct'],
];

/**
 * The special product types: kind => [import entity, SKU column, title, pass condition with %s = the SKU].
 * A type is in the list when its import data holds a row.
 */
const VA_TYPES = [
    'configurable' => ['product-configuration', 'concrete_sku', 'configurable product', 'the PDP of `%s` opens (200) and shows the configure button'],
    'bundle' => ['product-concrete', 'concrete_sku', 'product bundle', 'the PDP of the bundle `%s` opens (200) and lists its bundled products'],
    'configurable-bundle' => ['configurable-bundle-template', 'configurable_bundle_template_key', 'configurable bundle', 'the configurable bundle page lists the template `%s`, and its first slot page opens (200)'],
    'product-set' => ['product-set', 'product_set_key', 'product set', 'the product set page of `%s` opens (200) and shows its products'],
    'gift-card' => ['gift-card-abstract-configuration', 'abstract_sku', 'gift card', 'the PDP of the gift card `%s` opens (200) and shows its value choices'],
    'packaging-unit' => ['product-packaging-unit', 'concrete_sku', 'packaging unit', 'the PDP of `%s` opens (200) and shows the packaging unit amount'],
    'measurement-unit' => ['product-measurement-sales-unit', 'concrete_sku', 'measurement unit', 'the PDP of `%s` opens (200) and shows the sales unit selector'],
    'product-option' => ['product-option', 'abstract_product_skus', 'product with options', 'the PDP of `%s` opens (200) and shows its option group'],
    'product-offer' => ['merchant-product-offer', 'concrete_sku', 'merchant product offer', 'the PDP of `%s` opens (200) and lists a merchant offer'],
];

/** Glossary keys of the translation sample, in this order; other keys of the locale fill the sample up to VA_SAMPLE_SIZE. */
const VA_SAMPLE_KEYS = ['global.search', 'global.cart', 'cart.cart', 'page.detail.add-to-cart', 'customer.login.title', 'cart.checkout', 'global.add-to-cart', 'catalog.no-results'];
const VA_SAMPLE_SIZE = 5;

/** The pages of the raw glossary key sweep. */
const VA_KEY_PAGES = 'the home page, a category listing, a PDP, the login page and the cart page';

/** The owner of an AC that verifier-run.php checks. */
const VA_OWNER_SCRIPT = 'script';

/** The owner of an AC that spryker-verifier checks: a browser flow, a judgement, or an id the script does not know. */
const VA_OWNER_VERIFIER = 'verifier';

/** The ids verifier-run.php checks (type.<kind> for the kinds of VA_TYPES only: va_owner()). */
const VA_SCRIPT_IDS = '/^(storefront|auth|listing|home-blocks|pdp-price|search|raw-keys)\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+$|^(translation|db\.store)\.[A-Za-z0-9_-]+$|^db\.stores$|^app\.(backoffice|merchant-portal|glue|glue-backend)$/';

const VA_HELP = <<<'HELP'
Usage (from the project root):
  php verifier-acs.php write

Builds the acceptance criteria of the boot-and-verify verifier from .ai-dev/project-setup.md
(stores, locales, currencies, purpose, logo, brand colours, applications_disabled, localize, the
translate-content row), deploy.dev.yml, the import data (the full_*.yml manifests the validate.php gate
reads; without one, every CSV under data/import) and the Cypress folder. Writes .ai-dev/verifier-acs.md:
`<n>. `<id>` | <owner> | <actor> | <pass condition>` per AC, then `## Left out` with the reason of each check
that does not apply. The id is built from the check and its store, locale or currency.

Owner `script`: verifier-run.php checks the AC. Owner `verifier`: hand the AC to spryker-verifier with its id;
the verdict line is `VERDICT <id>: PASS|FAIL|BLOCKED <reason>`. `wizard-step.php done boot-and-verify` builds
the list again: the file must hold the same ids, and each id needs a verdict of its owner or `AC <id>` in
--deviations. More ids in the report are added ACs and are accepted.

Exit codes: 0 written; 2 usage, no composer.json, no or unreadable setup file, no store in it, or a
symlinked .ai-dev folder or target file.

HELP;

/**
 * The setup decisions of the front matter of project-setup.md.
 *
 * @return array{purpose: string, audience: ?string, logo: ?string, colors: array<string, string>, disabled: list<string>, stores: list<array{name: string, locales: list<string>, currencies: list<string>}>, translate: list<string>, translateStatus: string}|string the setup, or the reason it cannot be read
 */
function va_setup(string $root): array|string
{
    $path = $root . '/' . VA_SETUP;
    if (!is_file($path)) {
        return 'no ' . VA_SETUP . ' (the setup decisions)';
    }
    $lines = preg_split('/\r\n|\r|\n/', (string) file_get_contents($path)) ?: [];
    if (($lines[0] ?? '') !== '---') {
        return VA_SETUP . ' has no front matter';
    }
    $top = [];
    $current = null;
    for ($i = 1; $i < count($lines) && $lines[$i] !== '---'; $i++) {
        $line = va_strip_comment($lines[$i]);
        if (trim($line) === '') {
            continue;
        }
        if (preg_match('/^([A-Za-z_]+):[ \t]*(.*)$/', $line, $m)) {
            $current = $m[1];
            $top[$current] = ['value' => trim($m[2]), 'block' => []];
        } elseif ($current !== null) {
            $top[$current]['block'][] = $line;
        }
    }
    $get = static fn (string $key): mixed => isset($top[$key]) ? ($top[$key]['value'] !== '' ? va_flow($top[$key]['value']) : va_block($top[$key]['block'])) : null;
    $project = $get('project');
    $project = is_array($project) ? $project : [];
    $services = $get('services');
    $localize = $get('localize');
    $stores = [];
    foreach ((array) $get('stores') as $store) {
        if (!is_array($store) || !is_string($store['name'] ?? null) || $store['name'] === '') {
            continue;
        }
        $stores[] = [
            'name' => $store['name'],
            'locales' => array_values(array_filter(array_map('strval', (array) ($store['locales'] ?? [])), 'strlen')),
            'currencies' => array_values(array_filter(array_map('strval', (array) ($store['currencies'] ?? [])), 'strlen')),
        ];
    }
    $colors = [];
    foreach ((array) ($project['brand_colors'] ?? []) as $name => $value) {
        if (is_string($value) && $value !== '') {
            $colors[(string) $name] = $value;
        }
    }
    $translateStatus = '(no row)';
    foreach ($lines as $line) {
        if (preg_match('/^\|\s*`?translate-content`?\s*\|\s*([^|]*)\|/', $line, $m)) {
            $translateStatus = trim($m[1]);
            break;
        }
    }

    return [
        'purpose' => is_string($project['purpose'] ?? null) ? $project['purpose'] : 'project',
        'audience' => is_string($project['audience'] ?? null) ? $project['audience'] : null,
        'logo' => is_string($project['logo'] ?? null) && $project['logo'] !== '' ? $project['logo'] : null,
        'colors' => $colors,
        'disabled' => array_values(array_map('strval', (array) (is_array($services) ? ($services['applications_disabled'] ?? []) : []))),
        'stores' => $stores,
        'translate' => array_values(array_map('strval', (array) (is_array($localize) ? ($localize['locales'] ?? []) : []))),
        'translateStatus' => $translateStatus,
    ];
}

/** A line without its `# comment` (a `#` at the line start or after white space, outside quotes). */
function va_strip_comment(string $line): string
{
    $quote = null;
    for ($i = 0, $n = strlen($line); $i < $n; $i++) {
        $char = $line[$i];
        if ($quote !== null) {
            $quote = $char === $quote ? null : $quote;
        } elseif ($char === '"' || $char === "'") {
            $quote = $char;
        } elseif ($char === '#' && ($i === 0 || $line[$i - 1] === ' ' || $line[$i - 1] === "\t")) {
            return rtrim(substr($line, 0, $i));
        }
    }

    return rtrim($line);
}

/**
 * A block value: a list (`- {flow}` or `- key: value` with more `key: value` lines below) or a map of
 * `key: <flow value>` lines.
 *
 * @param list<string> $lines
 */
function va_block(array $lines): mixed
{
    if ($lines === []) {
        return null;
    }
    if (str_starts_with(ltrim($lines[0]), '-')) {
        $items = [];
        foreach ($lines as $line) {
            if (preg_match('/^\s*-\s*(.*)$/', $line, $m)) {
                $rest = trim($m[1]);
                $items[] = preg_match('/^([A-Za-z_]+):\s*(.*)$/', $rest, $kv) ? [$kv[1] => va_flow($kv[2])] : va_flow($rest);
            } elseif (preg_match('/^\s*([A-Za-z_]+):\s*(.*)$/', $line, $kv) && $items !== [] && is_array($items[count($items) - 1])) {
                $items[count($items) - 1][$kv[1]] = va_flow($kv[2]);
            }
        }

        return $items;
    }
    $map = [];
    foreach ($lines as $line) {
        if (preg_match('/^\s*([A-Za-z_]+):\s*(.*)$/', $line, $kv)) {
            $map[$kv[1]] = va_flow($kv[2]);
        }
    }

    return $map;
}

/** A YAML flow value: `{ a: b, c: [d, e] }`, `[a, "b"]`, a quoted or a plain scalar. */
function va_flow(string $text): mixed
{
    $i = 0;

    return va_flow_value(trim($text), $i);
}

function va_flow_value(string $s, int &$i): mixed
{
    va_skip_space($s, $i);
    $char = $s[$i] ?? '';
    if ($char === '{' || $char === '[') {
        $map = $char === '{';
        $close = $map ? '}' : ']';
        $i++;
        $out = [];
        while ($i < strlen($s)) {
            va_skip_space($s, $i);
            if (($s[$i] ?? '') === $close) {
                $i++;
                break;
            }
            if ($map) {
                $key = (string) va_flow_scalar($s, $i, ':}');
                if (($s[$i] ?? '') === ':') {
                    $i++;
                }
                $out[$key] = va_flow_value($s, $i);
            } else {
                $out[] = va_flow_value($s, $i);
            }
            va_skip_space($s, $i);
            if (($s[$i] ?? '') === ',') {
                $i++;
            }
        }

        return $out;
    }

    return va_flow_scalar($s, $i, ',]}');
}

function va_flow_scalar(string $s, int &$i, string $stops): mixed
{
    va_skip_space($s, $i);
    $quote = $s[$i] ?? '';
    if ($quote === '"' || $quote === "'") {
        $end = strpos($s, $quote, $i + 1);
        $end = $end === false ? strlen($s) : $end;
        $value = substr($s, $i + 1, $end - $i - 1);
        $i = $end + 1;

        return $value;
    }
    $start = $i;
    while ($i < strlen($s) && !str_contains($stops, $s[$i])) {
        $i++;
    }
    $value = trim(substr($s, $start, $i - $start));

    return match (strtolower($value)) {
        'null', '~', '' => null,
        'true' => true,
        'false' => false,
        default => $value,
    };
}

function va_skip_space(string $s, int &$i): void
{
    while ($i < strlen($s) && ($s[$i] === ' ' || $s[$i] === "\t")) {
        $i++;
    }
}

/**
 * The `application:` values of deploy.dev.yml, or null without the file.
 *
 * @return list<string>|null
 */
function va_deploy_apps(string $root): ?array
{
    $path = $root . '/' . VA_DEPLOY;
    if (!is_file($path)) {
        return null;
    }
    preg_match_all('/^\s+application:\s*[\'"]?([A-Za-z0-9_-]+)/m', (string) file_get_contents($path), $m);

    return array_values(array_unique($m[1]));
}

/**
 * The import files with their entity: the sources of the active manifests (validate.php), else every CSV
 * under data/import with the entity of its file name (`product_set.csv` → `product-set`).
 *
 * @return array<string, string> path => entity
 */
function va_import_files(string $root): array
{
    $files = [];
    $manifests = validate_discover_manifests($root);
    foreach ($manifests as $manifest) {
        try {
            foreach (validate_manifest_entries($manifest, $root) as $entry) {
                if ($entry['exists']) {
                    $files[$entry['file']] = $entry['data_entity'];
                }
            }
        } catch (RuntimeException) {
            continue;
        }
    }
    if ($manifests === [] && is_dir($root . '/data/import')) {
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/data/import', FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $entry) {
            if ($entry->isFile() && strtolower($entry->getExtension()) === 'csv') {
                $files[$entry->getPathname()] = str_replace('_', '-', strtolower($entry->getBasename('.csv')));
            }
        }
    }
    ksort($files);

    return $files;
}

/** @return list<array<string, string>> the rows of a CSV file; none when it cannot be read */
function va_rows(string $path): array
{
    try {
        return validate_read_csv($path)['rows'];
    } catch (RuntimeException) {
        return [];
    }
}

/**
 * The product of each special product type in the import data: kind => [SKU or key, file]. The first row that
 * can show the element of the type: a product that the product data of the import holds (product_abstract,
 * product_concrete, combined product files; not checked without them), a bundle with a bundled quantity above 0,
 * an option SKU of the catalog, a measurement unit product with 2 or more displayed sales units (else the first
 * with one), an active, approved offer. A type with rows but no such product is in $skipped with the reason.
 *
 * @param array<string, string> $files path => entity
 * @param array<string, string> $skipped kind => why the type has no product
 * @return array<string, array{0: string, 1: string}>
 */
function va_types(array $files, string $root, array &$skipped = []): array
{
    $catalog = ['abstract_sku' => [], 'concrete_sku' => []];
    $hasCatalog = ['abstract_sku' => false, 'concrete_sku' => false];
    foreach ($files as $path => $fileEntity) {
        $level = match (true) {
            $fileEntity === 'product-abstract' => ['abstract_sku'],
            $fileEntity === 'product-concrete' => ['concrete_sku'],
            preg_match('/combined-product/', $fileEntity) === 1 => ['abstract_sku', 'concrete_sku'],
            default => [],
        };
        foreach ($level as $column) {
            $hasCatalog[$column] = true;
            foreach (va_rows($path) as $row) {
                $catalog[$column][trim((string) ($row[$column] ?? ''))] = true;
            }
        }
    }
    $exists = static fn (string $sku, string $column): bool => !$hasCatalog[$column] || isset($catalog[$column][$sku]);
    $found = [];
    $skipped = [];
    foreach (VA_TYPES as $kind => [$entity, $column]) {
        $level = in_array($column, ['abstract_sku', 'abstract_product_skus'], true) ? 'abstract_sku' : 'concrete_sku';
        $candidates = [];
        $outside = [];
        $units = [];
        foreach ($files as $path => $fileEntity) {
            if ($fileEntity !== $entity && !($kind === 'bundle' && $fileEntity === 'product-bundle')) {
                continue;
            }
            $file = ltrim(substr($path, strlen($root)), '/');
            foreach (va_rows($path) as $row) {
                if ($kind === 'bundle' && !va_is_bundle_row($row, $fileEntity)) {
                    continue;
                }
                if ($kind === 'product-offer' && (trim($row['is_active'] ?? '1') === '0' || !in_array(strtolower(trim($row['approval_status'] ?? 'approved')), ['approved', ''], true))) {
                    continue;
                }
                if ($kind === 'measurement-unit' && trim($row['is_displayed'] ?? '1') === '0') {
                    continue;
                }
                $values = $column === 'abstract_product_skus' ? explode(',', (string) ($row[$column] ?? '')) : [(string) ($row[$column] ?? $row['bundle_concrete_sku'] ?? '')];
                foreach (array_filter(array_map('trim', $values), 'strlen') as $value) {
                    $isProduct = !in_array($kind, ['configurable-bundle', 'product-set'], true);
                    if ($isProduct && !$exists($value, $level)) {
                        $outside[$value] = true;
                        continue;
                    }
                    $candidates[$value] ??= $file;
                    $units[$value] = ($units[$value] ?? 0) + 1;
                }
            }
        }
        if ($candidates === []) {
            if ($outside !== []) {
                $skipped[$kind] = 'its rows name only products that are not in the product data of the import: ' . implode(', ', array_slice(array_keys($outside), 0, 5));
            }
            continue;
        }
        $pick = array_key_first($candidates);
        if ($kind === 'measurement-unit') {
            $pick = array_key_first(array_filter($units, static fn (int $count): bool => $count >= 2)) ?? $pick;
        }
        $found[$kind] = [(string) $pick, $candidates[$pick]];
    }

    return $found;
}

/** Does a product-concrete or product-bundle row define a bundle with a bundled quantity above 0? */
function va_is_bundle_row(array $row, string $fileEntity): bool
{
    if ($fileEntity === 'product-bundle') {
        return !isset($row['quantity']) || (float) $row['quantity'] > 0;
    }
    foreach (explode(',', (string) ($row['bundled'] ?? '')) as $item) {
        if (preg_match('/^\s*\S+\s*\/\s*(\d+(?:\.\d+)?)\s*$/', $item, $m) === 1 && (float) $m[1] > 0) {
            return true;
        }
    }

    return false;
}

/**
 * The glossary of the import data: locale => key => text (the last row of a key wins).
 *
 * @param array<string, string> $files path => entity
 * @return array<string, array<string, string>>
 */
function va_glossary(array $files): array
{
    $glossary = [];
    foreach ($files as $path => $entity) {
        if ($entity !== 'glossary' && !str_starts_with(strtolower(basename($path)), 'glossary')) {
            continue;
        }
        foreach (va_rows($path) as $row) {
            if (($row['key'] ?? '') !== '' && ($row['locale'] ?? '') !== '') {
                $glossary[$row['locale']][$row['key']] = $row['translation'] ?? '';
            }
        }
    }

    return $glossary;
}

/**
 * The translation sample of a locale: VA_SAMPLE_KEYS first, then the other keys in sorted order; only keys
 * whose text differs from the en_US text. Up to VA_SAMPLE_SIZE keys.
 *
 * @param array<string, array<string, string>> $glossary
 * @return array<string, string> key => text
 */
function va_sample(array $glossary, string $locale): array
{
    $texts = $glossary[$locale] ?? [];
    $english = $glossary['en_US'] ?? [];
    $others = array_keys($texts);
    sort($others);
    $sample = [];
    foreach (array_unique(array_merge(VA_SAMPLE_KEYS, $others)) as $key) {
        if (isset($texts[$key]) && trim($texts[$key]) !== '' && $texts[$key] !== ($english[$key] ?? null)) {
            $sample[$key] = $texts[$key];
        }
        if (count($sample) >= VA_SAMPLE_SIZE) {
            break;
        }
    }

    return $sample;
}

/** The Cypress folder and the spec argument of its smoke run (null: no smoke spec). @return array{0: ?string, 1: ?string} */
function va_cypress(string $root): array
{
    foreach (VA_CYPRESS_DIRS as $dir) {
        if (!is_dir($root . '/' . $dir . '/cypress')) {
            continue;
        }
        if (is_dir($root . '/' . $dir . '/cypress/e2e/smoke')) {
            return [$dir, 'cypress/e2e/smoke/**/*'];
        }
        $specs = [];
        if (is_dir($root . '/' . $dir . '/cypress/e2e')) {
            $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/' . $dir . '/cypress/e2e', FilesystemIterator::SKIP_DOTS));
            foreach ($iterator as $entry) {
                $rel = substr($entry->getPathname(), strlen($root . '/' . $dir) + 1);
                if ($entry->isFile() && str_contains(strtolower($rel), 'smoke')) {
                    $specs[] = $rel;
                }
            }
        }
        sort($specs);

        return [$dir, $specs === [] ? null : implode(',', $specs)];
    }

    return [null, null];
}

/** An id part: the characters of a verdict id only. */
function va_part(string $value): string
{
    return (string) preg_replace('/[^A-Za-z0-9_-]+/', '-', $value);
}

/** The language of a locale in the storefront URL: `de_DE` → `de`. */
function va_lang(string $locale): string
{
    return strtolower((string) preg_replace('/[_-].*$/', '', $locale));
}

/**
 * The AC list of the project.
 *
 * @return array{acs: list<array{0: string, 1: string, 2: string}>, left: list<string>}|string the ACs ([id, actor, pass condition]) and the checks left out with the reason, or why there is no list
 */
function va_build(string $root): array|string
{
    $setup = va_setup($root);
    if (is_string($setup)) {
        return $setup;
    }
    if ($setup['stores'] === []) {
        return 'no store in ' . VA_SETUP . ' (`stores:` with name, locales and currencies)';
    }
    $acs = [];
    $left = [];
    $add = static function (string $id, string $actor, string $pass) use (&$acs): void {
        $acs[$id] = [$id, $actor, $pass];
    };
    $stores = $setup['stores'];

    foreach ($stores as $store) {
        $s = $store['name'];
        foreach ($store['locales'] as $locale) {
            $lang = va_lang($locale);
            $add("storefront.{$s}." . va_part($locale), 'guest', "`/{$s}/{$lang}/` answers 200, and the `lang` attribute of the `<html>` element starts with `{$lang}`");
        }
    }
    foreach ($stores as $store) {
        $s = $store['name'];
        foreach ($store['locales'] as $locale) {
            $lang = va_lang($locale);
            $add("listing.{$s}." . va_part($locale), 'guest', "a category listing under `/{$s}/{$lang}/` renders more than 0 product tiles, and the `img src` of the first tile loads (200, body not empty)");
        }
    }
    foreach ($stores as $store) {
        $s = $store['name'];
        foreach ($store['currencies'] as $currency) {
            $add("pdp-price.{$s}." . va_part($currency), 'company user (logged in)', "a PDP of store {$s} with currency {$currency} selected shows a price in {$currency}");
        }
    }
    foreach ($stores as $store) {
        $s = $store['name'];
        $add("cart.{$s}", 'company user (logged in)', "add to cart in store {$s}; the cart page loaded again holds the item (a 200 with an empty cart, a `MissingTranslationException` or a threshold message is a FAIL)");
        $add("checkout.{$s}", 'company user (logged in)', "a checkout in store {$s} places an order: the success page shows, and `spy_sales_order` holds the order with store {$s}");
    }
    foreach ($stores as $store) {
        $s = $store['name'];
        foreach ($store['locales'] as $locale) {
            $lang = va_lang($locale);
            $add("home-blocks.{$s}." . va_part($locale), 'guest', "`/{$s}/{$lang}/` renders every content slot block the page declares (the carousel slides and at least one section below it); a 200 with no block is a FAIL");
        }
    }
    foreach ($stores as $store) {
        $s = $store['name'];
        foreach ($store['locales'] as $locale) {
            $lang = va_lang($locale);
            $add("auth.{$s}." . va_part($locale), 'anonymous visitor', "`/{$s}/{$lang}/customer/overview` answers 302 with a redirect to the login page");
        }
    }
    foreach ($stores as $store) {
        $s = $store['name'];
        foreach ($store['locales'] as $locale) {
            $add("raw-keys.{$s}." . va_part($locale), 'guest, and company user for the cart', 'on ' . VA_KEY_PAGES . " of store {$s} in {$locale}: no text node and no `aria-label`, `title`, `alt`, `placeholder` or `value` attribute shows a raw glossary key (a dotted key such as `cart.cart`) or a `%s`/`%d` placeholder");
        }
    }

    $deployApps = va_deploy_apps($root);
    foreach (VA_APPS as $app => [$actor, $pass]) {
        if (in_array($app, $setup['disabled'], true)) {
            $left[] = "`app.{$app}`: switched off (services.applications_disabled in " . VA_SETUP . ')';
        } elseif ($deployApps === null) {
            $left[] = "`app.{$app}`: no " . VA_DEPLOY;
        } elseif (!in_array($app, $deployApps, true)) {
            $left[] = "`app.{$app}`: not an application of " . VA_DEPLOY;
        } else {
            $add("app.{$app}", $actor, $pass);
        }
    }

    if ($setup['colors'] !== []) {
        $list = implode(', ', array_map(static fn (string $k, string $v): string => "{$k} {$v}", array_keys($setup['colors']), $setup['colors']));
        $add('theme.colors', 'guest', "the storefront renders the brand colours ({$list}) in the computed style of the header and a primary button");
    } else {
        $left[] = '`theme.colors`: the setup sets no brand colour';
    }
    if ($setup['logo'] !== null) {
        $add('theme.logo', 'guest', "the header logo of every store is the project asset ({$setup['logo']}), not the Spryker logo, and loads (200)");
    } else {
        $left[] = '`theme.logo`: the setup sets no logo';
    }

    $names = array_column($stores, 'name');
    $add('db.stores', 'verifier (read-only SQL)', '`spy_store` holds exactly the stores ' . implode(', ', $names));
    foreach ($stores as $store) {
        $s = $store['name'];
        $add("db.store.{$s}", 'verifier (read-only SQL)', "store {$s}: its locales are exactly " . implode(', ', $store['locales']) . ' and its currencies are exactly ' . implode(', ', $store['currencies']));
    }
    foreach ($stores as $store) {
        $s = $store['name'];
        foreach ($store['locales'] as $locale) {
            $add("search.{$s}." . va_part($locale), 'verifier (search index)', "the search index of store {$s} holds more than 0 product documents for locale {$locale}");
        }
    }

    $storeOf = [];
    foreach ($stores as $store) {
        foreach ($store['locales'] as $locale) {
            $storeOf[$locale] ??= $store['name'];
        }
    }
    $files = va_import_files($root);
    $skipped = [];
    $types = va_types($files, $root, $skipped);
    foreach (VA_TYPES as $kind => [$entity, , $title, $pass]) {
        if (!isset($types[$kind])) {
            $left[] = "`type.{$kind}`: no {$title} in the import data (entity {$entity})" . (isset($skipped[$kind]) ? "; {$skipped[$kind]}" : '');
            continue;
        }
        [$sku, $file] = $types[$kind];
        foreach ($storeOf as $locale => $s) {
            $lang = va_lang($locale);
            $add("type.{$kind}." . va_part($locale), 'company user (logged in)', "{$title}, store {$s}, `/{$s}/{$lang}/`: " . sprintf($pass, $sku) . " (from {$file})");
            if ($kind === 'configurable') {
                $add('configurator.' . va_part($locale), 'company user (logged in)', "store {$s}, `/{$s}/{$lang}/`: on the PDP of `{$sku}`, the configure button opens the configurator page; a choice saved there returns to the PDP, and add to cart puts the configured item in the cart (from {$file})");
            }
        }
    }

    if ($setup['translate'] === []) {
        $left[] = '`translation`: no translated locale (localize.locales is empty)';
    } elseif (va_status_word($setup['translateStatus']) !== 'done') {
        $left[] = "`translation`: translate-content has not run (its row is `{$setup['translateStatus']}`); write the list again after it";
    } else {
        $glossary = va_glossary($files);
        foreach ($setup['translate'] as $locale) {
            if (!isset($storeOf[$locale])) {
                $left[] = '`translation.' . va_part($locale) . "`: {$locale} is not a locale of a store";
                continue;
            }
            $s = $storeOf[$locale];
            $sample = va_sample($glossary, $locale);
            $keys = $sample === []
                ? 'the keys ' . implode(', ', array_map(static fn (string $k): string => "`{$k}`", array_slice(VA_SAMPLE_KEYS, 0, VA_SAMPLE_SIZE))) . ' show text that differs from the en_US text (the import data holds no such text)'
                : implode('; ', array_map(static fn (string $k, string $v): string => "`{$k}` shows \"" . mb_strimwidth(str_replace('|', '/', $v), 0, 40, '…') . '"', array_keys($sample), $sample));
            $add('translation.' . va_part($locale), 'guest', "store {$s}, `/{$s}/" . va_lang($locale) . "/`: {$keys}");
        }
    }

    [$cypressDir, $smoke] = va_cypress($root);
    $where = $cypressDir ?? (implode(' or ', VA_CYPRESS_DIRS) . ' (no Cypress folder found)');
    if ($setup['purpose'] === 'demo') {
        $spec = $smoke !== null ? "`npx cypress run --spec \"{$smoke}\"`" : '`npx cypress run --spec <the smoke spec>` (no spec with `smoke` in its path found)';
        $add('cypress.smoke', 'verifier (host shell)', "in {$where}, {$spec} exits 0 with 0 failing tests; the verdict reason gives the passing and failing counts");
    } else {
        $add('cypress.full', 'verifier (host shell)', "in {$where}, the full suite (`npx cypress run`) runs once after the first green boot and exits 0 with 0 failing tests; the verdict reason gives the passing and failing counts (the baseline of the generated CI)");
    }

    return ['acs' => array_values($acs), 'left' => $left];
}

/** The status word of a Steps cell: `done (…)` → `done`. */
function va_status_word(string $status): string
{
    return strtolower(trim((string) preg_replace('/^([a-z\/ -]+?)(\s*[(:].*)?$/i', '$1', str_replace(['*', '`'], '', $status))));
}

/** @param array{acs: list<array{0: string, 1: string, 2: string}>, left: list<string>} $built */
function va_render(array $built): string
{
    $out = "# Verifier ACs\n\n"
        . "Written by `verifier-acs.php write` from " . VA_SETUP . " and the project. Do not edit this file: `wizard-step.php done boot-and-verify` builds the list again and compares the ids.\n\n"
        . "Each line: number, id, owner, actor, pass condition. Owner `script`: `verifier-run.php` checks the AC. Owner `verifier`: hand the AC to spryker-verifier with its id, with the ids that `verifier-run.php` lists for the verifier. The verdict line is `VERDICT <id>: PASS|FAIL|BLOCKED <reason>`. Add an AC with a new id when needed; never drop one (a missing verdict needs `AC <id>` in --deviations).\n\n"
        . "## ACs\n\n";
    foreach ($built['acs'] as $n => [$id, $actor, $pass]) {
        $out .= sprintf("%d. `%s` | %s | %s | %s\n", $n + 1, $id, va_owner($id), $actor, $pass);
    }
    $out .= "\n## Left out\n\n";
    $out .= $built['left'] === [] ? "- none\n" : implode('', array_map(static fn (string $l): string => "- {$l}\n", $built['left']));

    return $out;
}

/**
 * The ids of a written list: the `<n>. \`<id>\`` lines of `## ACs`.
 *
 * @return list<string>
 */
function va_read_ids(string $text): array
{
    preg_match_all('/^\d+\.\s+`([A-Za-z0-9._-]+)`/m', $text, $m);

    return $m[1];
}

/**
 * The owner of an id: `script` for the ids verifier-run.php checks (VA_SCRIPT_IDS, and `type.<kind>.<locale>`
 * for a kind of VA_TYPES), else `verifier` (cart, checkout, configurator, theme, cypress, an added id).
 */
function va_owner(string $id): string
{
    $parts = explode('.', $id);
    $type = count($parts) === 3 && $parts[0] === 'type' && isset(VA_TYPES[$parts[1]]);

    return $type || preg_match(VA_SCRIPT_IDS, $id) === 1 ? VA_OWNER_SCRIPT : VA_OWNER_VERIFIER;
}

/**
 * The owner of each id of a written list: the field after the id (`script` or `verifier`); a line without
 * it (an older list) or with another word gets va_owner() of the id.
 *
 * @return array<string, string> id => owner
 */
function va_read_owners(string $text): array
{
    preg_match_all('/^\d+\.\s+`([A-Za-z0-9._-]+)`(?:\s*\|\s*([a-z]+)\s*\|)?/m', $text, $m, PREG_SET_ORDER);
    $owners = [];
    foreach ($m as $match) {
        $owner = $match[2] ?? '';
        $owners[$match[1]] = in_array($owner, [VA_OWNER_SCRIPT, VA_OWNER_VERIFIER], true) ? $owner : va_owner($match[1]);
    }

    return $owners;
}

/**
 * The check of `wizard-step.php done boot-and-verify`: the written list against a fresh build.
 *
 * @return array{ids: list<string>, problems: list<string>}
 */
function va_expected(string $root): array
{
    $built = va_build($root);
    if (is_string($built)) {
        return ['ids' => [], 'problems' => ['the verifier AC list cannot be built: ' . $built]];
    }
    $path = $root . '/' . VA_FILE;
    $fresh = array_column($built['acs'], 0);
    if (!is_file($path)) {
        return ['ids' => $fresh, 'problems' => [VA_FILE . ' missing (run `php ' . __FILE__ . ' write` and hand the verifier its ACs)']];
    }
    $written = va_read_ids((string) file_get_contents($path));
    $gone = array_values(array_diff($fresh, $written));
    $extra = array_values(array_diff($written, $fresh));
    if ($gone !== [] || $extra !== []) {
        return ['ids' => $fresh, 'problems' => [VA_FILE . ' is not the built list (' . ($gone !== [] ? 'not in the file: ' . implode(', ', array_slice($gone, 0, 6)) : '') . ($gone !== [] && $extra !== [] ? '; ' : '') . ($extra !== [] ? 'not built: ' . implode(', ', array_slice($extra, 0, 6)) : '') . '): run `verifier-acs.php write` again and hand the verifier the new ACs']];
    }

    return ['ids' => $written, 'problems' => []];
}

/** @param list<string> $argv */
function va_main(array $argv): int
{
    $args = array_slice($argv, 1);
    if ($args === [] || array_intersect($args, ['--help', '-h', 'help']) !== []) {
        echo VA_HELP;

        return $args === [] ? 2 : 0;
    }
    if ($args !== ['write']) {
        fwrite(STDERR, "Usage: php verifier-acs.php write — see --help\n");

        return 2;
    }
    $root = (string) realpath((string) getcwd());
    if (!is_file($root . '/composer.json')) {
        fwrite(STDERR, "Not a project root (no composer.json in {$root}): run from the project root. Nothing written.\n");

        return 2;
    }
    $built = va_build($root);
    if (is_string($built)) {
        fwrite(STDERR, $built . ". Nothing written.\n");

        return 2;
    }
    $dir = $root . '/.ai-dev';
    $target = $root . '/' . VA_FILE;
    if ((file_exists($dir) && realpath($dir) !== $dir) || is_link($target)) {
        fwrite(STDERR, 'refused: .ai-dev or ' . VA_FILE . " is a symlink; nothing written\n");

        return 2;
    }
    if (!is_dir($dir)) {
        @mkdir($dir, 0777, true);
    }
    if (@file_put_contents($target, va_render($built)) === false) {
        fwrite(STDERR, 'Cannot write ' . VA_FILE . ".\n");

        return 2;
    }
    $script = count(array_filter(array_column($built['acs'], 0), static fn (string $id): bool => va_owner($id) === VA_OWNER_SCRIPT));
    echo 'written: ' . VA_FILE . ' — ' . count($built['acs']) . ' AC(s) (' . $script . ' for verifier-run.php, ' . (count($built['acs']) - $script) . ' for the verifier), ' . count($built['left']) . " left out\n";
    foreach ($built['left'] as $line) {
        echo '  left out: ' . str_replace('`', '', $line) . "\n";
    }

    return 0;
}

if (realpath($argv[0] ?? '') === __FILE__) {
    exit(va_main($argv));
}

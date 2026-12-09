<?php

declare(strict_types=1);

/**
 * translate.php — read-only helpers for translate-content.
 *
 *   harvest  --locale <l> [--from en_US] [--out <csv>]       existing translations from the work tree, other git branches and vendor
 *   url-map  --locale <l> [--redirects <csv>] [--out <csv>]  old -> new category URL map from spy_url_redirect
 *   kv-check --resource translation --key <k> --locales a,b --db <N> [--glossary <dir>] [--container <name>]
 *
 * Writes only under .ai-dev/ of the project (the working folder). Exit 0 good, 1 negative verdict,
 * 2 could not run. No mode applies, imports or publishes anything. Prints at most 12 lines.
 */

const TRANSLATE_USAGE = <<<'TXT'
usage: translate.php <harvest|url-map|kv-check> [flags]
  harvest  --locale <l> [--from en_US] [--out <csv>]
           Existing translations for one locale, from data/import (work tree), the other git branches and
           vendor/*/*/data/import, as a source,target,origin map (default .ai-dev/translation-harvest.<l>.csv).
           Two sources that disagree on one source text: the first wins (work tree, branches, vendor); the
           rest go to .ai-dev/translation-harvest.<l>.conflicts.csv. Exit 0 map written, 1 nothing found.
  url-map  --locale <l> [--redirects <csv>] [--out <csv>]
           The old -> new URL map from the redirects the category import created, as source,target
           (default .ai-dev/urlmap.<l>.csv). Reads spy_url_redirect through `docker/sdk cli "mariadb ..."`
           (--db-name, default spryker), or a CSV with url,to_url columns (--redirects). Prints the
           apply-translations command to run; it does not run it. Exit 0 map written, 1 no redirect.
  kv-check --resource translation --key <k> --locales a,b --db <N> [--glossary <dir>] [--container <name>]
           Reads kv:translation:<locale lower>:<key lower> in the key-value container for each locale and
           prints value and _timestamp side by side. With --glossary, compares each value with the
           glossary.<locale>.csv row of the key. Verdict per locale: ok, stale (value differs or timestamp
           older than the newest locale by more than 300 s), missing. Exit 0 all ok, 1 otherwise.
exit codes: 0 good | 1 negative verdict | 2 could not run
TXT;

/** @return array{header: list<string>, rows: list<array<string,string>>} */
function translate_parse_csv(string $text): array
{
    $h = fopen('php://memory', 'r+');
    fwrite($h, $text);
    rewind($h);
    $header = null;
    $rows = [];
    while (($rec = fgetcsv($h, 0, ',', '"', '')) !== false) {
        if ($rec === [null]) {
            continue;
        }
        if ($header === null) {
            $rec[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $rec[0]);
            $header = array_map('strval', $rec);
            continue;
        }
        $row = [];
        foreach ($header as $i => $name) {
            $row[$name] = (string) ($rec[$i] ?? '');
        }
        $rows[] = $row;
    }
    fclose($h);

    return ['header' => $header ?? [], 'rows' => $rows];
}

/** @param list<list<string>> $rows */
function translate_csv_text(array $rows): string
{
    $h = fopen('php://memory', 'r+');
    foreach ($rows as $r) {
        fputcsv($h, $r, ',', '"', '');
    }
    rewind($h);

    return (string) stream_get_contents($h);
}

/** Is this column base display text? (the url, key, image, class and code families are not) */
function translate_is_display_base(string $base): bool
{
    if (preg_match('/^attribute_key_\d+$/', $base) === 1) {
        return false;
    }
    if (in_array($base, ['key_translation', 'value_translations'], true)) {
        return true;
    }

    return preg_match('/(^|[._-])(name|description|title|subtitle|content|alt_?text|text|label|placeholder|meta_title|meta_description|meta_keywords|value_\d+|message)([._\d-]|$)/i', $base) === 1
        && preg_match('/(url|image|link|class|sku|code|key)/i', $base) !== 1;
}

/**
 * source,target pairs of one CSV text for one locale: `<base>.<from>` -> `<base>.<locale>` column pairs,
 * and the glossary shape (key,translation,locale) joined by key.
 *
 * @return array<string,string> source text => target text
 */
function translate_pairs(string $csv, string $locale, string $from): array
{
    $data = translate_parse_csv($csv);
    $pairs = [];
    $letters = static fn (string $v): bool => preg_match_all('/\p{L}/u', strip_tags($v)) >= 2;
    if (in_array('key', $data['header'], true) && in_array('translation', $data['header'], true) && in_array('locale', $data['header'], true)) {
        $src = [];
        $dst = [];
        foreach ($data['rows'] as $r) {
            if ($r['locale'] === $from) {
                $src[$r['key']] = $r['translation'];
            } elseif ($r['locale'] === $locale) {
                $dst[$r['key']] = $r['translation'];
            }
        }
        foreach ($dst as $k => $t) {
            if (isset($src[$k]) && $t !== '' && $t !== $src[$k] && $src[$k] !== '' && !str_starts_with($t, '/')) {
                $pairs[$src[$k]] ??= $t;
            }
        }

        return $pairs;
    }
    foreach ($data['header'] as $col) {
        if (!str_ends_with($col, '.' . $locale)) {
            continue;
        }
        $base = substr($col, 0, -strlen($locale) - 1);
        $srcCol = $base . '.' . $from;
        if (!in_array($srcCol, $data['header'], true) || !translate_is_display_base($base)) {
            continue;
        }
        foreach ($data['rows'] as $r) {
            $s = trim($r[$srcCol]);
            $t = trim($r[$col]);
            if ($s !== '' && $t !== '' && $s !== $t && $letters($s)) {
                $pairs[$s] ??= $t;
            }
        }
    }

    return $pairs;
}

/**
 * The CSV texts to harvest from, in priority order.
 *
 * @param callable(list<string>):?string $git runs git with the arguments, returns stdout or null
 * @return list<array{origin:string, csv:string}>
 */
function translate_collect_sources(string $root, string $locale, callable $git): array
{
    $out = [];
    $grab = static function (string $dir, string $prefix) use (&$out): void {
        if (!is_dir($dir)) {
            return;
        }
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            if ($f->isFile() && strtolower($f->getExtension()) === 'csv') {
                $out[] = ['origin' => $prefix . substr($f->getPathname(), strlen(dirname($dir)) + 1), 'csv' => (string) file_get_contents($f->getPathname())];
            }
        }
    };
    $grab($root . '/data/import', 'tree:');
    $current = trim((string) $git(['rev-parse', '--abbrev-ref', 'HEAD']));
    foreach (array_filter(array_map('trim', explode("\n", (string) $git(['for-each-ref', '--format=%(refname:short)', 'refs/heads', 'refs/remotes'])))) as $branch) {
        if ($branch === $current || str_ends_with($branch, '/HEAD')) {
            continue;
        }
        foreach (array_filter(array_map('trim', explode("\n", (string) $git(['ls-tree', '-r', '--name-only', $branch, '--', 'data/import'])))) as $path) {
            if (!str_ends_with(strtolower($path), '.csv')) {
                continue;
            }
            $text = $git(['show', $branch . ':' . $path]);
            if ($text !== null && (str_contains($text, '.' . $locale) || str_contains($text, $locale))) {
                $out[] = ['origin' => 'branch:' . $branch . ':' . $path, 'csv' => $text];
            }
        }
    }
    foreach (glob($root . '/vendor/*/*/data/import', GLOB_ONLYDIR) ?: [] as $dir) {
        $grab($dir, 'vendor:' . substr($dir, strlen($root . '/vendor/'), -strlen('/data/import')) . ':');
    }

    return $out;
}

/**
 * @param list<array{origin:string, csv:string}> $sources
 * @return array{map: array<string,array{target:string, origin:string}>, conflicts: list<array{source:string, target:string, origin:string, kept:string}>}
 */
function translate_harvest(array $sources, string $locale, string $from): array
{
    $map = [];
    $conflicts = [];
    foreach ($sources as $s) {
        if (!str_contains($s['csv'], $locale)) {
            continue;
        }
        foreach (translate_pairs($s['csv'], $locale, $from) as $src => $target) {
            if (!isset($map[$src])) {
                $map[$src] = ['target' => $target, 'origin' => $s['origin']];
            } elseif ($map[$src]['target'] !== $target) {
                $conflicts[] = ['source' => $src, 'target' => $target, 'origin' => $s['origin'], 'kept' => $map[$src]['target']];
            }
        }
    }

    return ['map' => $map, 'conflicts' => $conflicts];
}

/**
 * url-map rows from redirect rows (url,to_url): only a changed path is a mapping.
 *
 * @param list<array<string,string>> $redirects
 * @return list<array{0:string,1:string}>
 */
function translate_url_map(array $redirects): array
{
    $map = [];
    foreach ($redirects as $r) {
        $from = trim($r['url'] ?? '');
        $to = trim($r['to_url'] ?? '');
        if ($from !== '' && $to !== '' && $from !== $to) {
            $map[$from] = $to;
        }
    }
    ksort($map);

    return array_map(static fn (string $k, string $v): array => [$k, $v], array_keys($map), array_values($map));
}

/** The read-only redirect query. */
function translate_redirect_sql(string $locale): string
{
    return "SELECT u.url, r.to_url FROM spy_url u JOIN spy_url_redirect r ON r.id_url_redirect = u.fk_resource_redirect JOIN spy_locale l ON l.id_locale = u.fk_locale WHERE l.locale_name = '" . preg_replace('/[^A-Za-z_]/', '', $locale) . "'";
}

/** The KV key: both the locale and the key are lowercased. */
function translate_kv_key(string $resource, string $locale, string $key): string
{
    return 'kv:' . $resource . ':' . strtolower($locale) . ':' . strtolower($key);
}

/**
 * Verdict per locale from the stored value, with the glossary value to compare, when known.
 *
 * @param array<string,?array{value:?string, ts:?int}> $stored locale => decoded entry or null (key absent)
 * @param array<string,string> $expected locale => glossary value
 * @return array<string,array{verdict:string, value:?string, ts:?int, why:string}>
 */
function translate_kv_verdicts(array $stored, array $expected, int $lag = 300): array
{
    $newest = 0;
    foreach ($stored as $e) {
        $newest = max($newest, (int) ($e['ts'] ?? 0));
    }
    $out = [];
    foreach ($stored as $loc => $e) {
        if ($e === null) {
            $out[$loc] = ['verdict' => 'missing', 'value' => null, 'ts' => null, 'why' => 'key not found (lowercased lookup)'];
        } elseif (isset($expected[$loc]) && $e['value'] !== $expected[$loc]) {
            $out[$loc] = ['verdict' => 'stale', 'value' => $e['value'], 'ts' => $e['ts'], 'why' => 'value differs from the glossary'];
        } elseif ($e['ts'] !== null && $newest - $e['ts'] > $lag) {
            $out[$loc] = ['verdict' => 'stale', 'value' => $e['value'], 'ts' => $e['ts'], 'why' => 'timestamp older than the newest locale'];
        } else {
            $out[$loc] = ['verdict' => 'ok', 'value' => $e['value'], 'ts' => $e['ts'], 'why' => ''];
        }
    }

    return $out;
}

/** Decode a stored KV entry: JSON with `value` and `_timestamp`. @return array{value:?string, ts:?int} */
function translate_kv_decode(string $raw): array
{
    $j = json_decode($raw, true);
    if (!is_array($j)) {
        return ['value' => $raw, 'ts' => null];
    }

    return ['value' => isset($j['value']) ? (string) $j['value'] : null, 'ts' => isset($j['_timestamp']) ? (int) $j['_timestamp'] : null];
}

/** Run a program without a shell. @return array{code:int, out:string} */
function translate_run(array $argv, ?string $cwd = null): array
{
    $proc = @proc_open($argv, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cwd);
    if (!is_resource($proc)) {
        return ['code' => 127, 'out' => ''];
    }
    $out = (string) stream_get_contents($pipes[1]);
    stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return ['code' => proc_close($proc), 'out' => $out];
}

function translate_flags(array $args): array
{
    $o = [];
    for ($i = 0; $i < count($args); $i++) {
        if (str_starts_with($args[$i], '--')) {
            $o[substr($args[$i], 2)] = $args[++$i] ?? '';
        }
    }

    return $o;
}

function translate_write(string $path, string $body): bool
{
    @mkdir(dirname($path), 0777, true);

    return file_put_contents($path, $body) !== false;
}

/**
 * @param array{git?:callable, run?:callable} $probes replaceable host, database and storage probes
 */
function translate_main(array $argv, string $cwd, array $probes = []): int
{
    $mode = $argv[1] ?? '';
    if ($mode === '' || in_array('--help', $argv, true) || in_array($mode, ['-h', 'help'], true)) {
        echo TRANSLATE_USAGE . "\n";

        return $mode === '' ? 2 : 0;
    }
    $o = translate_flags(array_slice($argv, 2));
    $locale = (string) ($o['locale'] ?? '');
    $git = $probes['git'] ?? static fn (array $a): ?string => (($r = translate_run(array_merge(['git', '-C', $cwd], $a))) && $r['code'] === 0) ? $r['out'] : null;
    $run = $probes['run'] ?? 'translate_run';
    $ai = $cwd . '/.ai-dev';

    if ($mode === 'harvest') {
        if ($locale === '') {
            fwrite(STDERR, "harvest: --locale is required\n");

            return 2;
        }
        $from = (string) ($o['from'] ?? 'en_US');
        $res = translate_harvest(translate_collect_sources($cwd, $locale, $git), $locale, $from);
        $out = (string) ($o['out'] ?? $ai . '/translation-harvest.' . $locale . '.csv');
        $rows = [['source', 'target', 'origin']];
        $byOrigin = [];
        foreach ($res['map'] as $s => $m) {
            $rows[] = [$s, $m['target'], $m['origin']];
            $key = (string) preg_replace('~^(tree|branch:[^:]+|vendor:[^:]+):.*$~', '$1', $m['origin']);
            $byOrigin[$key] = ($byOrigin[$key] ?? 0) + 1;
        }
        if (count($rows) === 1) {
            echo "harvest {$locale}: no existing translation found in the work tree, other branches or vendor\n";

            return 1;
        }
        if (!translate_write($out, translate_csv_text($rows))) {
            fwrite(STDERR, "harvest: cannot write {$out}\n");

            return 2;
        }
        $conf = preg_replace('/\.csv$/', '', $out) . '.conflicts.csv';
        $cRows = [['source', 'target', 'origin', 'kept']];
        foreach ($res['conflicts'] as $c) {
            $cRows[] = [$c['source'], $c['target'], $c['origin'], $c['kept']];
        }
        translate_write($conf, translate_csv_text($cRows));
        echo 'harvest ' . $locale . ': ' . (count($rows) - 1) . " texts -> {$out}\n";
        arsort($byOrigin);
        foreach (array_slice($byOrigin, 0, 6, true) as $origin => $n) {
            echo "  {$n} from {$origin}\n";
        }
        echo '  ' . count($res['conflicts']) . " conflicts -> {$conf}\n";

        return 0;
    }

    if ($mode === 'url-map') {
        if ($locale === '') {
            fwrite(STDERR, "url-map: --locale is required\n");

            return 2;
        }
        if (isset($o['redirects'])) {
            if (!is_file($o['redirects'])) {
                fwrite(STDERR, "url-map: cannot read {$o['redirects']}\n");

                return 2;
            }
            $redirects = translate_parse_csv((string) file_get_contents($o['redirects']))['rows'];
        } else {
            $r = $run(['docker/sdk', 'cli', 'mariadb -h database -u spryker -psecret -D ' . ($o['db-name'] ?? 'spryker') . ' --batch --skip-column-names -e "' . translate_redirect_sql($locale) . '"'], $cwd);
            if ($r['code'] !== 0) {
                fwrite(STDERR, "url-map: the redirect query failed (exit {$r['code']}). Run DESCRIBE on spy_url and spy_url_redirect, then pass the result with --redirects <csv>.\n");

                return 2;
            }
            $redirects = [];
            foreach (array_filter(explode("\n", $r['out'])) as $line) {
                $p = explode("\t", $line);
                $redirects[] = ['url' => $p[0] ?? '', 'to_url' => $p[1] ?? ''];
            }
        }
        $map = translate_url_map($redirects);
        if ($map === []) {
            echo "url-map {$locale}: no redirect with a changed path. The category names were not re-imported, or the locale is wrong.\n";

            return 1;
        }
        $out = (string) ($o['out'] ?? $ai . '/urlmap.' . $locale . '.csv');
        if (!translate_write($out, translate_csv_text(array_merge([['source', 'target']], $map)))) {
            fwrite(STDERR, "url-map: cannot write {$out}\n");

            return 2;
        }
        echo 'url-map ' . $locale . ': ' . count($map) . " redirects -> {$out}\n";
        echo "Apply it (not run here), one command over the four files:\n";
        echo "  php <CSV> apply-translations navigation_node.csv cms_page.csv content_banner.csv category.csv --source-column url.{$locale} --target-column url.{$locale} --map {$out} --in-place\n";

        return 0;
    }

    if ($mode === 'kv-check') {
        $locales = array_values(array_filter(array_map('trim', explode(',', (string) ($o['locales'] ?? '')))));
        $key = (string) ($o['key'] ?? '');
        if (($o['resource'] ?? '') !== 'translation' || $key === '' || $locales === [] || !isset($o['db']) || !ctype_digit((string) $o['db'])) {
            fwrite(STDERR, "kv-check: --resource translation, --key, --locales and --db <number from the deploy key_value_store config> are required\n");

            return 2;
        }
        $container = (string) ($o['container'] ?? '');
        if ($container === '') {
            $ps = $run(['docker', 'ps', '--format', '{{.Names}}'], $cwd);
            foreach (explode("\n", $ps['out']) as $name) {
                if (str_ends_with(trim($name), '_key_value_store_1')) {
                    $container = trim($name);
                    break;
                }
            }
        }
        if ($container === '') {
            fwrite(STDERR, "kv-check: no <ns>_key_value_store_1 container found; pass --container\n");

            return 2;
        }
        $stored = [];
        foreach ($locales as $loc) {
            $r = $run(['docker', 'exec', $container, 'valkey-cli', '-n', (string) $o['db'], 'GET', translate_kv_key('translation', $loc, $key)], $cwd);
            if ($r['code'] !== 0) {
                fwrite(STDERR, "kv-check: valkey-cli failed for {$loc} (exit {$r['code']})\n");

                return 2;
            }
            $stored[$loc] = trim($r['out']) === '' ? null : translate_kv_decode(trim($r['out']));
        }
        $expected = [];
        if (isset($o['glossary'])) {
            foreach ($locales as $loc) {
                foreach (glob(rtrim($o['glossary'], '/') . '/glossary.' . $loc . '.csv') ?: [] as $f) {
                    foreach (translate_parse_csv((string) file_get_contents($f))['rows'] as $row) {
                        if (($row['key'] ?? '') === $key) {
                            $expected[$loc] = $row['translation'] ?? '';
                        }
                    }
                }
            }
        }
        $verdicts = translate_kv_verdicts($stored, $expected);
        $bad = 0;
        echo 'kv-check ' . translate_kv_key('translation', '<locale>', $key) . "\n";
        foreach ($verdicts as $loc => $v) {
            $bad += $v['verdict'] === 'ok' ? 0 : 1;
            echo sprintf("  %-8s %-8s ts=%s value=%s%s\n", $loc, $v['verdict'], $v['ts'] ?? '-', mb_substr((string) ($v['value'] ?? '-'), 0, 40), $v['why'] !== '' ? ' (' . $v['why'] . ')' : '');
        }
        if ($bad > 0) {
            echo "Stale or missing: run `docker/sdk console publish:trigger-events -r translation`, drain the queues, run this check again.\n";
        }

        return $bad === 0 ? 0 : 1;
    }
    fwrite(STDERR, TRANSLATE_USAGE . "\n");

    return 2;
}

if (PHP_SAPI === 'cli' && isset($argv[0]) && realpath($argv[0]) === realpath(__FILE__)) {
    exit(translate_main($argv, (string) getcwd()));
}

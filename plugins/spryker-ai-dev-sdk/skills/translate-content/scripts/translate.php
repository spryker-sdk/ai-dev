<?php

declare(strict_types=1);

/**
 * translate.php — read-only helpers for translate-content.
 *
 *   harvest  --locale <l> [--from en_US] [--out <csv>]       existing translations from the work tree, other git branches and vendor
 *   url-map  --locale <l> [--redirects <csv>] [--out <csv>]  old -> new category URL map from spy_url_redirect
 *   kv-check --resource translation --key <k> --locales a,b --db <N> [--glossary <dir>] [--container <name>]
 *
 * Writes only .csv files under .ai-dev/translate/ of the project (the working folder), and overwrites only a
 * file it wrote itself: an --out or a locale that resolves
 * anywhere else, also through a symlink, is refused with exit 2 before any write, so no project file is overwritten. Exit 0 good, 1 negative verdict,
 * 2 could not run. No mode applies, imports or publishes anything. Prints at most 12 lines.
 */

const TRANSLATE_USAGE = <<<'TXT'
usage: translate.php <harvest|url-map|kv-check> [flags]   (locale: xx_XX; --out: .csv under .ai-dev/translate/)
  harvest  --locale <l> [--from en_US] [--out <csv>]   existing translations (work tree, other git branches,
           vendor) as source,target,origin; default .ai-dev/translate/translation-harvest.<l>.csv; the first source
           wins, the rest go to <out>.conflicts.csv. Exit 0 map written, 1 nothing found, 2 not a project.
  url-map  --locale <l> [--redirects <csv>] [--db-name <name>] [--out <csv>]   old -> new URL map
           (default .ai-dev/translate/urlmap.<l>.csv) from spy_url_redirect, or a url,to_url CSV; chains resolved.
           Prints one apply-translations command per link column; does not run it. Exit 0, 1 no redirect.
  kv-check --resource translation --key <k> --locales a,b --db <N> [--glossary <dir>] [--container <name>]
           kv:translation:<locale>:<key> value and _timestamp per locale, compared with the glossary row of
           the key when --glossary is given. Verdict: ok, stale, missing. Exit 0 all ok, 1 otherwise,
           2 a locale with no glossary row to compare.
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
    // Full ref names (`refs/...`) go to git: a short name that starts with `-` would be read as an option.
    foreach (array_filter(array_map('trim', explode("\n", (string) $git(['for-each-ref', '--format=%(refname)', 'refs/heads', 'refs/remotes'])))) as $ref) {
        if (!str_starts_with($ref, 'refs/') || $ref === 'refs/heads/' . $current || str_ends_with($ref, '/HEAD')) {
            continue;
        }
        $branch = (string) preg_replace('~^refs/(heads|remotes)/~', '', $ref);
        foreach (array_filter(array_map('trim', explode("\n", (string) $git(['ls-tree', '-r', '--name-only', $ref, '--', 'data/import'])))) as $path) {
            if (!str_ends_with(strtolower($path), '.csv')) {
                continue;
            }
            // `ls-tree` paths are relative to the project folder; `./` keeps `show` there when the project is below the repository top.
            $text = $git(['show', $ref . ':./' . $path]);
            if ($text !== null && (str_contains($text, $locale) || str_starts_with(basename($path), 'glossary'))) {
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
    // Glossary rows are joined by key over all files of one origin (work tree, one branch, one vendor
    // package), so glossary.en_US.csv and glossary.<locale>.csv pair up like one interleaved file.
    $groups = [];
    $isGlossary = [];
    foreach ($sources as $i => $s) {
        $data = translate_parse_csv($s['csv']);
        if (!in_array('key', $data['header'], true) || !in_array('translation', $data['header'], true) || !in_array('locale', $data['header'], true)) {
            continue;
        }
        $isGlossary[$i] = true;
        $g = translate_origin_group($s['origin']);
        $groups[$g] ??= ['src' => [], 'dst' => [], 'first' => $i];
        foreach ($data['rows'] as $r) {
            if ($r['locale'] === $from) {
                $groups[$g]['src'][$r['key']] ??= $r['translation'];
            } elseif ($r['locale'] === $locale) {
                $groups[$g]['dst'][$r['key']] ??= ['t' => $r['translation'], 'origin' => $s['origin']];
            }
        }
    }
    foreach ($sources as $i => $s) {
        $pairs = [];
        $origins = [];
        foreach ($groups as $g) {
            if ($g['first'] !== $i) {
                continue;
            }
            foreach ($g['dst'] as $k => $d) {
                $src = $g['src'][$k] ?? '';
                if ($src !== '' && $d['t'] !== '' && $d['t'] !== $src && !str_starts_with($d['t'], '/') && !isset($pairs[$src])) {
                    $pairs[$src] = $d['t'];
                    $origins[$src] = $d['origin'];
                }
            }
        }
        if (!isset($isGlossary[$i]) && str_contains($s['csv'], $locale)) {
            $pairs += translate_pairs($s['csv'], $locale, $from);
        }
        foreach ($pairs as $src => $target) {
            $origin = $origins[$src] ?? $s['origin'];
            if (!isset($map[$src])) {
                $map[$src] = ['target' => $target, 'origin' => $origin];
            } elseif ($map[$src]['target'] !== $target) {
                $conflicts[] = ['source' => $src, 'target' => $target, 'origin' => $origin, 'kept' => $map[$src]['target']];
            }
        }
    }

    return ['map' => $map, 'conflicts' => $conflicts];
}

/** tree, branch:<name> or vendor:<package> of an origin. */
function translate_origin_group(string $origin): string
{
    return (string) preg_replace('~^(tree|branch:[^:]+|vendor:[^:]+):.*$~', '$1', $origin);
}

/**
 * url-map rows from redirect rows (url,to_url): only a changed path is a mapping.
 *
 * @param list<array<string,string>> $redirects
 * @return list<array{0:string,1:string}>
 */
function translate_url_map(array $redirects, string $locale = ''): array
{
    $lang = strtolower(substr($locale, 0, 2));
    $map = [];
    foreach ($redirects as $r) {
        $r = array_change_key_case($r, CASE_LOWER);
        $from = trim($r['url'] ?? '');
        $to = trim($r['to_url'] ?? '');
        if ($lang !== '' && preg_match('~^/([a-z]{2})(/|$)~', $from, $m) === 1 && $m[1] !== $lang) {
            continue;
        }
        if ($from !== '' && $to !== '' && $from !== $to) {
            $map[$from] = $to;
        }
    }
    foreach ($map as $from => $to) {
        $seen = [$from => true];
        while (isset($map[$to]) && !isset($seen[$to])) {
            $seen[$to] = true;
            $to = $map[$to];
        }
        $map[$from] = $to;
    }
    $map = array_filter($map, static fn (string $to, string $from): bool => $to !== $from, ARRAY_FILTER_USE_BOTH);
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

/**
 * The absolute path of $path (relative to $root) when it stays inside $root after symlinks resolve, else null.
 */
function translate_inside(string $root, string $path): ?string
{
    $rootReal = realpath($root);
    if ($rootReal === false || $path === '') {
        return null;
    }
    $abs = str_starts_with($path, '/') ? $path : $rootReal . '/' . $path;
    $rest = [];
    $probe = $abs;
    while (!file_exists($probe) && !is_link($probe)) {
        $rest[] = basename($probe);
        $parent = dirname($probe);
        if ($parent === $probe) {
            return null;
        }
        $probe = $parent;
    }
    $real = realpath($probe);
    if ($real === false || in_array('..', $rest, true) || in_array('.', $rest, true)) {
        return null;
    }
    $full = $real . ($rest === [] ? '' : '/' . implode('/', array_reverse($rest)));

    return $full === $rootReal || str_starts_with($full, $rootReal . '/') ? $full : null;
}

/** CSVs under data/import with a `url.<l>` or `click_url.<l>` column. @return array<string,list<string>> column => relative paths */
function translate_link_columns(string $root, string $locale): array
{
    $out = [];
    $dir = $root . '/data/import';
    if (!is_dir($dir)) {
        return [];
    }
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        if (!$f->isFile() || strtolower($f->getExtension()) !== 'csv' || ($h = fopen($f->getPathname(), 'r')) === false) {
            continue;
        }
        $header = array_map(static fn ($v): string => trim((string) $v), fgetcsv($h, 0, ',', '"', '') ?: []);
        fclose($h);
        foreach (['url.' . $locale, 'click_url.' . $locale] as $col) {
            if (in_array($col, $header, true)) {
                $out[$col][] = substr($f->getPathname(), strlen($root) + 1);
            }
        }
    }
    foreach ($out as &$files) {
        sort($files);
    }

    return $out;
}

/** Did translate.php write this file? Its first line is one of the headers it writes. */
function translate_is_own_file(string $path): bool
{
    $h = @fopen($path, 'r');
    $first = $h === false ? '' : trim((string) fgets($h));
    if ($h !== false) {
        fclose($h);
    }

    return in_array($first, ['source,target,origin', 'source,target', 'source,target,origin,kept'], true);
}

/** A path as one shell word: bare when it has only safe characters. */
function translate_shell_word(string $w): string
{
    return preg_match('~^[A-Za-z0-9_./-]+$~', $w) === 1 ? $w : escapeshellarg($w);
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
    $ai = '.ai-dev/translate';
    if ($locale !== '' && preg_match('/^[a-z]{2,3}_[A-Z]{2}$/', $locale) !== 1) {
        fwrite(STDERR, "{$mode}: --locale must look like xx_XX\n");

        return 2;
    }
    $resolveOut = static function (string $out) use ($cwd, $mode): ?string {
        $path = translate_inside($cwd, $out);
        $own = (realpath($cwd) ?: $cwd) . '/.ai-dev/translate/';
        if ($path === null || !str_starts_with($path, $own) || !str_ends_with(strtolower($path), '.csv')) {
            fwrite(STDERR, "{$mode}: refused to write {$out} — its output is a .csv under .ai-dev/translate/ of the project {$cwd}\n");

            return null;
        }
        if (is_file($path) && !translate_is_own_file($path)) {
            fwrite(STDERR, "{$mode}: refused to overwrite {$out} — the file exists and translate.php did not write it\n");

            return null;
        }

        return $path;
    };

    if ($mode === 'harvest') {
        if ($locale === '') {
            fwrite(STDERR, "harvest: --locale is required\n");

            return 2;
        }
        $from = (string) ($o['from'] ?? 'en_US');
        if (!is_dir($cwd . '/data/import') && $git(['rev-parse', '--git-dir']) === null) {
            fwrite(STDERR, "harvest: {$cwd} has no data/import and no git — not a project\n");

            return 2;
        }
        $out = $resolveOut((string) ($o['out'] ?? $ai . '/translation-harvest.' . $locale . '.csv'));
        $conf = $out === null ? null : $resolveOut(preg_replace('/\.csv$/', '', $out) . '.conflicts.csv');
        if ($out === null || $conf === null) {
            return 2;
        }
        $res = translate_harvest(translate_collect_sources($cwd, $locale, $git), $locale, $from);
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
        $out = $resolveOut((string) ($o['out'] ?? $ai . '/urlmap.' . $locale . '.csv'));
        if ($out === null) {
            return 2;
        }
        $dbName = (string) ($o['db-name'] ?? 'spryker');
        if (preg_match('/^[A-Za-z0-9_]+$/', $dbName) !== 1) {
            fwrite(STDERR, "url-map: --db-name must match [A-Za-z0-9_]+\n");

            return 2;
        }
        if (isset($o['redirects'])) {
            $o['redirects'] = str_starts_with($o['redirects'], '/') ? $o['redirects'] : $cwd . '/' . $o['redirects'];
            if (!is_file($o['redirects'])) {
                fwrite(STDERR, "url-map: cannot read {$o['redirects']}\n");

                return 2;
            }
            $redirects = translate_parse_csv((string) file_get_contents($o['redirects']))['rows'];
        } else {
            $r = $run(['docker/sdk', 'cli', 'mariadb -h database -u spryker -psecret -D ' . $dbName . ' --batch --skip-column-names -e "' . translate_redirect_sql($locale) . '"'], $cwd);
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
        $map = translate_url_map($redirects, $locale);
        if ($map === []) {
            echo "url-map {$locale}: no redirect with a changed path. The category names were not re-imported, or the locale is wrong.\n";

            return 1;
        }
        if (!translate_write($out, translate_csv_text(array_merge([['source', 'target']], $map)))) {
            fwrite(STDERR, "url-map: cannot write {$out}\n");

            return 2;
        }
        echo 'url-map ' . $locale . ': ' . count($map) . " redirects -> {$out}\n";
        $links = translate_link_columns($cwd, $locale);
        if ($links === []) {
            echo "No CSV under data/import has a url.{$locale} or click_url.{$locale} column; nothing to apply.\n";

            return 0;
        }
        echo "Apply it (not run here), one command per link column, from the project root:\n";
        $mapRel = str_starts_with($out, (realpath($cwd) ?: $cwd) . '/') ? substr($out, strlen((realpath($cwd) ?: $cwd)) + 1) : $out;
        foreach ($links as $col => $files) {
            echo '  php <CSV> apply-translations ' . implode(' ', array_map('translate_shell_word', $files)) . " --source-column {$col} --target-column {$col} --map " . translate_shell_word($mapRel) . " --in-place\n";
        }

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
        $notCompared = [];
        if (isset($o['glossary'])) {
            $gdir = str_starts_with($o['glossary'], '/') ? $o['glossary'] : $cwd . '/' . $o['glossary'];
            foreach ($locales as $loc) {
                foreach (array_merge(glob(rtrim($gdir, '/') . '/glossary.' . $loc . '.csv') ?: [], glob(rtrim($gdir, '/') . '/glossary.csv') ?: []) as $f) {
                    foreach (translate_parse_csv((string) file_get_contents($f))['rows'] as $row) {
                        if (strtolower($row['key'] ?? '') === strtolower($key) && (($row['locale'] ?? $loc) === $loc)) {
                            $expected[$loc] = $row['translation'] ?? '';
                        }
                    }
                }
                if (!isset($expected[$loc])) {
                    $notCompared[] = $loc;
                }
            }
        }
        $verdicts = translate_kv_verdicts($stored, $expected);
        $bad = 0;
        echo 'kv-check ' . translate_kv_key('translation', '<locale>', $key) . "\n";
        foreach ($notCompared as $loc) {
            $verdicts[$loc] = ['verdict' => 'not-compared', 'value' => $verdicts[$loc]['value'], 'ts' => $verdicts[$loc]['ts'], 'why' => 'no glossary row'];
        }
        foreach ($verdicts as $loc => $v) {
            $bad += $v['verdict'] === 'ok' ? 0 : 1;
            echo sprintf("  %-8s %-8s ts=%s value=%s%s\n", $loc, $v['verdict'], $v['ts'] ?? '-', mb_substr((string) ($v['value'] ?? '-'), 0, 40), $v['why'] !== '' ? ' (' . $v['why'] . ')' : '');
        }
        if ($notCompared !== []) {
            echo 'Not compared: no glossary row for ' . $key . ' in ' . $o['glossary'] . ' (glossary.<locale>.csv or glossary.csv) for ' . implode(', ', $notCompared) . ".\n";

            return 2;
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

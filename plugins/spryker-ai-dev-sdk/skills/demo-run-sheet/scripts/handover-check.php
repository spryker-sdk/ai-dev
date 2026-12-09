<?php

/**
 * Checks the demo handover report: its structure, its demo points against the rehearsal, and its
 * statuses against the rehearsal.
 *
 * Usage (from the project root):
 *   php handover-check.php [structure|points|status|all] [<report>] [--rehearsal <file>]
 *
 * <report> defaults to .ai-dev/demo-handover-report.html, else .ai-dev/demo-handover-report.md.
 * The rehearsal defaults to .ai-dev/rehearsal.md; its `## Beats` table has the columns
 * `beat | as in the brief | result`.
 *
 *   structure  the seven sections in order, the required columns of each table, the status legend,
 *              each status one of the five values, each "how each part is built" row starting with
 *              one of the six labels followed by `:` or the cell end, the last demo-point group is
 *              Environment and has a row. A status is one of the five words, alone or followed by
 *              `:`, `,` or a space. Group rows are a bold first cell (`**…**`, `<b>`, `<strong>`)
 *              and no other text. In HTML, a `|` in a cell stays in its cell.
 *   points     the demo-point rows (group rows and the Environment group left out) equal the
 *              `as in the brief` column of the beats, one to one and in order; asterisks, backticks
 *              and white space are ignored. A point or a beat twice is named.
 *   status     pass -> Ready or Ready, with a note; pending -> Not yet tested; gap: -> Not built,
 *              Not built yet or Ready, with a note; blocked: -> Not yet tested, Not built or Not
 *              built yet. A result outside pass, pending, gap: <text>, blocked: <text> is a finding;
 *              in status mode, a point with no beat is a finding.
 *   all        the three checks (default). points and status need the rehearsal file.
 *
 * The report and the rehearsal must resolve inside the project root, and .ai-dev must not be a
 * symlink (exit 2, nothing written). The working folder must hold composer.json.
 *
 * Writes .ai-dev/handover-check.txt. Exit codes: 0 no finding, 1 findings, 2 cannot run (no report,
 * no rehearsal for points or status, usage).
 */

declare(strict_types=1);

const HC_SECTIONS = [
    'environment' => ['what', 'link', 'note'],
    'demo accounts' => ['person', 'login', 'company', 'use for', 'do not'],
    'products' => ['product', 'link', 'why', 'stock', 'price'],
    'categories' => ['category', 'link', 'note'],
    'demo points' => ['point', 'how to show', 'status'],
    'watch out' => [],
    'how each part' => ['feature', 'how it is done'],
];
const HC_STATUSES = ['Ready, with a note', 'Ready', 'Not yet tested', 'Not built yet', 'Not built'];
const HC_LABELS = ['Standard', 'Configured', 'Custom (small)', 'Custom (mocked)', 'Custom', 'Content page only (mocked)'];

/**
 * Markdown of a report that is Markdown or HTML: `## ` headings and `| a | b |` rows. In HTML, `<b>` and
 * `<strong>` become `**` (a group row is a bold first cell), and a `|` in cell text becomes `\|`.
 */
function hc_normalise(string $text): string
{
    if (!preg_match('/<(h[1-6]|table|tr)\b/i', $text)) {
        return $text;
    }
    $text = str_ireplace(['|', '&#124;', '&verbar;', '&vert;', '&#x7c;'], '\|', $text);
    $text = (string) preg_replace('/<\/?(b|strong)\b[^>]*>/i', '**', $text);
    $text = (string) preg_replace('/<h1[^>]*>/i', "\n# ", $text);
    $text = (string) preg_replace('/<h[2-6][^>]*>/i', "\n## ", $text);
    $text = (string) preg_replace('/<tr[^>]*>/i', "\n| ", $text);
    $text = (string) preg_replace('/<\/t[dh]>/i', ' | ', $text);
    $text = (string) preg_replace('/<\/(tr|p|li|h[1-6])>/i', "\n", $text);

    return html_entity_decode(strip_tags($text));
}

/** @return list<string> the cells of a `| a | b |` row; `\|` is a `|` inside a cell */
function hc_cells(string $line): array
{
    $inner = (string) preg_replace(['/^\s*\|/', '/(?<!\\\\)\|\s*$/'], '', $line);

    return array_map(static fn (string $c): string => trim(str_replace('\|', '|', $c)), preg_split('/(?<!\\\\)\|/', $inner) ?: []);
}

/** A group row: a bold first cell and no other text. */
function hc_is_group(array $row): bool
{
    return str_starts_with(trim($row[0] ?? ''), '**') && trim(implode('', array_slice($row, 1))) === '';
}

/**
 * @return list<array{title: string, intro: string, rows: list<list<string>>}> rows[0] is the header
 */
function hc_sections(string $md): array
{
    $sections = [];
    foreach (preg_split('/^## /m', "\n" . $md) ?: [] as $i => $block) {
        if ($i === 0) {
            continue;
        }
        $lines = explode("\n", $block);
        $section = ['title' => trim(array_shift($lines)), 'intro' => '', 'rows' => []];
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line !== '' && $line[0] === '|') {
                if (preg_match('/^\|[\s:|-]+\|?$/', $line)) {
                    continue;
                }
                $section['rows'][] = hc_cells($line);
            } elseif ($section['rows'] === []) {
                $section['intro'] .= $line . ' ';
            }
        }
        $sections[] = $section;
    }

    return $sections;
}

function hc_plain(string $text): string
{
    return strtolower(trim((string) preg_replace('/\s+/', ' ', str_replace(['*', '`'], '', $text))));
}

/** @return list<string> */
function hc_structure(string $md): array
{
    $problems = [];
    $sections = hc_sections($md);
    $keys = array_keys(HC_SECTIONS);
    if (count($sections) < count($keys)) {
        $problems[] = 'the report has ' . count($sections) . ' sections, the template has ' . count($keys);
    }
    foreach ($keys as $i => $key) {
        $section = $sections[$i] ?? null;
        if ($section === null || !str_contains(strtolower($section['title']), $key)) {
            $problems[] = 'section ' . ($i + 1) . ' is "' . ($section['title'] ?? '(missing)') . "\", expected \"{$key}\"";
            continue;
        }
        $header = array_map(static fn (string $h): string => hc_plain($h), $section['rows'][0] ?? []);
        foreach (HC_SECTIONS[$key] as $column) {
            if (array_filter($header, static fn (string $h): bool => str_starts_with($h, $column)) === []) {
                $problems[] = "section {$section['title']}: column \"{$column}\" missing";
            }
        }
    }
    $points = $sections[4] ?? null;
    if ($points !== null) {
        if (!str_contains($points['intro'], 'Ready') || !str_contains($points['intro'], 'Not built')) {
            $problems[] = 'demo points: the status legend is missing';
        }
        foreach (hc_points($md) as [$point, $status]) {
            if (hc_status_word($status) === null) {
                $problems[] = 'demo point "' . mb_substr($point, 0, 50) . '": status "' . mb_substr($status, 0, 30) . '" is not one of the five';
            }
        }
        $groups = array_values(array_filter(array_slice($points['rows'], 1), 'hc_is_group'));
        $last = $groups === [] ? null : $groups[count($groups) - 1][0];
        if ($last === null || stripos($last, 'environment') === false) {
            $problems[] = 'demo points: the last group is not Environment';
        } elseif (array_filter(hc_points($md), static fn (array $p): bool => $p[2]) === []) {
            $problems[] = 'demo points: the Environment group has no row (how to reset the demo data, and what the reset restores)';
        }
    }
    $labels = implode('|', array_map(static fn (string $l): string => preg_quote($l, '/'), HC_LABELS));
    foreach (array_slice(($sections[6] ?? ['rows' => []])['rows'], 1) as $row) {
        if (hc_is_group($row)) {
            continue;
        }
        $how = trim(str_replace(['*', '`'], '', $row[1] ?? ''));
        if (!preg_match('/^(' . $labels . ')(?=:|$)/', $how)) {
            $problems[] = 'how built "' . mb_substr(str_replace('*', '', $row[0] ?? ''), 0, 40) . '": no label at the start (one of the six, followed by `:` or the end of the cell)';
        }
    }

    return $problems;
}

/** The status word: one of the five, alone or followed by `:`, `,` or white space (`Readyish` is none). */
function hc_status_word(string $status): ?string
{
    $status = trim(str_replace(['`', '*'], '', $status));
    $words = implode('|', array_map(static fn (string $w): string => preg_quote($w, '/'), HC_STATUSES));

    return preg_match('/^(' . $words . ')(?=$|[:,]|\s)/', $status, $m) ? $m[1] : null;
}

/** @return list<array{0: string, 1: string, 2: bool}> demo point, status, in the Environment group; group rows left out */
function hc_points(string $md): array
{
    $sections = hc_sections($md);
    $points = [];
    $environment = false;
    foreach (array_slice(($sections[4] ?? ['rows' => []])['rows'], 1) as $row) {
        if (hc_is_group($row)) {
            $environment = stripos($row[0], 'environment') !== false;
            continue;
        }
        $points[] = [$row[0] ?? '', $row[2] ?? '', $environment];
    }

    return $points;
}

/** @return list<array{0: string, 1: string}> as in the brief => result */
function hc_beats(string $rehearsal): array
{
    return array_map(static fn (array $b): array => [$b[1], $b[2]], hc_beats_with_ids($rehearsal));
}

/** @return list<array{0: string, 1: string, 2: string}> beat id, as in the brief, result */
function hc_beats_with_ids(string $rehearsal): array
{
    $beats = [];
    $in = false;
    $seenHeader = false;
    foreach (preg_split('/\R/', $rehearsal) ?: [] as $line) {
        if (preg_match('/^## (.+)$/', $line, $m)) {
            $in = strcasecmp(trim($m[1]), 'Beats') === 0;
            $seenHeader = false;
        } elseif ($in && str_starts_with(ltrim($line), '|')) {
            $cells = array_map('trim', explode('|', trim(trim($line), '|')));
            if (!$seenHeader) {
                $seenHeader = true;
            } elseif (!preg_match('/^[\s:-]+$/', $cells[0])) {
                $beats[] = [$cells[0], $cells[1] ?? '', $cells[2] ?? ''];
            }
        }
    }

    return $beats;
}

/**
 * The demo points against the beats, one to one and in order. Rows of the Environment group are not
 * part of the brief: they are not compared, and a beat with the same text as one of them is left out too.
 *
 * @return list<string>
 */
function hc_compare_points(string $md, string $rehearsal): array
{
    $points = hc_points($md);
    $environment = array_map(static fn (array $p): string => hc_plain($p[0]), array_filter($points, static fn (array $p): bool => $p[2]));
    $expected = array_values(array_filter(array_map(static fn (array $b): string => hc_plain($b[0]), hc_beats($rehearsal)), static fn (string $b): bool => !in_array($b, $environment, true)));
    $actual = array_values(array_map(static fn (array $p): string => hc_plain($p[0]), array_filter($points, static fn (array $p): bool => !$p[2])));
    $problems = [];
    foreach (array_keys(array_filter(array_count_values($actual), static fn (int $n): bool => $n > 1)) as $twice) {
        $problems[] = 'demo point twice: ' . mb_substr((string) $twice, 0, 70);
    }
    foreach (array_keys(array_filter(array_count_values($expected), static fn (int $n): bool => $n > 1)) as $twice) {
        $problems[] = 'beat twice in the rehearsal: ' . mb_substr((string) $twice, 0, 70);
    }
    foreach (array_unique(array_diff($expected, $actual)) as $missing) {
        $problems[] = 'requirement not in the demo points: ' . mb_substr($missing, 0, 70);
    }
    foreach (array_unique(array_diff($actual, $expected)) as $extra) {
        $problems[] = 'demo point not in the brief: ' . mb_substr($extra, 0, 70);
    }
    if ($problems === [] && $expected !== $actual) {
        $problems[] = 'the demo points are in another order than the brief';
    }

    return $problems;
}

/**
 * The status of each demo point against the rehearsal result of its beat:
 * pass -> Ready or Ready, with a note; pending -> Not yet tested; gap: -> Not built, Not built yet or
 * Ready, with a note; blocked: -> Not yet tested, Not built or Not built yet. A result outside
 * pass, pending, gap: <text>, blocked: <text> is a finding. With $unmatched, a point (outside the
 * Environment group) with no beat is a finding.
 *
 * @return list<string>
 */
function hc_compare_status(string $md, string $rehearsal, bool $unmatched = false): array
{
    $results = [];
    foreach (hc_beats($rehearsal) as [$text, $result]) {
        $results[hc_plain($text)] = trim($result);
    }
    $allowed = [
        'pass' => ['Ready', 'Ready, with a note'],
        'pending' => ['Not yet tested'],
        'gap' => ['Not built', 'Not built yet', 'Ready, with a note'],
        'blocked' => ['Not yet tested', 'Not built', 'Not built yet'],
    ];
    $problems = [];
    foreach (hc_points($md) as [$point, $status, $environment]) {
        $result = $results[hc_plain($point)] ?? null;
        if ($result === null) {
            if ($unmatched && !$environment) {
                $problems[] = 'point "' . mb_substr($point, 0, 40) . '": no beat with this text in the rehearsal';
            }
            continue;
        }
        $word = hc_status_word($status);
        if (!preg_match('/^(pass|pending)$|^(gap|blocked): \S/', $result, $m)) {
            $problems[] = 'point "' . mb_substr($point, 0, 40) . '": rehearsal result "' . mb_substr($result, 0, 30) . '" is not pass, pending, gap: <text> or blocked: <text>';
            continue;
        }
        $kind = ($m[2] ?? '') !== '' ? $m[2] : $m[1];
        if (!in_array($word, $allowed[$kind], true)) {
            $problems[] = 'point "' . mb_substr($point, 0, 40) . "\": status \"" . ($word ?? $status) . "\", rehearsal result \"" . mb_substr($result, 0, 30) . '" (expected ' . implode(' or ', $allowed[$kind]) . ')';
        }
    }

    return $problems;
}

/** The real path of a file or folder in the project, or null when it resolves outside the project root. */
function hc_inside(string $root, string $path): ?string
{
    $real = realpath($path);

    return $real !== false && ($real === $root || str_starts_with($real, $root . '/')) ? $real : null;
}

/**
 * @return array{0: int, 1: string} exit code, summary
 */
function hc_run(string $root, string $mode, ?string $reportFile, ?string $rehearsalFile): array
{
    $root = realpath($root) ?: $root;
    $reportFile ??= is_file($root . '/.ai-dev/demo-handover-report.html') ? '.ai-dev/demo-handover-report.html' : '.ai-dev/demo-handover-report.md';
    $rehearsalFile ??= '.ai-dev/rehearsal.md';
    $at = static fn (string $f): string => $f[0] === '/' ? $f : $root . '/' . $f;
    if (!is_file($at($reportFile))) {
        return [2, "Report not found: {$reportFile}\n"];
    }
    foreach ([$reportFile, in_array($mode, ['points', 'status', 'all'], true) && is_file($at($rehearsalFile)) ? $rehearsalFile : null] as $file) {
        if ($file !== null && hc_inside($root, $at($file)) === null) {
            return [2, "Refused: {$file} resolves outside the project root (symlinks included).\n"];
        }
    }
    if (is_dir($root . '/.ai-dev') && realpath($root . '/.ai-dev') !== $root . '/.ai-dev' || is_link($root . '/.ai-dev/handover-check.txt')) {
        return [2, "Refused: .ai-dev or .ai-dev/handover-check.txt is a symlink; nothing written.\n"];
    }
    $md = hc_normalise((string) file_get_contents($at($reportFile)));
    $problems = [];
    if (in_array($mode, ['structure', 'all'], true)) {
        $problems = array_merge($problems, hc_structure($md));
    }
    if (in_array($mode, ['points', 'status', 'all'], true)) {
        if (!is_file($at($rehearsalFile))) {
            if ($mode !== 'all') {
                return [2, "Rehearsal not found: {$rehearsalFile}\n"];
            }
            $problems[] = "points and status not checked: {$rehearsalFile} missing";
        } else {
            $rehearsal = (string) file_get_contents($at($rehearsalFile));
            $problems = array_merge($problems, $mode !== 'status' ? hc_compare_points($md, $rehearsal) : [], $mode !== 'points' ? hc_compare_status($md, $rehearsal, $mode === 'status') : []);
        }
    }
    @mkdir($root . '/.ai-dev', 0775, true);
    file_put_contents($root . '/.ai-dev/handover-check.txt', $problems === [] ? "no problems\n" : '- ' . implode("\n- ", $problems) . "\n");
    $out = "Handover report check ({$mode}): " . ($problems === [] ? 'OK' : count($problems) . ' problem(s)') . "\n";
    foreach (array_slice($problems, 0, 9) as $problem) {
        $out .= '  - ' . $problem . "\n";
    }
    $out .= count($problems) > 9 ? '  ... ' . (count($problems) - 9) . " more\n" : '';

    return [$problems === [] ? 0 : 1, $out . "Detail: .ai-dev/handover-check.txt\n"];
}

if (realpath($argv[0] ?? '') === __FILE__) {
    $args = array_slice($argv, 1);
    if (in_array('--help', $args, true) || in_array('-h', $args, true)) {
        echo "Usage (from the project root): php handover-check.php [structure|points|status|all] [<report>] [--rehearsal <file>]\n";
        exit(0);
    }
    $usage = "Usage (from the project root): php handover-check.php [structure|points|status|all] [<report>] [--rehearsal <file>]\n";
    $mode = in_array($args[0] ?? '', ['structure', 'points', 'status', 'all'], true) ? array_shift($args) : 'all';
    $rehearsal = null;
    $positional = [];
    for ($i = 0; $i < count($args); $i++) {
        if ($args[$i] === '--rehearsal' || str_starts_with($args[$i], '--rehearsal=')) {
            $rehearsal = str_contains($args[$i], '=') ? substr($args[$i], 12) : ($args[++$i] ?? '');
            if ($rehearsal === '' || str_starts_with($rehearsal, '-')) {
                fwrite(STDERR, "--rehearsal needs a value.\n" . $usage);
                exit(2);
            }
        } elseif (str_starts_with($args[$i], '-')) {
            fwrite(STDERR, "Unknown option {$args[$i]}.\n" . $usage);
            exit(2);
        } else {
            $positional[] = $args[$i];
        }
    }
    $args = $positional;
    $root = (string) realpath((string) getcwd());
    if (!is_file($root . '/composer.json') || count($args) > 1) {
        fwrite(STDERR, $usage);
        exit(2);
    }
    [$code, $out] = hc_run($root, $mode, $args[0] ?? null, $rehearsal);
    echo $out;
    exit($code);
}

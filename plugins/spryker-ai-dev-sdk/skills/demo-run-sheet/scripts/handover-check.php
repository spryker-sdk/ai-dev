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
 *              one of the six labels, the last demo-point group is Environment.
 *   points     the demo-point rows (group rows left out) equal the `as in the brief` column of the
 *              beats, one to one and in order; asterisks, backticks and white space are ignored.
 *   status     pass -> Ready or Ready, with a note; gap: or blocked: -> not Ready; pending -> Not yet tested.
 *   all        the three checks (default). points and status need the rehearsal file.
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

/** Markdown of a report that is Markdown or HTML: `## ` headings and `| a | b |` rows. */
function hc_normalise(string $text): string
{
    if (!preg_match('/<(h[1-6]|table|tr)\b/i', $text)) {
        return $text;
    }
    $text = (string) preg_replace('/<h1[^>]*>/i', "\n# ", $text);
    $text = (string) preg_replace('/<h[2-6][^>]*>/i', "\n## ", $text);
    $text = (string) preg_replace('/<tr[^>]*>/i', "\n| ", $text);
    $text = (string) preg_replace('/<\/t[dh]>/i', ' | ', $text);
    $text = (string) preg_replace('/<\/(tr|p|li|h[1-6])>/i', "\n", $text);

    return html_entity_decode(strip_tags($text));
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
                $section['rows'][] = array_map('trim', explode('|', trim($line, '| ')));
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
        $header = array_map('strtolower', $section['rows'][0] ?? []);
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
        $last = null;
        foreach (array_slice($points['rows'], 1) as $row) {
            $first = $row[0] ?? '';
            if (str_starts_with($first, '**') && trim($row[1] ?? '') === '') {
                $last = $first;
                continue;
            }
            $status = $row[2] ?? '';
            if (hc_status_word($status) === null) {
                $problems[] = 'demo point "' . mb_substr($first, 0, 50) . '": status "' . mb_substr($status, 0, 30) . '" is not one of the five';
            }
        }
        if ($last === null || stripos($last, 'environment') === false) {
            $problems[] = 'demo points: the last group is not Environment';
        }
    }
    foreach (array_slice(($sections[6] ?? ['rows' => []])['rows'], 1) as $row) {
        $first = $row[0] ?? '';
        if (str_starts_with($first, '**') && trim($row[1] ?? '') === '') {
            continue;
        }
        $how = $row[1] ?? '';
        if (array_filter(HC_LABELS, static fn (string $l): bool => str_starts_with($how, $l)) === []) {
            $problems[] = 'how built "' . mb_substr($first, 0, 40) . '": no label at the start';
        }
    }

    return $problems;
}

function hc_status_word(string $status): ?string
{
    $status = trim(str_replace('`', '', $status));
    foreach (HC_STATUSES as $word) {
        if (str_starts_with($status, $word)) {
            return $word;
        }
    }

    return null;
}

/** @return list<array{0: string, 1: string}> demo point => status, group rows left out */
function hc_points(string $md): array
{
    $sections = hc_sections($md);
    $points = [];
    foreach (array_slice(($sections[4] ?? ['rows' => []])['rows'], 1) as $row) {
        if (str_starts_with($row[0] ?? '', '**') && trim($row[1] ?? '') === '') {
            continue;
        }
        $points[] = [$row[0] ?? '', $row[2] ?? ''];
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

/** @return list<string> */
function hc_compare_points(string $md, string $rehearsal): array
{
    $expected = array_map(static fn (array $b): string => hc_plain($b[0]), hc_beats($rehearsal));
    $actual = array_map(static fn (array $p): string => hc_plain($p[0]), hc_points($md));
    $problems = [];
    foreach (array_diff($expected, $actual) as $missing) {
        $problems[] = 'requirement not in the demo points: ' . mb_substr($missing, 0, 70);
    }
    foreach (array_diff($actual, $expected) as $extra) {
        $problems[] = 'demo point not in the brief: ' . mb_substr($extra, 0, 70);
    }
    if ($problems === [] && $expected !== $actual) {
        $problems[] = 'the demo points are in another order than the brief';
    }

    return $problems;
}

/** @return list<string> */
function hc_compare_status(string $md, string $rehearsal): array
{
    $results = [];
    foreach (hc_beats($rehearsal) as [$text, $result]) {
        $results[hc_plain($text)] = $result;
    }
    $problems = [];
    foreach (hc_points($md) as [$point, $status]) {
        $result = $results[hc_plain($point)] ?? null;
        if ($result === null) {
            continue;
        }
        $word = hc_status_word($status);
        $ready = $word !== null && str_starts_with($word, 'Ready');
        $kind = preg_match('/^(pass|pending|gap|blocked)/', strtolower($result), $m) ? $m[1] : 'other';
        $ok = match ($kind) {
            'pass' => $ready,
            'pending' => $word === 'Not yet tested',
            'gap', 'blocked' => !$ready,
            default => false,
        };
        if (!$ok) {
            $problems[] = 'point "' . mb_substr($point, 0, 40) . "\": status \"" . ($word ?? $status) . "\", rehearsal result \"" . mb_substr($result, 0, 30) . '"';
        }
    }

    return $problems;
}

/**
 * @return array{0: int, 1: string} exit code, summary
 */
function hc_run(string $root, string $mode, ?string $reportFile, ?string $rehearsalFile): array
{
    $reportFile ??= is_file($root . '/.ai-dev/demo-handover-report.html') ? '.ai-dev/demo-handover-report.html' : '.ai-dev/demo-handover-report.md';
    $rehearsalFile ??= '.ai-dev/rehearsal.md';
    $at = static fn (string $f): string => $f[0] === '/' ? $f : $root . '/' . $f;
    if (!is_file($at($reportFile))) {
        return [2, "Report not found: {$reportFile}\n"];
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
            $problems = array_merge($problems, $mode !== 'status' ? hc_compare_points($md, $rehearsal) : [], $mode !== 'points' ? hc_compare_status($md, $rehearsal) : []);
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
    $mode = in_array($args[0] ?? '', ['structure', 'points', 'status', 'all'], true) ? array_shift($args) : 'all';
    $rehearsal = null;
    $at = array_search('--rehearsal', $args, true);
    if ($at !== false) {
        $rehearsal = $args[$at + 1] ?? null;
        array_splice($args, $at, 2);
    }
    $root = (string) realpath((string) getcwd());
    if (!is_file($root . '/composer.json') || count($args) > 1) {
        fwrite(STDERR, "Usage (from the project root): php handover-check.php [structure|points|status|all] [<report>] [--rehearsal <file>]\n");
        exit(2);
    }
    [$code, $out] = hc_run($root, $mode, $args[0] ?? null, $rehearsal);
    echo $out;
    exit($code);
}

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
 * A `<write: …>` marker left in the report is a finding in every mode.
 *
 * The report and the rehearsal must resolve inside the project root, and .ai-dev must not be a
 * symlink (exit 2, nothing written). The working folder must hold composer.json.
 *
 * Writes .ai-dev/handover-check.txt. Exit codes: 0 no finding, 1 findings, 2 cannot run (no report,
 * no rehearsal for points or status, usage).
 *
 *   php handover-check.php skeleton [--out <file>] [--rehearsal <file>] [--verifier <file>]
 *       [--rewalk <file>] [--needs <file>] [--force]
 *
 * Writes the report skeleton: the seven sections with their columns, the status legend, one demo
 * point per beat of the rehearsal (its `as in the brief` text), the Environment group with its reset
 * row, and `<write: …>` markers for everything else. The status comes from the beat result and the
 * verifier verdict (`VERDICT <beat>: PASS|FAIL|BLOCKED <reason>` in --verifier, default
 * .ai-dev/rehearsal-verifier-report.md, the first walk; and in --rewalk, default
 * .ai-dev/rehearsal-rewalk-report.md, the re-walk after a fix batch, read when it exists: a re-walk
 * verdict wins, every other verdict is kept): pass with PASS -> Ready; blocked: <text> -> Not yet tested:
 * <text>; gap: <text>, pending, and pass without PASS -> a marker. A need of the needs list (`### <id>`
 * under `## Needs` of --needs, default .ai-dev/demo-prep.md) with no beat gets a marker row. --out
 * defaults to .ai-dev/demo-handover-report.md when the needs file says `handover_format: markdown`,
 * else .html; a .md file is Markdown, any other HTML. An existing --out file is kept unless --force.
 * Exit codes: 0 written, 2 cannot run (no rehearsal, the file exists, a path outside the project).
 */

declare(strict_types=1);

require_once __DIR__ . '/../../spryker-customization/scripts/verdict.php';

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
    foreach (preg_split('/\r\n|\r|\n/', $rehearsal) ?: [] as $line) {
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
    $raw = (string) file_get_contents($at($reportFile));
    $md = hc_normalise($raw);
    $markers = preg_match_all('/(?:<|&lt;|&#0*60;|&#x0*3c;)write:/i', $raw);
    $problems = $markers > 0 ? ["{$markers} `<write: …>` marker(s) left in the report"] : [];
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

/** A `<write: …>` marker; `<`, `>`, `|` and line breaks in the text become spaces. */
function hc_mark(string $text): string
{
    return '<write: ' . trim((string) preg_replace('/[<>|\s]+/', ' ', $text)) . '>';
}

/** @return array<string, string>|null id => title of each `### <id> — <title>` under `## Needs`; null without the section */
function hc_needs(string $text): ?array
{
    $needs = null;
    $in = false;
    foreach (preg_split('/\r\n|\r|\n/', $text) ?: [] as $line) {
        if (preg_match('/^## (.+)$/', $line, $m)) {
            $in = strcasecmp(trim($m[1]), 'Needs') === 0;
            $needs = $in ? ($needs ?? []) : $needs;
        } elseif ($in && preg_match('/^###\s+(\S+)\s*(?:[—–-]\s*)?(.*)$/u', $line, $m)) {
            $needs[rtrim($m[1], ':')] = trim($m[2]);
        }
    }

    return $needs;
}

/**
 * The status and the "how to show" cell of a beat, from its rehearsal result and its verifier verdict.
 *
 * @param array{0: string, 1: string, 2?: bool}|null $verdict [2] is true for a re-walk verdict
 *
 * @return array{0: string, 1: string}
 */
function hc_skeleton_point(string $result, ?array $verdict): array
{
    $evidence = $verdict === null ? 'no verifier verdict' : 'verifier ' . (($verdict[2] ?? false) ? 're-walk ' : '') . $verdict[0] . ($verdict[1] !== '' ? ': ' . mb_substr(vd_mask($verdict[1]), 0, 200) : '');
    $result = vd_mask(trim($result));
    $why = hc_mark('why, and what the presenter says instead; ' . $evidence);
    if ($result === 'pass' && ($verdict[0] ?? '') === 'PASS') {
        return ['Ready', hc_mark('the clicks in order: account and login, page link, values, what the customer sees; ' . $evidence)];
    }
    if (preg_match('/^blocked: (\S.*)$/', $result, $m)) {
        return ['Not yet tested: ' . $m[1], $why];
    }
    if (preg_match('/^gap: (\S.*)$/', $result, $m)) {
        return [hc_mark('Not built, Not built yet or Ready, with a note') . ': ' . $m[1], $why];
    }
    if ($result === 'pending') {
        return ['Not yet tested: ' . hc_mark('why the beat was not walked'), $why];
    }

    return [hc_mark("status; the rehearsal result is {$result}, {$evidence}; walk the beat again"), $why];
}

/**
 * The report skeleton as blocks: [h1|h2|p, text], [ul, items], [table, rows] (rows[0] is the header;
 * a group row is a bold first cell and empty cells).
 *
 * @param array<string, string>|null $needs
 *
 * @return array{0: list<array{0: string, 1: mixed}>, 1: list<string>}
 */
function hc_skeleton(string $rehearsal, string $verifier, ?array $needs, string $rewalk = ''): array
{
    // A re-walk verdict wins; every other first-walk verdict is kept (the rule of ws_rehearsal_verdicts()).
    $verdicts = array_map(static fn (array $v): array => [$v[0], $v[1], true], vd_parse($rewalk)) + vd_parse($verifier);
    $reset = 'Reset before the rehearsal and before the meeting';
    $points = [['Point', 'How to show', 'Status'], ['**' . hc_mark('section of the brief; one group row before the first point of each section') . '**', '', '']];
    $notes = [];
    $seen = [];
    foreach (hc_beats_with_ids($rehearsal) as [$id, $text, $result]) {
        $seen[$id] = true;
        if ($needs !== null && !isset($needs[$id])) {
            $notes[] = "beat {$id} is not in the needs list";
        }
        if (hc_plain($text) !== hc_plain($reset)) {
            [$status, $how] = hc_skeleton_point($result, $verdicts[$id] ?? null);
            $points[] = [$text, $how, $status];
        }
    }
    foreach (array_diff_key($needs ?? [], $seen) as $id => $title) {
        $notes[] = "need {$id} has no beat in the rehearsal";
        $points[] = [hc_mark("the requirement of need {$id} {$title} in the brief's wording; the rehearsal has no beat for it"), hc_mark('why, and what the presenter says instead'), 'Not yet tested: no rehearsal beat'];
    }
    $points[] = ['**Environment**', '', ''];
    $points[] = [$reset, hc_mark('how to reset the demo data, and what the reset restores'), hc_mark('Ready, or Not yet tested: why')];
    $blocks = [
        ['h1', hc_mark('customer') . ' × Spryker demo'],
        ['h2', '1. Environment'],
        ['table', [['What', 'Link', 'Note'], [hc_mark('the storefront per store, the Back Office and each other app the demo touches; one row each'), hc_mark('the absolute URL that demo-facts.php hosts prints'), hc_mark('the store and language prefix of the links, or what to know')]]],
        ['p', hc_mark('what the presenter does before the call and how to undo it after, or delete this line')],
        ['h2', '2. Demo accounts'],
        ['p', hc_mark('how the password is handed over, in one line')],
        ['table', [['Person', 'Login', 'Company / role', 'Use for', 'Do not'], [hc_mark('one row per account the demo uses, from demo-facts.php accounts'), hc_mark('login'), hc_mark('company and role; none on a consumer demo'), hc_mark('the demo points of the account'), hc_mark('the wrong turn to avoid, or a dash')]]],
        ['h2', '3. Products'],
        ['table', [['Product', 'Link', 'Why', 'Stock per warehouse', 'Price'], [hc_mark('one row per product, name and SKU, from demo-facts.php products'), hc_mark('link'), hc_mark('the point it makes'), hc_mark('stock per warehouse; name the out-of-stock variants'), hc_mark('the price in the demoed currency, and the price a persona sees after login')]]],
        ['h2', '4. Categories'],
        ['table', [['Category', 'Link', 'Note'], [hc_mark('one row per category, from demo-facts.php categories'), hc_mark('link'), hc_mark('the products counted from the tiles, and the facets that narrow the result')]]],
        ['h2', '5. Demo points'],
        ['p', '**Ready** = tested in the shop · **Ready, with a note** = tested; one point is named in the row · **Not yet tested** · **Not built yet** = planned · **Not built** = not part of this demo build; the row says why'],
        ['table', $points],
        ['h2', '6. Watch out during the demo'],
        ['ul', [hc_mark('each trap found while testing, with what the presenter does instead')]],
        ['h2', '7. How each part is built'],
        ['table', [['Feature', 'How it is done'], ['**' . hc_mark('area, for example Catalogue and prices') . '**', ''], [hc_mark('feature'), hc_mark('Standard, Configured, Custom, Custom (small), Custom (mocked) or Content page only (mocked), then what')]]],
    ];

    return [$blocks, $notes];
}

/** @param list<array{0: string, 1: mixed}> $blocks */
function hc_render(array $blocks, bool $html): string
{
    if (!$html) {
        $out = '';
        foreach ($blocks as [$kind, $value]) {
            $out .= match ($kind) {
                'h1' => "# {$value}\n\n",
                'h2' => "## {$value}\n\n",
                'ul' => '- ' . implode("\n- ", $value) . "\n\n",
                'table' => implode('', array_map(static fn (array $row, int $i): string => '| ' . implode(' | ', array_map(static fn (string $c): string => str_replace('|', '\|', $c), $row)) . " |\n" . ($i === 0 ? '|' . str_repeat('---|', count($row)) . "\n" : ''), $value, array_keys($value))) . "\n",
                default => "{$value}\n\n",
            };
        }

        return rtrim($out) . "\n";
    }
    $inline = static fn (string $t): string => (string) preg_replace('/\*\*(.+?)\*\*/', '<b>$1</b>', htmlspecialchars($t, ENT_QUOTES | ENT_HTML5));
    $cell = 'border:1px solid #999;padding:6px;vertical-align:top;';
    $head = $cell . 'text-align:left;background-color:#f2f2f2;';
    $styles = ['Ready, with a note' => '#1f7a3a;background-color:#eef6e8', 'Ready' => '#1f7a3a;background-color:#e4f3e8', 'Not yet tested' => '#8a5a00;background-color:#fdf3e1', 'Not built yet' => '#1f4f8a;background-color:#e6eef8', 'Not built' => '#4f4e48;background-color:#f4f3ef'];
    $title = htmlspecialchars((string) $blocks[0][1], ENT_QUOTES | ENT_HTML5);
    $out = "<!doctype html>\n<html><head><meta charset=\"utf-8\"><title>{$title}</title></head>\n<body style=\"font-family:Arial,Helvetica,sans-serif;font-size:11pt;color:#000;\">\n";
    foreach ($blocks as [$kind, $value]) {
        if ($kind !== 'table') {
            $out .= match ($kind) {
                'h1' => '<h1 style="font-size:20pt;">' . $inline($value) . '</h1>',
                'h2' => '<h2 style="font-size:15pt;">' . $inline($value) . '</h2>',
                'ul' => '<ul>' . implode('', array_map(static fn (string $i): string => '<li>' . $inline($i) . '</li>', $value)) . '</ul>',
                default => '<p>' . $inline($value) . '</p>',
            } . "\n";
            continue;
        }
        $status = array_search('Status', $value[0], true);
        $out .= "<table style=\"border-collapse:collapse;width:100%;\">\n";
        foreach ($value as $i => $row) {
            if ($i === 0) {
                $out .= '  <tr>' . implode('', array_map(static fn (string $c): string => "<th style=\"{$head}\">" . $inline($c) . '</th>', $row)) . "</tr>\n";
            } elseif (hc_is_group($row)) {
                $out .= '  <tr><td colspan="' . count($row) . "\" style=\"{$head}\">" . $inline($row[0]) . "</td></tr>\n";
            } else {
                $cells = '';
                foreach ($row as $j => $c) {
                    $word = $j === $status ? hc_status_word($c) : null;
                    $text = $word === null ? $inline($c) : "<span style=\"color:{$styles[$word]};font-weight:bold;padding:2px 6px;\">{$word}</span>" . $inline(substr($c, strlen($word)));
                    $cells .= "<td style=\"{$cell}\">{$text}</td>";
                }
                $out .= "  <tr>{$cells}</tr>\n";
            }
        }
        $out .= "</table>\n";
    }

    return $out . "</body></html>\n";
}

/**
 * @return array{0: int, 1: string} exit code, summary
 */
function hc_skeleton_run(string $root, ?string $out, ?string $rehearsalFile, ?string $verifierFile, ?string $needsFile, bool $force, ?string $rewalkFile = null): array
{
    $root = realpath($root) ?: $root;
    $rehearsalFile ??= '.ai-dev/rehearsal.md';
    $verifierFile ??= '.ai-dev/rehearsal-verifier-report.md';
    $rewalkFile ??= '.ai-dev/rehearsal-rewalk-report.md';
    $needsFile ??= '.ai-dev/demo-prep.md';
    $at = static fn (string $f): string => $f[0] === '/' ? $f : $root . '/' . $f;
    if (!is_file($at($rehearsalFile))) {
        return [2, "Rehearsal not found: {$rehearsalFile}\n"];
    }
    foreach ([$rehearsalFile, $verifierFile, $rewalkFile, $needsFile] as $file) {
        if (is_file($at($file)) && hc_inside($root, $at($file)) === null) {
            return [2, "Refused: {$file} resolves outside the project root (symlinks included).\n"];
        }
    }
    if (is_dir($root . '/.ai-dev') && realpath($root . '/.ai-dev') !== $root . '/.ai-dev') {
        return [2, "Refused: .ai-dev is a symlink; nothing written.\n"];
    }
    $needsText = is_file($at($needsFile)) ? (string) file_get_contents($at($needsFile)) : '';
    $out ??= '.ai-dev/demo-handover-report.' . (preg_match('/^\s*handover_format:\s*markdown\b/m', $needsText) ? 'md' : 'html');
    $target = $at($out);
    if (is_link($target) || file_exists($target) && !$force) {
        return [2, "Refused: {$out} exists" . (is_link($target) ? ' as a symlink' : '; --force replaces it') . ". Nothing written.\n"];
    }
    @mkdir($root . '/.ai-dev', 0775, true);
    if (hc_inside($root, dirname($target)) === null) {
        return [2, "Refused: the folder of {$out} is missing or outside the project root.\n"];
    }
    $verifier = is_file($at($verifierFile)) ? (string) file_get_contents($at($verifierFile)) : '';
    $rewalk = is_file($at($rewalkFile)) ? (string) file_get_contents($at($rewalkFile)) : '';
    $needs = hc_needs($needsText);
    [$blocks, $notes] = hc_skeleton((string) file_get_contents($at($rehearsalFile)), $verifier, $needs, $rewalk);
    $verifier === '' && $rewalk === '' && array_unshift($notes, "no verifier report ({$verifierFile}): no beat is Ready");
    $needs === null && array_unshift($notes, "no needs list (`## Needs` in {$needsFile}): the coverage is not checked");
    $text = hc_render($blocks, !str_ends_with(strtolower($out), '.md'));
    file_put_contents($target, $text);
    $points = array_filter(hc_points(hc_normalise($text)), static fn (array $p): bool => !$p[2]);
    $ready = count(array_filter($points, static fn (array $p): bool => $p[1] === 'Ready'));
    $markers = preg_match_all('/(?:<|&lt;)write:/', $text);
    $result = "Skeleton written: {$out} (" . count($points) . " demo point(s), {$ready} Ready)\n";
    foreach ($notes as $note) {
        $result .= "  - {$note}\n";
    }

    return [0, $result . "Replace each of the {$markers} `<write: …>` markers; handover-check.php refuses a report with a marker.\n"];
}

if (realpath($argv[0] ?? '') === __FILE__) {
    $args = array_slice($argv, 1);
    $usage = "Usage (from the project root): php handover-check.php [structure|points|status|all] [<report>] [--rehearsal <file>]\n"
        . "       php handover-check.php skeleton [--out <file>] [--rehearsal <file>] [--verifier <file>] [--rewalk <file>] [--needs <file>] [--force]\n";
    if (in_array('--help', $args, true) || in_array('-h', $args, true)) {
        echo $usage;
        exit(0);
    }
    $mode = in_array($args[0] ?? '', ['structure', 'points', 'status', 'all', 'skeleton'], true) ? array_shift($args) : 'all';
    $allowed = $mode === 'skeleton' ? ['--rehearsal', '--out', '--verifier', '--rewalk', '--needs'] : ['--rehearsal'];
    $values = [];
    $force = false;
    $positional = [];
    for ($i = 0; $i < count($args); $i++) {
        $name = explode('=', $args[$i], 2)[0];
        if (in_array($name, $allowed, true)) {
            $value = str_contains($args[$i], '=') ? substr($args[$i], strlen($name) + 1) : ($args[++$i] ?? '');
            if ($value === '' || str_starts_with($value, '-')) {
                fwrite(STDERR, "{$name} needs a value.\n" . $usage);
                exit(2);
            }
            $values[$name] = $value;
        } elseif ($mode === 'skeleton' && $args[$i] === '--force') {
            $force = true;
        } elseif (str_starts_with($args[$i], '-')) {
            fwrite(STDERR, "Unknown option {$args[$i]}.\n" . $usage);
            exit(2);
        } else {
            $positional[] = $args[$i];
        }
    }
    $root = (string) realpath((string) getcwd());
    if (!is_file($root . '/composer.json') || count($positional) > ($mode === 'skeleton' ? 0 : 1)) {
        fwrite(STDERR, $usage);
        exit(2);
    }
    [$code, $out] = $mode === 'skeleton'
        ? hc_skeleton_run($root, $values['--out'] ?? null, $values['--rehearsal'] ?? null, $values['--verifier'] ?? null, $values['--needs'] ?? null, $force, $values['--rewalk'] ?? null)
        : hc_run($root, $mode, $positional[0] ?? null, $values['--rehearsal'] ?? null);
    echo $out;
    exit($code);
}

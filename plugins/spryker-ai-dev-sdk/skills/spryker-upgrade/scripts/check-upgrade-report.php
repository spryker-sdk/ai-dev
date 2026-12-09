<?php

/**
 * Checks the Phase 7 reports against the state files, and lists the checks that did not run.
 *
 * Usage:
 *   php $UP/check-upgrade-report.php developer <report.md>   12 sections, the majors count, the red tests, the unproven checks
 *   php $UP/check-upgrade-report.php handover <report.md|html>   security issues, findings, release steps, deferred fixes
 *   php $UP/check-upgrade-report.php unproven                 the checks without evidence file, with the matrix rows
 *
 * Report formats the checks read:
 *   - each of the 12 section headings starts with its name (after an optional number);
 *   - the section "Versions moved" has the line `Majors: <N>`; no lock-diff-report.json is a problem;
 *   - the red tests are the lines of failing-tests-baseline.txt, each written in the report as a whole name;
 *   - the section "What is proven and what is not" holds one line `- not-run: <id> — <reason>` for
 *     each check that `unproven` lists (it prints the lines); the set of ids must be equal: a
 *     missing id, an extra id, an unknown id or an id of a check that ran is a problem.
 * Handover: issue ids, `<where>` values and fix ids match as whole tokens; a finding status is one of
 * the five statuses (free text only for the area `unused code`); a release step is `verified` or `not needed`.
 *
 * Exit codes: 0 no problem, 1 problems (detail in report-check.txt or unproven.txt), 2 usage error.
 */

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

/** section => heading pattern; a heading counts when it starts with the name (after an optional number) */
const CUR_SECTIONS = [
    'Versions moved' => 'versions moved', 'Tooling' => 'tooling', 'Damage found' => 'damage found',
    'Deprecations' => 'deprecations', 'Static checks' => 'static checks', 'Tests' => 'tests',
    'Back Office crawl and verifier' => 'back office crawl', 'Publish check' => 'publish check',
    'Pending DB migrations' => 'pending (?:db|database) migrations', 'Features' => '(?:new )?features', 'Performance fixes' => 'performance fixes',
    'What is proven' => 'what is proven',
];
/** A line of section 12 that names a check without evidence: `- not-run: <id> — <reason>`. Only these lines count. */
const CUR_NOT_RUN_LINE = '/^\s*[-*]\s+`?not-run:\s*([a-z0-9-]+)`?(?=$|\s|[.,;:—–])/m';
const CUR_FINDING_STATUSES = [
    'Current behavior covered by a test', 'Current behavior partly covered by a test',
    'Current behavior not covered by a test', 'Fixed in the tests pull request', 'Fixed in the upgrade pull request',
];
/** evidence file => [id, label, pattern that finds the matrix rows] */
const CUR_EVIDENCE = [
    'backoffice-smoke-report.json' => ['backoffice-crawl', 'Back Office crawl', 'backoffice-smoke'],
    'storage-search-counts-report.json' => ['publish-check', 'Publish check', 'storage-search-counts'],
    'codecept-final.txt' => ['final-tests', 'Final test run', 'codecept'],
    'verifier-report.md' => ['verifier', 'Verifier', 'Pure behavior change'],
    'tool-runs-final.json' => ['static-checks', 'Static checks after the upgrade', 'PHPStan'],
    'security-fixes.md' => ['security-fixes', 'Security fixes', 'security'],
    'state-compare-report.json' => ['release-step-proof', 'Release-step proof (dump-state.php --compare)', 'propel:migration'],
];

/** @return list<array{id: string, label: string, why: string, rows: list<string>}> */
function cur_unproven(string $stateDir, string $matrixFile): array
{
    $missing = [];
    foreach (CUR_EVIDENCE as $file => [$id, $label, $pattern]) {
        if (!is_file($stateDir . '/' . $file)) {
            $missing[] = [$id, $label, $file . ' is missing', $pattern];
        }
    }
    $fixes = is_file($stateDir . '/performance-fixes.json') ? json_decode((string)file_get_contents($stateDir . '/performance-fixes.json'), true) : null;
    if (!is_array($fixes)) {
        $missing[] = ['performance-fixes', 'Performance fixes', 'performance-fixes.json is missing', 'check-performance'];
    } elseif (str_contains((string)json_encode($fixes), '"not-checked"')) {
        $missing[] = ['performance-fixes', 'Performance fixes', 'a page is not-checked', 'check-performance'];
    }
    $matrix = is_file($matrixFile) ? (file($matrixFile, FILE_IGNORE_NEW_LINES) ?: []) : [];
    $result = [];
    foreach ($missing as [$id, $label, $why, $pattern]) {
        $rows = [];
        foreach ($matrix as $line) {
            if (preg_match('/^\|\s*(\d+)\s*\|/', $line, $m) && stripos($line, $pattern) !== false) {
                $rows[] = $m[1];
            }
        }
        $result[] = ['id' => $id, 'label' => $label, 'why' => $why, 'rows' => $rows];
    }

    return $result;
}

/** @return list<array{level: int, title: string, start: int, end: int}> headings with the body range up to the next heading of the same or a higher level */
function cur_sections(string $text): array
{
    preg_match_all('/^(#{1,4})\s*(?:\d+[.)]\s*)?(.+?)\s*$/m', $text, $m, PREG_OFFSET_CAPTURE | PREG_SET_ORDER);
    $sections = [];
    foreach ($m as $i => $h) {
        $level = strlen($h[1][0]);
        $end = strlen($text);
        for ($j = $i + 1; $j < count($m); $j++) {
            if (strlen($m[$j][1][0]) <= $level) {
                $end = $m[$j][0][1];
                break;
            }
        }
        $sections[] = ['level' => $level, 'title' => $h[2][0], 'start' => $h[0][1] + strlen($h[0][0]), 'end' => $end];
    }

    return $sections;
}

/** The body of the first section whose heading starts with the pattern, or null. */
function cur_section_body(string $text, string $pattern): ?string
{
    foreach (cur_sections($text) as $section) {
        if (preg_match('/^' . $pattern . '\b/i', $section['title'])) {
            return substr($text, $section['start'], $section['end'] - $section['start']);
        }
    }

    return null;
}

function cur_developer(string $text, string $stateDir, string $matrixFile): array
{
    $problems = [];
    foreach (CUR_SECTIONS as $name => $pattern) {
        if (cur_section_body($text, $pattern) === null) {
            $problems[] = 'section missing: ' . $name;
        }
    }
    $lock = is_file($stateDir . '/lock-diff-report.json') ? json_decode((string)file_get_contents($stateDir . '/lock-diff-report.json'), true) : null;
    if (!is_array($lock) || !is_array($lock['major'] ?? null)) {
        $problems[] = 'lock-diff-report.json missing or without "major": the Majors count is not checked';
    } else {
        $expected = count($lock['major']);
        $versions = (string)cur_section_body($text, CUR_SECTIONS['Versions moved']);
        if (!preg_match('/^\s*(?:[-*+]\s+)?(?:\*\*|__|\*|_)?Majors:(?:\*\*|__|\*|_)?\s*(\d+)/mi', $versions, $m)) {
            $problems[] = 'line "Majors: <N>" missing in section "Versions moved" (state: ' . $expected . ')';
        } elseif ((int)$m[1] !== $expected) {
            $problems[] = 'Majors is ' . $m[1] . ', lock-diff-report.json has ' . $expected;
        }
    }
    $red = is_file($stateDir . '/failing-tests-baseline.txt') ? (file($stateDir . '/failing-tests-baseline.txt', FILE_IGNORE_NEW_LINES) ?: []) : [];
    foreach (array_filter(array_map('trim', $red)) as $test) {
        if (!preg_match('/(?<![\w\\\\])' . preg_quote($test, '/') . '(?![\w])/', $text)) {
            $problems[] = 'red test not in the report: ' . $test;
        }
    }
    $proven = (string)cur_section_body($text, CUR_SECTIONS['What is proven']);
    // The set of ids on `- not-run: <id>` lines of section 12 must equal the set of checks without
    // evidence in the state files. No other text decides it.
    $expected = [];
    foreach (cur_unproven($stateDir, $matrixFile) as $check) {
        $expected[$check['id']] = $check;
    }
    $known = array_merge(array_column(CUR_EVIDENCE, 0), ['performance-fixes']);
    preg_match_all(CUR_NOT_RUN_LINE, $proven, $found);
    $named = array_count_values($found[1]);
    foreach ($expected as $id => $check) {
        if (!isset($named[$id])) {
            $problems[] = "not-run line missing in \"What is proven\": - not-run: {$id} — {$check['label']} ({$check['why']})";
        }
    }
    foreach ($named as $id => $count) {
        if (!in_array($id, $known, true)) {
            $problems[] = "unknown id on a not-run line: {$id} (ids: " . implode(', ', $known) . ')';
        } elseif (!isset($expected[$id])) {
            $problems[] = "not-run line for a check that ran (its evidence file exists): {$id}";
        } elseif ($count > 1) {
            $problems[] = "not-run line repeated: {$id}";
        }
    }

    return $problems;
}

/**
 * Whole-token match: the needle is not part of a longer id or path. Whitespace runs compare as one
 * space. A needle that starts with `/` (an endpoint) may follow a host name.
 */
function cur_has_token(string $text, string $needle): bool
{
    $needle = cur_plain_quotes($needle);
    $needle = trim((string)preg_replace('/\s+/u', ' ', $needle));
    if ($needle === '') {
        return false;
    }
    $text = (string)preg_replace('/\s+/u', ' ', $text);
    $before = $needle[0] === '/' ? '(?<![\/])' : '(?<![\w\/.:-])';

    return (bool)preg_match('/' . $before . preg_quote($needle, '/') . '(?![\w\/])/u', $text);
}

/** Typographic quotes and a no-break space compare as their plain forms. */
function cur_plain_quotes(string $text): string
{
    return str_replace(['’', '‘', '‛', '“', '”', '„', "\u{00A0}"], ["'", "'", "'", '"', '"', '"', ' '], $text);
}

/**
 * Why the state comparison does not prove the release steps: the result of `dump-state.php --compare`
 * (state-compare-report.json) must exist, be newer than both dumps, cover the database, the key-value
 * storage and the search engine in both, and be equal, or each difference must be named in
 * release-steps.md. A row-count report (storage-search-counts) is no proof.
 *
 * @return list<string>
 */
function cur_release_proof_problems(string $stateDir): array
{
    $how = 'run dump-state.php --dump deployed, --dump fresh and --compare deployed fresh (release-steps.md § 2), or write "not verified"';
    $file = $stateDir . '/state-compare-report.json';
    $report = is_file($file) ? json_decode((string)file_get_contents($file), true) : null;
    if (!is_array($report) || !in_array($report['verdict'] ?? null, ['equal', 'different'], true) || count((array)($report['dumps'] ?? [])) !== 2) {
        return ['no state comparison result (state-compare-report.json): ' . $how];
    }
    $problems = [];
    foreach ((array)$report['dumps'] as $entry) {
        $dumpFile = $stateDir . '/' . basename((string)($entry['file'] ?? ''));
        $dump = is_file($dumpFile) ? json_decode((string)file_get_contents($dumpFile), true) : null;
        if (!is_array($dump)) {
            $problems[] = 'the dump ' . ($entry['file'] ?? '?') . ' of the comparison is not found: ' . $how;
            continue;
        }
        if (filemtime($dumpFile) > filemtime($file)) {
            $problems[] = 'the comparison result is older than the dump ' . basename($dumpFile) . ': run --compare again';
        }
        foreach (['database' => 'the database', 'keyValue' => 'the key-value storage', 'search' => 'the search engine'] as $part => $what) {
            if (($dump['parts'][$part] ?? false) !== true) {
                $problems[] = "{$what} is not in the dump " . basename($dumpFile) . ' (not compared): dump it with its host set';
            }
        }
    }
    if ($report['verdict'] !== 'equal') {
        $steps = is_file($stateDir . '/release-steps.md') ? (string)file_get_contents($stateDir . '/release-steps.md') : '';
        foreach ((array)($report['differences'] ?? []) as $difference) {
            $subject = preg_match('/^(?:table|key-value prefix|search index|not compared \(no table has the id column\):)\s+([^\s:,]+)/', (string)$difference, $m) ? $m[1] : (string)$difference;
            if (!str_contains($steps, $subject)) {
                $problems[] = "a difference of the comparison is not named in release-steps.md: {$difference}";
            }
        }
    }

    return $problems;
}

function cur_handover(string $text, string $stateDir): array
{
    // A tag becomes a space, so that adjacent cells (`<td>a</td><td>b</td>`) do not join.
    $text = cur_plain_quotes(html_entity_decode((string)preg_replace('/<[^>]*>/', ' ', $text), ENT_QUOTES | ENT_HTML5));
    $problems = [];
    foreach (spryker_upgrade_md_rows($stateDir . '/security-fixes.md') as $row) {
        if (!cur_has_token($text, $row[0])) {
            $problems[] = 'security issue not in the report: ' . $row[0];
        }
    }
    foreach (spryker_upgrade_md_rows($stateDir . '/findings.md') as $row) {
        $unused = strcasecmp(trim($row[0]), 'unused code') === 0;
        if (count($row) < 4 || (!in_array($row[3], CUR_FINDING_STATUSES, true) && !($unused && trim($row[3]) !== ''))) {
            $problems[] = 'finding row has no status of the list: ' . ($row[1] ?? $row[0]);
        } elseif (!cur_has_token($text, $row[2])) {
            $problems[] = 'finding not in the report: ' . ($row[2] ?? $row[0]);
        }
    }
    $verified = [];
    foreach (spryker_upgrade_md_rows($stateDir . '/release-steps.md') as $row) {
        $status = strtolower(trim(str_replace('`', '', $row[2] ?? '')));
        if (!in_array($status, ['verified', 'not needed'], true)) {
            $problems[] = 'release step not verified (status "' . ($row[2] ?? '') . '"): ' . $row[0];
        } elseif ($status === 'verified') {
            $verified[] = $row[0];
        }
    }
    if ($verified !== []) {
        foreach (cur_release_proof_problems($stateDir) as $problem) {
            $problems[] = $problem . ' — release step(s) marked verified: ' . implode(', ', $verified);
        }
    }
    $fixes = is_file($stateDir . '/performance-fixes.json') ? json_decode((string)file_get_contents($stateDir . '/performance-fixes.json'), true) : [];
    foreach ((array)($fixes['pages'] ?? []) as $page) {
        foreach ((array)($page['fixes'] ?? []) as $fix) {
            $id = (string)($fix['id'] ?? '');
            if ($id !== '' && in_array(strtolower((string)($fix['status'] ?? '')), ['deferred', 'not-applied', 'skipped'], true) && !cur_has_token($text, $id)) {
                $problems[] = 'performance fix not in the report: ' . $id;
            }
        }
    }

    return $problems;
}

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    $mode = $argv[1] ?? '';
    if ($mode === '--help' || $mode === '-h' || !in_array($mode, ['developer', 'handover', 'unproven'], true)) {
        fwrite($mode === '--help' ? STDOUT : STDERR, "Usage: check-upgrade-report.php developer <report> | handover <report> | unproven\n");
        exit($mode === '--help' ? 0 : 2);
    }
    if ($mode !== 'unproven' && !is_file($argv[2] ?? '')) {
        fwrite(STDERR, 'Report file not found: ' . ($argv[2] ?? '') . "\n");
        exit(2);
    }
    $root = spryker_upgrade_project_root();
    $stateDir = spryker_upgrade_state_dir($root);
    $matrix = dirname(__DIR__) . '/references/coverage-matrix.md';
    if ($mode === 'unproven') {
        $lines = [];
        foreach (cur_unproven($stateDir, $matrix) as $c) {
            $lines[] = "- not-run: {$c['id']} — {$c['label']}: {$c['why']}; matrix rows: " . ($c['rows'] === [] ? 'none' : implode(', ', $c['rows']));
        }
        file_put_contents($stateDir . '/unproven.txt', implode("\n", $lines) . "\n");
        echo $lines === [] ? "Unproven checks: none\n" : "Unproven checks: " . count($lines) . " (paste these lines into section 12 \"What is proven and what is not\")\n" . implode("\n", $lines) . "\n";
        echo 'Detail: ' . spryker_upgrade_rel($stateDir . '/unproven.txt', $root) . "\n";
        exit($lines === [] ? 0 : 1);
    }
    $file = $argv[2] ?? '';
    if (!is_file($file)) {
        fwrite(STDERR, "Report file not found: $file\n");
        exit(2);
    }
    $text = (string)file_get_contents($file);
    $problems = $mode === 'developer' ? cur_developer($text, $stateDir, $matrix) : cur_handover($text, $stateDir);
    exit(spryker_upgrade_verdict('Report check (' . $mode . ')', $problems, $stateDir . '/report-check.txt', $root));
}

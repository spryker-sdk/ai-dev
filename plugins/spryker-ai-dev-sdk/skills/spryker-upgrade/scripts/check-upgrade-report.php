<?php

/**
 * Checks the Phase 7 reports against the state files, lists the checks that did not run, and lists
 * the open items the developer must get.
 *
 * Usage:
 *   php $UP/check-upgrade-report.php developer <report.md>   12 sections, the majors count, the red tests, section 12
 *   php $UP/check-upgrade-report.php handover <report.md|html>   security issues, findings, release steps, deferred fixes
 *   php $UP/check-upgrade-report.php unproven                 the lines section 12 must hold, with the matrix rows
 *   php $UP/check-upgrade-report.php --help
 *
 * Report formats the checks read:
 *   - each of the 12 section headings starts with its name (after an optional number);
 *   - the section "Versions moved" has the line `Majors: <N>`; no lock-diff-report.json is a problem;
 *   - the red tests are the lines of failing-tests-baseline.txt, each written in the report as a whole name;
 *   - the section "What is proven and what is not" holds three kinds of line, each with a reason after
 *     the dash:
 *     `- not-run: <id> — <reason>`: one for each check that `unproven` lists; the set of ids must be
 *       equal: a missing id, an extra id, an unknown id or an id of a check that ran is a problem. A
 *       check without evidence is one without its evidence file, and also a final test run
 *       (codecept-final.txt) that aborted or has no summary line.
 *     `- not-proven: <subject> — <reason>`: required for each suite of the test baseline
 *       (codecept-baseline.txt, codecept-post-tooling.txt) with more than 10 % red tests, the subject
 *       is the suite name; also for each replaced or added plugin stack that no data exercised. A
 *       subject on such a line must not be called verified on a line outside section 12.
 *     `- open: <subject> — <reason>`: required as `- open: phpstan` when the last PHPStan run after
 *       the upgrade (phpstan-final.txt or phpstan-verify.txt, the newer one) has more errors than the
 *       Phase 0 baseline (phpstan-baseline-run.txt), or no complete result.
 *     `unproven` prints the required lines, to paste.
 * Handover: issue ids, `<where>` values and fix ids match as whole tokens; a finding status is one of
 * the five statuses (free text only for the area `unused code`). A release step state starts with one
 * of: `verified`, `not needed` (a note may follow), `to verify: <reason>`, `not proven: <reason>`. A
 * `to verify` or `not proven` step is an open item: it needs the reason, and the report names its
 * action.
 *
 * Exit codes: 0 no problem and no open item; 1 problems (detail in report-check.txt or unproven.txt);
 * 2 usage error; 3 no problem, but open items: the not-run, not-proven and open lines of section 12,
 * or the release steps to verify. The script prints each open item: tell the developer each one.
 */

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/tool-output.php';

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
/** A line of section 12 that names a subject without proof or an open finding: `- not-proven: <subject> — <reason>`, `- open: <subject> — <reason>`. */
const CUR_ITEM_LINE = '/^\s*[-*]\s+`?(not-proven|open):`?[ \t]*(.*?)[ \t]*$/m';
const CUR_HELP = "Usage: check-upgrade-report.php developer <report> | handover <report> | unproven\n"
    . "Exit codes: 0 no problem, no open item; 1 problems; 2 usage error; 3 no problem, open items listed: tell the developer each one.\n";
const CUR_FINDING_STATUSES = [
    'Current behavior covered by a test', 'Current behavior partly covered by a test',
    'Current behavior not covered by a test', 'Fixed in the tests pull request', 'Fixed in the upgrade pull request',
];
/** The release-step states; a note may follow the state. The open states need a reason. */
const CUR_RELEASE_STATES = ['verified', 'not needed', 'to verify', 'not proven'];
const CUR_RELEASE_OPEN_STATES = ['to verify', 'not proven'];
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
        } elseif ($file === 'codecept-final.txt') {
            // A run that aborted (for example at the memory limit) or has no summary line proves nothing.
            $contents = (string)file_get_contents($stateDir . '/' . $file);
            $problem = to_result_problem('codecept', to_strip_exit($contents), to_log_exit_code($contents));
            if ($problem !== null) {
                $missing[] = [$id, $label, $file . ' holds no complete run: ' . $problem, $pattern];
            }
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

/**
 * The suites of the test baselines whose red share gives no signal (more than TO_NO_SIGNAL_RED_SHARE
 * red tests), each with the reason for its `- not-proven:` line.
 *
 * @return array<string, string> suite => reason
 */
function cur_no_signal_suites(string $stateDir): array
{
    $suites = [];
    foreach (['codecept-baseline.txt', 'codecept-post-tooling.txt'] as $file) {
        $contents = is_file($stateDir . '/' . $file) ? (string)file_get_contents($stateDir . '/' . $file) : '';
        if ($contents === '' || to_result_problem('codecept', to_strip_exit($contents), to_log_exit_code($contents)) !== null) {
            continue;
        }
        foreach (to_no_signal_suites(to_codecept_suites(to_plain_text($contents))) as $suite => $counts) {
            $suites[$suite] ??= sprintf('%d of %d tests red in %s: no signal for upgrade damage', $counts['failed'], $counts['run'], $file);
        }
    }

    return $suites;
}

/**
 * Why PHPStan is an open finding after the upgrade, or null: the newer of phpstan-final.txt and
 * phpstan-verify.txt has more errors than the Phase 0 baseline, or no complete result. Tooling
 * damage (for example `phpDoc.parseError` after a PHPStan major) counts: the Phase 0 baseline is the
 * project before any change.
 */
function cur_phpstan_open(string $stateDir): ?string
{
    $baselineFile = $stateDir . '/phpstan-baseline-run.txt';
    $runs = array_values(array_filter([$stateDir . '/phpstan-final.txt', $stateDir . '/phpstan-verify.txt'], 'is_file'));
    if ($runs === [] || !is_file($baselineFile)) {
        return null;
    }
    usort($runs, static fn (string $a, string $b): int => filemtime($b) <=> filemtime($a));
    $baseline = to_phpstan_count(to_plain_text((string)file_get_contents($baselineFile)));
    if ($baseline === null) {
        return null;
    }
    $contents = (string)file_get_contents($runs[0]);
    $problem = to_result_problem('phpstan', to_strip_exit($contents), to_log_exit_code($contents));
    if ($problem !== null) {
        return basename($runs[0]) . ' holds no complete result: ' . $problem;
    }
    $count = (int)to_phpstan_count(to_plain_text($contents));

    return $count > $baseline ? sprintf('%d errors in %s, %d in the Phase 0 baseline', $count, basename($runs[0]), $baseline) : null;
}

/**
 * The lines section 12 must hold: the not-run lines, the not-proven lines of the suites without
 * signal, and the open line of PHPStan.
 *
 * @return list<string>
 */
function cur_required_lines(string $stateDir, string $matrixFile): array
{
    $lines = [];
    foreach (cur_unproven($stateDir, $matrixFile) as $c) {
        $lines[] = "- not-run: {$c['id']} — {$c['label']}: {$c['why']}; matrix rows: " . ($c['rows'] === [] ? 'none' : implode(', ', $c['rows']));
    }
    foreach (cur_no_signal_suites($stateDir) as $suite => $reason) {
        $lines[] = "- not-proven: {$suite} — {$reason}";
    }
    $phpstan = cur_phpstan_open($stateDir);
    if ($phpstan !== null) {
        $lines[] = "- open: phpstan — {$phpstan}";
    }

    return $lines;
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
    return cur_section_range($text, $pattern) === null ? null : substr($text, ...cur_section_range($text, $pattern));
}

/** @return array{0: int, 1: int}|null offset and length of the body of the first section whose heading starts with the pattern */
function cur_section_range(string $text, string $pattern): ?array
{
    foreach (cur_sections($text) as $section) {
        if (preg_match('/^' . $pattern . '\b/i', $section['title'])) {
            return [$section['start'], $section['end'] - $section['start']];
        }
    }

    return null;
}

/**
 * The not-proven and open lines of section 12: kind, subject (without backticks) and reason. A line
 * without ` — <reason>` has an empty reason.
 *
 * @return list<array{kind: string, subject: string, reason: string}>
 */
function cur_item_lines(string $proven): array
{
    preg_match_all(CUR_ITEM_LINE, $proven, $m, PREG_SET_ORDER);
    $items = [];
    foreach ($m as $hit) {
        [$subject, $reason] = preg_match('/^(.*?)\s+[—–-]+\s+(.*)$/u', $hit[2], $parts) === 1 ? [$parts[1], $parts[2]] : [$hit[2], ''];
        $items[] = ['kind' => $hit[1], 'subject' => trim(str_replace('`', '', $subject)), 'reason' => trim($reason)];
    }

    return $items;
}

/**
 * @return array{problems: list<string>, open: list<string>}
 */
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
    $range = cur_section_range($text, CUR_SECTIONS['What is proven']);
    $proven = $range === null ? '' : substr($text, ...$range);
    $outside = $range === null ? $text : substr($text, 0, $range[0]) . substr($text, $range[0] + $range[1]);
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
    $open = [];
    foreach ($named as $id => $count) {
        if (!in_array($id, $known, true)) {
            $problems[] = "unknown id on a not-run line: {$id} (ids: " . implode(', ', $known) . ')';
        } elseif (!isset($expected[$id])) {
            $problems[] = "not-run line for a check that ran (its evidence file exists): {$id}";
        } elseif ($count > 1) {
            $problems[] = "not-run line repeated: {$id}";
        } else {
            $open[] = "not run: {$id} — {$expected[$id]['label']}";
        }
    }
    $items = cur_item_lines($proven);
    $subjects = [];
    foreach ($items as $item) {
        $subjects[$item['kind']][$item['subject']] = true;
        if ($item['subject'] === '' || $item['reason'] === '') {
            $problems[] = "{$item['kind']} line without a subject or a reason after the dash: - {$item['kind']}: {$item['subject']}";
            continue;
        }
        $open[] = ($item['kind'] === 'open' ? 'open: ' : 'not proven: ') . "{$item['subject']} — {$item['reason']}";
        if ($item['kind'] === 'not-proven') {
            foreach (preg_split('/\n/', $outside) ?: [] as $line) {
                if (preg_match('/(?<![Nn]ot |[Uu]n)\bverified\b/', $line) === 1 && cur_has_token($line, $item['subject'])) {
                    $problems[] = "not proven in section 12, but called verified: {$item['subject']}: " . trim($line);
                }
            }
        }
    }
    foreach (cur_no_signal_suites($stateDir) as $suite => $reason) {
        if (!isset($subjects['not-proven'][$suite])) {
            $problems[] = "not-proven line missing in \"What is proven\": - not-proven: {$suite} — {$reason}";
        }
    }
    $phpstan = cur_phpstan_open($stateDir);
    if ($phpstan !== null && !isset($subjects['open']['phpstan'])) {
        $problems[] = "open line missing in \"What is proven\": - open: phpstan — {$phpstan}";
    }

    return ['problems' => $problems, 'open' => $open];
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
    $how = 'run dump-state.php --dump fresh and dump-state.php --dump deployed, then --compare deployed fresh (release-steps.md § 2), or mark the step "to verify: <reason>"';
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
            $subject = preg_match('/^(?:table|key-value prefix|search index)\s+([^\s:,]+)/', (string)$difference, $m) ? $m[1] : (string)$difference;
            if (!str_contains($steps, $subject)) {
                $problems[] = "a difference of the comparison is not named in release-steps.md: {$difference}";
            }
        }
    }

    return $problems;
}

/**
 * The state of a release-step row: one of CUR_RELEASE_STATES and the text after it, or null when the
 * cell starts with no state of the list.
 *
 * @return array{0: string, 1: string}|null
 */
function cur_release_state(string $cell): ?array
{
    $cell = trim(str_replace('`', '', $cell));
    if (preg_match('/^(' . implode('|', array_map(static fn (string $s): string => preg_quote($s, '/'), CUR_RELEASE_STATES)) . ')\b\s*[:—–-]?\s*(.*)$/iu', $cell, $m) !== 1) {
        return null;
    }

    return [strtolower($m[1]), trim($m[2])];
}

/**
 * @return array{problems: list<string>, open: list<string>}
 */
function cur_handover(string $text, string $stateDir): array
{
    // A tag becomes a space, so that adjacent cells (`<td>a</td><td>b</td>`) do not join.
    $text = cur_plain_quotes(html_entity_decode((string)preg_replace('/<[^>]*>/', ' ', $text), ENT_QUOTES | ENT_HTML5));
    $problems = [];
    $open = [];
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
        $state = cur_release_state($row[2] ?? '');
        if ($state === null) {
            $problems[] = 'release step state is not one of ' . implode(', ', CUR_RELEASE_STATES) . ' (state "' . ($row[2] ?? '') . '"): ' . $row[0];
        } elseif (in_array($state[0], CUR_RELEASE_OPEN_STATES, true)) {
            if ($state[1] === '') {
                $problems[] = "release step \"{$state[0]}\" without a reason (write \"{$state[0]}: <reason>\"): " . $row[0];
            } elseif (!cur_has_token($text, $row[0])) {
                $problems[] = "release step \"{$state[0]}\" not in the report (list it as not verified, with its reason): " . $row[0];
            } else {
                $open[] = "release step {$state[0]}: {$row[0]} — {$state[1]}";
            }
        } elseif ($state[0] === 'verified') {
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

    return ['problems' => $problems, 'open' => $open];
}

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    $mode = $argv[1] ?? '';
    if ($mode === '--help' || $mode === '-h' || !in_array($mode, ['developer', 'handover', 'unproven'], true)) {
        fwrite($mode === '--help' || $mode === '-h' ? STDOUT : STDERR, CUR_HELP);
        exit($mode === '--help' || $mode === '-h' ? 0 : 2);
    }
    if ($mode !== 'unproven' && !is_file($argv[2] ?? '')) {
        fwrite(STDERR, 'Report file not found: ' . ($argv[2] ?? '') . "\n");
        exit(2);
    }
    $root = spryker_upgrade_project_root();
    $stateDir = spryker_upgrade_state_dir($root);
    $matrix = dirname(__DIR__) . '/references/coverage-matrix.md';
    if ($mode === 'unproven') {
        $lines = cur_required_lines($stateDir, $matrix);
        file_put_contents($stateDir . '/unproven.txt', implode("\n", $lines) . "\n");
        echo $lines === [] ? "Unproven checks: none\n" : "Unproven checks and open items: " . count($lines) . " (paste these lines into section 12 \"What is proven and what is not\")\n" . implode("\n", $lines) . "\n";
        echo 'Detail: ' . spryker_upgrade_rel($stateDir . '/unproven.txt', $root) . "\n";
        exit($lines === [] ? 0 : 1);
    }
    $text = (string)file_get_contents($argv[2]);
    $result = $mode === 'developer' ? cur_developer($text, $stateDir, $matrix) : cur_handover($text, $stateDir);
    $detailFile = $stateDir . '/report-check.txt';
    $code = spryker_upgrade_verdict('Report check (' . $mode . ')', $result['problems'], $detailFile, $root);
    if ($code !== 0 || $result['open'] === []) {
        exit($code);
    }
    $openText = 'Open items: ' . count($result['open']) . " (no problem; tell the developer each one)\n  - " . implode("\n  - ", $result['open']) . "\n";
    file_put_contents($detailFile, "\n" . $openText, FILE_APPEND);
    echo $openText;
    exit(3);
}

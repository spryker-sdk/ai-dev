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
 *   - the section 1 of the developer report has the line `Majors: <N>`;
 *   - the red tests are the lines of failing-tests-baseline.txt, each written in the report;
 *   - the section "What is proven and what is not" names each unproven check by its label.
 *
 * Exit codes: 0 no problem, 1 problems (detail in report-check.txt or unproven.txt), 2 usage error.
 */

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

const CUR_SECTIONS = [
    'Versions moved' => '/version/i', 'Tooling' => '/tooling|docker/i', 'Damage' => '/damage/i',
    'Deprecations' => '/deprecat/i', 'Static checks' => '/static check/i', 'Tests' => '/^tests\b/i',
    'Back Office crawl and verifier' => '/back office|verifier/i', 'Publish check' => '/publish check/i',
    'Pending DB migrations' => '/migration/i', 'Features' => '/feature/i', 'Performance' => '/performance/i',
    'What is proven' => '/proven/i',
];
const CUR_FINDING_STATUSES = [
    'Current behavior covered by a test', 'Current behavior partly covered by a test',
    'Current behavior not covered by a test', 'Fixed in the tests pull request', 'Fixed in the upgrade pull request',
];
/** evidence file => [label, pattern that finds the matrix rows] */
const CUR_EVIDENCE = [
    'backoffice-smoke-report.json' => ['Back Office crawl', 'backoffice-smoke'],
    'storage-search-counts-report.json' => ['Publish check', 'storage-search-counts'],
    'codecept-final.txt' => ['Final test run', 'codecept'],
    'verifier-report.md' => ['Verifier', 'verifier'],
    'tool-runs-final.json' => ['Static checks after the upgrade', 'compare-tool-runs'],
    'security-fixes.md' => ['Security fixes', 'security'],
];

/** @return list<array{label: string, why: string, rows: list<string>}> */
function cur_unproven(string $stateDir, string $matrixFile): array
{
    $missing = [];
    foreach (CUR_EVIDENCE as $file => [$label, $pattern]) {
        if (!is_file($stateDir . '/' . $file)) {
            $missing[] = [$label, $file . ' is missing', $pattern];
        }
    }
    $fixes = is_file($stateDir . '/performance-fixes.json') ? json_decode((string)file_get_contents($stateDir . '/performance-fixes.json'), true) : null;
    if (!is_array($fixes)) {
        $missing[] = ['Performance fixes', 'performance-fixes.json is missing', 'check-performance'];
    } elseif (str_contains((string)json_encode($fixes), '"not-checked"')) {
        $missing[] = ['Performance fixes', 'a page is not-checked', 'check-performance'];
    }
    $matrix = is_file($matrixFile) ? (file($matrixFile, FILE_IGNORE_NEW_LINES) ?: []) : [];
    $result = [];
    foreach ($missing as [$label, $why, $pattern]) {
        $rows = [];
        foreach ($matrix as $line) {
            if (preg_match('/^\|\s*(\d+)\s*\|/', $line, $m) && stripos($line, $pattern) !== false) {
                $rows[] = $m[1];
            }
        }
        $result[] = ['label' => $label, 'why' => $why, 'rows' => $rows];
    }

    return $result;
}

function cur_headings(string $text): array
{
    preg_match_all('/^#{1,4}\s*(?:\d+[.)]\s*)?(.+?)\s*$/m', $text, $m);

    return $m[1];
}

function cur_developer(string $text, string $stateDir, string $matrixFile): array
{
    $problems = [];
    $headings = cur_headings($text);
    foreach (CUR_SECTIONS as $name => $pattern) {
        if (array_filter($headings, static fn (string $h): bool => (bool)preg_match($pattern, $h)) === []) {
            $problems[] = 'section missing: ' . $name;
        }
    }
    $lock = is_file($stateDir . '/lock-diff-report.json') ? json_decode((string)file_get_contents($stateDir . '/lock-diff-report.json'), true) : null;
    if (is_array($lock) && isset($lock['major'])) {
        $expected = count($lock['major']);
        if (!preg_match('/^\s*Majors:\s*(\d+)/mi', $text, $m)) {
            $problems[] = 'line "Majors: <N>" missing (state: ' . $expected . ')';
        } elseif ((int)$m[1] !== $expected) {
            $problems[] = 'Majors is ' . $m[1] . ', lock-diff-report.json has ' . $expected;
        }
    }
    $red = is_file($stateDir . '/failing-tests-baseline.txt') ? (file($stateDir . '/failing-tests-baseline.txt', FILE_IGNORE_NEW_LINES) ?: []) : [];
    foreach (array_filter(array_map('trim', $red)) as $test) {
        if (!str_contains($text, $test)) {
            $problems[] = 'red test not in the report: ' . $test;
        }
    }
    $pos = preg_match('/^#{1,4}\s*(?:\d+[.)]\s*)?.*proven.*$/mi', $text, $m, PREG_OFFSET_CAPTURE) ? $m[0][1] : null;
    $proven = $pos === null ? '' : substr($text, $pos);
    foreach (cur_unproven($stateDir, $matrixFile) as $check) {
        if (stripos($proven, $check['label']) === false) {
            $problems[] = 'unproven check not named: ' . $check['label'] . ' (' . $check['why'] . ')';
        }
    }

    return $problems;
}

function cur_handover(string $text, string $stateDir): array
{
    $text = html_entity_decode(strip_tags($text));
    $problems = [];
    foreach (spryker_upgrade_md_rows($stateDir . '/security-fixes.md') as $row) {
        if (!str_contains($text, $row[0])) {
            $problems[] = 'security issue not in the report: ' . $row[0];
        }
    }
    foreach (spryker_upgrade_md_rows($stateDir . '/findings.md') as $row) {
        if (count($row) < 4 || !in_array($row[3], CUR_FINDING_STATUSES, true) && !preg_match('/^[a-z]/i', $row[3])) {
            $problems[] = 'finding row has no status: ' . ($row[1] ?? $row[0]);
        } elseif (!str_contains($text, $row[2] ?? $row[0])) {
            $problems[] = 'finding not in the report: ' . ($row[2] ?? $row[0]);
        }
    }
    foreach (spryker_upgrade_md_rows($stateDir . '/release-steps.md') as $row) {
        if (($row[2] ?? '') === 'to verify') {
            $problems[] = 'release step not verified: ' . $row[0];
        }
    }
    $fixes = is_file($stateDir . '/performance-fixes.json') ? json_decode((string)file_get_contents($stateDir . '/performance-fixes.json'), true) : [];
    foreach ((array)($fixes['pages'] ?? []) as $page) {
        foreach ((array)($page['fixes'] ?? []) as $fix) {
            $id = (string)($fix['id'] ?? '');
            if ($id !== '' && in_array($fix['status'] ?? '', ['deferred', 'not-applied', 'skipped'], true) && !str_contains($text, $id)) {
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
    $root = spryker_upgrade_project_root();
    $stateDir = spryker_upgrade_state_dir($root);
    $matrix = dirname(__DIR__) . '/references/coverage-matrix.md';
    if ($mode === 'unproven') {
        $lines = [];
        foreach (cur_unproven($stateDir, $matrix) as $c) {
            $lines[] = $c['label'] . ' did not run (' . $c['why'] . '); matrix rows: ' . ($c['rows'] === [] ? 'none' : implode(', ', $c['rows']));
        }
        file_put_contents($stateDir . '/unproven.txt', implode("\n", $lines) . "\n");
        echo $lines === [] ? "Unproven checks: none\n" : "Unproven checks: " . count($lines) . "\n  " . implode("\n  ", $lines) . "\n";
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

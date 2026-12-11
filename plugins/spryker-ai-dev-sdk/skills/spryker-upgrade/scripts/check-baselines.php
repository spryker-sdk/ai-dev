<?php

/**
 * Baseline gate: checks that every Phase 0 baseline file exists in the state directory and holds a
 * real result of its tool.
 *
 * Every "after" check of the upgrade is compared against a "before" run. Without the baseline a new
 * failure cannot be told apart from a pre-existing one, so the upgrade does not start until all of
 * them exist. run-tools.php writes the file also when the tool did not run, so each file is also
 * checked for its tool's result line. The Phase 1.2 re-takes (`*-post-tooling.txt`) are checked the
 * same way when they exist.
 *
 * A test baseline whose suite has more than 10 % red tests (TO_NO_SIGNAL_RED_SHARE) gives no signal for
 * that suite: a NOTE names each such suite. It does not change the exit code; the developer is told,
 * and the report lists the suite as not proven. A post-tooling re-take that a PHP fatal error or a
 * severe PHPStan error of the upgraded code stopped gets the order of work in its line: fix that
 * error first, then re-take.
 *
 * The Glue API baseline (api-smoke-baseline.json) holds a "results" list, or a "notApplicable" reason
 * when the project has no Glue application or no OpenAPI document: api-smoke.php --baseline writes it.
 *
 * Usage:
 *   php $UP/check-baselines.php                   # all baselines required
 *   php $UP/check-baselines.php --no-backoffice   # Back Office smoke baseline not required
 *   php $UP/check-baselines.php --no-api          # Glue API baseline not required: only when the
 *                                                 # environment cannot boot; the Glue API smoke check
 *                                                 # (api-smoke.php) is not done
 *   php $UP/check-baselines.php --no-data         # storage/search counts baseline not required: the
 *                                                 # publish check (storage-search-counts --compare) is not done
 *
 * Exit 0 when all required baselines hold a result, 1 when any is missing or holds none, 2 on usage
 * error.
 */

declare(strict_types=1);

error_reporting(E_ALL & ~E_DEPRECATED);

require_once __DIR__ . '/tool-output.php';

const BL_REQUIRED = [
    'base-ref' => 'php $UP/check-added-comments.php --record-base',
    'codecept-baseline.txt' => 'php $UP/run-tools.php baseline codecept-build tests --tests-args=--no-exit',
    'phpstan-baseline-run.txt' => 'php $UP/run-tools.php baseline phpstan',
    'sniff-baseline.txt' => 'php $UP/run-tools.php baseline sniffer',
    'evaluator-baseline.txt' => 'php $UP/run-tools.php baseline evaluator',
    'backoffice-smoke-baseline.json' => 'php $UP/backoffice-smoke.php --url <zed url> --baseline',
    'api-smoke-baseline.json' => 'php $UP/api-smoke.php --baseline --user <app>=<user> (route list first: references/api-smoke.md)',
    'constant-overrides-baseline.json' => 'php $UP/check-constant-overrides.php --snapshot',
    'plugin-usage-baseline.json' => 'php $UP/check-plugin-usage.php --baseline',
    'config-constants-baseline.json' => 'php $UP/check-config-constants.php --baseline',
    'typed-members-baseline.json' => 'php $UP/check-typed-members.php --baseline',
    'storage-search-counts-before.json' => 'cp $UP/storage-search-counts.php .spryker-upgrade/state/ && docker/sdk cli php .spryker-upgrade/state/storage-search-counts.php --snapshot before',
];

const BL_USAGE = "Usage: php check-baselines.php [--no-backoffice] [--no-api] [--no-data]\n"
    . "  --no-backoffice, --no-api: only when the environment cannot boot; --no-data: only when it cannot boot with data.\n"
    . "  A project without a Glue application or OpenAPI document needs no --no-api: api-smoke.php --baseline records it as not applicable.\n";

const BL_POST_TOOLING = [
    'codecept-post-tooling.txt' => 'php $UP/run-tools.php post-tooling codecept-build tests --tests-args=--no-exit',
    'phpstan-post-tooling.txt' => 'php $UP/run-tools.php post-tooling phpstan',
    'sniff-post-tooling.txt' => 'php $UP/run-tools.php post-tooling sniffer',
    'evaluator-post-tooling.txt' => 'php $UP/run-tools.php post-tooling evaluator',
];

/**
 * The reason of a not-applicable API baseline ("notApplicable"), or null.
 */
function bl_not_applicable(string $contents): ?string
{
    $decoded = json_decode($contents, true);
    $reason = is_array($decoded) ? ($decoded['notApplicable'] ?? null) : null;

    return is_string($reason) && trim($reason) !== '' ? trim($reason) : null;
}

/**
 * The reason a baseline file holds no real result of its tool, or null when it does.
 */
function bl_content_problem(string $file, string $contents): ?string
{
    $text = to_plain_text($contents);
    if (trim($text) === '') {
        return 'empty';
    }
    if ($file === 'base-ref') {
        return preg_match('/^[0-9a-f]{7,64}$/', trim($text)) === 1 ? null : 'not a commit hash';
    }
    if ($file === 'backoffice-smoke-baseline.json') {
        $decoded = json_decode($contents, true);

        return is_array($decoded) && is_array($decoded['results'] ?? null) ? null : 'not a backoffice-smoke report (no "results" list)';
    }
    if ($file === 'api-smoke-baseline.json') {
        $decoded = json_decode($contents, true);

        return (is_array($decoded) && is_array($decoded['results'] ?? null)) || bl_not_applicable($contents) !== null ? null : 'not an api-smoke baseline (no "results" list, no "notApplicable" reason)';
    }
    if ($file === 'constant-overrides-baseline.json') {
        $decoded = json_decode($contents, true);

        return is_array($decoded) && is_array($decoded['overrides'] ?? null) ? null : 'not a constant-overrides snapshot (no "overrides" list)';
    }
    $findingList = ['plugin-usage-baseline.json' => 'missing', 'config-constants-baseline.json' => 'problems', 'typed-members-baseline.json' => 'problems'][$file] ?? null;
    if ($findingList !== null) {
        $decoded = json_decode($contents, true);

        return is_array($decoded) && is_array($decoded[$findingList] ?? null) ? null : sprintf('not a detector result (no "%s" list)', $findingList);
    }
    if ($file === 'storage-search-counts-before.json') {
        $decoded = json_decode($contents, true);
        if (!is_array($decoded) || !is_array($decoded['tables'] ?? null)) {
            return 'not a storage-search-counts snapshot (no "tables" map)';
        }

        return (int)($decoded['totalRows'] ?? 0) > 0 ? null : 'no rows: the environment held no published data (boot with --data, drain the queues)';
    }

    return to_result_problem(explode('-', $file)[0], to_strip_exit($contents), to_log_exit_code($contents));
}

/**
 * The suites of the test baselines (Phase 0 and the post-tooling re-take) whose red share gives no
 * signal (see to_no_signal_suites()), with their counts and the file.
 *
 * @return array<string, array{failed: int, run: int, file: string}>
 */
function bl_no_signal_suites(string $stateDir): array
{
    $noSignal = [];
    foreach (['codecept-baseline.txt', 'codecept-post-tooling.txt'] as $file) {
        $contents = is_file($stateDir . '/' . $file) ? (string)file_get_contents($stateDir . '/' . $file) : '';
        if ($contents === '' || bl_content_problem($file, $contents) !== null) {
            continue;
        }
        foreach (to_no_signal_suites(to_codecept_suites(to_plain_text($contents))) as $suite => $counts) {
            $noSignal[$suite] ??= $counts + ['file' => $file];
        }
    }

    return $noSignal;
}

/**
 * The order of work for a post-tooling re-take that the upgraded code stopped, or null.
 */
function bl_post_tooling_hint(string $contents): ?string
{
    $text = to_plain_text($contents);
    if (!to_phpstan_incomplete($text) && preg_match('/(?:PHP )?Fatal error|FATAL ERROR/', $text) !== 1) {
        return null;
    }

    return 'the upgraded code stops the tool: fix that error first (a PHP 8.3 typed-member fatal: php $UP/check-typed-members.php, Lane 1), commit the fix on its own, then re-take';
}

/**
 * Required baseline files, plus the post-tooling re-takes that exist, mapped to null when the file
 * holds a real result, or to the reason it does not ('missing' when absent).
 *
 * @return array<string, ?string>
 */
function bl_status(string $stateDir, bool $requireBackoffice, bool $requireData = true, bool $requireApi = true): array
{
    $status = [];
    foreach (array_keys(BL_REQUIRED) as $file) {
        if (($file === 'backoffice-smoke-baseline.json' && !$requireBackoffice) || ($file === 'storage-search-counts-before.json' && !$requireData) || ($file === 'api-smoke-baseline.json' && !$requireApi)) {
            continue;
        }
        $path = $stateDir . '/' . $file;
        $status[$file] = is_file($path) ? bl_content_problem($file, (string)file_get_contents($path)) : 'missing';
    }
    foreach (array_keys(BL_POST_TOOLING) as $file) {
        $path = $stateDir . '/' . $file;
        if (is_file($path)) {
            $status[$file] = bl_content_problem($file, (string)file_get_contents($path));
        }
    }

    return $status;
}

function bl_main(array $argv): int
{
    require_once __DIR__ . '/bootstrap.php';

    foreach (array_slice($argv, 1) as $arg) {
        if (!in_array($arg, ['--no-backoffice', '--no-api', '--no-data', '--help'], true)) {
            fwrite(STDERR, "Unknown argument: $arg\n" . BL_USAGE);

            return 2;
        }
    }
    if (in_array('--help', $argv, true)) {
        fwrite(STDOUT, BL_USAGE);

        return 0;
    }

    $root = spryker_upgrade_project_root();
    $stateDir = spryker_upgrade_state_dir($root);
    $requireData = !in_array('--no-data', $argv, true);
    $requireApi = !in_array('--no-api', $argv, true);
    $status = bl_status($stateDir, !in_array('--no-backoffice', $argv, true), $requireData, $requireApi);
    $missing = array_keys(array_filter($status, static fn(?string $problem): bool => $problem === 'missing'));
    $noResult = array_filter($status, static fn(?string $problem): bool => $problem !== null && $problem !== 'missing');

    file_put_contents($stateDir . '/baselines-report.json', json_encode([
        'createdAt' => date('c'),
        'stateDir' => spryker_upgrade_rel($stateDir, $root),
        'checked' => array_keys($status),
        'missing' => $missing,
        'noResult' => $noResult,
        'noSignalSuites' => (object)bl_no_signal_suites($stateDir),
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");

    fwrite(STDOUT, sprintf("Baselines in %s\n\n", spryker_upgrade_rel($stateDir, $root)));
    foreach ($status as $file => $problem) {
        $label = match (true) {
            $problem === null => 'ok',
            $problem === 'missing' => 'MISSING',
            default => 'NO RESULT',
        };
        $notApplicable = $problem === null && $file === 'api-smoke-baseline.json' ? bl_not_applicable((string)file_get_contents($stateDir . '/' . $file)) : null;
        $detail = match (true) {
            $problem === null => $notApplicable === null ? '' : 'not applicable: ' . $notApplicable,
            $problem === 'missing' => BL_REQUIRED[$file] ?? BL_POST_TOOLING[$file],
            default => $problem . ' — ' . (isset(BL_POST_TOOLING[$file]) ? (bl_post_tooling_hint((string)file_get_contents($stateDir . '/' . $file)) ?? 're-run') : 're-run') . ': ' . (BL_REQUIRED[$file] ?? BL_POST_TOOLING[$file]),
        };
        fwrite(STDOUT, sprintf("  %-10s %-34s %s\n", $label, $file, $detail));
    }
    $noSignal = bl_no_signal_suites($stateDir);
    if ($noSignal !== []) {
        fwrite(STDOUT, sprintf("\n  NOTE: %d test suite(s) with more than %d %% red tests give no signal for upgrade damage. Tell the developer; the report lists each as not proven:\n", count($noSignal), (int)round(TO_NO_SIGNAL_RED_SHARE * 100)));
        foreach ($noSignal as $suite => $counts) {
            fwrite(STDOUT, sprintf("    %s: %d of %d red (%s)\n", $suite, $counts['failed'], $counts['run'], $counts['file']));
        }
    }
    if (!$requireData) {
        fwrite(STDOUT, "\n  --no-data: no storage/search counts baseline, so the publish check (storage-search-counts --compare) is not done.\n");
    }
    if (!$requireApi) {
        fwrite(STDOUT, "\n  --no-api: no Glue API baseline, so the Glue API smoke check (api-smoke.php) is not done; the report lists it as not run.\n");
    }
    $failing = count($missing) + count($noResult);
    fwrite(STDOUT, "\n" . ($failing === 0
        ? "OK: all baselines recorded with a result.\n"
        : sprintf("%d baseline(s) missing or without a result: %s\n", $failing, implode(' ', array_merge($missing, array_keys($noResult))))));

    return $failing === 0 ? 0 : 1;
}

if (realpath($argv[0] ?? '') === __FILE__) {
    exit(bl_main($argv));
}

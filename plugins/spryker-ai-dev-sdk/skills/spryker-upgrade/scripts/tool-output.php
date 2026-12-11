<?php

/**
 * Parsing of the PHPStan, code sniffer, evaluator and Codeception output files.
 *
 * Used by check-baselines.php (does a file hold a result), run-tools.php (one result line per tool),
 * compare-tool-runs.php (new findings against the baseline), check-upgrade-report.php (is a run
 * complete) and spryker-feature-install's compare-baselines.php. Every function takes the raw file contents or the plain text and has no
 * side effects.
 */

declare(strict_types=1);

const TO_TOOL_FAILURE = '/is not defined|There are no commands defined|Could not open input file|command not found'
    . '|No such file or directory|Error response from daemon|is not running|Fatal error|Uncaught|Usage:|Unknown option'
    . '|option does not exist|Permission denied/i';

/**
 * The output of a tool that did not start: no container, no binary, no command.
 */
const TO_START_FAILURE = '/Error response from daemon|is not running|command not found|No such file or directory'
    . '|Could not open input file|There are no commands defined|Command "[^"]+" is not defined|Permission denied/i';

/**
 * The file's text without ANSI escape sequences, the end-of-input echo of `script` (`^D` and two
 * backspaces) and other control characters. A pseudo-terminal line end (`\r\n`) is one line break;
 * a lone `\r` (a line the tool wrote over) starts a new line.
 */
function to_plain_text(string $contents): string
{
    $text = (string)preg_replace('/\e\[[0-9;?]*[ -\/]*[@-~]|\e[()][A-Z0-9]|\e[=>]|\^D\x08\x08/', '', $contents);
    $text = str_replace(["\r\n", "\r"], "\n", $text);

    return (string)preg_replace('/[\x00-\x08\x0B-\x1F\x7F]/', '', $text);
}

/**
 * The exit code of the `exit <code>` last line that run-tools.php appends to a log, or null when the
 * last line is not `exit <code>`.
 */
function to_log_exit_code(string $contents): ?int
{
    return preg_match('/(?:^|\n)exit (\d+)\s*$/', $contents, $m) === 1 ? (int)$m[1] : null;
}

/**
 * The log without its `exit <code>` last line.
 */
function to_strip_exit(string $contents): string
{
    return (string)preg_replace('/(^|\n)exit \d+\s*$/', '$1', $contents);
}

/**
 * The exit codes with which a tool ran to its end, with or without findings. Any other exit code
 * (for example 137 for a killed process, 255 for a PHP fatal error) means the run stopped early.
 * - phpstan: `AnalyseCommand` returns `handleReturn(0|1, ...)` (phpstan/phpstan 2.x, src/Command/AnalyseCommand.php).
 * - sniff: phpcs `Runner::runPHPCS()` returns 0 (no errors), 1 (errors) or 2 (fixable errors)
 *   (squizlabs/php_codesniffer 3.x, src/Runner.php); `code:sniff:style` joins the codes of its
 *   paths with a bitwise OR (spryker/development, CodeStyleSniffer::checkCodeStyle()), so 3 occurs.
 * - evaluator: `EvaluatorCommand` returns `SUCCESS` (0) or `FAILURE` (1) (spryker-sdk/evaluator,
 *   src/Console/Command/EvaluatorCommand.php).
 * - codecept: `Run::execute()` returns 0, or exits 1 on failures without `--no-exit`
 *   (codeception/codeception 5.x, src/Codeception/Command/Run.php).
 */
const TO_END_EXIT_CODES = [
    'phpstan' => [0, 1],
    'sniff' => [0, 1, 2, 3],
    'evaluator' => [0, 1],
    'codecept' => [0, 1],
];

/**
 * The reason a tool output holds no real result of its tool, or null when it does.
 * $tool: phpstan, sniff, codecept; any other name is checked as evaluator output.
 * $exitCode: the exit code of the tool, when known. An exit code outside TO_END_EXIT_CODES is no
 * result, whatever the text holds. A sniffer or evaluator output without the marker the tool prints
 * at its end holds a result only when the exit code is 0 or unknown.
 */
function to_result_problem(string $tool, string $contents, ?int $exitCode = null): ?string
{
    $text = to_plain_text($contents);
    if (trim($text) === '') {
        return 'empty';
    }
    $endCodes = TO_END_EXIT_CODES[$tool] ?? TO_END_EXIT_CODES['evaluator'];
    if ($exitCode !== null && !in_array($exitCode, $endCodes, true)) {
        return sprintf('exit %d: the tool stopped before its end (%s)', $exitCode, to_stop_reason($text));
    }
    if ($tool === 'codecept') {
        return preg_match('/\bOK \(\d+ tests?|\bTests: \d+|FAILURES!|ERRORS!/', $text) === 1
            ? null
            : 'no codecept summary line (`OK (`, `Tests:`, `FAILURES!`): ' . to_stop_reason($text);
    }
    if ($tool === 'phpstan') {
        if (to_phpstan_incomplete($text)) {
            return 'the PHPStan result is incomplete: a severe error stopped the analysis; fix the error it names, then run PHPStan again';
        }

        return preg_match('/\[OK\]|Found \d+ (?:\S+ )?errors?/', $text) === 1
            ? null
            : 'no PHPStan result line (`[OK] No errors` or `Found N errors`)';
    }
    // End markers: phpcs prints its report (FILE:, FOUND, A TOTAL OF) after the last file and the
    // `Time:` line at its end; code:sniff:style prints `Finished <n>/<n> ...` after its last path. The
    // evaluator prints a checker's `Success!` or its `Read more:` link after the checker ran.
    $resultPattern = $tool === 'sniff'
        ? '/FOUND \d+ ERRORS?|^FILE: |A TOTAL OF \d+|^Time: |^Finished (\d+)\/\1 /m'
        : '/Success!|Read more: |^\s*\{"/m';
    if (preg_match($resultPattern, $text) === 1) {
        return null;
    }
    foreach (preg_split('/\n/', $text) ?: [] as $row) {
        if (preg_match(TO_TOOL_FAILURE, $row) === 1) {
            return 'tool error instead of a result: ' . trim($row);
        }
    }
    if ($exitCode !== null && $exitCode !== 0) {
        return sprintf('no result line and exit %d: %s', $exitCode, to_last_line($text));
    }

    return null;
}

/**
 * False when the text ends with the `exit <code>` line of run-tools.php and the code is not one with
 * which the tool runs to its end (TO_END_EXIT_CODES); true otherwise.
 */
function to_ran_to_end(string $tool, string $text): bool
{
    $exitCode = to_log_exit_code($text);

    return $exitCode === null || in_array($exitCode, TO_END_EXIT_CODES[$tool], true);
}

/**
 * The last line of the text that is not empty.
 */
function to_last_line(string $text): string
{
    foreach (array_reverse(preg_split('/\n/', $text) ?: []) as $row) {
        if (trim($row) !== '') {
            return trim($row);
        }
    }

    return '';
}

/**
 * The bytes of the PHP memory limit that the output says was exhausted, or null.
 */
function to_memory_exhausted(string $text): ?int
{
    return preg_match('/Allowed memory size of (\d+) bytes exhausted/', $text, $m) === 1 ? (int)$m[1] : null;
}

/**
 * Why a tool stopped before its end: the exhausted memory limit, the line after Codeception's
 * `FATAL ERROR. TESTS NOT FINISHED.`, a PHP fatal error line, or else the last line of the text.
 */
function to_stop_reason(string $text): string
{
    $bytes = to_memory_exhausted($text);
    if ($bytes !== null) {
        return sprintf('memory limit of %dM exhausted', intdiv($bytes, 1024 * 1024));
    }
    if (preg_match('/TESTS NOT FINISHED\.?\s*\n\s*(\S[^\n]*)/', $text, $m) === 1) {
        return trim($m[1]);
    }
    if (preg_match('/^\s*(?:PHP )?Fatal error:\s*(\S[^\n]*)/m', $text, $m) === 1) {
        return 'Fatal error: ' . trim($m[1]);
    }

    return to_last_line($text);
}

/**
 * True when PHPStan says that a severe error stopped the analysis: the errors it lists are not all
 * errors of the code, so the count compares with nothing.
 */
function to_phpstan_incomplete(string $text): bool
{
    return preg_match('/Result is incomplete because of severe errors/i', $text) === 1;
}

/**
 * The first line of the output that says the tool did not start, or null.
 */
function to_start_failure(string $text): ?string
{
    foreach (preg_split('/\n/', $text) ?: [] as $row) {
        if (preg_match(TO_START_FAILURE, $row) === 1) {
            return trim($row);
        }
    }

    return null;
}

function to_squash(string $text): string
{
    return trim((string)preg_replace('/\s+/', ' ', $text));
}

function to_phpstan_count(string $text): ?int
{
    if (!to_ran_to_end('phpstan', $text) || to_phpstan_incomplete($text)) {
        return null;
    }
    if (preg_match('/Found (\d+) (?:\S+ )?errors?/', $text, $m)) {
        return (int)$m[1];
    }

    return preg_match('/\[OK\] No errors/', $text) ? 0 : null;
}

/**
 * A finding of a tool: "key" is the text the comparison matches (no line number: lines move between
 * runs), "text" the text to print (`<file>:<line>: <message> [<identifier>]`).
 *
 * @return array{key: string, text: string, line: ?int, identifier: ?string}
 */
function to_finding(string $file, ?int $line, string $message, ?string $identifier = null): array
{
    return [
        'key' => $file . ': ' . $message,
        'text' => $file . ($line === null ? '' : ':' . $line) . ': ' . $message . ($identifier === null ? '' : " [$identifier]"),
        'line' => $line,
        'identifier' => $identifier,
    ];
}

/**
 * The PHPStan errors of the table output, each as "<file>: <message>", without line numbers and
 * without the identifier, tip and link lines. Repeated errors stay repeated.
 *
 * @return list<string>
 */
function to_phpstan_errors(string $text): array
{
    return array_column(to_phpstan_findings($text), 'key');
}

/**
 * The PHPStan errors of the table output with line number and identifier (see to_finding()).
 *
 * @return list<array{key: string, text: string, line: ?int, identifier: ?string}>
 */
function to_phpstan_findings(string $text): array
{
    $errors = [];
    $file = null;
    $current = null;
    $open = false;
    $flush = static function () use (&$errors, &$current, &$file): void {
        if ($current !== null) {
            $errors[] = to_finding((string)$file, $current['line'], to_squash($current['message']), $current['identifier']);
        }
        $current = null;
    };
    foreach (explode("\n", $text) as $row) {
        if (preg_match('/^\s*-{3,}[\s-]*$/', $row)) {
            $flush();
            $open = false;
            continue;
        }
        if (preg_match('/^\s*Line\s{2,}(\S.*?)\s*$/', $row, $m)) {
            $flush();
            $file = $m[1];
            continue;
        }
        if (preg_match('/^\s*Error\s*$/', $row)) {
            $flush();
            $file = '(no file)';
            continue;
        }
        if ($file === null) {
            continue;
        }
        if ($current !== null && preg_match('/^\s*🪪\s*(\S+)/u', $row, $m)) {
            $current['identifier'] = $m[1];
            $open = false;
            continue;
        }
        if (preg_match('/^\s*(?:[^\x00-\x7F]|See:|Tip:|https?:\/\/)/u', $row)) {
            $open = false;
            continue;
        }
        if ($file !== '(no file)' && preg_match('/^\s+:?(\d+)\s{2,}(\S.*?)\s*$/', $row, $m)) {
            $flush();
            $current = ['line' => (int)$m[1], 'message' => $m[2], 'identifier' => null];
            $open = true;
            continue;
        }
        if ($file === '(no file)' && preg_match('/^\s+(\S.*?)\s*$/', $row, $m)) {
            $flush();
            $current = ['line' => null, 'message' => $m[1], 'identifier' => null];
            $open = true;
            continue;
        }
        if ($open && $current !== null && preg_match('/^\s{4,}(\S.*?)\s*$/', $row, $m)) {
            $current['message'] .= ' ' . $m[1];
        }
    }
    $flush();

    return $errors;
}

/**
 * Errors plus warnings of the sniffer output: the TOTAL line, else the sum of the FOUND lines, else 0
 * when the output holds a sniffer result without findings; null when it holds no result.
 */
function to_sniff_count(string $text): ?int
{
    if (preg_match('/A TOTAL OF (\d+) ERRORS? AND (\d+) WARNINGS?/', $text, $m)) {
        return (int)$m[1] + (int)$m[2];
    }
    if (preg_match_all('/FOUND (\d+) ERRORS?(?: AND (\d+) WARNINGS?)?/', $text, $m, PREG_SET_ORDER)) {
        return array_sum(array_map(static fn (array $hit): int => (int)$hit[1] + (int)($hit[2] ?? 0), $m));
    }

    return to_result_problem('sniff', to_strip_exit($text), to_log_exit_code($text)) === null ? 0 : null;
}

/**
 * The sniffer violations of the full report, each as "<file>: <ERROR|WARNING> <message>", without
 * line numbers.
 *
 * @return list<string>
 */
function to_sniff_violations(string $text): array
{
    return array_column(to_sniff_findings($text), 'key');
}

/**
 * The sniffer violations of the full report with line number (see to_finding()).
 *
 * @return list<array{key: string, text: string, line: ?int, identifier: ?string}>
 */
function to_sniff_findings(string $text): array
{
    $violations = [];
    $file = null;
    $current = null;
    $flush = static function () use (&$violations, &$current, &$file): void {
        if ($current !== null) {
            $violations[] = to_finding((string)$file, $current['line'], to_squash($current['message']));
        }
        $current = null;
    };
    foreach (explode("\n", $text) as $row) {
        if (preg_match('/^FILE: (.+?)\s*$/', $row, $m)) {
            $flush();
            $file = $m[1];
            continue;
        }
        if ($file !== null && preg_match('/^\s*(\d+)\s*\|\s*(ERROR|WARNING)\s*\|\s*(?:\[[ x]\]\s*)?(.*?)\s*$/', $row, $m)) {
            $flush();
            $current = ['line' => (int)$m[1], 'message' => $m[2] . ' ' . $m[3]];
            continue;
        }
        if ($current !== null && preg_match('/^\s*\|\s*\|\s*(.*?)\s*$/', $row, $m)) {
            $current['message'] .= ' ' . $m[1];
            continue;
        }
        $flush();
    }
    $flush();

    return $violations;
}

/**
 * The evaluator findings: one entry per violation row, "<checker>: <message> (<target>)"; a checker
 * with violations but no readable row counts as one finding "<checker>". Null when the output holds
 * no evaluator result.
 *
 * @return list<string>|null
 */
function to_evaluator_findings(string $text): ?array
{
    if (to_result_problem('evaluator', to_strip_exit($text), to_log_exit_code($text)) !== null) {
        return null;
    }
    $rows = explode("\n", $text);
    $findings = [];
    $checker = null;
    $checkerRows = 0;
    $checkerFailed = false;
    $current = null;
    $closeChecker = static function () use (&$findings, &$checker, &$checkerRows, &$checkerFailed, &$current): void {
        if ($current !== null) {
            $findings[] = $checker . ': ' . to_squash($current[0]) . ' (' . to_squash($current[1]) . ')';
            $current = null;
        }
        if ($checker !== null && $checkerFailed && $checkerRows === 0) {
            $findings[] = $checker;
        }
    };
    foreach ($rows as $i => $row) {
        if (preg_match('/^={3,}\s*$/', $row) && isset($rows[$i + 2]) && preg_match('/^={3,}\s*$/', $rows[$i + 2]) && trim($rows[$i + 1]) !== '') {
            $closeChecker();
            $checker = trim($rows[$i + 1]);
            $checkerRows = 0;
            $checkerFailed = false;
            continue;
        }
        if ($checker === null) {
            continue;
        }
        if (str_starts_with(trim($row), 'Read more: ')) {
            $checkerFailed = true;
        }
        if (preg_match('/^\|\s*(\d+)\s*\|\s*(.*?)\s*\|\s*(.*?)\s*\|\s*$/', $row, $m)) {
            if ($current !== null) {
                $findings[] = $checker . ': ' . to_squash($current[0]) . ' (' . to_squash($current[1]) . ')';
            }
            $current = [$m[2], $m[3]];
            $checkerRows++;
            $checkerFailed = true;
            continue;
        }
        if ($current !== null && preg_match('/^\|\s*\|\s*(.*?)\s*\|\s*(.*?)\s*\|\s*$/', $row, $m)) {
            $current[0] .= ' ' . $m[1];
            $current[1] .= ' ' . $m[2];
            continue;
        }
        if ($current !== null && preg_match('/^\+[-+]+\+\s*$/', $row)) {
            $findings[] = $checker . ': ' . to_squash($current[0]) . ' (' . to_squash($current[1]) . ')';
            $current = null;
        }
    }
    $closeChecker();

    return $findings;
}

/**
 * The Codeception summary: the tests of the failure list ("1) FooTest: bar") and the error plus
 * failure count of the `Tests:` line (0 for `OK (`, null without a summary line).
 *
 * @return array{total: ?int, failing: list<string>}
 */
function to_codecept_summary(string $text): array
{
    $failing = [];
    if (preg_match_all('/^\s*\d+\) (\S.*?)\s*$/m', $text, $m)) {
        $failing = array_values(array_unique(array_map('trim', $m[1])));
    }
    $total = null;
    if (!to_ran_to_end('codecept', $text)) {
        return ['total' => null, 'failing' => $failing];
    }
    if (preg_match_all('/Tests: \d+, Assertions: \d+(?:, Errors: (\d+))?(?:, Failures: (\d+))?/', $text, $m, PREG_SET_ORDER)) {
        $total = array_sum(array_map(static fn (array $hit): int => (int)($hit[1] ?? 0) + (int)($hit[2] ?? 0), $m));
    } elseif (preg_match('/\bOK \(\d+ tests?/', $text)) {
        $total = 0;
    }

    return ['total' => $total, 'failing' => $failing];
}

/**
 * The tests of each suite by their result line: `✔`/`+` passed, `✖`/`x`/`E` failed, `S`/`I`/`U`/`W`
 * skipped. A suite is "<include namespace> <suite>" when the run includes several configurations.
 *
 * @return array<string, array{passed: list<string>, failed: list<string>, skipped: list<string>}>
 */
function to_codecept_suites(string $text): array
{
    $suites = [];
    $namespace = '';
    $suite = null;
    foreach (explode("\n", $text) as $row) {
        if (str_starts_with($row, 'Codeception PHP Testing Framework')) {
            // A new `codecept run` starts: its suites do not belong to the last include namespace.
            $namespace = '';
            $suite = null;
            continue;
        }
        if (preg_match('/^\[(.+?)\]: tests from /', $row, $m)) {
            $namespace = $m[1];
            continue;
        }
        if (preg_match('/^(\S.*?) Tests \(\d+\) -*\s*$/', $row, $m)) {
            $suite = $namespace === '' ? $m[1] : $namespace . ' ' . $m[1];
            $suites[$suite] ??= ['passed' => [], 'failed' => [], 'skipped' => []];
            continue;
        }
        if ($suite === null) {
            continue;
        }
        if (preg_match('/^(Time: |There (?:was|were) \d+ |FAILURES!|ERRORS!|OK \()/', $row)) {
            $suite = null;
            continue;
        }
        if (preg_match('/^(✔|✖|\+|x|E|S|I|U|W) (\S.*?)(?:\s+\(\d+(?:\.\d+)?m?s\))?\s*$/u', $row, $m)) {
            $kind = match ($m[1]) {
                '✔', '+' => 'passed',
                '✖', 'x', 'E' => 'failed',
                default => 'skipped',
            };
            $suites[$suite][$kind][] = to_squash((string)preg_replace('/\s+(?:\d+x)?\[F\]\s*$/', '', $m[2]));
        }
    }

    return $suites;
}

/**
 * Counts of a test run: from the result lines per suite, or from the summary line when the output
 * has no result lines.
 *
 * @return array{tests: ?int, passed: ?int, failed: ?int, skipped: ?int}
 */
function to_codecept_counts(string $text): array
{
    $suites = to_codecept_suites($text);
    $counts = ['passed' => 0, 'failed' => 0, 'skipped' => 0];
    foreach ($suites as $suite) {
        foreach ($counts as $kind => $count) {
            $counts[$kind] = $count + count($suite[$kind]);
        }
    }
    if (array_sum($counts) > 0) {
        return ['tests' => array_sum($counts)] + $counts;
    }
    if (preg_match_all('/Tests: (\d+), Assertions: \d+(?:, Errors: (\d+))?(?:, Failures: (\d+))?(?:, Warnings: \d+)?(?:, Skipped: (\d+))?(?:, Incomplete: (\d+))?/', $text, $m, PREG_SET_ORDER)) {
        $tests = $failed = $skipped = 0;
        foreach ($m as $hit) {
            $tests += (int)$hit[1];
            $failed += (int)($hit[2] ?? 0) + (int)($hit[3] ?? 0);
            $skipped += (int)($hit[4] ?? 0) + (int)($hit[5] ?? 0);
        }

        return ['tests' => $tests, 'passed' => $tests - $failed - $skipped, 'failed' => $failed, 'skipped' => $skipped];
    }
    if (preg_match_all('/\bOK \((\d+) tests?/', $text, $m)) {
        $tests = array_sum(array_map('intval', $m[1]));

        return ['tests' => $tests, 'passed' => $tests, 'failed' => 0, 'skipped' => 0];
    }

    return ['tests' => null, 'passed' => null, 'failed' => null, 'skipped' => null];
}

/**
 * The failure message of each test of the failure list ("1) FooTest: bar"): the first line after
 * the `Test` and `Step` lines, without the `Fail` label, normalised (see to_failure_key()). The first
 * entry of a test name wins.
 *
 * @return array<string, string> test name => normalised message
 */
function to_codecept_failure_messages(string $text): array
{
    $messages = [];
    $test = null;
    foreach (explode("\n", $text) as $row) {
        if (preg_match('/^\s*\d+\) (\S.*?)\s*$/', $row, $m) === 1) {
            $test = $m[1];
            continue;
        }
        if ($test === null || trim($row) === '' || preg_match('/^\s*(?:Test|Step)\s{2,}/', $row) === 1) {
            continue;
        }
        if (preg_match('/^\s*(?:FAILURES!|ERRORS!|OK \(|Tests: \d|There (?:was|were) \d|Scenario Steps:|Artifacts:)/', $row) === 1) {
            $test = null;
            continue;
        }
        $messages[$test] ??= to_failure_key((string)preg_replace('/^\s*Fail\s{2,}/', '', $row));
        $test = null;
    }

    return $messages;
}

/**
 * A failure message as a group key: spaces squashed, UUIDs, e-mail addresses and numbers of four or
 * more digits replaced, cut at 160 characters. Generated test data then does not split one cause into
 * several groups; short numbers such as HTTP status codes stay.
 */
function to_failure_key(string $message): string
{
    $key = (string)preg_replace(
        ['/\b[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\b/i', '/[\w.+-]+@[\w-]+(?:\.[\w-]+)+/', '/\d{4,}/'],
        ['<uuid>', '<email>', '<n>'],
        to_squash($message)
    );

    return preg_match('/^.{161}/us', $key) === 1 && preg_match('/^.{157}/us', $key, $m) === 1 ? $m[0] . '...' : $key;
}

/**
 * The share of red tests above which a suite of a baseline gives no signal: a new failure in it
 * cannot be told apart from the failures that were there before.
 */
const TO_NO_SIGNAL_RED_SHARE = 0.10;

/**
 * The suites whose red share (failed / (passed + failed)) is above TO_NO_SIGNAL_RED_SHARE.
 *
 * @param array<string, array{passed: list<string>, failed: list<string>, skipped: list<string>}> $suites from to_codecept_suites()
 *
 * @return array<string, array{failed: int, run: int}> suite => red and run test counts
 */
function to_no_signal_suites(array $suites): array
{
    $noSignal = [];
    foreach ($suites as $name => $suite) {
        $run = count($suite['passed']) + count($suite['failed']);
        if ($run > 0 && count($suite['failed']) / $run > TO_NO_SIGNAL_RED_SHARE) {
            $noSignal[$name] = ['failed' => count($suite['failed']), 'run' => $run];
        }
    }

    return $noSignal;
}

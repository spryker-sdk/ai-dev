<?php

/**
 * The cleanup check for debug instrumentation: finds what the ai-runtime-debugging techniques add
 * to the project and prints each hit with file and line, or "clean". Read-only: it deletes nothing.
 *
 * Usage (from the project root):
 *   php ai-debug-cleanup.php [--paths src,tests] [--base <ref>] [--keep <file>,…] [--limit <n>]
 *
 * Hits:
 *   tag             a line with `[AI-DEBUG]`
 *   test-group      a line with `@group AITestCase`
 *   fallback-write  a line with `ai-debug.log` (the file_put_contents fallback of logging.md,
 *                   `/data/data/tmp/ai-debug.log`; the path can be on a line after `file_put_contents(`)
 *   log-write       a `file_put_contents(` call with a `.log` path and FILE_APPEND, or an
 *                   `error_log(<message>, 3, <file>)` call, on a line added since <base> (the diff,
 *                   and new untracked .php files); not in vendor/ or node_modules/. A call that names
 *                   `ai-debug.log` is a fallback-write hit only.
 *   logger-trait    a `LoggerTrait` line added since <base> (the diff, and new untracked files),
 *                   in a file where every logger call carries `[AI-DEBUG]` in its statement, or
 *                   there is none.
 * To check: a file with an added LoggerTrait line that also logs without the tag. The script prints
 *   the added LoggerTrait lines and the untagged logger calls with file:line; the model decides
 *   whether they are part of the feature. --keep <file> records that decision for the file.
 * Not checked (no script can see them): breakpoints set through an XDebug MCP bridge, and
 * containers started with `docker/sdk -x`.
 *
 * The scan uses `git grep` (tracked and untracked files, not ignored ones) and `git diff`; without
 * git it reads the files under the paths and skips the logger-trait and log-write checks. When these
 * checks cannot run (no git, or a --base that is not a commit), the result is "incomplete" with the
 * reason, never "clean".
 * The detail goes to .ai-dev/ai-debug-cleanup.md; the script writes nothing else. Values that look
 * like a secret in a hit line are printed as *** (rl_clean() of spryker-customization/scripts/run-log.php).
 *
 * Exit codes: 0 clean (every check ran, every file to check is named in --keep); 1 hits, a file to
 * check not named in --keep, or incomplete; 2 usage, not the project root, or none of the paths exists.
 */

declare(strict_types=1);

require_once __DIR__ . '/../../spryker-customization/scripts/run-log.php';

const DC_DETAIL = '.ai-dev/ai-debug-cleanup.md';
const DC_DEFAULT_PATHS = ['src', 'tests'];
const DC_DEFAULT_LIMIT = 20;
const DC_SKIP_DIRS = ['vendor', 'node_modules', 'Generated', 'Orm', '.git'];
const DC_CHECK_HEADING = 'LoggerTrait added in a file that also logs without [AI-DEBUG]. Remove the trait and its log lines if they were added for debugging; if they are part of the feature, name the file in --keep.';

/** The literal markers: marker => hit kind. */
const DC_MARKERS = ['[AI-DEBUG]' => 'tag', '@group AITestCase' => 'test-group', 'ai-debug.log' => 'fallback-write'];

const DC_HELP = <<<'HELP'
Usage (from the project root):
  php ai-debug-cleanup.php [--paths src,tests] [--base <ref>] [--keep <file>,…] [--limit <n>]

Finds the debug instrumentation of ai-runtime-debugging in the paths (default src, tests) and
prints each hit with file:line, or "clean". Read-only: it deletes nothing.

Hits:
  tag             a line with [AI-DEBUG]
  test-group      a line with @group AITestCase
  fallback-write  a line with ai-debug.log (the file_put_contents fallback)
  logger-trait    a LoggerTrait line added since --base (default HEAD: the uncommitted changes and
                  the new untracked files), in a file where every logger call carries [AI-DEBUG]
                  or there is none.
  log-write       a file_put_contents( call with a .log path and FILE_APPEND, or an
                  error_log(<message>, 3, <file>) call, added since --base; not in vendor/.
To check: a file with an added LoggerTrait line that also logs without the tag. The added
LoggerTrait lines and the untagged logger calls are printed with file:line. Remove them when they
were added for debugging; when they are part of the feature, name the file in --keep.
Not checked: breakpoints set through an XDebug MCP bridge; containers started with docker/sdk -x.

--base <ref>   the diff base of the logger-trait check, for example the branch point when the
               branch has commits.
--keep <file>  a file to check whose LoggerTrait and log lines are part of the feature (repeat the
               option, or separate the files with commas). It does not hide the hits of the file.
--limit <n>    lines printed for hits and files to check (default 20, 0 = all); every line is in
               .ai-dev/ai-debug-cleanup.md.

Uses git grep and git diff; without git it reads the files and skips the logger-trait and
log-write checks. When these checks cannot run (no git, or a --base that is not a commit), the
result is "incomplete" with the reason, never "clean".

Exit codes: 0 clean (every check ran, every file to check is named in --keep); 1 hits, a file to
check that is not named in --keep, or incomplete; 2 usage, not the project root, or none of the
paths exists.

HELP;

/**
 * Local time for the detail file, as `date` prints it: TZ, else the system zone, else php.ini.
 */
function dc_timezone(): void
{
    $zone = (string) getenv('TZ');
    if ($zone === '' && is_link('/etc/localtime')) {
        $target = (string) readlink('/etc/localtime');
        $position = strpos($target, 'zoneinfo/');
        $zone = $position === false ? '' : substr($target, $position + 9);
    }
    if ($zone !== '' && in_array($zone, timezone_identifiers_list(), true)) {
        date_default_timezone_set($zone);
    }
}

/**
 * @param list<string> $command
 *
 * @return array{0: int, 1: string} exit code, stdout
 */
function dc_run(array $command, string $cwd): array
{
    $process = @proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cwd);
    if (!is_resource($process)) {
        return [127, ''];
    }
    $out = (string) stream_get_contents($pipes[1]);
    stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return [proc_close($process), $out];
}

/**
 * Hides values that look like a password, a token, a key or a cookie in a printed line: rl_clean()
 * of run-log.php, the one redaction of the plugin scripts.
 */
function dc_redact(string $text): string
{
    return rl_clean($text)[0];
}

function dc_cut(string $text, int $width = 120): string
{
    $text = trim((string) preg_replace('/\s+/', ' ', $text));

    return mb_strlen($text) > $width ? mb_substr($text, 0, $width - 1) . '…' : $text;
}

/**
 * The kind of a line, or null.
 */
function dc_kind(string $line): ?string
{
    foreach (DC_MARKERS as $marker => $kind) {
        if (stripos($line, $marker) !== false) {
            return $kind;
        }
    }

    return null;
}

/**
 * @param list<string> $paths
 *
 * @return list<array{file: string, line: int, kind: string, text: string}>|null null when git grep cannot run
 */
function dc_grep_git(string $root, array $paths): ?array
{
    $command = ['git', 'grep', '-n', '-I', '-z', '-i', '--untracked', '-F'];
    foreach (array_keys(DC_MARKERS) as $marker) {
        $command[] = '-e';
        $command[] = $marker;
    }
    [$exit, $out] = dc_run(array_merge($command, ['--'], $paths), $root);
    if ($exit === 1) {
        return [];
    }
    if ($exit !== 0) {
        return null;
    }
    $hits = [];
    foreach (explode("\n", rtrim($out, "\n")) as $row) {
        $parts = explode("\0", $row, 3);
        if (count($parts) !== 3) {
            continue;
        }
        $kind = dc_kind($parts[2]);
        if ($kind !== null) {
            $hits[] = ['file' => $parts[0], 'line' => (int) $parts[1], 'kind' => $kind, 'text' => $parts[2]];
        }
    }

    return $hits;
}

/**
 * @param list<string> $paths
 *
 * @return list<array{file: string, line: int, kind: string, text: string}>
 */
function dc_grep_files(string $root, array $paths): array
{
    $hits = [];
    foreach ($paths as $path) {
        $base = $root . '/' . $path;
        $files = is_file($base) ? [new SplFileInfo($base)] : new RecursiveIteratorIterator(
            new RecursiveCallbackFilterIterator(
                new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS),
                static fn (SplFileInfo $entry): bool => !($entry->isDir() && in_array($entry->getFilename(), DC_SKIP_DIRS, true)),
            ),
        );
        foreach ($files as $file) {
            if (!$file->isFile() || $file->getSize() > 2_000_000) {
                continue;
            }
            $content = (string) @file_get_contents($file->getPathname());
            if (str_contains(substr($content, 0, 8000), "\0")) {
                continue;
            }
            $rel = substr($file->getPathname(), strlen($root) + 1);
            foreach (preg_split('/\r\n|\r|\n/', $content) ?: [] as $index => $line) {
                $kind = dc_kind($line);
                if ($kind !== null) {
                    $hits[] = ['file' => $rel, 'line' => $index + 1, 'kind' => $kind, 'text' => $line];
                }
            }
        }
    }

    return $hits;
}

/**
 * LoggerTrait lines added since the base: added diff lines and the lines of new untracked files.
 *
 * @param list<string> $paths
 *
 * @return array{hits: list<array{file: string, line: int, kind: string, text: string}>, check: list<array{file: string, line: int, kind: string, text: string}>, error: ?string}
 */
function dc_logger_trait(string $root, array $paths, string $base): array
{
    [$exit] = dc_run(['git', 'rev-parse', '--verify', '--quiet', $base . '^{commit}'], $root);
    if ($exit !== 0) {
        return ['hits' => [], 'check' => [], 'error' => "base `{$base}` is not a commit"];
    }
    [$exit, $diff] = dc_run(array_merge(['git', 'diff', $base, '--relative', '--unified=0', '--no-color', '--no-ext-diff', '--no-renames', '--'], $paths), $root);
    if ($exit !== 0) {
        return ['hits' => [], 'check' => [], 'error' => 'git diff could not run'];
    }
    $candidates = [];
    $added = [];
    $file = null;
    $lineNumber = 0;
    foreach (explode("\n", $diff) as $row) {
        if (str_starts_with($row, '+++ ')) {
            $file = $row === '+++ /dev/null' ? null : (string) preg_replace('#^\+\+\+ (b/)?#', '', $row);
        } elseif (preg_match('/^@@ -\d+(?:,\d+)? \+(\d+)(?:,\d+)? @@/', $row, $m)) {
            $lineNumber = (int) $m[1];
        } elseif ($file !== null && str_starts_with($row, '+')) {
            if (preg_match('/\bLoggerTrait\b/', $row)) {
                $candidates[] = ['file' => $file, 'line' => $lineNumber, 'kind' => 'logger-trait', 'text' => substr($row, 1)];
            }
            $added[$file][] = $lineNumber;
            $lineNumber++;
        }
    }
    [, $untracked] = dc_run(array_merge(['git', 'ls-files', '--others', '--exclude-standard', '--'], $paths), $root);
    foreach (array_filter(explode("\n", $untracked)) as $new) {
        if (!str_ends_with($new, '.php')) {
            continue;
        }
        foreach (preg_split('/\r\n|\r|\n/', (string) @file_get_contents($root . '/' . $new)) ?: [] as $index => $line) {
            if (preg_match('/^\s*use\s+(\\\\?Spryker\\\\Shared\\\\Log\\\\)?LoggerTrait\s*;/', $line)) {
                $candidates[] = ['file' => $new, 'line' => $index + 1, 'kind' => 'logger-trait', 'text' => $line];
            }
            $added[$new][] = $index + 1;
        }
    }
    $writes = [];
    foreach ($added as $changed => $numbers) {
        if (array_intersect(explode('/', (string) $changed), DC_SKIP_DIRS) === []) {
            $writes = array_merge($writes, dc_log_writes($root . '/' . $changed, (string) $changed, $numbers));
        }
    }
    $hits = [];
    $check = [];
    $calls = [];
    foreach ($candidates as $candidate) {
        $file = $candidate['file'];
        $calls[$file] ??= dc_untagged_logger_calls($root . '/' . $file, $file);
        if ($calls[$file] === []) {
            $hits[] = $candidate;
        } else {
            $check[] = $candidate;
        }
    }
    foreach (array_unique(array_column($check, 'file')) as $file) {
        $check = array_merge($check, $calls[$file]);
    }
    usort($check, static fn (array $a, array $b): int => [$a['file'], $a['line']] <=> [$b['file'], $b['line']]);

    return ['hits' => array_merge($hits, $writes), 'check' => $check, 'error' => null];
}

/**
 * The `.log` writes on the added lines of a file: `file_put_contents(` with a `.log` path and
 * FILE_APPEND, or `error_log(<message>, 3, <file>)`. The statement runs from the call line to the line
 * that ends with `;`, at most five lines. A statement with `ai-debug.log` is a fallback-write hit already.
 *
 * @param list<int> $numbers the added line numbers
 *
 * @return list<array{file: string, line: int, kind: string, text: string}>
 */
function dc_log_writes(string $path, string $file, array $numbers): array
{
    $lines = preg_split('/\r\n|\r|\n/', (string) @file_get_contents($path)) ?: [];
    $writes = [];
    foreach (array_unique($numbers) as $number) {
        $line = $lines[$number - 1] ?? '';
        if (!preg_match('/\b(file_put_contents|error_log)\s*\(/i', $line, $call)) {
            continue;
        }
        $statement = '';
        for ($i = $number - 1; $i < min($number + 4, count($lines)); $i++) {
            $statement .= $lines[$i] . "\n";
            if (str_ends_with(rtrim($lines[$i]), ';')) {
                break;
            }
        }
        if (stripos($statement, 'ai-debug.log') !== false) {
            continue;
        }
        $logWrite = strtolower($call[1]) === 'file_put_contents'
            ? preg_match('/\.log[\'"]/i', $statement) && preg_match('/\bFILE_APPEND\b/', $statement)
            : preg_match('/,\s*3\s*,/', $statement);
        if ($logWrite) {
            $writes[] = ['file' => $file, 'line' => $number, 'kind' => 'log-write', 'text' => $line];
        }
    }

    return $writes;
}

/**
 * The logger calls without `[AI-DEBUG]` in their statement: from the getLogger( line to the line
 * that ends with `;`, at most three lines.
 *
 * @return list<array{file: string, line: int, kind: string, text: string}>
 */
function dc_untagged_logger_calls(string $path, string $file): array
{
    $lines = preg_split('/\r\n|\r|\n/', (string) @file_get_contents($path)) ?: [];
    $calls = [];
    foreach ($lines as $index => $line) {
        if (!preg_match('/getLogger\s*\(/', $line)) {
            continue;
        }
        $window = '';
        for ($i = $index; $i < min($index + 3, count($lines)); $i++) {
            $window .= $lines[$i] . "\n";
            if (str_ends_with(rtrim($lines[$i]), ';')) {
                break;
            }
        }
        if (stripos($window, '[AI-DEBUG]') === false) {
            $calls[] = ['file' => $file, 'line' => $index + 1, 'kind' => 'logger-call', 'text' => $line];
        }
    }

    return $calls;
}

/**
 * @param list<array{file: string, line: int, kind: string, text: string}> $hits
 * @param list<string> $paths
 * @param list<array{file: string, line: int, kind: string, text: string}> $check files to check, not named in --keep
 * @param list<string> $kept files to check named in --keep
 * @param list<string> $notChecked
 * @param string|null $incomplete the check that could not run and why, or null
 */
function dc_write_detail(string $root, array $hits, array $paths, string $scan, array $check, array $kept, array $notChecked, ?string $incomplete): bool
{
    $lines = ['# ai-debug-cleanup — ' . date('Y-m-d H:i:s'), '', 'Paths: ' . implode(', ', $paths) . '. Scan: ' . $scan . '.', ''];
    if ($incomplete !== null) {
        $lines[] = "Result: incomplete — {$incomplete}.";
        $lines[] = '';
    }
    if ($hits === [] && $check === [] && $incomplete !== null) {
        $lines[] = 'No other hit.';
    } elseif ($hits === [] && $check === []) {
        $lines[] = 'Result: clean — no debug instrumentation found.';
    } elseif ($hits === []) {
        $lines[] = 'Result: no hit; ' . count(array_unique(array_column($check, 'file'))) . ' file(s) to check.';
    } else {
        $files = count(array_unique(array_column($hits, 'file')));
        $lines[] = 'Result: ' . count($hits) . " hit(s) in {$files} file(s). Remove each line, or `git checkout -- <file>` when every change in the file is instrumentation.";
        $lines[] = '';
        $lines[] = '| File:line | Kind | Line |';
        $lines[] = '|---|---|---|';
        foreach ($hits as $hit) {
            $text = str_replace('|', '\|', dc_cut(dc_redact($hit['text']), 200));
            $lines[] = "| `{$hit['file']}:{$hit['line']}` | {$hit['kind']} | `" . str_replace('`', "'", $text) . '` |';
        }
    }
    if ($check !== []) {
        $lines[] = '';
        $lines[] = '## To check: ' . DC_CHECK_HEADING;
        $lines[] = '';
        $lines[] = '| File:line | Kind | Line |';
        $lines[] = '|---|---|---|';
        foreach ($check as $entry) {
            $text = str_replace('|', '\|', dc_cut(dc_redact($entry['text']), 200));
            $lines[] = "| `{$entry['file']}:{$entry['line']}` | {$entry['kind']} | `" . str_replace('`', "'", $text) . '` |';
        }
    }
    if ($kept !== []) {
        $lines[] = '';
        $lines[] = 'Named in --keep (LoggerTrait and log lines are part of the feature): ' . implode(', ', array_map(static fn (string $f): string => "`{$f}`", $kept)) . '.';
    }
    $lines[] = '';
    $lines[] = 'Not checked: ' . implode('; ', $notChecked) . '.';
    if (!is_dir($root . '/.ai-dev') && !@mkdir($root . '/.ai-dev', 0777, true) && !is_dir($root . '/.ai-dev')) {
        return false;
    }

    return @file_put_contents($root . '/' . DC_DETAIL, implode("\n", $lines) . "\n") !== false;
}

/**
 * @param list<string> $argv
 */
function dc_main(array $argv): int
{
    dc_timezone();
    $args = array_slice($argv, 1);
    $paths = DC_DEFAULT_PATHS;
    $base = 'HEAD';
    $limit = DC_DEFAULT_LIMIT;
    $keep = [];
    for ($i = 0, $n = count($args); $i < $n; $i++) {
        $arg = $args[$i];
        if (in_array($arg, ['--help', '-h', 'help'], true)) {
            echo DC_HELP;

            return 0;
        }
        if (!in_array($arg, ['--paths', '--base', '--keep', '--limit'], true)) {
            fwrite(STDERR, "Unknown argument {$arg}. Run: php ai-debug-cleanup.php --help\n");

            return 2;
        }
        if (!isset($args[$i + 1])) {
            fwrite(STDERR, "{$arg} needs a value. Run: php ai-debug-cleanup.php --help\n");

            return 2;
        }
        $value = $args[++$i];
        if ($arg === '--paths') {
            $paths = array_values(array_filter(array_map(static fn (string $p): string => trim(trim($p), '/'), explode(',', $value)), static fn (string $p): bool => $p !== ''));
        } elseif ($arg === '--base') {
            $base = $value;
        } elseif ($arg === '--keep') {
            foreach (explode(',', $value) as $file) {
                $file = (string) preg_replace('#^\./#', '', trim($file));
                if ($file !== '') {
                    $keep[$file] = true;
                }
            }
        } elseif (ctype_digit($value)) {
            $limit = (int) $value;
        } else {
            fwrite(STDERR, "--limit needs a number (0 = all)\n");

            return 2;
        }
    }
    $root = (string) realpath((string) getcwd());
    if (!is_file($root . '/composer.json')) {
        fwrite(STDERR, "No composer.json in {$root}: run from the project root.\n");

        return 2;
    }
    foreach ($paths as $path) {
        if (str_contains($path, '..') || str_starts_with($path, '/')) {
            fwrite(STDERR, "--paths: `{$path}` must be a path inside the project\n");

            return 2;
        }
    }
    $existing = array_values(array_filter($paths, static fn (string $p): bool => file_exists($root . '/' . $p)));
    if ($existing === []) {
        fwrite(STDERR, 'None of the paths exists: ' . implode(', ', $paths) . "\n");

        return 2;
    }
    $notChecked = ['breakpoints set through an XDebug MCP bridge', 'containers started with docker/sdk -x'];
    [$gitExit] = dc_run(['git', 'rev-parse', '--is-inside-work-tree'], $root);
    $hits = $gitExit === 0 ? dc_grep_git($root, $existing) : null;
    $check = [];
    $incomplete = null;
    if ($hits === null) {
        $scan = 'the files (no git)';
        $hits = dc_grep_files($root, $existing);
        $notChecked[] = 'LoggerTrait lines and log writes added (needs git)';
        $incomplete = 'the LoggerTrait check could not run (needs git)';
    } else {
        $scan = "git grep, tracked and untracked files; LoggerTrait lines added since {$base}";
        $logger = dc_logger_trait($root, $existing, $base);
        if ($logger['error'] !== null) {
            $notChecked[] = "LoggerTrait lines and log writes added ({$logger['error']})";
            $incomplete = "the LoggerTrait check could not run ({$logger['error']})";
        }
        $hits = array_merge($hits, $logger['hits']);
        $check = $logger['check'];
    }
    usort($hits, static fn (array $a, array $b): int => [$a['file'], $a['line']] <=> [$b['file'], $b['line']]);
    $kept = array_values(array_unique(array_filter(array_column($check, 'file'), static fn (string $f): bool => isset($keep[$f]))));
    $check = array_values(array_filter($check, static fn (array $e): bool => !isset($keep[$e['file']])));
    $written = dc_write_detail($root, $hits, $existing, $scan, $check, $kept, $notChecked, $incomplete);
    $where = $written ? ' — detail ' . DC_DETAIL : ' — the detail file could not be written';
    $scope = implode(', ', array_map(static fn (string $p): string => $p . '/', $existing));
    $hitFiles = count(array_unique(array_column($hits, 'file')));
    $checkFiles = count(array_unique(array_column($check, 'file')));
    $keptNote = $kept === [] ? '' : '; ' . count($kept) . ' file(s) named in --keep';
    $incompleteNote = $incomplete === null ? '' : "; incomplete — {$incomplete}";
    if ($hits === [] && $check === [] && $incomplete !== null) {
        echo "ai-debug-cleanup: incomplete — {$incomplete}; no other hit in {$scope}{$keptNote}{$where}\n";
    } elseif ($hits === [] && $check === []) {
        echo "ai-debug-cleanup: clean — no debug instrumentation in {$scope}{$keptNote}{$where}\n";
    } elseif ($hits === []) {
        echo "ai-debug-cleanup: no hit, {$checkFiles} file(s) to check{$keptNote}{$incompleteNote}{$where}\n";
    } else {
        echo 'ai-debug-cleanup: ' . count($hits) . " hit(s) in {$hitFiles} file(s)" . ($checkFiles > 0 ? ", {$checkFiles} file(s) to check" : '') . "{$keptNote}{$incompleteNote}{$where}\n";
    }
    $budget = $limit === 0 ? PHP_INT_MAX : $limit;
    $hidden = 0;
    foreach ($hits as $hit) {
        if ($budget-- > 0) {
            echo "  {$hit['file']}:{$hit['line']}  {$hit['kind']}  " . dc_cut(dc_redact($hit['text'])) . "\n";
        } else {
            $hidden++;
        }
    }
    if ($check !== []) {
        echo 'TO CHECK — ' . DC_CHECK_HEADING . "\n";
        foreach ($check as $entry) {
            if ($budget-- > 0) {
                echo "  {$entry['file']}:{$entry['line']}  {$entry['kind']}  " . dc_cut(dc_redact($entry['text'])) . "\n";
            } else {
                $hidden++;
            }
        }
    }
    if ($hidden > 0) {
        echo "  … {$hidden} more in " . DC_DETAIL . "\n";
    }
    echo 'not checked: ' . implode('; ', $notChecked) . "\n";

    return $hits === [] && $check === [] && $incomplete === null ? 0 : 1;
}

if (realpath($argv[0] ?? '') === __FILE__) {
    exit(dc_main($argv));
}

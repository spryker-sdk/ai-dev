<?php

/**
 * The cleanup check for debug instrumentation: finds what the ai-runtime-debugging techniques add
 * to the project and prints each hit with file and line, or "clean". Read-only: it deletes nothing.
 *
 * Usage (from the project root):
 *   php ai-debug-cleanup.php [--paths src,tests] [--base <ref>] [--limit <n>]
 *
 * Hits:
 *   tag             a line with `[AI-DEBUG]`
 *   test-group      a line with `@group AITestCase`
 *   fallback-write  a line with `ai-debug.log` (the file_put_contents fallback; the path can be on
 *                   a line after `file_put_contents(`)
 *   logger-trait    a `LoggerTrait` line added since <base> (the diff, and new untracked files),
 *                   in a file where every logger call carries `[AI-DEBUG]` or there is none.
 *                   A file that also logs without the tag keeps its LoggerTrait; the detail file
 *                   lists it as kept.
 * Not checked (no script can see them): breakpoints set through an XDebug MCP bridge, and
 * containers started with `docker/sdk -x`.
 *
 * The scan uses `git grep` (tracked and untracked files, not ignored ones) and `git diff`; without
 * git it reads the files under the paths and skips the logger-trait check.
 * The detail goes to .ai-dev/ai-debug-cleanup.md; the script writes nothing else.
 *
 * Exit codes: 0 clean; 1 hits; 2 usage, not the project root, or none of the paths exists.
 */

declare(strict_types=1);

const DC_DETAIL = '.ai-dev/ai-debug-cleanup.md';
const DC_DEFAULT_PATHS = ['src', 'tests'];
const DC_DEFAULT_LIMIT = 20;
const DC_SKIP_DIRS = ['vendor', 'node_modules', 'Generated', 'Orm', '.git'];

/** The literal markers: marker => hit kind. */
const DC_MARKERS = ['[AI-DEBUG]' => 'tag', '@group AITestCase' => 'test-group', 'ai-debug.log' => 'fallback-write'];

const DC_HELP = <<<'HELP'
Usage (from the project root):
  php ai-debug-cleanup.php [--paths src,tests] [--base <ref>] [--limit <n>]

Finds the debug instrumentation of ai-runtime-debugging in the paths (default src, tests) and
prints each hit with file:line, or "clean". Read-only: it deletes nothing.

Hits:
  tag             a line with [AI-DEBUG]
  test-group      a line with @group AITestCase
  fallback-write  a line with ai-debug.log (the file_put_contents fallback)
  logger-trait    a LoggerTrait line added since --base (default HEAD: the uncommitted changes and
                  the new untracked files), in a file where every logger call carries [AI-DEBUG]
                  or there is none. A file that also logs without the tag keeps its LoggerTrait.
Not checked: breakpoints set through an XDebug MCP bridge; containers started with docker/sdk -x.

--base <ref>   the diff base of the logger-trait check, for example the branch point when the
               branch has commits.
--limit <n>    hits printed (default 20, 0 = all); every hit is in .ai-dev/ai-debug-cleanup.md.

Uses git grep and git diff; without git it reads the files and skips the logger-trait check.

Exit codes: 0 clean; 1 hits; 2 usage, not the project root, or none of the paths exists.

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
 * Hides values that look like a password, a token or a cookie in a printed line.
 */
function dc_redact(string $text): string
{
    $patterns = [
        '#\b([a-z][a-z0-9+.-]*://)[^/\s@]+@#i' => '$1***@',
        '/\b(gh[pousr]_|github_pat_|glpat-|xox[abprs]-|sk-)[A-Za-z0-9_-]{16,}/' => '***',
        '/\b(Bearer|Basic)\s+[A-Za-z0-9._~+\/=-]{8,}/i' => '$1 ***',
        '/\b(password|passwd|pwd|token|secret|api[_-]?key|cookie|phpsessid|session[_-]?id|authorization)(\s*=\s*)("[^"]*"|\'[^\']*\'|[^\s"\',;&)]+)/i' => '$1$2***',
        '/([\'"])(password|passwd|token|secret|api[_-]?key|cookie|authorization)\1(\s*(=>|:)\s*)([\'"])[^\'"]*\5/i' => '$1$2$1$3$5***$5',
    ];
    foreach ($patterns as $pattern => $replacement) {
        $text = (string) preg_replace($pattern, $replacement, $text);
    }

    return $text;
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
            foreach (preg_split('/\R/', $content) ?: [] as $index => $line) {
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
 * @return array{hits: list<array{file: string, line: int, kind: string, text: string}>, kept: list<string>, error: ?string}
 */
function dc_logger_trait(string $root, array $paths, string $base): array
{
    [$exit] = dc_run(['git', 'rev-parse', '--verify', '--quiet', $base . '^{commit}'], $root);
    if ($exit !== 0) {
        return ['hits' => [], 'kept' => [], 'error' => "base `{$base}` is not a commit"];
    }
    [$exit, $diff] = dc_run(array_merge(['git', 'diff', $base, '--relative', '--unified=0', '--no-color', '--no-ext-diff', '--no-renames', '--'], $paths), $root);
    if ($exit !== 0) {
        return ['hits' => [], 'kept' => [], 'error' => 'git diff could not run'];
    }
    $candidates = [];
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
            $lineNumber++;
        }
    }
    [, $untracked] = dc_run(array_merge(['git', 'ls-files', '--others', '--exclude-standard', '--'], $paths), $root);
    foreach (array_filter(explode("\n", $untracked)) as $new) {
        if (!str_ends_with($new, '.php')) {
            continue;
        }
        foreach (preg_split('/\R/', (string) @file_get_contents($root . '/' . $new)) ?: [] as $index => $line) {
            if (preg_match('/^\s*use\s+(\\\\?Spryker\\\\Shared\\\\Log\\\\)?LoggerTrait\s*;/', $line)) {
                $candidates[] = ['file' => $new, 'line' => $index + 1, 'kind' => 'logger-trait', 'text' => $line];
            }
        }
    }
    $hits = [];
    $kept = [];
    foreach ($candidates as $candidate) {
        if (dc_logs_without_tag($root . '/' . $candidate['file'])) {
            $kept[$candidate['file']] = $candidate['file'];
        } else {
            $hits[] = $candidate;
        }
    }

    return ['hits' => $hits, 'kept' => array_values($kept), 'error' => null];
}

/**
 * True when the file has a logger call without `[AI-DEBUG]` on its line or the two lines after it.
 */
function dc_logs_without_tag(string $path): bool
{
    $lines = preg_split('/\R/', (string) @file_get_contents($path)) ?: [];
    foreach ($lines as $index => $line) {
        if (!preg_match('/getLogger\s*\(/', $line)) {
            continue;
        }
        $window = implode("\n", array_slice($lines, $index, 3));
        if (stripos($window, '[AI-DEBUG]') === false) {
            return true;
        }
    }

    return false;
}

/**
 * @param list<array{file: string, line: int, kind: string, text: string}> $hits
 * @param list<string> $paths
 * @param list<string> $kept
 * @param list<string> $notChecked
 */
function dc_write_detail(string $root, array $hits, array $paths, string $scan, array $kept, array $notChecked): bool
{
    $lines = ['# ai-debug-cleanup — ' . date('Y-m-d H:i:s'), '', 'Paths: ' . implode(', ', $paths) . '. Scan: ' . $scan . '.', ''];
    if ($hits === []) {
        $lines[] = 'Result: clean — no debug instrumentation found.';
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
    if ($kept !== []) {
        $lines[] = '';
        $lines[] = 'LoggerTrait added and kept (the file also logs without the tag): ' . implode(', ', array_map(static fn (string $f): string => "`{$f}`", $kept)) . '.';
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
    for ($i = 0, $n = count($args); $i < $n; $i++) {
        $arg = $args[$i];
        if (in_array($arg, ['--help', '-h', 'help'], true)) {
            echo DC_HELP;

            return 0;
        }
        if (!in_array($arg, ['--paths', '--base', '--limit'], true)) {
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
    $kept = [];
    if ($hits === null) {
        $scan = 'the files (no git)';
        $hits = dc_grep_files($root, $existing);
        $notChecked[] = 'LoggerTrait lines added (needs git)';
    } else {
        $scan = "git grep, tracked and untracked files; LoggerTrait lines added since {$base}";
        $logger = dc_logger_trait($root, $existing, $base);
        if ($logger['error'] !== null) {
            $notChecked[] = "LoggerTrait lines added ({$logger['error']})";
        }
        $hits = array_merge($hits, $logger['hits']);
        $kept = $logger['kept'];
    }
    usort($hits, static fn (array $a, array $b): int => [$a['file'], $a['line']] <=> [$b['file'], $b['line']]);
    $written = dc_write_detail($root, $hits, $existing, $scan, $kept, $notChecked);
    $where = $written ? ' — detail ' . DC_DETAIL : ' — the detail file could not be written';
    $scope = implode(', ', array_map(static fn (string $p): string => $p . '/', $existing));
    if ($hits === []) {
        echo "ai-debug-cleanup: clean — no debug instrumentation in {$scope}{$where}\n";
    } else {
        $files = count(array_unique(array_column($hits, 'file')));
        echo 'ai-debug-cleanup: ' . count($hits) . " hit(s) in {$files} file(s){$where}\n";
        $shown = $limit === 0 ? $hits : array_slice($hits, 0, $limit);
        foreach ($shown as $hit) {
            echo "  {$hit['file']}:{$hit['line']}  {$hit['kind']}  " . dc_cut(dc_redact($hit['text'])) . "\n";
        }
        if (count($hits) > count($shown)) {
            echo '  … ' . (count($hits) - count($shown)) . ' more in ' . DC_DETAIL . "\n";
        }
    }
    if ($kept !== []) {
        echo 'kept: LoggerTrait in ' . count($kept) . " file(s) that also log without the tag\n";
    }
    echo 'not checked: ' . implode('; ', $notChecked) . "\n";

    return $hits === [] ? 0 : 1;
}

if (realpath($argv[0] ?? '') === __FILE__) {
    exit(dc_main($argv));
}

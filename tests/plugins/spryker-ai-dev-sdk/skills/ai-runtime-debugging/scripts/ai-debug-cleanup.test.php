<?php

declare(strict_types=1);

/** The scripts under test, in the plugin folder. */
const SCRIPT_DIR = __DIR__ . '/../../../../../../plugins/spryker-ai-dev-sdk/skills/ai-runtime-debugging/scripts';

/** Zero-dependency tests for ai-debug-cleanup.php: a fixture project in a temporary git repository, no Docker. Run: php tests/plugins/spryker-ai-dev-sdk/skills/ai-runtime-debugging/scripts/ai-debug-cleanup.test.php */

require SCRIPT_DIR . '/ai-debug-cleanup.php';

$failures = 0;
$count = 0;
function check(string $name, bool $ok): void
{
    global $failures, $count;
    $count++;
    echo ($ok ? "  ok   " : "  FAIL ") . $name . "\n";
    if (!$ok) {
        $failures++;
    }
}

const FIXTURES = __DIR__ . '/fixtures/ai-debug-cleanup';

/**
 * @param list<string> $args
 *
 * @return array{0: int, 1: string} exit code, combined output
 */
function cleanup(string $project, array $args = []): array
{
    $env = ['PATH' => (string) getenv('PATH'), 'HOME' => $project, 'TZ' => 'UTC', 'GIT_CONFIG_NOSYSTEM' => '1'];
    $process = proc_open(array_merge([PHP_BINARY, SCRIPT_DIR . '/ai-debug-cleanup.php'], $args), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $project, $env);
    $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return [proc_close($process), (string) $output];
}

function git(string $project, string ...$args): void
{
    $process = proc_open(array_merge(['git', '-c', 'user.name=test', '-c', 'user.email=test@example.com'], $args), [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, $project);
    proc_close($process);
}

function copyTree(string $from, string $to): void
{
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($from, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
    foreach ($it as $entry) {
        $target = $to . '/' . substr($entry->getPathname(), strlen($from) + 1);
        $entry->isDir() ? @mkdir($target, 0777, true) : copy($entry->getPathname(), $target);
    }
}

/** A fresh project: the clean fixture, committed; with $git = false, no repository. */
function project(string $name, bool $git = true): string
{
    global $tmp;
    $dir = $tmp . '/' . $name;
    mkdir($dir, 0777, true);
    copyTree(FIXTURES . '/project', $dir);
    if ($git) {
        file_put_contents($dir . '/.gitignore', ".ai-dev/\nsrc/Generated/\n");
        git($dir, 'init', '-q');
        git($dir, 'add', '.');
        git($dir, 'commit', '-q', '-m', 'fixture');
    }

    return $dir;
}

/**
 * @return list<string> the printed hit lines, `<file>:<line> <kind>`
 */
function hits(string $out): array
{
    preg_match_all('/^  (\S+:\d+)  (\S+)  /m', $out, $m, PREG_SET_ORDER);

    return array_map(static fn (array $h): string => $h[1] . ' ' . $h[2], $m);
}

function snapshot(string $dir): string
{
    $sums = [];
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $entry) {
        $path = $entry->getPathname();
        if (!str_contains($path, '/.git/') && !str_contains($path, '/.ai-dev/')) {
            $sums[] = substr($path, strlen($dir)) . ' ' . md5_file($path);
        }
    }
    sort($sums);

    return implode("\n", $sums);
}

$tmp = sys_get_temp_dir() . '/ai-debug-cleanup-test-' . getmypid();
@mkdir($tmp, 0777, true);

// --- clean ---
$p = project('clean');
[$code, $out] = cleanup($p);
check('clean project: exit 0, "clean"', $code === 0 && str_contains($out, 'ai-debug-cleanup: clean — no debug instrumentation in src/, tests/'));
check('clean project: the detail file says clean', str_contains((string) @file_get_contents($p . '/.ai-dev/ai-debug-cleanup.md'), 'Result: clean'));
check('the not-checked items are printed', str_contains($out, 'not checked: breakpoints set through an XDebug MCP bridge; containers started with docker/sdk -x'));

// --- instrumented ---
$q = project('instrumented');
copyTree(FIXTURES . '/instrumented', $q);
$before = snapshot($q);
[$code, $out] = cleanup($q);
$expected = [
    'src/Pyz/Zed/Bar/Business/BarImporter.php:14 tag',
    'src/Pyz/Zed/Baz/Business/BazReader.php:5 logger-trait',
    'src/Pyz/Zed/Baz/Business/BazReader.php:9 logger-trait',
    'src/Pyz/Zed/Baz/Business/BazReader.php:14 tag',
    'src/Pyz/Zed/Foo/Business/FooFacade.php:6 logger-trait',
    'src/Pyz/Zed/Foo/Business/FooFacade.php:11 logger-trait',
    'src/Pyz/Zed/Foo/Business/FooFacade.php:15 tag',
    'src/Pyz/Zed/Foo/Business/FooFacade.php:19 fallback-write',
    'tests/PyzTest/Zed/Foo/Business/FooFacadeTest.php:15 test-group',
];
check('instrumented: exit 1, 9 hits in 4 files', $code === 1 && str_contains($out, '9 hit(s) in 4 file(s) — detail .ai-dev/ai-debug-cleanup.md'));
check('instrumented: each hit with file:line and kind, in file order', hits($out) === $expected);
check('the fallback write is found when the path is on the line after file_put_contents(', in_array('src/Pyz/Zed/Foo/Business/FooFacade.php:19 fallback-write', hits($out), true));
check('a tag on the line after getLogger() still marks the logger call as debug (new untracked file)', in_array('src/Pyz/Zed/Baz/Business/BazReader.php:5 logger-trait', hits($out), true));
check('a committed LoggerTrait is not a hit', !str_contains($out, 'BarImporter.php:5') && !str_contains($out, 'BarImporter.php:9'));
check('a token value in a hit line is printed as ***', str_contains($out, 'token=***') && !str_contains($out, 'abcd1234secret'));
// the redaction table of rl_clean() in run-log.php: dc_redact() hides the same values
foreach (require __DIR__ . '/../../spryker-customization/scripts/fixtures/redaction-cases.php' as $case => [$input, $hidden, $kept]) {
    $clean = dc_redact($input);
    $ok = true;
    foreach ($hidden as $value) {
        $ok = $ok && !str_contains($clean, $value);
    }
    foreach ($kept as $value) {
        $ok = $ok && str_contains($clean, $value);
    }
    check("dc_redact: {$case}" . ($ok ? '' : " → {$clean}"), $ok);
}
$detail = (string) file_get_contents($q . '/.ai-dev/ai-debug-cleanup.md');
check('the detail file lists every hit, no secret', substr_count($detail, "\n| `") === 9 && !str_contains($detail, 'abcd1234secret'));
check('read-only: no project file changed', snapshot($q) === $before);
[$code, $out] = cleanup($q, ['--limit', '3']);
check('--limit 3: three hit lines and the rest in the file', $code === 1 && count(hits($out)) === 3 && str_contains($out, '… 6 more in .ai-dev/ai-debug-cleanup.md'));
[$code, $out] = cleanup($q, ['--paths', 'tests']);
check('--paths tests: only the test group', $code === 1 && hits($out) === ['tests/PyzTest/Zed/Foo/Business/FooFacadeTest.php:15 test-group']);

// --- staged changes and --base ---
git($q, 'add', '.');
[$code, $out] = cleanup($q);
check('staged changes count the same (diff against HEAD)', $code === 1 && hits($out) === $expected);
git($q, 'commit', '-q', '-m', 'instrumented');
[$code, $out] = cleanup($q);
check('after a commit: the markers stay, the added LoggerTrait lines leave the diff', $code === 1 && count(hits($out)) === 5 && !str_contains($out, 'logger-trait'));
[$code, $out] = cleanup($q, ['--base', 'HEAD~1']);
check('--base HEAD~1: the LoggerTrait lines of the branch are hits again', $code === 1 && hits($out) === $expected);
[$code, $out] = cleanup($q, ['--base', 'no-such-ref']);
check('a base that is not a commit: the logger check is reported not checked', $code === 1 && str_contains($out, 'LoggerTrait lines and log writes added (base `no-such-ref` is not a commit)'));
[$code, $out] = cleanup($p, ['--base', 'no-such-ref']);
check('no hit and a base that is not a commit: exit 1, "incomplete" with the check and the reason, never "clean"', $code === 1 && !str_contains($out, 'ai-debug-cleanup: clean')
    && str_contains($out, 'ai-debug-cleanup: incomplete — the LoggerTrait check could not run (base `no-such-ref` is not a commit); no other hit in src/, tests/')
    && str_contains((string) file_get_contents($p . '/.ai-dev/ai-debug-cleanup.md'), 'Result: incomplete — the LoggerTrait check could not run (base `no-such-ref` is not a commit)'));

// --- LoggerTrait added in a file that also logs without the tag: to check ---
$u = project('untagged');
copyTree(FIXTURES . '/untagged', $u);
[$code, $out] = cleanup($u);
$facade = 'src/Pyz/Zed/Foo/Business/FooFacade.php';
check('an untagged debug log with an added LoggerTrait: exit 1, never "clean"', $code === 1 && !str_contains($out, 'ai-debug-cleanup: clean') && str_contains($out, 'ai-debug-cleanup: no hit, 1 file(s) to check'));
check('to check: the heading, the added LoggerTrait lines and the untagged call with file:line', str_contains($out, 'TO CHECK — LoggerTrait added in a file that also logs without [AI-DEBUG]')
    && str_contains($out, "  {$facade}:6  logger-trait  use Spryker\\Shared\\Log\\LoggerTrait;") && str_contains($out, "  {$facade}:11  logger-trait  use LoggerTrait;")
    && str_contains($out, "  {$facade}:15  logger-call  \$this->getLogger()->info('checking the id'"));
check('to check: the detail file has the section', str_contains((string) file_get_contents($u . '/.ai-dev/ai-debug-cleanup.md'), "## To check: LoggerTrait added") && str_contains((string) file_get_contents($u . '/.ai-dev/ai-debug-cleanup.md'), "`{$facade}:15` | logger-call"));
[$code, $out] = cleanup($u, ['--limit', '2']);
check('--limit counts the lines to check too', $code === 1 && substr_count($out, "\n  src/") === 2 && str_contains($out, '… 1 more in .ai-dev/ai-debug-cleanup.md'));
git($u, 'add', '.');
git($u, 'commit', '-q', '-m', 'debug');
[$code, $out] = cleanup($u, ['--base', 'HEAD~1']);
check('after a commit, --base: the same file to check', $code === 1 && str_contains($out, '1 file(s) to check') && str_contains($out, "{$facade}:15  logger-call"));
[$code, $out] = cleanup($u, ['--base', 'HEAD~1', '--keep', $facade]);
check('--keep <file>: exit 0, clean, the file named', $code === 0 && str_contains($out, 'clean — no debug instrumentation in src/, tests/; 1 file(s) named in --keep') && !str_contains($out, 'TO CHECK'));
check('--keep: the detail file names the file', str_contains((string) file_get_contents($u . '/.ai-dev/ai-debug-cleanup.md'), "Named in --keep (LoggerTrait and log lines are part of the feature): `{$facade}`"));
[$code, $out] = cleanup($u, ['--base', 'HEAD~1', '--keep', 'src/Other.php']);
check('--keep of another file: still to check', $code === 1 && str_contains($out, '1 file(s) to check'));

$q2 = project('keep-with-hits');
copyTree(FIXTURES . '/instrumented', $q2);
copyTree(FIXTURES . '/untagged', $q2);
file_put_contents($q2 . '/' . $facade, str_replace("        return \$this", "        \$this->getLogger()->info('[AI-DEBUG] still here');\n\n        return \$this", (string) file_get_contents($q2 . '/' . $facade)));
[$code, $out] = cleanup($q2, ['--keep', $facade]);
check('--keep does not hide a tagged line of the file', $code === 1 && str_contains($out, "{$facade}:17  tag") && !str_contains($out, "TO CHECK"));

// --- a feature that logs on purpose ---
$f = project('feature');
copyTree(FIXTURES . '/feature', $f);
[$code, $out] = cleanup($f);
check('a feature adds LoggerTrait and an untagged log: to check, exit 1', $code === 1 && str_contains($out, '1 file(s) to check') && str_contains($out, 'logger-call'));
[$code, $out] = cleanup($f, ['--keep', './src/Pyz/Zed/Foo/Business/FooFacade.php']);
check('the same with --keep (./ prefix accepted): clean, exit 0', $code === 0 && str_contains($out, 'clean'));
$l = project('logging-change');
copyTree(FIXTURES . '/logging-change', $l);
[$code, $out] = cleanup($l);
check('a committed LoggerTrait, a new untagged log line, no trait change: clean, exit 0, nothing to check', $code === 0 && str_contains($out, 'ai-debug-cleanup: clean') && !str_contains($out, 'TO CHECK'));

// --- .log writes on added lines ---
$w = project('log-write');
mkdir($w . '/src/Pyz/Zed/Log', 0777, true);
mkdir($w . '/vendor/acme/lib', 0777, true);
$committed = "<?php\n\nfile_put_contents('/data/data/logs/import.log', \$row, FILE_APPEND);\n";
file_put_contents($w . '/src/Pyz/Zed/Log/Committed.php', $committed);
git($w, 'add', '.');
git($w, 'commit', '-q', '-m', 'a feature log write');
file_put_contents($w . '/src/Pyz/Zed/Log/Committed.php', $committed . "\nfile_put_contents('/data/data/export.json', \$json);\nerror_log('reached');\n");
file_put_contents($w . '/src/Pyz/Zed/Log/Trace.php', "<?php\n\nfile_put_contents(\n    '/data/data/tmp/trace-' . getmypid() . '.log',\n    \$line,\n    FILE_APPEND\n);\nerror_log(\$message, 3, '/data/data/tmp/trace.log');\n");
file_put_contents($w . '/vendor/acme/lib/Lib.php', "<?php\nfile_put_contents('/tmp/lib.log', \$x, FILE_APPEND);\n");
[$code, $out] = cleanup($w, ['--paths', 'src,vendor']);
check('an added file_put_contents .log write with FILE_APPEND and an error_log type 3: log-write hits, exit 1', $code === 1
    && hits($out) === ['src/Pyz/Zed/Log/Trace.php:3 log-write', 'src/Pyz/Zed/Log/Trace.php:8 log-write']);
check('no log-write hit: a committed write, a write without .log and FILE_APPEND, error_log without a file, a vendor file', preg_match('#^  (src/Pyz/Zed/Log/Committed\.php|vendor/)#m', $out) === 0);

// --- ignored files ---
mkdir($l . '/src/Generated/Shared', 0777, true);
file_put_contents($l . '/src/Generated/Shared/X.php', "<?php // [AI-DEBUG] generated\n");
[$code] = cleanup($l);
check('a file git ignores is not scanned', $code === 0);

// --- no git ---
$n = project('no-git', false);
copyTree(FIXTURES . '/instrumented', $n);
[$code, $out] = cleanup($n);
check('without git: the markers are found, the logger check is not checked', $code === 1 && count(hits($out)) === 5 && str_contains($out, 'LoggerTrait lines and log writes added (needs git)')
    && str_contains($out, '; incomplete — the LoggerTrait check could not run (needs git)'));
$n2 = project('no-git-clean', false);
[$code, $out] = cleanup($n2);
check('without git and no hit: exit 1, "incomplete", never "clean"', $code === 1 && str_contains($out, 'ai-debug-cleanup: incomplete — the LoggerTrait check could not run (needs git)') && !str_contains($out, 'ai-debug-cleanup: clean'));
file_put_contents($n2 . '/src/Utf8.php', "<?php\n// ✅ Å checked\n// [AI-DEBUG] here\n");
[$code, $out] = cleanup($n2);
check('a UTF-8 character with byte 0x85 (✅, Å) does not split a line: the tag is on line 3', in_array('src/Utf8.php:3 tag', hits($out), true));

// --- errors and help ---
[$code, $out] = cleanup($tmp);
check('not the project root: exit 2', $code === 2 && str_contains($out, 'project root'));
[$code, $out] = cleanup($p, ['--paths', 'nowhere']);
check('none of the paths exists: exit 2', $code === 2 && str_contains($out, 'None of the paths exists'));
[$code] = cleanup($p, ['--paths', '../x']);
check('a path outside the project: exit 2', $code === 2);
[$code] = cleanup($p, ['--limit', 'many']);
check('--limit not a number: exit 2', $code === 2);
[$code] = cleanup($p, ['--delete']);
check('an unknown argument: exit 2', $code === 2);
[$code, $out] = cleanup($p, ['--help']);
check('--help: exit 0, the kinds and the exit codes', $code === 0 && str_contains($out, 'fallback-write') && str_contains($out, 'Exit codes'));

// --- the script deletes nothing: no write call outside the detail file ---
$calls = [];
$strings = [];
foreach (token_get_all((string) file_get_contents(SCRIPT_DIR . '/ai-debug-cleanup.php')) as $token) {
    if (is_array($token) && $token[0] === T_STRING) {
        $calls[] = strtolower($token[1]);
    } elseif (is_array($token) && $token[0] === T_CONSTANT_ENCAPSED_STRING) {
        $strings[] = trim($token[1], '\'"');
    }
}
$writes = array_intersect($calls, ['file_put_contents', 'fwrite', 'unlink', 'rename', 'rmdir', 'copy', 'touch', 'fopen']);
$source = (string) file_get_contents(SCRIPT_DIR . '/ai-debug-cleanup.php');
check('read-only by construction: one file_put_contents (the detail), fwrite to STDERR only, no unlink or rename, no git checkout', ($writes === [] ? [] : array_keys(array_count_values($writes))) == ['file_put_contents', 'fwrite']
    && array_count_values($writes)['file_put_contents'] === 1 && substr_count($source, 'fwrite(') === substr_count($source, 'fwrite(STDERR,')
    && !in_array('checkout', $strings, true) && !in_array('rm', $strings, true) && !in_array('reset', $strings, true));

$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
foreach ($it as $entry) {
    $entry->isDir() && !$entry->isLink() ? @rmdir($entry->getPathname()) : @unlink($entry->getPathname());
}
@rmdir($tmp);

echo "\n{$count} checks, {$failures} failed\n";
exit($failures === 0 ? 0 : 1);

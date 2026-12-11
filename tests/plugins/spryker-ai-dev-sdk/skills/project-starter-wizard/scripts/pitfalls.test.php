<?php

declare(strict_types=1);

/** The scripts under test, in the plugin folder. */
const SCRIPT_DIR = __DIR__ . '/../../../../../../plugins/spryker-ai-dev-sdk/skills/project-starter-wizard/scripts';

/** Zero-dependency tests for pitfalls.php. Run: php tests/plugins/spryker-ai-dev-sdk/skills/project-starter-wizard/scripts/pitfalls.test.php */

require SCRIPT_DIR . '/pitfalls.php';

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

/**
 * @return array{0: int, 1: string} exit code, combined output
 */
function pitfalls(string $cwd, array $args): array
{
    $process = proc_open(array_merge([PHP_BINARY, SCRIPT_DIR . '/pitfalls.php'], $args), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cwd);
    $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return [proc_close($process), (string) $output];
}

$tmp = sys_get_temp_dir() . '/pitfalls_' . getmypid();
@mkdir($tmp, 0777, true);
$tmp = (string) realpath($tmp);
$catalog = __DIR__ . '/fixtures/pitfalls/catalog.md';

// --- the parser, on the fixture catalog ---
$sections = pf_load($catalog);
check('sections: Contents and the introduction are skipped', array_column($sections, 'title') === ['Boot aborts', 'Data import']);
check('entries: a table row (not its header or separator) and the list items', count($sections[0]['entries']) === 3 && count($sections[1]['entries']) === 2);
check('entry: a table row takes its first cell as the title and its marker list', $sections[0]['entries'][0]['title'] === '`port is already allocated`' && $sections[0]['entries'][0]['markers'] === ['port is already allocated', 'address already in use']);
check('entry: a list item takes its bold text as the title', $sections[1]['entries'][0]['title'] === 'The named importer is not the culprit.');
check('entry: an indented continuation line belongs to the entry', str_contains($sections[1]['entries'][0]['text'], 'A continuation line'));
check('entry: the line number in the catalog', $sections[1]['entries'][0]['line'] === 21);
check('plain text: the marker is removed', !str_contains(pf_plain($sections[1]['entries'][0]['text']), 'sig:'));
file_put_contents($tmp . '/utf8.md', "## Ström\n- **Check ✅ Århus.** Fix it. <!-- sig: Århus -->\n");
$utf8 = pf_load($tmp . '/utf8.md');
check('parser: "✅" and "Å" (byte 0x85) stay inside their line', count($utf8[0]['entries'] ?? []) === 1 && str_contains($utf8[0]['entries'][0]['text'], 'Check ✅ Århus.') && $utf8[0]['entries'][0]['markers'] === ['Århus']);

// --- matching ---
$lines = static fn (string $text): array => validate_clean_log($text);
$m = pf_match($sections, $lines("noise\nERROR: Bind for 0.0.0.0:80 failed: port \e[1mis already\e[22m allocated\n"));
check('match: a marker inside a line split by ANSI sequences', count($m) === 1 && $m[0]['section'] === 'Boot aborts' && $m[0]['at']['line'] === 2);
$m = pf_match($sections, $lines("Overall Import status: \e[31mFailed\e[39m"));
check('match: `*` stands for any text inside the line', count($m) === 1 && $m[0]['entry']['title'] === 'Wildcard signature.');
check('match: `*` does not span two lines', pf_match($sections, $lines("Overall Import status:\nFailed")) === []);
$m = pf_match($sections, $lines("In Process.php line 1204:\n  The process exceeded the timeout of 600 seconds.\nCall to a member function getId() on null"));
check('match: ranked by the number of fragments, then file order', count($m) === 2 && $m[0]['entry']['title'] === 'Timeout in the build phase.' && count($m[0]['fragments']) === 2);
check('match: case-insensitive', count(pf_match($sections, $lines('PORT IS ALREADY ALLOCATED'))) === 1);
check('match: whitespace runs in a fragment match any whitespace', count(pf_match($sections, $lines("port   is\talready allocated"))) === 1);
check('match: the introduction marker outside a section never matches', pf_match($sections, $lines('introduction')) === []);
$m = pf_match($sections, $lines('quiet failure'), 'quiet failure');
check('text search: a short error text matches an entry that contains it', count($m) === 1 && $m[0]['entry']['title'] === 'An entry without a marker.');

// --- the real catalog: every marker is a valid expression, the known signatures land in the right section ---
$real = pf_load(PF_FILE);
$markers = 0;
$bad = [];
foreach ($real as $section) {
    foreach ($section['entries'] as $entry) {
        foreach ($entry['markers'] as $fragment) {
            $markers++;
            if (@preg_match(pf_fragment_regex($fragment), '') === false) {
                $bad[] = $fragment;
            }
        }
    }
}
check('pitfalls.md: markers present, each one compiles', $markers > 20 && $bad === []);
check('pitfalls.md: the format of the markers is stated at the top', str_contains((string) file_get_contents(PF_FILE), '<!-- sig: <fragment> | <fragment> -->'));
$expect = [
    'IndexFormatTooOldException: Format version is not supported, created with Lucene 8.x' => 'Cross-cutting (any step)',
    'tcgetattr/ioctl: Operation not supported on socket' => 'Cross-cutting (any step)',
    'Bind for 0.0.0.0:443 failed: port is already allocated' => 'Boot aborts — environment limits',
    'The process "vendor/bin/console frontend:zed:build" exceeded the timeout of 600 seconds.' => 'Boot aborts — build phase',
    'Overall Import status: Failed' => 'Boot aborts — data import',
    'Unable to parse URI: https:///oauth/token' => 'Codebase & tests (configure-codebase)',
    'spawn Xvfb ENOENT' => 'E2E / Cypress (cypress-migration)',
    'Could not find store by name "FR"' => 'Boot aborts — data import',
    'Could not find currency by code "CAD"' => 'Project data (project-data)',
    'Command install finished in 412.5s, exit code: 137' => 'Boot aborts — environment limits',
    'the input device is not a TTY' => 'Post-boot — read-model / recovery / iteration ladder',
];
foreach ($expect as $error => $sectionStart) {
    $hit = pf_match($real, validate_clean_log($error));
    check("pitfalls.md: \"{$error}\" → {$sectionStart}", $hit !== [] && str_starts_with($hit[0]['section'], $sectionStart));
}

// --- the command line ---
[$code, $out] = pitfalls($tmp, ['--file', $catalog, 'Error: port is already allocated']);
check('CLI text: exit 0, the section, the entry without its marker', $code === 0 && str_contains($out, '[Boot aborts]') && str_contains($out, 'the developer stops it') && !str_contains($out, 'sig:'));
check('CLI text: a table row is printed under its header row', str_contains($out, "| Signature | Cause | Fix |\n| `port is already allocated`"));
check('table rows: no marker holds a `|` (it would split the cell)', preg_match('/^\|.*<!--\s*sig:[^>]*\|[^>]*-->/m', (string) file_get_contents(PF_FILE)) === 0);
$bootLog = "a\r\nIn Process.php line 1\r\nexceeded the timeout\r\nOverall Import status: Failed\r\nCall to x() on null\r\n";
mkdir($tmp . '/no-project');
file_put_contents($tmp . '/no-project/boot.log', $bootLog);
[$code, $out] = pitfalls($tmp . '/no-project', ['--file', $catalog, '--log', 'boot.log', '--limit', '1']);
check('CLI outside a project root (no composer.json): every match printed, no detail file', $code === 0 && str_contains($out, '3 entries match in pitfalls.md:') && !str_contains($out, 'the first') && substr_count($out, "\n[") + (str_starts_with($out, '[') ? 1 : 0) === 3 && !file_exists($tmp . '/no-project/.ai-dev'));
file_put_contents($tmp . '/composer.json', "{}\n");
file_put_contents($tmp . '/boot.log', $bootLog);
[$code, $out] = pitfalls($tmp, ['--file', $catalog, '--log', 'boot.log', '--limit', '1']);
check('CLI --log: the earliest matching log line, one entry shown, the rest named', $code === 0 && str_contains($out, 'boot.log line 2') && str_contains($out, '3 entries match') && str_contains($out, '.ai-dev/pitfalls/match.md'));
check('CLI --log: every match is written to .ai-dev/pitfalls/match.md', substr_count((string) @file_get_contents($tmp . '/.ai-dev/pitfalls/match.md'), "\n[") + (str_starts_with((string) @file_get_contents($tmp . '/.ai-dev/pitfalls/match.md'), '[') ? 1 : 0) >= 2);
[$code, $out] = pitfalls($tmp, ['--file', $catalog, 'nothing like this']);
check('CLI no match: exit 1, "no match" and the section list, not the file', $code === 1 && str_contains($out, 'no match') && str_contains($out, 'Data import (2)') && !str_contains($out, 'the developer stops it'));
[$code, $out] = pitfalls($tmp, ['--file', $catalog, '--section', 'data']);
check('CLI --section: a unique part of the heading prints the section without markers', $code === 0 && str_starts_with($out, '## Data import') && str_contains($out, 'An entry without a marker') && !str_contains($out, 'sig:'));
[$code, $out] = pitfalls($tmp, ['--file', $catalog, '--section', 'o']);
check('CLI --section: an ambiguous name lists the candidates, exit 1', $code === 1 && str_contains($out, 'several sections'));
[$code, $out] = pitfalls($tmp, ['--file', $catalog, '--sections']);
check('CLI --sections: headings with entry counts', $code === 0 && str_contains($out, 'Boot aborts (3)'));
[$code] = pitfalls($tmp, ['--log', 'missing.log']);
check('CLI --log on a missing file: exit 2', $code === 2);
[$code, $out] = pitfalls($tmp, ['--help']);
check('CLI --help: exit 0, the modes and exit codes', $code === 0 && str_contains($out, '--section') && str_contains($out, 'Exit codes'));
[$code] = pitfalls($tmp, []);
check('CLI without arguments: exit 2', $code === 2);
[$code, $out] = pitfalls($tmp, ['--file', $catalog, 'port is already allocated', '--limit', 'abc']);
check('CLI --limit abc: exit 2, a usage message, no entry', $code === 2 && str_contains($out, '--limit') && str_contains($out, 'abc') && !str_contains($out, 'the developer stops it'));
[$code] = pitfalls($tmp, ['--file', $catalog, 'port is already allocated', '--limit', '-1']);
check('CLI --limit -1: exit 2', $code === 2);

$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
foreach ($it as $entry) {
    $entry->isDir() ? @rmdir($entry->getPathname()) : @unlink($entry->getPathname());
}
@rmdir($tmp);

echo "\n{$count} checks, {$failures} failed\n";
exit($failures === 0 ? 0 : 1);

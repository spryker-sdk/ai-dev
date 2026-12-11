<?php

declare(strict_types=1);

/** The scripts under test, in the plugin folder. */
const SCRIPT_DIR = __DIR__ . '/../../../../../../plugins/spryker-ai-dev-sdk/skills/spryker-customization/scripts';

/** Zero-dependency tests for run-log.php: a temporary project, fixture run folders, no Docker. Run: php tests/plugins/spryker-ai-dev-sdk/skills/spryker-customization/scripts/run-log.test.php */

require SCRIPT_DIR . '/run-log.php';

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

const FIXTURES = __DIR__ . '/fixtures/run-log';
const LINE = '/^\[\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\] /';

/**
 * @param list<string> $args
 *
 * @return array{0: int, 1: string} exit code, combined output
 */
function rl(string $project, array $args): array
{
    $env = ['PATH' => (string) getenv('PATH'), 'HOME' => $project, 'TZ' => 'UTC'];
    $process = proc_open(array_merge([PHP_BINARY, SCRIPT_DIR . '/run-log.php'], $args), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $project, $env);
    $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return [proc_close($process), (string) $output];
}

function project(string $name): string
{
    global $tmp;
    $dir = $tmp . '/' . $name;
    mkdir($dir, 0777, true);
    file_put_contents($dir . '/composer.json', "{}\n");

    return $dir;
}

/**
 * @return list<string>
 */
function logLines(string $project, string $run): array
{
    return array_values(array_filter(explode("\n", (string) file_get_contents($project . '/.ai-dev/' . $run . '/run.log')), static fn (string $l): bool => $l !== ''));
}

function lastLine(string $project, string $run): string
{
    $lines = logLines($project, $run);

    return (string) preg_replace(LINE, '', $lines[count($lines) - 1] ?? '');
}

function decisions(string $project, string $run): string
{
    return (string) file_get_contents($project . '/.ai-dev/' . $run . '/decisions.md');
}

$tmp = sys_get_temp_dir() . '/run-log-test-' . getmypid();
@mkdir($tmp, 0777, true);
$c = 'spryker-customization/price-badge';
$b = 'spryker-bugfix/CC-1234';

// --- init ---
$p = project('customization');
[$code, $out] = rl($p, ['init', $c]);
check('customization init without --title: exit 2, nothing created', $code === 2 && str_contains($out, '--title') && !is_dir($p . '/.ai-dev'));
[$code, $out] = rl($p, ['init', $c, '--title', 'Shoppers see a price badge on the product page']);
check('customization init: exit 0, folder, run.log, decisions.md', $code === 0 && str_contains($out, '(new)') && is_file($p . "/.ai-dev/{$c}/run.log") && is_file($p . "/.ai-dev/{$c}/decisions.md"));
check('customization decisions.md starts with the title and status header', str_starts_with(decisions($p, $c), "title: Shoppers see a price badge on the product page\nstatus: in-progress\n"));
check('customization decisions.md has the OPEN QUESTIONS / RISKS section', str_contains(decisions($p, $c), "\n## OPEN QUESTIONS / RISKS\n"));
check('customization init writes .ai-dev/.gitignore `*`, not the project .gitignore', file_get_contents($p . '/.ai-dev/.gitignore') === "*\n" && !is_file($p . '/.gitignore'));
file_put_contents($p . "/.ai-dev/{$c}/run.log", "[2026-01-01 00:00:00] STEP 0 — setup decisions | END quality bar = PoC\n");
[$code, $out] = rl($p, ['init', $c]);
check('init again: exit 0, keeps the files, reports the state', $code === 0 && str_contains($out, '(exists)') && str_contains($out, 'nothing — every file exists') && str_contains($out, '1 line(s), status: in-progress') && count(logLines($p, $c)) === 1);
[$code, $out] = rl($p, ['init', 'spryker-customization/../x', '--title', 't']);
check('a run id with .. or a slash: exit 2', $code === 2);
[$code, $out] = rl($p, ['init', 'other-skill/x']);
check('another skill: exit 2', $code === 2 && str_contains($out, 'spryker-customization/<feature-slug>'));
[$code, $out] = rl($p, ['init', '.ai-dev/' . $c . '/']);
check('the run as .ai-dev/<run>/ path is accepted', $code === 0 && str_contains($out, '(exists)'));

// --- step ---
[$code, $out] = rl($p, ['step', $c, '4', 'edit', 'start']);
check('step start: `STEP 4 — edit | START`', $code === 0 && lastLine($p, $c) === 'STEP 4 — edit | START' && preg_match(LINE, logLines($p, $c)[1]) === 1);
[$code, $out] = rl($p, ['step', $c, '4', 'edit', 'end', '6 files touched (3 new, 3 modified)']);
check('step end: `| END <outcome>`, no copy of the line printed by default', $code === 0 && lastLine($p, $c) === 'STEP 4 — edit | END 6 files touched (3 new, 3 modified)' && $out === '');
[$code, $out] = rl($p, ['step', $c, '4', 'edit', 'probe', 'cache warm', '--verbose']);
check('--verbose: the `logged:` line', $code === 0 && str_contains($out, 'logged: STEP 4 — edit | probe cache warm'));
[$code, $out] = rl($p, ['step', $c, '4', 'edit', 'end']);
check('step end without the outcome: exit 2, nothing written', $code === 2 && count(logLines($p, $c)) === 4);
[$code, $out] = rl($p, ['step', $c, '4', 'T3', 'start']);
check('a task boundary: `STEP 4 — T3 | START`', $code === 0 && lastLine($p, $c) === 'STEP 4 — T3 | START');
[$code] = rl($p, ['step', $c, '0c', 'PRD source', 'end', 'no PRD']);
check('step number with a letter (0c)', $code === 0 && lastLine($p, $c) === 'STEP 0c — PRD source | END no PRD');
[$code] = rl($p, ['step', $c, 'four', 'edit', 'start']);
check('a step number that is not a number: exit 2', $code === 2);
[$code] = rl($p, ['step', $c, '4', 'a | b', 'start']);
check('a step name with `|`: exit 2', $code === 2);
[$code] = rl($p, ['step', $c, '3', 'research', 'end', "agent=pricing\nseam confirmed between the price and subtotal plugins\n- OPEN: a live-behaviour change"]);
$lines = logLines($p, $c);
check('a multi-line text: the first line on the event line, then `  - <line>` lines', $code === 0 && str_ends_with($lines[count($lines) - 3], 'STEP 3 — research | END agent=pricing')
    && preg_match('/^\[[^\]]+\]   - seam confirmed/', $lines[count($lines) - 2]) === 1 && preg_match('/^\[[^\]]+\]   - OPEN: a live-behaviour change$/', $lines[count($lines) - 1]) === 1);
[$code] = rl($p, ['step', $c, '0', 'phases', 'ON:', 'intake+plan, branch+edit']);
check('another event word is written as given', $code === 0 && lastLine($p, $c) === 'STEP 0 — phases | ON: intake+plan, branch+edit');

// --- iter ---
[$code, $out] = rl($p, ['iter', $c, '3', 'still red → iter=2']);
check('iter: `STEP 7 — self-correct iter=1 AC=3 | END …`', $code === 0 && lastLine($p, $c) === 'STEP 7 — self-correct iter=1 AC=3 | END still red → iter=2' && str_contains($out, 'iteration 1 on AC 3'));
[$code] = rl($p, ['iter', $c, '3', 'still red → iter=3']);
[$code2] = rl($p, ['iter', $c, '5', 'green']);
check('iter counts per AC', $code === 0 && $code2 === 0 && str_contains(implode("\n", logLines($p, $c)), 'iter=2 AC=3 | END still red → iter=3') && lastLine($p, $c) === 'STEP 7 — self-correct iter=1 AC=5 | END green');
for ($i = 3; $i <= 9; $i++) {
    rl($p, ['iter', $c, '3', "still red → iter=" . ($i + 1)]);
}
[$code, $out] = rl($p, ['iter', $c, '3', 'still red']);
check('iter 10 on one AC: written, exit 1, the failsafe', $code === 1 && str_contains(lastLine($p, $c), 'iter=10 AC=3') && str_contains($out, 'failsafe: iteration 10 on AC 3'));
$ap = project('ac-label');
$ar = 'spryker-customization/ac-label';
rl($ap, ['init', $ar, '--title', 'AC label']);
rl($ap, ['iter', $ar, '3', 'red']);
rl($ap, ['iter', $ar, 'AC3', 'red']);
[$code, $out] = rl($ap, ['iter', $ar, '03', 'red']);
check('iter: `3`, `AC3` and `03` are one counter, written as AC=3', $code === 0 && str_contains($out, 'iteration 3 on AC 3') && lastLine($ap, $ar) === 'STEP 7 — self-correct iter=3 AC=3 | END red'
    && substr_count(implode("\n", logLines($ap, $ar)), ' AC=3 |') === 3);
rl($ap, ['step', $ar, '1', 'acceptance criteria', 'end', 'ACs=1']);
rl($ap, ['step', $ar, '6', 'verify AC=AC01', 'end', 'PASS screenshot ok']);
[$code, $out] = rl($ap, ['status', $ar, 'checked']);
check('status checked: a verdict for `verify AC=AC01` counts for AC 1', $code === 0);

// --- decision, status, note ---
[$code, $out] = rl($p, ['decision', $c, "Extended the existing price expander rather than adding a plugin\nalternatives: a new plugin — rejected, the chain already runs it"]);
$d = decisions($p, $c);
check('decision: a bullet above OPEN QUESTIONS / RISKS, continuation indented, nothing printed', $code === 0 && $out === '' && str_contains($d, "- Extended the existing price expander rather than adding a plugin\n  alternatives: a new plugin — rejected, the chain already runs it\n\n## OPEN QUESTIONS / RISKS")
    && lastLine($p, $c) === 'DECISION Extended the existing price expander rather than adding a plugin');
rl($p, ['decision', $c, 'Second decision']);
check('a second decision follows the first, no blank line between', str_contains(decisions($p, $c), "already runs it\n- Second decision\n\n## OPEN"));
[$code] = rl($p, ['decision', $c, 'Overruled the architect warning: the predicted failure is a 500 on checkout', '--open']);
rl($p, ['decision', $c, 'PoC shortcut: hardcoded threshold', '--open']);
$d = decisions($p, $c);
check('decision --open: bullets at the end of OPEN QUESTIONS / RISKS, an OPEN line', $code === 0 && str_ends_with($d, "## OPEN QUESTIONS / RISKS\n\n- Overruled the architect warning: the predicted failure is a 500 on checkout\n- PoC shortcut: hardcoded threshold\n")
    && lastLine($p, $c) === 'OPEN PoC shortcut: hardcoded threshold');
[$code] = rl($p, ['status', $c, 'built']);
check('status built without a refresh END with exit 0: exit 2', $code === 2);
rl($p, ['step', $c, '5', 'refresh', 'end', 'exit 0']);
[$code, $out] = rl($p, ['status', $c, 'built']);
check('status built: the header line, a STATUS line', $code === 0 && str_contains(decisions($p, $c), "\nstatus: built\n") && lastLine($p, $c) === 'STATUS built' && str_contains($out, '(was in-progress)'));
[$code] = rl($p, ['status', $c, 'partly: AC 3 still red']);
check('status `partly: <what>`', $code === 0 && str_contains(decisions($p, $c), "\nstatus: partly: AC 3 still red\n"));
[$code] = rl($p, ['status', $c, 'done']);
[$code2] = rl($p, ['status', $c, 'partly:']);
check('a status outside the list, or partly without the text: exit 2', $code === 2 && $code2 === 2 && str_contains(decisions($p, $c), 'status: partly: AC 3 still red'));
[$code, $out] = rl($p, ['note', $c, 'stopped by the user at the plan gate']);
check('note: `NOTE <text>`', $code === 0 && lastLine($p, $c) === 'NOTE stopped by the user at the plan gate');

// --- secrets ---
[$code, $out] = rl($p, ['note', $c, 'remote https://deploy:s3cr3tpass@git.example.com/shop.git token=abc123def password: "x" Bearer abcdefghijklmnop ghp_abcdefghijklmnopqrstuvwxyz0123']);
$log = implode("\n", logLines($p, $c));
check('secrets are written and printed as ***', $code === 0 && !str_contains($log, 's3cr3tpass') && !str_contains($log, 'abc123def') && !str_contains($log, 'abcdefghijklmnop') && !str_contains($log, 'ghp_abc')
    && !str_contains($out, 's3cr3tpass') && str_contains($log, 'https://***@git.example.com') && str_contains($out, 'secret value(s) written as ***'));

// --- show ---
[$code, $out] = rl($p, ['show', $c, '--lines', '2']);
check('show: status, open step T3, iterations, 2 last lines', $code === 0 && str_contains($out, 'status: partly: AC 3 still red') && str_contains($out, 'started, no END: STEP 4 — T3')
    && str_contains($out, 'AC 3 iter=10, AC 5 iter=1') && str_contains($out, 'last 2 line(s):') && substr_count($out, "\n  [") === 2);
check('show: the title and the OPEN items; no branch line without git', str_contains($out, "title: Shoppers see a price badge on the product page\n")
    && str_contains($out, "OPEN items: 2\n  - Overruled the architect warning: the predicted failure is a 500 on checkout\n  - PoC shortcut: hardcoded threshold\n") && !str_contains($out, 'branch:'));
$gb = project('show-branch');
$gitEnv = ['PATH' => (string) getenv('PATH'), 'HOME' => $gb, 'GIT_CONFIG_NOSYSTEM' => '1'];
proc_close(proc_open(['git', 'init', '-q'], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, $gb, $gitEnv));
proc_close(proc_open(['git', 'checkout', '-q', '-b', 'ai-customize/badge'], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, $gb, $gitEnv));
rl($gb, ['init', $c, '--title', 'Badge']);
[$code, $out] = rl($gb, ['show', $c]);
check('show: the current git branch', $code === 0 && str_contains($out, "branch: ai-customize/badge\n") && str_contains($out, "OPEN items: none\n"));

// --- a hand-written run folder (the format in use) ---
$q = project('handwritten');
mkdir($q . "/.ai-dev/{$c}", 0777, true);
copy(FIXTURES . '/customization-run.log', $q . "/.ai-dev/{$c}/run.log");
copy(FIXTURES . '/customization-decisions.md', $q . "/.ai-dev/{$c}/decisions.md");
[$code, $out] = rl($q, ['show', $c]);
check('show on a hand-written log: STEP 7b open, AC 3 at iter=2', $code === 0 && str_contains($out, 'started, no END: STEP 7b — static validation') && str_contains($out, 'self-correct: AC 3 iter=2') && str_contains($out, '15 line(s), 2026-08-24 16:21:53 … 2026-08-24 17:35:00'));
$s = project('same-step-number');
mkdir($s . "/.ai-dev/{$c}", 0777, true);
file_put_contents($s . "/.ai-dev/{$c}/run.log", "[2026-08-24 16:00:00] STEP 6 — verify AC=1 | START\n[2026-08-24 16:00:01] STEP 6 — verify AC=2 | START\n[2026-08-24 16:00:02] STEP 6 — verify AC=1 | END pass\n");
[$code, $out] = rl($s, ['show', $c]);
check('show: two open steps with the same number stay apart, by number and name', $code === 0 && str_contains($out, 'started, no END: STEP 6 — verify AC=2') && !str_contains($out, 'AC=1;'));
[$code, $out] = rl($q, ['iter', $c, '3', 'green']);
check('iter continues the hand-written count: iter=3', $code === 0 && lastLine($q, $c) === 'STEP 7 — self-correct iter=3 AC=3 | END green');
[$code] = rl($q, ['decision', $c, 'Third decision']);
check('decision in a file with section headings and no header: above OPEN QUESTIONS / RISKS', $code === 0 && str_contains(decisions($q, $c), "- **No PRD.** Build proceeds from the pasted requirements and ACs.\n- Third decision\n\n## OPEN QUESTIONS / RISKS"));
[$code, $out] = rl($q, ['status', $c, 'partly: AC 3 open']);
check('status in a file without the header: the line is added at the top', $code === 0 && str_starts_with(decisions($q, $c), "status: partly: AC 3 open\n# Decisions") && str_contains($out, 'header line added'));
[$code, $out] = rl($q, ['init', $c, '--title', 'unused']);
check('init on a hand-written folder keeps both files, adds .ai-dev/.gitignore', $code === 0 && str_contains($out, 'created: .ai-dev/.gitignore') && count(logLines($q, $c)) === 18);

// --- bugfix ---
$r = project('bugfix');
[$code, $out] = rl($r, ['init', $b]);
check('bugfix init: no --title needed, .ai-dev/.gitignore `*`', $code === 0 && is_file($r . "/.ai-dev/{$b}/run.log") && file_get_contents($r . '/.ai-dev/.gitignore') === "*\n" && str_contains($out, '.ai-dev/.gitignore'));
check('bugfix decisions.md: the two sections', decisions($r, $b) === "# Decisions — CC-1234\n\n## CRITICAL DECISIONS\n\n## OPEN QUESTIONS / RISKS / FURTHER BUGS\n");
file_put_contents($r . '/.ai-dev/.gitignore', "*\n!keep\n");
rl($r, ['init', $b]);
check('init keeps an existing .ai-dev/.gitignore', file_get_contents($r . '/.ai-dev/.gitignore') === "*\n!keep\n");
[$code] = rl($r, ['step', $b, '0', 'mode=Autonomous base=master env=fresh', 'start']);
check('bugfix Step 0 line: `STEP 0 — mode=… base=… env=… | START`', $code === 0 && lastLine($r, $b) === 'STEP 0 — mode=Autonomous base=master env=fresh | START');
[$code] = rl($r, ['step', $b, '0', 'PR_CHANNEL=gh remote=https://x-access-token:abcdef123456@github.com/acme/shop.git', 'probe']);
check('the probe line, URL credentials as ***', $code === 0 && lastLine($r, $b) === 'STEP 0 — PR_CHANNEL=gh remote=https://***@github.com/acme/shop.git | probe');
[$code, $out] = rl($r, ['decision', $b, 'reset env to master per user request']);
rl($r, ['decision', $b, 'Picked path A over path B: B is downstream of A']);
rl($r, ['decision', $b, 'no PR channel — Step 11 stops at a local commit', '--open']);
check('bugfix decisions: CRITICAL DECISIONS, then OPEN …; DECISION mirrored into run.log', $code === 0 && decisions($r, $b) === "# Decisions — CC-1234\n\n## CRITICAL DECISIONS\n\n- reset env to master per user request\n- Picked path A over path B: B is downstream of A\n\n## OPEN QUESTIONS / RISKS / FURTHER BUGS\n\n- no PR channel — Step 11 stops at a local commit\n"
    && str_contains(implode("\n", logLines($r, $b)), '] DECISION reset env to master per user request'));
[$code, $out] = rl($r, ['status', $b, 'built']);
check('status on a bugfix run: exit 2', $code === 2 && str_contains($out, 'only a spryker-customization'));
[$code, $out] = rl($r, ['attempt', $b, '8', 'reviewer blocker: rounding applied twice']);
check('first loopback: attempt=2', $code === 0 && lastLine($r, $b) === 'LOOPBACK attempt=2 | from STEP 8 — reviewer blocker: rounding applied twice' && str_contains($out, 'attempt: 2 of 3'));
[$code] = rl($r, ['attempt', $b, '10', 'final verification FAIL']);
check('second loopback: attempt=3, exit 0', $code === 0 && str_starts_with(lastLine($r, $b), 'LOOPBACK attempt=3 | from STEP 10'));
[$code, $out] = rl($r, ['attempt', $b, '11', 'remote CI red']);
check('attempt 4 > 3: written, exit 1, stop and report', $code === 1 && str_starts_with(lastLine($r, $b), 'LOOPBACK attempt=4') && str_contains($out, 'stop and report'));
[$code, $out] = rl($r, ['rename', $b, 'no-ticket-cart-total']);
$renamed = 'spryker-bugfix/no-ticket-cart-total';
check('rename: the folder moves, the heading follows, a NOTE line', $code === 0 && !is_dir($r . "/.ai-dev/{$b}") && str_starts_with(decisions($r, $renamed), '# Decisions — no-ticket-cart-total')
    && lastLine($r, $renamed) === 'NOTE run folder renamed from CC-1234 to no-ticket-cart-total');
[$code] = rl($r, ['rename', $renamed, 'bad/id']);
check('rename to a bad id: exit 2', $code === 2);
[$code, $out] = rl($r, ['show', $renamed]);
check('show on a bugfix run: the attempt and the exhausted budget', $code === 0 && str_contains($out, 'attempt: 4 of 3 — the budget is exhausted'));
$s = project('bugfix-handwritten');
mkdir($s . "/.ai-dev/{$b}", 0777, true);
copy(FIXTURES . '/bugfix-run.log', $s . "/.ai-dev/{$b}/run.log");
[$code, $out] = rl($s, ['attempt', $b, '9', 'QA rejected']);
check('attempt continues a hand-written log: attempt=3', $code === 0 && str_starts_with(lastLine($s, $b), 'LOOPBACK attempt=3 | from STEP 9 — QA rejected'));
[$code, $out] = rl($s, ['decision', $b, 'x']);
check('decision without decisions.md: exit 2', $code === 2 && str_contains($out, 'run init first'));

// --- parallel decisions: the lock keeps every bullet ---
$lp = project('lock');
rl($lp, ['init', $b]);
$procs = [];
for ($i = 1; $i <= 16; $i++) {
    $procs[] = proc_open([PHP_BINARY, SCRIPT_DIR . '/run-log.php', 'decision', $b, "parallel decision {$i}"], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, $lp, ['PATH' => (string) getenv('PATH'), 'TZ' => 'UTC']);
}
foreach ($procs as $proc) {
    proc_close($proc);
}
check('16 parallel decision calls: 16 bullets in decisions.md, 16 DECISION lines', substr_count(decisions($lp, $b), "\n- parallel decision ") === 16 && count(logLines($lp, $b)) === 16);

// --- errors ---
[$code, $out] = rl($p, ['step', 'spryker-customization/none', '4', 'edit', 'start']);
check('a run that does not exist: exit 2, the init command', $code === 2 && str_contains($out, 'php run-log.php init spryker-customization/none'));
[$code, $out] = rl($tmp, ['init', $b]);
check('not the project root (no composer.json): exit 2', $code === 2 && str_contains($out, 'project root'));
[$code] = rl($p, ['step', $c]);
check('usage error: exit 2', $code === 2);
[$code] = rl($p, ['note', $c, 'x', '--bogus']);
check('an unknown option: exit 2', $code === 2);
[$code, $out] = rl($p, ['--help']);
check('--help: exit 0, the modes and the exit codes', $code === 0 && str_contains($out, 'attempt') && str_contains($out, 'Exit codes'));
$helpLines = count(explode("\n", rtrim($out, "\n")));
check('--help: at most 25 lines', $helpLines <= 25);
check('--help: names the tests phase', str_contains($out, 'design tests refresh'));
[$code, $out] = rl($p, ['note', $c, '--', '--not-an-option']);
check('`--` ends the options', $code === 0 && lastLine($p, $c) === 'NOTE --not-an-option');

// --- report, check-report, status checked ---
$g = project('report');
$rid = 'spryker-customization/badge';
rl($g, ['init', $rid, '--title', 'Badge']);
rl($g, ['decision', $rid, 'PoC shortcut: hardcoded threshold value', '--open']);
rl($g, ['step', $rid, '3b', 'solution design', 'skip', 'small change']);
[$code, $out] = rl($g, ['status', $rid, 'checked']);
check('status checked without ACs=<N>: exit 2', $code === 2 && str_contains($out, 'refused'));
rl($g, ['step', $rid, '1', 'acceptance criteria', 'end', 'ACs=2']);
rl($g, ['step', $rid, '6', 'verify AC=1', 'end', 'PASS screenshot ok']);
rl($g, ['step', $rid, '6', 'verify AC=2', 'end', 'FAIL 500 on checkout']);
[$code, $out] = rl($g, ['status', $rid, 'checked']);
check('status checked with a red AC: exit 2, names the AC', $code === 2 && str_contains($out, '2'));
[$code, $out] = rl($g, ['report', $rid]);
check('report: rows, tally and caveats from the run files', $code === 0 && str_contains($out, '| 1 | <short summary> | ✅ green | screenshot ok |') && str_contains($out, '1 of 2 ACs green')
    && str_contains($out, 'PoC shortcut: hardcoded threshold value') && str_contains($out, 'STEP 3b skipped') && is_file($g . '/.ai-dev/' . $rid . '/report.md'));
file_put_contents($g . '/rep.md', $out);
[$code] = rl($g, ["check-report", $rid, $g . "/rep.md"]);
check('check-report: the generated report passes', $code === 0);
file_put_contents($g . '/bad.md', str_replace(['| 2 | <short summary> | ❌ failed-after-retries', '1 of 2 ACs green', '- PoC shortcut: hardcoded threshold value'], ['| 2 | <short summary> | ✅ green', '2 of 2 ACs green', '- nothing'], $out));
[$code, $out2] = rl($g, ['check-report', $rid, $g . '/bad.md']);
check('check-report: wrong AC status, tally and dropped OPEN item fail', $code === 1 && str_contains($out2, 'AC 2') && str_contains($out2, '2 of 2') && str_contains($out2, 'OPEN item'));
rl($g, ['step', $rid, '6', 'verify AC=2', 'end', 'PASS fixed']);
[$code] = rl($g, ['status', $rid, 'checked']);
check('status checked with every AC PASS: exit 0', $code === 0 && str_contains(decisions($g, $rid), "\nstatus: checked\n"));

// --- writes only under .ai-dev/ ---
$outside = array_filter(scandir($p) ?: [], static fn (string $e): bool => !in_array($e, ['.', '..', 'composer.json', '.ai-dev'], true));
check('nothing is written outside .ai-dev/', $outside === []);

// --- stuck signals of iter ---
$sp = project('stuck');
$sr = 'spryker-customization/stuck';
rl($sp, ['init', $sr, '--title', 'Stuck']);
$iterMeta = static fn (string $cause, string $files, string $edit, string $verdict): array => ['iter', $sr, '1', 'outcome', '--cause', $cause, '--files', $files, '--edit', $edit, '--verdict', $verdict];
[$code] = rl($sp, $iterMeta('c1', 'a.php', 'add-method', 'FAIL'));
check('iter with meta: first iteration is never stuck, meta detail line written', $code === 0 && str_contains(implode("\n", logLines($sp, $sr)), '  - meta cause=c1 files=a.php edit=add-method verdict=FAIL'));
[$code] = rl($sp, $iterMeta('c2', 'b.php', 'change-type', 'FAIL'));
check('iter with meta: another cause, files and edit -> exit 0', $code === 0);
[$code, $out] = rl($sp, $iterMeta('c2', 'c.php', 'change-type', 'FAIL'));
check('iter: same cause and same edit, still red -> exit 1 stuck', $code === 1 && str_contains($out, 'stuck:') && str_contains($out, 'same cause'));
[$code, $out] = rl($sp, $iterMeta('c3', 'c.php', 'change-type', 'FAIL'));
check('iter: same files and same edit, verdict unchanged -> exit 1 stuck', $code === 1 && str_contains($out, 'same files'));
rl($sp, $iterMeta('c4', 'z.php', 'rename', 'FAIL'));
rl($sp, $iterMeta('insufficient-signal', 'y.php', 'log', 'FAIL'));
[$code, $out] = rl($sp, $iterMeta('insufficient-signal', 'x.php', 'debug', 'BLOCKED'));
check('iter: insufficient-signal twice in a row -> exit 1 stuck', $code === 1 && str_contains($out, 'insufficient signal'));
[$code] = rl($sp, $iterMeta('c9', 'x.php', 'debug', 'PASS'));
check('iter: a PASS verdict is not stuck', $code === 0);
[$code] = rl($sp, ['iter', $sr, '1', 'x', '--cause', 'c']);
check('iter: part of the flags -> exit 2', $code === 2);

// --- phase coverage ---
$pp = project('phases');
$pr = 'spryker-customization/phases';
rl($pp, ['init', $pr, '--title', 'Phases']);
[$code] = rl($pp, ['check-phases', $pr]);
check('check-phases without a PHASES line -> exit 2', $code === 2);
[$code] = rl($pp, ['phases', $pr, '--on', 'refresh,verify,selfcorrect', '--off', 'cypress,review']);
check('phases: writes the PHASES line', $code === 0 && lastLine($pp, $pr) === 'PHASES on=refresh,verify,selfcorrect off=cypress,review');
[$code] = rl($pp, ['phases', $pr, '--on', 'nope', '--off', 'cypress']);
check('phases: an unknown phase -> exit 2', $code === 2);
rl($pp, ['step', $pr, '5', 'refresh', 'end', 'exit 0']);
rl($pp, ['step', $pr, '6', 'verify AC=1', 'end', 'PASS ok']);
[$code, $out] = rl($pp, ['check-phases', $pr]);
check('check-phases: on phases ran, off phases did not -> exit 0', $code === 0 && str_contains($out, 'OK'));
rl($pp, ['step', $pr, '7b', 'code review', 'start']);
[$code, $out] = rl($pp, ['check-phases', $pr]);
check('check-phases: an off phase that ran -> exit 1', $code === 1 && str_contains($out, 'phase review is off'));
$pq = project('phases2');
$pqr = 'spryker-customization/phases2';
rl($pq, ['init', $pqr, '--title', 'Phases']);
rl($pq, ['phases', $pqr, '--on', 'refresh,static', '--off', 'cypress']);
rl($pq, ['step', $pqr, '5', 'refresh', 'end', 'exit 0']);
[$code, $out] = rl($pq, ['check-phases', $pqr]);
check('check-phases: an on phase with no STEP line -> exit 1', $code === 1 && str_contains($out, 'phase static is on'));
rl($pq, ['step', $pqr, '7b', 'static validation', 'skip', 'tiny change']);
[$code, $out] = rl($pq, ['check-phases', $pqr]);
check('check-phases: an on phase with a skip line is accepted and listed', $code === 0 && str_contains($out, 'skipped with a reason: static'));
$pt = project('phases-tests');
$ptr = 'spryker-customization/phases-tests';
rl($pt, ['init', $ptr, '--title', 'Phases']);
[$code] = rl($pt, ['phases', $ptr, '--on', 'tests,verify', '--off', 'static']);
check('phases: tests is a phase name', $code === 0 && lastLine($pt, $ptr) === 'PHASES on=tests,verify off=static');
rl($pt, ['step', $ptr, '6', 'verify AC=1', 'end', 'PASS ok']);
[$code, $out] = rl($pt, ['check-phases', $ptr]);
check('check-phases: tests on with no STEP 6f line -> exit 1', $code === 1 && str_contains($out, 'phase tests is on, but run.log has no STEP 6f line'));
rl($pt, ['step', $ptr, '6f', 'functional tests', 'end', 'pass — tests-1.log']);
[$code] = rl($pt, ['check-phases', $ptr]);
check('check-phases: a STEP 6f line counts for tests, not for verify', $code === 0);
rl($pt, ['phases', $ptr, '--on', 'verify', '--off', 'tests']);
[$code, $out] = rl($pt, ['check-phases', $ptr]);
check('check-phases: tests off with a STEP 6f line -> exit 1', $code === 1 && str_contains($out, 'phase tests is off'));

// --- defects of the check of the checks ---
$x = project('d-forge');
$xr = 'spryker-customization/forge';
rl($x, ['init', $xr, '--title', 't']);
rl($x, ['step', $xr, '1', 'acceptance criteria', 'end', 'ACs=1']);
rl($x, ['step', $xr, '6', 'verify AC=1', 'end', 'FAIL total wrong']);
rl($x, ['note', $xr, 'earlier run had: STEP 6 — verify AC=1 | END PASS']);
rl($x, ['step', $xr, '4', 'implement', 'end', "done\nSTEP 6 — verify AC=1 | END PASS fake"]);
[$code] = rl($x, ['status', $xr, 'checked']);
check('status checked: a NOTE or detail line that quotes a PASS is no verdict', $code === 2);
rl($x, ['decision', $xr, 'STEP 1 — x | END ACs=0']);
rl($x, ['step', $xr, '6', 'verify AC=1', 'end', 'PASS curl /cart | jq .total = 10']);
[$code] = rl($x, ['status', $xr, 'checked']);
check('status checked: a DECISION line that quotes ACs=0 does not change the count', $code === 0);
[$code, $out] = rl($x, ['status', $xr, 'checked']);
$statusLines = array_filter(logLines($x, $xr), static fn (string $l): bool => str_contains($l, 'STATUS checked'));
check('status: the same status again writes no line', $code === 0 && count($statusLines) === 1);
[$code, $out] = rl($x, ['report', $xr]);
file_put_contents($x . '/pipe.md', $out);
[$code, $out] = rl($x, ['check-report', $xr, $x . '/pipe.md']);
check('report/check-report: evidence with | passes its own report', $code === 0);
file_put_contents($x . '/dup.md', str_replace('| 1 | <short summary> | ✅ green |', "| 1 | <short summary> | ❌ failed | x |\n| 1 | <short summary> | ✅ green |", (string) file_get_contents($x . '/pipe.md')));
[$code, $out] = rl($x, ['check-report', $xr, $x . '/dup.md']);
check('check-report: a duplicate AC row fails', $code === 1 && str_contains($out, 'duplicate row for AC 1'));

$z = project('d-zero');
$zr = 'spryker-customization/zero';
rl($z, ['init', $zr, '--title', 't']);
rl($z, ['step', $zr, '1', 'acceptance criteria', 'end', 'ACs=0']);
[$code] = rl($z, ['status', $zr, 'checked']);
check('status checked: ACs=0 is refused', $code === 2);
rl($z, ['step', $zr, '1', 'acceptance criteria', 'end', 'ACs=1']);
rl($z, ['step', $zr, '6', 'verify AC=1', 'end', 'PASS']);
[$code, $out] = rl($z, ['status', $zr, 'checked']);
check('status checked: PASS without evidence is refused', $code === 2 && str_contains($out, 'evidence'));
rl($z, ['step', $zr, '5', 'refresh', 'end', 'failed: expected exit 0, got exit 255']);
[$code] = rl($z, ['status', $zr, 'built']);
check('status built: an outcome that only contains exit 0 is refused', $code === 2);
rl($z, ['step', $zr, '5', 'refresh', 'end', 'exit 0']);
rl($z, ['step', $zr, '5', 'refresh', 'end', 'exit 1 after the DI edit']);
[$code] = rl($z, ['status', $zr, 'built']);
check('status built: the last refresh decides', $code === 2);
rl($z, ['step', $zr, '5', 'refresh', 'end', 'exit 0']);
[$code] = rl($z, ['status', $zr, 'built']);
check('status built: a last refresh with exit 0 passes', $code === 0);

// check-report: a near-miss caveat
rl($z, ['step', $zr, '7', 'self-correct', 'skip', 'all green']);
rl($z, ['step', $zr, '6', 'verify AC=1', 'end', 'PASS screenshot']);
[, $out] = rl($z, ['report', $zr]);
file_put_contents($z . '/rs.md', (string) preg_replace('/^- STEP 7 skipped.*$/m', '- STEP 7a cypress ran', $out));
[$code, $out] = rl($z, ['check-report', $zr, $z . '/rs.md']);
check('check-report: STEP 7a in the caveats is not STEP 7', $code === 1 && str_contains($out, 'skipped STEP 7'));

// report: AC ids without an ACs= line
$n = project('d-noacs');
$nr = 'spryker-customization/noacs';
rl($n, ['init', $nr, '--title', 't']);
rl($n, ['step', $nr, '6', 'verify AC=1', 'end', 'PASS a']);
rl($n, ['step', $nr, '6', 'verify AC=3', 'end', 'PASS b']);
[, $out] = rl($n, ['report', $nr]);
check('report: rows come from the AC ids found', str_contains($out, '| 3 |') && !str_contains($out, '| 2 |') && str_contains($out, '2 of 2 ACs green'));

// secrets
$sec = project('d-secrets');
$sr = 'spryker-customization/sec';
rl($sec, ['init', $sr, '--title', 't']);
foreach (['SPRYKER_DB_PASSWORD=Hunter2xyz', 'password: Hunter2xyz', 'mysql -uroot -pHunter2xyz', 'PGPASSWORD=Hunter2xyz psql', 'X-Api-Key: Hunter2xyz', 'curl -u admin:Hunter2xyz http://x', 'run --password Hunter2xyz', '{"db_password": "Hunter2xyz"}', 'clone https://deploy:Hunter2xyz@x@git.example.com/shop.git'] as $secret) {
    [, $out] = rl($sec, ['note', $sr, $secret]);
    check("secret masked: $secret", !str_contains($out, 'Hunter2xyz') && !str_contains(implode("\n", logLines($sec, $sr)), 'Hunter2xyz'));
}
rl($sec, ['decision', $sr, 'DB_PASSWORD=Hunter2xyz used', '--open']);
check('secret masked in decisions.md', !str_contains(decisions($sec, $sr), 'Hunter2xyz'));
[, $out] = rl($sec, ['note', $sr, 'x', '--password=Hunter2xyz']);
check('an unknown option is not echoed with its value', !str_contains($out, 'Hunter2xyz'));
[, $out] = rl($sec, ['note', $sr, 'mkdir -p src/Pyz']);
check('mkdir -p is no password', str_contains(implode("\n", logLines($sec, $sr)), 'mkdir -p src/Pyz'));
check('a URL password with `@`: the host stays', rl_clean('https://deploy:p@ss@git.example.com/shop.git')[0] === 'https://***@git.example.com/shop.git');
// the redaction table (also run against dc_redact() of ai-debug-cleanup.php)
foreach (require FIXTURES . '/../redaction-cases.php' as $case => [$input, $hidden, $kept]) {
    [$clean, $redacted] = rl_clean($input);
    $ok = ($hidden === []) === ($redacted === 0);
    foreach ($hidden as $value) {
        $ok = $ok && !str_contains($clean, $value);
    }
    foreach ($kept as $value) {
        $ok = $ok && str_contains($clean, $value);
    }
    check("rl_clean: {$case}" . ($ok ? '' : " → {$clean}"), $ok);
}

// a symlinked .ai-dev outside the project
$sym = project('d-sym');
$outside = $tmp . '/outside-ai';
mkdir($outside);
symlink($outside, $sym . '/.ai-dev');
[$code] = rl($sym, ['init', 'spryker-customization/sym', '--title', 't']);
check('a .ai-dev symlink out of the project is refused', $code === 2 && !is_dir($outside . '/spryker-customization'));

// iter: near-identical iterations, and the directly previous iteration
$it = project('d-iter2');
$ir = 'spryker-customization/iter2';
rl($it, ['init', $ir, '--title', 't']);
rl($it, ['iter', $ir, '1', 'a', '--cause', 'C1', '--files', 'a.php', '--edit', 'config', '--verdict', 'FAIL']);
[$code] = rl($it, ['iter', $ir, '1', 'b', '--cause', 'c1', '--files', 'x.php', '--edit', 'Config', '--verdict', 'FAIL']);
check('iter: cause and edit compare without case', $code === 1);
rl($it, ['iter', $ir, '2', 'a', '--cause', 'C1', '--files', 'a.php,b.php', '--edit', 'config', '--verdict', 'FAIL']);
[$code] = rl($it, ['iter', $ir, '2', 'b', '--cause', 'C2', '--files', 'b.php, ./a.php', '--edit', 'config', '--verdict', 'FAIL']);
check('iter: file names are trimmed and ./ removed', $code === 1);
rl($it, ['iter', $ir, '3', 'a', '--cause', 'C1', '--files', 'a.php', '--edit', 'config', '--verdict', 'FAIL']);
rl($it, ['iter', $ir, '3', 'no meta']);
[$code] = rl($it, ['iter', $ir, '3', 'c', '--cause', 'C1', '--files', 'a.php', '--edit', 'config', '--verdict', 'FAIL']);
check('iter: compared with the directly previous iteration, not an older one', $code === 0);

// check-phases: STEP 7 via step, Skip in capitals
$ph = project('d-phases3');
$phr = 'spryker-customization/phases2';
rl($ph, ['init', $phr, '--title', 't']);
rl($ph, ['phases', $phr, '--on', 'verify,cypress', '--off', 'selfcorrect']);
rl($ph, ['step', $phr, '6', 'verify AC=1', 'end', 'PASS x']);
rl($ph, ['step', $phr, '7', 'self-correct AC=1', 'end', 'fixed']);
rl($ph, ['step', $phr, '7a', 'cypress', 'Skip', 'no cypress']);
[$code, $out] = rl($ph, ['check-phases', $phr]);
check('check-phases: STEP 7 via step counts for selfcorrect', $code === 1 && str_contains($out, 'selfcorrect is off'));
check('check-phases: Skip is read as skip', !str_contains($out, 'phase cypress is on'));

// --- recheck ---
// status built: the last STEP 5 event decides
$rb = project('r-built');
$rbr = 'spryker-customization/rb';
rl($rb, ['init', $rbr, '--title', 't']);
foreach ([
    'a later fail event' => [['5', 'refresh', 'end', 'exit 0'], ['5', 'refresh', 'fail', 'exit 1']],
    'a restart without END' => [['5', 'refresh', 'end', 'exit 0'], ['5', 'refresh', 'start']],
    'exit 0, then exit 1' => [['5', 'refresh', 'end', 'exit 0, then exit 1 on rerun']],
] as $case => $steps) {
    foreach ($steps as $step) {
        rl($rb, array_merge(['step', $rbr], $step));
    }
    [$code] = rl($rb, ['status', $rbr, 'built']);
    check("status built: refused after '$case'", $code === 2);
}
rl($rb, ['step', $rbr, '5', 'refresh', 'end', 'exit 0 (2 warnings)']);
[$code] = rl($rb, ['status', $rbr, 'built']);
check('status built: `exit 0 (2 warnings)` passes', $code === 0);

// status checked: placeholder evidence, and a verify step opened again
$rc = project('r-checked');
$rcr = 'spryker-customization/rc';
rl($rc, ['init', $rcr, '--title', 't']);
rl($rc, ['step', $rcr, '1', 'acceptance criteria', 'end', 'ACs=1']);
foreach (['PASS -', 'PASS evidence: none', 'PASS n/a', 'PASS ...'] as $verdict) {
    rl($rc, ['step', $rcr, '6', 'verify AC=1', 'end', $verdict]);
    [$code] = rl($rc, ['status', $rcr, 'checked']);
    check("status checked: placeholder evidence '$verdict' is refused", $code === 2);
}
rl($rc, ['step', $rcr, '6', 'verify AC=1', 'end', 'PASS cart total 10.00 in the screenshot']);
rl($rc, ['step', $rcr, '6', 'verify AC=1', 'start']);
[$code] = rl($rc, ['status', $rcr, 'checked']);
check('status checked: a verify step started again after its END is open', $code === 2);
rl($rc, ['step', $rcr, '6', 'verify AC=1', 'end', 'PASS cart total 10.00 in the screenshot']);
[$code] = rl($rc, ['status', $rcr, 'checked']);
check('status checked: real evidence passes', $code === 0);

// secrets by the form of the value
$rs = project('r-secrets');
$rsr = 'spryker-customization/rs';
rl($rs, ['init', $rsr, '--title', 't']);
foreach (['redis-cli -a Hunter2xyz', 'redis-cli -aHunter2xyz ping', 'Login admin@spryker.com with password Hunter2xyz', 'client_secret Hunter2xyz', 'export DB_PASS=Hunter2xyz', "-H 'Authorization: Token Hunter2xyz'", 'Authorization: Digest Hunter2xyz', 'SPRYKER_OAUTH_KEY=Hunter2xyz', 'GITHUB_TOKEN=Hunter2xyz', '--password=Hunter2xyz'] as $secret) {
    rl($rs, ['note', $rsr, '--', $secret]);
    check("secret masked: $secret", !str_contains(lastLine($rs, $rsr), 'Hunter2xyz'));
}
check('the scheme word stays: Authorization: Digest ***', str_contains(implode("\n", logLines($rs, $rsr)), 'Authorization: Digest ***'));
rl($rs, ['note', $rsr, 'the token and the key are read from the env; the password field is empty']);
check('prose with the words token, key and password is not masked', lastLine($rs, $rsr) === 'NOTE the token and the key are read from the env; the password field is empty');

// every written file: symlinks of files and sub-folders are refused
$rk = project('r-links');
$rkr = 'spryker-customization/ok';
rl($rk, ['init', $rkr, '--title', 't']);
$outRl = $tmp . '/out-rl';
mkdir($outRl);
file_put_contents($outRl . '/run.log', '');
file_put_contents($outRl . '/dec.md', "title: t\nstatus: in-progress\n");
unlink($rk . '/.ai-dev/' . $rkr . '/run.log');
symlink($outRl . '/run.log', $rk . '/.ai-dev/' . $rkr . '/run.log');
[$code] = rl($rk, ['note', $rkr, 'x']);
check('a run.log symlink out of the project is refused', $code === 2 && (string) file_get_contents($outRl . '/run.log') === '');
unlink($rk . '/.ai-dev/' . $rkr . '/run.log');
file_put_contents($rk . '/.ai-dev/' . $rkr . '/run.log', '');
unlink($rk . '/.ai-dev/' . $rkr . '/decisions.md');
symlink($outRl . '/dec.md', $rk . '/.ai-dev/' . $rkr . '/decisions.md');
[$code] = rl($rk, ['decision', $rkr, 'x']);
check('a decisions.md symlink out of the project is refused', $code === 2 && !str_contains((string) file_get_contents($outRl . '/dec.md'), '- x'));

$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
foreach ($it as $entry) {
    $entry->isDir() && !$entry->isLink() ? @rmdir($entry->getPathname()) : @unlink($entry->getPathname());
}
@rmdir($tmp);

echo "\n{$count} checks, {$failures} failed\n";
exit($failures === 0 ? 0 : 1);

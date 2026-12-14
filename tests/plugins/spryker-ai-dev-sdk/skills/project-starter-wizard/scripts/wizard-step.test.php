<?php

declare(strict_types=1);

/** The scripts under test, in the plugin folder. */
const SCRIPT_DIR = __DIR__ . '/../../../../../../plugins/spryker-ai-dev-sdk/skills/project-starter-wizard/scripts';

/** Zero-dependency tests for wizard-step.php: fixture state files, a stand-in validate.php, no Docker. Run: php tests/plugins/spryker-ai-dev-sdk/skills/project-starter-wizard/scripts/wizard-step.test.php */

require SCRIPT_DIR . '/wizard-step.php';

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

const FIXTURES = __DIR__ . '/fixtures/wizard-step';

/**
 * @return array{0: int, 1: string} exit code, combined output
 */
function step(string $project, array $args, string $gate = 'ok', array $extraEnv = []): array
{
    $env = ['PATH' => (string) getenv('PATH'), 'AIDEV_HOOK_TEST' => '1', WS_VALIDATE_ENV => FIXTURES . '/fake-validate.php', 'FAKE_GATE' => $gate, 'HOME' => $project] + $extraEnv;
    $process = proc_open(array_merge([PHP_BINARY, SCRIPT_DIR . '/wizard-step.php'], $args), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $project, $env);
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

/** A fresh project: the fixture state files, a git repository with one commit. */
function project(string $name, bool $demo = false): string
{
    global $tmp;
    $dir = $tmp . '/' . $name;
    mkdir($dir . '/.ai-dev', 0777, true);
    file_put_contents($dir . '/composer.json', '{}');
    copy(FIXTURES . '/project-setup.md', $dir . '/.ai-dev/project-setup.md');
    if ($demo) {
        copy(FIXTURES . '/demo-prep.md', $dir . '/.ai-dev/demo-prep.md');
    }
    mkdir($dir . '/src/Pyz/Yves/Theme', 0777, true);
    file_put_contents($dir . '/src/Pyz/Yves/Theme/main.scss', "a { color: red; }\n");
    file_put_contents($dir . '/.gitignore', ".ai-dev/\n");
    git($dir, 'init', '-q');
    git($dir, 'add', '.');
    git($dir, 'commit', '-q', '-m', 'fixture');

    return $dir;
}

function row(string $project, string $step, string $file = '.ai-dev/project-setup.md'): string
{
    foreach (explode("\n", (string) file_get_contents($project . '/' . $file)) as $line) {
        if (preg_match('/^\|\s*(\d+\s*\|\s*)?' . preg_quote($step, '/') . '[\s(]/', $line)) {
            return $line;
        }
    }

    return '';
}

function runlog(string $project): string
{
    return (string) @file_get_contents($project . '/.ai-dev/run.log');
}

$tmp = sys_get_temp_dir() . '/wizard_step_' . getmypid();
@mkdir($tmp, 0777, true);
$tmp = (string) realpath($tmp);

// --- the parser ---
$p = project('parse');
$state = ws_load_state($p, '.ai-dev/project-setup.md');
check('state: run_mode without its comment, the confirmation, the follow-ups', is_array($state) && $state['runMode'] === 'autonomous' && $state['confirmed'] && $state['followUps'] === 1);
check('state: the rows of the Steps table with their position', is_array($state) && count($state['rows']) === 10 && $state['rows'][5]['step'] === 'define-stores' && $state['rows'][5]['number'] === 5);
check('status word: done/skipped with a reason are closed, in-progress with one is open', ws_is_closed('skipped (no brand)') && ws_is_closed('done (browser ACs BLOCKED — /etc/hosts declined)') && !ws_is_closed('in-progress (gate red)') && ws_status_word('in-progress: locales done') === 'in-progress');

// --- the validate.php seam counts only with AIDEV_HOOK_TEST=1 ---
$real = realpath(SCRIPT_DIR . '/../../spryker-import-tools/scripts/validate.php');
putenv(WS_VALIDATE_ENV . '=' . FIXTURES . '/fake-validate.php');
putenv('AIDEV_HOOK_TEST');
check('SPRYKER_WIZARD_STEP_VALIDATE without AIDEV_HOOK_TEST=1: ignored, the plugin validate.php is used', realpath(ws_validate_path()) === $real);
putenv('AIDEV_HOOK_TEST=1');
check('SPRYKER_WIZARD_STEP_VALIDATE with AIDEV_HOOK_TEST=1: used', ws_validate_path() === FIXTURES . '/fake-validate.php');
putenv('AIDEV_HOOK_TEST');
putenv(WS_VALIDATE_ENV);

// --- done with a gate ---
[$code, $out] = step($p, ['done', 'define-stores', '--outcome', 'stores DE, AT', '--deviations', 'none']);
check('done define-stores, gate ok: exit 0, done, next step named', $code === 0 && str_contains($out, 'done: define-stores — gate --scope define-stores ok') && str_contains($out, 'next: project-data (pending) — run_mode autonomous'));
check('done: the row is `done` with the outcome and the evidence path', row($p, 'define-stores') === '| define-stores | done | stores DE, AT — evidence: .ai-dev/evidence/define-stores.md |');
$evidence = (string) file_get_contents($p . '/.ai-dev/evidence/define-stores.md');
check('done: the evidence file holds the gate command (scope define-stores, not strict) and its literal output', str_contains($evidence, 'fake-validate.php gate --scope define-stores` (exit 0)') && str_contains($evidence, '"args": [') && !str_contains($evidence, '--strict') && str_contains($evidence, 'Result: done'));
check('done: the END line in run.log, with the step number and the deviations', str_contains(runlog($p), '] STEP 5 define-stores | END done — stores DE, AT · Deviations: none'));

[$code, $out] = step($p, ['done', 'project-data'], 'red');
check('done project-data, gate --strict red: exit 1, never done', $code === 1 && str_contains($out, 'not done: project-data is in-progress (gate --strict red, 2 gating finding(s))'));
check('red gate: the row says what is left; the note stays', row($p, 'project-data') === '| project-data | in-progress (gate --strict red, 2 gating finding(s)) | (strategy by data.mode) |');
check('red gate: the evidence holds --strict and the result; no END line', str_contains((string) file_get_contents($p . '/.ai-dev/evidence/project-data.md'), 'gate --strict` (exit 2)') && !str_contains(runlog($p), 'project-data | END'));
[$code] = step($p, ['done', 'project-data'], 'warning');
check('gate with warnings only: done', $code === 0 && str_starts_with(row($p, 'project-data'), '| project-data | done |'));
check('the evidence file is appended, never replaced', substr_count((string) file_get_contents($p . '/.ai-dev/evidence/project-data.md'), 'wizard-step done project-data') === 2);
[$code, $out] = step(project('broken'), ['done', 'define-stores'], 'broken');
check('a gate that cannot run: in-progress (gate could not run)', $code === 1 && str_contains($out, 'gate --scope define-stores could not run (exit 255)'));
[$code, $out] = step(project('gate-error'), ['done', 'define-stores'], 'error');
check('a gate error is named in the row', $code === 1 && str_contains($out, 'gate --scope define-stores red, error: no import manifest found'));

// --- the stop guard reads the rows the script writes ---
$guard = proc_open([PHP_BINARY, dirname(SCRIPT_DIR, 3) . '/hooks/guard-stop.php'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $p, ['PATH' => (string) getenv('PATH')]);
fwrite($pipes[0], (string) json_encode(['hook_event_name' => 'Stop', 'cwd' => $p, 'last_assistant_message' => 'Step report written.']));
fclose($pipes[0]);
$guardOut = (string) stream_get_contents($pipes[1]);
fclose($pipes[1]);
fclose($pipes[2]);
proc_close($guard);
check('guard-stop: blocks on the next open row after the script wrote done rows', str_contains($guardOut, '"decision":"block"') && str_contains($guardOut, 'cypress-migration'));

// --- boot-and-verify: verifier report and design acceptance ---
$b = project('boot');
$ids = acs_ready($b);
[$code, $out] = step($b, ['done', 'boot-and-verify']);
check('boot-and-verify without .ai-dev/verifier-report.md: in-progress', $code === 1 && str_contains(row($b, 'boot-and-verify'), 'in-progress (verifier report missing)'));
owner_verdicts($b, $ids);
[$code, $out] = step($b, ['done', 'boot-and-verify']);
check('with the report and no changed template or style: done', $code === 0 && str_starts_with(row($b, 'boot-and-verify'), '| boot-and-verify | done |') && str_contains((string) file_get_contents($b . '/.ai-dev/evidence/boot-and-verify.md'), 'design acceptance: not needed'));
file_put_contents($b . '/src/Pyz/Yves/Theme/main.scss', "a { color: blue; }\n");
file_put_contents($b . '/.ai-dev/design-acceptance.md', "home: ok\n");
touch($b . '/.ai-dev/design-acceptance.md', time() - 600);
touch($b . '/src/Pyz/Yves/Theme/main.scss', time() - 60);
step($b, ['start', 'boot-and-verify']); // a done row is reopened with start before the next done
[$code, $out] = step($b, ['done', 'boot-and-verify']);
check('a style edit newer than the design acceptance: in-progress (out of date)', $code === 1 && str_contains($out, 'design acceptance out of date'));
touch($b . '/.ai-dev/design-acceptance.md', time() - 30);
file_put_contents($b . '/.ai-dev/boot.log', "rebuild\n");
touch($b . '/.ai-dev/boot.log', time() - 10);
[$code, $out] = step($b, ['done', 'boot-and-verify']);
check('a rebuild after the design acceptance: in-progress (out of date)', $code === 1 && str_contains($out, 'design acceptance out of date'));
touch($b . '/.ai-dev/design-acceptance.md', time());
[$code, $out] = step($b, ['done', 'boot-and-verify', '--hosts-declined']);
check('--hosts-declined with a current acceptance: the terminal state', $code === 0 && str_contains(row($b, 'boot-and-verify'), '| done (browser ACs BLOCKED — /etc/hosts declined) |') && str_contains(runlog($b), 'STEP 8 boot-and-verify | END done (browser ACs BLOCKED — /etc/hosts declined)'));
check('boot-and-verify gate is strict', str_contains((string) file_get_contents($b . '/.ai-dev/evidence/boot-and-verify.md'), 'gate --strict`'));
[$code, $out] = step($b, ['done', 'cypress-migration']);
check('a step with no gate and no file check: done, the evidence says so', $code === 0 && str_contains((string) file_get_contents($b . '/.ai-dev/evidence/cypress-migration.md'), 'No gate and no file check'));

// --- a row that is not open ---
$c = project('closed');
$before = (string) file_get_contents($c . '/.ai-dev/project-setup.md');
[$code, $out] = step($c, ['done', 'brand-project', '--outcome', 'x']);
check('done on a skipped row: refused, exit 2, nothing written', $code === 2 && str_contains($out, 'refused') && file_get_contents($c . '/.ai-dev/project-setup.md') === $before && !file_exists($c . '/.ai-dev/run.log') && !file_exists($c . '/.ai-dev/evidence/brand-project.md'));
[$code] = step($c, ['done', 'configure-services']);
[$code2, $out] = step($c, ['done', 'configure-services']);
check('done on a row that is done: exit 0, "already done", no second END line, no second evidence block', $code === 0 && $code2 === 0 && str_contains($out, 'already done') && substr_count(runlog($c), 'configure-services | END') === 0 && !file_exists($c . '/.ai-dev/evidence/configure-services.md'));
[$code] = step($c, ['done', 'define-stores']);
[$code2] = step($c, ['done', 'define-stores']);
check('a second done after a first one: one END line, one evidence block', $code === 0 && $code2 === 0 && substr_count(runlog($c), 'define-stores | END') === 1 && substr_count((string) file_get_contents($c . '/.ai-dev/evidence/define-stores.md'), 'wizard-step done define-stores') === 1);

// --- timestamps in local time, as run-log.php writes them (TZ, else the system zone, else php.ini) ---
$z = project('zone');
step($z, ['start', 'project-data'], 'ok', ['TZ' => 'Pacific/Kiritimati']);
step($z, ['done', 'project-data'], 'ok', ['TZ' => 'Pacific/Kiritimati']);
$stamps = [];
preg_match_all('/^\[(\d{4}-\d\d-\d\d \d\d:\d\d:\d\d)\]/m', runlog($z), $m);
$stamps = array_merge($stamps, $m[1]);
preg_match_all('/^## (\d{4}-\d\d-\d\d \d\d:\d\d:\d\d) — wizard-step/m', (string) @file_get_contents($z . '/.ai-dev/evidence/project-data.md'), $m);
$stamps = array_merge($stamps, $m[1]);
$inZone = static fn (string $stamp): bool => abs((new DateTimeImmutable($stamp, new DateTimeZone('Pacific/Kiritimati')))->getTimestamp() - time()) < 300;
check('run.log and evidence timestamps are in the TZ zone', count($stamps) === 3 && array_filter($stamps, $inZone) === $stamps);

// --- start, note, resume ---
$s = project('modes');
[$code, $out] = step($s, ['start', 'cypress-migration']);
check('start: in-progress and the START line with the run mode', $code === 0 && row($s, 'cypress-migration') === '| cypress-migration | in-progress | |' && str_contains(runlog($s), 'STEP 7 cypress-migration | START run_mode=autonomous'));
[$code, $out] = step($s, ['note', 'project-data', 'locales done | currencies pending']);
check('note: in-progress with the note, a pipe in the note cannot break the table', $code === 0 && row($s, 'project-data') === '| project-data | in-progress | locales done / currencies pending |');
[$code, $out] = step($s, ['resume']);
check('resume: the first open row with its note, the RESUME line, exit 0', $code === 0 && str_contains($out, 'resume from: STEP 5 define-stores (pending: (skipped if data.mode = leave))') && str_contains(runlog($s), 'RESUME — continuing from STEP 5 define-stores'));
check('resume: the follow-ups are counted', str_contains($out, 'required follow-ups: 1 line(s)'));
file_put_contents($s . '/.ai-dev/project-setup.md', str_replace("answers_confirmed_at: 2026-09-21T14:11:05Z   # the confirmation\n", '', (string) file_get_contents($s . '/.ai-dev/project-setup.md')));
[$code, $out] = step($s, ['resume']);
check('resume without answers_confirmed_at: exit 1, the collection restarts', $code === 1 && str_contains($out, 'answers_confirmed_at MISSING') && str_contains(runlog($s), 'answers not confirmed'));

// --- demo-prep.md ---
$d = project('demo', true);
[$code, $out] = step($d, ['done', 'build', '--expect', '2']);
check('demo build: `build` finds `build (project track)`; no verifier report → in-progress', $code === 1 && str_contains(row($d, 'build', '.ai-dev/demo-prep.md'), '| 5 | build (project track) | in-progress (verifier report missing) |'));
file_put_contents($d . '/.ai-dev/verifier-report.md', "VERDICT 1: PASS\nVERDICT 2: FAIL cart empty\n");
[$code, $out] = step($d, ['done', 'build', '--expect', '2', '--state', 'demo']);
check('demo build with a FAIL verdict: in-progress, the AC named', $code === 1 && str_contains($out, 'FAIL or BLOCKED for AC 2'));
[$code, $out] = step($d, ['done', 'build', '--expect', '2', '--state', 'demo', '--deviations', 'AC 2 is a known cart defect']);
check('demo build with the report: done, PHASE label in run.log, next in run_mode collaborative', $code === 0 && str_contains(runlog($d), 'PHASE 5 build (project track) | END done') && str_contains($out, 'next: rehearsal (pending) — run_mode collaborative'));
file_put_contents($d . '/.ai-dev/demo-prep.md', (string) file_get_contents($d . '/.ai-dev/demo-prep.md') . "\n## Needs\n\n### B1 — order below the limit\n\n### B2 — approval\n");
file_put_contents($d . '/.ai-dev/rehearsal.md', "## Beats\n\n| beat | as in the brief | result |\n|---|---|---|\n| B1 | order below the limit | pass |\n| B2 | approval | pending |\n");
[$code, $out] = step($d, ['done', 'rehearsal']);
check('rehearsal with a pending beat: in-progress, the beat named, gate strict', $code === 1 && str_contains($out, '1 beat(s) pending: B2') && str_contains((string) file_get_contents($d . '/.ai-dev/evidence/rehearsal.md'), 'gate --strict`'));
file_put_contents($d . '/.ai-dev/rehearsal.md', "## Beats\n\n| beat | as in the brief | result |\n|---|---|---|\n| B1 | order below the limit | pass |\n| B2 | approval | gap: approval mail not sent |\n");
file_put_contents($d . '/.ai-dev/rehearsal.md', "## Beats\n\n| beat | as in the brief | result |\n|---|---|---|\n| B1 | order below the limit | ok |\n| B3 | extra | pass |\n");
[$code, $out] = step($d, ['done', 'rehearsal']);
check('rehearsal beats against the needs list: bad result word, missing and extra beat → in-progress', $code === 1 && str_contains($out, 'beat B1: result `ok`') && str_contains($out, 'need B2 has no beat row') && str_contains($out, 'beat B3 is not in the needs list'));
file_put_contents($d . '/.ai-dev/rehearsal.md', "## Beats\n\n| beat | as in the brief | result |\n|---|---|---|\n| B1 | order below the limit | pass |\n| B2 | approval | gap: approval mail not sent |\n");
$beatsPassGap = (string) file_get_contents($d . '/.ai-dev/rehearsal.md');
file_put_contents($d . '/.ai-dev/rehearsal.md', "## Beats\n\n| beat | as in the brief | result |\n|---|---|---|\n| B1 | order below the limit | pass |\n| B2 | approval | pass |\n");
file_put_contents($d . '/.ai-dev/rehearsal-verifier-report.md', "VERDICT B1: PASS ok\n");
[$code, $out] = step($d, ['done', 'rehearsal']);
check('rehearsal, pass beat without a verdict: refused, the beat named', $code === 1 && str_contains($out, 'beat B2: result pass has no verifier verdict'));
file_put_contents($d . '/.ai-dev/rehearsal-verifier-report.md', "VERDICT B1: PASS ok\nVERDICT B2: FAIL no approval step\n");
[$code, $out] = step($d, ['done', 'rehearsal']);
check('rehearsal, pass beat with a FAIL verdict: refused', $code === 1 && str_contains($out, 'beat B2: result pass, but the verifier verdict is FAIL'));
file_put_contents($d . '/.ai-dev/rehearsal-verifier-report.md', "VERDICT B1: PASS ok\nVERDICT B2: PASS ok\n");
[$code, $out] = step($d, ['done', 'rehearsal']);
check('rehearsal, all beats pass with PASS verdicts: done', $code === 0 && str_contains(row($d, 'rehearsal', '.ai-dev/demo-prep.md'), '| 6 | rehearsal | done |'));
file_put_contents($d . '/.ai-dev/demo-prep.md', str_replace('| 6 | rehearsal | done |', '| 6 | rehearsal | pending |', (string) file_get_contents($d . '/.ai-dev/demo-prep.md')));
file_put_contents($d . '/.ai-dev/rehearsal.md', $beatsPassGap);
file_put_contents($d . '/.ai-dev/rehearsal-verifier-report.md', "VERDICT B1: PASS ok\nVERDICT B2: FAIL approval mail not sent\n");
[$code, $out] = step($d, ['done', 'rehearsal']);
check('rehearsal, gap beat with a FAIL verdict and an accepted gap: done', $code === 0 && str_contains(row($d, 'rehearsal', '.ai-dev/demo-prep.md'), '| 6 | rehearsal | done |'));
[$code, $out] = step($d, ['done', 'demo-run-sheet']);
check('demo-run-sheet without the handover report: in-progress', $code === 1 && str_contains($out, 'handover report missing'));
file_put_contents($d . '/.ai-dev/demo-handover-report.html', '<html></html>');
[$code, $out] = step($d, ['done', 'demo-run-sheet']);
check('demo-run-sheet with an empty report: in-progress, the check failed', $code === 1 && str_contains($out, 'handover report check failed'));
unlink($d . '/.ai-dev/demo-handover-report.html');
preg_match('/```markdown\n(.*?)\n```/s', (string) file_get_contents(__DIR__ . '/../../../../../../plugins/spryker-ai-dev-sdk/skills/demo-run-sheet/references/template.md'), $tm);
$report = str_replace(['| Anna orders up to €500: placed directly |', '| Anna orders above €500: approval by Paul |'], ['| order below the limit |', '| approval |'], $tm[1]);
$report = preg_replace('/\| Delivery cost per item \|.*\n/', '', $report);
$report = preg_replace('/(\| approval \|[^\n]*\|) Ready, with a note[^|\n]*\|/', '$1 Not built |', $report);
file_put_contents($d . '/.ai-dev/demo-handover-report.md', $report);
[$code, $out] = step($d, ['done', 'demo-run-sheet']);
check('demo-run-sheet: a gap beat missing from gaps_accepted → in-progress', $code === 1 && str_contains($out, 'not in gaps_accepted'));
file_put_contents($d . '/.ai-dev/demo-prep.md', preg_replace('/\A---\n/', "---\ngaps_accepted: [\"B2: approval mail\"]\n", (string) file_get_contents($d . '/.ai-dev/demo-prep.md'), 1));
[$code, $out] = step($d, ['done', 'demo-run-sheet']);
check('demo-run-sheet with the report: done, every row closed', $code === 0 && str_contains($out, 'next: none — every row is done or skipped'));
[$code, $out] = step($d, ['resume', '--state', 'demo']);
check('resume --state demo: nothing open', $code === 0 && str_contains($out, 'nothing open'));

// --- close and the harvest coverage gate ---
$hr = $tmp . '/demo-harvest';
mkdir($hr . '/out', 0777, true);
file_put_contents($hr . '/out/products.json', '[{"name":"Alpha"}]');
file_put_contents($hr . '/out/categories.json', '[]');
file_put_contents($hr . '/README.md', "## Gaps\n- none\n");
file_put_contents($d . '/.ai-dev/demo-prep.md', (string) file_get_contents($d . '/.ai-dev/demo-prep.md') . "\n## Needs\n\n### B1 — x\nproducts: Alpha\n");
[$code, $out] = step($d, ['close']);
check('close without a harvest_root: exit 1, line 4 NOT MET, the other three OK', $code === 1 && str_contains($out, '4. The material recorded with its coverage: NOT MET') && str_contains($out, '1. Every beat rehearsed: OK') && str_contains($out, '3. The handover report produced: OK') && str_contains($out, 'NOT prepared'));
file_put_contents($d . '/.ai-dev/demo-prep.md', preg_replace('/\A---\n/', "---\nharvest_root: " . $hr . "\n", (string) file_get_contents($d . '/.ai-dev/demo-prep.md'), 1));
[$code, $out] = step($d, ['close']);
check('close with every line met: exit 0, "Prepared", evidence file written', $code === 0 && str_contains($out, 'Prepared: all four lines hold') && is_file($d . '/.ai-dev/evidence/close.md'));
file_put_contents($hr . '/out/products.json', '[{"name":"Beta"}]');
[$code, $out] = step($d, ['close']);
check('close with a needs item missing from the harvest: exit 1, line 4 NOT MET', $code === 1 && str_contains($out, '4. The material recorded with its coverage: NOT MET'));
file_put_contents($d . '/.ai-dev/demo-prep.md', str_replace('| 4 | harvest-source-materials | done |', '| 4 | harvest-source-materials | pending |', (string) file_get_contents($d . '/.ai-dev/demo-prep.md')));
[$code, $out] = step($d, ['done', 'harvest-source-materials']);
check('done harvest-source-materials: an uncovered need keeps the row in-progress', $code === 1 && str_contains($out, 'harvest coverage'));
file_put_contents($hr . '/out/products.json', '[{"name":"Alpha"}]');
[$code, $out] = step($d, ['done', 'harvest-source-materials']);
check('done harvest-source-materials: all needs covered -> done', $code === 0);

// --- errors ---
[$code, $out] = step($d, ['done', 'no-such-step']);
check('a step in no state file: exit 2, the rows listed', $code === 2 && str_contains($out, 'has no row `no-such-step`') && str_contains($out, 'define-stores'));
@mkdir($tmp . '/empty/.ai-dev', 0777, true);
file_put_contents($tmp . '/empty/composer.json', '{}');
[$code, $out] = step($tmp . '/empty', ['done', 'define-stores']);
check('no state file: exit 2', $code === 2 && str_contains($out, 'no state file'));
[$code] = step($d, ['done']);
check('usage error: exit 2', $code === 2);
[$code, $out] = step($d, ['--help']);
check('--help: exit 0, modes and exit codes', $code === 0 && str_contains($out, 'resume') && str_contains($out, 'Exit codes'));

// --- demo-prep: the checks of the CHECK-demo list ---
/** A demo project with a needs list B1, B2, the harvest root covered, and the given rehearsal and report. */
function demo(string $name, string $beats, string $report, string $needs = "## Needs\n\n### B1 — order below the limit\n\n### B2 — approval\n"): string
{
    $dir = project($name, true);
    file_put_contents($dir . '/.ai-dev/demo-prep.md', (string) file_get_contents($dir . '/.ai-dev/demo-prep.md') . "\n" . $needs);
    file_put_contents($dir . '/.ai-dev/rehearsal.md', "## Beats\n\n| beat | as in the brief | result |\n|---|---|---|\n" . $beats);
    file_put_contents($dir . '/.ai-dev/rehearsal-verifier-report.md', $report);

    return $dir;
}
$passBoth = "| B1 | order below the limit | pass |\n| B2 | approval | pass |\n";

$x = demo('close-fail-verdict', $passBoth, "VERDICT B1: PASS ordered\nVERDICT B2: FAIL no approval mail\n");
file_put_contents($x . '/.ai-dev/demo-prep.md', str_replace(['| pending |'], ['| done |'], (string) file_get_contents($x . '/.ai-dev/demo-prep.md')));
[$code, $out] = step($x, ['close']);
check('close: a pass beat with a FAIL verdict fails line 1', $code === 1 && str_contains($out, '1. Every beat rehearsed: NOT MET') && str_contains($out, 'beat B2: result pass, but the verifier verdict is FAIL'));
file_put_contents($x . '/.ai-dev/rehearsal.md', "## Beats\n\n| beat | as in the brief | result |\n|---|---|---|\n| B1 | order below the limit | ok |\n");
[$code, $out] = step($x, ['close']);
check('close: an invalid result word and a need without a beat row fail line 1', $code === 1 && str_contains($out, '1. Every beat rehearsed: NOT MET') && str_contains($out, 'beat B1: result `ok`'));

$x = demo('no-needs', "| B1 | order below the limit | pass |\n", "VERDICT B1: PASS ok\n", '');
[$code, $out] = step($x, ['done', 'rehearsal']);
check('done rehearsal without a ## Needs section: in-progress (no needs list)', $code === 1 && str_contains(row($x, 'rehearsal', '.ai-dev/demo-prep.md'), 'in-progress (no needs list in .ai-dev/demo-prep.md'));
$x = demo('needs-list-heading', "| B1 | order below the limit | pass |\n", "VERDICT B1: PASS ok\n", "## Needs list\n\n### B1 — x\n");
[$code] = step($x, ['done', 'rehearsal']);
check('done rehearsal with the heading "## Needs list": in-progress', $code === 1);
$x = demo('needs-dash', $passBoth, "VERDICT B1: PASS ok\nVERDICT B2: PASS ok\n", "## Needs\n\n### B1 – order below the limit\n\n### B2: approval\n");
[$code, $out] = step($x, ['done', 'rehearsal']);
check('needs headings with an en dash or a colon: the beat ids are read', $code === 0);

$x = demo('verdict-conflict', "| B1 | order below the limit | pass |\n| B2 | approval | gap: no mail |\n", "VERDICT B1: FAIL no order\nVERDICT B2: FAIL x\nVERDICT B1: PASS ok\n");
[$code, $out] = step($x, ['done', 'rehearsal']);
check('two verdict lines that disagree (FAIL then PASS): in-progress, both named', $code === 1 && str_contains($out, 'verdict lines for B1 disagree (FAIL, PASS)'));
$x = demo('verdict-ish', $passBoth, "VERDICT B1: PASS-ish, cart only\nVERDICT B2: PASS ok\n");
[$code, $out] = step($x, ['done', 'rehearsal']);
check('`PASS-ish` is not PASS: in-progress', $code === 1 && str_contains($out, 'no clear PASS, FAIL or BLOCKED word'));

$x = demo('stale-rehearsal-report', $passBoth, "VERDICT B1: PASS ok\nVERDICT B2: PASS ok\n");
touch($x . '/.ai-dev/rehearsal-verifier-report.md', time() - 3600);
file_put_contents($x . '/.ai-dev/boot.log', "rebuild\n");
touch($x . '/.ai-dev/boot.log', time() - 60);
[$code, $out] = step($x, ['done', 'rehearsal']);
check('rehearsal verifier report older than the last rebuild: in-progress', $code === 1 && str_contains($out, 'rehearsal-verifier-report.md older than the last rebuild'));

// --- the re-walk after a fix batch: earlier verdicts kept, newer verdicts win ---
/** A demo project: B1 PASS and B2 FAIL in the first walk, a fix of B2 in src/, the fix log and a re-walk report of $rewalk. */
function rewalk(string $name, string $fixLog, string $rewalk): string
{
    $x = demo($name, "| B1 | order below the limit | pass |\n| B2 | approval | pass |\n", "VERDICT B1: PASS ordered\nVERDICT B2: FAIL no approval mail\n");
    touch($x . '/.ai-dev/rehearsal-verifier-report.md', time() - 600);
    mkdir($x . '/src/Pyz/Zed/Approval', 0777, true);
    file_put_contents($x . '/src/Pyz/Zed/Approval/MailSender.php', "<?php\n");
    touch($x . '/src/Pyz/Zed/Approval/MailSender.php', time() - 300);
    if ($fixLog !== '') {
        file_put_contents($x . '/.ai-dev/rehearsal-fixes.md', "# Fix log\n\n" . $fixLog);
        touch($x . '/.ai-dev/rehearsal-fixes.md', time() - 200);
    }
    if ($rewalk !== '') {
        file_put_contents($x . '/.ai-dev/rehearsal-rewalk-report.md', $rewalk);
        touch($x . '/.ai-dev/rehearsal-rewalk-report.md', time() - 100);
    }

    return $x;
}
$x = rewalk('rewalk-kept', "FIX B2: the approval mail sender\n", "VERDICT B2: PASS approval mail sent\n");
[$code, $out] = step($x, ['done', 'rehearsal']);
$evidence = (string) @file_get_contents($x . '/.ai-dev/evidence/rehearsal.md');
check('re-walk: the fixed beat re-walked, the PASS beat kept: done, B1 "not re-walked" in the evidence', $code === 0 && str_contains($evidence, 're-walked: B2; not re-walked: B1'));
check('re-walk: the merged verdicts give each need of the needs list one verdict (2 of 2)', str_contains($evidence, 'verdicts: 2 of 2 need(s)'));
file_put_contents($x . '/.ai-dev/demo-prep.md', str_replace('| pending |', '| done |', (string) file_get_contents($x . '/.ai-dev/demo-prep.md')));
[$code, $out] = step($x, ['close']);
check('close: the merged verdicts pass line 1', str_contains($out, '1. Every beat rehearsed: OK'));
$x = rewalk('rewalk-rebuild', "FIX B2: the approval mail sender\n", "VERDICT B2: PASS approval mail sent\n");
file_put_contents($x . '/.ai-dev/reset.log', "data reset\n");
touch($x . '/.ai-dev/reset.log', time() - 150);
[$code, $out] = step($x, ['done', 'rehearsal']);
check('re-walk: a kept verdict older than a full rebuild or data reset is refused', $code === 1 && str_contains($out, 'rehearsal-verifier-report.md older than the last rebuild: its verdicts for B1 are out of date'));
$x = rewalk('rewalk-missing', "FIX B1, B2: the approval mail sender and the order flow\n", "VERDICT B2: PASS approval mail sent\n");
[$code, $out] = step($x, ['done', 'rehearsal']);
check('re-walk: a beat the fix log names but the re-walk report lacks is refused', $code === 1 && str_contains($out, 'beat B1: named in .ai-dev/rehearsal-fixes.md, but no verdict in a .ai-dev/rehearsal-rewalk-report.md written after the fix log'));
$x = rewalk('rewalk-no-fix-log', '', "VERDICT B2: PASS approval mail sent\n");
[$code, $out] = step($x, ['done', 'rehearsal']);
check('re-walk: a project file changed after the first walk and no fix log: refused', $code === 1 && str_contains($out, 'changed after the verifier report and after the fix log (e.g. src/Pyz/Zed/Approval/MailSender.php)'));
$x = rewalk('rewalk-late-fix', "FIX B2: the approval mail sender\n", "VERDICT B2: PASS approval mail sent\n");
file_put_contents($x . '/.ai-dev/rehearsal-fixes.md', "FIX B2: the approval mail sender\nFIX B1: the order button\n");
[$code, $out] = step($x, ['done', 'rehearsal']);
check('re-walk: a fix log newer than the re-walk report: every named beat is walked again', $code === 1 && str_contains($out, 'beat B2, B1: named in'));
$x = rewalk('rewalk-newer-wins', "FIX B1: the order button\n", "VERDICT B1: FAIL order button gone\n");
[$code, $out] = step($x, ['done', 'rehearsal']);
check('re-walk: the newer verdict wins over the kept one', $code === 1 && str_contains($out, 'beat B1: result pass, but the verifier verdict is FAIL'));
$x = rewalk('rewalk-old', "FIX B2: the approval mail sender\nFIX B9: x\n- FIX B2 mail\n", "VERDICT B2: PASS approval mail sent\n");
touch($x . '/.ai-dev/rehearsal-rewalk-report.md', time() - 700);
[$code, $out] = step($x, ['done', 'rehearsal']);
check('re-walk: a re-walk report older than the first walk, an unknown beat and an unreadable fix line are findings', $code === 1 && str_contains($out, 'rehearsal-rewalk-report.md older than .ai-dev/rehearsal-verifier-report.md') && str_contains($out, 'beat B9 is not in the needs list') && str_contains($out, '`- FIX B2 mail` is not'));
$x = rewalk('rewalk-none', "FIX none: a comment in the mail sender\n", '');
file_put_contents($x . '/.ai-dev/rehearsal-verifier-report.md', "VERDICT B1: PASS ordered\nVERDICT B2: PASS approval mail sent\n");
touch($x . '/.ai-dev/rehearsal-verifier-report.md', time() - 600);
[$code, $out] = step($x, ['done', 'rehearsal']);
check('re-walk: `FIX none:` covers a change that touches no beat; no re-walk needed', $code === 0);

$x = project('stale-build', true);
file_put_contents($x . '/.ai-dev/verifier-report.md', "VERDICT 1: PASS\n");
touch($x . '/.ai-dev/verifier-report.md', time() - 3600);
file_put_contents($x . '/.ai-dev/boot.log', "rebuild\n");
[$code, $out] = step($x, ['done', 'build', '--expect', '1']);
check('build verifier report older than the last rebuild: in-progress', $code === 1 && str_contains($out, 'verifier report older than the last rebuild'));

$x = project('pipe-status', true);
file_put_contents($x . '/.ai-dev/verifier-report.md', "# no verdict line\n");
step($x, ['done', 'build', '--expect', '1']);
$broken = row($x, 'build', '.ai-dev/demo-prep.md');
file_put_contents($x . '/.ai-dev/verifier-report.md', "VERDICT 1: PASS\n");
[$code] = step($x, ['done', 'build', '--expect', '1']);
$fixed = row($x, 'build', '.ai-dev/demo-prep.md');
check('an in-progress status keeps the row at four cells; done replaces it whole', count(ws_cells($broken)) === 4 && $code === 0 && count(ws_cells($fixed)) === 4 && !str_contains($fixed, 'line)'));
$x = project('pipe-ac', true);
file_put_contents($x . '/.ai-dev/verifier-report.md', "VERDICT a|b: FAIL x\n");
step($x, ['done', 'build', '--expect', '1']);
check('an AC id with `|` keeps the row at four cells', count(ws_cells(row($x, 'build', '.ai-dev/demo-prep.md'))) === 4);

$x = demo('gaps-two-lines', "| B1 | order below the limit | pass |\n| B2 | approval | gap: approval mail not sent |\n", "VERDICT B1: PASS ok\nVERDICT B2: FAIL x\n");
file_put_contents($x . '/.ai-dev/demo-prep.md', preg_replace('/\A---\n/', "---\ngaps_accepted: [\n    \"B2: approval mail\"]\n", (string) file_get_contents($x . '/.ai-dev/demo-prep.md'), 1));
check('gaps_accepted: a flow list over two lines is read', ws_gap_problems($x) === []);
foreach (["gaps_accepted: [B2]", "gaps_accepted: ['B2: x, y', B3]", "gaps_accepted:\n  - \"B2: x\"", "gaps_accepted: [\"B1: a, b\",\n  \"B2: c\"]   # accepted"] as $i => $form) {
    file_put_contents($x . '/.ai-dev/demo-prep.md', preg_replace('/\A---\n(gaps_accepted:.*?\n(?=[a-z]))?/s', "---\n" . $form . "\n", (string) file_get_contents($x . '/.ai-dev/demo-prep.md'), 1));
    check("gaps_accepted form {$i} is read", in_array('B2', ws_gaps_accepted((string) file_get_contents($x . '/.ai-dev/demo-prep.md')), true));
}

$b = project('hosts-declined');
$ids = acs_ready($b);
owner_verdicts($b, $ids, [$ids[1] => 'BLOCKED /etc/hosts declined, browser AC', 'cart.DE' => 'BLOCKED /etc/hosts declined, browser AC']);
[$code, $out] = step($b, ['done', 'boot-and-verify']);
check('boot-and-verify with a BLOCKED AC and no flag: in-progress', $code === 1);
[$code, $out] = step($b, ['done', 'boot-and-verify', '--hosts-declined']);
check('--hosts-declined alone accepts BLOCKED browser ACs: the terminal state', $code === 0 && str_contains(row($b, 'boot-and-verify'), WS_HOSTS_DECLINED));
owner_verdicts($b, $ids, [$ids[0] => 'FAIL x', $ids[1] => 'BLOCKED hosts']);
step($b, ['start', 'boot-and-verify']);
[$code, $out] = step($b, ['done', 'boot-and-verify', '--hosts-declined']);
check('--hosts-declined does not accept a FAIL', $code === 1 && str_contains($out, 'AC ' . $ids[0]));

// --- paths ---
$x = project('paths', true);
@mkdir($tmp . '/outside-ws', 0777, true);
copy(FIXTURES . '/demo-prep.md', $tmp . '/outside-ws/demo-prep.md');
$before = (string) file_get_contents($tmp . '/outside-ws/demo-prep.md');
foreach ([['note', 'rehearsal', 'progress'], ['done', 'rehearsal'], ['start', 'rehearsal'], ['close'], ['resume']] as $args) {
    [$code, $out] = step($x, array_merge($args, ['--state', '../outside-ws/demo-prep.md']));
    check('--state outside the project (' . $args[0] . '): exit 2, nothing written', $code === 2 && file_get_contents($tmp . '/outside-ws/demo-prep.md') === $before);
}
[$code] = step($x, ['note', 'rehearsal', 'progress', '--state', 'composer.json']);
check('--state inside the project but outside .ai-dev/: exit 2', $code === 2);
$x = project('paths-link', true);
unlink($x . '/.ai-dev/demo-prep.md');
copy(FIXTURES . '/demo-prep.md', $tmp . '/outside-ws/linked.md');
symlink($tmp . '/outside-ws/linked.md', $x . '/.ai-dev/demo-prep.md');
[$code] = step($x, ['start', 'rehearsal']);
check('a symlinked state file that leaves the project: exit 2, the target unchanged', $code === 2 && file_get_contents($tmp . '/outside-ws/linked.md') === $before);
$x = $tmp . '/ai-dev-link';
mkdir($x);
file_put_contents($x . '/composer.json', '{}');
symlink($tmp . '/outside-ws', $x . '/.ai-dev');
[$code] = step($x, ['start', 'rehearsal']);
check('a symlinked .ai-dev folder outside the project: exit 2', $code === 2 && file_get_contents($tmp . '/outside-ws/demo-prep.md') === $before);
$x = $tmp . '/no-project';
mkdir($x . '/.ai-dev', 0777, true);
copy(FIXTURES . '/demo-prep.md', $x . '/.ai-dev/demo-prep.md');
[$code] = step($x, ['done', 'rehearsal']);
check('no composer.json in the working folder: exit 2, nothing written', $code === 2 && !is_dir($x . '/.ai-dev/evidence'));
[$code] = step($d, ['done', 'build', '--currancy', 'CHF']);
check('an unknown option: exit 2', $code === 2);

// --- recheck cases ---
$b = project('hosts-other-blocked');
$ids = acs_ready($b);
owner_verdicts($b, $ids, [$ids[1] => 'BLOCKED /etc/hosts declined, browser AC', $ids[2] => 'BLOCKED queues not drained']);
[$code, $out] = step($b, ['done', 'boot-and-verify', '--hosts-declined']);
check('--hosts-declined: a BLOCKED with another reason keeps the step in-progress, the AC named', $code === 1 && str_contains($out, 'for AC ' . $ids[2]) && !str_contains($out, $ids[1]));
foreach (['space before colon' => "VERDICT B1 : FAIL no order\n", 'lower-case word' => "VERDICT B1: Fail no order\n"] as $name => $badLine) {
    $x = demo('unreadable-' . md5($name), "| B1 | order below the limit | pass |\n| B2 | approval | gap: x |\n", $badLine . "VERDICT B1: PASS ok\nVERDICT B2: FAIL x\n");
    file_put_contents($x . '/.ai-dev/demo-prep.md', str_replace('| pending |', '| done |', (string) file_get_contents($x . '/.ai-dev/demo-prep.md')));
    [$code, $out] = step($x, ['close']);
    check("close: an unreadable verdict line ({$name}) beside a PASS is a finding", $code === 1 && str_contains($out, 'verdict line of B1 is not readable'));
}
foreach (["gaps_accepted:\n  # accepted on 2026-12-01\n  - B2" => 'B2', 'gaps_accepted: ["B2, mail"]' => 'B2', 'gaps_accepted: [B2; mail]' => 'B2'] as $form => $want) {
    check('gaps_accepted read: ' . str_replace("\n", ' / ', $form), ws_gaps_accepted("---\n{$form}\nrun_mode: x\n---\n") === [$want]);
}
$x = project('state-absolute', true);
[$code, $out] = step($x, ['note', 'rehearsal', 'x', '--state', $x . '/.ai-dev/demo-prep.md']);
check('--state with an absolute path to the own state file is accepted', $code === 0 && str_contains(row($x, 'rehearsal', '.ai-dev/demo-prep.md'), 'in-progress'));
[$code] = step($x, ['note', 'rehearsal', 'x', '--state', $tmp . '/outside-ws/demo-prep.md']);
check('--state with an absolute path outside the project: exit 2', $code === 2);
@mkdir($tmp . '/outside-re', 0777, true);
$x = project('evidence-link', true);
symlink($tmp . '/outside-re', $x . '/.ai-dev/evidence');
file_put_contents($x . '/.ai-dev/verifier-report.md', "VERDICT 1: PASS\n");
[$code] = step($x, ['done', 'build', '--expect', '1']);
check('a symlinked .ai-dev/evidence: exit 2, nothing written there', $code === 2 && !is_file($tmp . '/outside-re/build.md'));
$x = project('runlog-link', true);
touch($tmp . '/outside-re/run.log');
symlink($tmp . '/outside-re/run.log', $x . '/.ai-dev/run.log');
[$code] = step($x, ['start', 'rehearsal']);
check('a symlinked .ai-dev/run.log: exit 2, nothing written there', $code === 2 && filesize($tmp . '/outside-re/run.log') === 0);

foreach (["**Verdict lines.** One line per AC follows.\n", "Verdict: all ACs PASS\n", "**Verdict lines**\n", "## Verdict\n", "verdict B1: see below\n"] as $prose) {
    $x = demo('prose-' . md5($prose), $passBoth, $prose . "VERDICT B1: PASS ok\nVERDICT B2: PASS ok\n");
    [$code, $out] = step($x, ['done', 'rehearsal']);
    check('a prose line "' . trim($prose) . '" in the verifier report is not a verdict line', $code === 0);
}
$b = project('build-prose');
owner_verdicts($b, acs_ready($b));
file_put_contents($b . '/.ai-dev/verifier-report.md', "**Verdict lines.**\nVerdict: all ACs PASS\n" . file_get_contents($b . '/.ai-dev/verifier-report.md'));
[$code] = step($b, ['done', 'boot-and-verify']);
check('done boot-and-verify with verdict prose lead-ins: done', $code === 0);

$x = project('expect-missing', true);
file_put_contents($x . '/.ai-dev/verifier-report.md', "VERDICT 1: PASS\n");
$before = (string) file_get_contents($x . '/.ai-dev/demo-prep.md');
[$code, $out] = step($x, ['done', 'build']);
check('done build without --expect: the AC list check (no store in the setup: in-progress, named)', $code === 1 && str_contains($out, 'the verifier AC list cannot be built: no store'));
[$code] = step($x, ['done', 'build', '--expect', '0']);
check('--expect 0: exit 2', $code === 2);
[$code, $out] = step($x, ['done', 'build', '--expect', '3']);
check('--expect 3 with one verdict line: in-progress, the missing ACs named', $code === 1 && str_contains($out, 'no verdict for AC 2, 3'));
$b = project('expect-extra', true);
file_put_contents($b . '/.ai-dev/verifier-report.md', "VERDICT 1: PASS\nVERDICT 2: PASS\nVERDICT store-DE: PASS\n");
[$code, $out] = step($b, ['done', 'build', '--expect', '2']);
check('--expect 2 with an id outside 1..2: in-progress, the id named', $code === 1 && str_contains($out, 'unexpected AC id(s) store-DE'));
foreach (['bold' => '**VERDICT 2: FAIL**', 'list item' => '- VERDICT 2: FAIL cart empty', 'indented' => '  VERDICT 2: BLOCKED x', 'mixed case' => 'Verdict 2: FAIL x'] as $case => $line) {
    $x = project('md-' . md5($case), true);
    file_put_contents($x . '/.ai-dev/verifier-report.md', "VERDICT 1: PASS\n{$line}\nVERDICT 2: PASS\n");
    [$code, $out] = step($x, ['done', 'build', '--expect', '2']);
    check("done build with a verdict line in another form ({$case}): in-progress, named", $code === 1 && str_contains($out, 'verdict line of 2 is not readable'));
}

$x = project('next-before');
[$code, $out] = step($x, ['done', 'project-data']);
check('done on a later row: next names the first open row, also one before it', $code === 0 && str_contains($out, 'next: define-stores (pending)'));

$x = project('utf8-note');
file_put_contents($x . '/.ai-dev/project-setup.md', str_replace('| define-stores | pending | (skipped if data.mode = leave) |', '| define-stores | pending | ✅ Århus |', (string) file_get_contents($x . '/.ai-dev/project-setup.md')));
[$code] = step($x, ['note', 'project-data', 'mapping']);
check('note: a row with "✅" or "Å" (byte 0x85) is written back unchanged', $code === 0 && row($x, 'define-stores') === '| define-stores | pending | ✅ Århus |' && str_contains(row($x, 'project-data'), 'mapping'));

$x = project('notes-header');
file_put_contents($x . '/.ai-dev/project-setup.md', str_replace('| step | status | note |', '| step | status | notes |', (string) file_get_contents($x . '/.ai-dev/project-setup.md')));
[$code] = step($x, ['note', 'project-data', 'half mapped']);
check('note: a `notes` column gets the note', $code === 0 && row($x, 'project-data') === '| project-data | in-progress | half mapped |');

// --- the design acceptance that was not checked is a remaining item ---
$x = project('no-git');
rename($x . '/.git', $x . '/git-off');
owner_verdicts($x, acs_ready($x));
[$code, $out] = step($x, ['done', 'boot-and-verify']);
check('design acceptance not checked (git status did not run): in-progress, named', $code === 1 && str_contains(row($x, 'boot-and-verify'), 'in-progress (design acceptance not checked (git status did not run))') && !str_contains(runlog($x), 'boot-and-verify | END'));

// --- --hosts-declined belongs to done boot-and-verify only ---
$x = project('hosts-flag-scope');
$before = (string) file_get_contents($x . '/.ai-dev/project-setup.md');
[$code, $out] = step($x, ['done', 'project-data', '--hosts-declined']);
check('--hosts-declined on done project-data: usage error, exit 2, nothing written', $code === 2 && str_contains($out, '--hosts-declined') && file_get_contents($x . '/.ai-dev/project-setup.md') === $before && !is_dir($x . '/.ai-dev/evidence'));
[$code, $out] = step($x, ['start', 'boot-and-verify', '--hosts-declined']);
check('--hosts-declined with start: usage error, exit 2, nothing written', $code === 2 && str_contains($out, '--hosts-declined') && file_get_contents($x . '/.ai-dev/project-setup.md') === $before && runlog($x) === '');

// --- done --result: the RETURN block of a sub-agent goes into the evidence file ---
$pass = "VERDICT: pass\nFILES: composer.json, tests/cypress-boilerplate\nFINDINGS:\n- spryker/cypress-tests removed — composer.json:12 — fixed\nLEFT: none\n";
$x = project('result-pass');
mkdir($x . '/.ai-dev/results');
file_put_contents($x . '/.ai-dev/results/cypress-migration-01.md', $pass);
[$code, $out] = step($x, ['done', 'cypress-migration', '--result', '.ai-dev/results/cypress-migration-01.md']);
$evidence = (string) @file_get_contents($x . '/.ai-dev/evidence/cypress-migration.md');
check('--result with VERDICT pass and LEFT none: done, the RETURN block in the evidence file', $code === 0 && str_starts_with(row($x, 'cypress-migration'), '| cypress-migration | done |') && str_contains($evidence, 'Sub-agent result: `.ai-dev/results/cypress-migration-01.md`') && str_contains($evidence, '- spryker/cypress-tests removed — composer.json:12 — fixed'));
$x = project('result-absolute');
mkdir($x . '/.ai-dev/results');
file_put_contents($x . '/.ai-dev/results/a.md', $pass);
file_put_contents($x . '/.ai-dev/results/b.md', "VERDICT: fail (2 specs red)\nFILES: none\nFINDINGS: none\nLEFT: none\n");
[$code, $out] = step($x, ['done', 'cypress-migration', '--result', $x . '/.ai-dev/results/a.md', '--result', '.ai-dev/results/b.md']);
check('two --result, one VERDICT fail: exit 1, in-progress names the file and the verdict; both in the evidence', $code === 1 && str_contains(row($x, 'cypress-migration'), 'in-progress (result .ai-dev/results/b.md: VERDICT fail (2 specs red))') && substr_count((string) file_get_contents($x . '/.ai-dev/evidence/cypress-migration.md'), 'Sub-agent result:') === 2);
file_put_contents($x . '/.ai-dev/results/c.md', "VERDICT: pass\nFILES: data/import/common/common/product_abstract.csv\nFINDINGS: none\nLEFT: the CMS files\n");
[$code] = step($x, ['done', 'project-data', '--result', '.ai-dev/results/c.md']);
check('--result with a LEFT other than none: exit 1, the row names what is left', $code === 1 && str_contains(row($x, 'project-data'), 'result .ai-dev/results/c.md: LEFT the CMS files'));
file_put_contents($x . '/.ai-dev/results/d.md', "All done, the migration passed.\nVERDICT: pass\nFILES: none\nFINDINGS: none\nLEFT: none\n");
file_put_contents($x . '/.ai-dev/results/e.md', "VERDICT: pass\nFINDINGS: none\nLEFT: none\n");
[$code] = step($x, ['done', 'cypress-migration', '--result', '.ai-dev/results/d.md']);
$prose = row($x, 'cypress-migration');
[$code2] = step($x, ['done', 'cypress-migration', '--result', '.ai-dev/results/e.md']);
check('--result not in the RETURN format (prose, a missing line): exit 1, not the RETURN format', $code === 1 && $code2 === 1 && str_contains($prose, 'not the RETURN format (line 1') && str_contains(row($x, 'cypress-migration'), 'not the RETURN format (FINDINGS where FILES belongs'));
$x = project('result-outside');
$before = (string) file_get_contents($x . '/.ai-dev/project-setup.md');
file_put_contents($tmp . '/outside-result.md', $pass);
mkdir($x . '/.ai-dev/results');
symlink($tmp . '/outside-result.md', $x . '/.ai-dev/results/link.md');
$refused = [];
foreach (['composer.json', $tmp . '/outside-result.md', '.ai-dev/results/link.md', '.ai-dev/results/missing.md', '.ai-dev/../composer.json'] as $file) {
    [$code, $out] = step($x, ['done', 'cypress-migration', '--result', $file]);
    $refused[] = $code === 2 && str_contains($out, 'refused: --result');
}
check('--result outside .ai-dev/ (a project file, an absolute path, a symlink out, a missing file, ..): exit 2, nothing written', !in_array(false, $refused, true) && file_get_contents($x . '/.ai-dev/project-setup.md') === $before && !is_dir($x . '/.ai-dev/evidence') && runlog($x) === '');
[$code, $out] = step($x, ['start', 'cypress-migration', '--result', '.ai-dev/results/link.md']);
check('--result with start: usage error, exit 2, nothing written', $code === 2 && str_contains($out, '--result belongs to done') && file_get_contents($x . '/.ai-dev/project-setup.md') === $before && runlog($x) === '');

// --- the state file write holds a lock: parallel calls lose no row ---
$x = project('parallel');
$rows = ['wizard:interview', 'project-ci-generator', 'configure-codebase', 'brand-project', 'configure-services', 'define-stores', 'project-data', 'cypress-migration', 'boot-and-verify', 'translate-content'];
$codes = [];
for ($round = 1; $round <= 3; $round++) {
    $running = [];
    foreach ($rows as $i => $name) {
        $env = ['PATH' => (string) getenv('PATH'), 'AIDEV_HOOK_TEST' => '1', 'HOME' => $x];
        $running[] = proc_open([PHP_BINARY, SCRIPT_DIR . '/wizard-step.php', 'note', $name, "r{$round} n{$i}"], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, $x, $env);
    }
    foreach ($running as $process) {
        $codes[] = proc_close($process);
    }
}
$lost = array_filter(array_keys($rows), static fn (int $i): bool => !str_contains(row($x, $rows[$i]), "r3 n{$i}"));
check('30 parallel notes on 10 rows: every call exit 0, every row keeps its last note', array_unique($codes) === [0] && $lost === []);
$lock = fopen($x . '/.ai-dev/project-setup.md.lock', 'c');
flock($lock, LOCK_EX);
$before = (string) file_get_contents($x . '/.ai-dev/project-setup.md');
[$code, $out] = step($x, ['note', 'project-data', 'held'], 'ok', ['SPRYKER_WIZARD_STEP_LOCK_WAIT' => '1']);
check('a lock that another call holds: exit 2 after the wait, a clear message, nothing written', $code === 2 && str_contains($out, 'project-setup.md.lock is held by another wizard-step call') && file_get_contents($x . '/.ai-dev/project-setup.md') === $before);
$waiting = proc_open([PHP_BINARY, SCRIPT_DIR . '/wizard-step.php', 'note', 'project-data', 'after the wait'], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, $x, ['PATH' => (string) getenv('PATH'), 'AIDEV_HOOK_TEST' => '1', 'HOME' => $x]);
usleep(500000);
flock($lock, LOCK_UN);
fclose($lock);
check('a second writer waits for the lock, then writes', proc_close($waiting) === 0 && str_contains(row($x, 'project-data'), 'after the wait'));

// --- done define-stores after a locale change: the plugin validate.php, gate --scope define-stores ---
/** @return array{0: int, 1: string} wizard-step.php with the plugin validate.php (no stand-in) */
function step_real(string $project, array $args): array
{
    $process = proc_open(array_merge([PHP_BINARY, SCRIPT_DIR . '/wizard-step.php'], $args), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $project, ['PATH' => (string) getenv('PATH'), 'HOME' => $project]);
    $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return [proc_close($process), (string) $output];
}

/**
 * A project after define-stores changed the locale set from en_US, de_DE to en_US, en_GB and removed store AT:
 * the store definition is consistent; a category has a name.de_DE column, a glossary file holds de_DE rows,
 * a comment row names AT, and the threshold message has no en_GB glossary row.
 *
 * @param array<string, string> $override relative path => content
 */
function locale_change_project(string $name, array $override = []): string
{
    $dir = project($name);
    $files = [
        'data/import/local/full_EU.yml' => "version: 0\nactions:\n"
            . "  - data_entity: store\n    source: data/import/common/EU/store.csv\n"
            . "  - data_entity: locale-store\n    source: data/import/common/DE/locale_store.csv\n"
            . "  - data_entity: sales-order-threshold\n    source: data/import/common/DE/sales_order_threshold.csv\n"
            . "  - data_entity: glossary\n    source: data/import/common/common/glossary_en_US.csv\n"
            . "  - data_entity: glossary\n    source: data/import/common/common/glossary_de_DE.csv\n"
            . "  - data_entity: category\n    source: data/import/common/common/category.csv\n"
            . "  - data_entity: comment\n    source: data/import/common/common/comment.csv\n",
        'data/import/common/EU/store.csv' => "name\nDE\n",
        'data/import/common/DE/locale_store.csv' => "locale_name,store_name\nen_US,DE\nen_GB,DE\n",
        'data/import/common/DE/sales_order_threshold.csv' => "store,currency,threshold_type_key,threshold,threshold_fee,message_glossary_key\nDE,EUR,hard-minimum-threshold,1000,,\n",
        'data/import/common/common/glossary_en_US.csv' => "key,translation,locale\nsales-order-threshold.hard-minimum-threshold.de.eur.message,Minimum,en_US\n",
        'data/import/common/common/glossary_de_DE.csv' => "key,translation,locale\nsales-order-threshold.hard-minimum-threshold.de.eur.message,Mindest,de_DE\n",
        'data/import/common/common/category.csv' => "category_key,parent_category_key,name.en_US,name.de_DE\nroot,,Root,Wurzel\n",
        'data/import/common/common/comment.csv' => "comment_key,store,message\nc1,DE,Hello\nc2,AT,Servus\n",
    ];
    foreach ($override + $files as $rel => $content) {
        @mkdir(dirname($dir . '/' . $rel), 0777, true);
        file_put_contents($dir . '/' . $rel, $content);
    }

    return $dir;
}

$lc = locale_change_project('locale-change');
$plain =proc_open([PHP_BINARY, dirname(SCRIPT_DIR, 2) . '/spryker-import-tools/scripts/validate.php', 'gate', '--quiet'], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, $lc);
check('locale change fixture: plain gate is red (the data rows of de_DE and AT gate)', proc_close($plain) === 2);
[$code, $out] = step_real($lc, ['done', 'define-stores', '--outcome', 'store DE, locales en_US en_GB']);
check('done define-stores after a locale change: exit 0, the gate names the deferred count', $code === 0 && str_contains($out, 'done: define-stores — gate --scope define-stores ok') && str_contains($out, '4 finding(s) deferred to project-data'));
check('done define-stores: the row note records the deferred count', row($lc, 'define-stores') === '| define-stores | done | store DE, locales en_US en_GB — 4 finding(s) deferred to project-data — evidence: .ai-dev/evidence/define-stores.md |');
$lcEvidence = (string) file_get_contents($lc . '/.ai-dev/evidence/define-stores.md');
check('done define-stores: the evidence holds the scoped command, the deferred groups and the deferred line', str_contains($lcEvidence, 'validate.php gate --scope define-stores` (exit 1)') && str_contains($lcEvidence, '"preflight/undeclaredStore": 1') && str_contains($lcEvidence, '"threshold-glossary": 1') && str_contains($lcEvidence, 'Deferred: 4 finding(s) deferred to project-data'));
[$code, $out] = step_real($lc, ['done', 'project-data']);
check('done project-data with the deferred rows still there: exit 1, gate --strict red', $code === 1 && str_contains($out, 'not done: project-data is in-progress (gate --strict red, 4 gating finding(s))'));
unlink($lc . '/data/import/common/common/glossary_de_DE.csv');
file_put_contents($lc . '/data/import/common/common/glossary_en_GB.csv', "key,translation,locale\nsales-order-threshold.hard-minimum-threshold.de.eur.message,Minimum,en_GB\n");
file_put_contents($lc . '/data/import/local/full_EU.yml', str_replace('glossary_de_DE.csv', 'glossary_en_GB.csv', (string) file_get_contents($lc . '/data/import/local/full_EU.yml')));
file_put_contents($lc . '/data/import/common/common/category.csv', "category_key,parent_category_key,name.en_US,name.en_GB\nroot,,Root,Root\n");
file_put_contents($lc . '/data/import/common/common/comment.csv', "comment_key,store,message\nc1,DE,Hello\n");
[$code, $out] = step_real($lc, ['done', 'project-data']);
check('done project-data after the rows are fixed: exit 0, gate --strict ok', $code === 0 && str_contains($out, 'done: project-data — gate --strict ok'));

$owned = locale_change_project('locale-change-owned', ['data/import/common/DE/locale_store.csv' => "locale_name,store_name\nen_US,DE\nen_GB,DE\nen_GB,AT\n"]);
[$code, $out] = step_real($owned, ['done', 'define-stores']);
check('done define-stores: a removed store left in a store-definition file still gates (undeclaredStore, storeDirMismatch)', $code === 1 && str_contains($out, 'not done: define-stores is in-progress (gate --scope define-stores red, 2 gating finding(s))') && str_starts_with(row($owned, 'define-stores'), '| define-stores | in-progress (gate --scope define-stores red'));

// --- the verifier AC list (boot-and-verify/scripts/verifier-acs.php) and done boot-and-verify ---
/** The path of verifier-acs.php; loads it for va_read_ids(). */
function acs_script(): string
{
    $path = (string) realpath(dirname(SCRIPT_DIR, 2) . '/boot-and-verify/scripts/verifier-acs.php');
    require_once $path;

    return $path;
}

/** @return array{0: int, 1: string} exit code, combined output of `verifier-acs.php write` */
function acs_write(string $project): array
{
    $process = proc_open([PHP_BINARY, acs_script(), 'write'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $project, ['PATH' => (string) getenv('PATH')]);
    $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return [proc_close($process), (string) $output];
}

/** @param array<string, string> $replace text => new text in .ai-dev/project-setup.md */
function setup_edit(string $project, array $replace): void
{
    $path = $project . '/.ai-dev/project-setup.md';
    file_put_contents($path, strtr((string) file_get_contents($path), $replace));
}

/** @param array<string, string> $files path in the project => content */
function acs_files(string $project, array $files): void
{
    foreach ($files as $rel => $content) {
        @mkdir(dirname($project . '/' . $rel), 0777, true);
        file_put_contents($project . '/' . $rel, $content);
    }
}

/**
 * Adds the store DE (de_DE, en_US; EUR) to the setup when it has no store, writes the AC list.
 *
 * @return list<string> the ids of the list
 */
function acs_ready(string $project): array
{
    $path = $project . '/.ai-dev/project-setup.md';
    $text = (string) file_get_contents($path);
    if (preg_match('/^stores:/m', $text) !== 1) {
        file_put_contents($path, (string) preg_replace('/^(project:.*\n)/m', '$1' . "stores:\n  - { name: DE, locales: [de_DE, en_US], currencies: [EUR] }\n", $text, 1));
    }
    acs_write($project);

    return va_read_ids((string) @file_get_contents($project . '/.ai-dev/verifier-acs.md'));
}

/**
 * @param list<string> $ids
 * @param array<string, string> $set id => verdict and reason (default `PASS checked`)
 */
function acs_report(array $ids, array $set = []): string
{
    return implode('', array_map(static fn (string $id): string => "VERDICT {$id}: " . ($set[$id] ?? 'PASS checked') . "\n", $ids));
}

$a = project('acs-two');
setup_edit($a, ["project: { purpose: project, name: acme-shop }\n" => "project: { purpose: project, name: acme-shop, brand_colors: { primary: \"#C8102E\", accent: null }, logo: null }   # colours\nstores:\n  - { name: DE, locales: [de_DE, en_US], currencies: [EUR] }   # one store\nlocalize: { locales: [de_DE], scope: glossary }\n", '| translate-content | skipped (localize.locales empty) |' => '| translate-content | done |']);
acs_files($a, [
    'deploy.dev.yml' => "namespace: acme\nregions:\n    EU:\n        services: {}\ngroups:\n    EU:\n        region: EU\n        applications:\n            yves_eu:\n                application: yves\n            boffice_eu:\n                application: backoffice\n            mportal_eu:\n                application: merchant-portal\n            glue_eu:\n                application: glue\n            gluebackend_eu:\n                application: glue-backend\n",
    'data/import/local/full_EU.yml' => "version: 0\nactions:\n  - data_entity: glossary\n    source: data/import/common/common/glossary.csv\n  - data_entity: product-configuration\n    source: data/import/common/common/product_configuration.csv\n",
    'data/import/common/common/glossary.csv' => "key,translation,locale\nglobal.search,Suche,de_DE\nglobal.search,Search,en_US\ncart.cart,Cart,de_DE\ncart.cart,Cart,en_US\n",
    'data/import/common/common/product_configuration.csv' => "concrete_sku,configurator_key,is_complete,default_configuration,default_display_data\nCFG-001,DATE_TIME_CONFIGURATOR,0,,\n",
    'data/import/common/common/product_set.csv' => "product_set_key,weight\nset_1,1\n",
]);
[$code, $out] = acs_write($a);
$text = (string) @file_get_contents($a . '/.ai-dev/verifier-acs.md');
$ids = va_read_ids($text);
check('verifier-acs write: exit 0, the count of ACs and of left-out checks', $code === 0 && str_contains($out, 'written: .ai-dev/verifier-acs.md — ' . count($ids) . ' AC(s)'));
check('verifier-acs: storefront, listing, home blocks, boundary and raw keys per store and locale', array_diff(['storefront.DE.de_DE', 'storefront.DE.en_US', 'listing.DE.de_DE', 'home-blocks.DE.en_US', 'auth.DE.de_DE', 'auth.DE.en_US', 'raw-keys.DE.de_DE', 'raw-keys.DE.en_US', 'search.DE.en_US'], $ids) === []);
check('verifier-acs: PDP price per store currency, cart and checkout per store, the database checks', array_diff(['pdp-price.DE.EUR', 'cart.DE', 'checkout.DE', 'db.stores', 'db.store.DE'], $ids) === []);
check('verifier-acs: the configurable product of the manifest opens in each locale with the configure button, with its SKU', in_array('type.configurable.de_DE', $ids, true) && in_array('type.configurable.en_US', $ids, true) && str_contains($text, 'the PDP of `CFG-001` opens (200) and shows the configure button (from'));
check('verifier-acs: the configurator flow of the configurable product is a verifier AC per locale', in_array('configurator.de_DE', $ids, true) && in_array('configurator.en_US', $ids, true) && preg_match('/^\d+\. `configurator\.de_DE` \| verifier \| company user \(logged in\) \| .*the PDP of `CFG-001`, the configure button opens the configurator page/m', $text) === 1);
check('verifier-acs: a type outside the manifest is left out with its reason', !in_array('type.product-set.de_DE', $ids, true) && str_contains($text, '- `type.product-set`: no product set in the import data'));
check('verifier-acs: every kept application of the deploy file has one probe', array_diff(['app.backoffice', 'app.merchant-portal', 'app.glue', 'app.glue-backend'], $ids) === []);
check('verifier-acs: the brand colour is an AC, the missing logo is left out', in_array('theme.colors', $ids, true) && str_contains($text, '#C8102E') && str_contains($text, '- `theme.logo`: the setup sets no logo'));
check('verifier-acs: the translated locale with the sample keys whose text differs from en_US', in_array('translation.de_DE', $ids, true) && str_contains($text, '`global.search` shows "Suche"') && !str_contains($text, '`cart.cart` shows'));
check('verifier-acs: purpose project runs the full Cypress suite', in_array('cypress.full', $ids, true) && !in_array('cypress.smoke', $ids, true));
check('verifier-acs: one AC per line: number, id, owner, actor, pass condition', preg_match('/^1\. `storefront\.DE\.de_DE` \| script \| guest \| `\/DE\/de\/` answers 200, and the `lang` attribute/m', $text) === 1 && count($ids) === count(array_unique($ids)));
$owners = va_read_owners($text);
$scriptIds = ['storefront.DE.de_DE', 'auth.DE.en_US', 'listing.DE.de_DE', 'home-blocks.DE.en_US', 'type.configurable.de_DE', 'pdp-price.DE.EUR', 'db.stores', 'db.store.DE', 'search.DE.en_US', 'app.backoffice', 'app.merchant-portal', 'app.glue', 'app.glue-backend', 'translation.de_DE', 'raw-keys.DE.de_DE'];
$verifierIds = ['cart.DE', 'checkout.DE', 'configurator.de_DE', 'theme.colors', 'cypress.full'];
check('va_read_owners: every id of the list with its owner; the mechanical checks are script, the browser flows and judgements verifier', array_keys($owners) === $ids && array_filter($scriptIds, static fn (string $id): bool => ($owners[$id] ?? '') !== 'script') === [] && array_filter($verifierIds, static fn (string $id): bool => ($owners[$id] ?? '') !== 'verifier') === []);
check('verifier-acs write: the summary counts the ACs of each owner', str_contains($out, ' AC(s) (' . count(array_keys($owners, 'script', true)) . ' for verifier-run.php, ' . count(array_keys($owners, 'verifier', true)) . ' for the verifier)'));
check('va_read_owners: a line without the owner field (an older list) and an unknown id get the owner of the id', va_read_owners("1. `storefront.DE.de_DE` | guest | x\n2. `wording.basket` | guest | y\n3. `type.unknown-kind.de_DE` | script | z\n") === ['storefront.DE.de_DE' => 'script', 'wording.basket' => 'verifier', 'type.unknown-kind.de_DE' => 'script']);
setup_edit($a, ["stores:\n  - { name: DE, locales: [de_DE, en_US], currencies: [EUR] }   # one store\n" => "stores:\n  - { name: AT, locales: [de_DE], currencies: [EUR] }\n  - { name: DE, locales: [de_DE, en_US], currencies: [EUR] }\n"]);
acs_write($a);
$more = va_read_ids((string) file_get_contents($a . '/.ai-dev/verifier-acs.md'));
check('verifier-acs: the ids come from the check, store and locale, not the position (a store added in front keeps the DE ids)', array_diff($ids, $more) === [] && in_array('storefront.AT.de_DE', $more, true) && array_search('storefront.DE.de_DE', $more, true) !== array_search('storefront.DE.de_DE', $ids, true));

// va_types: the product of each type is one that can show the element of the type
$tp = $tmp . '/acs-types';
$typeFiles = [
    'product_abstract.csv' => ['product-abstract', "abstract_sku\nCFG-A\nBUN\nOPT-2\nMU-A\nMU-B\nPU-A\n"],
    'product_concrete.csv' => ['product-concrete', "abstract_sku,concrete_sku,bundled\nCFG-A,CFG-1,\nBUN,ZERO-1,0\nBUN,BUN-1,X-1/0\nBUN,BUN-2,\"CFG-1/2,PU-1/1\"\nMU-A,MU-1,\nMU-B,MU-2,\nPU-A,PU-1,\n"],
    'product_configuration.csv' => ['product-configuration', "concrete_sku,configurator_key\nGONE-1,DATE_TIME_CONFIGURATOR\nCFG-1,DATE_TIME_CONFIGURATOR\n"],
    'product_option.csv' => ['product-option', "abstract_product_skus,group_name_translation_key\n\"GONE,OPT-2\",product.option.group.name.warranty\n"],
    'product_measurement_sales_unit.csv' => ['product-measurement-sales-unit', "sales_unit_key,concrete_sku,code,is_displayed\nsu-1,MU-1,ITEM,1\nsu-2,MU-2,METR,1\nsu-3,MU-2,ITEM,1\n"],
    'product_packaging_unit.csv' => ['product-packaging-unit', "concrete_sku,lead_product_sku\nGONE-2,GONE-2\nPU-1,PU-1\n"],
    'merchant_product_offer.csv' => ['merchant-product-offer', "product_offer_reference,concrete_sku,is_active,approval_status\nO-1,GONE-3,1,approved\nO-2,MU-1,0,approved\nO-3,MU-2,1,denied\nO-4,PU-1,1,approved\n"],
    'gift_card_abstract_configuration.csv' => ['gift-card-abstract-configuration', "abstract_sku\nGONE-4\n"],
];
$typeMap = [];
foreach ($typeFiles as $name => [$entity, $content]) {
    acs_files($tp, ['data/import/' . $name => $content]);
    $typeMap[$tp . '/data/import/' . $name] = $entity;
}
$skipped = [];
$types = va_types($typeMap, $tp, $skipped);
check('va_types: a bundle is a row with a bundled quantity above 0, not `bundled` 0 or a quantity 0', ($types['bundle'][0] ?? '') === 'BUN-2');
check('va_types: the configurable and packaging unit product exists in the product data of the import', ($types['configurable'][0] ?? '') === 'CFG-1' && ($types['packaging-unit'][0] ?? '') === 'PU-1');
check('va_types: the option product is the first SKU of the option rows that the import data holds', ($types['product-option'][0] ?? '') === 'OPT-2');
check('va_types: the measurement unit product has 2 or more displayed sales units', ($types['measurement-unit'][0] ?? '') === 'MU-2');
check('va_types: the offer is active, approved and of a product of the import data', ($types['product-offer'][0] ?? '') === 'PU-1');
check('va_types: a type whose rows name only products outside the import data is left out with that reason', !isset($types['gift-card']) && str_contains($skipped['gift-card'] ?? '', 'GONE-4') && str_contains($skipped['gift-card'] ?? '', 'not in the product data of the import'));
$typeMap = array_filter($typeMap, static fn (string $entity): bool => !in_array($entity, ['product-abstract', 'product-concrete'], true));
check('va_types: without product files in the import data the first row counts (nothing to compare)', (va_types($typeMap, $tp)['configurable'][0] ?? '') === 'GONE-1');

$m = project('acs-mp-off');
setup_edit($m, ["project: { purpose: project, name: acme-shop }\n" => "project: { purpose: project, name: acme-shop }\nservices:\n  applications_disabled: [merchant-portal]   # off\nstores:\n  - { name: DE, locales: [en_US], currencies: [EUR] }\n"]);
acs_files($m, ['deploy.dev.yml' => "groups:\n    EU:\n        applications:\n            boffice_eu:\n                application: backoffice\n            mportal_eu:\n                application: merchant-portal\n            glue_eu:\n                application: glue\n"]);
acs_write($m);
$text = (string) file_get_contents($m . '/.ai-dev/verifier-acs.md');
$ids = va_read_ids($text);
check('Merchant Portal switched off: no app.merchant-portal AC, a left-out line says why', !in_array('app.merchant-portal', $ids, true) && str_contains($text, '- `app.merchant-portal`: switched off (services.applications_disabled'));
check('Merchant Portal switched off: the other kept applications keep their probe; one not in the deploy file is left out', in_array('app.backoffice', $ids, true) && in_array('app.glue', $ids, true) && str_contains($text, '- `app.glue-backend`: not an application of deploy.dev.yml'));
check('no translated locale: left out with the reason', !preg_grep('/^translation/', $ids) && str_contains($text, '- `translation`: no translated locale'));

$dm = project('acs-demo');
setup_edit($dm, ["project: { purpose: project, name: acme-shop }\n" => "project: { purpose: demo, name: acme-shop }\nstores:\n  - { name: DE, locales: [en_US], currencies: [EUR] }\n"]);
acs_files($dm, ['tests/cypress-tests/cypress/e2e/smoke/cart.cy.ts' => "it('x', () => {});\n"]);
acs_write($dm);
$text = (string) file_get_contents($dm . '/.ai-dev/verifier-acs.md');
check('purpose demo runs the smoke spec, not the full suite', in_array('cypress.smoke', va_read_ids($text), true) && !in_array('cypress.full', va_read_ids($text), true) && str_contains($text, 'in tests/cypress-tests, `npx cypress run --spec "cypress/e2e/smoke/**/*"`'));

$n = project('acs-none');
[$code, $out] = acs_write($n);
check('verifier-acs write with no store in the setup: exit 2, nothing written', $code === 2 && str_contains($out, 'no store in .ai-dev/project-setup.md') && !is_file($n . '/.ai-dev/verifier-acs.md'));
unlink($n . '/.ai-dev/project-setup.md');
[$code] = acs_write($n);
check('verifier-acs write with no setup file: exit 2', $code === 2);

$v = project('acs-done');
$ids = acs_ready($v);
owner_verdicts($v, $ids);
unlink($v . '/.ai-dev/verifier-acs.md');
[$code, $out] = step($v, ['done', 'boot-and-verify']);
check('done boot-and-verify without .ai-dev/verifier-acs.md: in-progress, named', $code === 1 && str_contains($out, '.ai-dev/verifier-acs.md missing'));
acs_write($v);
$before = (string) file_get_contents($v . '/.ai-dev/project-setup.md') . (string) file_get_contents($v . '/.ai-dev/evidence/boot-and-verify.md');
[$code, $out] = step($v, ['done', 'boot-and-verify', '--expect', (string) count($ids)]);
check('done boot-and-verify --expect <N>: exit 2, nothing written', $code === 2 && str_contains($out, '--expect belongs to done build only') && file_get_contents($v . '/.ai-dev/project-setup.md') . file_get_contents($v . '/.ai-dev/evidence/boot-and-verify.md') === $before);
$gone = 'cart.DE';
owner_verdicts($v, array_values(array_diff($ids, [$gone])));
[$code, $out] = step($v, ['done', 'boot-and-verify']);
check('done boot-and-verify refuses an id of the list with no verdict: in-progress, the id named, no END line', $code === 1 && str_contains($out, "no verdict for AC {$gone} of .ai-dev/verifier-acs.md") && !str_contains(runlog($v), 'boot-and-verify | END'));
file_put_contents($v . '/.ai-dev/verifier-acs.md', str_replace("`{$gone}`", '`cart-removed`', (string) file_get_contents($v . '/.ai-dev/verifier-acs.md')));
[$code, $out] = step($v, ['done', 'boot-and-verify', '--deviations', "AC {$gone} not checked"]);
check('a list edited by hand (an id dropped): in-progress, "not the built list"', $code === 1 && str_contains($out, ".ai-dev/verifier-acs.md is not the built list (not in the file: {$gone}; not built: cart-removed)"));
acs_write($v);
[$code, $out] = step($v, ['done', 'boot-and-verify', '--deviations', "AC {$gone} not checked: no cart page"]);
check('a removed id named in --deviations as `AC <id>`: done', $code === 0 && str_starts_with(row($v, 'boot-and-verify'), '| boot-and-verify | done |') && str_contains((string) file_get_contents($v . '/.ai-dev/evidence/boot-and-verify.md'), "no verdict, named in --deviations: {$gone}"));
step($v, ['start', 'boot-and-verify']);
owner_verdicts($v, $ids, ['cypress.full' => 'PASS 42 passing, 0 failing'], ['wording.basket' => 'PASS checked']);
[$code, $out] = step($v, ['done', 'boot-and-verify']);
$evidence = (string) file_get_contents($v . '/.ai-dev/evidence/boot-and-verify.md');
check('an added id beyond the list: done, the evidence names it', $code === 0 && str_contains($evidence, 'added: wording.basket'));
check('the evidence records which Cypress run ran and its result', str_contains($evidence, '- cypress: cypress.full — PASS 42 passing, 0 failing'));
step($v, ['start', 'boot-and-verify']);
owner_verdicts($v, $ids, [], ['wording.basket' => 'FAIL title="shopping_cart"']);
[$code, $out] = step($v, ['done', 'boot-and-verify']);
check('a FAIL of an added id still keeps the step in-progress', $code === 1 && str_contains($out, 'FAIL or BLOCKED for AC wording.basket'));

$bd = project('acs-build', true);
owner_verdicts($bd, acs_ready($bd));
[$code, $out] = step($bd, ['done', 'build', '--state', 'demo']);
check('done build without --expect: the ids of .ai-dev/verifier-acs.md, done', $code === 0 && str_contains((string) file_get_contents($bd . '/.ai-dev/evidence/build.md'), '.ai-dev/verifier-acs.md: '));

// --- done boot-and-verify and done build: each AC needs a verdict of its owner (verifier-run.php or the verifier) ---
/**
 * Writes the verdicts by owner (va_read_owners() of .ai-dev/verifier-acs.md): a script id goes to
 * .ai-dev/verifier-script.json with `at` = $at (default now), any other id to .ai-dev/verifier-report.md.
 *
 * @param list<string> $ids
 * @param array<string, string> $set id => verdict and reason (default `PASS checked`)
 * @param array<string, string> $report more lines of the verifier report: id => verdict and reason
 */
function owner_verdicts(string $project, array $ids, array $set = [], array $report = [], ?int $at = null): void
{
    $owners = va_read_owners((string) file_get_contents($project . '/.ai-dev/verifier-acs.md'));
    $script = [];
    $lines = [];
    foreach ($ids as $id) {
        $text = $set[$id] ?? 'PASS checked';
        if (($owners[$id] ?? 'verifier') === 'script') {
            $parts = explode(' ', $text, 2);
            $script[$id] = ['verdict' => $parts[0], 'reason' => $parts[1] ?? '', 'at' => gmdate('Y-m-d\TH:i:s\Z', $at ?? time())];
        } else {
            $lines[$id] = $text;
        }
    }
    file_put_contents($project . '/.ai-dev/verifier-script.json', (string) json_encode(['verdicts' => $script, 'forVerifier' => array_keys($lines)], JSON_PRETTY_PRINT));
    $lines = array_merge($lines, $report);
    file_put_contents($project . '/.ai-dev/verifier-report.md', acs_report(array_map('strval', array_keys($lines)), $lines));
}

$o = project('owner-verdicts');
$ids = acs_ready($o);
$owners = va_read_owners((string) file_get_contents($o . '/.ai-dev/verifier-acs.md'));
check('the fixture list holds script ids and verifier ids', ($owners['storefront.DE.de_DE'] ?? '') === 'script' && ($owners['search.DE.de_DE'] ?? '') === 'script' && ($owners['cart.DE'] ?? '') === 'verifier');
owner_verdicts($o, $ids);
[$code, $out] = step($o, ['done', 'boot-and-verify']);
$evidence = (string) @file_get_contents($o . '/.ai-dev/evidence/boot-and-verify.md');
check('script verdicts for the script ids and verifier verdicts for the verifier ids: done', $code === 0 && str_starts_with(row($o, 'boot-and-verify'), '| boot-and-verify | done |'));
check('the evidence lists each id with its verdict and its source', str_contains($evidence, '- AC storefront.DE.de_DE: PASS (script) checked') && str_contains($evidence, '- AC cart.DE: PASS (verifier) checked'));
step($o, ['start', 'boot-and-verify']);
owner_verdicts($o, array_values(array_diff($ids, ['auth.DE.de_DE'])), [], ['auth.DE.de_DE' => 'PASS checked by hand']);
[$code, $out] = step($o, ['done', 'boot-and-verify']);
check('a script id with only a verifier verdict (no script BLOCKED): in-progress, the id named', $code === 1 && str_contains($out, 'no script verdict for AC auth.DE.de_DE in .ai-dev/verifier-script.json'));
[$code, $out] = step($o, ['done', 'boot-and-verify', '--deviations', 'AC auth.DE.de_DE not checked']);
check('a script id without a script verdict, named in --deviations as `AC <id>`: done', $code === 0);
step($o, ['start', 'boot-and-verify']);
owner_verdicts($o, $ids, ['search.DE.de_DE' => 'BLOCKED .ai-dev/verifier-data.json missing'], ['search.DE.de_DE' => 'PASS 42 product documents']);
[$code, $out] = step($o, ['done', 'boot-and-verify']);
check('a script BLOCKED replaced by a verifier PASS for that id: done, the source named', $code === 0 && str_contains((string) file_get_contents($o . '/.ai-dev/evidence/boot-and-verify.md'), '- AC search.DE.de_DE: PASS (verifier, after script BLOCKED) 42 product documents'));
step($o, ['start', 'boot-and-verify']);
owner_verdicts($o, $ids, ['search.DE.de_DE' => 'FAIL 0 product documents'], ['search.DE.de_DE' => 'PASS 42 product documents']);
[$code, $out] = step($o, ['done', 'boot-and-verify']);
check('a script FAIL is not replaced by a verifier PASS: in-progress, the id named', $code === 1 && str_contains($out, 'FAIL or BLOCKED for AC search.DE.de_DE'));
owner_verdicts($o, $ids, ['search.DE.de_DE' => 'BLOCKED .ai-dev/verifier-data.json missing']);
[$code, $out] = step($o, ['done', 'boot-and-verify']);
check('a script BLOCKED without a verifier verdict: in-progress, the id named', $code === 1 && str_contains($out, 'FAIL or BLOCKED for AC search.DE.de_DE'));
file_put_contents($o . '/.ai-dev/boot.log', "rebuild\n");
touch($o . '/.ai-dev/boot.log', time() - 100);
owner_verdicts($o, $ids, [], [], time() - 200);
[$code, $out] = step($o, ['done', 'boot-and-verify']);
check('a script verdict older than the last rebuild log: in-progress, the ids named', $code === 1 && str_contains($out, 'script verdict older than the last rebuild log for AC storefront.DE.de_DE'));
owner_verdicts($o, array_values(array_diff($ids, ['cart.DE'])));
[$code, $out] = step($o, ['done', 'boot-and-verify']);
check('a verifier id without a verdict of the verifier: in-progress, only that id named', $code === 1 && str_contains($out, 'no verdict for AC cart.DE of .ai-dev/verifier-acs.md') && !str_contains($out, 'storefront.DE'));
unlink($o . '/.ai-dev/verifier-script.json');
[$code, $out] = step($o, ['done', 'boot-and-verify']);
check('no .ai-dev/verifier-script.json: in-progress, the script ids named', $code === 1 && str_contains($out, 'no script verdict for AC storefront.DE.de_DE'));
file_put_contents($o . '/.ai-dev/verifier-script.json', '{"verdicts": {"storefront.DE.de_DE": {"verdict": "OK", "at": "2026-12-01T10:00:00Z"}}}');
[$code, $out] = step($o, ['done', 'boot-and-verify']);
check('a script entry without a PASS, FAIL or BLOCKED word: in-progress, named', $code === 1 && str_contains($out, 'no PASS, FAIL or BLOCKED word or no readable `at` for storefront.DE.de_DE'));

$ob = project('owner-build', true);
$ids = acs_ready($ob);
owner_verdicts($ob, array_values(array_diff($ids, ['auth.DE.de_DE'])), [], ['auth.DE.de_DE' => 'PASS checked by hand']);
[$code, $out] = step($ob, ['done', 'build', '--state', 'demo']);
check('done build (demo flow) shares the owner rule: a script id with only a verifier verdict is refused', $code === 1 && str_contains($out, 'no script verdict for AC auth.DE.de_DE'));

$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
foreach ($it as $entry) {
    $entry->isDir() && !$entry->isLink() ? @rmdir($entry->getPathname()) : @unlink($entry->getPathname());
}
@rmdir($tmp);

echo "\n{$count} checks, {$failures} failed\n";
exit($failures === 0 ? 0 : 1);

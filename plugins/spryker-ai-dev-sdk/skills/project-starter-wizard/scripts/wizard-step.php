<?php

/**
 * The step bookkeeping of a project-start or demo-prep run: the gate, the evidence file, the row of
 * the Steps table in the state file, and the line in .ai-dev/run.log — in that order, in one call.
 *
 * Usage (from the project root):
 *   php wizard-step.php done <step> [--expect <N>] [--outcome "<one line>"] [--deviations "<text>"] [--hosts-declined] [--result <file>]... [--state <file>]
 *   php wizard-step.php start <step> [--state <file>]
 *   php wizard-step.php note <step> "<progress note>" [--state <file>]
 *   php wizard-step.php resume [--state <file>]
 *   php wizard-step.php close [--state <file>]
 *
 * State files: .ai-dev/project-setup.md (project-starter-wizard) and .ai-dev/demo-prep.md
 * (demo-prep-wizard). A step is found by its row in the Steps table; `build` finds the row
 * `build (project track)`. --state names the file when the step is in both, and for `resume`
 * (default: project-setup.md, else demo-prep.md).
 *
 * done: 1. `validate.php gate --scope define-stores` for define-stores, `gate` for demo-run-sheet, `gate --strict`
 *   for project-data, boot-and-verify and rehearsal (the define-stores scope defers the data rows of a removed store
 *   or locale and the threshold-glossary findings to project-data: they do not gate, and the count goes into the
 *   row note and the evidence file); 2. the files: .ai-dev/verifier-report.md and .ai-dev/verifier-script.json (boot-and-verify, build),
 *   a current .ai-dev/design-acceptance.md (boot-and-verify, build, rehearsal, when a template, style
 *   or theming file changed in the working tree), .ai-dev/rehearsal.md with no pending beat
 *   (rehearsal), the handover report (demo-run-sheet); 3. appends the gate command, its output and
 *   the file checks to .ai-dev/evidence/<step>.md; 4. sets the row: `done` only when every check
 *   passed, else `in-progress (<what is left>)` (a design acceptance that git status cannot check is
 *   a remaining item); 5. on `done`, appends the `| END` line to
 *   .ai-dev/run.log; 6. prints the verdict, the evidence file and the next open step. A `skipped` row
 *   is refused (exit 2, nothing written); a `done` row is left as it is (exit 0, nothing written) —
 *   `start` reopens a step.
 * start: the row becomes `in-progress`; appends `| START run_mode=<mode>` to run.log.
 * note: the row becomes `in-progress` with the note (an interrupted run resumes from it).
 * resume: appends the `RESUME` line to run.log and prints the run mode, whether the answers are
 *   confirmed, the first step that is not done or skipped with its note, and the follow-ups.
 *
 * "Current" design acceptance: newer than every changed template or style file and than the last
 * rebuild log (.ai-dev/boot.log, .ai-dev/reset.log).
 *
 * Timestamps are local time (local-time.php): TZ, else the system zone, else php.ini.
 *
 * A state file must resolve inside the project's .ai-dev/ folder; the working folder must hold composer.json.
 * A verifier report older than the last rebuild log is out of date. `close` runs the rehearsal checks of `done`
 * again. --hosts-declined accepts BLOCKED verdicts whose reason holds `/etc/hosts declined` (no other BLOCKED, no FAIL);
 * it belongs to `done boot-and-verify` only, any other use is a usage error (exit 2, nothing written).
 * --result <file> (done only, repeatable): the RETURN block a sub-agent wrote (VERDICT, FILES, FINDINGS, LEFT, in this
 * order); `done` appends it to the evidence file. Not that format, a VERDICT other than pass or a LEFT other than none
 * is a remaining item. A file that does not resolve (symlinks included) inside .ai-dev/ is refused (exit 2, nothing written).
 * done, start and note write the row under a lock: flock on `<state file>.lock`. A second call waits up to
 * 10 s, then exits 2 and writes nothing. The state file is written to a temporary file and renamed.
 * A line that reads as a verdict line and does not parse is a finding (vd_unreadable() of verdict.php: `VERDICT <id>`
 * at the line start, or a verdict line in Markdown, indented or not in upper case); any other line is prose.
 * The AC ids of boot-and-verify, and of build without --expect: .ai-dev/verifier-acs.md, which
 * boot-and-verify/scripts/verifier-acs.php writes. `done` builds the list again: the file must hold the built ids,
 * and each id needs a verdict of its owner or `AC <id>` in --deviations. Owner `script`: the verdict of
 * .ai-dev/verifier-script.json (verifier-run.php), not older than the last rebuild log; after a script BLOCKED, a
 * verdict line of the verifier report for the id counts instead. Owner `verifier`: the verdict line of the verifier
 * report. More ids in the report are added ACs. The evidence file lists each id with its verdict and source, and
 * the verdict of the cypress.* AC. --expect <N> (build only; with boot-and-verify: exit 2, nothing
 * written): each AC of 1..N needs a verdict line, and no other id is allowed (the check of `verdict.php --expect`).
 * .ai-dev/evidence and .ai-dev/run.log
 * must not be symlinks. An absolute --state inside the project is read as its relative path.
 *
 * Rehearsal verdicts: .ai-dev/rehearsal-verifier-report.md (the first walk), then
 * .ai-dev/rehearsal-rewalk-report.md (the re-walk after a fix batch); a re-walk verdict wins, any other
 * verdict is kept ("not re-walked"). The fix log .ai-dev/rehearsal-fixes.md has one line per fix:
 * `FIX <beat id>[, <beat id>…]: <what changed>` (`FIX none: …` for a fix that touches no beat). A kept
 * verdict is refused when its report is older than the last rebuild log; a beat the fix log names needs
 * its verdict from a re-walk report written after the fix log; a file under src/, config/, data/,
 * frontend/ or public/ that changed after the oldest report in use needs a fix log written after it.
 *
 * Exit codes: 0 done, already done, or recorded; 1 a check failed (the row is in-progress), or resume
 * found no confirmed answer set; 2 usage, no state file, no such row, a skipped row, validate.php not
 * found, or the lock of the state file held for more than 10 s.
 */

declare(strict_types=1);

require_once __DIR__ . '/local-time.php';
require_once __DIR__ . '/../../spryker-customization/scripts/verdict.php';
require_once __DIR__ . '/../../demo-run-sheet/scripts/handover-check.php';

const WS_STATE_FILES = ['.ai-dev/project-setup.md', '.ai-dev/demo-prep.md'];
const WS_RUN_LOG = '.ai-dev/run.log';
const WS_EVIDENCE_DIR = '.ai-dev/evidence';
const WS_DONE_STATUSES = ['done', 'skipped'];

/** Steps whose `done` needs a gate: step => strict. */
const WS_GATED = ['define-stores' => false, 'project-data' => true, 'boot-and-verify' => true, 'rehearsal' => true, 'demo-run-sheet' => false];
/**
 * Steps whose gate runs with `--scope <step>`: step => scope. `gate --scope define-stores` defers the data rows of a
 * removed store or locale and the threshold-glossary findings to project-data; `done project-data` gates them.
 */
const WS_GATE_SCOPE = ['define-stores' => 'define-stores'];
const WS_NEEDS_VERIFIER = ['boot-and-verify', 'build'];
const WS_NEEDS_DESIGN = ['boot-and-verify', 'build', 'rehearsal'];
const WS_VERIFIER_REPORT = '.ai-dev/verifier-report.md';
/** The verdicts of boot-and-verify/scripts/verifier-run.php: the source of an AC whose owner is `script`. */
const WS_SCRIPT_VERDICTS = '.ai-dev/verifier-script.json';
const WS_DESIGN_ACCEPTANCE = '.ai-dev/design-acceptance.md';
const WS_REHEARSAL = '.ai-dev/rehearsal.md';
const WS_REHEARSAL_REPORT = '.ai-dev/rehearsal-verifier-report.md';
const WS_REWALK_REPORT = '.ai-dev/rehearsal-rewalk-report.md';
const WS_FIX_LOG = '.ai-dev/rehearsal-fixes.md';
/** A working-tree file whose change can touch a beat's pages or data. */
const WS_BEAT_CHANGE_PATTERN = '#^(src|config|data|frontend|public)/#';
const WS_DEMO_PREP = '.ai-dev/demo-prep.md';
const WS_HANDOVER = ['.ai-dev/demo-handover-report.html', '.ai-dev/demo-handover-report.md'];
const WS_REBUILD_LOGS = ['.ai-dev/boot.log', '.ai-dev/reset.log'];
const WS_HOSTS_DECLINED = 'done (browser ACs BLOCKED — /etc/hosts declined)';
/** The reason text of a verdict line for a browser AC that could not run because /etc/hosts was declined. */
const WS_HOSTS_REASON = '/etc/hosts declined';
/** The folder a --result file must resolve into, and the RETURN lines of a sub-agent brief, in order. */
const WS_AI_DEV = '.ai-dev';
const WS_RESULT_KEYS = ['VERDICT', 'FILES', 'FINDINGS', 'LEFT'];

/** A working-tree file whose change asks for a design acceptance: templates, styles, theming files. */
const WS_FRONTEND_PATTERN = '#(\.(twig|scss|sass|css|less)$)|(^data/configuration/[^/]+\.ya?ml$)#';

/** Test seam: another validate.php (a fixture). It counts only when AIDEV_HOOK_TEST=1 is set too. */
const WS_VALIDATE_ENV = 'SPRYKER_WIZARD_STEP_VALIDATE';

/** Seconds a call waits for the lock of a state file. */
const WS_LOCK_WAIT = 10;
/** Test seam: another lock wait in seconds. It counts only when AIDEV_HOOK_TEST=1 is set too. */
const WS_LOCK_WAIT_ENV = 'SPRYKER_WIZARD_STEP_LOCK_WAIT';

const WS_HELP = <<<'HELP'
Usage (from the project root):
  php wizard-step.php done <step> [--expect <N>] [--outcome "<one line>"] [--deviations "<text>"] [--hosts-declined] [--result <file>]... [--state <file>]
  php wizard-step.php start <step> [--state <file>]
  php wizard-step.php note <step> "<progress note>" [--state <file>]
  php wizard-step.php resume [--state <file>]
  php wizard-step.php close [--state <file>]

State files: .ai-dev/project-setup.md and .ai-dev/demo-prep.md. <step> is the row in the Steps table
(`build` finds `build (project track)`). --state names the file when needed; resume defaults to
project-setup.md, else demo-prep.md. A state file must resolve (symlinks included) inside the
project's .ai-dev/ folder, and the working folder must hold composer.json; else exit 2, nothing
written.

done      In this order: runs validate.php gate --scope define-stores (define-stores), gate
          (demo-run-sheet) or gate --strict (project-data, boot-and-verify, rehearsal); checks
          the files the step needs (.ai-dev/verifier-report.md and .ai-dev/verifier-script.json for boot-and-verify and build; a .ai-dev/design-acceptance.md
          newer than every changed template, style or theming file and the last rebuild log, for
          boot-and-verify, build and rehearsal; .ai-dev/rehearsal.md with no pending beat, written
          after the last rebuild; the handover report for demo-run-sheet); appends the gate command,
          its output and the checks to .ai-dev/evidence/<step>.md; sets the row to `done`, or to
          `in-progress (<what is left>)` when a check failed; on `done` appends the `| END` line to
          .ai-dev/run.log. Prints the verdict, the evidence file and the next open step.
          define-stores: the scope defers to project-data the data rows of a removed store or locale
          and the threshold-glossary findings (validate.php --help gate). They do not gate; the
          count goes into the evidence file and the row note (`<N> finding(s) deferred to
          project-data`). done project-data runs gate --strict, which gates them.
          When git status cannot run, the design acceptance is not checked, and that is a remaining
          item: the step stays in-progress.
          boot-and-verify, and build without --expect: the AC ids come from .ai-dev/verifier-acs.md
          (boot-and-verify/scripts/verifier-acs.php write). done builds the list again; a file that
          is missing or holds other ids is a remaining item. Each id needs a verdict of its owner
          (the owner field of the list) or `AC <id>` in --deviations. Owner script: the verdict in
          .ai-dev/verifier-script.json (verifier-run.php), not older than the last rebuild log; a
          verifier verdict alone is refused, except after a script BLOCKED: then the verdict line
          of the verifier report for that id counts. Owner verifier: the verdict line of the
          verifier report. More ids in the report are added ACs and are accepted. A FAIL or BLOCKED
          needs `AC <id>` in --deviations. The evidence file lists each id with its verdict and
          its source (script or verifier), and the verdict of the cypress.full or cypress.smoke AC.
          --expect <N>: build only (boot-and-verify: exit 2, nothing written); the ACs are numbered
          1..N. Each of 1..N needs a verdict line, and another id is a finding.
          --outcome: the one-line result for the note and the END line. --deviations: the
          Deviations text of the END line. --hosts-declined (done boot-and-verify only; with another
          step or mode: exit 2, nothing written): the terminal state
          `done (browser ACs BLOCKED — /etc/hosts declined)`; the verifier report is still required,
          and a BLOCKED verdict whose reason holds `/etc/hosts declined` is accepted without
          --deviations (any other BLOCKED, and FAIL, is not).
          --result <file> (done only; give it once per file): the RETURN block that a sub-agent
          wrote to a file under .ai-dev/: the lines VERDICT, FILES, FINDINGS (one line or more)
          and LEFT, in this order, each once. done appends the file to the evidence file. Another
          format, a VERDICT other than pass, or a LEFT other than none is a remaining item. A file
          that is missing or resolves (symlinks included) outside .ai-dev/: exit 2, nothing written.
          A verifier report (.ai-dev/verifier-report.md, .ai-dev/rehearsal-verifier-report.md) older
          than the last rebuild log is out of date. Two verdict lines that disagree for one id, a
          verdict word followed by other than a space or the line end (`PASS-ish`), and a verdict
          line in Markdown, indented or not in upper case (`**VERDICT 2: FAIL**`), are findings.
          rehearsal: one beat row per `### <id>` of `## Needs` in .ai-dev/demo-prep.md (no needs
          list is a finding), each result pass, gap: <text> or blocked: <text>, each with its verdict.
          The verdicts: .ai-dev/rehearsal-verifier-report.md, then .ai-dev/rehearsal-rewalk-report.md
          (a re-walk verdict wins; the others are kept, "not re-walked"). The fix log
          .ai-dev/rehearsal-fixes.md has one line per fix: `FIX <beat id>[, <beat id>…]: <what
          changed>` or `FIX none: <what changed>`. Refused: a kept verdict from a report older than
          the last rebuild log; a beat the fix log names without a verdict in a re-walk report
          written after the fix log; a file under src/, config/, data/, frontend/ or public/ changed
          after the oldest report in use and after the fix log.
          A `skipped` row is refused (exit 2); a `done` row is left as it is (exit 0). Both write
          nothing; `start` reopens a step.
start     The row becomes `in-progress`; appends `| START run_mode=<mode>` to run.log.
note      The row becomes `in-progress` with the note.
resume    Appends the RESUME line to run.log; prints the run mode, whether answers_confirmed_at is
          set, the first step that is not done or skipped with its note, and the follow-ups count.
close     demo-prep only (default state .ai-dev/demo-prep.md): the "prepared" check. Prints the four
          lines of the closing checklist, each with its evidence, and writes them to
          .ai-dev/evidence/close.md: (1) every Steps row done or skipped and the checks of `done
          rehearsal` again (beats, needs list, verdicts, dates); (2) every gap: or blocked: beat in gaps_accepted; (3) the handover report
          present and `handover-check.php all` clean; (4) `harvest.php verify` clean for the
          harvest_root of the state file. Exit 0 all four hold ("prepared" may be said), 1 a line
          fails, 2 usage or no state file.
          `done harvest-source-materials` runs the same `harvest.php verify` and stays in-progress
          while an item of the needs list is neither harvested nor on the gap list.

Lock: done, start and note write the row under a lock (flock on <state file>.lock). A second call
waits up to 10 s, then exits 2 and writes nothing.

Timestamps (run.log, evidence) are local time: TZ, else the system zone, else php.ini.

Exit codes: 0 done, already done, or recorded; 1 a check failed (the row is in-progress), or resume
found no answers_confirmed_at; 2 usage, no state file, no such row, a skipped row, validate.php not
found, or the lock of the state file held for more than 10 s.

HELP;

/**
 * @return array{path: string, rel: string, lines: list<string>, cols: array<string, int>, rows: list<array{index: int, cells: list<string>, step: string, key: string, status: string, note: string, phase: ?string, number: int}>, runMode: string, confirmed: bool, followUps: int}|string the state, or the reason it cannot be read
 */
function ws_load_state(string $root, string $rel): array|string
{
    $outside = ws_outside_ai_dev($root, $rel);
    if ($outside !== null) {
        return $outside;
    }
    $path = $root . '/' . $rel;
    if (!is_file($path)) {
        return "no state file {$rel}";
    }
    $lines = preg_split('/\r\n|\r|\n/', (string) file_get_contents($path)) ?: [];
    $frontmatter = [];
    if (($lines[0] ?? '') === '---') {
        for ($i = 1; $i < count($lines) && $lines[$i] !== '---'; $i++) {
            if (preg_match('/^([A-Za-z_]+)\s*:\s*(.*)$/', $lines[$i], $m)) {
                $frontmatter[$m[1]] = trim((string) preg_replace('/\s+#.*$/', '', $m[2]));
            }
        }
    }
    $cols = [];
    $rows = [];
    $inSteps = false;
    $followUps = 0;
    $section = '';
    foreach ($lines as $index => $line) {
        if (preg_match('/^## (.+)$/', $line, $m)) {
            $section = trim($m[1]);
            $inSteps = false;
            continue;
        }
        if ($section === 'Required follow-ups' && trim($line) !== '' && !str_starts_with(trim($line), '<!--')) {
            $followUps++;
        }
        if ($section !== 'Steps' || !str_starts_with(ltrim($line), '|')) {
            continue;
        }
        $cells = ws_cells($line);
        if (!$inSteps) {
            $names = array_map(static fn (string $c): string => strtolower($c), $cells);
            if (in_array('step', $names, true) && in_array('status', $names, true)) {
                $cols = array_flip($names);
                isset($cols['notes']) && !isset($cols['note']) && $cols['note'] = $cols['notes'];
                $inSteps = true;
            }
            continue;
        }
        if (preg_match('/^-{3,}$/', $cells[0] ?? '')) {
            continue;
        }
        $step = trim((string) preg_replace('/[*`]/', '', $cells[$cols['step']] ?? ''));
        $rows[] = [
            'index' => $index,
            'cells' => $cells,
            'step' => $step,
            'key' => strtolower(trim((string) preg_replace('/\s*\(.*$/', '', $step))),
            'status' => $cells[$cols['status']] ?? '',
            'note' => isset($cols['note']) ? ($cells[$cols['note']] ?? '') : '',
            'phase' => isset($cols['phase']) ? ($cells[$cols['phase']] ?? null) : null,
            'number' => count($rows),
        ];
    }
    if ($rows === []) {
        return "{$rel} has no Steps table (a `## Steps` section with step and status columns)";
    }

    return [
        'path' => $path,
        'rel' => $rel,
        'lines' => $lines,
        'cols' => $cols,
        'rows' => $rows,
        'runMode' => $frontmatter['run_mode'] ?? '(not set)',
        'confirmed' => ($frontmatter['answers_confirmed_at'] ?? '') !== '' && ($frontmatter['answers_confirmed_at'] ?? '') !== 'null',
        'followUps' => $followUps,
    ];
}

/** @return list<string> */
function ws_cells(string $line): array
{
    $inner = trim(trim($line), '|');

    return array_map('trim', preg_split('/(?<!\\\\)\|/', $inner) ?: []);
}

function ws_status_word(string $status): string
{
    return strtolower(trim((string) preg_replace('/^([a-z\/ -]+?)(\s*[(:].*)?$/i', '$1', preg_replace('/[*`]/', '', $status) ?? $status)));
}

function ws_is_closed(string $status): bool
{
    return in_array(ws_status_word($status), WS_DONE_STATUSES, true);
}

/**
 * The state file and the row of $step: the file --state names, else the one file whose table has the step.
 *
 * @return array{0: array<string, mixed>, 1: int}|string the state and the row number, or the reason
 */
function ws_find(string $root, string $step, ?string $stateOption): array|string
{
    $key = strtolower(trim($step));
    $files = $stateOption !== null ? [ws_state_rel($stateOption)] : WS_STATE_FILES;
    $found = [];
    $reasons = [];
    foreach ($files as $rel) {
        $state = ws_load_state($root, $rel);
        if (is_string($state)) {
            $reasons[] = $state;
            continue;
        }
        $hit = null;
        foreach ($state['rows'] as $number => $row) {
            if ($row['key'] === $key || strtolower($row['step']) === $key) {
                $hit = $number;
                break;
            }
        }
        if ($hit !== null) {
            $found[] = [$state, $hit];
        } else {
            $reasons[] = "{$rel} has no row `{$step}` (rows: " . implode(', ', array_column($state['rows'], 'step')) . ')';
        }
    }
    if (count($found) === 1) {
        return $found[0];
    }
    if (count($found) > 1) {
        return "both state files have a row `{$step}`: name one with --state";
    }

    return implode('; ', $reasons);
}

/**
 * A state file must resolve, with symlinks, to a file inside the project's .ai-dev/ folder.
 *
 * @return string|null the reason it does not, null when it does
 */
function ws_outside_ai_dev(string $root, string $rel): ?string
{
    $base = realpath($root . '/.ai-dev');
    $path = $root . '/' . $rel;
    $real = file_exists($path) || is_link($path) ? realpath($path) : (realpath(dirname($path)) !== false ? realpath(dirname($path)) . '/' . basename($path) : false);
    if ($base === false || $real === false || !str_starts_with($real, $base . '/')) {
        return "refused: {$rel} is not a file inside the project's .ai-dev/ folder (symlinks resolved); nothing written";
    }

    return null;
}

/** True when the path exists (or is a link) and does not resolve to itself: a symlink on the way. */
function ws_link_out(string $root, string $rel): bool
{
    $path = $root . '/' . $rel;

    return (file_exists($path) || is_link($path)) && realpath($path) !== $path;
}

function ws_state_rel(string $option): string
{
    return match ($option) {
        'setup', 'project-setup' => '.ai-dev/project-setup.md',
        'demo', 'demo-prep' => '.ai-dev/demo-prep.md',
        default => ltrim((string) preg_replace('#^\./#', '', $option), '/'),
    };
}

/** @param array<string, mixed> $state */
function ws_set_row(array &$state, int $number, ?string $status, ?string $note): void
{
    $row = &$state['rows'][$number];
    $cells = $row['cells'];
    if ($status !== null) {
        $status = str_replace(['|', "\n"], ['/', ' '], $status);
        $cells[$state['cols']['status']] = $status;
        $row['status'] = $status;
    }
    if ($note !== null && isset($state['cols']['note'])) {
        $cells[$state['cols']['note']] = str_replace(['|', "\n"], ['/', ' '], $note);
        $row['note'] = $cells[$state['cols']['note']];
    }
    $row['cells'] = $cells;
    $state['lines'][$row['index']] = '|' . implode('|', array_map(static fn (string $c): string => $c === '' ? ' ' : " {$c} ", $cells)) . '|';
}

/**
 * Writes the state file through a temporary file and a rename, so a reader never sees half a file.
 *
 * @param array<string, mixed> $state
 */
function ws_save(array $state): bool
{
    $target = realpath($state['path']) ?: $state['path'];
    $temp = $target . '.' . getmypid() . '.tmp';
    if (@file_put_contents($temp, implode("\n", $state['lines'])) === false) {
        return false;
    }
    @chmod($temp, (int) @fileperms($target) & 0777 ?: 0644);
    if (!@rename($temp, $target)) {
        @unlink($temp);

        return false;
    }

    return true;
}

/** Seconds a call waits for the lock of a state file. */
function ws_lock_wait(): float
{
    $override = getenv(WS_LOCK_WAIT_ENV);

    return getenv('AIDEV_HOOK_TEST') === '1' && is_string($override) && is_numeric($override) ? (float) $override : WS_LOCK_WAIT;
}

/**
 * Takes the lock of a state file: flock on `<state file>.lock` next to it. Waits up to ws_lock_wait() seconds.
 *
 * @return resource|string the lock handle, or the reason there is none
 */
function ws_lock(string $root, string $rel)
{
    $lockRel = $rel . '.lock';
    if (ws_link_out($root, $lockRel)) {
        return "refused: {$lockRel} is a symlink; nothing written";
    }
    $handle = @fopen($root . '/' . $lockRel, 'c');
    if ($handle === false) {
        return "Cannot open {$lockRel}; nothing written.";
    }
    $wait = ws_lock_wait();
    $until = microtime(true) + $wait;
    while (!flock($handle, LOCK_EX | LOCK_NB)) {
        if (microtime(true) >= $until) {
            fclose($handle);

            return "{$lockRel} is held by another wizard-step call for more than {$wait} s; nothing written. Run the command again when that call has ended.";
        }
        usleep(50000);
    }

    return $handle;
}

/**
 * Sets one row under the lock of its state file: reads the file again, applies $change to the current
 * row, writes the file. Two calls at the same time are serialized, so no row update is lost.
 *
 * @param array<string, mixed> $state the state the row was found in
 * @param callable(array<string, mixed>): array{0: ?string, 1: ?string} $change the current row → [status, note]
 * @return array{state: array<string, mixed>, was: array<string, mixed>}|string the written state and the row before, or the reason nothing was written
 */
function ws_update_row(string $root, array $state, int $number, callable $change): array|string
{
    $rel = $state['rel'];
    $key = $state['rows'][$number]['key'];
    $lock = ws_lock($root, $rel);
    if (is_string($lock)) {
        return $lock;
    }
    try {
        $fresh = ws_load_state($root, $rel);
        if (is_string($fresh)) {
            return $fresh;
        }
        if (($fresh['rows'][$number]['key'] ?? null) !== $key) {
            return "{$rel} changed while this call ran: row {$number} is no longer `{$state['rows'][$number]['step']}`; nothing written";
        }
        $was = $fresh['rows'][$number];
        [$status, $note] = $change($was);
        ws_set_row($fresh, $number, $status, $note);

        return ws_save($fresh) ? ['state' => $fresh, 'was' => $was] : "Cannot write {$rel}.";
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

/** The run.log label of a row: `STEP <n> <name>` or `PHASE <n> <name>`. */
function ws_label(array $row): string
{
    return $row['phase'] !== null && $row['phase'] !== ''
        ? sprintf('PHASE %s %s', $row['phase'], $row['step'])
        : sprintf('STEP %d %s', $row['number'], $row['step']);
}

function ws_log(string $root, string $text): bool
{
    $path = $root . '/' . WS_RUN_LOG;
    if (!is_dir(dirname($path))) {
        @mkdir(dirname($path), 0777, true);
    }

    return @file_put_contents($path, '[' . date('Y-m-d H:i:s') . '] ' . $text . "\n", FILE_APPEND) !== false;
}

/** @param array<string, mixed> $state */
function ws_next_open(array $state, int $after): ?array
{
    foreach ($state['rows'] as $number => $row) {
        if ($number > $after && !ws_is_closed($row['status'])) {
            return $row;
        }
    }

    return null;
}

function ws_slug(string $key): string
{
    return trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($key)), '-') ?: 'step';
}

function ws_validate_path(): string
{
    $override = getenv(WS_VALIDATE_ENV);

    return getenv('AIDEV_HOOK_TEST') === '1' && is_string($override) && $override !== '' ? $override :dirname(__DIR__, 2) . '/spryker-import-tools/scripts/validate.php';
}

/**
 * @param list<string> $command
 * @return array{0: int, 1: string} exit code, output
 */
function ws_run(array $command, string $cwd): array
{
    $process = @proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cwd);
    if (!is_resource($process)) {
        return [127, 'cannot start ' . $command[0]];
    }
    $output = (string) stream_get_contents($pipes[1]);
    $errors = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return [proc_close($process), $output . ($errors !== '' ? ($output !== '' ? "\n" : '') . $errors : '')];
}

/**
 * The gate for a step: the command line, the output, and what is left (null = passed).
 *
 * @return array{command: string, exit: int, output: string, left: ?string, summary: string, deferred: int}
 */
function ws_gate(string $root, bool $strict, ?string $scope = null): array
{
    $validate = ws_validate_path();
    $args = array_merge(['gate'], $strict ? ['--strict'] : [], $scope !== null ? ['--scope', $scope] : []);
    $command = 'php ' . $validate . ' ' . implode(' ', $args);
    [$exit, $output] = ws_run(array_merge([PHP_BINARY, $validate], $args), $root);
    $json = json_decode($output, true);
    $gating = is_array($json) ? (int) ($json['gatingCount'] ?? 0) : 0;
    $warnings = is_array($json) ? (int) ($json['warningCount'] ?? 0) : 0;
    $errors = is_array($json) ? (array) ($json['errors'] ?? []) : [];
    $deferred = is_array($json) ? (int) ($json['deferredCount'] ?? 0) : 0;
    $name = implode(' ', $args);
    if (!is_array($json) || !in_array($exit, [0, 1, 2], true)) {
        return ['command' => $command, 'exit' => $exit, 'output' => $output, 'left' => "{$name} could not run (exit {$exit})", 'summary' => "{$name} could not run (exit {$exit})", 'deferred' => 0];
    }
    if ($exit === 2) {
        $what = $errors !== [] ? 'error: ' . mb_strimwidth((string) $errors[0], 0, 120, '…') : "{$gating} gating finding(s)";

        return ['command' => $command, 'exit' => $exit, 'output' => $output, 'left' => "{$name} red, {$what}", 'summary' => "{$name} red ({$what})", 'deferred' => $deferred];
    }

    return ['command' => $command, 'exit' => $exit, 'output' => $output, 'left' => null, 'deferred' => $deferred,
        'summary' => "{$name} " . ($exit === 0 ? 'ok' : "ok, {$warnings} warning(s)") . ($deferred > 0 ? ', ' . ws_deferred_text($deferred) : '')];
}

/** The text a deferred gate count leaves in the row note and the evidence file. */
function ws_deferred_text(int $deferred): string
{
    return "{$deferred} finding(s) deferred to project-data";
}

/** The newest mtime of the rebuild logs, 0 without one. */
function ws_last_rebuild(string $root): int
{
    $newest = 0;
    foreach (WS_REBUILD_LOGS as $log) {
        if (is_file($root . '/' . $log)) {
            $newest = max($newest, (int) filemtime($root . '/' . $log));
        }
    }

    return $newest;
}

/**
 * The working-tree template, style and theming files git reports as changed or new.
 *
 * @return list<string>|null null when git cannot tell
 */
function ws_frontend_changes(string $root): ?array
{
    return ws_changed_files($root, WS_FRONTEND_PATTERN);
}

/**
 * The working-tree files git reports as changed or new (not deleted) whose path matches $pattern.
 *
 * @return list<string>|null null when git cannot tell
 */
function ws_changed_files(string $root, string $pattern): ?array
{
    [$exit, $output] = ws_run(['git', 'status', '--porcelain', '--untracked-files=all'], $root);
    if ($exit !== 0) {
        return null;
    }
    $files = [];
    foreach (preg_split('/\r\n|\r|\n/', $output) ?: [] as $line) {
        if (strlen($line) < 4 || str_starts_with($line, ' D') || str_starts_with($line, 'D ')) {
            continue;
        }
        $path = substr($line, 3);
        $path = str_contains($path, ' -> ') ? substr($path, strrpos($path, ' -> ') + 4) : $path;
        $path = trim($path, '"');
        if (preg_match($pattern, $path) === 1) {
            $files[] = $path;
        }
    }

    return $files;
}

/**
 * The file checks of a step: one line each, and what is left.
 *
 * @return array{lines: list<string>, left: list<string>}
 */
function ws_file_checks(string $root, string $key, string $deviations = '', bool $hostsDeclined = false, ?int $expect = null): array
{
    $lines = [];
    $left = [];
    $rebuild = ws_last_rebuild($root);
    if (in_array($key, WS_NEEDS_VERIFIER, true)) {
        $path = $root . '/' . WS_VERIFIER_REPORT;
        if (is_file($path) && filesize($path) > 0) {
            ['verdicts' => $verdicts, 'problems' => $problems] = ws_verdicts((string) file_get_contents($path), WS_VERIFIER_REPORT);
            $red = array_map('strval', array_keys(array_filter($verdicts, static fn (array $v): bool => $v[0] !== 'PASS')));
            $lines[] = WS_VERIFIER_REPORT . ': ' . count($verdicts) . ' verdict line(s), ' . count($red) . ' FAIL or BLOCKED' . ($red !== [] ? ' (AC ' . implode(', ', $red) . ')' : '');
            if ($verdicts === []) {
                $left[] = 'verifier report has no `VERDICT <ac>: PASS, FAIL or BLOCKED` line';
            }
            if ($expect !== null && $verdicts !== []) {
                $unlisted = array_filter($red, static fn (string $ac): bool => !ws_red_accepted($ac, $verdicts[$ac], $deviations, $hostsDeclined));
                if ($unlisted !== []) {
                    $left[] = ws_red_text($unlisted, $hostsDeclined);
                }
                foreach (vd_expect_problems(array_map('strval', array_keys($verdicts)), $expect) as $problem) {
                    $left[] = 'verifier report: ' . $problem;
                }
            } elseif ($expect === null) {
                $acs = ws_acs_checks($root, $verdicts, $deviations, $hostsDeclined);
                $lines = array_merge($lines, $acs['lines']);
                $left = array_merge($left, $acs['left']);
            }
            $left = array_merge($left, $problems);
            if ($rebuild > 0 && (int) filemtime($path) < $rebuild) {
                $lines[] = WS_VERIFIER_REPORT . ': older than the last rebuild log';
                $left[] = 'verifier report older than the last rebuild (run the verifier again)';
            }
        } else {
            $lines[] = WS_VERIFIER_REPORT . ': missing';
            $left[] = 'verifier report missing';
        }
    }
    if (in_array($key, WS_NEEDS_DESIGN, true)) {
        $changed = ws_frontend_changes($root);
        if ($changed === null) {
            $lines[] = 'design acceptance: not checked (git status did not run)';
            $left[] = 'design acceptance not checked (git status did not run)';
        } elseif ($changed === []) {
            $lines[] = 'design acceptance: not needed (no changed template, style or theming file)';
        } else {
            $newest = $rebuild;
            foreach ($changed as $file) {
                $newest = max($newest, is_file($root . '/' . $file) ? (int) filemtime($root . '/' . $file) : 0);
            }
            $path = $root . '/' . WS_DESIGN_ACCEPTANCE;
            $count = count($changed) . ' changed template/style/theming file(s), e.g. ' . $changed[0];
            if (!is_file($path)) {
                $lines[] = WS_DESIGN_ACCEPTANCE . ": missing ({$count})";
                $left[] = 'design acceptance missing';
            } elseif ((int) filemtime($path) < $newest) {
                $lines[] = WS_DESIGN_ACCEPTANCE . ": older than the last template/style edit or rebuild ({$count})";
                $left[] = 'design acceptance out of date';
            } else {
                $lines[] = WS_DESIGN_ACCEPTANCE . ": current ({$count})";
            }
        }
    }
    if ($key === 'rehearsal') {
        $rehearsal = ws_rehearsal_checks($root);
        $lines = array_merge($lines, $rehearsal['lines']);
        $left = array_merge($left, $rehearsal['left']);
    }
    if ($key === 'harvest-source-materials') {
        [$ok, $line] = ws_harvest_verify($root);
        $lines[] = 'harvest coverage: ' . $line;
        if (!$ok) {
            $left[] = 'harvest coverage: ' . $line;
        }
    }
    if ($key === 'demo-run-sheet') {
        $present = array_values(array_filter(WS_HANDOVER, static fn (string $f): bool => is_file($root . '/' . $f)));
        $lines[] = $present === [] ? 'handover report: missing (' . implode(' or ', WS_HANDOVER) . ')' : 'handover report: ' . $present[0];
        if ($present === []) {
            $left[] = 'handover report missing';
        } else {
            $hc = hc_run($root, 'all', $present[0], null);
            $lines[] = 'handover-check: ' . trim((string) strtok($hc[1], "\n"));
            if ($hc[0] !== 0) {
                $left[] = 'handover report check failed (' . trim((string) strtok($hc[1], "\n")) . '; .ai-dev/handover-check.txt)';
            }
            foreach (ws_gap_problems($root) as $problem) {
                $left[] = $problem;
            }
        }
    }

    return ['lines' => $lines, 'left' => $left];
}

/** `AC <id>` in --deviations names the id. */
function ws_waived(string $id, string $deviations): bool
{
    return (bool) preg_match('/\bAC\s*' . preg_quote($id, '/') . '(?![\w.-])/i', $deviations);
}

/**
 * A FAIL or BLOCKED verdict that `done` accepts: `AC <id>` in --deviations, or with --hosts-declined a BLOCKED whose
 * reason holds WS_HOSTS_REASON.
 *
 * @param array{0: string, 1: string} $verdict
 */
function ws_red_accepted(string $id, array $verdict, string $deviations, bool $hostsDeclined): bool
{
    return ($hostsDeclined && $verdict[0] === 'BLOCKED' && str_contains($verdict[1], WS_HOSTS_REASON)) || ws_waived($id, $deviations);
}

/** @param array<array-key, string> $ids the FAIL or BLOCKED ids that are not accepted */
function ws_red_text(array $ids, bool $hostsDeclined): string
{
    return 'verdict FAIL or BLOCKED for AC ' . implode(', ', $ids) . ' (name each as `AC <id>` in --deviations to accept it' . ($hostsDeclined ? '; --hosts-declined accepts only a BLOCKED whose reason holds `' . WS_HOSTS_REASON . '`' : '') . ')';
}

/** A list of ids for a message: up to 8, then the count of the others. @param list<string> $ids */
function ws_id_list(array $ids): string
{
    return implode(', ', array_slice($ids, 0, 8)) . (count($ids) > 8 ? ' and ' . (count($ids) - 8) . ' more' : '');
}

/**
 * The verdicts of verifier-run.php (.ai-dev/verifier-script.json): `{"verdicts": {"<id>": {"verdict": "PASS|FAIL|BLOCKED",
 * "reason": "…", "at": "<ISO 8601>"}}}`. An entry without a PASS, FAIL or BLOCKED word or a readable `at` is a problem
 * and no verdict.
 *
 * @return array{verdicts: array<string, array{0: string, 1: string, 2: int}>, problems: list<string>, present: bool}
 */
function ws_script_verdicts(string $root): array
{
    $path = $root . '/' . WS_SCRIPT_VERDICTS;
    if (!is_file($path)) {
        return ['verdicts' => [], 'problems' => [], 'present' => false];
    }
    $data = json_decode((string) file_get_contents($path), true);
    if (!is_array($data) || !is_array($data['verdicts'] ?? null)) {
        return ['verdicts' => [], 'problems' => [WS_SCRIPT_VERDICTS . ' has no `verdicts` object (run verifier-run.php again)'], 'present' => true];
    }
    $verdicts = [];
    $bad = [];
    foreach ($data['verdicts'] as $id => $entry) {
        $word = is_array($entry) ? ($entry['verdict'] ?? null) : null;
        $at = is_array($entry) && is_string($entry['at'] ?? null) ? strtotime($entry['at']) : false;
        if (!in_array($word, ['PASS', 'FAIL', 'BLOCKED'], true) || $at === false) {
            $bad[] = (string) $id;
            continue;
        }
        $verdicts[(string) $id] = [$word, is_string($entry['reason'] ?? null) ? $entry['reason'] : '', $at];
    }
    $problems = $bad === [] ? [] : [WS_SCRIPT_VERDICTS . ': no PASS, FAIL or BLOCKED word or no readable `at` for ' . ws_id_list($bad) . ' (run verifier-run.php again)'];

    return ['verdicts' => $verdicts, 'problems' => $problems, 'present' => true];
}

/**
 * The AC ids of the verifier list (.ai-dev/verifier-acs.md, built again by verifier-acs.php). Each id needs a verdict
 * from its owner (va_read_owners() of the built list; an id without an owner belongs to the verifier):
 * - `script`: the verdict of .ai-dev/verifier-script.json, not older than the last rebuild log. When that verdict is
 *   BLOCKED, a verdict line of the verifier report for the id counts instead. A verifier verdict alone is no verdict.
 * - `verifier`: the verdict line of the verifier report.
 * An id of the report that the list does not hold is an added AC (its verifier verdict counts). An id without its
 * owner's verdict, and a FAIL or BLOCKED, needs `AC <id>` in --deviations (--hosts-declined: see ws_red_accepted()).
 * The evidence lists each id with its verdict and source; the verdict of the cypress.* AC is a line of its own.
 *
 * @param array<string, array{0: string, 1: string}> $verdicts the verdict lines of the verifier report
 * @return array{lines: list<string>, left: list<string>}
 */
function ws_acs_checks(string $root, array $verdicts, string $deviations, bool $hostsDeclined = false): array
{
    require_once dirname(__DIR__, 2) . '/boot-and-verify/scripts/verifier-acs.php';
    ['ids' => $ids, 'problems' => $left] = va_expected($root);
    $built = va_build($root);
    $owners = is_array($built) ? va_read_owners(va_render($built)) : [];
    $script = ws_script_verdicts($root);
    $rebuild = ws_last_rebuild($root);
    $final = [];
    $missing = ['script' => [], 'stale' => [], 'verifier' => []];
    foreach ($ids as $id) {
        $own = $script['verdicts'][$id] ?? null;
        if (($owners[$id] ?? 'verifier') !== 'script') {
            if (isset($verdicts[$id])) {
                $final[$id] = [$verdicts[$id][0], $verdicts[$id][1], 'verifier'];
            } else {
                $missing['verifier'][] = $id;
            }
        } elseif ($own !== null && $own[0] === 'BLOCKED' && isset($verdicts[$id])) {
            $final[$id] = [$verdicts[$id][0], $verdicts[$id][1], 'verifier, after script BLOCKED'];
        } elseif ($own === null) {
            $missing['script'][] = $id;
        } elseif ($rebuild > 0 && $own[2] < $rebuild) {
            $missing['stale'][] = $id;
        } else {
            $final[$id] = [$own[0], $own[1], 'script'];
        }
    }
    $added = array_values(array_diff(array_map('strval', array_keys($verdicts)), $ids));
    foreach ($added as $id) {
        $final[$id] = [$verdicts[$id][0], $verdicts[$id][1], 'verifier, added'];
    }
    $waived = [];
    foreach ($missing as $kind => $list) {
        $waived = array_merge($waived, array_filter($list, static fn (string $id): bool => ws_waived($id, $deviations)));
        $missing[$kind] = array_values(array_filter($list, static fn (string $id): bool => !ws_waived($id, $deviations)));
    }
    $scriptIds = array_keys(array_filter($owners, static fn (string $owner): bool => $owner === 'script'));
    $lines = [VA_FILE . ': ' . count($ids) . ' AC(s), ' . count(array_intersect($ids, $scriptIds)) . ' of them script-owned; ' . count(array_intersect($ids, array_keys($final))) . ' with a verdict of their owner'
        . ($waived !== [] ? '; no verdict, named in --deviations: ' . implode(', ', $waived) : '')
        . ($added !== [] ? '; added: ' . implode(', ', $added) : '')];
    $lines[] = WS_SCRIPT_VERDICTS . ': ' . ($script['present'] ? count($script['verdicts']) . ' verdict(s)' : 'missing');
    $listOk = $left === [];
    $left = array_merge($left, $script['problems']);
    if ($listOk) {
        if ($missing['verifier'] !== []) {
            $left[] = 'no verdict for AC ' . ws_id_list($missing['verifier']) . ' of ' . VA_FILE . ' (hand them to the verifier, or name each as `AC <id>` in --deviations)';
        }
        if ($missing['script'] !== []) {
            $left[] = 'no script verdict for AC ' . ws_id_list($missing['script']) . ' in ' . WS_SCRIPT_VERDICTS . ' (run `php ' . dirname(__DIR__, 2) . '/boot-and-verify/scripts/verifier-run.php`; a verifier verdict counts for a script AC only after a script BLOCKED)';
        }
    }
    if ($missing['stale'] !== []) {
        $left[] = 'script verdict older than the last rebuild log for AC ' . ws_id_list($missing['stale']) . ' (run verifier-run.php again, `--only <id,…>` for these ids)';
    }
    $red = array_keys(array_filter($final, static fn (array $v, int|string $id): bool => $v[0] !== 'PASS' && !ws_red_accepted((string) $id, $v, $deviations, $hostsDeclined), ARRAY_FILTER_USE_BOTH));
    if ($red !== []) {
        $left[] = ws_red_text($red, $hostsDeclined);
    }
    foreach ($ids as $id) {
        if (str_starts_with($id, 'cypress.')) {
            $lines[] = 'cypress: ' . $id . ' — ' . (isset($final[$id]) ? trim($final[$id][0] . ' ' . $final[$id][1]) : 'no verdict');
        }
    }
    foreach ($final as $id => [$word, $reason, $source]) {
        $lines[] = "AC {$id}: {$word} ({$source})" . ($reason !== '' ? ' ' . mb_strimwidth(str_replace(["\r", "\n"], ' ', $reason), 0, 120, '…') : '');
    }

    return ['lines' => $lines, 'left' => $left];
}

/**
 * The checks of the rehearsal: rehearsal.md with beat rows and no pending beat, written after the last
 * rebuild; the beats against the needs list; each result against a current verifier verdict. `done
 * rehearsal` and line 1 of `close` run the same checks.
 *
 * @return array{lines: list<string>, left: list<string>, beats: array<string, string>}
 */
function ws_rehearsal_checks(string $root): array
{
    $lines = [];
    $left = [];
    $rebuild = ws_last_rebuild($root);
    $path = $root . '/' . WS_REHEARSAL;
    if (!is_file($path)) {
        return ['lines' => [WS_REHEARSAL . ': missing'], 'left' => ['rehearsal.md missing'], 'beats' => []];
    }
    $text = (string) file_get_contents($path);
    $beats = ws_rehearsal_beats($text);
    $open = array_keys(array_filter($beats, static fn (string $result): bool => $result === '' || ws_status_word($result) === 'pending'));
    $counts = array_count_values(array_map('ws_status_word', array_values($beats)));
    ksort($counts);
    $summary = $beats === [] ? 'no beat rows' : implode(', ', array_map(static fn ($k, $v): string => "{$v} {$k}", array_keys($counts), $counts));
    if ($beats === []) {
        $left[] = 'rehearsal.md has no beat rows';
    } elseif ($open !== []) {
        $left[] = count($open) . ' beat(s) pending: ' . implode(', ', array_slice($open, 0, 5));
    }
    if ($rebuild > 0 && (int) filemtime($path) < $rebuild) {
        $left[] = 'rehearsal.md older than the last rebuild';
        $summary .= '; older than the last rebuild';
    }
    $lines[] = WS_REHEARSAL . ": {$summary}";
    $merged = ws_rehearsal_verdicts($root);
    $lines = array_merge($lines, $merged['lines']);
    $left = array_merge($left, ws_beat_problems($root, $text), ws_verdict_problems($merged, $text));

    return ['lines' => $lines, 'left' => $left, 'beats' => $beats];
}

/**
 * The verdicts of the rehearsal: the first-walk report, then the re-walk report. A re-walk verdict wins;
 * every other verdict is kept ("not re-walked"). A kept verdict is refused when its report is older than
 * the last rebuild log, or when a change after it touches its beat: a beat the fix log names needs its
 * verdict from a re-walk report written after the fix log, and a changed project file newer than the
 * oldest report in use needs a fix log written after that file.
 *
 * @return array{verdicts: array<string, array{0: string, 1: string}>, problems: list<string>, lines: list<string>}
 */
function ws_rehearsal_verdicts(string $root): array
{
    $verdicts = [];
    $from = [];
    $problems = [];
    $lines = [];
    $mtimes = [];
    foreach ([WS_REHEARSAL_REPORT, WS_REWALK_REPORT] as $file) {
        if (!is_file($root . '/' . $file)) {
            continue;
        }
        $mtimes[$file] = (int) filemtime($root . '/' . $file);
        $read = ws_verdicts((string) file_get_contents($root . '/' . $file), $file);
        $problems = array_merge($problems, $read['problems']);
        foreach ($read['verdicts'] as $id => $verdict) {
            $verdicts[(string) $id] = $verdict;
            $from[(string) $id] = $file;
        }
    }
    if (isset($mtimes[WS_REHEARSAL_REPORT], $mtimes[WS_REWALK_REPORT]) && $mtimes[WS_REWALK_REPORT] < $mtimes[WS_REHEARSAL_REPORT]) {
        $problems[] = WS_REWALK_REPORT . ' older than ' . WS_REHEARSAL_REPORT . ' (a re-walk comes after the first walk: walk the beats again or remove the old re-walk report)';
    }
    $rebuild = ws_last_rebuild($root);
    foreach ($mtimes as $file => $mtime) {
        $ids = array_map('strval', array_keys($from, $file, true));
        if ($rebuild > 0 && $mtime < $rebuild && $ids !== []) {
            $problems[] = "{$file} older than the last rebuild: its verdicts for " . implode(', ', array_slice($ids, 0, 8)) . ' are out of date (walk these beats again)';
            $lines[] = "{$file}: older than the last rebuild log";
        }
    }

    $needs = ws_needs_ids($root);
    $fixTime = 0;
    $fixed = [];
    if (is_file($root . '/' . WS_FIX_LOG)) {
        $fixTime = (int) filemtime($root . '/' . WS_FIX_LOG);
        foreach (preg_split('/\r\n|\r|\n/', (string) file_get_contents($root . '/' . WS_FIX_LOG)) ?: [] as $line) {
            if (!preg_match('/^\W*FIX\b/', $line)) {
                continue;
            }
            if (!preg_match('/^FIX[ \t]+([^:]+?)[ \t]*:[ \t]*\S/', $line, $m)) {
                $problems[] = WS_FIX_LOG . ': `' . mb_strimwidth(trim($line), 0, 50, '…') . '` is not `FIX <beat id>[, <beat id>…]: <what changed>`';
                continue;
            }
            $ids = preg_split('/[\s,]+/', trim($m[1]), -1, PREG_SPLIT_NO_EMPTY) ?: [];
            foreach ($ids === ['none'] ? [] : $ids as $id) {
                if ($needs !== null && !in_array($id, $needs, true)) {
                    $problems[] = WS_FIX_LOG . ": beat {$id} is not in the needs list";
                }
                $fixed[] = $id;
            }
        }
        $fixed = array_values(array_unique($fixed));
        $lines[] = WS_FIX_LOG . ': beats ' . ($fixed === [] ? 'none' : implode(', ', $fixed));
    }
    $rewalkTime = $mtimes[WS_REWALK_REPORT] ?? -1;
    $notRewalked = array_values(array_filter($fixed, static fn (string $id): bool => ($from[$id] ?? null) !== WS_REWALK_REPORT || $rewalkTime < $fixTime));
    if ($notRewalked !== []) {
        $problems[] = 'beat ' . implode(', ', $notRewalked) . ': named in ' . WS_FIX_LOG . ', but no verdict in a ' . WS_REWALK_REPORT . ' written after the fix log (walk these beats again)';
    }

    $used = array_values(array_unique($from));
    if ($used !== []) {
        $oldest = min(array_map(static fn (string $file): int => $mtimes[$file], $used));
        $newer = [];
        foreach (ws_changed_files($root, WS_BEAT_CHANGE_PATTERN) ?? [] as $file) {
            $mtime = is_file($root . '/' . $file) ? (int) filemtime($root . '/' . $file) : 0;
            if ($mtime > $oldest && $mtime > $fixTime) {
                $newer[] = $file;
            }
        }
        if ($newer !== []) {
            $problems[] = count($newer) . ' project file(s) changed after the verifier report and after the fix log (e.g. ' . $newer[0] . '): add `FIX <beat ids>: <what changed>` to ' . WS_FIX_LOG . ', then walk those beats again';
        }
        $rewalked = array_map('strval', array_keys($from, WS_REWALK_REPORT, true));
        $kept = array_map('strval', array_keys($from, WS_REHEARSAL_REPORT, true));
        $covered = $needs === null ? count($verdicts) . ' beat(s)' : count(array_intersect($needs, array_map('strval', array_keys($verdicts)))) . ' of ' . count($needs) . ' need(s)';
        $lines[] = 'verdicts: ' . $covered . ($rewalked === [] ? '' : '; re-walked: ' . implode(', ', $rewalked) . '; not re-walked: ' . ($kept === [] ? 'none' : implode(', ', $kept)));
    }

    return ['verdicts' => $verdicts, 'problems' => array_values(array_unique($problems)), 'lines' => $lines];
}

/**
 * The verdict lines of a verifier report, read line by line with vd_parse() of verdict.php. A verdict
 * word must be followed by white space or the line end (`PASS-ish` is not PASS). A line that
 * vd_unreadable() names is a problem. Two lines that give one id different verdicts are a problem,
 * and the id counts as not PASS.
 *
 * @return array{verdicts: array<string, array{0: string, 1: string}>, problems: list<string>}
 */
function ws_verdicts(string $text, string $file): array
{
    $words = [];
    $reasons = [];
    $problems = [];
    foreach (preg_split('/\r\n|\r|\n/', $text) ?: [] as $line) {
        $parsed = vd_parse($line);
        if ($parsed === []) {
            $id = vd_unreadable($line);
            if ($id !== null) {
                $problems[] = "{$file}: the verdict line of {$id} is not readable (`" . mb_strimwidth(trim($line), 0, 50, '…') . '`; the form is `VERDICT <id>: PASS, FAIL or BLOCKED <reason>` at the line start, no Markdown)';
                $words[$id][] = 'UNCLEAR';
            }
            continue;
        }
        $id = (string) array_key_first($parsed);
        if (!preg_match('/^VERDICT[ \t]+[A-Za-z0-9._-]+:[ \t]*(PASS|FAIL|BLOCKED)(?:\s|$)/', $line)) {
            $problems[] = "{$file}: the verdict line of {$id} has no clear PASS, FAIL or BLOCKED word (`" . mb_strimwidth(trim($line), 0, 50, '…') . '`)';
            $words[$id][] = 'UNCLEAR';
            continue;
        }
        $words[$id][] = $parsed[$id][0];
        $reasons[$id] = $parsed[$id][1];
    }
    $verdicts = [];
    foreach ($words as $id => $list) {
        $distinct = array_values(array_unique($list));
        if (count($distinct) > 1) {
            $problems[] = "{$file}: " . count($list) . " verdict lines for {$id} disagree (" . implode(', ', $list) . ')';
            $verdicts[(string) $id] = ['CONFLICT', ''];
        } else {
            $verdicts[(string) $id] = [$distinct[0], $reasons[$id] ?? ''];
        }
    }

    return ['verdicts' => $verdicts, 'problems' => array_values(array_unique($problems))];
}

/**
 * The harvest coverage check: `harvest.php verify` for the harvest_root of demo-prep.md.
 *
 * @return array{0: bool, 1: string} passed, the first line of its output
 */
function ws_harvest_verify(string $root): array
{
    $path = $root . '/' . WS_DEMO_PREP;
    if (!is_file($path) || !preg_match('/^\s*harvest_root:\s*(\S+)/m', (string) file_get_contents($path), $m)) {
        return [false, 'no harvest_root in ' . WS_DEMO_PREP];
    }
    $harvestRoot = str_starts_with($m[1], '/') ? $m[1] : $root . '/' . $m[1];
    [$exit, $output] = ws_run([PHP_BINARY, dirname(__DIR__, 2) . '/harvest-source-materials/scripts/harvest.php', 'verify', '--root', $harvestRoot, '--needs', WS_DEMO_PREP], $root);

    return [$exit === 0, trim((string) strtok($output, "\n")) . ($exit === 0 ? '' : ' (exit ' . $exit . ')')];
}

/**
 * The beat ids of the needs list: the `### <id> — <title>` headings under `## Needs` of demo-prep.md.
 *
 * @return list<string>|null null when the file or the section is missing
 */
function ws_needs_ids(string $root): ?array
{
    $path = $root . '/' . WS_DEMO_PREP;
    if (!is_file($path)) {
        return null;
    }
    $ids = [];
    $in = false;
    $found = false;
    foreach (preg_split('/\r\n|\r|\n/', (string) file_get_contents($path)) ?: [] as $line) {
        if (preg_match('/^## (.+)$/', $line, $m)) {
            $in = strcasecmp(trim($m[1]), 'Needs') === 0;
            $found = $found || $in;
        } elseif ($in && preg_match('/^###\s+(\S+)/u', $line, $m)) {
            $ids[] = rtrim($m[1], ':');
        }
    }

    return $found ? $ids : null;
}

/**
 * The beats of rehearsal.md against the needs list: one row per need, no other row, a result word
 * from the fixed list.
 *
 * @return list<string>
 */
function ws_beat_problems(string $root, string $rehearsal): array
{
    $needs = ws_needs_ids($root);
    if ($needs === null) {
        return ['no needs list in ' . WS_DEMO_PREP . ' (a `## Needs` section with `### <id> — <title>` headings)'];
    }
    if ($needs === []) {
        return ['the needs list of ' . WS_DEMO_PREP . ' has no `### <id>` heading'];
    }
    $problems = [];
    $seen = [];
    foreach (hc_beats_with_ids($rehearsal) as [$id, , $result]) {
        $seen[] = $id;
        if (!preg_match('/^(pass|pending|gap: \S.*|blocked: \S.*)$/', $result)) {
            $problems[] = "beat {$id}: result `" . mb_substr($result, 0, 30) . '` is not pass, pending, gap: <text> or blocked: <text>';
        }
    }
    foreach (array_diff($needs, $seen) as $id) {
        $problems[] = "need {$id} has no beat row";
    }
    foreach (array_diff($seen, $needs) as $id) {
        $problems[] = "beat {$id} is not in the needs list";
    }
    foreach (array_keys(array_filter(array_count_values($seen), static fn (int $n): bool => $n > 1)) as $id) {
        $problems[] = "beat {$id} has more than one row";
    }

    return $problems;
}

/**
 * Each beat result comes from a verifier verdict. The verifier reports a beat as `VERDICT <beat id>: PASS|FAIL|BLOCKED`
 * in WS_REHEARSAL_REPORT or WS_REWALK_REPORT (the format and parser of verdict.php; ws_rehearsal_verdicts() merges
 * them). A `pass` needs PASS; a `gap:` or `blocked:` beat needs FAIL or BLOCKED as its evidence; a `pending` beat is
 * reported by the pending check.
 *
 * @param array{verdicts: array<string, array{0: string, 1: string}>, problems: list<string>} $merged
 * @return list<string>
 */
function ws_verdict_problems(array $merged, string $rehearsal): array
{
    ['verdicts' => $verdicts, 'problems' => $lineProblems] = $merged;
    $problems = [];
    if ($verdicts === []) {
        $problems[] = WS_REHEARSAL_REPORT . ' has no `VERDICT <beat id>: PASS, FAIL or BLOCKED` line (spryker-verifier runs every beat)';
    }
    foreach (hc_beats_with_ids($rehearsal) as [$id, , $result]) {
        $verdict = $verdicts[$id][0] ?? null;
        if ($result === 'pass') {
            if ($verdict === null) {
                $problems[] = "beat {$id}: result pass has no verifier verdict";
            } elseif ($verdict !== 'PASS') {
                $problems[] = "beat {$id}: result pass, but the verifier verdict is {$verdict}";
            }
        } elseif (preg_match('/^(gap|blocked):/', $result)) {
            if ($verdict === null) {
                $problems[] = "beat {$id}: result `" . mb_substr($result, 0, 30) . '` has no verifier verdict (FAIL or BLOCKED expected)';
            } elseif ($verdict === 'PASS') {
                $problems[] = "beat {$id}: result is a gap or blocked, but the verifier verdict is PASS";
            }
        }
    }

    return $verdicts === [] ? array_slice($problems, 0, 1) : array_merge($lineProblems, $problems);
}

/**
 * Every gap: or blocked: beat must be in `gaps_accepted` of the state file (an entry starts with the beat id).
 *
 * @return list<string>
 */
function ws_gap_problems(string $root): array
{
    $path = $root . '/' . WS_DEMO_PREP;
    $rehearsal = $root . '/' . WS_REHEARSAL;
    if (!is_file($path) || !is_file($rehearsal)) {
        return [];
    }
    $accepted = ws_gaps_accepted((string) file_get_contents($path));
    $problems = [];
    foreach (hc_beats_with_ids((string) file_get_contents($rehearsal)) as [$id, , $result]) {
        if (preg_match('/^(gap|blocked):/', $result) && !in_array($id, $accepted, true)) {
            $problems[] = "beat {$id} ({$result}) is not in gaps_accepted of " . WS_DEMO_PREP;
        }
    }

    return $problems;
}

/**
 * The beat ids of `gaps_accepted` in the front matter: a flow list (`[a, "b: c"]`, also over several
 * lines) or a block list (`- a`). An entry starts with the beat id.
 *
 * @return list<string>
 */
function ws_gaps_accepted(string $text): array
{
    $lines = preg_split('/\r\n|\r|\n/', $text) ?: [];
    $items = [];
    foreach ($lines as $i => $line) {
        if (!preg_match('/^gaps_accepted:[ \t]*(.*)$/', $line, $m)) {
            continue;
        }
        $value = trim($m[1]);
        if (str_starts_with($value, '[')) {
            $flow = $value;
            for ($j = $i + 1; !str_contains(preg_replace('/"[^"]*"|\'[^\']*\'/', '', $flow) ?? $flow, ']') && $j < count($lines); $j++) {
                $flow .= ' ' . trim($lines[$j]);
            }
            $flow = (string) preg_replace('/\][^\]"\']*$/', '', substr($flow, 1));
            preg_match_all('/"[^"]*"|\'[^\']*\'|[^,]+/', $flow, $parts);
            $items = $parts[0];
        } elseif ($value === '' || str_starts_with($value, '#')) {
            for ($j = $i + 1; $j < count($lines) && preg_match('/^[ \t]+(?:#.*|-[ \t]*(.*))$|^[ \t]*$/', $lines[$j], $item); $j++) {
                ($item[1] ?? '') !== '' && $items[] = $item[1];
            }
        }
        break;
    }
    $ids = [];
    foreach ($items as $item) {
        if (preg_match('/^["\']?\s*([^\s:,;"\']+)/', trim($item), $id)) {
            $ids[] = $id[1];
        }
    }

    return $ids;
}

/**
 * The `## Beats` table of rehearsal.md: beat => result.
 *
 * @return array<string, string>
 */
function ws_rehearsal_beats(string $markdown): array
{
    $beats = [];
    $in = false;
    $resultCol = null;
    foreach (preg_split('/\r\n|\r|\n/', $markdown) ?: [] as $line) {
        if (preg_match('/^## (.+)$/', $line, $m)) {
            $in = strcasecmp(trim($m[1]), 'Beats') === 0;
            $resultCol = null;
            continue;
        }
        if (!$in || !str_starts_with(ltrim($line), '|')) {
            continue;
        }
        $cells = ws_cells($line);
        if ($resultCol === null) {
            $resultCol = array_search('result', array_map('strtolower', $cells), true);
            $resultCol = $resultCol === false ? count($cells) - 1 : $resultCol;
            continue;
        }
        if (preg_match('/^-{3,}$/', $cells[0] ?? '')) {
            continue;
        }
        $beats[$cells[0] ?? '?'] = $cells[$resultCol] ?? '';
    }

    return $beats;
}

/**
 * The --result files of `done`: each must resolve (symlinks included) to a file inside the project's .ai-dev/ folder.
 *
 * @param list<string> $paths
 *
 * @return list<string>|string the paths relative to the project, or the reason of the refusal
 */
function ws_result_paths(string $root, array $paths): array|string
{
    $rels = [];
    foreach ($paths as $path) {
        $real = realpath(str_starts_with($path, '/') ? $path : $root . '/' . $path);
        if ($real === false || !is_file($real)) {
            return "refused: --result {$path} is not a file; nothing written";
        }
        if (!str_starts_with($real, $root . '/' . WS_AI_DEV . '/')) {
            return "refused: --result {$path} resolves to {$real}, outside the project's " . WS_AI_DEV . "/ folder; nothing written";
        }
        $rels[] = substr($real, strlen($root) + 1);
    }

    return $rels;
}

/**
 * The check of one sub-agent result: the RETURN lines of the brief (VERDICT, FILES, FINDINGS, LEFT, in this
 * order, each once; FINDINGS may go on over the next lines), VERDICT pass and LEFT none. Blank lines are allowed.
 *
 * @return array{left: list<string>, evidence: string}
 */
function ws_result_check(string $root, string $rel): array
{
    $text = (string) file_get_contents($root . '/' . $rel);
    $seen = [];
    $values = [];
    $problem = null;
    foreach (preg_split('/\R/', $text) ?: [] as $i => $line) {
        if (trim($line) === '') {
            continue;
        }
        if (preg_match('/^(' . implode('|', WS_RESULT_KEYS) . '):[ \t]*(.*)$/', $line, $m)) {
            $expected = WS_RESULT_KEYS[count($seen)] ?? null;
            if ($m[1] !== $expected) {
                $problem = $expected === null ? "a second {$m[1]} line" : "{$m[1]} where {$expected} belongs";

                break;
            }
            $seen[] = $m[1];
            $values[$m[1]] = trim($m[2]);

            continue;
        }
        if (end($seen) !== 'FINDINGS') {
            $problem = 'line ' . ($i + 1) . ' is not a RETURN line';

            break;
        }
    }
    if ($problem === null && count($seen) < count(WS_RESULT_KEYS)) {
        $problem = 'no ' . WS_RESULT_KEYS[count($seen)] . ' line';
    }
    $left = [];
    if ($problem !== null) {
        $left[] = "result {$rel}: not the RETURN format ({$problem}) — send the brief once more";
    } else {
        preg_match('/^pass\b/i', $values['VERDICT']) || $left[] = "result {$rel}: VERDICT {$values['VERDICT']}";
        strcasecmp($values['LEFT'], 'none') === 0 || $left[] = "result {$rel}: LEFT {$values['LEFT']}";
    }

    return ['left' => $left, 'evidence' => "Sub-agent result: `{$rel}`\n\n```\n" . rtrim($text) . "\n```"];
}

/**
 * @param array<string, string|bool|list<string>> $options
 */
function ws_done(string $root, string $step, array $options): int
{
    $found = ws_find($root, $step, $options['state'] ?? null);
    if (is_string($found)) {
        fwrite(STDERR, $found . "\n");

        return 2;
    }
    [$state, $number] = $found;
    $row = $state['rows'][$number];
    $key = $row['key'];
    if (!empty($options['hosts-declined']) && $key !== 'boot-and-verify') {
        fwrite(STDERR, "--hosts-declined belongs to done boot-and-verify only, not to {$row['step']}. Nothing written. Run: php wizard-step.php --help\n");

        return 2;
    }
    $word = ws_status_word($row['status']);
    if ($word === 'skipped') {
        fwrite(STDERR, "refused: {$state['rel']} row `{$row['step']}` is `{$row['status']}` — a skipped step is not closed with done; nothing written\n");

        return 2;
    }
    if ($word === 'done') {
        echo "already done: {$state['rel']} row `{$row['step']}` = {$row['status']} — nothing written\n";

        return 0;
    }
    $expect = isset($options['expect']) && is_string($options['expect']) ? (int) $options['expect'] : null;
    if ($expect !== null && $key !== 'build') {
        fwrite(STDERR, "--expect belongs to done build only, not to {$row['step']}: done boot-and-verify takes its AC ids from .ai-dev/verifier-acs.md (verifier-acs.php write). Nothing written.\n");

        return 2;
    }
    $results = ws_result_paths($root, is_array($options['result'] ?? null) ? $options['result'] : []);
    if (is_string($results)) {
        fwrite(STDERR, $results . "\n");

        return 2;
    }
    $left = [];
    $evidence = [];
    $gateSummary = null;
    if (array_key_exists($key, WS_GATED)) {
        if (!is_file(ws_validate_path())) {
            fwrite(STDERR, 'validate.php not found at ' . ws_validate_path() . "\n");

            return 2;
        }
        $gate = ws_gate($root, WS_GATED[$key], WS_GATE_SCOPE[$key] ?? null);
        $gateSummary = $gate['summary'];
        $evidence[] = "Gate: `{$gate['command']}` (exit {$gate['exit']})\n\n```json\n" . rtrim($gate['output']) . "\n```";
        if ($gate['deferred'] > 0) {
            $evidence[] = 'Deferred: ' . ws_deferred_text($gate['deferred']) . ' (`deferred` and `deferredFindings` in the gate output; `done project-data` runs `gate --strict`, which gates them).';
        }
        if ($gate['left'] !== null) {
            $left[] = $gate['left'];
        }
    }
    $files = ws_file_checks($root, $key, is_string($options['deviations'] ?? null) ? $options['deviations'] : '', !empty($options['hosts-declined']), $expect);
    $left = array_merge($left, $files['left']);
    if ($files['lines'] !== []) {
        $evidence[] = "Files:\n" . implode("\n", array_map(static fn (string $l): string => '- ' . $l, $files['lines']));
    }
    foreach ($results as $resultRel) {
        $result = ws_result_check($root, $resultRel);
        $left = array_merge($left, $result['left']);
        $evidence[] = $result['evidence'];
    }
    if ($evidence === []) {
        $evidence[] = 'No gate and no file check for this step.';
    }

    $done = $left === [];
    $status = $done ? (!empty($options['hosts-declined']) ? WS_HOSTS_DECLINED : 'done') : 'in-progress (' . implode('; ', $left) . ')';
    $evidenceRel = WS_EVIDENCE_DIR . '/' . ws_slug($key) . '.md';
    $block = sprintf("\n## %s — wizard-step done %s: %s\n\n%s\n\nResult: %s\n", date('Y-m-d H:i:s'), $row['step'], $done ? 'done' : 'not done', implode("\n\n", $evidence), $status);
    if (!is_dir($root . '/' . WS_EVIDENCE_DIR)) {
        @mkdir($root . '/' . WS_EVIDENCE_DIR, 0777, true);
    }
    if (ws_link_out($root, $evidenceRel) || @file_put_contents($root . '/' . $evidenceRel, $block, FILE_APPEND) === false) {
        fwrite(STDERR, "Cannot write {$evidenceRel}; the row is unchanged.\n");

        return 2;
    }

    $outcome = isset($options['outcome']) && is_string($options['outcome']) && $options['outcome'] !== '' ? $options['outcome'] : null;
    $deferredNote = isset($gate) && $gate['deferred'] > 0 ? ws_deferred_text($gate['deferred']) . ' — ' : '';
    $note = $done ? ($outcome !== null ? $outcome . ' — ' : '') . $deferredNote . 'evidence: ' . $evidenceRel : null;
    $updated = ws_update_row($root, $state, $number, static fn (array $current): array => [$status, $note]);
    if (is_string($updated)) {
        fwrite(STDERR, $updated . "\n");

        return 2;
    }
    $state = $updated['state'];
    if ($done) {
        $deviations = isset($options['deviations']) && is_string($options['deviations']) && $options['deviations'] !== '' ? ' · Deviations: ' . $options['deviations'] : '';
        ws_log($root, ws_label($row) . ' | END ' . $status . ($outcome !== null ? ' — ' . $outcome : '') . $deviations);
    }

    echo $done
        ? "done: {$row['step']}" . ($gateSummary !== null ? " — {$gateSummary}" : '') . "\n"
        : "not done: {$row['step']} is in-progress (" . implode('; ', $left) . ")\n";
    echo "evidence: {$evidenceRel}\n";
    echo "state: {$state['rel']} row `{$row['step']}` = {$status}" . ($done ? '; run.log END appended' : '') . "\n";
    if ($done) {
        $next = ws_next_open($state, -1);
        echo $next === null
            ? "next: none — every row is done or skipped\n"
            : "next: {$next['step']} ({$next['status']}) — run_mode {$state['runMode']}\n";
    }

    return $done ? 0 : 1;
}

/**
 * The closing check of a demo-prep run: the four lines of "What prepared means", each with its evidence.
 *
 * @param array<string, string|bool> $options
 */
function ws_close(string $root, array $options): int
{
    $rel = ws_state_rel(is_string($options['state'] ?? null) ? $options['state'] : 'demo-prep');
    $state = ws_load_state($root, $rel);
    if (is_string($state)) {
        fwrite(STDERR, $state . "\n");

        return 2;
    }
    $checks = [];
    $open = array_values(array_filter($state['rows'], static fn (array $r): bool => !ws_is_closed($r['status'])));
    $rehearsal = ws_rehearsal_checks($root);
    $beats = $rehearsal['beats'];
    $problems = array_merge(array_map(static fn (array $r): string => 'step ' . $r['step'] . ' is ' . $r['status'], array_slice($open, 0, 3)), $rehearsal['left']);
    $checks[] = ['Every beat rehearsed', $problems, count($beats) . ' beat(s), ' . count($state['rows']) . ' step row(s)'];
    $gapProblems = ws_gap_problems($root);
    $checks[] = ['Every gap named and accepted', $gapProblems, count(array_filter($beats, static fn (string $r): bool => (bool) preg_match('/^(gap|blocked):/', $r))) . ' gap or blocked beat(s)'];
    $present = array_values(array_filter(WS_HANDOVER, static fn (string $f): bool => is_file($root . '/' . $f)));
    $handover = [];
    if ($present === []) {
        $handover[] = 'handover report missing (' . implode(' or ', WS_HANDOVER) . ')';
        $handoverEvidence = 'missing';
    } else {
        $hc = hc_run($root, 'all', $present[0], null);
        $handoverEvidence = $present[0] . ': ' . trim((string) strtok($hc[1], "\n"));
        $hc[0] !== 0 && $handover[] = 'handover-check failed: ' . trim((string) strtok($hc[1], "\n"));
    }
    $checks[] = ['The handover report produced', $handover, $handoverEvidence];
    [$harvestOk, $harvestLine] = ws_harvest_verify($root);
    $checks[] = ['The material recorded with its coverage', $harvestOk ? [] : [$harvestLine], $harvestLine];

    $failed = false;
    $out = [];
    foreach ($checks as $i => [$title, $issues, $evidence]) {
        $failed = $failed || $issues !== [];
        $out[] = sprintf('%d. %s: %s — %s', $i + 1, $title, $issues === [] ? 'OK' : 'NOT MET', $issues === [] ? $evidence : implode('; ', array_slice($issues, 0, 3)));
    }
    @mkdir($root . '/' . WS_EVIDENCE_DIR, 0777, true);
    ws_link_out($root, WS_EVIDENCE_DIR . '/close.md') || @file_put_contents($root . '/' . WS_EVIDENCE_DIR . '/close.md', sprintf("\n## %s — wizard-step close\n\n%s\n", date('Y-m-d H:i:s'), implode("\n", array_map(static fn (string $l): string => '- ' . $l, $out))), FILE_APPEND);
    echo implode("\n", $out) . "\n" . ($failed ? 'NOT prepared: report what is left as it is.' : 'Prepared: all four lines hold.') . ' Evidence: ' . WS_EVIDENCE_DIR . "/close.md\n";

    return $failed ? 1 : 0;
}

/** @param array<string, string|bool> $options */
function ws_start(string $root, string $step, array $options): int
{
    $found = ws_find($root, $step, $options['state'] ?? null);
    if (is_string($found)) {
        fwrite(STDERR, $found . "\n");

        return 2;
    }
    [$state, $number] = $found;
    $row = $state['rows'][$number];
    $updated = ws_update_row($root, $state, $number, static fn (array $current): array => [ws_status_word($current['status']) === 'in-progress' ? $current['status'] : 'in-progress', null]);
    if (is_string($updated)) {
        fwrite(STDERR, $updated . "\n");

        return 2;
    }
    $was = $updated['was']['status'];
    $status = $updated['state']['rows'][$number]['status'];
    if (!ws_log($root, ws_label($row) . ' | START run_mode=' . $state['runMode'])) {
        fwrite(STDERR, 'Cannot write ' . WS_RUN_LOG . ".\n");

        return 2;
    }
    echo "started: {$row['step']} ({$state['rel']}: {$was} → {$status}); run.log START appended, run_mode {$state['runMode']}\n";
    if (ws_is_closed($was)) {
        echo "note: the row was `{$was}`; it is open again\n";
    }

    return 0;
}

/** @param array<string, string|bool> $options */
function ws_note(string $root, string $step, string $note, array $options): int
{
    $found = ws_find($root, $step, $options['state'] ?? null);
    if (is_string($found)) {
        fwrite(STDERR, $found . "\n");

        return 2;
    }
    [$state, $number] = $found;
    $row = $state['rows'][$number];
    $updated = ws_update_row($root, $state, $number, static fn (array $current): array => [ws_status_word($current['status']) === 'in-progress' ? $current['status'] : 'in-progress', $note]);
    if (is_string($updated)) {
        fwrite(STDERR, $updated . "\n");

        return 2;
    }
    echo "noted: {$row['step']} = in-progress — {$updated['state']['rows'][$number]['note']}\n";

    return 0;
}

/** @param array<string, string|bool> $options */
function ws_resume(string $root, array $options): int
{
    $rel = isset($options['state']) && is_string($options['state'])
        ? ws_state_rel($options['state'])
        : (is_file($root . '/' . WS_STATE_FILES[0]) ? WS_STATE_FILES[0] : WS_STATE_FILES[1]);
    $state = ws_load_state($root, $rel);
    if (is_string($state)) {
        fwrite(STDERR, $state . "\n");

        return 2;
    }
    $next = ws_next_open($state, -1);
    $from = $next === null ? 'nothing open — every row is done or skipped' : ws_label($next) . ' (' . $next['status'] . ($next['note'] !== '' ? ': ' . $next['note'] : '') . ')';
    $line = 'RESUME — ' . ($state['confirmed'] ? 'continuing from ' . $from : 'answers not confirmed (no answers_confirmed_at): collection restarts; first open row ' . $from);
    if (!ws_log($root, $line)) {
        fwrite(STDERR, 'Cannot write ' . WS_RUN_LOG . ".\n");

        return 2;
    }
    echo "state: {$rel} — run_mode {$state['runMode']}, answers_confirmed_at " . ($state['confirmed'] ? 'set' : 'MISSING') . "\n";
    echo $state['confirmed']
        ? 'resume from: ' . $from . "\n"
        : "not confirmed: the file is an interrupted collection — collect and confirm the answers; first open row {$from}\n";
    echo "required follow-ups: {$state['followUps']} line(s)\n";
    echo "run.log: RESUME appended\n";

    return $state['confirmed'] ? 0 : 1;
}

/**
 * @param list<string> $argv
 */
function ws_main(array $argv): int
{
    lt_use_local_timezone();
    $args = array_slice($argv, 1);
    if ($args === [] || array_intersect($args, ['--help', '-h', 'help']) !== []) {
        echo WS_HELP;

        return $args === [] ? 2 : 0;
    }
    $options = [];
    $positional = [];
    for ($i = 0, $n = count($args); $i < $n; $i++) {
        $arg = $args[$i];
        if ($arg === '--hosts-declined') {
            $options['hosts-declined'] = true;
        } elseif ($arg === '--result') {
            if (!isset($args[$i + 1])) {
                fwrite(STDERR, "--result needs a file. Run: php wizard-step.php --help\n");

                return 2;
            }
            $options['result'][] = $args[++$i];
        } elseif (in_array($arg, ['--state', '--outcome', '--deviations', '--expect'], true)) {
            if (!isset($args[$i + 1])) {
                fwrite(STDERR, "{$arg} needs a value. Run: php wizard-step.php --help\n");

                return 2;
            }
            $options[substr($arg, 2)] = $args[++$i];
            if ($arg === '--expect' && (!ctype_digit($options['expect']) || (int) $options['expect'] < 1)) {
                fwrite(STDERR, "--expect needs a whole number of 1 or more. Run: php wizard-step.php --help\n");

                return 2;
            }
        } elseif (str_starts_with($arg, '--')) {
            fwrite(STDERR, "Unknown option {$arg}. Run: php wizard-step.php --help\n");

            return 2;
        } else {
            $positional[] = $arg;
        }
    }
    $root = (string) realpath((string) getcwd());
    if (!is_file($root . '/composer.json')) {
        fwrite(STDERR, "Not a project root (no composer.json in {$root}): run from the project root. Nothing written.\n");

        return 2;
    }
    if (file_exists($root . '/.ai-dev') && realpath($root . '/.ai-dev') !== $root . '/.ai-dev') {
        fwrite(STDERR, "refused: .ai-dev is a symlink to " . realpath($root . '/.ai-dev') . ", outside the project; nothing written\n");

        return 2;
    }
    foreach (['.ai-dev/evidence', WS_RUN_LOG] as $target) {
        if (ws_link_out($root, $target)) {
            fwrite(STDERR, "refused: {$target} resolves to " . realpath($root . '/' . $target) . ", not to its place in the project; nothing written\n");

            return 2;
        }
    }
    if (isset($options['state']) && is_string($options['state']) && str_starts_with($options['state'], '/')) {
        $dir = realpath(dirname($options['state']));
        if ($dir === false || !str_starts_with($dir . '/', $root . '/')) {
            fwrite(STDERR, "refused: --state {$options['state']} is outside the project; nothing written\n");

            return 2;
        }
        $options['state'] = ltrim(substr($dir, strlen($root)) . '/' . basename($options['state']), '/');
    }
    $mode = $positional[0] ?? '';
    $step = $positional[1] ?? '';
    if (!empty($options['hosts-declined']) && $mode !== 'done') {
        fwrite(STDERR, "--hosts-declined belongs to done boot-and-verify only. Nothing written. Run: php wizard-step.php --help\n");

        return 2;
    }
    if (isset($options['result']) && $mode !== 'done') {
        fwrite(STDERR, "--result belongs to done only. Nothing written. Run: php wizard-step.php --help\n");

        return 2;
    }

    return match (true) {
        $mode === 'done' && $step !== '' && count($positional) === 2 => ws_done($root, $step, $options),
        $mode === 'start' && $step !== '' && count($positional) === 2 => ws_start($root, $step, $options),
        $mode === 'note' && $step !== '' && count($positional) === 3 => ws_note($root, $step, $positional[2], $options),
        $mode === 'resume' && count($positional) === 1 => ws_resume($root, $options),
        $mode === 'close' && count($positional) === 1 => ws_close($root, $options),
        default => ws_usage_error(),
    };
}

function ws_usage_error(): int
{
    fwrite(STDERR, "Usage: php wizard-step.php done|start <step> | note <step> \"<note>\" | resume | close — see --help\n");

    return 2;
}

if (realpath($argv[0] ?? '') === __FILE__) {
    exit(ws_main($argv));
}

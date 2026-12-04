<?php

/**
 * The run folder of a spryker-customization or spryker-bugfix run: creates it, and appends the
 * formatted lines to its run.log and decisions.md.
 *
 * Usage (from the project root):
 *   php run-log.php init <run> [--title "<one sentence>"]
 *   php run-log.php step <run> <n> "<name>" start|end|<event> ["<text>"]
 *   php run-log.php iter <run> <ac> "<outcome>"
 *   php run-log.php attempt <run> <from-step> "<reason>"
 *   php run-log.php decision <run> "<text>" [--open]
 *   php run-log.php status <run> <status>
 *   php run-log.php note <run> "<text>"
 *   php run-log.php rename <run> <new-id>
 *   php run-log.php show <run> [--lines <n>]
 *
 * <run> is spryker-customization/<feature-slug> or spryker-bugfix/<bugfix-id>; the folder is
 * .ai-dev/<run>/ under the project root. The script writes only inside .ai-dev/.
 *
 * run.log lines: `[YYYY-MM-DD HH:MM:SS] STEP <n> — <name> | START|END <text>`; a text with more
 * lines adds one `[<time>]   - <line>` line for each. iter: `STEP 7 — self-correct iter=<k> AC=<ac>
 * | END <outcome>`. attempt: `LOOPBACK attempt=<n> | from STEP <k> — <reason>`. decision: a bullet
 * in decisions.md and a `DECISION` or `OPEN` line in run.log. status: the `status:` header line of a
 * spryker-customization decisions.md and a `STATUS` line. note: a `NOTE` line.
 *
 * Exit codes: 0 written or shown; 1 written, and a budget is reached (iter: iteration 10 on one AC;
 * attempt: attempt > 3); 2 usage, not the project root, no run folder, or a value the format refuses.
 */

declare(strict_types=1);

const RL_KINDS = ['spryker-customization', 'spryker-bugfix'];
const RL_ITER_FAILSAFE = 10;
const RL_ATTEMPT_BUDGET = 3;
const RL_CUSTOMIZATION_OPEN = '## OPEN QUESTIONS / RISKS';
const RL_BUGFIX_DECISIONS = '## CRITICAL DECISIONS';
const RL_BUGFIX_OPEN = '## OPEN QUESTIONS / RISKS / FURTHER BUGS';
const RL_PRINT_WIDTH = 160;

const RL_HELP = <<<'HELP'
Usage (from the project root):
  php run-log.php init <run> [--title "<one sentence>"]
  php run-log.php step <run> <n> "<name>" start|end|<event> ["<text>"]
  php run-log.php iter <run> <ac> "<outcome>"
  php run-log.php attempt <run> <from-step> "<reason>"
  php run-log.php decision <run> "<text>" [--open]
  php run-log.php status <run> <status>
  php run-log.php note <run> "<text>"
  php run-log.php rename <run> <new-id>
  php run-log.php show <run> [--lines <n>]

<run> is spryker-customization/<feature-slug> or spryker-bugfix/<bugfix-id>. The folder is
.ai-dev/<run>/ under the project root. Every line starts with [YYYY-MM-DD HH:MM:SS] (local time).

init      Creates the folder, an empty run.log and decisions.md; keeps the files that exist.
          spryker-customization: decisions.md starts with `title: <--title>` and
          `status: in-progress`, then the OPEN QUESTIONS / RISKS section; --title is required.
          spryker-bugfix: decisions.md has the CRITICAL DECISIONS and the
          OPEN QUESTIONS / RISKS / FURTHER BUGS sections, and .ai-dev/.gitignore (`*`) is
          written when absent, so the run files never make the working tree dirty.
step      Appends `STEP <n> — <name> | START` or `| END <text>` (END needs the text) or
          `| <event> <text>` for another word (for example `probe`). <n> is a number with an
          optional letter (0c, 7b). Each further line of the text becomes `   - <line>`.
iter      A self-correct iteration: appends `STEP 7 — self-correct iter=<k> AC=<ac> | END <outcome>`;
          <k> counts on from the last iteration of that AC. Exit 1 at iteration 10 (the failsafe).
attempt   A loopback to the root-cause step: appends `LOOPBACK attempt=<n> | from STEP <k> — <reason>`;
          <n> counts on from the last loopback (the first is attempt=2). Exit 1 when <n> > 3.
decision  Appends `- <text>` to decisions.md and the first line to run.log as `DECISION`.
          --open: the OPEN QUESTIONS / RISKS section and an `OPEN` line instead.
status    spryker-customization only: sets the `status:` header line to one of in-progress, built,
          checked, `partly: <what is missing>`, `failed: <where it stopped>`; appends `STATUS <status>`.
note      Appends `NOTE <text>`.
rename    Renames the folder to <new-id> (same skill) and appends a NOTE line.
show      Prints the folder, the status, the steps with a START and no END, the iterations per AC,
          the attempt, and the last lines of run.log (--lines, default 10).

Values that look like a password, a token, a cookie or URL credentials are written as ***.

Exit codes: 0 written or shown; 1 written, and a budget is reached (iteration 10 on one AC, or
attempt > 3); 2 usage, not the project root, no run folder, or a value the format refuses.

HELP;

/**
 * Local time for the timestamps, as `date` prints it: TZ, else the system zone, else php.ini.
 */
function rl_timezone(): void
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

function rl_now(): string
{
    return date('Y-m-d H:i:s');
}

/**
 * Removes control characters and replaces secret values with ***.
 *
 * @return array{0: string, 1: int} the clean text, the count of redacted values
 */
function rl_clean(string $text): array
{
    $text = str_replace(["\r\n", "\r", "\t"], ["\n", "\n", ' '], $text);
    $text = (string) preg_replace('/[\x00-\x09\x0B-\x1F\x7F]/', '', $text);
    $count = 0;
    $patterns = [
        '#\b([a-z][a-z0-9+.-]*://)[^/\s@]+@#i' => '$1***@',
        '/\b(gh[pousr]_|github_pat_|glpat-|xox[abprs]-|sk-)[A-Za-z0-9_-]{16,}/' => '***',
        '/\b(Bearer|Basic)\s+[A-Za-z0-9._~+\/=-]{8,}/i' => '$1 ***',
        '/\b(password|passwd|pwd|token|secret|api[_-]?key|cookie|phpsessid|session[_-]?id|authorization)(\s*=\s*)("[^"]*"|\'[^\']*\'|[^\s"\',;&]+)/i' => '$1$2***',
        '/"(password|passwd|token|secret|api[_-]?key|cookie|authorization)"\s*:\s*"[^"]*"/i' => '"$1": "***"',
    ];
    foreach ($patterns as $pattern => $replacement) {
        $text = (string) preg_replace($pattern, $replacement, $text, -1, $replaced);
        $count += $replaced;
    }

    return [trim($text), $count];
}

/**
 * @return array{kind: string, id: string, rel: string, dir: string}|string the run, or why the name is refused
 */
function rl_parse_run(string $root, string $spec): array|string
{
    $spec = rtrim(str_replace('\\', '/', $spec), '/');
    if (str_starts_with($spec, $root . '/')) {
        $spec = substr($spec, strlen($root) + 1);
    }
    if (str_starts_with($spec, './')) {
        $spec = substr($spec, 2);
    }
    if (str_starts_with($spec, '.ai-dev/')) {
        $spec = substr($spec, 8);
    }
    $parts = explode('/', $spec);
    if (count($parts) !== 2 || !in_array($parts[0], RL_KINDS, true)) {
        return "run `{$spec}`: expected spryker-customization/<feature-slug> or spryker-bugfix/<bugfix-id>";
    }
    if (!rl_valid_id($parts[1])) {
        return "run id `{$parts[1]}`: use letters, digits, `.`, `_` and `-`, starting with a letter or digit";
    }

    return ['kind' => $parts[0], 'id' => $parts[1], 'rel' => '.ai-dev/' . $parts[0] . '/' . $parts[1], 'dir' => $root . '/.ai-dev/' . $parts[0] . '/' . $parts[1]];
}

function rl_valid_id(string $id): bool
{
    return (bool) preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/', $id) && !str_contains($id, '..');
}

/**
 * @param array{kind: string, id: string, rel: string, dir: string} $run
 */
function rl_require_run(array $run): ?string
{
    if (!is_dir($run['dir']) || !is_file($run['dir'] . '/run.log')) {
        return "no run folder {$run['rel']}/ with a run.log — create it with: php run-log.php init {$run['kind']}/{$run['id']}";
    }

    return null;
}

/**
 * @param list<string> $lines lines without the timestamp
 */
function rl_append(string $file, array $lines): bool
{
    $time = '[' . rl_now() . '] ';
    $text = implode('', array_map(static fn (string $line): string => $time . $line . "\n", $lines));

    return @file_put_contents($file, $text, FILE_APPEND | LOCK_EX) !== false;
}

/**
 * The first line goes on the event line; each further line becomes `  - <line>`.
 *
 * @return list<string>
 */
function rl_with_detail(string $head, string $text): array
{
    $lines = array_values(array_filter(array_map('trim', explode("\n", $text)), static fn (string $l): bool => $l !== ''));
    $first = array_shift($lines);
    $out = [$first === null ? $head : $head . ' ' . $first];
    foreach ($lines as $line) {
        $out[] = '  - ' . (str_starts_with($line, '- ') ? substr($line, 2) : $line);
    }

    return $out;
}

function rl_cut(string $line, int $width = RL_PRINT_WIDTH): string
{
    return mb_strlen($line) > $width ? mb_substr($line, 0, $width - 1) . '…' : $line;
}

/**
 * @param list<string> $lines
 */
function rl_report_written(array $lines, int $redacted): void
{
    $extra = count($lines) > 1 ? ' (+' . (count($lines) - 1) . ' detail line(s))' : '';
    $note = $redacted > 0 ? " — {$redacted} secret value(s) written as ***" : '';
    echo 'logged: ' . rl_cut($lines[0]) . $extra . $note . "\n";
}

function rl_error(string $message): int
{
    fwrite(STDERR, $message . "\n");

    return 2;
}

/**
 * @param array{kind: string, id: string, rel: string, dir: string} $run
 */
function rl_init(string $root, array $run, ?string $title): int
{
    $decisions = $run['dir'] . '/decisions.md';
    $isCustomization = $run['kind'] === 'spryker-customization';
    if ($isCustomization && !is_file($decisions) && ($title === null || trim($title) === '')) {
        return rl_error('--title "<one sentence>" is required for a spryker-customization run: the decisions.md header (what a shopper or Back Office user sees change; no class, module or file names).');
    }
    $existed = is_dir($run['dir']);
    if (!$existed && !@mkdir($run['dir'], 0777, true) && !is_dir($run['dir'])) {
        return rl_error("cannot create {$run['rel']}/");
    }
    $created = [];
    if ($run['kind'] === 'spryker-bugfix' && !is_file($root . '/.ai-dev/.gitignore')) {
        file_put_contents($root . '/.ai-dev/.gitignore', "*\n");
        $created[] = '.ai-dev/.gitignore';
    }
    if (!is_file($run['dir'] . '/run.log')) {
        file_put_contents($run['dir'] . '/run.log', '');
        $created[] = 'run.log';
    }
    if (!is_file($decisions)) {
        if ($isCustomization) {
            [$cleanTitle] = rl_clean(str_replace("\n", ' ', (string) $title));
            $body = "title: {$cleanTitle}\nstatus: in-progress\n\n# Decisions — {$run['id']}\n\n" . RL_CUSTOMIZATION_OPEN . "\n";
        } else {
            $body = "# Decisions — {$run['id']}\n\n" . RL_BUGFIX_DECISIONS . "\n\n" . RL_BUGFIX_OPEN . "\n";
        }
        file_put_contents($decisions, $body);
        $created[] = 'decisions.md';
    }
    $lineCount = count(rl_log_lines($run));
    echo "run: {$run['rel']}/ (" . ($existed ? 'exists' : 'new') . ")\n";
    echo 'created: ' . ($created === [] ? 'nothing — every file exists' : implode(', ', $created)) . "\n";
    if ($existed) {
        $status = rl_status_value($run);
        echo "run.log: {$lineCount} line(s)" . ($status !== null ? ", status: {$status}" : '') . " — php run-log.php show {$run['kind']}/{$run['id']}\n";
    }

    return 0;
}

/**
 * @param array{kind: string, id: string, rel: string, dir: string} $run
 *
 * @return list<string>
 */
function rl_log_lines(array $run): array
{
    $file = $run['dir'] . '/run.log';
    if (!is_file($file)) {
        return [];
    }

    return array_values(array_filter(preg_split('/\R/', (string) file_get_contents($file)) ?: [], static fn (string $l): bool => $l !== ''));
}

/**
 * @param array{kind: string, id: string, rel: string, dir: string} $run
 */
function rl_step(array $run, string $number, string $name, string $event, string $text): int
{
    if (!preg_match('/^\d+[a-z]?$/', $number)) {
        return rl_error("step number `{$number}`: a number with an optional letter (4, 0c, 7b)");
    }
    [$name] = rl_clean($name);
    if ($name === '' || str_contains($name, '|') || str_contains($name, "\n")) {
        return rl_error('step name: one line, not empty, no `|`');
    }
    $lower = strtolower($event);
    if (!preg_match('/^[A-Za-z][A-Za-z_-]*:?$/', $event)) {
        return rl_error("event `{$event}`: start, end, or one word (for example probe)");
    }
    $word = match ($lower) {
        'start' => 'START',
        'end' => 'END',
        default => $event,
    };
    [$text, $redacted] = rl_clean($text);
    if ($word === 'END' && $text === '') {
        return rl_error('end needs the one-line outcome: php run-log.php step <run> <n> "<name>" end "<outcome>"');
    }
    $lines = rl_with_detail("STEP {$number} — {$name} | {$word}", $text);
    if (!rl_append($run['dir'] . '/run.log', $lines)) {
        return rl_error("cannot write {$run['rel']}/run.log");
    }
    rl_report_written($lines, $redacted);

    return 0;
}

/**
 * @param array{kind: string, id: string, rel: string, dir: string} $run
 */
function rl_iter(array $run, string $ac, string $outcome): int
{
    if (!preg_match('/^[A-Za-z0-9._-]+$/', $ac)) {
        return rl_error("AC `{$ac}`: letters, digits, `.`, `_`, `-`");
    }
    [$outcome, $redacted] = rl_clean($outcome);
    if ($outcome === '') {
        return rl_error('iter needs the outcome of the iteration');
    }
    $iterations = rl_iterations($run);
    $k = ($iterations[$ac] ?? 0) + 1;
    $lines = rl_with_detail("STEP 7 — self-correct iter={$k} AC={$ac} | END", $outcome);
    if (!rl_append($run['dir'] . '/run.log', $lines)) {
        return rl_error("cannot write {$run['rel']}/run.log");
    }
    rl_report_written($lines, $redacted);
    if ($k >= RL_ITER_FAILSAFE) {
        echo "failsafe: iteration {$k} on AC {$ac} (limit " . RL_ITER_FAILSAFE . ") — the loop is stuck: escalate to the user with what was tried\n";

        return 1;
    }
    echo "iteration {$k} on AC {$ac} (failsafe at " . RL_ITER_FAILSAFE . ")\n";

    return 0;
}

/**
 * @param array{kind: string, id: string, rel: string, dir: string} $run
 *
 * @return array<string, int> AC => last iteration
 */
function rl_iterations(array $run): array
{
    $iterations = [];
    foreach (rl_log_lines($run) as $line) {
        if (preg_match('/ STEP 7 — self-correct iter=(\d+) AC=(\S+) \|/u', $line, $m)) {
            $iterations[$m[2]] = max($iterations[$m[2]] ?? 0, (int) $m[1]);
        }
    }

    return $iterations;
}

/**
 * @param array{kind: string, id: string, rel: string, dir: string} $run
 */
function rl_attempt_value(array $run): int
{
    $attempt = 1;
    foreach (rl_log_lines($run) as $line) {
        if (preg_match('/ LOOPBACK attempt=(\d+) \|/', $line, $m)) {
            $attempt = max($attempt, (int) $m[1]);
        }
    }

    return $attempt;
}

/**
 * @param array{kind: string, id: string, rel: string, dir: string} $run
 */
function rl_attempt(array $run, string $from, string $reason): int
{
    if (!preg_match('/^\d+[a-z]?$/', $from)) {
        return rl_error("from-step `{$from}`: the step that sends control back (8, 9, 9b, 10, 11)");
    }
    [$reason, $redacted] = rl_clean($reason);
    if ($reason === '') {
        return rl_error('attempt needs the reason for the loopback');
    }
    $attempt = rl_attempt_value($run) + 1;
    $lines = rl_with_detail("LOOPBACK attempt={$attempt} | from STEP {$from} —", $reason);
    if (!rl_append($run['dir'] . '/run.log', $lines)) {
        return rl_error("cannot write {$run['rel']}/run.log");
    }
    rl_report_written($lines, $redacted);
    if ($attempt > RL_ATTEMPT_BUDGET) {
        echo "budget: attempt {$attempt} > " . RL_ATTEMPT_BUDGET . " — do not loop again: stop and report\n";

        return 1;
    }
    echo "attempt: {$attempt} of " . RL_ATTEMPT_BUDGET . "\n";

    return 0;
}

/**
 * @param array{kind: string, id: string, rel: string, dir: string} $run
 */
function rl_decision(array $run, string $text, bool $open): int
{
    $file = $run['dir'] . '/decisions.md';
    if (!is_file($file)) {
        return rl_error("no {$run['rel']}/decisions.md — run init first");
    }
    [$text, $redacted] = rl_clean($text);
    if ($text === '') {
        return rl_error('decision needs the text');
    }
    $entry = array_values(array_filter(array_map('rtrim', explode("\n", $text)), static fn (string $l): bool => trim($l) !== ''));
    $bullet = ['- ' . ltrim((string) preg_replace('/^- /', '', ltrim($entry[0])))];
    foreach (array_slice($entry, 1) as $line) {
        $bullet[] = '  ' . ltrim($line);
    }
    $lines = preg_split('/\R/', rtrim((string) file_get_contents($file), "\n")) ?: [];
    if ($run['kind'] === 'spryker-customization') {
        $lines = $open ? rl_insert_in_section($lines, RL_CUSTOMIZATION_OPEN, $bullet) : rl_insert_before_heading($lines, RL_CUSTOMIZATION_OPEN, $bullet);
        $section = $open ? 'OPEN QUESTIONS / RISKS' : 'the decisions above OPEN QUESTIONS / RISKS';
    } else {
        $lines = rl_insert_in_section($lines, $open ? RL_BUGFIX_OPEN : RL_BUGFIX_DECISIONS, $bullet);
        $section = $open ? 'OPEN QUESTIONS / RISKS / FURTHER BUGS' : 'CRITICAL DECISIONS';
    }
    if (@file_put_contents($file, implode("\n", $lines) . "\n", LOCK_EX) === false) {
        return rl_error("cannot write {$run['rel']}/decisions.md");
    }
    $logLines = [($open ? 'OPEN ' : 'DECISION ') . ltrim((string) preg_replace('/^- /', '', ltrim($entry[0])))];
    rl_append($run['dir'] . '/run.log', $logLines);
    $note = $redacted > 0 ? " — {$redacted} secret value(s) written as ***" : '';
    echo "recorded: decisions.md ({$section}); run.log: " . rl_cut($logLines[0]) . $note . "\n";

    return 0;
}

/**
 * Appends the bullet at the end of the section, before its trailing blank lines; adds the heading when absent.
 *
 * @param list<string> $lines
 * @param list<string> $bullet
 *
 * @return list<string>
 */
function rl_insert_in_section(array $lines, string $heading, array $bullet): array
{
    $start = array_search($heading, array_map('rtrim', $lines), true);
    if ($start === false) {
        return array_merge($lines, ['', $heading, ''], $bullet);
    }
    $end = count($lines);
    for ($i = $start + 1; $i < count($lines); $i++) {
        if (str_starts_with($lines[$i], '## ')) {
            $end = $i;
            break;
        }
    }
    $insert = $end;
    while ($insert > $start + 1 && trim($lines[$insert - 1]) === '') {
        $insert--;
    }
    $block = $insert === $start + 1 ? array_merge([''], $bullet) : $bullet;
    $after = array_slice($lines, $insert);
    if ($after !== [] && trim($after[0]) !== '') {
        $block[] = '';
    }

    return array_merge(array_slice($lines, 0, $insert), $block, $after);
}

/**
 * Inserts the bullet just above the heading (after the last entry above it); adds the heading when absent.
 *
 * @param list<string> $lines
 * @param list<string> $bullet
 *
 * @return list<string>
 */
function rl_insert_before_heading(array $lines, string $heading, array $bullet): array
{
    $at = array_search($heading, array_map('rtrim', $lines), true);
    if ($at === false) {
        return array_merge($lines, [''], $bullet, ['', $heading]);
    }
    $insert = $at;
    while ($insert > 0 && trim($lines[$insert - 1]) === '') {
        $insert--;
    }
    $previous = $insert > 0 ? $lines[$insert - 1] : '';
    $lead = (str_starts_with(ltrim($previous), '- ') || str_starts_with($previous, '  ')) ? [] : [''];

    return array_merge(array_slice($lines, 0, $insert), $lead, $bullet, [''], array_slice($lines, $at));
}

/**
 * @param array{kind: string, id: string, rel: string, dir: string} $run
 */
function rl_status_value(array $run): ?string
{
    $file = $run['dir'] . '/decisions.md';
    if (!is_file($file)) {
        return null;
    }
    foreach (array_slice(preg_split('/\R/', (string) file_get_contents($file)) ?: [], 0, 5) as $line) {
        if (preg_match('/^status:\s*(.*)$/', $line, $m)) {
            return trim($m[1]);
        }
    }

    return null;
}

/**
 * @param array{kind: string, id: string, rel: string, dir: string} $run
 */
function rl_status(array $run, string $status): int
{
    if ($run['kind'] !== 'spryker-customization') {
        return rl_error('status: only a spryker-customization decisions.md has the status header');
    }
    [$status] = rl_clean(str_replace("\n", ' ', $status));
    if (!preg_match('/^(in-progress|built|checked|partly: \S.*|failed: \S.*)$/', $status)) {
        return rl_error("status `{$status}`: one of in-progress, built, checked, \"partly: <what is still missing>\", \"failed: <where it stopped>\"");
    }
    $file = $run['dir'] . '/decisions.md';
    if (!is_file($file)) {
        return rl_error("no {$run['rel']}/decisions.md — run init first");
    }
    $lines = preg_split('/\R/', (string) file_get_contents($file)) ?: [];
    $found = false;
    $old = '';
    for ($i = 0; $i < min(5, count($lines)); $i++) {
        if (preg_match('/^status:\s*(.*)$/', $lines[$i], $m)) {
            $old = trim($m[1]);
            $lines[$i] = "status: {$status}";
            $found = true;
            break;
        }
    }
    if (!$found) {
        $titleAt = null;
        for ($i = 0; $i < min(5, count($lines)); $i++) {
            if (str_starts_with($lines[$i], 'title:')) {
                $titleAt = $i;
            }
        }
        array_splice($lines, $titleAt === null ? 0 : $titleAt + 1, 0, ["status: {$status}"]);
    }
    if (@file_put_contents($file, implode("\n", $lines), LOCK_EX) === false) {
        return rl_error("cannot write {$run['rel']}/decisions.md");
    }
    rl_append($run['dir'] . '/run.log', ["STATUS {$status}"]);
    echo "status: {$status}" . ($found ? " (was {$old})" : ' (header line added)') . "; run.log: STATUS line appended\n";

    return 0;
}

/**
 * @param array{kind: string, id: string, rel: string, dir: string} $run
 */
function rl_note(array $run, string $text): int
{
    [$text, $redacted] = rl_clean($text);
    if ($text === '') {
        return rl_error('note needs the text');
    }
    $lines = rl_with_detail('NOTE', $text);
    if (!rl_append($run['dir'] . '/run.log', $lines)) {
        return rl_error("cannot write {$run['rel']}/run.log");
    }
    rl_report_written($lines, $redacted);

    return 0;
}

/**
 * @param array{kind: string, id: string, rel: string, dir: string} $run
 */
function rl_rename(string $root, array $run, string $newId): int
{
    if (!rl_valid_id($newId)) {
        return rl_error("run id `{$newId}`: use letters, digits, `.`, `_` and `-`, starting with a letter or digit");
    }
    $target = $root . '/.ai-dev/' . $run['kind'] . '/' . $newId;
    if (file_exists($target)) {
        return rl_error(".ai-dev/{$run['kind']}/{$newId}/ exists already");
    }
    if (!@rename($run['dir'], $target)) {
        return rl_error("cannot rename {$run['rel']}/");
    }
    $decisions = $target . '/decisions.md';
    if (is_file($decisions)) {
        $body = (string) file_get_contents($decisions);
        file_put_contents($decisions, (string) preg_replace('/^# Decisions — ' . preg_quote($run['id'], '/') . '$/m', '# Decisions — ' . $newId, $body, 1));
    }
    rl_append($target . '/run.log', ["NOTE run folder renamed from {$run['id']} to {$newId}"]);
    echo "run: .ai-dev/{$run['kind']}/{$newId}/ (renamed from {$run['id']})\n";

    return 0;
}

/**
 * @param array{kind: string, id: string, rel: string, dir: string} $run
 */
function rl_show(array $run, int $limit): int
{
    $lines = rl_log_lines($run);
    echo "run: {$run['rel']}/\n";
    $status = rl_status_value($run);
    if ($status !== null) {
        echo "status: {$status}\n";
    }
    $first = preg_match('/^\[([^\]]+)\]/', $lines[0] ?? '', $m) ? $m[1] : null;
    $last = preg_match('/^\[([^\]]+)\]/', $lines[count($lines) - 1] ?? '', $m) ? $m[1] : null;
    echo 'run.log: ' . count($lines) . ' line(s)' . ($first !== null ? ", {$first} … {$last}" : '') . "\n";
    $open = [];
    foreach ($lines as $line) {
        if (preg_match('/ STEP (\S+) — (.+?) \| (START|END)\b/u', $line, $m)) {
            if ($m[3] === 'START') {
                $open[$m[1]] = 'STEP ' . $m[1] . ' — ' . $m[2];
            } else {
                unset($open[$m[1]]);
            }
        }
    }
    echo 'started, no END: ' . ($open === [] ? 'none' : implode('; ', array_values($open))) . "\n";
    $iterations = rl_iterations($run);
    if ($iterations !== []) {
        echo 'self-correct: ' . implode(', ', array_map(static fn (string $ac, int $k): string => "AC {$ac} iter={$k}", array_keys($iterations), $iterations)) . "\n";
    }
    if ($run['kind'] === 'spryker-bugfix') {
        $attempt = rl_attempt_value($run);
        echo "attempt: {$attempt} of " . RL_ATTEMPT_BUDGET . ($attempt > RL_ATTEMPT_BUDGET ? ' — the budget is exhausted' : '') . "\n";
    }
    $tail = $limit > 0 ? array_slice($lines, -$limit) : $lines;
    if ($tail !== []) {
        echo 'last ' . count($tail) . " line(s):\n";
        foreach ($tail as $line) {
            echo '  ' . rl_cut(rl_clean($line)[0], 200) . "\n";
        }
    }

    return 0;
}

/**
 * @param list<string> $argv
 */
function rl_main(array $argv): int
{
    rl_timezone();
    $args = array_slice($argv, 1);
    if ($args === [] || in_array($args[0], ['--help', '-h', 'help'], true)) {
        echo RL_HELP;

        return $args === [] ? 2 : 0;
    }
    $options = [];
    $positional = [];
    $literal = false;
    for ($i = 0, $n = count($args); $i < $n; $i++) {
        $arg = $args[$i];
        if ($literal || !str_starts_with($arg, '--')) {
            $positional[] = $arg;
        } elseif ($arg === '--') {
            $literal = true;
        } elseif ($arg === '--help') {
            echo RL_HELP;

            return 0;
        } elseif ($arg === '--open') {
            $options['open'] = true;
        } elseif (in_array($arg, ['--title', '--lines'], true)) {
            if (!isset($args[$i + 1])) {
                return rl_error("{$arg} needs a value. Run: php run-log.php --help");
            }
            $options[substr($arg, 2)] = $args[++$i];
        } else {
            return rl_error("Unknown option {$arg}. Run: php run-log.php --help");
        }
    }
    $root = (string) realpath((string) getcwd());
    if (!is_file($root . '/composer.json')) {
        return rl_error("No composer.json in {$root}: run from the project root.");
    }
    $mode = $positional[0] ?? '';
    if (!isset($positional[1])) {
        return rl_usage_error();
    }
    $run = rl_parse_run($root, $positional[1]);
    if (is_string($run)) {
        return rl_error($run);
    }
    $count = count($positional);
    if ($mode === 'init') {
        return $count === 2 ? rl_init($root, $run, $options['title'] ?? null) : rl_usage_error();
    }
    $missing = rl_require_run($run);
    if ($missing !== null && in_array($mode, ['step', 'iter', 'attempt', 'decision', 'status', 'note', 'rename', 'show'], true)) {
        return rl_error($missing);
    }
    $lines = $options['lines'] ?? '10';
    if (!ctype_digit((string) $lines)) {
        return rl_error('--lines needs a number (0 = all)');
    }

    return match (true) {
        $mode === 'step' && ($count === 5 || $count === 6) => rl_step($run, $positional[2], $positional[3], $positional[4], $positional[5] ?? ''),
        $mode === 'iter' && $count === 4 => rl_iter($run, $positional[2], $positional[3]),
        $mode === 'attempt' && $count === 4 => rl_attempt($run, $positional[2], $positional[3]),
        $mode === 'decision' && $count === 3 => rl_decision($run, $positional[2], isset($options['open'])),
        $mode === 'status' && $count === 3 => rl_status($run, $positional[2]),
        $mode === 'note' && $count === 3 => rl_note($run, $positional[2]),
        $mode === 'rename' && $count === 3 => rl_rename($root, $run, $positional[2]),
        $mode === 'show' && $count === 2 => rl_show($run, (int) $lines),
        default => rl_usage_error(),
    };
}

function rl_usage_error(): int
{
    return rl_error('Usage: php run-log.php init|step|iter|attempt|decision|status|note|rename|show <run> … — see --help');
}

if (realpath($argv[0] ?? '') === __FILE__) {
    exit(rl_main($argv));
}

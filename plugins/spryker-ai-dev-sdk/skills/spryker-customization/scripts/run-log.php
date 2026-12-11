<?php

/**
 * The run folder of a spryker-customization or spryker-bugfix run: creates it, and appends the
 * formatted lines to its run.log and decisions.md.
 *
 * Usage (from the project root):
 *   php run-log.php init <run> [--title '<one sentence>']
 *   php run-log.php step <run> <n> '<name>' start|end|<event> ['<text>']
 *   php run-log.php iter <run> <ac> '<outcome>' [--cause <id> --files <a,b> --edit <type> --verdict <v>]
 *   php run-log.php phases <run> --on <list> --off <list>
 *   php run-log.php check-phases <run>
 *   php run-log.php attempt <run> <from-step> '<reason>'
 *   php run-log.php decision <run> '<text>' [--open]
 *   php run-log.php status <run> <status>
 *   php run-log.php note <run> '<text>'
 *   php run-log.php rename <run> <new-id>
 *   php run-log.php show <run> [--lines <n>]
 *   php run-log.php report <run>
 *   php run-log.php check-report <run> <report-file>
 *
 * Lines the report modes read (the skill text says when to write them):
 *   step <run> 1 'acceptance criteria' end 'ACs=<N>'         the AC count
 *   step <run> 6 'verify AC=<ac>' end 'PASS|FAIL|BLOCKED <evidence>'   a verdict; the last one of an AC counts
 *   step <run> <n> '<phase>' skip '<reason>'                  a skipped phase
 *   step <run> 5 'refresh' end 'exit 0'                       the refresh that `status built` needs
 *
 * Put free text in single quotes, so the shell expands no `$` and no backtick; write a `'` as `'\''`.
 *
 * A writing mode prints no copy of the line it wrote; --verbose prints it (`logged: <line>`). A
 * redacted secret is always reported. iter and attempt print the counter, status the new value.
 *
 * <ac> (iter, `verify AC=<ac>`) has one normal form: a leading `AC` and leading zeros are dropped, so
 * `3`, `AC3` and `03` are the same AC; iter writes `AC=3`.
 *
 * <run> is spryker-customization/<feature-slug> or spryker-bugfix/<bugfix-id>; the folder is
 * .ai-dev/<run>/ under the project root. The script writes only inside .ai-dev/; a run folder that
 * resolves outside the project root (a symlinked .ai-dev) is refused with exit 2.
 *
 * run.log lines: `[YYYY-MM-DD HH:MM:SS] STEP <n> — <name> | START|END <text>`; a text with more
 * lines adds one `[<time>]   - <line>` line for each. iter: `STEP 7 — self-correct iter=<k> AC=<ac>
 * | END <outcome>`. attempt: `LOOPBACK attempt=<n> | from STEP <k> — <reason>`. decision: a bullet
 * in decisions.md and a `DECISION` or `OPEN` line in run.log. status: the `status:` header line of a
 * spryker-customization decisions.md and a `STATUS` line. note: a `NOTE` line.
 *
 * Modes:
 * init      Creates the folder, an empty run.log and decisions.md; keeps the files that exist.
 *           Writes .ai-dev/.gitignore (`*`) when absent, so the run files never make the working
 *           tree dirty; the project's own .gitignore is not changed.
 *           spryker-customization: decisions.md starts with `title: <--title>` and
 *           `status: in-progress`, then the OPEN QUESTIONS / RISKS section; --title is required.
 *           spryker-bugfix: decisions.md has the CRITICAL DECISIONS and the
 *           OPEN QUESTIONS / RISKS / FURTHER BUGS sections.
 * step      Appends `STEP <n> — <name> | START` or `| END <text>` (END needs the text) or
 *           `| <event> <text>` for another word (for example `probe`). <n> is a number with an
 *           optional letter (0c, 7b). Each further line of the text becomes `   - <line>`.
 * iter      A self-correct iteration: appends `STEP 7 — self-correct iter=<k> AC=<ac> | END <outcome>`;
 *           <k> counts on from the last iteration of that AC (in the normal form). Exit 1 at iteration 10 (the failsafe).
 *           With --cause (the diagnoser's root-cause id, `insufficient-signal` when it found none),
 *           --files (the files edited, comma list), --edit (the edit type) and --verdict (PASS|FAIL|
 *           BLOCKED) the line gets a detail line `meta cause=… files=… edit=… verdict=…`, and the call
 *           also exits 1 on a stuck signal against the previous iteration of the AC: (1) same cause,
 *           same edit, verdict not PASS; (2) same files, same edit, same verdict; (3) cause
 *           `insufficient-signal` twice in a row.
 * phases    Appends `PHASES on=<list> off=<list>` (Step 0): names from design, tests, refresh, verify,
 *           selfcorrect, cypress, static, review, screenshots.
 * check-phases  Compares the last PHASES line with the STEP lines: an on phase needs a START or END
 *           line (or a `skip` line, which is listed); an off phase must have none (selfcorrect: no
 *           `iter` line). Exit 0 no finding, 1 findings, 2 cannot run (no PHASES line).
 * attempt   A loopback to the root-cause step: appends `LOOPBACK attempt=<n> | from STEP <k> — <reason>`;
 *           <n> counts on from the last loopback (the first is attempt=2). Exit 1 when <n> > 3.
 * decision  Appends `- <text>` to decisions.md and the first line to run.log as `DECISION`.
 *           --open: the OPEN QUESTIONS / RISKS section and an `OPEN` line instead. The read and the
 *           write of decisions.md hold one exclusive lock (flock), so parallel calls lose no bullet;
 *           status uses the same lock.
 * status    spryker-customization only: sets the `status:` header line to one of in-progress, built,
 *           checked, `partly: <what is missing>`, `failed: <where it stopped>`; appends `STATUS <status>`.
 *           `checked` is refused (exit 2) unless the run has `ACs=<N>` with N >= 1 and each AC has a
 *           `PASS <evidence>` verdict (not `-` or `none`) and no verify step is open again (an event
 *           after its END); `built` is refused unless the last STEP 5 event is `END exit 0` (a note
 *           in parentheses allowed). The same status again writes nothing. Only event lines count: a NOTE, a
 *           detail line or another step that quotes a verdict does not.
 * report    Prints the Implementation Report from run.log, decisions.md and `git status --porcelain`
 *           and writes it to <run>/report.md. The purpose of each file and the evidence stay to fill in.
 * check-report  Checks a report file against run.log: one AC row per AC (a second row is a finding),
 *           each status (third cell; `\|` stays in a cell) equal to the last verdict, one
 *           `<X of N> ACs green` line equal to the count, each OPEN bullet (first 25 characters) and
 *           each skipped phase (`STEP <n>` as a whole token, or its name) in the Caveats block.
 *           Exit 0 no finding, 1 findings, 2 cannot run.
 * note      Appends `NOTE <text>`.
 * rename    Renames the folder to <new-id> (same skill) and appends a NOTE line.
 * show      Prints the folder, the title, the status, the current git branch, the steps with a START and
 *           no END (an END closes the START with the same number and name), the OPEN QUESTIONS / RISKS
 *           bullets, the iterations per AC, the attempt, and the last lines of run.log (--lines, default 10).
 *
 * Values that look like a password, a token, a key, a cookie or URL credentials are written as ***:
 * `NAME_PASSWORD=x`, `*_TOKEN=x`, `*_KEY=x`, `pw=x`, `password: x`, `password x`, `"password": <any JSON
 * value>`, PHP `'password' => 'x'` and `$config[DatabaseConstants::PASSWORD] = 'x'`, `Authorization:
 * <scheme> x` (the scheme word stays), every cookie of a `Cookie:` line, `--password x`, `-u user:x`,
 * `mysql -px`, `redis-cli -a x`, `docker login -p x`, a PEM private key body, `ghp_`/`glpat-`/`xox?-`/
 * `sk-`/`sk_live_` tokens, `AKIA…` keys, `github-oauth.<host> x`, Slack webhook URLs and `?code=`/
 * `?sig=` values. ai-debug-cleanup.php uses the same function. Every file the mode writes is checked
 * first: a symlink or a path outside the project root is exit 2.
 *
 * Exit codes: 0 written or shown; 1 written, and a budget is reached (iter: iteration 10 on one AC;
 * attempt: attempt > 3), or check-phases or check-report found a finding; 2 usage, not the project root, no run folder, or a value the format refuses.
 */

declare(strict_types=1);

const RL_KINDS = ['spryker-customization', 'spryker-bugfix'];
const RL_ITER_FAILSAFE = 10;
const RL_ATTEMPT_BUDGET = 3;
const RL_CUSTOMIZATION_OPEN = '## OPEN QUESTIONS / RISKS';
const RL_BUGFIX_DECISIONS = '## CRITICAL DECISIONS';
const RL_BUGFIX_OPEN = '## OPEN QUESTIONS / RISKS / FURTHER BUGS';
const RL_PRINT_WIDTH = 160;
/** The start of an event line: the timestamp and one space. Detail lines (`[<time>]   - `) and other kinds do not match the patterns that follow it. */
const RL_TS = '^\\[\\d{4}-\\d\\d-\\d\\d \\d\\d:\\d\\d:\\d\\d\\] ';
/** phase => [step number, name must contain (or null), name must not contain (or null)] */
const RL_PHASES = [
    'design' => ['3a', null, null],
    'tests' => ['6f', null, null],
    'refresh' => ['5', null, null],
    'verify' => ['6', null, null],
    'selfcorrect' => ['7', null, null],
    'cypress' => ['7a', null, null],
    'static' => ['7b', null, 'review'],
    'review' => ['7b', 'review', null],
    'screenshots' => ['7c', null, null],
];

const RL_HELP = <<<'HELP'
Usage (from the project root): php run-log.php <mode> <run> ...
<run> = spryker-customization/<feature-slug> or spryker-bugfix/<bugfix-id>; the folder is .ai-dev/<run>/.
  init <run> [--title "<one sentence>"]          the folder, run.log, decisions.md, .ai-dev/.gitignore (--title: required for spryker-customization)
  step <run> <n> "<name>" start|end|<event> ["<text>"]   <n> may end in a letter (7b); end needs the text
  iter <run> <ac> "<outcome>" [--cause <id> --files <a,b> --edit <type> --verdict <v>]   exit 1: stuck signal or iteration 10
  phases <run> --on <list> --off <list>          names: design tests refresh verify selfcorrect cypress static review screenshots
  check-phases <run>                             exit 1: an on phase has no STEP line, or an off phase ran
  attempt <run> <from-step> "<reason>"           a loopback; exit 1 when the attempt is above 3
  decision <run> "<text>" [--open]               a bullet in decisions.md (--open: OPEN QUESTIONS / RISKS)
  status <run> <status>                          in-progress | built | checked | "partly: <...>" | "failed: <...>"
  note <run> "<text>"
  rename <run> <new-id>
  show <run> [--lines <n>]                       re-orient: title, branch, open steps, OPEN items, iterations, last lines
  report <run>                                   prints the Implementation Report, writes <run>/report.md
  check-report <run> <report-file>               exit 1: the report differs from run.log
Lines the report modes read:
  step <run> 1 "acceptance criteria" end "ACs=<N>"
  step <run> 5 refresh end "exit 0"                         `status built` needs it
  step <run> 6 "verify AC=<ac>" end "PASS|FAIL|BLOCKED <evidence>"   `status checked` needs PASS for each AC
  step <run> <n> "<phase>" skip "<reason>"
Writing modes print no copy of the line; --verbose prints it. AC labels 3, AC3 and 03 are one AC.
Secrets (passwords, tokens, keys, private keys, cookies, URL credentials) are written as ***.
Exit codes: 0 written or shown; 1 written and a budget reached, or a check found a finding;
2 usage, not the project root, no run folder, or a value the format refuses (nothing written).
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
    // Masked by the form of the value; the name and a scheme word stay.
    $name = '[A-Za-z0-9_.-]*(?:password|passwd|pwd|pass|pw|token|secret|api[_-]?key|_key|cookie|phpsessid|session[_-]?id|auth)';
    $value = '("[^"]*"|\'[^\']*\'|[^\s"\',;&]+)';
    $patterns = [
        // A PEM private key: the body up to the END line, or to the end of the text.
        '/(-----BEGIN [A-Z0-9 ]*PRIVATE KEY-----).*?(-----END [A-Z0-9 ]*PRIVATE KEY-----|$)/s' => '$1***$2',
        // URL credentials up to the last `@` before the path: a password can hold `@`.
        '#\b([a-z][a-z0-9+.-]*://)[^/\s]+@#i' => '$1***@',
        '/\b(gh[pousr]_|github_pat_|glpat-|xox[abprs]-|sk-)[A-Za-z0-9_-]{16,}/' => '***',
        '/\b[rs]k_(?:live|test)_[A-Za-z0-9]{10,}/' => '***',
        '/\b(?:AKIA|ASIA)[A-Z0-9]{16}\b/' => '***',
        '#\b(hooks\.slack\.com/(?:services|workflows|triggers)/)(?!\*\*\*)[^\s"\'<>]+#i' => '$1***',
        // Signed URL and OAuth callback values: `?code=`, `&sig=`, `&X-Amz-Signature=`.
        '/([?&](?:code|sig|signature|x-amz-signature|x-amz-credential)=)(?!\*\*\*)[^&#\s"\']+/i' => '$1***',
        // `composer config github-oauth.github.com <token>`
        '/\b((?:github-oauth|gitlab-oauth|gitlab-token|bitbucket-oauth)\.[A-Za-z0-9.-]+)(\s+)(?!\*\*\*)(\S+)/i' => '$1$2***',
        // Authorization: <scheme> <token> (any scheme word), and a scheme word alone before a token.
        '/\b((?:proxy-)?authorization)(\s*[:=]\s*)([A-Za-z][A-Za-z0-9_-]*)\s+(?!\*\*\*)(\S+)/i' => '$1$2$3 ***',
        '/\b(Bearer|Basic|Token|Digest|Negotiate)\s+(?!\*\*\*)[A-Za-z0-9._~+\/=-]{8,}/i' => '$1 ***',
        // A Cookie header: every cookie of the line, up to a quote.
        '/\b((?:set-)?cookie)(\s*:\s*)(?!\*\*\*)[^\n"\']+/i' => '$1$2***',
        // A JSON key: a string, number, boolean, array or object value.
        '/"(' . $name . ')"\s*:\s*(?:"(?:[^"\\\\]|\\\\.)*"|\[[^\[\]]*\]|\{[^{}]*\}|-?\d[\d.eE+-]*|true|false)/i' => '"$1": "***"',
        // `NAME=x`, `name: x`, PHP `'password' => 'x'` and `$config[DatabaseConstants::PASSWORD] = 'x'`.
        '/(?<![A-Za-z0-9])(' . $name . ')([\'"\]]*)(\s*(?:=>|[=:])\s*)(?![\'"]?\*\*\*)' . $value . '/i' => '$1$2$3***',
        // `password <value>`, `client_secret <value>`: the value has a digit or a sign, so prose stays.
        '/\b(' . $name . ')\s+(?!\*\*\*)(?=\S*[0-9!@#$%^&*+=?])(?!(?:is|was|of|for|and|or|to|the|a|an|reset|field|change|policy)\b)(\S+)/i' => '$1 ***',
        '/(?<!\S)(--password|--pass|--token|--secret|--api-key)(\s+|=)(?!\*\*\*)(\S+)/i' => '$1$2***',
        '/(?<!\S)(-u|--user)(\s*)([^\s:]+):(?!\*\*\*)(\S+)/' => '$1$2$3:***',
    ];
    // `mysql -p<password>` and the other MySQL clients: the password is glued to -p.
    if (preg_match('/\b(mysql|mariadb|mysqldump|mysqladmin|mysqlimport)\b/i', $text)) {
        $text = (string) preg_replace('/(?<!\S)-p(?!\*\*\*)(\S+)/', '-p***', $text, -1, $replaced);
        $count += $replaced;
    }
    // `redis-cli -a <password>` (also glued, and --pass).
    if (preg_match('/\bredis-cli\b/i', $text)) {
        $text = (string) preg_replace('/(?<!\S)-a(\s*)(?!\*\*\*)(\S+)/', '-a$1***', $text, -1, $replaced);
        $count += $replaced;
    }
    // `docker login -p <password>`.
    if (preg_match('/\bdocker\s+login\b/i', $text)) {
        $text = (string) preg_replace('/(?<!\S)-p(\s+)(?!\*\*\*)(\S+)/', '-p$1***', $text, -1, $replaced);
        $count += $replaced;
    }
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

/**
 * Why the run folder resolves outside the project root (a symlinked .ai-dev or run folder), or null.
 */
function rl_outside_root(string $root, string $dir): ?string
{
    $path = $dir;
    while (!file_exists($path) && !is_link($path) && dirname($path) !== $path) {
        $path = dirname($path);
    }
    $real = realpath($path);
    if ($real === false || ($real !== $root && !str_starts_with($real . '/', $root . '/'))) {
        return 'the run folder resolves outside the project root (' . ($real === false ? 'a broken link' : $real) . '): refused; nothing written';
    }

    return null;
}

/**
 * Why one of the files that a mode writes is unsafe: a symlink, or a path that resolves outside the
 * project root through any folder on the way. Null when every target is inside.
 *
 * @param list<string> $files
 */
function rl_unsafe_target(string $root, array $files): ?string
{
    foreach ($files as $file) {
        $path = $file;
        while (true) {
            if (is_link($path) || file_exists($path)) {
                $real = realpath($path);
                if ($real === false || ($real !== $root && !str_starts_with($real . '/', $root . '/'))) {
                    return "{$path} resolves outside the project root (" . ($real === false ? 'a broken link' : $real) . '): refused; nothing written';
                }
                if ($path === $file && is_link($path)) {
                    return "{$path} is a symlink: refused; nothing written";
                }
            }
            if ($path === $root || dirname($path) === $path) {
                break;
            }
            $path = dirname($path);
        }
    }

    return null;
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
 * Whether a writing mode prints the line it wrote (--verbose). Without an argument: the current value.
 */
function rl_verbose(?bool $set = null): bool
{
    static $verbose = false;
    if ($set !== null) {
        $verbose = $set;
    }

    return $verbose;
}

/**
 * Prints the written line only with --verbose; a redacted secret is always reported.
 *
 * @param list<string> $lines
 */
function rl_report_written(array $lines, int $redacted): void
{
    $note = $redacted > 0 ? "{$redacted} secret value(s) written as ***" : '';
    if (rl_verbose()) {
        $extra = count($lines) > 1 ? ' (+' . (count($lines) - 1) . ' detail line(s))' : '';
        echo 'logged: ' . rl_cut($lines[0]) . $extra . ($note !== '' ? ' — ' . $note : '') . "\n";
    } elseif ($note !== '') {
        echo "redacted: {$note}\n";
    }
}

/**
 * The normal form of an acceptance-criterion label: no leading `AC`, no leading zeros (`AC03` → `3`).
 */
function rl_ac_label(string $ac): string
{
    $label = (string) preg_replace('/^AC[-_ ]?(?=\d)/i', '', trim($ac));

    return (string) preg_replace('/^0+(?=\d)/', '', $label);
}

/**
 * Reads, changes and writes a file under one exclusive lock, so parallel calls lose no change.
 *
 * @param callable(string): ?string $change the new content, or null to write nothing
 *
 * @return bool|null true written, null nothing to write, false the file cannot be opened, locked or written
 */
function rl_rewrite_locked(string $file, callable $change): ?bool
{
    $handle = @fopen($file, 'c+');
    if ($handle === false) {
        return false;
    }
    try {
        if (!flock($handle, LOCK_EX)) {
            return false;
        }
        $new = $change((string) stream_get_contents($handle));
        if ($new === null) {
            return null;
        }
        if (!rewind($handle) || !ftruncate($handle, 0) || fwrite($handle, $new) !== strlen($new)) {
            return false;
        }

        return fflush($handle);
    } finally {
        flock($handle, LOCK_UN);
        fclose($handle);
    }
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
    if (!is_file($root . '/.ai-dev/.gitignore')) {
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

    return array_values(array_filter(preg_split('/\r\n|\n|\r/', (string) file_get_contents($file)) ?: [], static fn (string $l): bool => $l !== ''));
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
        'skip' => 'skip',
        default => $event,
    };
    [$text, $redacted] = rl_clean($text);
    if ($word === 'END' && $text === '') {
        return rl_error('end needs the one-line outcome: php run-log.php step <run> <n> \'<name>\' end \'<outcome>\'');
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
function rl_iter(array $run, string $ac, string $outcome, array $meta = []): int
{
    if (!preg_match('/^[A-Za-z0-9._-]+$/', $ac)) {
        return rl_error("AC `{$ac}`: letters, digits, `.`, `_`, `-`");
    }
    $ac = rl_ac_label($ac);
    [$outcome, $redacted] = rl_clean($outcome);
    if ($outcome === '') {
        return rl_error('iter needs the outcome of the iteration');
    }
    if ($meta !== []) {
        if (isset($meta['files'])) {
            $meta['files'] = implode(',', array_map(
                static fn (string $f): string => (string) preg_replace('#^(\./)+#', '', trim($f)),
                explode(',', (string) $meta['files'])
            ));
        }
        foreach (['cause', 'files', 'edit', 'verdict'] as $key) {
            $meta[$key] = trim((string) preg_replace('/[^A-Za-z0-9._\/,:@-]+/', '_', $meta[$key] ?? ''));
            if ($meta[$key] === '') {
                return rl_error("iter: --{$key} is needed with the other stuck-signal flags (--cause, --files, --edit, --verdict)");
            }
        }
        $meta['files'] = implode(',', array_unique(array_filter(explode(',', $meta['files']))));
        if (!in_array($meta['verdict'], ['PASS', 'FAIL', 'BLOCKED'], true)) {
            return rl_error('iter: --verdict is PASS, FAIL or BLOCKED');
        }
    }
    $iterations = rl_iterations($run);
    $k = ($iterations[$ac] ?? 0) + 1;
    $previous = $meta === [] ? [] : rl_iter_meta($run, $ac);
    $lines = rl_with_detail("STEP 7 — self-correct iter={$k} AC={$ac} | END", $outcome);
    if ($meta !== []) {
        $lines[] = "  - meta cause={$meta['cause']} files={$meta['files']} edit={$meta['edit']} verdict={$meta['verdict']}";
    }
    if (!rl_append($run['dir'] . '/run.log', $lines)) {
        return rl_error("cannot write {$run['rel']}/run.log");
    }
    rl_report_written($lines, $redacted);
    $stuck = $meta === [] ? null : rl_stuck_signal($previous, $meta);
    if ($stuck !== null) {
        echo "stuck: iteration {$k} on AC {$ac}: {$stuck} — escalate to the user with what was tried\n";

        return 1;
    }    if ($k >= RL_ITER_FAILSAFE) {
        echo "failsafe: iteration {$k} on AC {$ac} (limit " . RL_ITER_FAILSAFE . ") — the loop is stuck: escalate to the user with what was tried\n";

        return 1;
    }
    echo "iteration {$k} on AC {$ac} (failsafe at " . RL_ITER_FAILSAFE . ")\n";

    return 0;
}

/**
 * The `meta` detail lines of the iterations of one AC, oldest first.
 *
 * @param array{kind: string, id: string, rel: string, dir: string} $run
 *
 * @return list<array{cause: string, files: string, edit: string, verdict: string}|null> one entry per iteration, null without meta
 */
function rl_iter_meta(array $run, string $ac): array
{
    $result = [];
    $current = false;
    foreach (rl_log_lines($run) as $line) {
        if (preg_match('/' . RL_TS . 'STEP 7 — self-correct iter=\d+ AC=(\S+) \|/u', $line, $m)) {
            $current = rl_ac_label($m[1]) === $ac;
            if ($current) {
                $result[] = null;
            }
        } elseif ($current && preg_match('/\]   - meta cause=(\S+) files=(\S+) edit=(\S+) verdict=(\S+)$/', $line, $m)) {
            $result[count($result) - 1] = ['cause' => $m[1], 'files' => $m[2], 'edit' => $m[3], 'verdict' => $m[4]];
        } elseif (!str_contains($line, ']   - ')) {
            $current = false;
        }
    }

    return $result;
}

/**
 * @param list<array{cause: string, files: string, edit: string, verdict: string}> $previous iterations before this one
 * @param array<string, string> $now
 */
function rl_stuck_signal(array $previous, array $now): ?string
{
    $before = $previous === [] ? null : $previous[count($previous) - 1];
    if ($before === null) {
        return null;
    }
    foreach (['cause', 'edit'] as $key) {
        $before[$key] = strtolower($before[$key]);
        $now[$key] = strtolower($now[$key]);
    }
    $sameFiles = static function (string $a, string $b): bool {
        $a = array_map(static fn (string $f): string => (string) preg_replace('#^(\./)+#', '', $f), explode(',', $a));
        $b = array_map(static fn (string $f): string => (string) preg_replace('#^(\./)+#', '', $f), explode(',', $b));
        sort($a);
        sort($b);

        return $a === $b;
    };
    if ($before['cause'] === $now['cause'] && $before['edit'] === $now['edit'] && $now['verdict'] !== 'PASS') {
        return "same cause `{$now['cause']}` and same edit `{$now['edit']}` as the iteration before, verdict {$now['verdict']}";
    }
    if ($sameFiles($before['files'], $now['files']) && $before['edit'] === $now['edit'] && $before['verdict'] === $now['verdict'] && $now['verdict'] !== 'PASS') {
        return "same files and same edit `{$now['edit']}` as the iteration before, verdict unchanged";
    }
    if ($before['cause'] === 'insufficient-signal' && $now['cause'] === 'insufficient-signal') {
        return 'the diagnoser reported insufficient signal twice in a row';
    }

    return null;
}

/**
 * Appends the PHASES line of Step 0.
 *
 * @param array{kind: string, id: string, rel: string, dir: string} $run
 */
function rl_phases(array $run, string $on, string $off): int
{
    $lists = [];
    foreach (['on' => $on, 'off' => $off] as $name => $list) {
        $lists[$name] = array_values(array_filter(array_map('trim', explode(',', $list))));
        foreach ($lists[$name] as $phase) {
            if (!isset(RL_PHASES[$phase])) {
                return rl_error("phase `{$phase}`: one of " . implode(', ', array_keys(RL_PHASES)));
            }
        }
    }
    if (array_intersect($lists['on'], $lists['off']) !== []) {
        return rl_error('a phase is in both --on and --off');
    }
    $lines = ['PHASES on=' . implode(',', $lists['on']) . ' off=' . implode(',', $lists['off'])];
    if (!rl_append($run['dir'] . '/run.log', $lines)) {
        return rl_error("cannot write {$run['rel']}/run.log");
    }
    rl_report_written($lines, 0);

    return 0;
}

/**
 * @param array{kind: string, id: string, rel: string, dir: string} $run
 */
function rl_check_phases(array $run): int
{
    $on = $off = null;
    $steps = [];
    $iterLines = 0;
    foreach (rl_log_lines($run) as $line) {
        if (preg_match('/' . RL_TS . 'PHASES on=(\S*) off=(\S*)$/', $line, $m)) {
            $on = array_filter(explode(',', $m[1]));
            $off = array_filter(explode(',', $m[2]));
        } elseif (preg_match('/' . RL_TS . 'STEP 7 — self-correct iter=/u', $line)) {
            $iterLines++;
        } elseif (preg_match('/' . RL_TS . 'STEP (\d+[a-z]?) — (.+?) \| (START|END|skip)\b/iu', $line, $m)) {
            $event = strtolower($m[3]) === 'skip' ? 'skip' : strtoupper($m[3]);
            $steps[] = [$m[1], strtolower($m[2]), $event];
        }
    }
    if ($on === null) {
        return rl_error('no PHASES line in run.log: log it with phases <run> --on <list> --off <list>');
    }
    $events = static function (string $phase) use ($steps): array {
        [$number, $with, $without] = RL_PHASES[$phase];
        $found = [];
        foreach ($steps as [$n, $name, $event]) {
            if ($n === $number && ($with === null || str_contains($name, $with)) && ($without === null || !str_contains($name, $without))) {
                $found[] = $event;
            }
        }

        return $found;
    };
    $problems = [];
    $skipped = [];
    foreach ($on as $phase) {
        if ($phase === 'selfcorrect') {
            continue;
        }
        $found = $events($phase);
        if ($found === []) {
            $problems[] = "phase {$phase} is on, but run.log has no STEP " . RL_PHASES[$phase][0] . ' line';
        } elseif (!array_diff($found, ['skip'])) {
            $skipped[] = $phase;
        }
    }
    foreach ($off as $phase) {
        $ran = ($phase === 'selfcorrect' && $iterLines > 0) || array_diff($events($phase), ['skip']) !== [];
        if ($ran) {
            $problems[] = "phase {$phase} is off, but run.log has " . ($phase === 'selfcorrect' ? 'iter or STEP 7 lines' : 'STEP ' . RL_PHASES[$phase][0] . ' lines');
        }
    }
    echo 'Phase check: ' . ($problems === [] ? 'OK' : count($problems) . ' finding(s)') . ' (on: ' . implode(',', $on) . '; off: ' . implode(',', $off) . ")\n";
    if ($skipped !== []) {
        echo '  on but skipped with a reason: ' . implode(', ', $skipped) . "\n";
    }
    foreach (array_slice($problems, 0, 8) as $problem) {
        echo '  - ' . rl_cut($problem) . "\n";
    }

    return $problems === [] ? 0 : 1;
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
        if (preg_match('/' . RL_TS . 'STEP 7 — self-correct iter=(\d+) AC=(\S+) \|/u', $line, $m)) {
            $ac = rl_ac_label($m[2]);
            $iterations[$ac] = max($iterations[$ac] ?? 0, (int) $m[1]);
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
        if (preg_match('/' . RL_TS . 'LOOPBACK attempt=(\d+) \|/', $line, $m)) {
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
    $customization = $run['kind'] === 'spryker-customization';
    $written = rl_rewrite_locked($file, static function (string $body) use ($customization, $open, $bullet): string {
        $lines = preg_split('/\r\n|\n|\r/', rtrim($body, "\n")) ?: [];
        if ($customization) {
            $lines = $open ? rl_insert_in_section($lines, RL_CUSTOMIZATION_OPEN, $bullet) : rl_insert_before_heading($lines, RL_CUSTOMIZATION_OPEN, $bullet);
        } else {
            $lines = rl_insert_in_section($lines, $open ? RL_BUGFIX_OPEN : RL_BUGFIX_DECISIONS, $bullet);
        }

        return implode("\n", $lines) . "\n";
    });
    if ($written !== true) {
        return rl_error("cannot write {$run['rel']}/decisions.md");
    }
    $logLines = [($open ? 'OPEN ' : 'DECISION ') . ltrim((string) preg_replace('/^- /', '', ltrim($entry[0])))];
    rl_append($run['dir'] . '/run.log', $logLines);
    if (rl_verbose()) {
        $section = $customization ? ($open ? 'OPEN QUESTIONS / RISKS' : 'the decisions above OPEN QUESTIONS / RISKS') : ($open ? 'OPEN QUESTIONS / RISKS / FURTHER BUGS' : 'CRITICAL DECISIONS');
        echo "recorded: decisions.md ({$section}); run.log: " . rl_cut($logLines[0]) . ($redacted > 0 ? " — {$redacted} secret value(s) written as ***" : '') . "\n";
    } elseif ($redacted > 0) {
        echo "redacted: {$redacted} secret value(s) written as ***\n";
    }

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
 * A header line of decisions.md (`status:`, `title:`) in its first five lines, or null.
 *
 * @param array{kind: string, id: string, rel: string, dir: string} $run
 */
function rl_status_value(array $run, string $key = 'status'): ?string
{
    $file = $run['dir'] . '/decisions.md';
    if (!is_file($file)) {
        return null;
    }
    foreach (array_slice(preg_split('/\r\n|\n|\r/', (string) file_get_contents($file)) ?: [], 0, 5) as $line) {
        if (preg_match('/^' . preg_quote($key, '/') . ':\s*(.*)$/', $line, $m)) {
            return trim($m[1]);
        }
    }

    return null;
}

/** Evidence is real text: not only punctuation, and not a word that says there is none. */
function rl_real_evidence(string $evidence): bool
{
    $plain = strtolower(trim((string) preg_replace('/^evidence\s*:?/i', '', trim($evidence))));
    $plain = trim($plain, " \t.,;:-–—_*`'\"()[]");

    return $plain !== '' && !preg_match('/^(none|n\/?a|tbd|todo|nothing|no evidence|-+|\?+)$/', $plain) && preg_match('/[\p{L}\p{N}]/u', $plain);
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
    if ($status === 'checked') {
        $facts = rl_facts($run);
        $red = array_keys(array_filter($facts['verdicts'], static fn (string $v): bool => $v !== 'PASS'));
        for ($ac = 1; $facts['acs'] !== null && $ac <= $facts['acs']; $ac++) {
            if (!isset($facts['verdicts'][(string) $ac])) {
                $red[] = $ac . ' (no verdict)';
            }
        }
        if ($facts['acs'] === null || $facts['acs'] < 1 || $red !== []) {
            return rl_error('status checked refused: ' . ($facts['acs'] === null ? 'no `ACs=<N>` line in run.log' : ($facts['acs'] < 1 ? '`ACs=0`: a run without an acceptance criterion cannot be checked' : 'AC without a PASS verdict: ' . implode(', ', $red))));
        }
        if ($facts['open'] !== []) {
            return rl_error('status checked refused: the last event of verify AC ' . implode(', ', array_keys($facts['open'])) . ' is not an END (the step is open again)');
        }
        $bare = [];
        for ($ac = 1; $ac <= $facts['acs']; $ac++) {
            if (!rl_real_evidence($facts['evidence'][(string) $ac] ?? '')) {
                $bare[] = $ac;
            }
        }
        if ($bare !== []) {
            return rl_error('status checked refused: PASS without evidence for AC ' . implode(', ', $bare) . ' (the line is `PASS <evidence>`)');
        }
    }
    if ($status === 'built') {
        $refresh = rl_facts($run)['refresh'];
        if ($refresh === null || $refresh[0] !== 'END' || !preg_match('/^exit[ =]0(?:\s*\([^()]*\))?$/', $refresh[1])) {
            return rl_error('status built refused: the last STEP 5 event ' . ($refresh === null ? 'is missing' : "is `{$refresh[0]} {$refresh[1]}`") . '; it must be `END exit 0` (a note in parentheses is allowed)');
        }
    }
    $found = false;
    $old = '';
    $written = rl_rewrite_locked($file, static function (string $body) use ($status, &$found, &$old): ?string {
        $lines = preg_split('/\r\n|\n|\r/', $body) ?: [];
        for ($i = 0; $i < min(5, count($lines)); $i++) {
            if (preg_match('/^status:\s*(.*)$/', $lines[$i], $m)) {
                $old = trim($m[1]);
                $lines[$i] = "status: {$status}";
                $found = true;
                break;
            }
        }
        if ($found && $old === $status) {
            return null;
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

        return implode("\n", $lines);
    });
    if ($written === null) {
        echo "status: {$status} (unchanged); nothing written\n";

        return 0;
    }
    if ($written === false) {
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
function rl_show(string $root, array $run, int $limit): int
{
    $lines = rl_log_lines($run);
    echo "run: {$run['rel']}/\n";
    foreach (['title', 'status'] as $key) {
        $value = rl_status_value($run, $key);
        if ($value !== null) {
            echo "{$key}: " . rl_cut($value) . "\n";
        }
    }
    $branch = rl_git_branch($root);
    if ($branch !== null) {
        echo "branch: {$branch}\n";
    }
    $first = preg_match('/^\[([^\]]+)\]/', $lines[0] ?? '', $m) ? $m[1] : null;
    $last = preg_match('/^\[([^\]]+)\]/', $lines[count($lines) - 1] ?? '', $m) ? $m[1] : null;
    echo 'run.log: ' . count($lines) . ' line(s)' . ($first !== null ? ", {$first} … {$last}" : '') . "\n";
    $open = [];
    foreach ($lines as $line) {
        if (preg_match('/' . RL_TS . 'STEP (\S+) — (.+?) \| (START|END)\b/u', $line, $m)) {
            // The key is the step number and the name: steps with one number (STEP 6 per AC) stay apart.
            $step = 'STEP ' . $m[1] . ' — ' . $m[2];
            if ($m[3] === 'START') {
                $open[$step] = $step;
            } else {
                unset($open[$step]);
            }
        }
    }
    echo 'started, no END: ' . ($open === [] ? 'none' : implode('; ', array_values($open))) . "\n";
    $bullets = rl_open_bullets($run);
    echo 'OPEN items: ' . ($bullets === [] ? 'none' : count($bullets)) . "\n";
    foreach ($bullets as $bullet) {
        echo '  - ' . rl_cut(rl_clean($bullet)[0]) . "\n";
    }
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
 * The current git branch of the project, `detached at <commit>`, or null without git.
 */
function rl_git_branch(string $root): ?string
{
    foreach ([['symbolic-ref', '--short', '-q', 'HEAD'], ['rev-parse', '--short', 'HEAD']] as $index => $command) {
        $process = @proc_open(array_merge(['git'], $command), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root);
        if (!is_resource($process)) {
            return null;
        }
        $value = trim((string) stream_get_contents($pipes[1]));
        stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        if (proc_close($process) === 0 && $value !== '') {
            return $index === 0 ? $value : "detached at {$value}";
        }
    }

    return null;
}

/**
 * The facts of a run that the report modes use.
 *
 * @param array{kind: string, id: string, rel: string, dir: string} $run
 *
 * @return array{acs: ?int, verdicts: array<string, string>, evidence: array<string, string>, skipped: array<string, string>, open: array<string, string>, refresh: ?array{0: string, 1: string}}
 */
function rl_facts(array $run): array
{
    $facts = ['acs' => null, 'verdicts' => [], 'evidence' => [], 'skipped' => [], 'open' => [], 'refresh' => null];
    foreach (rl_log_lines($run) as $line) {
        // The last event of a step decides: an event after its END (start, fail, probe) opens it again.
        if (preg_match('/' . RL_TS . 'STEP 6 — verify AC=(\S+) \| (\S+)/u', $line, $m)) {
            if ($m[2] === 'END') {
                unset($facts['open'][rl_ac_label($m[1])]);
            } else {
                $facts['open'][rl_ac_label($m[1])] = $m[2];
            }
        }
        if (preg_match('/' . RL_TS . 'STEP 5 — [^|]*\| (\S+)\s*(.*)$/u', $line, $m)) {
            $facts['refresh'] = [$m[1], trim($m[2])];
        }
        if (preg_match('/' . RL_TS . 'STEP 1 — [^|]*\| END ACs=(\d+)\b/u', $line, $m)) {
            $facts['acs'] = (int) $m[1];
        } elseif (preg_match('/' . RL_TS . 'STEP 6 — verify AC=(\S+) \| END (PASS|FAIL|BLOCKED)\b\s*(.*)$/u', $line, $m)) {
            $facts['verdicts'][rl_ac_label($m[1])] = $m[2];
            $facts['evidence'][rl_ac_label($m[1])] = trim($m[3]);
        } elseif (preg_match('/' . RL_TS . 'STEP (\d+[a-z]?) — (.+?) \| skip\b\s*(.*)$/iu', $line, $m)) {
            $facts['skipped'][$m[1]] = $m[2] . ($m[3] !== '' ? ': ' . $m[3] : '');
        }
    }

    return $facts;
}

/**
 * @param array{kind: string, id: string, rel: string, dir: string} $run
 *
 * @return list<string> the bullets of the OPEN QUESTIONS / RISKS section, without the `- `
 */
function rl_open_bullets(array $run): array
{
    $bullets = [];
    $inSection = false;
    foreach (preg_split('/\r\n|\n|\r/', (string) @file_get_contents($run['dir'] . '/decisions.md')) ?: [] as $line) {
        if (str_starts_with($line, '## ')) {
            $inSection = str_starts_with($line, RL_CUSTOMIZATION_OPEN);
        } elseif ($inSection && str_starts_with($line, '- ')) {
            $bullets[] = trim(substr($line, 2));
        }
    }

    return $bullets;
}

/**
 * The AC ids of a run: 1..N from `ACs=<N>`, and every id that has a verdict, in natural order.
 *
 * @return list<string>
 */
function rl_ac_ids(array $facts): array
{
    $ids = $facts['acs'] === null ? [] : array_map('strval', $facts['acs'] > 0 ? range(1, $facts['acs']) : []);
    $ids = array_values(array_unique(array_merge($ids, array_map('strval', array_keys($facts['verdicts'])))));
    natsort($ids);

    return array_values($ids);
}

/**
 * @param array{kind: string, id: string, rel: string, dir: string} $run
 */
function rl_report(string $root, array $run): int
{
    $facts = rl_facts($run);
    $ids = rl_ac_ids($facts);
    $acs = count($ids);
    $rows = [];
    $green = 0;
    foreach ($ids as $ac) {
        $verdict = $facts['verdicts'][$ac] ?? null;
        $green += $verdict === 'PASS' ? 1 : 0;
        $status = $verdict === 'PASS' ? '✅ green' : ($verdict === 'BLOCKED' ? '❌ blocked' : ($verdict === 'FAIL' ? '❌ failed-after-retries' : '❌ no verdict'));
        $rows[] = "| {$ac} | <short summary> | {$status} | " . str_replace('|', '\\|', $facts['evidence'][$ac] ?? '') . ' |';
    }
    $files = [];
    $process = proc_open(['git', 'status', '--porcelain'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root);
    if (is_resource($process)) {
        foreach (explode("\n", (string) stream_get_contents($pipes[1])) as $line) {
            if (strlen($line) > 3 && !str_contains($line, '.ai-dev/')) {
                $files[] = '  - ' . substr($line, 3) . ' — <one-line purpose>';
            }
        }
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);
    }
    $caveats = [];
    foreach ($facts['skipped'] as $number => $what) {
        $caveats[] = "- STEP {$number} skipped — {$what}";
    }
    foreach (rl_open_bullets($run) as $bullet) {
        $caveats[] = '- ' . $bullet;
    }
    $report = implode("\n", array_merge(
        ["## Implementation Report — {$run['id']}", '', 'Quality bar: <PoC | MVP>', '', '### Acceptance Criteria', '| # | AC | Status | Evidence |', '|---|----|--------|----------|'],
        $rows,
        ['', '### Diff summary', '- Files touched: ' . count($files), '- Files:'],
        $files,
        ['', '### Caveats (skipped phases, accepted risks, PoC shortcuts)'],
        $caveats === [] ? ['- none'] : $caveats,
        ['', '### Run log', '- `' . $run['dir'] . '/run.log`', '', '### Stage and commit?', "Branch `ai-customize/{$run['id']}`. {$green} of {$acs} ACs green. Stage and commit these files?"]
    )) . "\n";
    file_put_contents($run['dir'] . '/report.md', $report);
    echo $report;

    return 0;
}

/**
 * @param array{kind: string, id: string, rel: string, dir: string} $run
 */
function rl_check_report(array $run, string $reportFile): int
{
    if (!is_file($reportFile)) {
        return rl_error("report file not found: {$reportFile}");
    }
    $text = (string) file_get_contents($reportFile);
    $facts = rl_facts($run);
    if ($facts['acs'] === null) {
        return rl_error('no `ACs=<N>` line in run.log: log it with step <run> 1 "acceptance criteria" end "ACs=<N>"');
    }
    $problems = [];
    $rows = [];
    $section = preg_match('/^###\s*Acceptance Criteria[^\n]*\n(.*?)(?=^###|\z)/ms', $text, $a) ? $a[1] : $text;
    foreach (preg_split('/\r\n|\n|\r/', $section) ?: [] as $line) {
        if (!preg_match('/^\|\s*([A-Za-z0-9._-]+)\s*\|/', trim($line), $id) || !preg_match('/\d/', $id[1])) {
            continue;
        }
        $cells = array_map('trim', preg_split('/(?<!\\\\)\|/', trim(trim($line), '|')) ?: []);
        $rowAc = rl_ac_label($id[1]);
        if (isset($rows[$rowAc])) {
            $problems[] = "duplicate row for AC {$rowAc}";
        }
        $rows[$rowAc] = $cells[2] ?? '';
    }
    $green = 0;
    foreach (rl_ac_ids($facts) as $ac) {
        $verdict = $facts['verdicts'][(string) $ac] ?? 'none';
        $green += $verdict === 'PASS' ? 1 : 0;
        if (!isset($rows[(string) $ac])) {
            $problems[] = "AC {$ac}: no row in the report";
        } elseif (str_contains($rows[(string) $ac], '✅') !== ($verdict === 'PASS')) {
            $problems[] = "AC {$ac}: the report says `{$rows[(string) $ac]}`, run.log says {$verdict}";
        }
    }
    $acCount = count(rl_ac_ids($facts));
    if (count($rows) !== $acCount) {
        $problems[] = 'the report has ' . count($rows) . " AC rows, run.log has {$acCount} ACs";
    }
    if (preg_match_all('/(\d+) of (\d+) ACs green/', $text, $t, PREG_SET_ORDER) !== 1) {
        $problems[] = count($t) === 0 ? 'no `<X of N> ACs green` line' : 'more than one `<X of N> ACs green` line';
    } elseif ((int) $t[0][1] !== $green || (int) $t[0][2] !== $acCount) {
        $problems[] = "the report says {$t[0][1]} of {$t[0][2]} ACs green, run.log says {$green} of {$acCount}";
    }
    $caveats = preg_match('/^###\s*Caveats[^\n]*\n(.*?)(?=^###|\z)/ms', $text, $c) ? strtolower($c[1]) : '';
    foreach (rl_open_bullets($run) as $bullet) {
        if (!str_contains($caveats, strtolower(mb_substr($bullet, 0, 25)))) {
            $problems[] = 'OPEN item not in Caveats: ' . mb_substr($bullet, 0, 60);
        }
    }
    foreach ($facts['skipped'] as $number => $what) {
        $name = strtolower(trim((string) strtok($what, ':')));
        if (!preg_match('/\bstep ' . preg_quote((string) $number, '/') . '\b/', $caveats) && !($name !== '' && preg_match('/(?<![\w-])' . preg_quote($name, '/') . '(?![\w-])/', $caveats))) {
            $problems[] = "skipped STEP {$number} not in Caveats: {$what}";
        }
    }
    echo 'Report check: ' . ($problems === [] ? 'OK' : count($problems) . ' finding(s)') . "\n";
    foreach (array_slice($problems, 0, 10) as $problem) {
        echo '  - ' . rl_cut($problem) . "\n";
    }

    return $problems === [] ? 0 : 1;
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
        } elseif ($arg === '--verbose') {
            rl_verbose(true);
        } elseif (in_array($arg, ['--title', '--lines', '--cause', '--files', '--edit', '--verdict', '--on', '--off'], true)) {
            if (!isset($args[$i + 1])) {
                return rl_error("{$arg} needs a value. Run: php run-log.php --help");
            }
            $options[substr($arg, 2)] = $args[++$i];
        } else {
            return rl_error('Unknown option ' . (string) strtok($arg, '=') . '. Run: php run-log.php --help');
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
    $outside = rl_outside_root($root, $run['dir']) ?? rl_unsafe_target($root, [
        $run['dir'] . '/run.log', $run['dir'] . '/decisions.md', $run['dir'] . '/report.md', $root . '/.ai-dev/.gitignore',
    ]);
    if ($outside !== null) {
        return rl_error($outside);
    }
    $count = count($positional);
    if ($mode === 'init') {
        return $count === 2 ? rl_init($root, $run, $options['title'] ?? null) : rl_usage_error();
    }
    $missing = rl_require_run($run);
    if ($missing !== null && in_array($mode, ['step', 'iter', 'attempt', 'decision', 'status', 'note', 'rename', 'show', 'report', 'check-report', 'phases', 'check-phases'], true)) {
        return rl_error($missing);
    }
    $lines = $options['lines'] ?? '10';
    if (!ctype_digit((string) $lines)) {
        return rl_error('--lines needs a number (0 = all)');
    }

    return match (true) {
        $mode === 'step' && ($count === 5 || $count === 6) => rl_step($run, $positional[2], $positional[3], $positional[4], $positional[5] ?? ''),
        $mode === 'iter' && $count === 4 => rl_iter($run, $positional[2], $positional[3], array_intersect_key($options, array_flip(['cause', 'files', 'edit', 'verdict']))),
        $mode === 'phases' && $count === 2 && isset($options['on'], $options['off']) => rl_phases($run, $options['on'], $options['off']),
        $mode === 'check-phases' && $count === 2 => rl_check_phases($run),
        $mode === 'attempt' && $count === 4 => rl_attempt($run, $positional[2], $positional[3]),
        $mode === 'decision' && $count === 3 => rl_decision($run, $positional[2], isset($options['open'])),
        $mode === 'status' && $count === 3 => rl_status($run, $positional[2]),
        $mode === 'note' && $count === 3 => rl_note($run, $positional[2]),
        $mode === 'rename' && $count === 3 => rl_rename($root, $run, $positional[2]),
        $mode === 'show' && $count === 2 => rl_show($root, $run, (int) $lines),
        $mode === 'report' && $count === 2 => rl_report($root, $run),
        $mode === 'check-report' && $count === 3 => rl_check_report($run, $positional[2]),
        default => rl_usage_error(),
    };
}

function rl_usage_error(): int
{
    return rl_error('Usage: php run-log.php init|step|iter|phases|check-phases|attempt|decision|status|note|rename|show <run> … — see --help');
}

if (realpath($argv[0] ?? '') === __FILE__) {
    exit(rl_main($argv));
}

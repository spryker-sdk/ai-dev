<?php

declare(strict_types=1);

/**
 * PreToolUse — a shell command that rebuilds the stack or imports data (`docker/sdk reset`,
 * `docker/sdk clean-data`, `docker/sdk up`, `console data:import`) does not run while
 * `validate.php gate` has a gating finding. Active only below a folder with `.ai-dev/gate-baseline.json`.
 *
 * The command is parsed, not searched as text: it is split into simple commands, and only the
 * program of a simple command and its arguments decide. The parse rules are listed in hooks/README.md.
 */

require __DIR__ . '/lib.php';

/** The exit code each harness reads as "blocked". Claude Code wants 2; Copilot reads the JSON on exit 0. */
const REBUILD_BLOCK_EXIT = ['claude' => 2, 'copilot' => 0];

/** Programs that run the command in their arguments. Value: options of the wrapper that take a value. */
const REBUILD_WRAPPERS = [
    'time' => [], 'nohup' => [], 'exec' => [], 'command' => [], 'builtin' => [],
    'env' => ['-u', '-C', '-S'], 'sudo' => ['-u', '-g', '-h', '-p', '-C', '-D', '-U', '-r', '-t'],
    'nice' => ['-n'], 'ionice' => ['-c', '-n'], 'stdbuf' => ['-i', '-o', '-e'],
    'timeout' => ['-s', '-k', '--signal', '--kill-after'],
];

/** Shells whose `-c <string>` argument is a command line. */
const REBUILD_SHELLS = ['bash', 'sh', 'zsh', 'dash', 'ksh'];

/** The shell command of the tool call, or '' when the call is not a shell tool. */
function rebuild_command(array $payload): string
{
    $tool = strtolower((string) ($payload['tool_name'] ?? $payload['toolName'] ?? ''));
    if (!in_array($tool, ['bash', 'shell', 'powershell', 'run_in_terminal'], true)) {
        return '';
    }
    $input = $payload['tool_input'] ?? null;
    if ($input === null && isset($payload['toolArgs'])) {
        $input = is_string($payload['toolArgs']) ? json_decode($payload['toolArgs'], true) : $payload['toolArgs'];
    }

    return is_array($input) ? (string) ($input['command'] ?? '') : '';
}

/**
 * Split a command line into simple commands.
 *
 * @return list<array{words: list<string>, top: bool}> words with quotes removed; top = not inside `$(...)`, backticks or `-c`
 */
function rebuild_parse(string $line, bool $top = true, int $depth = 0): array
{
    if ($depth > 6) {
        return [];
    }
    $commands = [];
    $words = [];
    $word = null;
    $redirect = false;
    $heredocs = [];
    $n = strlen($line);
    $finishWord = static function () use (&$word, &$words, &$redirect): void {
        if ($word !== null) {
            if ($redirect) {
                $redirect = false;
            } else {
                $words[] = $word;
            }
        }
        $word = null;
    };
    $finishCommand = static function () use (&$words, &$commands, $top, $finishWord): void {
        $finishWord();
        if ($words !== []) {
            $commands[] = ['words' => $words, 'top' => $top];
        }
        $words = [];
    };
    $nested = static function (string $inner) use (&$commands, $depth): void {
        foreach (rebuild_parse($inner, false, $depth + 1) as $c) {
            $commands[] = $c;
        }
    };
    for ($i = 0; $i < $n; $i++) {
        $c = $line[$i];
        if ($c === '\\') {
            if ($i + 1 < $n && $line[$i + 1] === "\n") {
                $i++;
                continue;
            }
            $word = ($word ?? '') . ($line[$i + 1] ?? '');
            $i++;
            continue;
        }
        if ($c === "'") {
            $end = strpos($line, "'", $i + 1);
            $end = $end === false ? $n : $end;
            $word = ($word ?? '') . substr($line, $i + 1, $end - $i - 1);
            $i = $end;
            continue;
        }
        if ($c === '"') {
            $buf = '';
            for ($i++; $i < $n && $line[$i] !== '"'; $i++) {
                if ($line[$i] === '\\' && $i + 1 < $n) {
                    $next = $line[$i + 1];
                    $buf .= in_array($next, ['"', '\\', '$', '`'], true) ? $next : ($next === "\n" ? '' : '\\' . $next);
                    $i++;
                } elseif ($line[$i] === '$' && ($line[$i + 1] ?? '') === '(') {
                    $end = rebuild_match_paren($line, $i + 1);
                    $nested(substr($line, $i + 2, $end - $i - 2));
                    $buf .= substr($line, $i, $end - $i + 1);
                    $i = $end;
                } elseif ($line[$i] === '`') {
                    $end = strpos($line, '`', $i + 1);
                    $end = $end === false ? $n : $end;
                    $nested(substr($line, $i + 1, $end - $i - 1));
                    $i = $end;
                } else {
                    $buf .= $line[$i];
                }
            }
            $word = ($word ?? '') . $buf;
            continue;
        }
        if ($c === '$' && ($line[$i + 1] ?? '') === '(') {
            $end = rebuild_match_paren($line, $i + 1);
            $nested(substr($line, $i + 2, $end - $i - 2));
            $word = ($word ?? '') . substr($line, $i, $end - $i + 1);
            $i = $end;
            continue;
        }
        if ($c === '`') {
            $end = strpos($line, '`', $i + 1);
            $end = $end === false ? $n : $end;
            $nested(substr($line, $i + 1, $end - $i - 1));
            $word = ($word ?? '') . '`';
            $i = $end;
            continue;
        }
        if ($c === '#' && $word === null) {
            $end = strpos($line, "\n", $i);
            $i = ($end === false ? $n : $end) - 1;
            continue;
        }
        if ($c === '<' && substr($line, $i, 2) === '<<' && substr($line, $i, 3) !== '<<<') {
            $finishWord();
            $i += 2;
            $strip = ($line[$i] ?? '') === '-';
            if ($strip) {
                $i++;
            }
            while ($i < $n && ($line[$i] === ' ' || $line[$i] === "\t")) {
                $i++;
            }
            $start = $i;
            while ($i < $n && !preg_match('/[\s;&|()<>]/', $line[$i])) {
                $i++;
            }
            $delim = str_replace(['"', "'", '\\'], '', substr($line, $start, $i - $start));
            $i--;
            if ($delim !== '') {
                $heredocs[] = [$delim, $strip];
            }
            continue;
        }
        if ($c === '>' || $c === '<' || ($c === '&' && ($line[$i + 1] ?? '') === '>')) {
            if ($word !== null && ctype_digit($word)) {
                $word = null;
            }
            $finishWord();
            while ($i + 1 < $n && in_array($line[$i + 1], ['>', '<', '&', '|'], true)) {
                $i++;
            }
            if (($line[$i] ?? '') === '&' && preg_match('/\G(?:\d+|-)/', $line, $m, 0, $i + 1) === 1) {
                $i += strlen($m[0]);
                continue;
            }
            $redirect = true;
            continue;
        }
        if ($c === "\n") {
            $finishCommand();
            foreach ($heredocs as [$delim, $strip]) {
                while ($i < $n) {
                    $end = strpos($line, "\n", $i + 1);
                    $end = $end === false ? $n : $end;
                    $row = substr($line, $i + 1, $end - $i - 1);
                    $i = $end;
                    if (($strip ? ltrim($row, "\t") : $row) === $delim) {
                        break;
                    }
                }
            }
            $heredocs = [];
            continue;
        }
        if (in_array($c, [';', '&', '|', '(', ')', '{', '}'], true)) {
            if (($c === '{' || $c === '}') && ($word !== null || !preg_match('/[\s;]/', $line[$i + 1] ?? ' '))) {
                $word = ($word ?? '') . $c;
                continue;
            }
            $finishCommand();
            continue;
        }
        if ($c === ' ' || $c === "\t") {
            $finishWord();
            continue;
        }
        $word = ($word ?? '') . $c;
    }
    $finishCommand();

    return $commands;
}

/** The offset of the `)` that closes the `(` at $open, or the end of the line. */
function rebuild_match_paren(string $line, int $open): int
{
    $depth = 0;
    $n = strlen($line);
    for ($i = $open; $i < $n; $i++) {
        $c = $line[$i];
        if ($c === '\\') {
            $i++;
        } elseif ($c === "'") {
            $end = strpos($line, "'", $i + 1);
            $i = $end === false ? $n : $end;
        } elseif ($c === '(') {
            $depth++;
        } elseif ($c === ')' && --$depth === 0) {
            return $i;
        }
    }

    return $n;
}

/** Drop leading `VAR=value` words and wrapper programs. @param list<string> $words @return list<list<string>> the simple commands they run */
function rebuild_unwrap(array $words, int $depth = 0): array
{
    while ($words !== [] && preg_match('/^[A-Za-z_][A-Za-z0-9_]*=/', $words[0])) {
        array_shift($words);
    }
    if ($words === [] || $depth > 6) {
        return [];
    }
    $program = basename($words[0]);
    if (isset(REBUILD_WRAPPERS[$program])) {
        $valued = REBUILD_WRAPPERS[$program];
        array_shift($words);
        while ($words !== [] && (str_starts_with($words[0], '-') || ($program === 'env' && str_contains($words[0], '=')))) {
            $opt = array_shift($words);
            if ($opt === '--') {
                break;
            }
            if (in_array($opt, $valued, true)) {
                array_shift($words);
            }
        }
        if ($program === 'timeout' && $words !== []) {
            array_shift($words);
        }

        return rebuild_unwrap($words, $depth + 1);
    }
    if ($program === 'script') {
        array_shift($words);
        $rest = [];
        while ($words !== []) {
            $w = array_shift($words);
            if ($w === '-c' && $words !== []) {
                return rebuild_from_line(array_shift($words), $depth);
            }
            if (in_array($w, ['-t', '-T', '-F', '-I', '-O', '-B', '-E', '-m'], true) && $words !== [] && !str_starts_with($words[0], '-')) {
                if (!in_array($w, ['-t', '-F'], true)) {
                    array_shift($words);
                }
                continue;
            }
            if (!str_starts_with($w, '-')) {
                $rest = $words;
                break;
            }
        }

        return $rest === [] ? [] : rebuild_unwrap($rest, $depth + 1);
    }
    if (in_array($program, REBUILD_SHELLS, true)) {
        for ($k = 1, $m = count($words); $k < $m; $k++) {
            if (preg_match('/^-[a-z]*c[a-z]*$/', $words[$k])) {
                return isset($words[$k + 1]) ? rebuild_from_line($words[$k + 1], $depth) : [];
            }
            if (!str_starts_with($words[$k], '-')) {
                return rebuild_unwrap(array_slice($words, $k), $depth + 1);
            }
        }

        return [];
    }
    if ($program === 'eval') {
        return rebuild_from_line(implode(' ', array_slice($words, 1)), $depth);
    }

    return [$words];
}

/** @return list<list<string>> */
function rebuild_from_line(string $line, int $depth): array
{
    $out = [];
    foreach (rebuild_parse($line, false, $depth + 1) as $c) {
        foreach (rebuild_unwrap($c['words'], $depth + 1) as $w) {
            $out[] = $w;
        }
    }

    return $out;
}

/** Which of the four rebuild commands one simple command is, or null. @param list<string> $words */
function rebuild_simple_verb(array $words, int $depth = 0): ?string
{
    if ($words === [] || $depth > 6) {
        return null;
    }
    $args = array_slice($words, 1);
    if (in_array('--help', $args, true) || in_array('-h', $args, true)) {
        return null;
    }
    $program = $words[0];
    if (preg_match('~(?:^|/)docker/sdk$~', $program) === 1) {
        $positional = array_values(array_filter($args, static fn (string $a): bool => !str_starts_with($a, '-')));
        $sub = $positional[0] ?? '';
        if (in_array($sub, ['reset', 'clean-data', 'up'], true)) {
            return 'docker/sdk ' . $sub;
        }
        $at = array_search($sub, $args, true);
        $rest = $at === false ? [] : array_slice($args, (int) $at + 1);
        if ($sub === 'console') {
            return rebuild_simple_verb(array_merge(['console'], $rest), $depth + 1);
        }
        if ($sub === 'cli') {
            if (count($rest) === 1 && preg_match('/\s/', $rest[0])) {
                foreach (rebuild_from_line($rest[0], $depth) as $w) {
                    if (($v = rebuild_simple_verb($w, $depth + 1)) !== null) {
                        return $v;
                    }
                }

                return null;
            }
            foreach (rebuild_unwrap($rest, $depth + 1) as $w) {
                if (($v = rebuild_simple_verb($w, $depth + 1)) !== null) {
                    return $v;
                }
            }
        }

        return null;
    }
    if (basename($program) === 'php' && isset($args[0]) && basename($args[0]) === 'console') {
        return rebuild_simple_verb($args, $depth + 1);
    }
    if (basename($program) === 'console' && ($program === 'console' || str_ends_with($program, 'bin/console'))) {
        foreach ($args as $a) {
            if (!str_starts_with($a, '-')) {
                return preg_match('/^data:import(?::|$)/', $a) === 1 ? 'console data:import' : null;
            }
        }
    }

    return null;
}

/**
 * The first rebuild command of the line and the folder it runs in.
 *
 * @return array{verb: string, dir: string}|null
 */
function rebuild_find(string $command, string $cwd): ?array
{
    $dir = $cwd;
    foreach (rebuild_parse($command) as $c) {
        $words = $c['words'];
        if ($c['top'] && ($words[0] ?? '') === 'cd') {
            $dir = rebuild_cd($dir, $words[1] ?? '~');
            continue;
        }
        foreach (rebuild_unwrap($words) as $w) {
            if (($verb = rebuild_simple_verb($w)) !== null) {
                return ['verb' => $verb, 'dir' => $dir];
            }
        }
    }

    return null;
}

/** Back-compatible: which of the four rebuild commands this line runs, or null. */
function rebuild_verb(string $command): ?string
{
    return rebuild_find($command, '.')['verb'] ?? null;
}

/** The folder after `cd <target>`; an unknown target (a variable, a missing folder) keeps the folder. */
function rebuild_cd(string $dir, string $target): string
{
    if ($target === '~' || str_starts_with($target, '~/')) {
        $target = rtrim((string) getenv('HOME'), '/') . substr($target, 1);
    }
    if ($target === '' || str_contains($target, '$') || $target === '-') {
        return $dir;
    }
    $path = str_starts_with($target, '/') ? $target : $dir . '/' . $target;
    $real = realpath($path);

    return $real !== false && is_dir($real) ? $real : $dir;
}

/** The nearest folder at or above $dir that has `.ai-dev/gate-baseline.json`, or null. */
function rebuild_project_root(string $dir): ?string
{
    $dir = realpath($dir) ?: $dir;
    while (true) {
        if (is_file($dir . '/.ai-dev/gate-baseline.json')) {
            return $dir;
        }
        $parent = dirname($dir);
        if ($parent === $dir) {
            return null;
        }
        $dir = $parent;
    }
}

/**
 * Run the gate.
 *
 * @return array{ran: bool, code: int, count: int, first: string, why: string}
 */
function rebuild_run_gate(string $root, string $gateScript, int $timeout = 45): array
{
    $fail = static fn (string $why): array => ['ran' => false, 'code' => -1, 'count' => 0, 'first' => '', 'why' => $why];
    if ($gateScript === '' || !is_file($gateScript)) {
        return $fail('no validate.php found');
    }
    $proc = @proc_open([PHP_BINARY, $gateScript, 'gate'], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root);
    if (!is_resource($proc)) {
        return $fail('the gate could not start');
    }
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);
    $out = '';
    $deadline = microtime(true) + $timeout;
    $code = null;
    while (microtime(true) < $deadline) {
        $read = [$pipes[1], $pipes[2]];
        $w = $e = null;
        if (@stream_select($read, $w, $e, 0, 200000) > 0) {
            foreach ($read as $r) {
                $chunk = (string) fread($r, 65536);
                if ($r === $pipes[1]) {
                    $out .= $chunk;
                }
            }
        }
        $status = proc_get_status($proc);
        if (!$status['running']) {
            $code = $status['exitcode'];
            $out .= (string) stream_get_contents($pipes[1]);
            break;
        }
    }
    if ($code === null) {
        proc_terminate($proc);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($proc);

        return $fail("the gate did not finish in {$timeout} s");
    }
    fclose($pipes[1]);
    fclose($pipes[2]);
    $closed = proc_close($proc);
    $code = $code >= 0 ? $code : $closed;
    $json = json_decode($out, true);
    if (!is_array($json)) {
        return $fail("the gate exited {$code} without a JSON report");
    }
    $count = (int) ($json['gatingCount'] ?? 0);
    $errors = array_values(array_filter((array) ($json['errors'] ?? []), 'is_string'));
    $first = rebuild_first_finding($json);
    if ($code === 2 && $first === '') {
        return $fail($errors !== [] ? 'the gate could not run: ' . $errors[0] : "the gate exited {$code} and named no failing check");
    }

    return ['ran' => true, 'code' => $code, 'count' => $count, 'first' => $first, 'why' => ''];
}

/** "<check>: <first finding>" of the first check with status error, or ''. */
function rebuild_first_finding(array $json): string
{
    foreach ((array) ($json['checks'] ?? []) as $name => $check) {
        if (!is_array($check) || ($check['status'] ?? '') !== 'error') {
            continue;
        }
        $f = $check['findings'][0] ?? null;
        $text = is_array($f) ? (string) json_encode($f, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : (is_scalar($f) ? (string) $f : '');

        return $name . ': ' . ($text !== '' ? $text : ((int) ($check['findingCount'] ?? 0)) . ' finding(s)');
    }

    return '';
}

/** Append one line to `<root>/.ai-dev/hooks.log`. */
function rebuild_log(string $root, string $line): void
{
    if (is_dir($root . '/.ai-dev')) {
        @file_put_contents($root . '/.ai-dev/hooks.log', date('Y-m-d H:i:s') . ' guard-rebuild.php ' . $line . "\n", FILE_APPEND);
    }
}

function rebuild_main(): never
{
    $payload = hook_payload();
    $cwd = hook_cwd($payload);
    $command = rebuild_command($payload);
    $found = $command === '' ? null : rebuild_find($command, $cwd);
    $root = $found === null ? null : rebuild_project_root($found['dir']);
    if ($found === null || $root === null) {
        exit(0);
    }
    $verb = $found['verb'];
    $gateScript = (string) getenv('AIDEV_HOOK_GATE_SCRIPT');
    foreach ([dirname(__DIR__) . '/skills/spryker-import-tools/scripts/validate.php', $root . '/.claude/skills/spryker-import-tools/scripts/validate.php', $root . '/.github/skills/spryker-import-tools/scripts/validate.php'] as $candidate) {
        if ($gateScript === '' && is_file($candidate)) {
            $gateScript = $candidate;
        }
    }
    $timeout = (int) (getenv('AIDEV_HOOK_GATE_TIMEOUT') ?: 45);
    $gate = rebuild_run_gate($root, $gateScript, max(1, $timeout));
    if (!$gate['ran']) {
        $note = "guard-rebuild: `{$verb}` allowed without the data gate — {$gate['why']}. Run `php <validate.php> gate` by hand.";
        rebuild_log($root, "allowed {$verb} — the gate did not run: {$gate['why']}");
        echo json_encode(['systemMessage' => $note], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
        exit(0);
    }
    if ($gate['code'] !== 2) {
        exit(0);
    }
    $reason = sprintf(
        "Blocked: `%s` does not run while `validate.php gate` has %d gating finding(s) (first: %s).\nRun `php %s gate`, fix the findings, then run `%s` again.",
        $verb,
        $gate['count'],
        mb_substr($gate['first'], 0, 200),
        $gateScript,
        trim(mb_substr($command, 0, 120))
    );
    rebuild_log($root, 'block — ' . $verb . ' — ' . mb_substr($gate['first'], 0, 120));
    $harness = hook_harness($payload);
    echo json_encode([
        'permissionDecision' => 'deny',
        'permissionDecisionReason' => $reason,
        'hookSpecificOutput' => [
            'hookEventName' => 'PreToolUse',
            'permissionDecision' => 'deny',
            'permissionDecisionReason' => $reason,
        ],
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
    $exit = REBUILD_BLOCK_EXIT[$harness] ?? 0;
    if ($exit !== 0) {
        fwrite(STDERR, $reason . "\n");
    }
    exit($exit);
}

if (isset($argv[0]) && realpath($argv[0]) === realpath(__FILE__)) {
    rebuild_main();
}

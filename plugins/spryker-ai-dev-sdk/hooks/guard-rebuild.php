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

/**
 * Programs whose remaining words are another command ("the rest of the words is a command").
 * Value: the options of the wrapper that take a value.
 */
const REBUILD_WRAPPERS = [
    'time' => [], 'nohup' => [], 'exec' => ['-a'], 'command' => [], 'builtin' => [], 'setsid' => [],
    'env' => ['-u', '-C', '-S', '--chdir', '--unset'], 'sudo' => ['-u', '-g', '-h', '-p', '-C', '-D', '-U', '-r', '-t'],
    'nice' => ['-n'], 'ionice' => ['-c', '-n', '-p'], 'stdbuf' => ['-i', '-o', '-e'],
    'timeout' => ['-s', '-k', '--signal', '--kill-after'],
    'xargs' => ['-I', '-i', '-n', '-L', '-l', '-P', '-d', '-E', '-e', '-s', '-a', '-J', '-R', '-S'],
    'watch' => ['-n', '-d', '--interval', '--differences'],
    'caffeinate' => ['-t', '-w'],
];

/** Wrappers that take one positional value before the command (the duration of `timeout`). */
const REBUILD_WRAPPER_POSITIONAL = ['timeout' => 1];

/** Shell keywords: the next word starts a simple command. */
const REBUILD_KEYWORDS = ['if', 'then', 'else', 'elif', 'do', 'while', 'until', '!', '{', '(', 'time', 'coproc', 'fi', 'done', 'esac'];

/** Shells: `-c <string>` is a command line, and a heredoc or here-string without `-c` is the script. */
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
 * @return list<array{words: list<string>, top: bool, stdin: string}> words with quotes removed; top = not inside
 *         `$(...)` or backticks; stdin = the heredoc bodies and here-strings of the command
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
    $stdin = '';
    $pipeFrom = null;
    $heredocs = [];
    $n = strlen($line);
    $finishWord = static function () use (&$word, &$words, &$redirect, &$stdin): void {
        if ($word !== null) {
            if ($redirect === 'here') {
                $stdin .= $word . "\n";
            } elseif ($redirect === false) {
                $words[] = $word;
            }
            $redirect = false;
        }
        $word = null;
    };
    $finishCommand = static function () use (&$words, &$commands, &$stdin, &$pipeFrom, $top, $finishWord): void {
        $finishWord();
        if ($words !== []) {
            $commands[] = ['words' => $words, 'top' => $top, 'stdin' => $stdin, 'pipeFrom' => $pipeFrom];
        }
        $words = [];
        $stdin = '';
        $pipeFrom = null;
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
        if ($c === '$' && ($line[$i + 1] ?? '') === "'") {
            // ANSI-C quoting: backslash escapes, `\'` does not end the word.
            $buf = '';
            for ($i += 2; $i < $n && $line[$i] !== "'"; $i++) {
                if ($line[$i] === '\\' && $i + 1 < $n) {
                    $i++;
                    $buf .= ['n' => "\n", 't' => "\t"][$line[$i]] ?? $line[$i];
                } else {
                    $buf .= $line[$i];
                }
            }
            $word = ($word ?? '') . $buf;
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
        if ($c === '<' && substr($line, $i, 3) === '<<<') {
            $finishWord();
            $i += 2;
            $redirect = 'here';
            continue;
        }
        if ($c === '<' && substr($line, $i, 2) === '<<') {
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
                $heredocs[] = [$delim, $strip, count($commands)];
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
            foreach ($heredocs as [$delim, $strip, $owner]) {
                $body = '';
                while ($i < $n) {
                    $end = strpos($line, "\n", $i + 1);
                    $end = $end === false ? $n : $end;
                    $row = substr($line, $i + 1, $end - $i - 1);
                    $i = $end;
                    if (($strip ? ltrim($row, "\t") : $row) === $delim) {
                        break;
                    }
                    $body .= $row . "\n";
                }
                if (isset($commands[$owner])) {
                    $commands[$owner]['stdin'] .= $body;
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
            if ($c === '|' && ($line[$i + 1] ?? '') !== '|' && ($line[$i - 1] ?? '') !== '|' && $commands !== []) {
                $pipeFrom = array_key_last($commands); // the next command reads this one's output
            }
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

/**
 * What one simple command runs: its own words after keywords, `VAR=value` words and wrappers, or a
 * command line to parse again (`bash -c`, a shell's heredoc, `eval`).
 *
 * @param list<string> $words
 * @return list<array{words?: list<string>, line?: string, chdir?: string, xargs?: bool}>
 */
function rebuild_unwrap(array $words, string $stdin = '', int $depth = 0): array
{
    $xargs = false;
    $chdir = null;
    $wrap = static function (array $items) use (&$xargs, &$chdir): array {
        foreach ($items as &$item) {
            if ($chdir !== null && !isset($item['chdir'])) {
                $item['chdir'] = $chdir;
            }
            if ($xargs) {
                $item['xargs'] = true;
            }
        }

        return $items;
    };
    for ($guard = 0; $guard < 12; $guard++) {
        while ($words !== [] && (in_array($words[0], REBUILD_KEYWORDS, true) || preg_match('/^[A-Za-z_][A-Za-z0-9_]*=/', $words[0]) === 1)) {
            $kw = array_shift($words);
            if ($kw === 'time') {
                while ($words !== [] && str_starts_with($words[0], '-')) {
                    array_shift($words);
                }
            }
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
                    $value = (string) array_shift($words);
                    if ($program === 'env' && in_array($opt, ['-C', '--chdir'], true)) {
                        $chdir = $value;
                    }
                } elseif ($program === 'env' && str_starts_with($opt, '--chdir=')) {
                    $chdir = substr($opt, 8);
                }
            }
            for ($k = REBUILD_WRAPPER_POSITIONAL[$program] ?? 0; $k > 0 && $words !== []; $k--) {
                array_shift($words);
            }
            $xargs = $xargs || $program === 'xargs';
            continue;
        }
        if ($program === 'find') {
            $out = [];
            for ($k = 1, $m = count($words); $k < $m; $k++) {
                if (in_array($words[$k], ['-exec', '-execdir', '-ok', '-okdir'], true)) {
                    $cmd = [];
                    for ($k++; $k < $m && !in_array($words[$k], [';', '+'], true); $k++) {
                        $cmd[] = $words[$k];
                    }
                    $out = array_merge($out, rebuild_unwrap(array_values(array_filter($cmd, static fn (string $w): bool => $w !== '{}')), '', $depth + 1));
                }
            }

            return $wrap($out);
        }
        if ($program === 'script') {
            array_shift($words);
            $rest = [];
            while ($words !== []) {
                $w = array_shift($words);
                if ($w === '-c' && $words !== []) {
                    return $wrap([['line' => (string) array_shift($words)]]);
                }
                if (in_array($w, ['-T', '-I', '-O', '-B', '-E', '-m'], true) && $words !== []) {
                    array_shift($words);
                    continue;
                }
                if (!str_starts_with($w, '-')) {
                    $rest = $words;
                    break;
                }
            }
            $words = $rest;
            continue;
        }
        if (in_array($program, REBUILD_SHELLS, true)) {
            for ($k = 1, $m = count($words); $k < $m; $k++) {
                if (preg_match('/^-[a-z]*c[a-z]*$/', $words[$k])) {
                    return $wrap(isset($words[$k + 1]) ? [['line' => $words[$k + 1]]] : []);
                }
                if (!str_starts_with($words[$k], '-') && $words[$k] !== '+o' && $words[$k] !== '-o') {
                    $words = array_slice($words, $k);
                    continue 2;
                }
            }

            return $wrap($stdin !== '' ? [['line' => $stdin]] : []); // `bash <<EOF`, `sh -s <<'EOF'`, `bash <<< "…"`
        }
        if ($program === 'eval') {
            return $wrap([['line' => implode(' ', array_slice($words, 1))]]);
        }

        return $wrap([['words' => $words]]);
    }

    return [];
}

/** Which of the four rebuild commands one simple command is, or null. @param list<string> $words */
function rebuild_simple_verb(array $words, int $depth = 0, bool $xargs = false): ?string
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
        if ($sub === '' && $xargs) {
            return 'docker/sdk <verb from the xargs input>';
        }
        $at = array_search($sub, $args, true);
        $rest = $at === false ? [] : array_slice($args, (int) $at + 1);
        if ($sub === 'console') {
            return rebuild_simple_verb(array_merge(['console'], $rest), $depth + 1, $xargs);
        }
        if ($sub === 'cli') {
            $items = count($rest) === 1 && preg_match('/\s/', $rest[0]) ? rebuild_items_of_line($rest[0], $depth) : rebuild_unwrap($rest, '', $depth + 1);
            foreach ($items as $k => $item) {
                if (isset($item['line'])) {
                    $items = array_merge($items, rebuild_items_of_line($item['line'], $depth + 1)); // `docker/sdk cli bash -c "…"`
                }
            }
            foreach ($items as $item) {
                if (isset($item['words']) && ($v = rebuild_simple_verb($item['words'], $depth + 1)) !== null) {
                    return $v;
                }
            }
        }

        return null;
    }
    if (basename($program) === 'php' && isset($args[0]) && basename($args[0]) === 'console') {
        return rebuild_simple_verb($args, $depth + 1, $xargs);
    }
    if (basename($program) === 'console' && ($program === 'console' || str_ends_with($program, 'bin/console'))) {
        foreach ($args as $a) {
            if (!str_starts_with($a, '-')) {
                return preg_match('/^data:import(?::|$)/', $a) === 1 ? 'console data:import' : null;
            }
        }

        return $xargs ? 'console <command from the xargs input>' : null;
    }

    return null;
}

/** All simple commands of a line, nested lines expanded (no folder tracking). @return list<array{words?: list<string>}> */
function rebuild_items_of_line(string $line, int $depth): array
{
    $out = [];
    foreach (rebuild_parse($line, true, $depth + 1) as $c) {
        foreach (rebuild_unwrap($c['words'], $c['stdin'], $depth + 1) as $item) {
            if (isset($item['line'])) {
                $out = array_merge($out, rebuild_items_of_line($item['line'], $depth + 1));
            } else {
                $out[] = $item;
            }
        }
    }

    return $out;
}

/**
 * The first rebuild command of the line and the folder to look for the project root from.
 *
 * @return array{verb: string, dir: string}|null
 */
function rebuild_find(string $command, string $cwd, int $depth = 0): ?array
{
    if ($depth > 6) {
        return null;
    }
    $dir = $cwd;
    $commands = rebuild_parse($command, true, $depth);
    foreach ($commands as $c) {
        $words = $c['words'];
        if ($c['stdin'] === '' && isset($c['pipeFrom'], $commands[$c['pipeFrom']])) {
            $c['stdin'] = rebuild_printed_text($commands[$c['pipeFrom']]);
        }
        if ($c['top'] && in_array($words[0] ?? '', ['cd', 'pushd'], true)) {
            $target = array_values(array_filter(array_slice($words, 1), static fn (string $w): bool => !str_starts_with($w, '-') || $w === '-'))[0] ?? '~';
            $dir = rebuild_cd($dir, $target);
            continue;
        }
        foreach (rebuild_unwrap($words, $c['stdin']) as $item) {
            $here = isset($item['chdir']) ? rebuild_cd($dir, $item['chdir']) : $dir;
            if (isset($item['line'])) {
                if (($hit = rebuild_find($item['line'], $here, $depth + 1)) !== null) {
                    return $hit;
                }
                continue;
            }
            if (($verb = rebuild_simple_verb($item['words'], 0, $item['xargs'] ?? false)) !== null) {
                return ['verb' => $verb, 'dir' => rebuild_program_dir($item['words'], $here) ?? $here];
            }
        }
    }

    return null;
}

/**
 * The text a pipeline stage prints, when the hook can read it: `echo`, `printf` and `cat` of a heredoc.
 * Any other producer (a file, `curl`, a script) gives '' and its output is not checked.
 *
 * @param array{words: list<string>, stdin: string} $producer
 */
function rebuild_printed_text(array $producer): string
{
    $words = $producer['words'];
    $program = basename($words[0] ?? '');
    $args = array_slice($words, 1);
    if ($program === 'echo') {
        while ($args !== [] && preg_match('/^-[neE]+$/', $args[0]) === 1) {
            array_shift($args);
        }

        return implode(' ', $args) . "\n";
    }
    if ($program === 'printf' && $args !== []) {
        return str_replace(['\\n', '\\t'], ["\n", "\t"], implode(' ', $args)) . "\n";
    }
    if ($program === 'cat' && $args === [] && $producer['stdin'] !== '') {
        return $producer['stdin'];
    }

    return '';
}

/** The project folder named by the program path (`/p/docker/sdk`, `../docker/sdk`, `/p/vendor/bin/console`), or null. @param list<string> $words */
function rebuild_program_dir(array $words, string $dir): ?string
{
    $program = $words[0];
    if (preg_match('~^(.*)/docker/sdk$~', $program, $m) === 1 && $m[1] !== '.') {
        $root = $m[1] === '' ? '/' : $m[1];
    } elseif (preg_match('~^(.*)/vendor/bin/console$~', $program, $m) === 1 && $m[1] !== '' && $m[1] !== '.') {
        $root = $m[1];
    } else {
        return null;
    }
    if (str_contains($root, '$')) {
        return null;
    }

    return rebuild_cd($dir, $root);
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

/** Append one line to `<root>/.ai-dev/hooks.log`. Writes nothing when `.ai-dev` or the log is a symlink. */
function rebuild_log(string $root, string $line): void
{
    if (is_dir($root . '/.ai-dev') && !is_link($root . '/.ai-dev') && !is_link($root . '/.ai-dev/hooks.log')) {
        @file_put_contents($root . '/.ai-dev/hooks.log', date('Y-m-d H:i:s') . ' guard-rebuild.php ' . $line . "\n", FILE_APPEND);
    }
}

/**
 * The `validate.php` to run, or ''. First next to the hook file: the plugin install
 * (`<plugin>/hooks/`) and the setup install (`<harness folder>/hooks/spryker-ai-dev-sdk/`).
 * Then the harness skills folders of $root. `AIDEV_HOOK_GATE_SCRIPT` is a test seam:
 * it counts only when `AIDEV_HOOK_TEST=1` is set too.
 */
function rebuild_gate_script(string $root): string
{
    if (getenv('AIDEV_HOOK_TEST') === '1' && (string) getenv('AIDEV_HOOK_GATE_SCRIPT') !== '') {
        return (string) getenv('AIDEV_HOOK_GATE_SCRIPT');
    }
    $rel = '/skills/spryker-import-tools/scripts/validate.php';
    foreach ([dirname(__DIR__) . $rel, dirname(__DIR__, 2) . $rel, $root . '/.claude' . $rel, $root . '/.github' . $rel] as $candidate) {
        if (is_file($candidate)) {
            return $candidate;
        }
    }

    return '';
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
    $gateScript = rebuild_gate_script($root);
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

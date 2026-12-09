<?php

declare(strict_types=1);

/**
 * PreToolUse — a shell command that rebuilds the stack or imports data (`docker/sdk reset`,
 * `docker/sdk clean-data`, `docker/sdk up`, `console data:import`) does not run while
 * `validate.php gate` has a gating finding. Active only in a project with `.ai-dev/gate-baseline.json`.
 */

require __DIR__ . '/lib.php';

/** The exit code each harness reads as "blocked". Claude Code wants 2; Copilot reads the JSON on exit 0. */
const REBUILD_BLOCK_EXIT = ['claude' => 2, 'copilot' => 0];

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

/** Which of the four rebuild commands this is, or null. Text inside quotes does not count, except the argument of `docker/sdk cli`. */
function rebuild_verb(string $command): ?string
{
    $bare = preg_replace('/"[^"]*"|\'[^\']*\'/s', '""', $command) ?? $command;
    if (preg_match('~(?:^|[\s;&|(])docker/sdk\s+(reset|clean-data|up)(?=\s|;|&|\||\)|$)~', $bare, $m) === 1) {
        return 'docker/sdk ' . $m[1];
    }
    if (preg_match('~(?:^|[\s;&|(])(?:docker/sdk\s+(?:cli\s+)?)?console\s+data:import(?=[\s:;&|)]|$)~', $bare) === 1
        || preg_match('~(?:^|[\s;&|(])docker/sdk\s+cli\s+["\'][^"\']*\bconsole\s+data:import\b~', $command) === 1) {
        return 'console data:import';
    }

    return null;
}

/** Run the gate. @return array{code:int, count:int, first:string}|null null when the gate could not run */
function rebuild_run_gate(string $cwd, string $gateScript): ?array
{
    if (!is_file($gateScript)) {
        return null;
    }
    $proc = @proc_open([PHP_BINARY, $gateScript, 'gate'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cwd);
    if (!is_resource($proc)) {
        return null;
    }
    stream_set_blocking($pipes[1], false);
    $out = '';
    $deadline = time() + 45;
    while (time() < $deadline) {
        $out .= (string) stream_get_contents($pipes[1]);
        $status = proc_get_status($proc);
        if (!$status['running']) {
            $out .= (string) stream_get_contents($pipes[1]);
            break;
        }
        usleep(100000);
    }
    $status = proc_get_status($proc);
    if ($status['running']) {
        proc_terminate($proc);
        proc_close($proc);

        return null;
    }
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = $status['exitcode'] >= 0 ? $status['exitcode'] : proc_close($proc);
    $json = json_decode($out, true);
    $first = is_array($json) ? (string) (($json['summary'][0] ?? '') ?: '') : '';

    return ['code' => $code, 'count' => is_array($json) ? (int) ($json['gatingCount'] ?? 0) : 0, 'first' => is_array($first) ? json_encode($first) : $first];
}

function rebuild_main(): never
{
    $payload = hook_payload();
    $cwd = hook_cwd($payload);
    $command = rebuild_command($payload);
    $verb = $command === '' ? null : rebuild_verb($command);
    if ($verb === null || !is_file($cwd . '/.ai-dev/gate-baseline.json')) {
        exit(0);
    }
    $gateScript = (string) getenv('AIDEV_HOOK_GATE_SCRIPT');
    foreach ([dirname(__DIR__) . '/skills/spryker-import-tools/scripts/validate.php', $cwd . '/.claude/skills/spryker-import-tools/scripts/validate.php', $cwd . '/.github/skills/spryker-import-tools/scripts/validate.php'] as $candidate) {
        if ($gateScript === '' && is_file($candidate)) {
            $gateScript = $candidate;
        }
    }
    $gate = rebuild_run_gate($cwd, $gateScript);
    if ($gate === null || $gate['code'] !== 2) {
        if ($gate === null && is_dir($cwd . '/.ai-dev')) {
            @file_put_contents($cwd . '/.ai-dev/hooks.log', date('Y-m-d H:i:s') . " guard-rebuild.php allowed {$verb} — the gate did not run\n", FILE_APPEND);
        }
        exit(0);
    }
    $reason = sprintf(
        "Blocked: `%s` does not run while `validate.php gate` has %d gating finding(s)%s.\nRun `php %s gate`, fix the findings, then run `%s` again.",
        $verb,
        $gate['count'],
        $gate['first'] !== '' ? ' (first: ' . mb_substr($gate['first'], 0, 160) . ')' : '',
        $gateScript,
        trim(mb_substr($command, 0, 120))
    );
    if (is_dir($cwd . '/.ai-dev')) {
        @file_put_contents($cwd . '/.ai-dev/hooks.log', date('Y-m-d H:i:s') . ' guard-rebuild.php block — ' . $verb . "\n", FILE_APPEND);
    }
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

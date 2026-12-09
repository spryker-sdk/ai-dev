<?php

declare(strict_types=1);

/** Zero-dependency test for hooks/guard-rebuild.php under both harnesses. Run: php tests/plugins/spryker-ai-dev-sdk/hooks/guard-rebuild.test.php */

const HOOKS_DIR = __DIR__ . '/../../../../plugins/spryker-ai-dev-sdk/hooks';

require HOOKS_DIR . '/guard-rebuild.php';

$failures = 0;
$count = 0;
function check(string $name, bool $ok): void
{
    global $failures, $count;
    $count++;
    echo ($ok ? '  ok   ' : '  FAIL ') . $name . "\n";
    if (!$ok) {
        $failures++;
    }
}

/** @return array{0:int, 1:string, 2:string} exit, stdout, stderr */
function run_rebuild(array $payload, string $gateScript): array
{
    $proc = proc_open([PHP_BINARY, HOOKS_DIR . '/guard-rebuild.php'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, ['PATH' => (string) getenv('PATH'), 'AIDEV_HOOK_GATE_SCRIPT' => $gateScript]);
    fwrite($pipes[0], json_encode($payload));
    fclose($pipes[0]);
    $out = (string) stream_get_contents($pipes[1]);
    $err = (string) stream_get_contents($pipes[2]);

    return [proc_close($proc), $out, $err];
}

$tmp = sys_get_temp_dir() . '/guard_rebuild_' . getmypid();
@mkdir($tmp . '/with/.ai-dev', 0777, true);
@mkdir($tmp . '/without', 0777, true);
file_put_contents($tmp . '/with/.ai-dev/gate-baseline.json', '{}');
// A replaced gate: exit code and output come from the files next to it.
file_put_contents($tmp . '/gate-fail.php', '<?php echo json_encode(["status"=>"error","gatingCount"=>2,"summary"=>["preflight: 2 url duplicates"]]); exit(2);');
file_put_contents($tmp . '/gate-ok.php', '<?php echo json_encode(["status"=>"ok","gatingCount"=>0,"summary"=>[]]); exit(0);');
file_put_contents($tmp . '/gate-warn.php', '<?php echo json_encode(["status"=>"warning","gatingCount"=>0]); exit(1);');
file_put_contents($tmp . '/gate-crash.php', '<?php exit(255);');

$claude = static fn (string $cmd, string $cwd, string $tool = 'Bash'): array => ['session_id' => 's', 'hook_event_name' => 'PreToolUse', 'cwd' => $cwd, 'tool_name' => $tool, 'tool_input' => ['command' => $cmd]];
$copilot = static fn (string $cmd, string $cwd): array => ['sessionId' => 's', 'cwd' => $cwd, 'toolName' => 'bash', 'toolArgs' => json_encode(['command' => $cmd])];
$with = $tmp . '/with';

// the four verbs, matched
foreach (['docker/sdk reset' => 'docker/sdk reset', 'docker/sdk clean-data' => 'docker/sdk clean-data', 'docker/sdk up -t' => 'docker/sdk up', 'docker/sdk console data:import -c x.yml' => 'console data:import', 'docker/sdk cli console data:import:cms-block' => 'console data:import', 'docker/sdk cli "console data:import"' => 'console data:import', 'script -q .ai-dev/reset.log docker/sdk reset' => 'docker/sdk reset', 'cd x && docker/sdk up' => 'docker/sdk up'] as $cmd => $verb) {
    check("verb: `{$cmd}` is {$verb}", rebuild_verb_for_test($cmd) === $verb);
}
function rebuild_verb_for_test(string $cmd): ?string
{
    return rebuild_verb($cmd);
}
// the rest never match
foreach (['docker/sdk update', 'docker/sdk cli', 'docker/sdk console cache:clear', 'docker/sdk console queue:worker:start', 'git commit -m "docker/sdk up"', "echo 'docker/sdk reset'", 'grep -rn "console data:import" docs', 'docker/sdk cli "vendor/bin/codecept run"', 'docker/sdk up-assets', 'ls'] as $cmd) {
    check("verb: `{$cmd}` is none", rebuild_verb_for_test($cmd) === null);
}

// Claude Code
[$exit, $out, $err] = run_rebuild($claude('docker/sdk reset', $with), $tmp . '/gate-fail.php');
$json = json_decode($out, true);
check('claude: gating finding → exit 2, reason on stderr', $exit === 2 && str_contains($err, 'Blocked: `docker/sdk reset`') && str_contains($err, '2 gating finding'));
check('claude: the reason names the first finding and the command to run in place', str_contains($err, 'preflight: 2 url duplicates') && str_contains($err, 'gate-fail.php gate') && ($json['hookSpecificOutput']['permissionDecision'] ?? '') === 'deny');
[$exit] = run_rebuild($claude('docker/sdk console data:import', $with), $tmp . '/gate-fail.php');
check('claude: data:import is blocked too', $exit === 2);
[$exit, $out] = run_rebuild($claude('docker/sdk up', $with), $tmp . '/gate-ok.php');
check('claude: a clean gate → exit 0, no output', $exit === 0 && $out === '');
[$exit] = run_rebuild($claude('docker/sdk up', $with), $tmp . '/gate-warn.php');
check('claude: a warning-only gate (exit 1) → allowed', $exit === 0);
[$exit] = run_rebuild($claude('docker/sdk up', $with), $tmp . '/gate-crash.php');
check('claude: a gate that crashes → allowed', $exit === 0);
[$exit] = run_rebuild($claude('docker/sdk up', $with), $tmp . '/no-such-gate.php');
check('claude: no gate script → allowed, the log records it', $exit === 0 && str_contains((string) file_get_contents($with . '/.ai-dev/hooks.log'), 'the gate did not run'));
[$exit, $out] = run_rebuild($claude('docker/sdk up', $tmp . '/without'), $tmp . '/gate-fail.php');
check('no gate baseline in the project → no opinion', $exit === 0 && $out === '');
[$exit, $out] = run_rebuild($claude('docker/sdk console cache:clear', $with), $tmp . '/gate-fail.php');
check('a command that is not one of the four → never blocked', $exit === 0 && $out === '');
[$exit] = run_rebuild($claude('docker/sdk reset', $with, 'Read'), $tmp . '/gate-fail.php');
check('a tool that is not a shell tool → never blocked', $exit === 0);
[$exit] = run_rebuild([], $tmp . '/gate-fail.php');
check('empty payload → exit 0', $exit === 0);

// Copilot
[$exit, $out, $err] = run_rebuild($copilot('docker/sdk clean-data', $with), $tmp . '/gate-fail.php');
$json = json_decode($out, true);
check('copilot: gating finding → exit 0 with permissionDecision deny and the reason', $exit === 0 && ($json['permissionDecision'] ?? '') === 'deny' && str_contains((string) ($json['permissionDecisionReason'] ?? ''), 'docker/sdk clean-data') && $err === '');
[$exit, $out] = run_rebuild($copilot('docker/sdk clean-data', $with), $tmp . '/gate-ok.php');
check('copilot: a clean gate → no output', $exit === 0 && $out === '');
[$exit, $out] = run_rebuild($copilot('docker/sdk clean-data', $tmp . '/without'), $tmp . '/gate-fail.php');
check('copilot: no baseline → no opinion', $exit === 0 && $out === '');

// the registration, both harnesses
$claudeHooks = json_decode((string) file_get_contents(HOOKS_DIR . '/hooks.json'), true);
$copilotHooks = json_decode((string) file_get_contents(HOOKS_DIR . '/../hooks.json'), true);
check('hooks/hooks.json registers PreToolUse on Bash', ($claudeHooks['hooks']['PreToolUse'][0]['matcher'] ?? '') === 'Bash' && str_contains($claudeHooks['hooks']['PreToolUse'][0]['hooks'][0]['command'], 'guard-rebuild.php'));
check('hooks.json registers preToolUse', str_contains($copilotHooks['hooks']['preToolUse'][0]['bash'] ?? '', 'guard-rebuild.php'));

$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
foreach ($it as $e) {
    $e->isDir() ? @rmdir($e->getPathname()) : @unlink($e->getPathname());
}
@rmdir($tmp);
echo "\n{$count} checks, {$failures} failed\n";
exit($failures === 0 ? 0 : 1);

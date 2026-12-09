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
function run_rebuild(array $payload, string $gateScript, array $env = []): array
{
    $proc = proc_open([PHP_BINARY, HOOKS_DIR . '/guard-rebuild.php'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env + ['PATH' => (string) getenv('PATH'), 'AIDEV_HOOK_GATE_SCRIPT' => $gateScript]);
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
file_put_contents($tmp . '/gate-fail.php', '<?php echo json_encode(["status"=>"error","gatingCount"=>2,"summary"=>["paths: ok","duplicate-keys: 2 finding(s)"],"checks"=>["paths"=>["status"=>"ok","findings"=>[]],"duplicate-keys"=>["status"=>"error","findingCount"=>2,"findings"=>[["file"=>"glossary.csv","key"=>"cart.remove.items.success"]]]],"errors"=>[]]); exit(2);');
file_put_contents($tmp . '/gate-nomanifest.php', '<?php echo json_encode(["status"=>"error","gatingCount"=>1,"summary"=>["paths: ok"],"checks"=>["paths"=>["status"=>"ok","findings"=>[]]],"errors"=>["gate: no manifest given and none found"]]); exit(2);');
file_put_contents($tmp . '/gate-nojson.php', '<?php echo "Fatal error"; exit(2);');
file_put_contents($tmp . '/gate-arr.php', '<?php echo json_encode(["status"=>"error","gatingCount"=>1,"summary"=>[["check"=>"dup"]],"checks"=>["dup"=>["status"=>"error","findings"=>["a b"]]]]); exit(2);');
file_put_contents($tmp . '/gate-stderr.php', '<?php fwrite(STDERR, str_repeat("warning line\\n", 20000)); echo json_encode(["status"=>"error","gatingCount"=>1,"checks"=>["preflight"=>["status"=>"error","findings"=>[["group"=>"x"]]]]]); exit(2);');
file_put_contents($tmp . '/gate-hang.php', '<?php sleep(30);');
@mkdir($tmp . '/with/src/Pyz', 0777, true);
file_put_contents($tmp . '/gate-ok.php', '<?php echo json_encode(["status"=>"ok","gatingCount"=>0,"summary"=>[]]); exit(0);');
file_put_contents($tmp . '/gate-warn.php', '<?php echo json_encode(["status"=>"warning","gatingCount"=>0]); exit(1);');
file_put_contents($tmp . '/gate-crash.php', '<?php exit(255);');

$claude = static fn (string $cmd, string $cwd, string $tool = 'Bash'): array => ['session_id' => 's', 'hook_event_name' => 'PreToolUse', 'cwd' => $cwd, 'tool_name' => $tool, 'tool_input' => ['command' => $cmd]];
$copilot = static fn (string $cmd, string $cwd): array => ['sessionId' => 's', 'cwd' => $cwd, 'toolName' => 'bash', 'toolArgs' => json_encode(['command' => $cmd])];
$with = $tmp . '/with';

// Blocked forms: each line is one command and the verb it runs.
$blocked = [
    'docker/sdk reset' => 'docker/sdk reset',
    'docker/sdk clean-data' => 'docker/sdk clean-data',
    'docker/sdk up -t' => 'docker/sdk up',
    './docker/sdk up' => 'docker/sdk up',
    './docker/sdk reset' => 'docker/sdk reset',
    '/Users/me/project/docker/sdk up' => 'docker/sdk up',
    '"docker/sdk" up' => 'docker/sdk up',
    "'./docker/sdk' reset" => 'docker/sdk reset',
    'bash -c "docker/sdk up"' => 'docker/sdk up',
    "sh -c 'docker/sdk reset'" => 'docker/sdk reset',
    'bash -lc "cd x && docker/sdk up"' => 'docker/sdk up',
    '`docker/sdk up`' => 'docker/sdk up',
    'echo $(docker/sdk up)' => 'docker/sdk up',
    'echo "$(docker/sdk reset)"' => 'docker/sdk reset',
    "docker/sdk \\\n  up" => 'docker/sdk up',
    'FOO=1 docker/sdk up' => 'docker/sdk up',
    'SPRYKER_REGION=EU docker/sdk up' => 'docker/sdk up',
    'cd x && docker/sdk up' => 'docker/sdk up',
    'script -q .ai-dev/boot.log docker/sdk up -t' => 'docker/sdk up',
    'script -q -c "docker/sdk up" .ai-dev/boot.log' => 'docker/sdk up',
    "docker/sdk   up\t-t" => 'docker/sdk up',
    'git status; docker/sdk up' => 'docker/sdk up',
    'true || docker/sdk up' => 'docker/sdk up',
    '(docker/sdk up)' => 'docker/sdk up',
    '{ docker/sdk up; }' => 'docker/sdk up',
    'nohup docker/sdk up &' => 'docker/sdk up',
    'timeout 3600 docker/sdk up' => 'docker/sdk up',
    'time docker/sdk up' => 'docker/sdk up',
    'env A=1 docker/sdk up' => 'docker/sdk up',
    'sudo -u root docker/sdk up' => 'docker/sdk up',
    'docker/sdk up 2>&1 | tee .ai-dev/up.log' => 'docker/sdk up',
    "git status\ndocker/sdk up" => 'docker/sdk up',
    "cat > x.sh <<EOF\nhello\nEOF\ndocker/sdk up" => 'docker/sdk up',
    'docker/sdk console data:import -c x.yml' => 'console data:import',
    'docker/sdk cli console data:import:cms-block' => 'console data:import',
    'docker/sdk cli vendor/bin/console data:import' => 'console data:import',
    'docker/sdk cli php vendor/bin/console data:import' => 'console data:import',
    'vendor/bin/console data:import' => 'console data:import',
    'php vendor/bin/console data:import -c x.yml' => 'console data:import',
    'docker/sdk cli "console data:import"' => 'console data:import',
    'docker/sdk cli "vendor/bin/console data:import -c x.yml"' => 'console data:import',
    "docker/sdk cli 'console data:import'" => 'console data:import',
    'docker/sdk cli -c "vendor/bin/console data:import"' => null,
    'script -q .ai-dev/reset.log docker/sdk reset' => 'docker/sdk reset',
];
foreach ($blocked as $cmd => $verb) {
    check('verb: `' . addcslashes($cmd, "\n\t") . '` is ' . ($verb ?? 'none'), rebuild_verb($cmd) === $verb);
}
// Normal commands: never blocked.
$normal = [
    'php validate.php gate # before docker/sdk up',
    "cat > .ai-dev/run.sh <<EOF2\ndocker/sdk up\nEOF2",
    "cat > .ai-dev/run.sh <<'EOF'\ndocker/sdk reset\nEOF",
    "cat <<-EOF\n\tdocker/sdk up\n\tEOF",
    'echo docker/sdk up >> .ai-dev/notes.md',
    'echo "it\'s" && echo docker/sdk up',
    'docker/sdk console data:import --help',
    'docker/sdk cli console data:import -h',
    'docker/sdk up --help',
    'man console data:import',
    'docker/sdk console cache:empty-all',
    'docker/sdk logs',
    'git status',
    'echo "docker/sdk up"',
    "echo 'docker/sdk reset'",
    'git commit -m "docker/sdk up"',
    'git commit -m "run docker/sdk up later"',
    'grep -rn "console data:import" docs',
    'docker/sdk up-assets',
    'docker/sdk update',
    'docker/sdk console data:export',
    'docker/sdk console queue:worker:start',
    'docker/sdk reset-something',
    'docker/sdk cli',
    'docker/sdk cli "vendor/bin/codecept run"',
    'ls docs/docker/sdk up.md',
    'cat docker/sdk',
    'printf "%s\n" docker/sdk up',
    '# docker/sdk up',
    'ls',
    '',
];
foreach ($normal as $cmd) {
    check('verb: `' . addcslashes($cmd, "\n\t") . '` is none', rebuild_verb($cmd) === null);
}

// Claude Code
[$exit, $out, $err] = run_rebuild($claude('docker/sdk reset', $with), $tmp . '/gate-fail.php');
$json = json_decode($out, true);
check('claude: gating finding → exit 2, reason on stderr', $exit === 2 && str_contains($err, 'Blocked: `docker/sdk reset`') && str_contains($err, '2 gating finding'));
check('claude: the reason names the failing check and its first finding, not the first summary line', str_contains($err, 'first: duplicate-keys: {"file":"glossary.csv"') && !str_contains($err, 'paths: ok') && str_contains($err, 'gate-fail.php gate') && ($json['hookSpecificOutput']['permissionDecision'] ?? '') === 'deny');
[$exit] = run_rebuild($claude('docker/sdk console data:import', $with), $tmp . '/gate-fail.php');
check('claude: data:import is blocked too', $exit === 2);
[$exit, $out] = run_rebuild($claude('docker/sdk up', $with), $tmp . '/gate-ok.php');
check('claude: a clean gate → exit 0, no output', $exit === 0 && $out === '');
[$exit] = run_rebuild($claude('docker/sdk up', $with), $tmp . '/gate-warn.php');
check('claude: a warning-only gate (exit 1) → allowed', $exit === 0);
[$exit, $out] = run_rebuild($claude('docker/sdk up', $with), $tmp . '/gate-crash.php');
check('claude: a gate that crashes → allowed, and the hook says so', $exit === 0 && str_contains($out, 'systemMessage') && str_contains($out, 'without the data gate'));
[$exit, $out] = run_rebuild($claude('docker/sdk up', $with), $tmp . '/gate-nomanifest.php');
check('claude: a gate with an error and no failing check (no manifest) → allowed, the error is named', $exit === 0 && str_contains($out, 'no manifest given'));
[$exit, $out] = run_rebuild($claude('docker/sdk up', $with), $tmp . '/gate-nojson.php');
check('claude: a gate that exits 2 without JSON → allowed, said', $exit === 0 && str_contains($out, 'without a JSON report'));
[$exit, $out, $err] = run_rebuild($claude('docker/sdk up', $with), $tmp . '/gate-arr.php');
check('claude: a non-string summary line → no PHP warning', $exit === 2 && !str_contains($err . $out, 'Warning') && str_contains($err, 'first: dup: a b'));
$t0 = microtime(true);
[$exit, $out, $err] = run_rebuild($claude('docker/sdk up', $with), $tmp . '/gate-stderr.php');
check('claude: a gate that writes 240 KB to stderr is read to the end, not taken as a hang', $exit === 2 && microtime(true) - $t0 < 10 && str_contains($err, 'preflight'));
$t0 = microtime(true);
[$exit, $out] = run_rebuild($claude('docker/sdk up', $with), $tmp . '/gate-hang.php', ['AIDEV_HOOK_GATE_TIMEOUT' => '2']);
check('claude: a gate that hangs → allowed after the timeout, said', $exit === 0 && microtime(true) - $t0 < 10 && str_contains($out, 'did not finish'));
[$exit] = run_rebuild($claude('docker/sdk up', $with . '/src/Pyz'), $tmp . '/gate-fail.php');
check('claude: a shell in a subfolder of the project → the root is found above it, blocked', $exit === 2);
[$exit] = run_rebuild($claude('cd .. && docker/sdk up', $with . '/src'), $tmp . '/gate-fail.php');
check('claude: `cd .. &&` from a subfolder → blocked', $exit === 2);
[$exit] = run_rebuild($claude('cd ' . $with . ' && docker/sdk reset', $tmp . '/without'), $tmp . '/gate-fail.php');
check('claude: `cd <abs project> &&` from outside → blocked', $exit === 2);
[$exit] = run_rebuild($claude('cd ' . $tmp . '/without && docker/sdk reset', $with), $tmp . '/gate-fail.php');
check('claude: `cd <folder without baseline> &&` → no opinion', $exit === 0);
[$exit] = run_rebuild($claude('echo docker/sdk up >> .ai-dev/notes.md', $with), $tmp . '/gate-fail.php');
check('claude: an echo of the command → not blocked', $exit === 0);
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
$example = json_decode((string) file_get_contents(HOOKS_DIR . '/settings.example.json'), true);
check('settings.example.json registers PreToolUse on Bash for a setup install', str_contains($example['hooks']['PreToolUse'][0]['hooks'][0]['command'] ?? '', 'guard-rebuild.php'));
$install = (string) file_get_contents(HOOKS_DIR . '/../skills/ai-dev-setup/references/artifact-stop-guard.md');
$readme = (string) file_get_contents(HOOKS_DIR . '/README.md');
check('the setup install text and hooks/README.md copy the same files', str_contains($install, '`hooks/guard-rebuild.php`') && str_contains($install, '`hooks/guard-stop.php`') && str_contains($readme, '`guard-stop.php`, `guard-rebuild.php` and `lib.php`') && str_contains($install, '`PreToolUse`'));

$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
foreach ($it as $e) {
    $e->isDir() ? @rmdir($e->getPathname()) : @unlink($e->getPathname());
}
@rmdir($tmp);
echo "\n{$count} checks, {$failures} failed\n";
exit($failures === 0 ? 0 : 1);

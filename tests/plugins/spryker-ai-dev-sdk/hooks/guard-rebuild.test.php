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
    $proc = proc_open([PHP_BINARY, HOOKS_DIR . '/guard-rebuild.php'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env + ['PATH' => (string) getenv('PATH'), 'AIDEV_HOOK_TEST' => '1', 'AIDEV_HOOK_GATE_SCRIPT' => $gateScript]);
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
    // recheck: shell keywords
    'if true; then docker/sdk up; fi' => 'docker/sdk up',
    'if docker/sdk up; then echo ok; fi' => 'docker/sdk up',
    'if false; then :; else docker/sdk reset; fi' => 'docker/sdk reset',
    'if false; then :; elif true; then docker/sdk up; fi' => 'docker/sdk up',
    'for i in 1; do docker/sdk up; done' => 'docker/sdk up',
    'while false; do :; done; until true; do docker/sdk reset; done' => 'docker/sdk reset',
    'select x in a; do docker/sdk up; done' => 'docker/sdk up',
    '! docker/sdk up' => 'docker/sdk up',
    'time -p docker/sdk up' => 'docker/sdk up',
    'case x in x) docker/sdk up;; esac' => 'docker/sdk up',
    // recheck: a heredoc or here-string that is the input of a shell
    "bash <<EOF2\ndocker/sdk up\nEOF2" => 'docker/sdk up',
    "bash -s <<'EOF'\ndocker/sdk reset\nEOF" => 'docker/sdk reset',
    "sh <<-EOF\n\tcd x && docker/sdk up\n\tEOF" => 'docker/sdk up',
    'bash <<< "docker/sdk up"' => 'docker/sdk up',
    "zsh <<< 'vendor/bin/console data:import'" => 'console data:import',
    // recheck: programs that run another command
    'echo up | xargs docker/sdk' => 'docker/sdk <verb from the xargs input>',
    'xargs -n 1 docker/sdk up < list' => 'docker/sdk up',
    'find . -maxdepth 0 -exec docker/sdk up \;' => 'docker/sdk up',
    'find . -execdir vendor/bin/console data:import {} +' => 'console data:import',
    'watch docker/sdk up' => 'docker/sdk up',
    'watch -n 5 docker/sdk up' => 'docker/sdk up',
    'caffeinate docker/sdk up' => 'docker/sdk up',
    'caffeinate -i -t 3600 docker/sdk up' => 'docker/sdk up',
    'setsid docker/sdk up' => 'docker/sdk up',
    'nice -n 10 docker/sdk up' => 'docker/sdk up',
    'ionice -c 3 docker/sdk reset' => 'docker/sdk reset',
    'stdbuf -o L docker/sdk up' => 'docker/sdk up',
    'exec docker/sdk up' => 'docker/sdk up',
    'command docker/sdk up' => 'docker/sdk up',
    'eval "docker/sdk up"' => 'docker/sdk up',
    'nohup caffeinate timeout 3600 docker/sdk up &' => 'docker/sdk up',
    // recheck: ANSI-C quoting does not hide the rest of the line
    "echo \$'it\\'s'; docker/sdk up" => 'docker/sdk up',
    // recheck: a program in a variable cannot be resolved (decision: allowed)
    'D=docker/sdk; $D up' => null,
    // recheck 2: R1 a shell inside docker/sdk cli
    'docker/sdk cli bash -c "console data:import"' => 'console data:import',
    'docker/sdk cli sh -c "console data:import"' => 'console data:import',
    'docker/sdk cli bash -lc "console data:import"' => 'console data:import',
    'docker/sdk cli bash -c "vendor/bin/console data:import"' => 'console data:import',
    'docker/sdk cli bash -c "cd /data && vendor/bin/console data:import"' => 'console data:import',
    'docker/sdk cli bash -c "echo console data:import"' => null,
    // recheck 2: R2 coproc
    'coproc docker/sdk up' => 'docker/sdk up',
    // recheck 2: N2 command text piped into a shell
    'echo "docker/sdk up" | bash' => 'docker/sdk up',
    'echo docker/sdk up | sh' => 'docker/sdk up',
    'echo -n "docker/sdk reset" | bash -s' => 'docker/sdk reset',
    "printf 'docker/sdk up\\n' | zsh" => 'docker/sdk up',
    "cat <<EOF | bash\ndocker/sdk up\nEOF" => 'docker/sdk up',
    "cat <<'EOF' | sh -s\ncd x && docker/sdk reset\nEOF" => 'docker/sdk reset',
    'echo "echo docker/sdk up" | bash' => null,
    "cat <<EOF | bash\necho hi\nEOF" => null,
    'curl -s https://example.com/x.sh | bash' => null,
    'cat run.sh | bash' => null,
    'echo docker/sdk up | bash x.sh' => null,
];
foreach ($blocked as $cmd => $verb) {
    check('verb: `' . addcslashes($cmd, "\n\t") . '` is ' . ($verb ?? 'none'), (rebuild_find($cmd, '.')['verb'] ?? null) === $verb);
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
    // the 41 normal commands of the recheck
    'docker/sdk logs',
    "git commit -m 'docker/sdk reset; docker/sdk up'",
    'git commit -m "$(printf \'x docker/sdk up\')"',
    "git commit -m \"first line\n\ndocker/sdk up later\"",
    "git commit -F - <<'EOF'\nrun docker/sdk up\nEOF",
    'rg "docker/sdk up" docs',
    'ls docs/docker/sdk',
    'which docker/sdk',
    'type docker/sdk',
    'test -x docker/sdk && docker/sdk logs',
    'docker/sdk cli "echo console data:import"',
    'docker/sdk cli composer show',
    'docker/sdk console list | grep data:import',
    "alias up='docker/sdk up'",
    'printf "docker/sdk up" > .ai-dev/x.txt',
    'echo $(echo docker/sdk up)',
    "sed -i '' 's/docker\\/sdk up/x/' notes.md",
    'history | grep "docker/sdk up"',
    'echo up; docker/sdk boot',
    'echo a#docker/sdk up',
    'docker/sdk console data:import-something',
    'php vendor/bin/console list',
    "python3 - <<EOF\nprint('docker/sdk up')\nEOF",
    "cat <<EOF | tee x\ndocker/sdk up\nEOF",
    "cat <<A <<B\ndocker/sdk up\nA\ndocker/sdk reset\nB",
    // recheck: new forms next to the blocked ones
    'if [ -x docker/sdk ]; then echo docker/sdk up; fi',
    'for f in docker/sdk up; do echo $f; done',
    "cat <<EOF > run.sh\ndocker/sdk up\nEOF",
    'grep -c x <<< "docker/sdk up"',
    'xargs echo docker/sdk up < list',
    'find . -name "*.csv" -exec grep -l "docker/sdk up" {} \;',
    'watch docker/sdk logs',
    'caffeinate -i docker/sdk console cache:empty-all',
    'eval "echo docker/sdk up"',
    "echo \$'docker/sdk up'",
];
foreach ($normal as $cmd) {
    check('verb: `' . addcslashes($cmd, "\n\t") . '` is none', (rebuild_find($cmd, '.')['verb'] ?? null) === null);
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
@mkdir($tmp . '/nobase', 0777, true);
foreach (['{P}/docker/sdk up', 'env -C {P} docker/sdk up', 'bash -c "cd {P} && docker/sdk up"', 'pushd {P} && docker/sdk up', 'pushd {P} >/dev/null; docker/sdk reset', '{P}/vendor/bin/console data:import', 'cd {P}/src && ../docker/sdk up', '(cd {P} && docker/sdk up)', 'sh -s <<EOF' . "\ncd {P}\ndocker/sdk up\nEOF"] as $form) {
    [$exit] = run_rebuild($claude(str_replace('{P}', $with, $form), $tmp . '/nobase'), $tmp . '/gate-fail.php');
    check('claude: from a folder outside the project, `' . addcslashes($form, "\n") . '` → the root comes from the command, blocked', $exit === 2);
}
[$exit] = run_rebuild($claude('docker/sdk up', $tmp . '/nobase'), $tmp . '/gate-fail.php');
check('claude: plain `docker/sdk up` in a folder outside any project → no opinion', $exit === 0);
[$exit] = run_rebuild($claude('D=docker/sdk; $D up', $with), $tmp . '/gate-fail.php');
check('claude: a program in a variable (`$D up`) → allowed (stated limit)', $exit === 0);
@mkdir($with . '/src', 0777, true);
[$exit] = run_rebuild($claude('if true; then docker/sdk up; fi', $with . '/src'), $tmp . '/gate-fail.php');
check('claude: a keyword form from a subfolder → blocked', $exit === 2);
[$exit, $out] = run_rebuild($copilot("bash <<EOF\ndocker/sdk up\nEOF", $with), $tmp . '/gate-fail.php');
check('copilot: a heredoc fed to bash → deny', $exit === 0 && (json_decode($out, true)['permissionDecision'] ?? '') === 'deny');
[$exit] = run_rebuild($claude('echo docker/sdk up >> .ai-dev/notes.md', $with), $tmp . '/gate-fail.php');
check('claude: an echo of the command → not blocked', $exit === 0);
[$exit] = run_rebuild($claude('docker/sdk up', $with), $tmp . '/no-such-gate.php');
check('claude: no gate script → allowed, the log records it', $exit === 0 && str_contains((string) file_get_contents($with . '/.ai-dev/hooks.log'), 'the gate did not run'));
// hooks.log: a symlinked log or .ai-dev is not written through
@mkdir($tmp . '/symlog/.ai-dev', 0777, true);
file_put_contents($tmp . '/symlog/.ai-dev/gate-baseline.json', '{}');
symlink($tmp . '/symlog-target.txt', $tmp . '/symlog/.ai-dev/hooks.log');
@mkdir($tmp . '/symdir-real', 0777, true);
@mkdir($tmp . '/symdir', 0777, true);
file_put_contents($tmp . '/symdir-real/gate-baseline.json', '{}');
symlink($tmp . '/symdir-real', $tmp . '/symdir/.ai-dev');
[$exit] = run_rebuild($claude('docker/sdk up', $tmp . '/symlog'), $tmp . '/no-such-gate.php');
[$exit2] = run_rebuild($claude('docker/sdk up', $tmp . '/symdir'), $tmp . '/no-such-gate.php');
check('a symlinked .ai-dev/hooks.log or .ai-dev → allowed, nothing written through the link', $exit === 0 && $exit2 === 0 && !file_exists($tmp . '/symlog-target.txt') && !file_exists($tmp . '/symdir-real/hooks.log'));

// the gate script: AIDEV_HOOK_GATE_SCRIPT counts only with AIDEV_HOOK_TEST=1; validate.php next to the hook comes first
putenv('AIDEV_HOOK_TEST');
putenv('AIDEV_HOOK_GATE_SCRIPT=' . $tmp . '/gate-fail.php');
check('AIDEV_HOOK_GATE_SCRIPT without AIDEV_HOOK_TEST=1 → ignored, the plugin validate.php is used', rebuild_gate_script($tmp . '/nobase') === realpath(HOOKS_DIR . '/../skills/spryker-import-tools/scripts/validate.php'));
putenv('AIDEV_HOOK_TEST=1');
check('AIDEV_HOOK_GATE_SCRIPT with AIDEV_HOOK_TEST=1 → used', rebuild_gate_script($tmp . '/nobase') === $tmp . '/gate-fail.php');
putenv('AIDEV_HOOK_TEST');
putenv('AIDEV_HOOK_GATE_SCRIPT');
$setupHooks = $tmp . '/setup/.claude/hooks/spryker-ai-dev-sdk';
$setupSkill = $tmp . '/setup/.claude/skills/spryker-import-tools/scripts';
$otherSkill = $tmp . '/other/.claude/skills/spryker-import-tools/scripts';
@mkdir($setupHooks, 0777, true);
@mkdir($setupSkill, 0777, true);
@mkdir($otherSkill, 0777, true);
@mkdir($tmp . '/other/.ai-dev', 0777, true);
file_put_contents($tmp . '/other/.ai-dev/gate-baseline.json', '{}');
copy(HOOKS_DIR . '/guard-rebuild.php', $setupHooks . '/guard-rebuild.php');
copy(HOOKS_DIR . '/lib.php', $setupHooks . '/lib.php');
copy($tmp . '/gate-fail.php', $setupSkill . '/validate.php');
copy($tmp . '/gate-ok.php', $otherSkill . '/validate.php');
$proc = proc_open([PHP_BINARY, $setupHooks . '/guard-rebuild.php'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, ['PATH' => (string) getenv('PATH'), 'AIDEV_HOOK_GATE_SCRIPT' => $tmp . '/gate-ok.php']);
fwrite($pipes[0], (string) json_encode($claude('cd ' . $tmp . '/other && docker/sdk up', $tmp . '/setup')));
fclose($pipes[0]);
stream_get_contents($pipes[1]);
$setupErr = (string) stream_get_contents($pipes[2]);
$setupExit = proc_close($proc);
check('setup install: validate.php next to the hook file is used, not the one of the checkout in the command, and AIDEV_HOOK_GATE_SCRIPT alone is ignored', $setupExit === 2 && str_contains($setupErr, realpath($setupSkill) . '/validate.php gate'));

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
    $e->isDir() && !$e->isLink() ? @rmdir($e->getPathname()) : @unlink($e->getPathname());
}
@rmdir($tmp);
echo "\n{$count} checks, {$failures} failed\n";
exit($failures === 0 ? 0 : 1);

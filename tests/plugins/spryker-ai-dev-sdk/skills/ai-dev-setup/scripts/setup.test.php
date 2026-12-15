<?php

declare(strict_types=1);

/** The scripts under test, in the plugin folder. */
const SCRIPT_DIR = __DIR__ . '/../../../../../../plugins/spryker-ai-dev-sdk/skills/ai-dev-setup/scripts';

/** Zero-dependency tests for setup.php: a fixture project per case, every host probe replaced by a JSON file. No Docker, no network, no real project. Run: php tests/plugins/spryker-ai-dev-sdk/skills/ai-dev-setup/scripts/setup.test.php */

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

const FIXTURES = __DIR__ . '/fixtures/setup';
const PROVIDER = 'src/Pyz/Zed/Console/ConsoleDependencyProvider.php';

function copy_tree(string $from, string $to): void
{
    @mkdir($to, 0777, true);
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($from, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
    foreach ($it as $item) {
        $target = $to . '/' . substr($item->getPathname(), strlen($from) + 1);
        $item->isDir() ? @mkdir($target, 0777, true) : copy($item->getPathname(), $target);
    }
}

/** A fresh fixture project named "project" (the MCP server name), in its own folder. */
function project(string $case): string
{
    global $tmp;
    $dir = $tmp . '/' . $case . '/project';
    copy_tree(FIXTURES . '/project', $dir);
    copy(FIXTURES . '/composer.lock.json', $dir . '/composer.lock');
    @mkdir($dir . '/vendor/spryker-sdk/ai-dev/data/agents', 0777, true);
    copy(FIXTURES . '/AGENTS.example.md', $dir . '/vendor/spryker-sdk/ai-dev/data/agents/AGENTS.example.md');

    return $dir;
}

/** A machine where every probe answers well: composer 2, docker/sdk up, the console lists both commands. */
function probes(string $root, array $override = []): array
{
    $base = [
        'commands' => [
            'composer-version' => ['out' => "Composer version 2.9.5 2026-01-29 11:40:53\n"],
            'sdk-help' => ['out' => "Usage: docker/sdk <command>\n"],
            'claude-mcp-list' => ['out' => str_replace('__ROOT__', $root, (string) file_get_contents(FIXTURES . '/host/claude-mcp-list.txt'))],
            'sdk-console' => ['out' => "Available commands:\n ai-dev\n  ai-dev:mcp-server   Starts the MCP server\n  ai-dev:setup        Sets up AI tools\n cache\n  cache:empty-all\n"],
            'composer-outdated' => ['out' => '{"name": "spryker-sdk/ai-dev", "versions": ["0.6.6"], "latest": "0.7.0"}'],
            'git-check-ignore' => ['exit' => 1, 'out' => ''],
        ],
        'env' => ['HOME' => '/home/dev'],
        'paths' => [],
    ];

    return array_replace_recursive($base, $override);
}

/**
 * @return array{0: int, 1: string} exit code, combined output
 */
function run(string $project, array $args, ?array $probes = null): array
{
    $file = dirname($project) . '/probes.json';
    file_put_contents($file, json_encode($probes ?? probes($project)));
    $env = ['PATH' => (string) getenv('PATH'), 'AIDEV_HOOK_TEST' => '1', 'SPRYKER_AI_DEV_SETUP_PROBES' => $file];
    $process = proc_open(array_merge([PHP_BINARY, SCRIPT_DIR . '/setup.php'], $args), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $project, $env);
    $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return [proc_close($process), (string) $output];
}

/** JSON with a two-space indent and a final newline: the form setup.php writes, so it may add to the file. */
function pretty(array $data): string
{
    $json = (string) json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

    return (string) preg_replace_callback('/^( +)/m', static fn (array $m): string => str_repeat(' ', intdiv(strlen($m[1]), 2)), $json) . "\n";
}

function line_count(string $output): int
{
    return count(array_filter(explode("\n", $output), static fn (string $l): bool => $l !== ''));
}

$tmp = sys_get_temp_dir() . '/ai_dev_setup_' . getmypid();
@mkdir($tmp, 0777, true);
$tmp = (string) realpath($tmp);

// --- the script resolves its own path and needs no harness variable for it ---
$source = (string) file_get_contents(SCRIPT_DIR . '/setup.php');
check('no plugin-root or skill-dir variable in the script', !str_contains($source, 'CLAUDE_PLUGIN_ROOT') && !str_contains($source, 'CLAUDE_SKILL_DIR'));
preg_match_all("/as_probe\\('([a-z-]+)', \\[([^\\]]+)\\]/", $source, $calls, PREG_SET_ORDER);
$known = ['claude mcp list', 'composer --version', 'composer outdated', '$sdk help', 'docker/sdk cli console', 'git check-ignore'];
$unexpected = [];
foreach ($calls as $call) {
    $command = str_replace(["'", ', ', '$root . \'/docker/sdk\'', '$root . /docker/sdk', 'AS_PACKAGE'], ['', ' ', 'docker/sdk', 'docker/sdk', 'pkg'], $call[2]);
    $ok = false;
    foreach ($known as $prefix) {
        $ok = $ok || str_starts_with($command, $prefix);
    }
    if (!$ok) {
        $unexpected[] = $command;
    }
}
check('every host probe is a reading command (no mcp add, no require): ' . implode('; ', $unexpected), $unexpected === [] && count($calls) === 6);
check('the script never runs an mcp add command', preg_match("/\\['(claude|copilot)', 'mcp', 'add'/", $source) === 0);

// --- the probe seam counts only with AIDEV_HOOK_TEST=1 (as_fixture() in a child process; no probe runs) ---
file_put_contents($tmp . '/seam-probes.json', json_encode(['env' => ['HOME' => '/seam']]));
$seam = static function (array $env) use ($tmp): string {
    $process = proc_open([PHP_BINARY, '-r', 'require $argv[1]; echo json_encode(as_fixture());', SCRIPT_DIR . '/setup.php'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $tmp, ['PATH' => (string) getenv('PATH'), 'SPRYKER_AI_DEV_SETUP_PROBES' => $tmp . '/seam-probes.json'] + $env);
    $output = (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($process);

    return $output;
};
check('SPRYKER_AI_DEV_SETUP_PROBES without AIDEV_HOOK_TEST=1: ignored', $seam([]) === 'null');
check('SPRYKER_AI_DEV_SETUP_PROBES with AIDEV_HOOK_TEST=1: used', $seam(['AIDEV_HOOK_TEST' => '1']) === '{"env":{"HOME":"\/seam"}}');

// --- usage ---
$p = project('usage');
[$exit, $out] = run($p, ['--help']);
check('--help exits 0 and names every mode', $exit === 0 && str_contains($out, 'detect') && str_contains($out, 'instructions') && str_contains($out, 'Exit codes'));
[$exit] = run($p, ['nonsense']);
check('unknown mode exits 2', $exit === 2);
[$exit] = run($p, ['mcp']);
check('mcp without --harness exits 2', $exit === 2);
$noRoot = $tmp . '/no-root';
@mkdir($noRoot);
[$exit] = run($noRoot, ['detect']);
check('no composer.json in the working folder exits 2', $exit === 2);

// --- detect: harness ---
$p = project('detect-claude');
[$exit, $out] = run($p, ['detect'], probes($p, ['env' => ['CLAUDECODE' => '1', 'COPILOT_HOME' => '/home/dev/.copilot']]));
check('CLAUDECODE wins over COPILOT_HOME', str_contains($out, 'harness: claude') && str_contains($out, 'CLAUDECODE set'));
check('detect asks to confirm the harness', str_contains($out, 'Confirm it with the person'));
$p = project('detect-copilot-dir');
[$exit, $out] = run($p, ['detect'], probes($p, ['env' => ['TERM_PROGRAM' => 'vscode'], 'paths' => ['~/.copilot' => '']]));
check('~/.copilot wins over TERM_PROGRAM=vscode', str_contains($out, 'harness: copilot') && str_contains($out, '~/.copilot exists'));
$p = project('detect-vscode');
[$exit, $out] = run($p, ['detect'], probes($p, ['env' => ['TERM_PROGRAM' => 'vscode']]));
check('TERM_PROGRAM=vscode alone gives vscode', str_contains($out, 'harness: vscode'));
$p = project('detect-none');
[$exit, $out] = run($p, ['detect']);
check('no signal: harness unknown, exit 1, the four choices named', $exit === 1 && str_contains($out, 'harness: unknown') && str_contains($out, 'VS Code Copilot'));
[$exit, $out] = run($p, ['detect', '--harness', 'copilot']);
check('--harness takes the confirmed value', str_contains($out, 'harness: copilot') && str_contains($out, 'given with --harness'));

// --- detect: requirements, preflight, state ---
$p = project('detect-state');
[$exit, $out] = run($p, ['detect'], probes($p, ['env' => ['CLAUDECODE' => '1']]));
check('requirements ok: composer 2 and docker/sdk', str_contains($out, 'composer 2.9.5 ok; docker/sdk ok'));
check('preflight names the provider', str_contains($out, 'Spryker project; ConsoleDependencyProvider: ' . PROVIDER));
check('package version from composer.lock', str_contains($out, 'spryker-sdk/ai-dev 0.6.6 (composer.lock)'));
check('mixed state: package and MCP, no instructions file, no rules', str_contains($out, 'state: mixed') && str_contains($out, 'CLAUDE.md absent'));
check('the user-level entry is found by the project folder name', str_contains($out, 'user level: project (connected)'));
check('detect output stays within the line limit', line_count($out) <= 12);
check('no query value of another MCP entry reaches the detail file', !str_contains((string) file_get_contents($p . '/.ai-dev/ai-dev-setup/detect.md'), 'SECRET_QUERY_VALUE'));
mkdir($p . '/.claude/rules', 0777, true);
file_put_contents($p . '/.claude/rules/facade.md', "# Facade\n");
copy(FIXTURES . '/AGENTS.example.md', $p . '/CLAUDE.md');
[$exit, $out] = run($p, ['detect'], probes($p, ['env' => ['CLAUDECODE' => '1']]));
check('fully set up: package, instructions, rules, MCP; exit 0', $exit === 0 && str_contains($out, 'state: fully set up') && str_contains($out, 'rules: 1 file(s) in .claude/rules'));
$p = project('detect-utf8-status');
[$exit, $out] = run($p, ['detect'], probes($p, ['env' => ['CLAUDECODE' => '1'], 'commands' => ['claude-mcp-list' => ['out' => "project: {$p}/docker/sdk console ai-dev:mcp-server -q - ✅ Connected\n"]]]));
check('a status with byte 0x85 inside a character (✅) keeps its line whole', str_contains($out, 'user level: project (connected)'));
$p = project('detect-missing');
unlink($p . '/docker/sdk');
[$exit, $out] = run($p, ['detect'], probes($p, ['env' => ['CLAUDECODE' => '1'], 'commands' => ['composer-version' => ['exit' => 127, 'out' => '']]]));
check('no composer and no docker/sdk: both named, exit 1', $exit === 1 && str_contains($out, 'composer: not on PATH') && str_contains($out, 'docker/sdk: absent'));
$p = project('detect-sdk-down');
[$exit, $out] = run($p, ['detect'], probes($p, ['env' => ['CLAUDECODE' => '1'], 'commands' => ['sdk-help' => ['exit' => 1, 'out' => 'Cannot connect to the Docker daemon']]]));
check('docker/sdk present but help fails: not up, exit 1', $exit === 1 && str_contains($out, 'the environment is not up'));

// --- install: package ---
$p = project('install-package');
[$exit, $out] = run($p, ['install']);
check('installed package: version and require-dev', str_contains($out, 'spryker-sdk/ai-dev 0.6.6 installed (require-dev)'));
check('no transfers yet: transfer:generate named', str_contains($out, 'transfer:generate'));
[$exit, $out] = run($p, ['install', '--outdated']);
check('--outdated reads the latest version and asks before an update', str_contains($out, 'latest: 0.7.0') && str_contains($out, 'composer update spryker-sdk/ai-dev'));
$composer = json_decode((string) file_get_contents($p . '/composer.json'), true);
unset($composer['require-dev']['spryker-sdk/ai-dev']);
file_put_contents($p . '/composer.json', json_encode($composer, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
[$exit, $out] = run($p, ['install']);
check('in the lock but not in composer.json: ask about require-dev', str_contains($out, 'Ask whether to add it to require-dev'));
$p = project('install-absent');
file_put_contents($p . '/composer.lock', '{"packages": [], "packages-dev": []}');
[$exit, $out] = run($p, ['install']);
check('not installed: both require commands printed, exit 1', $exit === 1 && str_contains($out, 'composer require spryker-sdk/ai-dev --dev --ignore-platform-reqs') && str_contains($out, 'docker/sdk cli composer require spryker-sdk/ai-dev --dev'));

// --- install: console wiring ---
$p = project('install-wire');
mkdir($p . '/src/Generated/Shared/Transfer', 0777, true);
touch($p . '/src/Generated/Shared/Transfer/AiDevGitHubPromptTransfer.php');
$before = (string) file_get_contents($p . '/' . PROVIDER);
[$exit, $out] = run($p, ['install']);
check('unwired provider: both consoles listed, nothing written, exit 1', $exit === 1 && str_contains($out, 'lacks McpServerConsole (import, registration), AiToolSetupConsole (import, registration)') && file_get_contents($p . '/' . PROVIDER) === $before);
[$exit, $out] = run($p, ['install', '--wire']);
$after = (string) file_get_contents($p . '/' . PROVIDER);
check('--wire adds 4 lines and reports the file', str_contains($out, 'wired in ' . PROVIDER . ': 4 line(s) added'));
check('--wire keeps the use block sorted (SprykerSdk before SprykerShop)', strpos($after, 'use SprykerSdk\\Zed\\AiDev\\Communication\\Console\\AiToolSetupConsole;') < strpos($after, 'use SprykerSdk\\Zed\\AiDev\\Communication\\Console\\McpServerConsole;') && strpos($after, 'McpServerConsole;') < strpos($after, 'use SprykerShop\\'));
check('--wire puts class_exists guards before the return', preg_match('/if \(class_exists\(McpServerConsole::class\)\) \{\n            \$commands\[\] = new McpServerConsole\(\);\n        \}\n\n        if \(class_exists\(AiToolSetupConsole::class\)\) \{\n            \$commands\[\] = new AiToolSetupConsole\(\);\n        \}\n\n        return \$commands;/', $after) === 1);
check('the wired file parses', (static function (string $code): bool {
    try {
        PhpToken::tokenize($code, TOKEN_PARSE);

        return true;
    } catch (ParseError) {
        return false;
    }
})($after));
check('--wire never adds GeneratePromptsConsole', !str_contains($after, 'GeneratePrompts'));
[$exit, $out] = run($p, ['install', '--wire']);
check('a second --wire changes nothing and exits 0', $exit === 0 && file_get_contents($p . '/' . PROVIDER) === $after && str_contains($out, 'nothing to add'));

$p = project('install-partial');
$partial = str_replace("use Spryker\\Zed\\Kernel\\Container;\n", "use Spryker\\Zed\\Kernel\\Container;\nuse SprykerSdk\\Zed\\AiDev\\Communication\\Console\\McpServerConsole;\n", (string) file_get_contents($p . '/' . PROVIDER));
file_put_contents($p . '/' . PROVIDER, $partial);
[$exit, $out] = run($p, ['install', '--wire']);
$after = (string) file_get_contents($p . '/' . PROVIDER);
check('partial wiring: only the missing pieces are added (3 lines)', str_contains($out, '3 line(s) added') && substr_count($after, 'Console\\McpServerConsole;') === 1);

$p = project('install-generate-prompts');
copy(FIXTURES . '/variants/WiredWithGeneratePrompts.php', $p . '/' . PROVIDER);
$before = (string) file_get_contents($p . '/' . PROVIDER);
[$exit, $out] = run($p, ['install', '--wire']);
check('removed consoles are reported, never removed', $exit === 1 && str_contains($out, 'GeneratePromptsConsole is wired') && str_contains($out, 'GenerateSkillsConsole is wired') && !str_contains($out, 'GenerateAgentsFileConsole is wired') && file_get_contents($p . '/' . PROVIDER) === $before);

$p = project('install-override-parent');
mkdir($p . '/src/Acme/Zed/Console', 0777, true);
copy(FIXTURES . '/variants/AcmeCallsParent.php', $p . '/src/Acme/Zed/Console/ConsoleDependencyProvider.php');
[$exit, $out] = run($p, ['install', '--wire']);
check('override that calls parent: wire Pyz, the leaf named', str_contains($out, 'wired in ' . PROVIDER) && str_contains($out, 'leaf src/Acme/Zed/Console/ConsoleDependencyProvider.php'));
check('the override file is not edited', file_get_contents($p . '/src/Acme/Zed/Console/ConsoleDependencyProvider.php') === file_get_contents(FIXTURES . '/variants/AcmeCallsParent.php'));

$p = project('install-override-no-parent');
mkdir($p . '/src/Acme/Zed/Console', 0777, true);
copy(FIXTURES . '/variants/AcmeNoParent.php', $p . '/src/Acme/Zed/Console/ConsoleDependencyProvider.php');
$before = (string) file_get_contents($p . '/' . PROVIDER);
[$exit, $out] = run($p, ['install', '--wire']);
check('override without the parent call: no target, ask, nothing written', $exit === 1 && str_contains($out, 'does not call parent::getConsoleCommands()') && file_get_contents($p . '/' . PROVIDER) === $before);
[$exit, $out] = run($p, ['install', '--wire', '--file', 'src/Acme/Zed/Console/ConsoleDependencyProvider.php']);
check('--file wires the leaf the person chose', str_contains($out, 'wired in src/Acme/Zed/Console/ConsoleDependencyProvider.php') && str_contains((string) file_get_contents($p . '/src/Acme/Zed/Console/ConsoleDependencyProvider.php'), '$commands[] = new McpServerConsole();'));
$literal = str_replace("        \$commands = [];\n\n        return \$commands;", '        return [];', (string) file_get_contents(FIXTURES . '/variants/AcmeNoParent.php'));
file_put_contents($p . '/src/Acme/Zed/Console/ConsoleDependencyProvider.php', $literal);
[$exit, $out] = run($p, ['install', '--wire', '--file', 'src/Acme/Zed/Console/ConsoleDependencyProvider.php']);
check('--file: a method that returns a literal is refused, nothing written', $exit === 1 && str_contains($out, 'does not end with "return $<list>;"') && file_get_contents($p . '/src/Acme/Zed/Console/ConsoleDependencyProvider.php') === $literal);

$p = project('install-early-return');
$early = str_replace(
    "        return \$commands;\n    }\n}",
    "        if (\$this->getConfig()->isDevelopmentConsoleCommandsEnabled() === false) {\n            return \$commands;\n        }\n\n        return array_merge(\$commands, []);\n    }\n}",
    (string) file_get_contents($p . '/' . PROVIDER),
);
file_put_contents($p . '/' . PROVIDER, $early);
[$exit, $out] = run($p, ['install', '--wire']);
check('an early return inside an if is not the method end: refused, the file named, nothing written', $exit === 1 && str_contains($out, PROVIDER . ' — getConsoleCommands() does not end with') && file_get_contents($p . '/' . PROVIDER) === $early);

$p = project('install-brace-in-string');
$braces = str_replace(
    ["        ];\n\n", "        return \$commands;\n    }\n}"],
    ["        ];\n        \$note = 'a { in a string';\n\n", "        return \$commands;\n    }\n\n    protected function getPlugins(): array\n    {\n        \$plugins = [];\n\n        return \$plugins;\n    }\n}"],
    (string) file_get_contents($p . '/' . PROVIDER),
);
file_put_contents($p . '/' . PROVIDER, $braces);
[$exit, $out] = run($p, ['install', '--wire']);
$after = (string) file_get_contents($p . '/' . PROVIDER);
check('a { in a string: the registration lands before the return of getConsoleCommands()', str_contains($after, "            \$commands[] = new AiToolSetupConsole();\n        }\n\n        return \$commands;") && !str_contains($after, '$plugins[] = new'));

$imports = "use Spryker\\Zed\\Kernel\\Container;\nuse SprykerSdk\\Zed\\AiDev\\Communication\\Console\\AiToolSetupConsole;\nuse SprykerSdk\\Zed\\AiDev\\Communication\\Console\\McpServerConsole;\n";
$p = project('install-comment');
$commented = str_replace(
    ["use Spryker\\Zed\\Kernel\\Container;\n", "        return \$commands;\n    }\n}"],
    [$imports, "        // \$commands[] = new McpServerConsole();\n        /* \$commands[] = new AiToolSetupConsole(); */\n\n        return \$commands;\n    }\n}"],
    (string) file_get_contents($p . '/' . PROVIDER),
);
file_put_contents($p . '/' . PROVIDER, $commented);
[$exit, $out] = run($p, ['install']);
check('a registration in a comment is not wired: both registrations named, exit 1', $exit === 1 && str_contains($out, 'lacks McpServerConsole (registration), AiToolSetupConsole (registration)'));
[$exit, $out] = run($p, ['install', '--wire']);
$after = (string) file_get_contents($p . '/' . PROVIDER);
check('a registration in a comment: --wire adds the two registrations, no import, the comments kept', str_contains($out, '2 line(s) added') && substr_count($after, 'Console\\McpServerConsole;') === 1 && str_contains($after, "            \$commands[] = new McpServerConsole();\n        }") && str_contains($after, '// $commands[] = new McpServerConsole();'));

$p = project('install-alias');
mkdir($p . '/src/Generated/Shared/Transfer', 0777, true);
touch($p . '/src/Generated/Shared/Transfer/AiDevGitHubPromptTransfer.php');
$aliased = str_replace(
    ["use Spryker\\Zed\\Kernel\\Container;\n", "        return \$commands;\n    }\n}"],
    ["use Spryker\\Zed\\Kernel\\Container;\nuse SprykerSdk\\Zed\\AiDev\\Communication\\Console\\AiToolSetupConsole as AiSetup;\nuse SprykerSdk\\Zed\\AiDev\\Communication\\Console\\McpServerConsole as Mcp;\n", "        \$commands[] = new Mcp();\n\n        return \$commands;\n    }\n}"],
    (string) file_get_contents($p . '/' . PROVIDER),
);
file_put_contents($p . '/' . PROVIDER, $aliased);
[$exit, $out] = run($p, ['install', '--wire']);
$after = (string) file_get_contents($p . '/' . PROVIDER);
check('an import with an alias is seen: only the AiSetup registration is added, under the alias', str_contains($out, '1 line(s) added') && substr_count($after, 'McpServerConsole') === 1 && substr_count($after, 'AiToolSetupConsole') === 1 && str_contains($after, "        if (class_exists(AiSetup::class)) {\n            \$commands[] = new AiSetup();\n        }"));
[$exit, $out] = run($p, ['install', '--wire']);
check('an import with an alias: a second --wire changes nothing and exits 0', $exit === 0 && file_get_contents($p . '/' . PROVIDER) === $after && str_contains($out, 'nothing to add'));

$p = project('install-crlf');
mkdir($p . '/src/Generated/Shared/Transfer', 0777, true);
touch($p . '/src/Generated/Shared/Transfer/AiDevGitHubPromptTransfer.php');
$crlf = str_replace("\n", "\r\n", (string) file_get_contents($p . '/' . PROVIDER));
file_put_contents($p . '/' . PROVIDER, $crlf);
[$exit, $out] = run($p, ['install', '--wire']);
$after = (string) file_get_contents($p . '/' . PROVIDER);
check('CRLF line ends: --wire adds 4 lines, every line ends with CRLF', str_contains($out, '4 line(s) added') && preg_match('/(?<!\r)\n/', $after) === 0 && str_contains($after, "use SprykerSdk\\Zed\\AiDev\\Communication\\Console\\McpServerConsole;\r\n"));
check('CRLF line ends: the guard has the 4-space indent of the method body', str_contains($after, "\r\n        if (class_exists(McpServerConsole::class)) {\r\n            \$commands[] = new McpServerConsole();\r\n        }\r\n\r\n"));
[$exit, $out] = run($p, ['install', '--wire']);
check('CRLF line ends: a second --wire changes nothing and exits 0', $exit === 0 && file_get_contents($p . '/' . PROVIDER) === $after);

$p = project('install-name-taken');
mkdir($p . '/src/Generated/Shared/Transfer', 0777, true);
touch($p . '/src/Generated/Shared/Transfer/AiDevGitHubPromptTransfer.php');
file_put_contents($p . '/' . PROVIDER, str_replace("use Spryker\\Zed\\Kernel\\Container;\n", "use Pyz\\Zed\\Mcp\\Communication\\Console\\McpServerConsole;\nuse Spryker\\Zed\\Kernel\\Container;\n", (string) file_get_contents($p . '/' . PROVIDER)));
[$exit, $out] = run($p, ['install', '--wire']);
$after = (string) file_get_contents($p . '/' . PROVIDER);
exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($p . '/' . PROVIDER) . ' 2>&1', $lint, $lintExit);
check('a short name taken by another import: no second import, the full class name registered, php -l passes', str_contains($out, '3 line(s) added') && !str_contains($after, 'use SprykerSdk\\Zed\\AiDev\\Communication\\Console\\McpServerConsole;') && str_contains($after, '$commands[] = new \\SprykerSdk\\Zed\\AiDev\\Communication\\Console\\McpServerConsole();') && $lintExit === 0);
[$exit, $out] = run($p, ['install', '--wire']);
check('a short name taken by another import: a second --wire changes nothing and exits 0', $exit === 0 && file_get_contents($p . '/' . PROVIDER) === $after && str_contains($out, 'nothing to add'));

// --- mcp ---
$p = project('mcp-claude');
[$exit, $out] = run($p, ['mcp', '--harness', 'claude']);
check('connected entry: nothing to add', str_contains($out, 'user level: project connected — registered and reachable'));
check('stale entry for this project under another name is flagged', str_contains($out, 'stale: user-level entry spryker-project') && str_contains($out, 'claude mcp remove spryker-project'));
check('an entry of another project is not flagged', !str_contains($out, 'other-shop'));
check('mcp output stays within the line limit', line_count($out) <= 12);
$p = project('mcp-failing');
$failingList = probes($p, ['commands' => ['claude-mcp-list' => ['out' => "project: {$p}/docker/sdk console ai-dev:mcp-server -q - ✘ Failed to connect\n"]]]);
[$exit, $out] = run($p, ['mcp', '--harness', 'claude'], $failingList);
check('a failing user-level entry: exit 1, no re-registration now', $exit === 1 && str_contains($out, 'user level: project failing — do not re-register now'));
[$exit, $out] = run($p, ['mcp', '--harness', 'claude', '--write', 'project'], $failingList);
check('a failing user-level entry: --write project writes the file and exits 1', $exit === 1 && str_contains($out, '.mcp.json: added project'));
$p = project('mcp-other-name');
file_put_contents($p . '/.mcp.json', pretty(['mcpServers' => ['old-name' => ['type' => 'stdio', 'command' => 'docker/sdk', 'args' => ['console', 'ai-dev:mcp-server', '-q']]]]));
[$exit, $out] = run($p, ['mcp', '--harness', 'copilot', '--write', 'project']);
check('another name for this server: --write project adds the entry, asks about the old one, exits 1', $exit === 1 && str_contains($out, '.mcp.json: added project') && str_contains($out, '.mcp.json: old-name — another name for this server'));
$p = project('mcp-ignored');
[$exit, $out] = run($p, ['mcp', '--harness', 'copilot']);
check('the plan names the git-ignore state of .mcp.json', str_contains($out, ".mcp.json: not git-ignored — the file lands in the team's diff"));
[$exit, $out] = run($p, ['mcp', '--harness', 'copilot', '--write', 'project'], probes($p, ['commands' => ['git-check-ignore' => ['exit' => 0, 'out' => '']]]));
check('a git-ignored .mcp.json: the write says so, exit 0, .gitignore not touched', $exit === 0 && str_contains($out, '.mcp.json: git-ignored — the entry stays on this machine') && !file_exists($p . '/.gitignore'));
$p = project('mcp-copilot');
[$exit, $out] = run($p, ['mcp', '--harness', 'copilot'], probes($p, ['paths' => ['copilot-mcp-config' => str_replace('__ROOT__', $p, (string) file_get_contents(FIXTURES . '/host/copilot-mcp-config.json'))]]));
check('copilot: entry from the user config, -q missing is flagged', str_contains($out, 'user level: project configured') && str_contains($out, 'the entry has no -q'));
check('copilot: no secret of the config reaches output or detail', !str_contains($out, 'ghp_FIXTURE_SECRET') && !str_contains((string) file_get_contents($p . '/.ai-dev/ai-dev-setup/mcp.md'), 'ghp_FIXTURE_SECRET'));
$p = project('mcp-absent');
[$exit, $out] = run($p, ['mcp', '--harness', 'copilot']);
check('no entry: the exact copilot mcp add command, never run', $exit === 1 && str_contains($out, 'run: copilot mcp add project -- ' . $p . '/docker/sdk console ai-dev:mcp-server -q'));
[$exit, $out] = run($p, ['mcp', '--harness', 'copilot', '--write', 'project']);
$mcp = json_decode((string) file_get_contents($p . '/.mcp.json'), true);
check('--write project: .mcp.json with mcpServers, docker/sdk and -q', $exit === 0 && ($mcp['mcpServers']['project']['command'] ?? '') === 'docker/sdk' && ($mcp['mcpServers']['project']['args'] ?? []) === ['console', 'ai-dev:mcp-server', '-q']);
check('--write project: two-space JSON', str_contains((string) file_get_contents($p . '/.mcp.json'), "\n  \"mcpServers\": {"));
@mkdir($p . '/.vscode');
file_put_contents($p . '/.vscode/mcp.json', pretty(['servers' => ['playwright' => ['type' => 'stdio', 'command' => 'npx', 'args' => ['@playwright/mcp']]]]));
[$exit, $out] = run($p, ['mcp', '--harness', 'vscode', '--write', 'vscode', '--absolute']);
$vs = json_decode((string) file_get_contents($p . '/.vscode/mcp.json'), true);
check('--write vscode: servers key, other entries kept, absolute command', isset($vs['servers']['playwright']) && ($vs['servers']['project']['command'] ?? '') === $p . '/docker/sdk');
$mcpBefore = (string) file_get_contents($p . '/.mcp.json');
[$exit, $out] = run($p, ['mcp', '--harness', 'copilot', '--write', 'project', '--absolute']);
check('a different entry under the same name is refused', $exit === 1 && str_contains($out, 'exists with another definition') && file_get_contents($p . '/.mcp.json') === $mcpBefore);
[$exit, $out] = run($p, ['mcp', '--harness', 'claude', '--name', 'spryker-ai-dev', '--write', 'project']);
check('a second name for the same server in .mcp.json is flagged', str_contains($out, '.mcp.json: project — another name for this server'));
[$exit] = run($p, ['mcp', '--harness', 'claude', '--write', 'somewhere']);
check('--write with an unknown target exits 2', $exit === 2);
$p = project('mcp-foreign-format');
$foreign = "{\n    \"mcpServers\": {\n        \"other\": {\"command\": \"npx\", \"args\": [\"x\"], \"timeout\": 1.0}\n    }\n}\n";
file_put_contents($p . '/.mcp.json', $foreign);
[$exit, $out] = run($p, ['mcp', '--harness', 'claude', '--write', 'project']);
check('a file that a rewrite would change: nothing written, the entry printed for a hand edit', $exit === 1 && file_get_contents($p . '/.mcp.json') === $foreign && str_contains($out, 'by hand') && str_contains($out, '"project": {"type":"stdio","command":"docker/sdk","args":["console","ai-dev:mcp-server","-q"]}'));

// --- write targets stay inside the project ---
$p = project('outside-file');
copy($p . '/' . PROVIDER, dirname($p) . '/outside.php');
$outsideBefore = (string) file_get_contents(dirname($p) . '/outside.php');
[$exit, $out] = run($p, ['install', '--wire', '--file', '../outside.php']);
check('--file outside the project: exit 2, the file is not changed', $exit === 2 && str_contains($out, 'not inside the project') && file_get_contents(dirname($p) . '/outside.php') === $outsideBefore);
symlink(dirname($p) . '/outside.php', $p . '/src/link.php');
[$exit, $out] = run($p, ['install', '--wire', '--file', 'src/link.php']);
check('--file that is a symlink to a file outside: exit 2, the file is not changed', $exit === 2 && file_get_contents(dirname($p) . '/outside.php') === $outsideBefore);
[$exit, $out] = run($p, ['install', '--wire', '--file', dirname($p) . '/outside.php']);
check('--file as an absolute path outside: exit 2', $exit === 2 && file_get_contents(dirname($p) . '/outside.php') === $outsideBefore);

// --- no secret of another MCP server reaches a detail file ---
$p = project('mcp-secrets');
file_put_contents($p . '/.mcp.json', pretty(['mcpServers' => [
    'other' => ['command' => 'npx', 'args' => ['x', '--api-key', 'ARG_SECRET_1'], 'env' => ['TOKEN' => 'ENV_SECRET_1']],
    'remote' => ['type' => 'http', 'url' => 'https://mcp.example.com/sse?key=QUERY_SECRET_1', 'headers' => ['Authorization' => 'Bearer HEADER_SECRET_1']],
]]));
@mkdir($p . '/.vscode');
file_put_contents($p . '/.vscode/mcp.json', pretty(['servers' => ['other' => ['command' => 'npx', 'args' => ['y'], 'env' => ['API_KEY' => 'ENV_SECRET_2']]]]));
$secrets = ['ARG_SECRET_1', 'ENV_SECRET_1', 'QUERY_SECRET_1', 'HEADER_SECRET_1', 'ENV_SECRET_2'];
$leaks = static function (string $text) use ($secrets): array {
    return array_values(array_filter($secrets, static fn (string $s): bool => str_contains($text, $s)));
};
[$exit, $out] = run($p, ['mcp', '--harness', 'claude', '--write', 'project']);
$mcp = json_decode((string) file_get_contents($p . '/.mcp.json'), true);
check('--write project keeps the other servers whole and adds the entry', ($mcp['mcpServers']['other']['env']['TOKEN'] ?? '') === 'ENV_SECRET_1' && isset($mcp['mcpServers']['project']));
check('--write project: no secret of another server in output or mcp.md: ' . implode(', ', $leaks($out . (string) file_get_contents($p . '/.ai-dev/ai-dev-setup/mcp.md'))), $leaks($out . (string) file_get_contents($p . '/.ai-dev/ai-dev-setup/mcp.md')) === []);
[$exit, $out] = run($p, ['mcp', '--harness', 'vscode', '--write', 'vscode']);
check('--write vscode: no secret of another server in output or mcp.md', $leaks($out . (string) file_get_contents($p . '/.ai-dev/ai-dev-setup/mcp.md')) === []);
run($p, ['detect']);
run($p, ['verify', '--harness', 'claude']);
$all = '';
foreach (glob($p . '/.ai-dev/ai-dev-setup/*.md') ?: [] as $file) {
    $all .= (string) file_get_contents($file);
}
check('no detail file of setup.php holds a secret of a project MCP file', $leaks($all) === []);
$p = project('mcp-copilot-args');
[$exit, $out] = run($p, ['mcp', '--harness', 'copilot'], probes($p, ['paths' => ['copilot-mcp-config' => json_encode(['mcpServers' => ['project' => ['command' => $p . '/docker/sdk', 'args' => ['console', 'ai-dev:mcp-server', '-q', '--token', 'ARG_SECRET_3', 'API_KEY=ENV_SECRET_3']]]])]]));
check('a token in the args of a user-level entry is redacted', !str_contains($out . (string) file_get_contents($p . '/.ai-dev/ai-dev-setup/mcp.md'), 'ARG_SECRET_3') && !str_contains($out . (string) file_get_contents($p . '/.ai-dev/ai-dev-setup/mcp.md'), 'ENV_SECRET_3'));

// --- verify ---
$p = project('verify-good');
[$exit, $out] = run($p, ['verify', '--harness', 'claude']);
check('both consoles and a connected entry: exit 0', $exit === 0 && str_contains($out, 'ai-dev:mcp-server, ai-dev:setup — ok'));
$p = project('verify-bad');
[$exit, $out] = run($p, ['verify', '--harness', 'claude', '--name', 'spryker-project'], probes($p, ['commands' => ['sdk-console' => ['out' => "  ai-dev:mcp-server\n  ai-dev:generate-prompts\n"]]]));
check('missing setup, removed generate-prompts, failing entry: exit 1', $exit === 1 && str_contains($out, 'missing ai-dev:setup') && str_contains($out, 'ai-dev:generate-prompts is wired (removed in 1.0.0)') && str_contains($out, 'spryker-project failing'));
check('a failing entry: the status text of claude mcp list is in the detail file', str_contains((string) file_get_contents($p . '/.ai-dev/ai-dev-setup/verify.md'), '✘ Failed to connect'));
$p = project('verify-copilot');
[$exit, $out] = run($p, ['verify', '--harness', 'copilot'], probes($p, ['paths' => ['copilot-mcp-config' => str_replace('__ROOT__', $p, (string) file_get_contents(FIXTURES . '/host/copilot-mcp-config.json'))]]));
check('copilot: the entry is configured, not health-checked', str_contains($out, 'mcp: user-level project configured (not health-checked)'));
$p = project('verify-down');
[$exit, $out] = run($p, ['verify', '--harness', 'copilot'], probes($p, ['commands' => ['sdk-console' => ['exit' => 1, 'out' => 'containers are not running']]]));
check('docker/sdk cli console fails: environment named, exit 1', $exit === 1 && str_contains($out, 'is the environment up?'));

// --- instructions ---
$p = project('instructions');
[$exit, $out] = run($p, ['instructions', '--harness', 'copilot']);
check('absent instructions file: ask, exit 1', $exit === 1 && str_contains($out, '.github/copilot-instructions.md: absent'));
[$exit, $out] = run($p, ['instructions', '--harness', 'copilot', '--apply', 'copy']);
check('--apply copy creates the parent folder and the file', $exit === 0 && file_get_contents($p . '/.github/copilot-instructions.md') === file_get_contents(FIXTURES . '/AGENTS.example.md'));
[$exit, $out] = run($p, ['instructions', '--harness', 'copilot']);
check('same as bundled: nothing to do, exit 0', $exit === 0 && str_contains($out, 'same as the bundled template'));
[$exit] = run($p, ['instructions', '--harness', 'copilot', '--apply', 'copy']);
check('--apply copy on an existing file exits 2', $exit === 2);
file_put_contents($p . '/.github/copilot-instructions.md', (string) file_get_contents(FIXTURES . '/AGENTS.example.md') . "\n## Local note\n");
[$exit, $out] = run($p, ['instructions', '--harness', 'copilot']);
check('first lines match, the rest differs: a bundled install, ask overwrite or keep', $exit === 1 && str_contains($out, 'a bundled install'));
copy(FIXTURES . '/variants/custom-instructions.md', $p . '/CLAUDE.md');
[$exit, $out] = run($p, ['instructions', '--harness', 'claude']);
check('custom file: the missing sections are named (a heading inside a fence is not one)', $exit === 1 && str_contains($out, '5 bundled section(s) missing') && str_contains($out, 'General Principles') && !str_contains($out, 'not a heading'));
[$exit, $out] = run($p, ['instructions', '--harness', 'claude', '--apply', 'merge']);
$merged = (string) file_get_contents($p . '/CLAUDE.md');
check('merge appends the missing sections under the divider', $exit === 0 && str_contains($merged, "# Spryker AI Dev — bundled additions\n\n# AI Agent") && str_contains($merged, '## General Principles') && str_contains($merged, '## Facade'));
check('merge keeps the custom text and does not repeat present sections', str_starts_with($merged, (string) file_get_contents(FIXTURES . '/variants/custom-instructions.md')) && substr_count($merged, '## Commands') === 1 && substr_count($merged, '## Tests') === 1);
check('a present section is not appended, fence included', !str_contains($merged, 'not a heading: inside a fence'));
[$exit, $out] = run($p, ['instructions', '--harness', 'claude', '--apply', 'merge']);
check('a second merge appends nothing', $exit === 0 && str_contains($out, 'nothing to append') && file_get_contents($p . '/CLAUDE.md') === $merged);
[$exit, $out] = run($p, ['instructions', '--harness', 'claude', '--apply', 'overwrite']);
check('--apply overwrite replaces the file', file_get_contents($p . '/CLAUDE.md') === file_get_contents(FIXTURES . '/AGENTS.example.md'));
$p = project('instructions-no-vendor');
exec('rm -rf ' . escapeshellarg($p . '/vendor'));
[$exit, $out] = run($p, ['instructions', '--harness', 'claude']);
check('no bundled template: exit 2, install named', $exit === 2 && str_contains($out, 'install spryker-sdk/ai-dev first'));

// --- writes stay inside the project ---
$outside = array_diff(scandir($tmp . '/install-wire') ?: [], ['.', '..', 'project', 'probes.json']);
check('nothing is written next to the project', $outside === []);

exec('rm -rf ' . escapeshellarg($tmp));
echo "\n{$count} checks, {$failures} failed\n";
exit($failures === 0 ? 0 : 1);

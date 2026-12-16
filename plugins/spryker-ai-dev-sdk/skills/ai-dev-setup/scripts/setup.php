<?php

/**
 * The fixed procedure of the ai-dev-setup skill: harness detection and project state (Step 0, the
 * Requirements, the Preflight, Signal B), the package and console wiring (Steps 1-2), the MCP
 * registration (Step 3), the verification (Step 4) and the project instructions file (Step 5,
 * Artifact 1).
 *
 * Usage (from the project root):
 *   php setup.php detect [--harness <claude|copilot|vscode>]
 *   php setup.php install [--wire] [--file <provider>] [--outdated]
 *   php setup.php mcp --harness <h> [--name <name>] [--absolute] [--write project|vscode]
 *   php setup.php verify --harness <h> [--name <name>]
 *   php setup.php instructions --harness <h> [--apply copy|overwrite|merge]
 *
 * The script writes only inside the project: the console wiring (install --wire), .mcp.json or
 * .vscode/mcp.json (mcp --write), the instructions file (instructions --apply) and its detail file
 * .ai-dev/ai-dev-setup/<mode>.md. It never runs a user-level registration (`<cli> mcp add`): it prints
 * the exact command. The network is used only by `install --outdated` (composer outdated).
 *
 * Test seam: SPRYKER_AI_DEV_SETUP_PROBES names a JSON file that replaces every host probe
 * (commands, environment, files outside the project). It counts only when AIDEV_HOOK_TEST=1 is set
 * too; see tests/plugins/spryker-ai-dev-sdk/skills/ai-dev-setup/scripts/setup.test.php.
 *
 * Exit codes: 0 good (nothing to do or decide); 1 findings, or a decision for the person; 2 the script
 * could not run (usage, no composer.json in the working folder, a file it cannot parse).
 */

declare(strict_types=1);

const AS_PROBE_ENV = 'SPRYKER_AI_DEV_SETUP_PROBES';
const AS_DETAIL_DIR = '.ai-dev/ai-dev-setup';
const AS_PACKAGE = 'spryker-sdk/ai-dev';
const AS_CONSOLE_NS = 'SprykerSdk\\Zed\\AiDev\\Communication\\Console\\';
const AS_CONSOLES = ['McpServerConsole', 'AiToolSetupConsole'];
/** Consoles that spryker-sdk/ai-dev 1.0.0 removed: a registration without a class_exists() guard stops the boot. */
const AS_REMOVED_CONSOLES = [
    'GeneratePromptsConsole' => 'ai-dev:generate-prompts',
    'GenerateSkillsConsole' => 'ai-dev:generate-skills',
    'GenerateAgentsFileConsole' => 'ai-dev:generate-agents-file',
];
const AS_MCP_COMMAND = 'ai-dev:mcp-server';
const AS_EXPECTED_COMMANDS = ['ai-dev:mcp-server', 'ai-dev:setup'];
const AS_TEMPLATE = 'spryker-sdk/ai-dev/data/agents/AGENTS.example.md';
const AS_MERGE_DIVIDER = '# Spryker AI Dev — bundled additions';
const AS_COMPARE_LINES = 10;
const AS_TIMEOUT = 30;
const AS_LIST_TIMEOUT = 120;
const AS_CONSOLE_TIMEOUT = 300;
const AS_MAX_LINES = 12;

/** The artifact names of each harness; the values of TOOL_ARTIFACT_MAP in AiDevConfig. */
const AS_HARNESSES = [
    'claude' => ['label' => 'Claude Code', 'instructions' => 'CLAUDE.md', 'rules_dir' => '.claude/rules', 'rules_suffix' => '.md', 'cli' => 'claude'],
    'copilot' => ['label' => 'GitHub Copilot CLI', 'instructions' => '.github/copilot-instructions.md', 'rules_dir' => '.github/instructions', 'rules_suffix' => '.instructions.md', 'cli' => 'copilot'],
    'vscode' => ['label' => 'VS Code Copilot', 'instructions' => '.github/copilot-instructions.md', 'rules_dir' => '.github/instructions', 'rules_suffix' => '.instructions.md', 'cli' => null],
];

const AS_HELP = <<<'HELP'
Usage (from the project root):
  php setup.php detect [--harness <claude|copilot|vscode>]
  php setup.php install [--wire] [--file <provider>] [--outdated]
  php setup.php mcp --harness <h> [--name <name>] [--absolute] [--write project|vscode]
  php setup.php verify --harness <h> [--name <name>]
  php setup.php instructions --harness <h> [--apply copy|overwrite|merge]

detect        Step 0, Requirements, Preflight and Signal B in one read-only call:
              - the harness, first match wins: CLAUDECODE or CLAUDE_PROJECT_DIR set → claude;
                COPILOT_HOME set or ~/.copilot exists → copilot; TERM_PROGRAM=vscode → vscode;
                else unknown. --harness takes the value the person confirmed or corrected.
              - composer on PATH (version 2 or later); docker/sdk present and `docker/sdk help` runs.
              - composer.json has a spryker/* dependency; the ConsoleDependencyProvider files.
              - the package (composer.lock), the instructions file, the rules folder, the MCP entry
                (user level and .mcp.json / .vscode/mcp.json); then `state: fully set up`,
                `nothing installed` or `mixed`.
install       Steps 1-2. The package version from composer.lock, and the composer command to run;
              the generated AiDev transfers; the console wiring. The wiring target: the one
              ConsoleDependencyProvider, or src/Pyz/... when every override above it calls
              parent::getConsoleCommands(); otherwise no target (pass --file after you ask).
              The check reads PHP tokens: a registration in a comment does not count; an import
              with an alias (`use ...\McpServerConsole as Mcp;`, then `new Mcp()`) does.
              --wire   add the missing `use` lines and the class_exists()-guarded registrations of
                       McpServerConsole and AiToolSetupConsole (under the alias of an existing
                       import; with the full class name, and no import, when another import
                       holds the short name), before the `return $<list>;` that is
                       the last statement of getConsoleCommands(). Another method end is refused:
                       the line names the file for a hand edit. Never adds or removes the
                       consoles that 1.0.0 removed (GeneratePromptsConsole, GenerateSkillsConsole,
                       GenerateAgentsFileConsole): each one found is reported.
              --outdated  run `composer outdated spryker-sdk/ai-dev` (network) and print the latest.
mcp           Step 3. The MCP server name (default: the project folder name) and its state: the
              user-level entry of the harness (claude: `claude mcp list`; copilot: the user
              mcp-config.json), stale entries for this project's server under another name, the
              project files. Prints the exact user-level `mcp add` command; never runs it.
              Exit 1 also after a write while a line asks the person: a failing entry (verify
              decides after Step 4), a stale entry, another name for this server, no -q.
              Prints whether git ignores the file (`git check-ignore`); never edits .gitignore.
              --write project  add the entry to .mcp.json (mcpServers key, both CLIs read it)
              --write vscode   add the entry to .vscode/mcp.json (servers key, VS Code only)
              Other entries of the file are kept; a different entry under the same name is refused.
              A file that a rewrite would change (another indent, a number such as 1.0) is not
              written: the line prints the entry to add by hand.
              --absolute  use <project>/docker/sdk as the command instead of docker/sdk.
verify        Step 4. `docker/sdk cli console`: exactly ai-dev:mcp-server and ai-dev:setup; the
              MCP entry connected (claude; the status text of `claude mcp list` goes to the detail
              file) or configured (copilot, not health-checked); the project files parse and name
              the server.
instructions  Step 5, Artifact 1. The bundled template (vendor/spryker-sdk/ai-dev/data/agents/
              AGENTS.example.md) against the instructions file of the harness: absent, same as
              bundled, a bundled install (the first 10 lines are the same), or custom (the bundled
              # and ## sections it lacks).
              --apply copy       add the file (it must be absent)
              --apply overwrite  replace the file with the bundled template
              --apply merge      append the missing sections under "# Spryker AI Dev — bundled additions"

Output: at most 12 lines; the detail goes to .ai-dev/ai-dev-setup/<mode>.md.

Exit codes: 0 good (nothing to do or decide); 1 findings, or a decision for the person; 2 the script could
not run (usage, no composer.json in the working folder, a file it cannot parse).

HELP;

// --- probes (replaceable through SPRYKER_AI_DEV_SETUP_PROBES) --------------------------------------

/** @return array<string, mixed>|null */
function as_fixture(): ?array
{
    static $fixture = false;
    if ($fixture === false) {
        $path = getenv(AS_PROBE_ENV);
        $fixture = getenv('AIDEV_HOOK_TEST') === '1' && is_string($path) && $path !== '' && is_file($path) ? (array) json_decode((string) file_get_contents($path), true) : null;
    }

    return $fixture;
}

/**
 * A host command: exit code and output. 127 = not available, 124 = no answer in time.
 *
 * @param list<string> $command
 * @return array{exit: int, out: string}
 */
function as_probe(string $key, array $command, string $cwd, int $timeout = AS_TIMEOUT): array
{
    $fixture = as_fixture();
    if ($fixture !== null) {
        $canned = $fixture['commands'][$key] ?? null;

        return is_array($canned) ? ['exit' => (int) ($canned['exit'] ?? 0), 'out' => (string) ($canned['out'] ?? '')] : ['exit' => 127, 'out' => "{$command[0]}: not available"];
    }
    $process = @proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cwd);
    if (!is_resource($process)) {
        return ['exit' => 127, 'out' => "{$command[0]}: not available"];
    }
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);
    $out = '';
    $deadline = microtime(true) + $timeout;
    while (true) {
        $out .= (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);
        $status = proc_get_status($process);
        if (!$status['running']) {
            $out .= (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);
            break;
        }
        if (microtime(true) > $deadline) {
            proc_terminate($process, 9);
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($process);

            return ['exit' => 124, 'out' => "{$command[0]}: no answer within {$timeout} s"];
        }
        usleep(20000);
    }
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($process);
    $exit = (int) $status['exitcode'];

    return $exit === 127 ? ['exit' => 127, 'out' => "{$command[0]}: not available"] : ['exit' => $exit, 'out' => $out];
}

function as_env(string $name): ?string
{
    $fixture = as_fixture();
    if ($fixture !== null) {
        $value = $fixture['env'][$name] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }
    $value = getenv($name);

    return is_string($value) && $value !== '' ? $value : null;
}

/** A path outside the project (~/.copilot, the Copilot user MCP file): its content, '' for a folder, null if absent. */
function as_host_path(string $key, string $path): ?string
{
    $fixture = as_fixture();
    if ($fixture !== null) {
        $value = $fixture['paths'][$key] ?? null;

        return is_string($value) ? $value : null;
    }
    if (is_dir($path)) {
        return '';
    }

    return is_file($path) && is_readable($path) ? (string) file_get_contents($path) : null;
}

// --- helpers ----------------------------------------------------------------------------------------

/** Replace URL credentials, query values and known token shapes, so no secret reaches a file or the output. */
function as_redact(string $text): string
{
    $text = (string) preg_replace('#(https?://)[^/\s:@]+:[^/\s@]+@#', '$1***@', $text);
    $text = (string) preg_replace('#(https?://[^\s?]+)\?\S*#', '$1?***', $text);
    $text = (string) preg_replace('/\b(ghp_|gho_|github_pat_|glpat-|sk-)[A-Za-z0-9_\-]+/', '$1***', $text);
    $text = (string) preg_replace('/(--?[A-Za-z-]*(?:token|key|secret|password|passwd|auth)[A-Za-z-]*(?:=|\s+))[^\s"\',]+/i', '$1***', $text);
    $text = (string) preg_replace('/\b([A-Za-z0-9_]*(?:TOKEN|KEY|SECRET|PASSWORD|PASSWD|AUTH)[A-Za-z0-9_]*=)[^\s"\',]+/i', '$1***', $text);

    return (string) preg_replace('/\b(Bearer|Basic)\s+[A-Za-z0-9._~+\/=\-]+/i', '$1 ***', $text);
}

/**
 * The project-relative path of a write target given as an option, or null when it does not resolve
 * inside the project root. Existing parts are resolved with their symlinks (realpath); the parts that
 * do not exist yet cannot be symlinks and are resolved by their names. The root itself is not inside.
 */
function as_inside(string $root, string $path): ?string
{
    $rootReal = realpath($root);
    if ($rootReal === false || $path === '') {
        return null;
    }
    $parts = explode('/', str_starts_with($path, '/') ? $path : $root . '/' . $path);
    $missing = [];
    while (true) {
        $candidate = implode('/', $parts);
        $candidate = $candidate === '' ? '/' : $candidate;
        if (file_exists($candidate)) {
            $base = realpath($candidate);
            break;
        }
        if (is_link($candidate) || count($parts) <= 1) {
            return null;
        }
        array_unshift($missing, (string) array_pop($parts));
    }
    if ($base === false) {
        return null;
    }
    $resolved = explode('/', rtrim($base, '/'));
    foreach ($missing as $part) {
        if ($part === '' || $part === '.') {
            continue;
        }
        if ($part === '..') {
            array_pop($resolved);
            continue;
        }
        $resolved[] = $part;
    }
    $full = implode('/', $resolved);

    return str_starts_with($full, $rootReal . '/') ? substr($full, strlen($rootReal) + 1) : null;
}

/** @return array<string, mixed>|null */
function as_json_file(string $path): ?array
{
    if (!is_file($path)) {
        return null;
    }
    $data = json_decode((string) file_get_contents($path), true);

    return is_array($data) ? $data : null;
}

/**
 * @param list<string> $lines
 */
function as_write_detail(string $root, string $mode, string $title, array $lines): string
{
    $rel = AS_DETAIL_DIR . "/{$mode}.md";
    @mkdir($root . '/' . AS_DETAIL_DIR, 0777, true);
    $body = "# ai-dev-setup {$mode} — " . date('Y-m-d H:i:s') . "\n\n{$title}\n\n" . implode("\n", array_map('as_redact', $lines)) . "\n";
    file_put_contents($root . '/' . $rel, $body);

    return $rel;
}

/**
 * Print at most AS_MAX_LINES lines, the last one naming the detail file.
 *
 * @param list<string> $lines
 */
function as_print(array $lines, string $detail): void
{
    if (count($lines) > AS_MAX_LINES - 1) {
        $more = count($lines) - (AS_MAX_LINES - 2);
        $lines = array_slice($lines, 0, AS_MAX_LINES - 2);
        $lines[] = "… {$more} more line(s) in {$detail}";
    }
    foreach ($lines as $line) {
        echo as_redact($line) . "\n";
    }
    echo "detail: {$detail}\n";
}

function as_harness_or_fail(?string $harness): ?string
{
    if ($harness === null || !isset(AS_HARNESSES[$harness])) {
        fwrite(STDERR, 'This mode needs --harness claude, copilot or vscode (the value detect printed and the person confirmed).' . "\n");

        return null;
    }

    return $harness;
}

function as_shell_quote(string $value): string
{
    return preg_match('#^[A-Za-z0-9_./:@=-]+$#', $value) === 1 ? $value : escapeshellarg($value);
}

// --- harness and project state ---------------------------------------------------------------------

/** @return array{harness: ?string, signal: string} */
function as_detect_harness(): array
{
    if (as_env('CLAUDECODE') !== null) {
        return ['harness' => 'claude', 'signal' => 'CLAUDECODE set'];
    }
    if (as_env('CLAUDE_PROJECT_DIR') !== null) {
        return ['harness' => 'claude', 'signal' => 'CLAUDE_PROJECT_DIR set'];
    }
    if (as_env('COPILOT_HOME') !== null) {
        return ['harness' => 'copilot', 'signal' => 'COPILOT_HOME set'];
    }
    $home = as_env('HOME');
    if ($home !== null && as_host_path('~/.copilot', $home . '/.copilot') !== null) {
        return ['harness' => 'copilot', 'signal' => '~/.copilot exists'];
    }
    if (as_env('TERM_PROGRAM') === 'vscode') {
        return ['harness' => 'vscode', 'signal' => 'TERM_PROGRAM=vscode'];
    }

    return ['harness' => null, 'signal' => 'none'];
}

/** @return array{version: ?string, dev: bool, required: ?string} */
function as_package_state(string $root): array
{
    $composer = as_json_file($root . '/composer.json') ?? [];
    $required = null;
    $dev = false;
    if (isset($composer['require-dev'][AS_PACKAGE])) {
        $required = 'require-dev';
        $dev = true;
    } elseif (isset($composer['require'][AS_PACKAGE])) {
        $required = 'require';
    }
    $version = null;
    $lock = as_json_file($root . '/composer.lock');
    foreach (['packages-dev', 'packages'] as $section) {
        foreach ((array) ($lock[$section] ?? []) as $package) {
            if (is_array($package) && ($package['name'] ?? '') === AS_PACKAGE) {
                $version = (string) ($package['version'] ?? '?');
            }
        }
    }

    return ['version' => $version, 'dev' => $dev, 'required' => $required];
}

function as_rules_count(string $root, string $harness): int
{
    $info = AS_HARNESSES[$harness];
    $files = glob($root . '/' . $info['rules_dir'] . '/*' . $info['rules_suffix']) ?: [];

    return count($files);
}

/** @return list<string> project-relative paths */
function as_providers(string $root): array
{
    $found = glob($root . '/src/*/Zed/Console/ConsoleDependencyProvider.php') ?: [];
    sort($found);

    return array_map(static fn (string $p): string => substr($p, strlen($root) + 1), $found);
}

/**
 * The user-level MCP entries of a harness.
 *
 * @return array{checked: bool, reason: string, entries: array<string, array{command: string, status: string, raw: string}>}
 */
function as_user_mcp(string $root, string $harness): array
{
    if ($harness === 'claude') {
        $list = as_probe('claude-mcp-list', ['claude', 'mcp', 'list'], $root, AS_LIST_TIMEOUT);
        if ($list['exit'] === 127 || $list['exit'] === 124) {
            return ['checked' => false, 'reason' => $list['out'], 'entries' => []];
        }
        $entries = [];
        foreach (preg_split('/\r\n|\r|\n/', $list['out']) ?: [] as $line) {
            if (!preg_match('/^(.+?): (.*) - (\S.*)$/u', trim($line), $m)) {
                continue;
            }
            $status = $m[3];
            $state = preg_match('/connected/i', $status) === 1 ? 'connected' : (preg_match('/fail|error|✘|✗/iu', $status) === 1 ? 'failing' : 'other: ' . $status);
            $entries[$m[1]] = ['command' => $m[2], 'status' => $state, 'raw' => $status];
        }

        return ['checked' => true, 'reason' => '', 'entries' => $entries];
    }
    if ($harness === 'copilot') {
        $home = as_env('COPILOT_HOME') ?? ((as_env('HOME') ?? '') . '/.copilot');
        $content = as_host_path('copilot-mcp-config', $home . '/mcp-config.json');
        if ($content === null) {
            return ['checked' => true, 'reason' => '', 'entries' => []];
        }
        $data = json_decode($content, true);
        $entries = [];
        foreach ((array) ($data['mcpServers'] ?? []) as $name => $server) {
            $entries[(string) $name] = ['command' => trim((string) ($server['command'] ?? '') . ' ' . implode(' ', array_map('strval', (array) ($server['args'] ?? [])))), 'status' => 'configured', 'raw' => ''];
        }

        return ['checked' => true, 'reason' => '', 'entries' => $entries];
    }

    return ['checked' => false, 'reason' => 'VS Code has no user-level MCP command', 'entries' => []];
}

/** The state of a user-level entry as printed. The Copilot CLI user config has no health check. */
function as_status_text(string $status): string
{
    return $status === 'configured' ? 'configured (not health-checked)' : $status;
}

/**
 * The detail line of a user-level entry, with the raw status text of `claude mcp list` (the error).
 *
 * @param array{command: string, status: string, raw: string} $entry
 */
function as_entry_detail(string $name, array $entry): string
{
    return "- user-level entry {$name}: {$entry['command']} — " . as_status_text($entry['status']) . ($entry['raw'] !== '' ? "; status text from claude mcp list: {$entry['raw']}" : '');
}

/**
 * The project-scoped MCP files: for each, the entries that run ai-dev:mcp-server.
 *
 * @return array<string, array{exists: bool, valid: bool, key: string, entries: array<string, array<string, mixed>>}>
 */
function as_project_mcp(string $root): array
{
    $files = [];
    foreach (['.mcp.json' => 'mcpServers', '.vscode/mcp.json' => 'servers'] as $file => $key) {
        $path = $root . '/' . $file;
        $exists = is_file($path);
        $data = $exists ? json_decode((string) file_get_contents($path), true) : null;
        $entries = [];
        foreach ((array) (is_array($data) ? ($data[$key] ?? []) : []) as $name => $server) {
            if (is_array($server)) {
                $entries[(string) $name] = $server;
            }
        }
        $files[$file] = ['exists' => $exists, 'valid' => !$exists || is_array($data), 'key' => $key, 'entries' => $entries];
    }

    return $files;
}

/** @param array<string, mixed> $server */
function as_runs_ai_dev(array $server): bool
{
    return in_array(AS_MCP_COMMAND, array_map('strval', (array) ($server['args'] ?? [])), true) || str_contains((string) ($server['command'] ?? ''), AS_MCP_COMMAND);
}

// --- detect ----------------------------------------------------------------------------------------

function as_mode_detect(string $root, ?string $harnessOption): int
{
    $lines = [];
    $detail = [];
    $problems = 0;
    if ($harnessOption !== null) {
        if (!isset(AS_HARNESSES[$harnessOption])) {
            fwrite(STDERR, "Unknown harness {$harnessOption}: claude, copilot or vscode.\n");

            return 2;
        }
        $harness = $harnessOption;
        $lines[] = "harness: {$harness} — " . AS_HARNESSES[$harness]['label'] . ' (given with --harness)';
    } else {
        $found = as_detect_harness();
        $harness = $found['harness'];
        if ($harness === null) {
            $problems++;
            $lines[] = 'harness: unknown (no signal) — ask the person: Claude Code, GitHub Copilot CLI, VS Code Copilot, other';
        } else {
            $lines[] = "harness: {$harness} — " . AS_HARNESSES[$harness]['label'] . " ({$found['signal']}). Confirm it with the person in one line.";
        }
        $detail[] = "- harness signal: {$found['signal']}";
    }

    // Requirements.
    $composerProbe = as_probe('composer-version', ['composer', '--version'], $root);
    if ($composerProbe['exit'] === 127 || $composerProbe['exit'] === 124) {
        $composerText = 'composer: not on PATH';
        $problems++;
    } elseif (preg_match('/Composer (?:version )?(\d+)\.(\d+)\.(\d+)/', $composerProbe['out'], $m)) {
        $composerText = "composer {$m[1]}.{$m[2]}.{$m[3]}" . ((int) $m[1] < 2 ? ' — older than 2.x: ask whether to continue' : ' ok');
        $problems += (int) $m[1] < 2 ? 1 : 0;
    } else {
        $composerText = 'composer: runs, version not read';
    }
    $sdk = $root . '/docker/sdk';
    if (!is_file($sdk)) {
        $sdkText = 'docker/sdk: absent — ask where the development environment lives';
        $problems++;
    } else {
        $help = as_probe('sdk-help', [$sdk, 'help'], $root);
        if ($help['exit'] === 0) {
            $sdkText = 'docker/sdk ok';
        } else {
            $sdkText = 'docker/sdk: present, `docker/sdk help` fails — the environment is not up';
            $problems++;
            $detail[] = '- docker/sdk help (exit ' . $help['exit'] . '): ' . mb_strimwidth(trim($help['out']), 0, 400, '…');
        }
    }
    $lines[] = "requirements: {$composerText}; {$sdkText}";

    // Preflight.
    $composer = as_json_file($root . '/composer.json');
    if ($composer === null) {
        fwrite(STDERR, "composer.json does not parse.\n");

        return 2;
    }
    $spryker = array_filter(array_keys(array_merge((array) ($composer['require'] ?? []), (array) ($composer['require-dev'] ?? []))), static fn ($n): bool => str_starts_with((string) $n, 'spryker/'));
    $providers = as_providers($root);
    $pre = $spryker === [] ? 'no spryker/* dependency in composer.json — not a Spryker project' : 'Spryker project';
    $pre .= '; ConsoleDependencyProvider: ' . ($providers === [] ? 'none under src/ — ask where console commands are wired' : implode(', ', $providers));
    $problems += $spryker === [] || $providers === [] ? 1 : 0;
    $lines[] = "preflight: {$pre}";

    // Signal B.
    $package = as_package_state($root);
    $lines[] = 'package: ' . ($package['version'] === null ? AS_PACKAGE . ' not installed (not in composer.lock)' : AS_PACKAGE . " {$package['version']} (composer.lock)");
    $checkHarnesses = $harness !== null ? [$harness] : ['claude', 'copilot'];
    $instructionsPresent = false;
    $rules = 0;
    foreach ($checkHarnesses as $h) {
        $file = AS_HARNESSES[$h]['instructions'];
        $present = is_file($root . '/' . $file);
        $instructionsPresent = $instructionsPresent || $present;
        $count = as_rules_count($root, $h);
        $rules = max($rules, $count);
        $lines[] = "instructions file: {$file} " . ($present ? 'present' : 'absent') . "; rules: {$count} file(s) in " . AS_HARNESSES[$h]['rules_dir'];
    }
    $name = basename($root);
    $mcpRegistered = false;
    $mcpText = [];
    if ($harness !== null && AS_HARNESSES[$harness]['cli'] !== null) {
        $user = as_user_mcp($root, $harness);
        if (!$user['checked']) {
            $mcpText[] = 'user level not checked (' . $user['reason'] . ')';
        } elseif (isset($user['entries'][$name])) {
            $mcpRegistered = true;
            $mcpText[] = "user level: {$name} (" . as_status_text($user['entries'][$name]['status']) . ')';
            $detail[] = as_entry_detail($name, $user['entries'][$name]);
        } else {
            $mcpText[] = "user level: no entry {$name}";
        }
    }
    foreach (as_project_mcp($root) as $file => $state) {
        $hits = array_keys(array_filter($state['entries'], 'as_runs_ai_dev'));
        if ($hits !== []) {
            $mcpRegistered = true;
        }
        $mcpText[] = $file . ': ' . (!$state['exists'] ? 'absent' : ($hits === [] ? 'no ai-dev server' : implode(', ', $hits)));
    }
    $lines[] = 'mcp: ' . implode('; ', $mcpText);
    $set = [$package['version'] !== null, $instructionsPresent, $rules > 0, $mcpRegistered];
    $state = !in_array(false, $set, true) ? 'fully set up' : (!in_array(true, $set, true) ? 'nothing installed' : 'mixed');
    $lines[] = "state: {$state}";
    $detailPath = as_write_detail($root, 'detect', 'Harness, requirements, preflight and project state.', array_merge(array_map(static fn (string $l): string => "- {$l}", $lines), $detail));
    as_print($lines, $detailPath);

    return $problems === 0 ? 0 : 1;
}

// --- install: package and console wiring -----------------------------------------------------------

/**
 * @return array{fqcn: string, parent: ?string, defines: bool, callsParent: bool, source: string}
 */
function as_provider_info(string $root, string $rel): array
{
    $source = (string) file_get_contents($root . '/' . $rel);
    $namespace = preg_match('/^namespace\s+([^;]+);/m', $source, $m) ? trim($m[1]) : '';
    $uses = [];
    if (preg_match_all('/^use\s+([^;\s]+)(?:\s+as\s+(\w+))?\s*;/m', $source, $all, PREG_SET_ORDER)) {
        foreach ($all as $use) {
            $alias = $use[2] ?? '';
            $uses[$alias !== '' ? $alias : substr((string) strrchr('\\' . $use[1], '\\'), 1)] = ltrim($use[1], '\\');
        }
    }
    $parent = null;
    if (preg_match('/class\s+ConsoleDependencyProvider\s+extends\s+([\\\\\w]+)/', $source, $c)) {
        $ref = $c[1];
        $first = explode('\\', $ref)[0];
        $parent = match (true) {
            str_starts_with($ref, '\\') => ltrim($ref, '\\'),
            isset($uses[$first]) => $uses[$first] . substr($ref, strlen($first)),
            default => ($namespace !== '' ? $namespace . '\\' : '') . $ref,
        };
    }

    return [
        'fqcn' => ($namespace !== '' ? $namespace . '\\' : '') . 'ConsoleDependencyProvider',
        'parent' => $parent,
        'defines' => preg_match('/function\s+getConsoleCommands\s*\(/', $source) === 1,
        'callsParent' => preg_match('/parent::getConsoleCommands\s*\(/', $source) === 1,
        'source' => $source,
    ];
}

/**
 * The wiring target. Overrides above the base file surface its consoles only when each one that
 * defines getConsoleCommands() calls parent::getConsoleCommands().
 *
 * @param list<string> $providers
 * @return array{target: ?string, reason: string}
 */
function as_wiring_target(string $root, array $providers): array
{
    if ($providers === []) {
        return ['target' => null, 'reason' => 'no ConsoleDependencyProvider under src/: ask the person where console commands are wired'];
    }
    if (count($providers) === 1) {
        return ['target' => $providers[0], 'reason' => 'the only ConsoleDependencyProvider'];
    }
    $info = [];
    foreach ($providers as $rel) {
        $info[$rel] = as_provider_info($root, $rel);
    }
    $byClass = [];
    foreach ($info as $rel => $i) {
        $byClass[$i['fqcn']] = $rel;
    }
    // The leaf: no other file extends it. The base: extends no file of the list.
    $extended = array_filter(array_map(static fn (array $i): ?string => $i['parent'], $info));
    $leaves = array_values(array_filter($providers, static fn (string $rel): bool => !in_array($info[$rel]['fqcn'], $extended, true)));
    if (count($leaves) !== 1) {
        return ['target' => null, 'reason' => 'no single leaf among ' . implode(', ', $providers) . ': ask the person which file runs'];
    }
    $chain = [];
    $current = $leaves[0];
    while ($current !== null && !in_array($current, $chain, true)) {
        $chain[] = $current;
        $parent = $info[$current]['parent'];
        $current = $parent !== null ? ($byClass[$parent] ?? null) : null;
    }
    $base = end($chain);
    $blocking = [];
    foreach (array_slice($chain, 0, -1) as $override) {
        if ($info[$override]['defines'] && !$info[$override]['callsParent']) {
            $blocking[] = $override;
        }
    }
    if ($blocking !== []) {
        return ['target' => null, 'reason' => implode(', ', $blocking) . ' does not call parent::getConsoleCommands(), so a registration in ' . $base . ' stays invisible. Ask the person: wire the leaf ' . $leaves[0] . ' (--file), or add the parent call'];
    }
    $outside = array_diff($providers, $chain);

    return ['target' => $base, 'reason' => 'leaf ' . $leaves[0] . (count($chain) > 1 ? ', every override above ' . $base . ' calls parent::getConsoleCommands()' : '') . ($outside !== [] ? '; not in the chain: ' . implode(', ', $outside) : '')];
}

/**
 * @param array<string, array{0: string, 1: string}> $imports lower-case local name => [local name, class]
 * @return array<string, array{0: string, 1: string}>
 */
function as_add_import(array $imports, bool $class, string $prefix, ?string $name, ?string $alias): array
{
    if ($class && $name !== null) {
        $full = ltrim($prefix . $name, '\\');
        $local = $alias ?? substr((string) strrchr('\\' . $full, '\\'), 1);
        $imports[strtolower($local)] = [$local, $full];
    }

    return $imports;
}

/**
 * The import and the registration (`new <class>`) of each console, read from PHP tokens: a comment or
 * a string does not count. An import with an alias counts, and `name` is the class name that a new
 * registration uses: the alias, else the short name. A short name without an import counts as
 * registered; --wire then adds the import. `taken` is the other class that an import binds to the
 * short name: then no import can be added, and `name` is the fully qualified name.
 *
 * @return array<string, array{imported: bool, registered: bool, name: string, taken: ?string}>
 */
function as_console_status(string $source): array
{
    $tokens = PhpToken::tokenize($source);
    $skip = [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT];
    $names = [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NAME_RELATIVE];
    $namespace = '';
    $imports = [];
    $created = [];
    $depth = 0;
    $importDepth = 0;
    for ($i = 0, $n = count($tokens); $i < $n; $i++) {
        $token = $tokens[$i];
        if ($token->is($skip)) {
            continue;
        }
        if ($token->text === '{' || $token->is([T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) {
            $depth++;
        } elseif ($token->text === '}') {
            $depth--;
        } elseif ($token->is(T_NAMESPACE) && $depth === 0) {
            for ($namespace = '', $i++; $i < $n && $tokens[$i]->text !== ';' && $tokens[$i]->text !== '{'; $i++) {
                $namespace .= $tokens[$i]->is($names) ? $tokens[$i]->text : '';
            }
            $importDepth = ($tokens[$i]->text ?? '') === '{' ? ++$depth : 0;
        } elseif ($token->is(T_USE) && $depth === $importDepth) {
            // An import: `use A\B [as C], D;` or `use A\{B [as C], D};`. `use function`, `use const` and a closure `use (` name no class.
            $prefix = '';
            $name = null;
            $alias = null;
            $as = false;
            $class = true;
            for ($i++; $i < $n && $tokens[$i]->text !== ';'; $i++) {
                $part = $tokens[$i];
                if ($part->is($skip) || $part->is(T_NS_SEPARATOR)) {
                    continue;
                }
                if (($part->is([T_FUNCTION, T_CONST]) || $part->text === '(') && $name === null && $prefix === '') {
                    $class = false;
                    if ($part->text === '(') {
                        break;
                    }
                } elseif ($part->text === '{') {
                    $prefix = (string) $name . '\\';
                    $name = null;
                } elseif ($part->is(T_AS)) {
                    $as = true;
                } elseif ($part->is($names)) {
                    $as ? $alias = $part->text : $name = $part->text;
                } elseif ($part->text === ',' || $part->text === '}') {
                    $imports = as_add_import($imports, $class, $prefix, $name, $alias);
                    [$name, $alias, $as] = [null, null, false];
                }
            }
            $imports = as_add_import($imports, $class, $prefix, $name, $alias);
        } elseif ($token->is(T_NEW)) {
            for ($k = $i + 1; isset($tokens[$k]) && $tokens[$k]->is($skip); $k++) {
            }
            if (isset($tokens[$k]) && $tokens[$k]->is($names)) {
                $created[] = $tokens[$k];
            }
        }
    }
    $resolve = static function (PhpToken $class) use ($imports, $namespace): string {
        $text = $class->text;
        if ($class->is(T_NAME_FULLY_QUALIFIED)) {
            return ltrim($text, '\\');
        }
        if ($class->is(T_NAME_RELATIVE)) {
            return $namespace . substr($text, strlen('namespace'));
        }
        $first = explode('\\', $text)[0];
        $import = $imports[strtolower($first)] ?? null;

        return $import !== null ? $import[1] . substr($text, strlen($first)) : ($namespace !== '' ? $namespace . '\\' : '') . $text;
    };
    $status = [];
    foreach (AS_CONSOLES as $console) {
        $fqcn = strtolower(AS_CONSOLE_NS . $console);
        $import = null;
        foreach ($imports as $candidate) {
            if (strtolower($candidate[1]) === $fqcn) {
                $import = $candidate;
            }
        }
        $registered = false;
        foreach ($created as $class) {
            $unimported = $class->is(T_STRING) && !isset($imports[strtolower($class->text)]) && strcasecmp($class->text, $console) === 0;
            $registered = $registered || $unimported || strtolower($resolve($class)) === $fqcn;
        }
        $other = $imports[strtolower($console)] ?? null;
        $taken = $import === null && $other !== null ? $other[1] : null;
        $status[$console] = ['imported' => $import !== null, 'registered' => $registered, 'name' => $import[0] ?? ($taken !== null ? '\\' . AS_CONSOLE_NS . $console : $console), 'taken' => $taken];
    }

    return $status;
}

/** Sort key of a use line: a namespace separator sorts before any letter. */
function as_use_key(string $name): string
{
    return strtolower(str_replace('\\', ' ', ltrim($name, '\\')));
}

/**
 * The `return $<list>;` that is the last statement of getConsoleCommands(), on a line of its own:
 * the offset of that line, its indent and the variable. The search uses PHP tokens, so a brace or a
 * `return` in a string or a comment does not count. Any other method end gives the reason as text.
 *
 * @return array{at: int, indent: string, var: string}|string
 */
function as_final_return(string $source): array|string
{
    $tokens = PhpToken::tokenize($source);
    $skip = [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT];
    $next = static function (int $i, int $step) use ($tokens, $skip): int {
        for ($i += $step; isset($tokens[$i]) && $tokens[$i]->is($skip); $i += $step) {
        }

        return $i;
    };
    $open = null;
    foreach ($tokens as $i => $token) {
        if (!$token->is(T_FUNCTION)) {
            continue;
        }
        $name = $next($i, 1);
        $name = isset($tokens[$name]) && $tokens[$name]->text === '&' ? $next($name, 1) : $name;
        if (!isset($tokens[$name]) || !$tokens[$name]->is(T_STRING) || strcasecmp($tokens[$name]->text, 'getConsoleCommands') !== 0) {
            continue;
        }
        for ($k = $name + 1; isset($tokens[$k]) && $tokens[$k]->text !== ';'; $k++) {
            if ($tokens[$k]->text === '{') {
                $open = $k;
                break;
            }
        }
        break;
    }
    if ($open === null) {
        return 'no getConsoleCommands() method: ask the person where to wire the consoles';
    }
    $depth = 0;
    $close = null;
    for ($k = $open, $n = count($tokens); $k < $n; $k++) {
        if ($tokens[$k]->text === '{' || $tokens[$k]->is([T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) {
            $depth++;
        } elseif ($tokens[$k]->text === '}' && --$depth === 0) {
            $close = $k;
            break;
        }
    }
    $refused = 'getConsoleCommands() does not end with "return $<list>;": add the registrations by hand';
    if ($close === null) {
        return $refused;
    }
    $semicolon = $next($close, -1);
    $var = $next($semicolon, -1);
    $return = $next($var, -1);
    $before = $next($return, -1);
    if (
        ($tokens[$semicolon]->text ?? '') !== ';'
        || !isset($tokens[$var], $tokens[$return], $tokens[$before])
        || !$tokens[$var]->is(T_VARIABLE)
        || !$tokens[$return]->is(T_RETURN)
        || !in_array($tokens[$before]->text, ['{', '}', ';'], true)
    ) {
        return $refused;
    }
    $pos = $tokens[$return]->pos;
    $newline = strrpos(substr($source, 0, $pos), "\n");
    $lineStart = $newline === false ? 0 : $newline + 1;
    $indent = substr($source, $lineStart, $pos - $lineStart);
    if (preg_match('/^[ \t]*$/', $indent) !== 1) {
        return $refused;
    }

    return ['at' => $lineStart, 'indent' => $indent, 'var' => $tokens[$var]->text];
}

/**
 * An import is missing, and its short name is free (another import binding it would break the file).
 *
 * @param array{imported: bool, registered: bool, name: string, taken: ?string} $state
 */
function as_needs_import(array $state): bool
{
    return !$state['imported'] && $state['taken'] === null;
}

/**
 * Add the missing imports and registrations. Returns the new source, or an error text.
 *
 * @param array<string, array{imported: bool, registered: bool, name: string, taken: ?string}> $status
 * @return array{source: ?string, error: ?string, added: list<string>}
 */
function as_wire(string $source, array $status): array
{
    $added = [];
    $eol = str_contains($source, "\r\n") ? "\r\n" : "\n";
    foreach ($status as $console => $state) {
        if (!as_needs_import($state)) {
            continue;
        }
        $new = 'use ' . AS_CONSOLE_NS . $console . ';';
        $classPos = preg_match('/^(?:final\s+|abstract\s+)?class\s/m', $source, $cm, PREG_OFFSET_CAPTURE) ? (int) $cm[0][1] : strlen($source);
        preg_match_all('/^use\s+([^;\s]+)[^;]*;(?:\r\n|\r|\n)/m', substr($source, 0, $classPos), $uses, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        if ($uses === []) {
            return ['source' => null, 'error' => 'no use statement block before the class: add the imports by hand', 'added' => []];
        }
        $insertAt = null;
        foreach ($uses as $use) {
            if (as_use_key($use[1][0]) > as_use_key(AS_CONSOLE_NS . $console)) {
                $insertAt = (int) $use[0][1];
                break;
            }
        }
        if ($insertAt === null) {
            $last = end($uses);
            $insertAt = (int) $last[0][1] + strlen($last[0][0]);
        }
        $source = substr($source, 0, $insertAt) . $new . $eol . substr($source, $insertAt);
        $added[] = $new;
    }
    $register = array_keys(array_filter($status, static fn (array $s): bool => !$s['registered']));
    if ($register !== []) {
        $return = as_final_return($source);
        if (is_string($return)) {
            return ['source' => null, 'error' => $return, 'added' => []];
        }
        $indent = $return['indent'];
        $var = $return['var'];
        $block = '';
        foreach ($register as $console) {
            $class = $status[$console]['name'];
            $block .= "{$indent}if (class_exists({$class}::class)) {{$eol}{$indent}    {$var}[] = new {$class}();{$eol}{$indent}}{$eol}{$eol}";
            $added[] = "{$var}[] = new {$class}() (class_exists guard)";
        }
        $source = substr($source, 0, $return['at']) . $block . substr($source, $return['at']);
    }
    try {
        PhpToken::tokenize($source, TOKEN_PARSE);
    } catch (ParseError $e) {
        return ['source' => null, 'error' => 'the edited file would not parse (' . $e->getMessage() . '): nothing written', 'added' => []];
    }

    return ['source' => $source, 'error' => null, 'added' => $added];
}

/**
 * @param array<string, string|bool> $options
 */
function as_mode_install(string $root, array $options): int
{
    $lines = [];
    $detail = [];
    $todo = 0;
    $package = as_package_state($root);
    $sdk = is_file($root . '/docker/sdk');
    if ($package['version'] === null) {
        $todo++;
        $lines[] = 'package: ' . AS_PACKAGE . ' not installed. Run one (network; the form the person uses):';
        $lines[] = '  composer require ' . AS_PACKAGE . ' --dev --ignore-platform-reqs';
        if ($sdk) {
            $lines[] = '  docker/sdk cli composer require ' . AS_PACKAGE . ' --dev';
        }
    } else {
        $where = $package['required'] === null ? ' — not in composer.json: a dependency of another package. Ask whether to add it to require-dev' : ($package['dev'] ? ' (require-dev)' : ' (require, not require-dev)');
        $todo += $package['required'] === null ? 1 : 0;
        $lines[] = 'package: ' . AS_PACKAGE . " {$package['version']} installed{$where}";
        if (($options['outdated'] ?? false) === true) {
            $outdated = as_probe('composer-outdated', ['composer', 'outdated', AS_PACKAGE, '--format=json'], $root, 120);
            $data = json_decode($outdated['out'], true);
            $latest = is_array($data) ? (string) ($data['latest'] ?? '') : '';
            if ($outdated['exit'] !== 0 || $latest === '') {
                $lines[] = 'latest: not read (composer outdated exit ' . $outdated['exit'] . ')';
                $detail[] = '- composer outdated: ' . mb_strimwidth(trim($outdated['out']), 0, 400, '…');
            } elseif (ltrim($latest, 'v') !== ltrim($package['version'], 'v')) {
                $todo++;
                $lines[] = "latest: {$latest} — ask whether to upgrade; on yes: composer update " . AS_PACKAGE;
            } else {
                $lines[] = "latest: {$latest} — up to date";
            }
        } else {
            $lines[] = 'newer version: run `php setup.php install --outdated` or `composer outdated ' . AS_PACKAGE . '` (empty output = up to date)';
        }
        $transfers = glob($root . '/src/Generated/Shared/Transfer/AiDev*Transfer.php') ?: [];
        if ($transfers === []) {
            $todo++;
            $lines[] = 'transfers: no AiDev*Transfer.php — run: docker/sdk cli console transfer:generate (success prints only the environment banner)';
        } else {
            $lines[] = 'transfers: ' . count($transfers) . ' AiDev transfer(s) generated';
        }
    }

    // Console wiring.
    $providers = as_providers($root);
    $file = is_string($options['file'] ?? null) ? (string) $options['file'] : null;
    if ($file !== null) {
        $inside = as_inside($root, $file);
        if ($inside === null) {
            fwrite(STDERR, "--file {$file} is not inside the project root (symlinks resolved): nothing written.\n");

            return 2;
        }
        if (!is_file($root . '/' . $inside)) {
            fwrite(STDERR, "--file {$file}: no such file under the project root.\n");

            return 2;
        }
        $target = ['target' => $inside, 'reason' => 'given with --file'];
    } else {
        $target = as_wiring_target($root, $providers);
    }
    $detail[] = '- ConsoleDependencyProvider files: ' . ($providers === [] ? 'none' : implode(', ', $providers));
    $detail[] = '- target: ' . ($target['target'] ?? 'none') . ' — ' . $target['reason'];
    if ($target['target'] === null) {
        $todo++;
        $lines[] = 'consoles: no target — ' . $target['reason'];
    } else {
        $source = (string) file_get_contents($root . '/' . $target['target']);
        $status = as_console_status($source);
        $missing = array_filter($status, static fn (array $s): bool => as_needs_import($s) || !$s['registered']);
        foreach ($status as $console => $s) {
            $imported = $s['imported'] ? 'imported' : ($s['taken'] !== null ? "not imported (the short name is {$s['taken']}: the registration uses the full name)" : 'not imported');
            $detail[] = "- {$console}: {$imported}, " . ($s['registered'] ? 'registered' : 'not registered');
        }
        foreach (array_keys(AS_REMOVED_CONSOLES) as $removed) {
            if (preg_match('/\b' . $removed . '\b/', $source) === 1) {
                $todo++;
                $lines[] = "removed: {$removed} is wired in {$target['target']} — the class is gone since 1.0.0; ask the person to remove the line";
            }
        }
        if ($missing === []) {
            $lines[] = "consoles: {$target['target']} wires McpServerConsole and AiToolSetupConsole — nothing to add ({$target['reason']})";
        } elseif (($options['wire'] ?? false) === true) {
            $result = as_wire($source, $status);
            if ($result['source'] === null) {
                $todo++;
                $lines[] = "consoles: {$target['target']} — {$result['error']}";
            } else {
                file_put_contents($root . '/' . $target['target'], $result['source']);
                $lines[] = "consoles: wired in {$target['target']}: " . count($result['added']) . ' line(s) added (' . $target['reason'] . ')';
                foreach ($result['added'] as $added) {
                    $detail[] = "- added: {$added}";
                }
            }
        } else {
            $todo++;
            $parts = [];
            foreach ($missing as $console => $s) {
                $parts[] = $console . ' (' . implode(', ', array_filter([as_needs_import($s) ? 'import' : null, $s['registered'] ? null : 'registration'])) . ')';
            }
            $lines[] = "consoles: {$target['target']} lacks " . implode(', ', $parts) . ' — run with --wire (' . $target['reason'] . ')';
        }
    }
    $detailPath = as_write_detail($root, 'install', 'Package, transfers and console wiring.', array_merge(array_map(static fn (string $l): string => "- {$l}", $lines), $detail));
    as_print($lines, $detailPath);

    return $todo === 0 ? 0 : 1;
}

// --- mcp -------------------------------------------------------------------------------------------

/** @return array<string, mixed> */
function as_server_entry(string $root, bool $absolute): array
{
    return ['type' => 'stdio', 'command' => $absolute ? $root . '/docker/sdk' : 'docker/sdk', 'args' => ['console', AS_MCP_COMMAND, '-q']];
}

function as_encode_json(mixed $data): string
{
    $json = (string) json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

    return (string) preg_replace_callback('/^( +)/m', static fn (array $m): string => str_repeat(' ', intdiv(strlen($m[1]), 2)), $json) . "\n";
}

/** Whether git ignores a project MCP file, as one line. The script never edits .gitignore. */
function as_ignore_line(string $root, string $file): string
{
    $check = as_probe('git-check-ignore', ['git', 'check-ignore', '-q', '--', $file], $root);

    return match ($check['exit']) {
        0 => "{$file}: git-ignored — the entry stays on this machine; the team gets it only after the ignore rule goes (the person decides)",
        1 => "{$file}: not git-ignored — the file lands in the team's diff",
        default => "{$file}: git-ignore state not read (no git or no repository)",
    };
}

/**
 * @param array<string, string|bool> $options
 */
function as_mode_mcp(string $root, string $harness, array $options): int
{
    $name = is_string($options['name'] ?? null) ? (string) $options['name'] : basename($root);
    $absolute = ($options['absolute'] ?? false) === true;
    $write = $options['write'] ?? null;
    if ($write !== null && !in_array($write, ['project', 'vscode'], true)) {
        fwrite(STDERR, "--write takes project or vscode.\n");

        return 2;
    }
    $lines = [];
    $detail = [];
    $todo = 0;
    $byWrite = 0; // open items that a project entry settles: no user-level entry, or none read
    $cli = AS_HARNESSES[$harness]['cli'];
    $lines[] = "server name: {$name}" . (isset($options['name']) ? '' : ' (the project folder name)');
    if ($cli !== null) {
        $user = as_user_mcp($root, $harness);
        $command = $cli . ' mcp add ' . as_shell_quote($name) . ' -- ' . as_shell_quote($root . '/docker/sdk') . ' console ' . AS_MCP_COMMAND . ' -q';
        if (!$user['checked']) {
            $todo++;
            $byWrite++;
            $lines[] = "user level: not checked ({$user['reason']})";
        } elseif (isset($user['entries'][$name])) {
            $entry = $user['entries'][$name];
            $todo += $entry['status'] === 'failing' ? 1 : 0;
            $noQuiet = preg_match('/(^|\s)-q(\s|$)/', $entry['command']) !== 1;
            $lines[] = "user level: {$name} " . as_status_text($entry['status']) . match (true) {
                $entry['status'] === 'connected' => ' — registered and reachable, nothing to add',
                $entry['status'] === 'failing' => ' — do not re-register now; verify decides after Step 4',
                default => '',
            };
            if ($noQuiet) {
                $todo++;
                $lines[] = "user level: the entry has no -q, so the console banner breaks the MCP handshake — ask, then: {$cli} mcp remove " . as_shell_quote($name) . " and: {$command}";
            }
            $detail[] = as_entry_detail($name, $entry);
        } else {
            $todo++;
            $byWrite++;
            $lines[] = "user level: no entry — to register for this developer only, run: {$command}";
        }
        foreach ($user['entries'] as $other => $entry) {
            if ($other !== $name && str_contains($entry['command'], AS_MCP_COMMAND) && str_contains($entry['command'], $root . '/docker/sdk')) {
                $todo++;
                $lines[] = "stale: user-level entry {$other} runs this project's server — ask whether to remove it: {$cli} mcp remove " . as_shell_quote($other);
            }
        }
    } else {
        $lines[] = 'user level: VS Code has no user-level command — use .vscode/mcp.json (--write vscode)';
    }
    $files = as_project_mcp($root);
    $wanted = as_server_entry($root, $absolute);
    foreach ($files as $file => $state) {
        if (!$state['valid']) {
            $todo++;
            $lines[] = "{$file}: does not parse as JSON — fix it before any write";
            continue;
        }
        foreach ($state['entries'] as $entryName => $server) {
            if (as_runs_ai_dev($server)) {
                $same = $entryName === $name;
                $lines[] = "{$file}: {$entryName}" . ($same ? '' : ' — another name for this server: ask whether to remove it');
                $todo += $same ? 0 : 1;
                if (!in_array('-q', array_map('strval', (array) ($server['args'] ?? [])), true)) {
                    $todo++;
                    $lines[] = "{$file}: {$entryName} has no -q argument";
                }
            }
        }
    }
    if ($write !== null) {
        $file = $write === 'project' ? '.mcp.json' : '.vscode/mcp.json';
        $state = $files[$file];
        if (!$state['valid']) {
            return as_finish_mcp($root, $lines, $detail, 1);
        }
        $path = $root . '/' . $file;
        $original = $state['exists'] ? (string) file_get_contents($path) : '';
        $data = $state['exists'] ? json_decode($original, false) : new stdClass();
        if (!$data instanceof stdClass) {
            $lines[] = "{$file}: not a JSON object — nothing written";

            return as_finish_mcp($root, $lines, $detail, 1);
        }
        $sameBytes = !$state['exists'] || as_encode_json($data) === $original;
        $key = $state['key'];
        if (!isset($data->{$key}) || !$data->{$key} instanceof stdClass) {
            $data->{$key} = new stdClass();
        }
        if (isset($data->{$key}->{$name})) {
            $existing = json_decode((string) json_encode($data->{$key}->{$name}), true);
            $sameEntry = ($existing['command'] ?? null) === $wanted['command'] && ($existing['args'] ?? null) === $wanted['args'];
            $lines[] = $sameEntry ? "{$file}: {$name} already present — nothing written" : "{$file}: {$name} exists with another definition — nothing written; show the person both and ask";

            return as_finish_mcp($root, $lines, $detail, $sameEntry ? $todo - $byWrite : 1);
        }
        if (!$sameBytes) {
            $lines[] = "{$file}: a rewrite would change its format (indent, number forms such as 1.0) — nothing written. Add this entry under \"{$key}\" by hand:";
            $lines[] = '  "' . $name . '": ' . json_encode($wanted, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $detail[] = "- entry to add by hand to {$file}, under \"{$key}\":\n\n```json\n" . trim(as_encode_json([$name => $wanted])) . "\n```";

            return as_finish_mcp($root, $lines, $detail, 1);
        }
        $data->{$key}->{$name} = $wanted;
        @mkdir(dirname($path), 0777, true);
        file_put_contents($path, as_encode_json($data));
        $lines[] = "{$file}: added {$name} (" . count((array) $data->{$key}) . ' server(s) in the file)';
        $lines[] = as_ignore_line($root, $file);
        $others = array_values(array_diff(array_keys((array) $data->{$key}), [$name]));
        $detail[] = "- written {$file}, entry {$name}:\n\n```json\n" . trim(as_encode_json([$name => $wanted])) . "\n```";
        $detail[] = '- other entries kept as they were (not copied here): ' . ($others === [] ? 'none' : implode(', ', $others));

        return as_finish_mcp($root, $lines, $detail, $todo - $byWrite);
    }
    $lines[] = 'project scope: --write project adds to .mcp.json (both CLIs), --write vscode to .vscode/mcp.json; ask first';
    $lines[] = as_ignore_line($root, $harness === 'vscode' ? '.vscode/mcp.json' : '.mcp.json');
    $detail[] = "- planned entry for {$name}:\n\n```json\n" . trim(as_encode_json([$name => $wanted])) . "\n```";

    return as_finish_mcp($root, $lines, $detail, $todo === 0 ? 0 : 1);
}

/**
 * @param list<string> $lines
 * @param list<string> $detail
 */
function as_finish_mcp(string $root, array $lines, array $detail, int $exit): int
{
    $detailPath = as_write_detail($root, 'mcp', 'MCP registration.', array_merge(array_map(static fn (string $l): string => "- {$l}", $lines), $detail));
    as_print($lines, $detailPath);

    return $exit === 0 ? 0 : 1;
}

// --- verify ----------------------------------------------------------------------------------------

/**
 * @param array<string, string|bool> $options
 */
function as_mode_verify(string $root, string $harness, array $options): int
{
    $name = is_string($options['name'] ?? null) ? (string) $options['name'] : basename($root);
    $lines = [];
    $detail = [];
    $problems = 0;
    if (!is_file($root . '/docker/sdk')) {
        $problems++;
        $lines[] = 'consoles: no docker/sdk — not checked';
    } else {
        $console = as_probe('sdk-console', [$root . '/docker/sdk', 'cli', 'console'], $root, AS_CONSOLE_TIMEOUT);
        preg_match_all('/^\s*(ai-dev:[\w:-]+)/m', $console['out'], $m);
        $found = array_values(array_unique($m[1]));
        sort($found);
        if ($console['exit'] !== 0 && $found === []) {
            $problems++;
            $lines[] = "consoles: docker/sdk cli console failed (exit {$console['exit']}) — is the environment up?";
            $detail[] = '- docker/sdk cli console: ' . mb_strimwidth(trim($console['out']), 0, 600, '…');
        } else {
            $missing = array_diff(AS_EXPECTED_COMMANDS, $found);
            $extra = array_diff($found, AS_EXPECTED_COMMANDS);
            $problems += count($missing) + count($extra);
            $lines[] = 'consoles: ' . ($found === [] ? 'no ai-dev:* command' : implode(', ', $found)) . ($missing === [] && $extra === [] ? ' — ok' : '');
            if ($missing !== []) {
                $lines[] = 'consoles: missing ' . implode(', ', $missing) . ' — check the wiring (install) and that the package is installed';
            }
            foreach (array_intersect(AS_REMOVED_CONSOLES, $extra) as $command) {
                $lines[] = "consoles: {$command} is wired (removed in 1.0.0) — ask whether to remove it";
            }
        }
    }
    $cli = AS_HARNESSES[$harness]['cli'];
    $registered = false;
    if ($cli !== null) {
        $user = as_user_mcp($root, $harness);
        if (isset($user['entries'][$name])) {
            $registered = true;
            $status = $user['entries'][$name]['status'];
            $ok = in_array($status, ['connected', 'configured'], true);
            $problems += $ok ? 0 : 1;
            $lines[] = "mcp: user-level {$name} " . as_status_text($status) . ($ok ? '' : ' — ask whether to remove and register again; the error is in the detail file');
            $detail[] = as_entry_detail($name, $user['entries'][$name]);
        } elseif (!$user['checked']) {
            $lines[] = "mcp: user level not checked ({$user['reason']})";
        }
    }
    foreach (as_project_mcp($root) as $file => $state) {
        if (!$state['exists']) {
            continue;
        }
        if (!$state['valid']) {
            $problems++;
            $lines[] = "mcp: {$file} does not parse as JSON";
            continue;
        }
        if (isset($state['entries'][$name]) && as_runs_ai_dev($state['entries'][$name])) {
            $registered = true;
            $lines[] = "mcp: {$file} names {$name} — ok (the CLIs list it once a session loaded the file)";
        }
    }
    if (!$registered) {
        $problems++;
        $lines[] = "mcp: no entry {$name} at user level or in a project file";
    }
    $detailPath = as_write_detail($root, 'verify', 'Verification of Steps 1-3.', array_merge(array_map(static fn (string $l): string => "- {$l}", $lines), $detail));
    as_print($lines, $detailPath);

    return $problems === 0 ? 0 : 1;
}

// --- instructions ----------------------------------------------------------------------------------

/**
 * The # and ## sections of a markdown text, fenced code skipped: heading key => section text.
 *
 * @return array<string, string>
 */
function as_sections(string $text): array
{
    $sections = [];
    $current = null;
    $fence = false;
    foreach (preg_split('/(?<=\n)/', $text) ?: [] as $line) {
        if (preg_match('/^\s*(```|~~~)/', $line)) {
            $fence = !$fence;
        }
        if (!$fence && preg_match('/^(#{1,2})\s+(.+?)\s*#*\s*$/', rtrim($line, "\r\n"), $m)) {
            $current = as_heading_key($m[2]);
            $sections[$current] = '';
        }
        if ($current !== null) {
            $sections[$current] .= $line;
        }
    }

    return $sections;
}

function as_heading_key(string $heading): string
{
    return strtolower((string) preg_replace('/\s+/', ' ', trim($heading)));
}

/** @return list<string> */
function as_headings(string $text): array
{
    return array_keys(as_sections($text));
}

/**
 * @param array<string, string|bool> $options
 */
function as_mode_instructions(string $root, string $harness, array $options): int
{
    $composer = as_json_file($root . '/composer.json') ?? [];
    $vendor = (string) ($composer['config']['vendor-dir'] ?? 'vendor');
    $template = rtrim($vendor, '/') . '/' . AS_TEMPLATE;
    if (!is_file($root . '/' . $template)) {
        fwrite(STDERR, "No bundled template at {$template}: install " . AS_PACKAGE . " first (install).\n");

        return 2;
    }
    $bundled = (string) file_get_contents($root . '/' . $template);
    $file = AS_HARNESSES[$harness]['instructions'];
    $path = $root . '/' . $file;
    $apply = $options['apply'] ?? null;
    if ($apply !== null && !in_array($apply, ['copy', 'overwrite', 'merge'], true)) {
        fwrite(STDERR, "--apply takes copy, overwrite or merge.\n");

        return 2;
    }
    $lines = [];
    $detail = ["- source: {$template}", "- target: {$file}"];
    $exists = is_file($path);
    $current = $exists ? (string) file_get_contents($path) : '';
    $head = static fn (string $t): string => implode("\n", array_slice(preg_split('/\r\n|\r|\n/', $t) ?: [], 0, AS_COMPARE_LINES));
    $missing = [];
    if (!$exists) {
        $case = 'absent';
    } elseif ($current === $bundled) {
        $case = 'same';
    } elseif ($head($current) === $head($bundled)) {
        $case = 'bundled';
    } else {
        $case = 'custom';
        $have = as_headings($current);
        foreach (as_sections($bundled) as $key => $text) {
            if (!in_array($key, $have, true)) {
                $missing[$key] = $text;
            }
        }
    }
    $titles = array_map(static fn (string $t): string => trim(strtok($t, "\n") ?: $t), array_values($missing));
    if ($apply === null) {
        $exit = 1;
        if ($case === 'absent') {
            $lines[] = "{$file}: absent — ask to add it from the bundled template; on yes: --apply copy";
        } elseif ($case === 'same') {
            $exit = 0;
            $lines[] = "{$file}: same as the bundled template — nothing to do";
        } elseif ($case === 'bundled') {
            $lines[] = "{$file}: a bundled install (the first " . AS_COMPARE_LINES . ' lines match), the rest differs — ask: overwrite (--apply overwrite) or keep';
        } elseif ($missing === []) {
            $exit = 0;
            $lines[] = "{$file}: custom, and it has every # and ## section of the bundled template — keep it";
        } else {
            $lines[] = "{$file}: custom; " . count($missing) . ' bundled section(s) missing — ask: keep, overwrite (--apply overwrite), or merge (--apply merge, recommended)';
            $lines[] = 'missing: ' . mb_strimwidth(implode(', ', $titles), 0, 300, '…');
        }
        foreach ($titles as $title) {
            $detail[] = "- missing section: {$title}";
        }
        $detailPath = as_write_detail($root, 'instructions', 'Project instructions file against the bundled template.', array_merge(array_map(static fn (string $l): string => "- {$l}", $lines), $detail));
        as_print($lines, $detailPath);

        return $exit;
    }
    if ($apply === 'copy' && $exists) {
        fwrite(STDERR, "{$file} exists: copy adds a missing file only; use --apply overwrite or merge.\n");

        return 2;
    }
    if ($apply === 'merge') {
        if (!$exists) {
            fwrite(STDERR, "{$file} is absent: nothing to merge into; use --apply copy.\n");

            return 2;
        }
        if ($missing === []) {
            $lines[] = "{$file}: nothing to append — every bundled # and ## section is present";
            $detailPath = as_write_detail($root, 'instructions', 'Merge.', array_map(static fn (string $l): string => "- {$l}", $lines));
            as_print($lines, $detailPath);

            return 0;
        }
        $text = rtrim($current, "\n") . "\n\n";
        if (!str_contains($current, AS_MERGE_DIVIDER)) {
            $text .= AS_MERGE_DIVIDER . "\n\n";
        }
        $text .= rtrim(implode('', $missing), "\n") . "\n";
        file_put_contents($path, $text);
        $lines[] = "{$file}: merged — appended " . count($missing) . ' section(s): ' . mb_strimwidth(implode(', ', $titles), 0, 300, '…');
    } else {
        @mkdir(dirname($path), 0777, true);
        file_put_contents($path, $bundled);
        $lines[] = "{$file}: " . ($apply === 'copy' ? 'added' : 'overwritten') . " from {$template}";
    }
    foreach ($titles as $title) {
        $detail[] = "- appended: {$title}";
    }
    $detailPath = as_write_detail($root, 'instructions', 'Project instructions file written.', array_merge(array_map(static fn (string $l): string => "- {$l}", $lines), $detail));
    as_print($lines, $detailPath);

    return 0;
}

// --- main ------------------------------------------------------------------------------------------

/**
 * @param list<string> $argv
 */
function as_main(array $argv): int
{
    $args = array_slice($argv, 1);
    if ($args === [] || array_intersect($args, ['--help', '-h', 'help']) !== []) {
        echo AS_HELP;

        return $args === [] ? 2 : 0;
    }
    $mode = array_shift($args);
    if (!in_array($mode, ['detect', 'install', 'mcp', 'verify', 'instructions'], true)) {
        fwrite(STDERR, "Unknown mode {$mode}. Run: php setup.php --help\n");

        return 2;
    }
    $options = [];
    $valued = ['--harness', '--file', '--name', '--write', '--apply'];
    $flags = ['--wire', '--outdated', '--absolute'];
    for ($i = 0, $n = count($args); $i < $n; $i++) {
        if (in_array($args[$i], $valued, true) && isset($args[$i + 1])) {
            $options[substr($args[$i], 2)] = $args[++$i];
        } elseif (in_array($args[$i], $flags, true)) {
            $options[substr($args[$i], 2)] = true;
        } else {
            fwrite(STDERR, "Unknown argument {$args[$i]}. Run: php setup.php --help\n");

            return 2;
        }
    }
    $root = (string) realpath((string) getcwd());
    if (!is_file($root . '/composer.json')) {
        fwrite(STDERR, "No composer.json in {$root}: run from the project root.\n");

        return 2;
    }
    $harnessOption = is_string($options['harness'] ?? null) ? (string) $options['harness'] : null;
    if ($mode === 'detect') {
        return as_mode_detect($root, $harnessOption);
    }
    if ($mode === 'install') {
        return as_mode_install($root, $options);
    }
    $harness = as_harness_or_fail($harnessOption);
    if ($harness === null) {
        return 2;
    }

    return match ($mode) {
        'mcp' => as_mode_mcp($root, $harness, $options),
        'verify' => as_mode_verify($root, $harness, $options),
        'instructions' => as_mode_instructions($root, $harness, $options),
    };
}

if (realpath($argv[0] ?? '') === __FILE__) {
    exit(as_main($argv));
}

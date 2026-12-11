<?php

/**
 * The mechanical pre-flight of a project start: what the clone is, what the machine can do, and what
 * the developer must do before the boot. It only reads the host: it never changes Docker, never
 * uses sudo, never clones, never deletes. It writes only .ai-dev/preflight-report.md, .ai-dev/.gitignore
 * (`*`, when absent; the project's own .gitignore is not changed) and, in the `baseline` mode, the
 * gate baseline through validate.php.
 *
 * Usage (from the project root):
 *   php preflight.php [--only <check,...>] [--namespace <ns>] [--deploy-file <file>] [--full-detail]
 *   php preflight.php baseline
 *
 * Checks: flavor, state, docker (daemon, this project's containers, volume collision, ports), php,
 * composer (GitHub token, rate limit), disk, platform, remote, sdk (docker/sdk at the .git.docker
 * pin), hosts (/etc/hosts), inventory (regions, stores, manifests, CI jobs), evidence (is the
 * clone already a customized project — the facts, not the decision), baseline (.ai-dev/
 * gate-baseline.json is sound; without it, .ai-dev/preflight-baseline.json). A pin or host name
 * with characters other than letters, digits, `.`, `_` and `-` never goes into a printed command.
 *
 * Each finding goes to one bucket: stop, fix-myself, developer (before boot-and-verify, with the
 * exact command). Facts go to info, checks that cannot run (no network, no git) to "not checked" with
 * the reason. No Docker CLI is a developer finding: the developer installs Docker. Inside a container
 * (/.dockerenv: the Docker PHP fallback) the docker check without a Docker CLI and the hosts check are
 * "not checked". A hosts file that cannot be read is "not checked" too, never every name missing.
 *
 * The report holds at most 20 lines of each detail list and names the rest; --full-detail writes
 * every line.
 *
 * baseline: on an unmodified clone with no state file, runs `validate.php gate --save
 * .ai-dev/gate-baseline.json` and checks the saved file. An existing baseline is checked, never
 * overwritten; with a state file present nothing is captured.
 *
 * Test seam: SPRYKER_PREFLIGHT_PROBES names a JSON file that replaces every host probe
 * (commands, host files, environment, platform). It counts only when AIDEV_HOOK_TEST=1 is set too; see
 * tests/plugins/spryker-ai-dev-sdk/skills/project-starter-wizard/scripts/preflight.test.php.
 *
 * Exit codes: 0 nothing in stop, fix-myself or developer (baseline: sound); 1 findings (baseline:
 * missing or unsound, or not captured); 2 not a project root (no composer.json), or usage.
 */

declare(strict_types=1);

require_once __DIR__ . '/../../spryker-runtime/scripts/deploy-file.php';
require_once __DIR__ . '/local-time.php';

const PC_REPORT = '.ai-dev/preflight-report.md';
const PC_BASELINE = '.ai-dev/gate-baseline.json';
/** The older baseline form (a validate.php preflight report); the gate reads it when no gate baseline exists. */
const PC_PREFLIGHT_BASELINE = '.ai-dev/preflight-baseline.json';
/** A value that may go into a printed command: a tag, commit or host name, nothing a shell reads. */
const PC_SAFE_NAME = '/^[0-9A-Za-z][0-9A-Za-z._-]*$/';
const PC_STATE_FILES = ['.ai-dev/project-setup.md', '.ai-dev/demo-prep.md'];
const PC_PROBE_ENV = 'SPRYKER_PREFLIGHT_PROBES';
const PC_CHECKS = ['flavor', 'state', 'docker', 'php', 'composer', 'disk', 'platform', 'remote', 'sdk', 'hosts', 'inventory', 'evidence', 'baseline'];
const PC_MIN_FREE_GB = 20;
const PC_TIMEOUT = 15;
const PC_LINES_PER_BUCKET = 10;
/** The lines of one detail list in the report, without --full-detail. */
const PC_DETAIL_LINES = 20;
const PC_SDK_REPO = 'https://github.com/spryker/docker-sdk.git';

/** The AI Dev SDK onboarding delta: tracked files the SDK install changes, not a customization. */
const PC_SDK_DELTA = ['composer.json', 'composer.lock', 'ConsoleDependencyProvider.php'];

/** Untracked paths that are tooling, not project data. */
const PC_TOOLING = '#^(\.ai-dev/|\.claude/|\.cursor/|\.windsurf|\.codex/|\.agents/|\.github/(agents|skills|instructions|prompts)/|\.mcp\.json$|AGENTS\.md$|\.idea/|\.vscode/|vendor/|node_modules/|docker/)#';

const PC_BUCKETS = [
    'stop' => 'STOP',
    'fix' => 'FIX MYSELF',
    'developer' => 'DEVELOPER, BEFORE boot-and-verify — the exact command each',
    'info' => 'INFO',
    'not-checked' => 'NOT CHECKED',
    'evidence' => 'EVIDENCE — is this clone already a customized project? (the decision is yours)',
];

const PC_HELP = <<<'HELP'
Usage (from the project root):
  php preflight.php [--only <check,...>] [--namespace <ns>] [--deploy-file <file>] [--full-detail]
  php preflight.php baseline

Checks (all by default; --only picks some): flavor, state, docker, php, composer, disk, platform,
remote, sdk, hosts, inventory, evidence, baseline.
  docker     daemon; this project's containers (by the compose working directory, else the
             namespace); a volume collision on the namespace; other projects on ports 80/443.
             --namespace: check another namespace (the one the interview chose).
  composer   a GitHub token for Composer (presence only, never the value) and the GitHub rate limit.
  sdk        docker/sdk at the .git.docker pin (a tag or a commit).
  hosts      the host names of the deploy file (--deploy-file, default deploy.dev.yml) in /etc/hosts.
  evidence   the facts for "already a customized project?": tracked changes under src/, data/import/,
             config/ beyond the SDK delta, PROJECT_NAMESPACES against HEAD, src/ namespaces, stores,
             untracked data files, recent commits. The decision stays with you.
  baseline   .ai-dev/gate-baseline.json: present, baselineSafe true, no errors, findings in a group.
             Without it, a .ai-dev/preflight-baseline.json (a validate.php preflight report): no
             errors, findings in a group. With a state file, a missing or unsound baseline is INFO.
  sdk, hosts A .git.docker pin or a host name with characters other than letters, digits, `.`, `_`
             and `-` is a DEVELOPER finding without a command.

Output: one line per finding in its bucket — STOP, FIX MYSELF, DEVELOPER (before boot-and-verify, with
the exact command), INFO, NOT CHECKED (with the reason), EVIDENCE. At most 10 lines per bucket; the full
detail is in .ai-dev/preflight-report.md. The report holds at most 20 lines of each detail list (for
example the changed files) and names the count of the rest; --full-detail writes every line.
No Docker CLI is a DEVELOPER finding: the developer installs Docker. Inside a container (/.dockerenv:
the Docker PHP fallback), the docker check without a Docker CLI and the hosts check are NOT CHECKED:
the host's Docker and /etc/hosts are not visible there. A hosts file that cannot be read is NOT
CHECKED too.

baseline  Captures the gate baseline on an unmodified clone: validate.php gate --save
          .ai-dev/gate-baseline.json, then checks the file. Refuses while a state file exists (the
          clone is no longer untouched); never overwrites an existing baseline.

Reads only: no Docker change, no sudo, no clone, no delete.

Exit codes: 0 nothing to stop, fix or ask (baseline: sound); 1 findings (baseline: missing, unsound
or refused); 2 not a project root (no composer.json), or usage.

HELP;

// --- probes (replaceable through SPRYKER_PREFLIGHT_PROBES) -----------------------------------------

/** @return array<string, mixed>|null */
function pc_fixture(): ?array
{
    static $fixture = false;
    if ($fixture === false) {
        $path = getenv(PC_PROBE_ENV);
        $fixture = getenv('AIDEV_HOOK_TEST') === '1' && is_string($path) && $path !== '' && is_file($path) ? (array) json_decode((string) file_get_contents($path), true) : null;
    }

    return $fixture;
}

/**
 * A host command: exit code and output. 127 = the command is not available.
 *
 * @param list<string> $command
 * @return array{exit: int, out: string}
 */
function pc_probe(string $key, array $command, string $cwd): array
{
    $fixture = pc_fixture();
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
    $deadline = microtime(true) + PC_TIMEOUT;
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

            return ['exit' => 124, 'out' => "{$command[0]}: no answer within " . PC_TIMEOUT . ' s'];
        }
        usleep(20000);
    }
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($process);
    $exit = (int) $status['exitcode'];

    return $exit === 127 ? ['exit' => 127, 'out' => "{$command[0]}: not available"] : ['exit' => $exit, 'out' => $out];
}

/** A file outside the project (/etc/hosts, the Composer auth file): its content, or null when it is missing or the read fails. */
function pc_host_file(string $key, string $path): ?string
{
    $fixture = pc_fixture();
    if ($fixture !== null) {
        $value = $fixture['files'][$key] ?? null;

        return is_string($value) ? $value : null;
    }
    $content = is_file($path) && is_readable($path) ? @file_get_contents($path) : false;

    return $content === false ? null : $content;
}

/** True inside a container (/.dockerenv: the Docker PHP fallback), where the host's Docker and /etc/hosts are not visible. */
function pc_in_container(): bool
{
    return pc_host_file('/.dockerenv', '/.dockerenv') !== null;
}

function pc_env(string $name): ?string
{
    $fixture = pc_fixture();
    if ($fixture !== null) {
        $value = $fixture['env'][$name] ?? null;

        return is_string($value) ? $value : null;
    }
    $value = getenv($name);

    return is_string($value) && $value !== '' ? $value : null;
}

/** @return array{os: string, wsl: bool} */
function pc_platform(): array
{
    $fixture = pc_fixture();
    if ($fixture !== null && isset($fixture['platform'])) {
        return ['os' => (string) ($fixture['platform']['os'] ?? 'Linux'), 'wsl' => (bool) ($fixture['platform']['wsl'] ?? false)];
    }
    $version = is_readable('/proc/version') ? (string) file_get_contents('/proc/version') : '';

    return ['os' => PHP_OS_FAMILY, 'wsl' => stripos($version, 'microsoft') !== false];
}

// --- findings ---------------------------------------------------------------------------------------

/**
 * @param list<array{check: string, bucket: string, text: string, commands: list<string>, detail: string}> $findings
 * @param list<string> $commands
 */
function pc_add(array &$findings, string $check, string $bucket, string $text, array $commands = [], string $detail = ''): void
{
    $findings[] = ['check' => $check, 'bucket' => $bucket, 'text' => $text, 'commands' => $commands, 'detail' => $detail];
}

function pc_not_available(array $probe): bool
{
    return $probe['exit'] === 127 || $probe['exit'] === 124;
}

// --- checks -----------------------------------------------------------------------------------------

function pc_check_flavor(string $root, array &$f): void
{
    $composer = json_decode((string) file_get_contents($root . '/composer.json'), true);
    $name = is_array($composer) ? (string) ($composer['name'] ?? '') : '';
    if (str_contains($name, 'b2b') && str_contains($name, 'marketplace')) {
        pc_add($f, 'flavor', 'info', "flavor: b2b-marketplace (composer.json name {$name})");
    } elseif (str_contains($name, 'b2b')) {
        pc_add($f, 'flavor', 'info', "flavor: b2b (composer.json name {$name})");
    } else {
        pc_add($f, 'flavor', 'stop', 'flavor: composer.json name ' . ($name === '' ? '(none)' : $name) . ' is not a b2b or b2b-marketplace demoshop');
    }
}

function pc_check_state(string $root, array &$f): void
{
    $any = false;
    foreach (PC_STATE_FILES as $rel) {
        if (!is_file($root . '/' . $rel)) {
            continue;
        }
        $any = true;
        $confirmed = preg_match('/^answers_confirmed_at\s*:\s*\S+/m', (string) file_get_contents($root . '/' . $rel)) === 1;
        pc_add($f, 'state', 'info', "state: {$rel} exists — an earlier run: resume it (answers_confirmed_at " . ($confirmed ? 'set' : 'missing: the collection restarts') . ')');
    }
    if (!$any) {
        pc_add($f, 'state', 'info', 'state: no state file — a new run');
    }
}

/**
 * @param array<string, mixed>|null $deploy
 */
function pc_check_docker(string $root, ?array $deploy, ?string $namespaceOption, array &$f, ?string $deployProblem = null): void
{
    $version = pc_probe('docker-version', ['docker', '-v'], $root);
    if (pc_not_available($version) && pc_in_container()) {
        pc_add($f, 'docker', 'not-checked', 'docker: the script runs inside a container (the Docker PHP fallback), where the host Docker is not visible');

        return;
    }
    if (pc_not_available($version)) {
        pc_add($f, 'docker', 'developer', 'docker: the Docker CLI is not installed. Ask: install Docker Desktop or OrbStack (macOS), Docker Engine (Linux).');

        return;
    }
    pc_add($f, 'docker', 'info', 'docker: ' . trim(strtok($version['out'], "\n") ?: $version['out']));
    $ps = pc_probe('docker-ps', ['docker', 'ps', '-a', '--format', '{{.Names}}|{{.State}}|{{.Label "com.docker.compose.project"}}|{{.Label "com.docker.compose.project.working_dir"}}|{{.Ports}}'], $root);
    if ($ps['exit'] !== 0) {
        if (stripos($ps['out'], 'Cannot connect to the Docker daemon') !== false || stripos($ps['out'], 'daemon') !== false) {
            pc_add($f, 'docker', 'developer', 'docker: the Docker daemon does not answer. Ask: start Docker Desktop or OrbStack (nothing before the boot needs it).', [], trim($ps['out']));
        } else {
            pc_add($f, 'docker', 'not-checked', 'docker: containers, volumes and ports — docker ps failed: ' . mb_strimwidth(trim($ps['out']), 0, 120, '…'));
        }

        return;
    }
    $namespace = $namespaceOption ?? (is_array($deploy) ? (string) ($deploy['namespace'] ?? '') : '');
    $own = [];
    $foreignOnPorts = [];
    foreach (preg_split('/\r\n|\r|\n/', trim($ps['out'])) ?: [] as $line) {
        if ($line === '') {
            continue;
        }
        [$name, $state, $project, $workDir, $ports] = array_pad(explode('|', $line, 5), 5, '');
        $isOwn = $workDir !== ''
            ? str_starts_with($workDir, $root . '/') || $workDir === $root
            : $namespace !== '' && ($project === $namespace || str_starts_with($name, $namespace . '_'));
        if ($isOwn) {
            $own[] = ['name' => $name, 'state' => $state];
        } elseif ($state === 'running' && preg_match('/:(80|443)->/', $ports) === 1) {
            $foreignOnPorts[] = $name;
        }
    }
    $running = array_filter($own, static fn (array $c): bool => $c['state'] === 'running');
    pc_add($f, 'docker', 'info', $running !== []
        ? 'booted: ' . count($running) . ' running container(s) of this clone — the data changes reach the shop only through clean-data and a re-boot (announce it; it wipes demo data only)'
        : 'booted: no running container of this clone' . ($own !== [] ? ' (' . count($own) . ' stopped)' : ''));
    if ($foreignOnPorts !== []) {
        pc_add($f, 'docker', 'developer', 'ports: another project holds 80/443: ' . implode(', ', $foreignOnPorts) . '. Ask the developer to stop them before the boot:', ['docker stop ' . implode(' ', $foreignOnPorts)]);
    } else {
        pc_add($f, 'docker', 'info', 'ports: no other project publishes 80/443');
    }
    if ($namespace === '') {
        pc_add($f, 'docker', 'not-checked', 'volumes: no namespace (' . ($deployProblem ?? 'the deploy file has no `namespace:`') . '; give --namespace)');

        return;
    }
    $volumes = pc_probe('docker-volumes', ['docker', 'volume', 'ls', '--format', '{{.Name}}'], $root);
    if ($volumes['exit'] !== 0) {
        pc_add($f, 'docker', 'not-checked', 'volumes: docker volume ls failed: ' . mb_strimwidth(trim($volumes['out']), 0, 120, '…'));

        return;
    }
    $hits = array_values(array_filter(preg_split('/\r\n|\r|\n/', trim($volumes['out'])) ?: [], static fn (string $v): bool => str_starts_with($v, $namespace . '_')));
    if ($hits === []) {
        pc_add($f, 'docker', 'info', "volumes: none for namespace {$namespace}");
    } elseif ($own !== []) {
        pc_add($f, 'docker', 'info', 'volumes: ' . count($hits) . " for namespace {$namespace}, with containers of this clone — its own");
    } else {
        pc_add(
            $f,
            'docker',
            'developer',
            'volumes: BLOCKER — ' . count($hits) . " volume(s) {$namespace}_* and no container of this clone: a boot reuses them (foreign read models). Ranked fixes: (1) the developer removes them if stale; (2) override only the deploy `namespace:`; (3) another project name. Command for (1):",
            ['docker volume rm ' . implode(' ', $hits)],
            implode("\n", $hits)
        );
    }
}

function pc_check_php(array &$f): void
{
    pc_add($f, 'php', 'info', 'php: ' . PHP_VERSION . ' on the host');
}

function pc_check_composer(string $root, array &$f): void
{
    $home = pc_env('COMPOSER_HOME');
    $userHome = pc_env('HOME') ?? '';
    $token = false;
    $source = null;
    $auth = pc_env('COMPOSER_AUTH');
    if ($auth !== null) {
        $json = json_decode($auth, true);
        $token = is_array($json) && !empty($json['github-oauth']['github.com']);
        $source = 'COMPOSER_AUTH';
    }
    if (!$token) {
        $paths = array_filter([$home !== null ? $home . '/auth.json' : null, $userHome . '/.composer/auth.json', $userHome . '/.config/composer/auth.json']);
        foreach ($paths as $path) {
            $content = pc_host_file('composer-auth', $path);
            if ($content === null) {
                continue;
            }
            $json = json_decode($content, true);
            if (is_array($json) && !empty($json['github-oauth']['github.com'])) {
                $token = true;
                $source = $path;
                break;
            }
        }
    }
    if ($token) {
        $source = $userHome !== '' && str_starts_with((string) $source, $userHome . '/') ? '~' . substr((string) $source, strlen($userHome)) : $source;
        pc_add($f, 'composer', 'info', "composer: a GitHub token is set ({$source}; value not read out)");
    } else {
        pc_add($f, 'composer', 'developer', 'composer: no GitHub token for Composer — the in-container install (about minute 40) dies on the rate limit or a private package. Ask the developer to add one (they type the token):', ['composer config --global github-oauth.github.com <token>']);
    }
    $rate = pc_probe('github-rate', ['curl', '-s', '-m', '10', 'https://api.github.com/rate_limit'], $root);
    $json = $rate['exit'] === 0 ? json_decode($rate['out'], true) : null;
    if (!is_array($json) || !isset($json['resources']['core']['remaining'])) {
        pc_add($f, 'composer', 'not-checked', 'github rate limit: ' . ($rate['exit'] === 0 ? 'no rate data in the answer' : 'curl exit ' . $rate['exit'] . ' (no network, or no curl)'));

        return;
    }
    $remaining = (int) $json['resources']['core']['remaining'];
    $limit = (int) ($json['resources']['core']['limit'] ?? 0);
    $reset = isset($json['resources']['core']['reset']) ? date('H:i', (int) $json['resources']['core']['reset']) : '?';
    if ($remaining === 0) {
        pc_add($f, 'composer', 'developer', "github rate limit: exhausted (0 of {$limit}, resets at {$reset}) — a token is needed for the boot:", ['composer config --global github-oauth.github.com <token>']);
    } else {
        pc_add($f, 'composer', 'info', "github rate limit: {$remaining} of {$limit} left for this address");
    }
}

function pc_check_disk(string $root, array &$f): void
{
    $df = pc_probe('df', ['df', '-Pk', '/'], $root);
    $lines = preg_split('/\r\n|\r|\n/', trim($df['out'])) ?: [];
    $cols = preg_split('/\s+/', trim($lines[1] ?? '')) ?: [];
    if ($df['exit'] !== 0 || !isset($cols[3]) || !ctype_digit($cols[3])) {
        pc_add($f, 'disk', 'not-checked', 'disk: df -Pk / gave no free space (' . mb_strimwidth(trim($df['out']), 0, 80, '…') . ')');

        return;
    }
    $freeGb = (int) $cols[3] / 1024 / 1024;
    $text = sprintf('disk: %.0f GB free on /', $freeGb);
    if ($freeGb < PC_MIN_FREE_GB) {
        pc_add($f, 'disk', 'developer', $text . ' — a first boot pulls several GB of images and volumes. Ask the developer to free space (never prune for them).');
    } else {
        pc_add($f, 'disk', 'info', $text);
    }
}

function pc_check_platform(array &$f): void
{
    $platform = pc_platform();
    if ($platform['os'] === 'Darwin') {
        pc_add($f, 'platform', 'info', 'platform: macOS (mutagen mounts)');
    } elseif ($platform['os'] === 'Linux' && $platform['wsl']) {
        pc_add($f, 'platform', 'info', 'platform: WSL2 (Linux rules; the hosts file to edit is the Windows one — say so in the close)');
    } elseif ($platform['os'] === 'Linux') {
        pc_add($f, 'platform', 'info', 'platform: Linux (native mounts)');
    } else {
        pc_add($f, 'platform', 'developer', "platform: {$platform['os']} — the boot is not supported from a native Windows shell; the developer runs it inside WSL2:", ['docker/sdk up']);
    }
}

/**
 * Removes the user info (`user:password@`) from every URL in the text, so a token in a remote URL
 * reaches neither the output nor the report. The match runs to the last `@` before the path: a
 * password can hold `@`.
 */
function pc_strip_userinfo(string $text): string
{
    return (string) preg_replace('#\b([a-z][a-z0-9+.-]*://)[^/\s]+@#i', '$1', $text);
}

function pc_check_remote(string $root, array &$f): void
{
    $remote = pc_probe('git-remote', ['git', 'remote', '-v'], $root);
    $remote['out'] = pc_strip_userinfo($remote['out']);
    if ($remote['exit'] !== 0) {
        pc_add($f, 'remote', 'not-checked', 'git remote: ' . mb_strimwidth(trim($remote['out']), 0, 100, '…'));

        return;
    }
    $origin = null;
    foreach (preg_split('/\r\n|\r|\n/', $remote['out']) ?: [] as $line) {
        if (preg_match('/^origin\s+(\S+)/', $line, $m)) {
            $origin = $m[1];
            break;
        }
    }
    if ($origin === null) {
        pc_add($f, 'remote', 'info', 'git remote: no origin');
    } elseif (str_contains($origin, 'spryker-shop/')) {
        pc_add($f, 'remote', 'info', "git remote: origin is the demoshop upstream ({$origin}) — record it; the close summary says to point origin at the customer's repository before a push");
    } else {
        pc_add($f, 'remote', 'info', "git remote: origin {$origin}");
    }
}

function pc_check_sdk(string $root, array &$f): void
{
    $pinFile = $root . '/.git.docker';
    $pin = is_file($pinFile) ? trim((string) file_get_contents($pinFile)) : null;
    $hasSdk = is_file($root . '/docker/sdk');
    if ($pin === null || $pin === '') {
        if ($hasSdk) {
            $tags = pc_probe('sdk-tags', ['git', '-C', 'docker', 'tag', '--points-at', 'HEAD'], $root);
            $tag = $tags['exit'] === 0 ? trim(strtok($tags['out'], "\n") ?: '') : '';
            if ($tag !== '') {
                pc_add($f, 'sdk', 'info', "docker sdk: no .git.docker; docker/ is at tag {$tag} — take it as the pin");

                return;
            }
        }
        pc_add($f, 'sdk', 'developer', 'docker sdk: no .git.docker and no tagged docker/ checkout — ask the developer which Docker SDK version the project targets (never master).');

        return;
    }
    if (preg_match(PC_SAFE_NAME, $pin) !== 1) {
        pc_add($f, 'sdk', 'developer', 'docker sdk: the .git.docker pin is not a tag or commit name (allowed: letters, digits, `.`, `_`, `-`, starting with a letter or digit); no command printed — ask the developer which Docker SDK version the project targets.');

        return;
    }
    $isSha = preg_match('/^[0-9a-f]{40}$/', $pin) === 1;
    $fetch = ["git -C docker fetch --depth 1 origin {$pin}", "git -C docker checkout {$pin}"];
    if (!$hasSdk) {
        pc_add($f, 'sdk', 'fix', "docker sdk: docker/sdk is missing; pin {$pin} (.git.docker, a " . ($isSha ? 'commit' : 'tag') . '). Run, one command each:', array_merge(['git clone ' . PC_SDK_REPO . ' docker'], $fetch));

        return;
    }
    $head = pc_probe('sdk-head', ['git', '-C', 'docker', 'rev-parse', 'HEAD'], $root);
    if ($head['exit'] !== 0) {
        pc_add($f, 'sdk', 'not-checked', "docker sdk: docker/ is not a git checkout, so the pin {$pin} cannot be compared");

        return;
    }
    $headSha = trim($head['out']);
    if ($isSha) {
        $match = str_starts_with($headSha, $pin) || str_starts_with($pin, $headSha);
    } else {
        $tags = pc_probe('sdk-tags', ['git', '-C', 'docker', 'tag', '--points-at', 'HEAD'], $root);
        $match = in_array($pin, preg_split('/\r\n|\r|\n/', trim($tags['out'])) ?: [], true);
    }
    if ($match) {
        pc_add($f, 'sdk', 'info', "docker sdk: docker/ is at the pin {$pin}");
    } else {
        pc_add($f, 'sdk', 'fix', 'docker sdk: docker/ is at ' . substr($headSha, 0, 12) . ", not at the pin {$pin}. Run, one command each:", $fetch);
    }
}

/**
 * The host names a browser needs: the application hosts and the web service hosts of the deploy file.
 *
 * @param array<string, mixed> $deploy
 * @return list<string>
 */
function pc_deploy_hosts(array $deploy): array
{
    $hosts = array_column(df_applications($deploy), 'host');
    foreach (df_services($deploy) as $service) {
        foreach ($service['endpoints'] as $endpoint) {
            if (preg_match('#^https?://([^/:]+)#', $endpoint, $m)) {
                $hosts[] = $m[1];
            }
        }
    }
    $hosts = array_values(array_unique(array_filter($hosts, static fn (string $h): bool => $h !== '' && $h !== 'localhost')));
    sort($hosts);

    return $hosts;
}

/** @param array<string, mixed>|string|null $deploy */
function pc_check_hosts(array|string|null $deploy, string $deployFile, array &$f): void
{
    if (!is_array($deploy)) {
        pc_add($f, 'hosts', 'not-checked', 'hosts: ' . ($deploy === null ? "no {$deployFile}" : $deploy));

        return;
    }
    if (pc_in_container()) {
        pc_add($f, 'hosts', 'not-checked', "hosts: the script runs inside a container (the Docker PHP fallback), where the host's /etc/hosts is not visible");

        return;
    }
    $needed = pc_deploy_hosts($deploy);
    $content = pc_host_file('/etc/hosts', '/etc/hosts');
    if ($content === null) {
        pc_add($f, 'hosts', 'not-checked', 'hosts: /etc/hosts cannot be read');

        return;
    }
    $present = [];
    foreach (preg_split('/\r\n|\r|\n/', $content) ?: [] as $line) {
        $line = trim((string) preg_replace('/#.*$/', '', $line));
        $parts = preg_split('/\s+/', $line) ?: [];
        foreach (array_slice($parts, 1) as $name) {
            $present[strtolower($name)] = true;
        }
    }
    $missing = array_values(array_filter($needed, static fn (string $h): bool => !isset($present[strtolower($h)])));
    $unsafe = array_values(array_filter($missing, static fn (string $h): bool => preg_match(PC_SAFE_NAME, $h) !== 1));
    if ($unsafe !== []) {
        pc_add($f, 'hosts', 'developer', 'hosts: ' . count($unsafe) . " host name(s) of {$deployFile} are not plain host names (allowed: letters, digits, `.`, `_`, `-`); no command printed for them — fix the deploy file first.", [], implode("\n", array_map('json_encode', $unsafe)));
        $missing = array_values(array_diff($missing, $unsafe));
    }
    if ($missing === []) {
        if ($unsafe === []) {
            pc_add($f, 'hosts', 'info', 'hosts: all ' . count($needed) . " host names of {$deployFile} are in /etc/hosts");
        }

        return;
    }
    pc_add(
        $f,
        'hosts',
        'developer',
        'hosts: ' . count($missing) . ' of ' . count($needed) . " host names of {$deployFile} are not in /etc/hosts — lets the browser open the shop; it asks for the computer password once:",
        ['echo "127.0.0.1 ' . implode(' ', $missing) . '" | sudo tee -a /etc/hosts'],
        implode("\n", $missing)
    );
}

/**
 * @return list<string> store names from every store.csv under data/import
 */
function pc_stores(string $root): array
{
    $stores = [];
    if (!is_dir($root . '/data/import')) {
        return [];
    }
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/data/import', FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $file) {
        if ($file->getFilename() !== 'store.csv') {
            continue;
        }
        $handle = fopen($file->getPathname(), 'rb');
        $header = $handle ? fgetcsv($handle, 0, ',', '"', '') : false;
        $column = is_array($header) ? array_search('name', array_map('trim', $header), true) : false;
        while ($handle && $column !== false && ($row = fgetcsv($handle, 0, ',', '"', '')) !== false) {
            if (isset($row[$column]) && trim((string) $row[$column]) !== '') {
                $stores[trim((string) $row[$column])] = true;
            }
        }
        if ($handle) {
            fclose($handle);
        }
    }
    $names = array_keys($stores);
    sort($names);

    return $names;
}

function pc_check_inventory(string $root, array &$f): void
{
    $regions = [];
    foreach (glob($root . '/deploy*.yml') ?: [] as $file) {
        $deploy = df_load($root, basename($file));
        if (!is_array($deploy)) {
            continue;
        }
        foreach ((array) ($deploy['groups'] ?? []) as $group => $config) {
            $regions[(string) (is_array($config) && isset($config['region']) ? $config['region'] : $group)][] = basename($file);
        }
    }
    ksort($regions);
    $regionText = $regions === [] ? 'none found' : implode(', ', array_map(static fn ($r, $files): string => $r . ' (' . count($files) . ' deploy file' . (count($files) === 1 ? '' : 's') . ')', array_keys($regions), $regions));
    pc_add($f, 'inventory', 'info', 'regions: ' . $regionText, [], implode("\n", array_map(static fn ($r, $files): string => $r . ': ' . implode(', ', $files), array_keys($regions), $regions)));
    $manifests = array_map('basename', glob($root . '/data/import/local/full_*.yml') ?: []);
    $installDirs = array_map('basename', array_filter(glob($root . '/config/install/*') ?: [], 'is_dir'));
    pc_add($f, 'inventory', 'info', 'stores: ' . (implode(', ', pc_stores($root)) ?: 'none found') . '; manifests: ' . (implode(', ', $manifests) ?: 'none') . ($installDirs !== [] ? '; config/install: ' . implode(', ', $installDirs) : ''));
    $jobs = [];
    foreach (glob($root . '/.github/workflows/*.y*ml') ?: [] as $workflow) {
        $parsed = df_parse_yaml((string) file_get_contents($workflow));
        $jobs[basename($workflow)] = array_keys((array) ($parsed['jobs'] ?? []));
    }
    pc_add(
        $f,
        'inventory',
        'info',
        'CI: ' . ($jobs === [] ? 'no .github/workflows' : implode('; ', array_map(static fn ($file, $names): string => $file . ' (' . count($names) . ' jobs)', array_keys($jobs), $jobs))),
        [],
        implode("\n", array_map(static fn ($file, $names): string => $file . ': ' . implode(', ', $names), array_keys($jobs), $jobs))
    );
}

/**
 * @return list<string>
 */
function pc_namespaces(string $php): array
{
    if (preg_match('/PROJECT_NAMESPACES\]\s*=\s*\[([^\]]*)\]/', $php, $m) !== 1) {
        return [];
    }
    preg_match_all('/[\'"]([A-Za-z0-9_]+)[\'"]/', $m[1], $names);

    return $names[1];
}

function pc_check_evidence(string $root, array &$f): void
{
    $status = pc_probe('git-status', ['git', 'status', '--porcelain', '--untracked-files=all'], $root);
    if ($status['exit'] !== 0) {
        pc_add($f, 'evidence', 'not-checked', 'evidence: git status failed: ' . mb_strimwidth(trim($status['out']), 0, 100, '…'));

        return;
    }
    $tracked = [];
    $untracked = [];
    foreach (preg_split('/\r\n|\r|\n/', $status['out']) ?: [] as $line) {
        if (strlen($line) < 4) {
            continue;
        }
        $path = trim(substr($line, 3), '"');
        $path = str_contains($path, ' -> ') ? substr($path, strrpos($path, ' -> ') + 4) : $path;
        if (str_starts_with($line, '??')) {
            if (preg_match(PC_TOOLING, $path) !== 1 && (str_starts_with($path, 'data/') || preg_match('/\.(csv|patch|diff)$/', $path) === 1)) {
                $untracked[] = $path;
            }
        } elseif (preg_match('#^(src|data/import|config)/#', $path) === 1 && !in_array(basename($path), PC_SDK_DELTA, true)) {
            $tracked[] = $path;
        }
    }
    pc_add($f, 'evidence', 'evidence', 'tracked changes under src/, data/import/, config/ beyond the SDK delta: ' . ($tracked === [] ? 'none' : count($tracked) . ', e.g. ' . implode(', ', array_slice($tracked, 0, 3))), [], implode("\n", $tracked));
    pc_add($f, 'evidence', 'evidence', 'untracked data, CSV or patch files: ' . ($untracked === [] ? 'none' : count($untracked) . ', e.g. ' . implode(', ', array_slice($untracked, 0, 3))), [], implode("\n", $untracked));

    $config = $root . '/config/Shared/config_default.php';
    $now = is_file($config) ? pc_namespaces((string) file_get_contents($config)) : [];
    $shipped = pc_probe('git-show-config', ['git', 'show', 'HEAD:config/Shared/config_default.php'], $root);
    $head = $shipped['exit'] === 0 ? pc_namespaces($shipped['out']) : null;
    pc_add($f, 'evidence', 'evidence', 'PROJECT_NAMESPACES: ' . (implode(', ', $now) ?: '(not found)') . ($head === null ? ' (HEAD not readable)' : ($head === $now ? ' — as committed in HEAD' : ' — HEAD has ' . (implode(', ', $head) ?: '(none)'))));
    $srcDirs = array_map('basename', array_filter(glob($root . '/src/*') ?: [], 'is_dir'));
    pc_add($f, 'evidence', 'evidence', 'src/ namespaces: ' . (implode(', ', $srcDirs) ?: 'none') . '; stores: ' . (implode(', ', pc_stores($root)) ?: 'none found'));
    $log = pc_probe('git-log', ['git', 'log', '-3', '--date=short', '--format=%h %ad %s'], $root);
    $count = pc_probe('git-count', ['git', 'rev-list', '--count', 'HEAD'], $root);
    if ($log['exit'] === 0) {
        pc_add($f, 'evidence', 'evidence', 'commits: ' . trim($count['out']) . ' in HEAD; latest: ' . mb_strimwidth(str_replace("\n", ' | ', trim($log['out'])), 0, 160, '…'), [], trim($log['out']));
    }
    pc_add($f, 'evidence', 'not-checked', 'real business data (orders, customers beyond the demo seed): needs a database query on a booted clone');
}

/**
 * The verdict on a gate baseline file: null when sound, else what is wrong.
 */
function pc_baseline_problem(string $path): ?string
{
    if (!is_file($path)) {
        return 'missing';
    }
    $json = json_decode((string) file_get_contents($path), true);
    if (!is_array($json)) {
        return 'not a JSON gate report';
    }
    $preflight = ($json['check'] ?? '') === 'preflight';
    if (!$preflight && ($json['baselineSafe'] ?? null) !== true) {
        return 'baselineSafe is not true (the gate could not run its checks)';
    }
    if (($json['errors'] ?? []) !== []) {
        return 'errors: ' . mb_strimwidth((string) json_encode($json['errors']), 0, 120, '…');
    }
    if (pc_baseline_count($json) === 0) {
        return '0 findings in every group — always wrong on an unmodified demoshop (a poisoned baseline)';
    }

    return null;
}

/**
 * The findings a baseline records: gating and warning findings of a gate report, problems and warnings of a preflight report.
 *
 * @param array<string, mixed> $json
 */
function pc_baseline_count(array $json): int
{
    $found = ($json['check'] ?? '') === 'preflight' ? $json['problemCount'] ?? 0 : $json['gatingCount'] ?? 0;

    return (int) $found + (int) ($json['warningCount'] ?? 0);
}

function pc_has_state(string $root): bool
{
    foreach (PC_STATE_FILES as $rel) {
        if (is_file($root . '/' . $rel)) {
            return true;
        }
    }

    return false;
}

function pc_check_baseline(string $root, array &$f): void
{
    $older = !is_file($root . '/' . PC_BASELINE) && is_file($root . '/' . PC_PREFLIGHT_BASELINE);
    $problem = pc_baseline_problem($root . '/' . ($older ? PC_PREFLIGHT_BASELINE : PC_BASELINE));
    if ($problem !== null && $older) {
        $problem = PC_PREFLIGHT_BASELINE . ': ' . $problem;
    }
    if ($problem === null && $older) {
        $json = json_decode((string) file_get_contents($root . '/' . PC_PREFLIGHT_BASELINE), true);
        pc_add($f, 'baseline', 'info', 'gate baseline: sound — ' . PC_PREFLIGHT_BASELINE . ' (' . pc_baseline_count($json) . ' preflight findings recorded; it covers the preflight groups only)');
    } elseif ($problem === null) {
        $json = json_decode((string) file_get_contents($root . '/' . PC_BASELINE), true);
        pc_add($f, 'baseline', 'info', 'gate baseline: sound (' . (int) $json['gatingCount'] . ' gating, ' . (int) $json['warningCount'] . ' warning findings recorded)');
    } elseif (pc_has_state($root)) {
        pc_add($f, 'baseline', 'info', 'gate baseline: ' . $problem . ' — a run is in progress, so the clone is not untouched: do not capture one now; say so');
    } else {
        pc_add($f, 'baseline', 'fix', 'gate baseline: ' . $problem . ' — once the clone is confirmed unmodified, capture it:', ['php ' . __FILE__ . ' baseline']);
    }
}

// --- output -----------------------------------------------------------------------------------------

/**
 * @param list<array{check: string, bucket: string, text: string, commands: list<string>, detail: string}> $findings
 */
function pc_report(array $findings, string $root, string $reportRel, bool $fullDetail = false): string
{
    $counts = array_count_values(array_column($findings, 'bucket'));
    $out = sprintf(
        "preflight: %d stop, %d fix-myself, %d for the developer — detail %s\n",
        $counts['stop'] ?? 0,
        $counts['fix'] ?? 0,
        $counts['developer'] ?? 0,
        $reportRel
    );
    $file = "# Pre-flight report\n\nProject: {$root}\nDate: " . date('Y-m-d H:i:s') . "\n";
    foreach (PC_BUCKETS as $bucket => $title) {
        $items = array_values(array_filter($findings, static fn (array $x): bool => $x['bucket'] === $bucket));
        if ($items === []) {
            continue;
        }
        $out .= $title . "\n";
        $file .= "\n## {$title}\n";
        foreach ($items as $i => $item) {
            $file .= "\n- **{$item['check']}** — {$item['text']}\n";
            foreach ($item['commands'] as $command) {
                $file .= "\n  ```bash\n  {$command}\n  ```\n";
            }
            if ($item['detail'] !== '') {
                $detail = explode("\n", $item['detail']);
                $more = $fullDetail ? 0 : count($detail) - PC_DETAIL_LINES;
                $file .= "\n  ```text\n  " . implode("\n  ", $more > 0 ? array_slice($detail, 0, PC_DETAIL_LINES) : $detail) . "\n  ```\n";
                if ($more > 0) {
                    $file .= "\n  … {$more} more lines: run again with --full-detail\n";
                }
            }
            if ($i >= PC_LINES_PER_BUCKET) {
                continue;
            }
            $out .= '  ' . $item['text'] . "\n";
            foreach ($item['commands'] as $command) {
                $out .= '    ' . $command . "\n";
            }
        }
        if (count($items) > PC_LINES_PER_BUCKET) {
            $out .= '  … ' . (count($items) - PC_LINES_PER_BUCKET) . " more in {$reportRel}\n";
        }
    }
    if (!is_dir($root . '/.ai-dev')) {
        @mkdir($root . '/.ai-dev', 0777, true);
    }
    pc_ignore_ai_dev($root);
    if (@file_put_contents($root . '/' . $reportRel, $file) === false) {
        $out .= "(could not write {$reportRel})\n";
    }

    return $out;
}

/**
 * Writes .ai-dev/.gitignore (`*`) when absent, so git does not track the run files. The project's
 * own .gitignore is not changed; an existing file or a symlink is kept.
 */
function pc_ignore_ai_dev(string $root): void
{
    $file = $root . '/.ai-dev/.gitignore';
    if (is_dir($root . '/.ai-dev') && !is_link($root . '/.ai-dev') && !file_exists($file) && !is_link($file)) {
        @file_put_contents($file, "*\n");
    }
}

function pc_baseline_mode(string $root): int
{
    $path = $root . '/' . PC_BASELINE;
    if (is_file($path)) {
        $problem = pc_baseline_problem($path);
        echo $problem === null
            ? 'gate baseline: ' . PC_BASELINE . " exists and is sound — not overwritten\n"
            : 'gate baseline: ' . PC_BASELINE . " exists and is unsound ({$problem}) — not overwritten. Before any change to the clone: delete it (the run created it), fix what stops the gate, capture again\n";

        return $problem === null ? 0 : 1;
    }
    if (pc_has_state($root)) {
        echo "gate baseline: not captured — a state file exists, so the clone is no longer untouched; a late baseline records this run's changes as shipped state\n";

        return 1;
    }
    $validate = dirname(__DIR__, 2) . '/spryker-import-tools/scripts/validate.php';
    $process = proc_open([PHP_BINARY, $validate, 'gate', '--save', PC_BASELINE], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root);
    if (!is_resource($process)) {
        fwrite(STDERR, "Cannot start validate.php.\n");

        return 2;
    }
    $output = (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exit = proc_close($process);
    $problem = pc_baseline_problem($path);
    $json = json_decode($output, true);
    echo 'ran: php ' . $validate . ' gate --save ' . PC_BASELINE . " (exit {$exit})\n";
    if ($problem === null) {
        $saved = json_decode((string) file_get_contents($path), true);
        echo 'gate baseline: sound — ' . (int) $saved['gatingCount'] . ' gating, ' . (int) $saved['warningCount'] . ' warning findings recorded; every later gate counts only new ones' . "\n";

        return 0;
    }
    echo "gate baseline: {$problem} — not a baseline. Fix what stops the gate" . (is_file($path) ? ', delete ' . PC_BASELINE : '') . ", capture again before any change to the clone\n";
    if (is_array($json) && ($json['errors'] ?? []) !== []) {
        echo 'gate errors: ' . mb_strimwidth((string) json_encode($json['errors'], JSON_UNESCAPED_SLASHES), 0, 300, '…') . "\n";
    }

    return 1;
}

/**
 * @param list<string> $argv
 */
function pc_main(array $argv): int
{
    lt_use_local_timezone();
    $args = array_slice($argv, 1);
    if (array_intersect($args, ['--help', '-h', 'help']) !== []) {
        echo PC_HELP;

        return 0;
    }
    $options = ['deploy-file' => 'deploy.dev.yml'];
    $mode = 'check';
    for ($i = 0, $n = count($args); $i < $n; $i++) {
        if (in_array($args[$i], ['--only', '--namespace', '--deploy-file'], true) && isset($args[$i + 1])) {
            $options[substr($args[$i], 2)] = $args[++$i];
        } elseif ($args[$i] === '--full-detail') {
            $options['full-detail'] = true;
        } elseif ($args[$i] === 'baseline' && $mode === 'check') {
            $mode = 'baseline';
        } else {
            fwrite(STDERR, "Unknown argument {$args[$i]}. Run: php preflight.php --help\n");

            return 2;
        }
    }
    $root = (string) realpath((string) getcwd());
    if (!is_file($root . '/composer.json')) {
        fwrite(STDERR, "No composer.json in {$root}: run from the project root.\n");

        return 2;
    }
    if ($mode === 'baseline') {
        return pc_baseline_mode($root);
    }
    $only = isset($options['only']) ? array_map('trim', explode(',', $options['only'])) : PC_CHECKS;
    $unknown = array_diff($only, PC_CHECKS);
    if ($unknown !== []) {
        fwrite(STDERR, 'Unknown check ' . implode(', ', $unknown) . '. Checks: ' . implode(', ', PC_CHECKS) . "\n");

        return 2;
    }
    $deploy = in_array('docker', $only, true) || in_array('hosts', $only, true) ? df_load($root, $options['deploy-file']) : null;
    $findings = [];
    foreach ($only as $check) {
        match ($check) {
            'flavor' => pc_check_flavor($root, $findings),
            'state' => pc_check_state($root, $findings),
            'docker' => pc_check_docker($root, is_array($deploy) ? $deploy : null, $options['namespace'] ?? null, $findings, is_string($deploy) ? $deploy : ($deploy === null ? "no {$options['deploy-file']}" : null)),
            'php' => pc_check_php($findings),
            'composer' => pc_check_composer($root, $findings),
            'disk' => pc_check_disk($root, $findings),
            'platform' => pc_check_platform($findings),
            'remote' => pc_check_remote($root, $findings),
            'sdk' => pc_check_sdk($root, $findings),
            'hosts' => pc_check_hosts($deploy, $options['deploy-file'], $findings),
            'inventory' => pc_check_inventory($root, $findings),
            'evidence' => pc_check_evidence($root, $findings),
            'baseline' => pc_check_baseline($root, $findings),
        };
    }
    echo pc_report($findings, $root, PC_REPORT, isset($options['full-detail']));
    $blocking = array_filter($findings, static fn (array $x): bool => in_array($x['bucket'], ['stop', 'fix', 'developer'], true));

    return $blocking === [] ? 0 : 1;
}

if (realpath($argv[0] ?? '') === __FILE__) {
    exit(pc_main($argv));
}

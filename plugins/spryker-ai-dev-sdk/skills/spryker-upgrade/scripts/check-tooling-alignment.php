<?php

/**
 * Tooling-alignment detector: compares the project's development tooling with the reference shop of
 * the target release.
 *
 * A module upgrade leaves tooling behind unless it is compared explicitly: the Docker SDK pin, the
 * static-analysis and test packages, and the service versions in the deploy files all move with the
 * release, but nothing in composer's resolution forces them to.
 *
 * Compared:
 *   - composer require / require-dev constraints of the tooling set: phpstan/phpstan and the
 *     PHPStan extensions (phpstan/*, spryker-sdk/phpstan-*), spryker-sdk/evaluator,
 *     spryker/code-sniffer, phpunit/phpunit, codeception/*, and the test-tool pins that move with
 *     Codeception: behat/gherkin, spryker/testify
 *   - .git.docker (Docker SDK pin), and whether the docker/ checkout matches the project's pin. A
 *     commit hash and a tag name are equal when the tag resolves to that commit (in the docker/
 *     checkout, else with `git ls-remote` on its remote); a pin that cannot be resolved is UNKNOWN
 *   - package.json engines.node / engines.npm
 *   - every deploy*.yml of the project that git does not ignore: image.tag, image.node.version,
 *     image.node.npm and services.<name>.engine / .version for search, broker, database,
 *     key_value_store, session, scheduler. A deploy file the reference also has is compared with
 *     that file; any other deploy file with the value all reference deploy files share. A key on
 *     which the reference deploy files disagree is NOT-COMPARED there.
 *
 * Fetch the reference (git clone --branch <tag> / gh) first and pass its directory. The network is
 * used only for `git ls-remote` of a Docker SDK tag.
 *
 * Usage:
 *   php $UP/check-tooling-alignment.php --reference <dir>
 *   php $UP/check-tooling-alignment.php --docker-checkout        # docker/ checkout vs the pin only
 *   php $UP/check-tooling-alignment.php --moved-since <lock>     # packages outside the tooling set that moved
 *
 * Exit 0 aligned, 1 when anything differs or a pin is UNKNOWN, 2 on usage error. `project-only`,
 * `missing-in-project` and `not-compared` rows are informational, except a `.git.docker` the project
 * lacks. --docker-checkout: exit 0 when docker/ is at the pin (or nothing is pinned), else 1. A pin
 * with characters other than letters, digits, `.`, `_` and `-` is a finding without a command.
 * --moved-since: exit 1 when a package outside the tooling set crossed a major, else 0.
 */

declare(strict_types=1);

error_reporting(E_ALL & ~E_DEPRECATED);

const TA_PACKAGE_PATTERN = '#^(phpstan/.+|spryker-sdk/phpstan-.+|spryker-sdk/evaluator|spryker/code-sniffer|phpunit/phpunit|codeception/.+|behat/gherkin|spryker/testify)$#';
const TA_SERVICES = ['search', 'broker', 'database', 'key_value_store', 'session', 'scheduler'];
const TA_DOCKER_SDK_URL = 'https://github.com/spryker/docker-sdk.git';
/** A pin that may go into a printed command: a tag or commit name, nothing a shell reads. */
const TA_PIN_PATTERN = '/^[0-9A-Za-z][0-9A-Za-z._-]*$/';

/**
 * Run git without a shell and without prompts.
 *
 * @param list<string> $args
 *
 * @return array{0: int, 1: string} exit code, stdout
 */
function ta_git(string $dir, array $args): array
{
    $environment = array_merge(getenv(), ['GIT_TERMINAL_PROMPT' => '0', 'GIT_SSH_COMMAND' => 'ssh -o BatchMode=yes']);
    $process = proc_open(array_merge(['git', '-C', $dir], $args), [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $environment);
    if (!is_resource($process)) {
        return [127, ''];
    }
    fclose($pipes[0]);
    $out = (string)stream_get_contents($pipes[1]);
    stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return [proc_close($process), $out];
}

/**
 * The deploy*.yml files of a project, by base name: the ones git ignores (a developer's local
 * deploy file) are listed apart and take no part in any comparison.
 *
 * @return array{files: list<string>, ignored: list<string>}
 */
function ta_project_deploy_files(string $dir): array
{
    $files = array_map('basename', glob($dir . '/deploy*.yml') ?: []);
    sort($files);
    if ($files === []) {
        return ['files' => [], 'ignored' => []];
    }
    [$code, $out] = ta_git($dir, array_merge(['check-ignore', '--'], $files));
    $ignored = $code === 0 ? array_values(array_intersect($files, array_map('trim', explode("\n", trim($out))))) : [];

    return ['files' => array_values(array_diff($files, $ignored)), 'ignored' => $ignored];
}

function ta_is_commit_hash(string $value): bool
{
    return (bool)preg_match('/^[0-9a-f]{7,40}$/', $value);
}

/**
 * The commit a Docker SDK ref (tag, branch or hash) names: from the project's docker/ checkout,
 * else from `git ls-remote` on its origin (the public Docker SDK repository without a checkout).
 * Null when neither can resolve it.
 */
function ta_resolve_docker_ref(string $projectDir, string $ref): ?string
{
    $docker = $projectDir . '/docker';
    $remote = TA_DOCKER_SDK_URL;
    if (file_exists($docker . '/.git')) {
        foreach ([$ref, 'origin/' . $ref] as $revision) {
            [$code, $out] = ta_git($docker, ['rev-parse', '--verify', '--quiet', $revision . '^{commit}']);
            if ($code === 0 && trim($out) !== '') {
                return trim($out);
            }
        }
        [$code, $out] = ta_git($docker, ['remote', 'get-url', 'origin']);
        $remote = $code === 0 && trim($out) !== '' ? trim($out) : $remote;
    }
    if (ta_is_commit_hash($ref)) {
        return strlen($ref) === 40 ? $ref : null;
    }
    [$code, $out] = ta_git($projectDir, ['ls-remote', $remote, 'refs/tags/' . $ref, 'refs/tags/' . $ref . '^{}', 'refs/heads/' . $ref]);
    if ($code !== 0) {
        return null;
    }
    $commits = [];
    foreach (explode("\n", trim($out)) as $line) {
        if (preg_match('/^([0-9a-f]{40})\s+(\S+)$/', $line, $m)) {
            $commits[$m[2]] = $m[1];
        }
    }

    return $commits['refs/tags/' . $ref . '^{}'] ?? $commits['refs/tags/' . $ref] ?? $commits['refs/heads/' . $ref] ?? null;
}

/**
 * Compare two Docker SDK pins: equal text, a hash and its prefix, or a hash and a tag that resolves
 * to it are `same`; two different names or hashes `differs`; a hash and a name that cannot be
 * resolved `unknown`.
 */
function ta_pin_status(string $projectDir, string $project, string $reference): string
{
    if ($project === $reference) {
        return 'same';
    }
    $projectIsHash = ta_is_commit_hash($project);
    $referenceIsHash = ta_is_commit_hash($reference);
    if ($projectIsHash && $referenceIsHash) {
        return str_starts_with($project, $reference) || str_starts_with($reference, $project) ? 'same' : 'differs';
    }
    if (!$projectIsHash && !$referenceIsHash) {
        return 'differs';
    }
    $commit = ta_resolve_docker_ref($projectDir, $projectIsHash ? $reference : $project);
    if ($commit === null) {
        return 'unknown';
    }

    return str_starts_with($commit, $projectIsHash ? $project : $reference) ? 'same' : 'differs';
}

/**
 * The Docker SDK pin of a project: `.git.docker`, else the commit of a `docker` submodule.
 *
 * @return array{pin: string, source: string}|null
 */
function ta_docker_pin(string $projectDir): ?array
{
    $file = is_file($projectDir . '/.git.docker') ? trim((string)file_get_contents($projectDir . '/.git.docker')) : '';
    if ($file !== '') {
        return ['pin' => $file, 'source' => '.git.docker'];
    }
    [$code, $out] = ta_git($projectDir, ['ls-tree', 'HEAD', 'docker']);
    if ($code === 0 && preg_match('/^160000 commit ([0-9a-f]{40})\tdocker$/m', $out, $m)) {
        return ['pin' => $m[1], 'source' => 'submodule'];
    }

    return null;
}

/**
 * The packages of a composer.lock (packages and packages-dev): version and required packages.
 *
 * @return array<string, array{version: string, requires: list<string>}>
 */
function ta_lock_packages(string $lockFile): array
{
    $lock = json_decode((string)file_get_contents($lockFile), true);
    $packages = [];
    foreach (['packages', 'packages-dev'] as $section) {
        foreach (is_array($lock) ? $lock[$section] ?? [] : [] as $package) {
            if (isset($package['name'], $package['version'])) {
                $packages[(string)$package['name']] = ['version' => (string)$package['version'], 'requires' => array_keys($package['require'] ?? [])];
            }
        }
    }

    return $packages;
}

/**
 * The packages the project's code depends on: reachable from the root requirements without passing
 * through a tooling package. A package reached only through the tooling set is a tool dependency.
 *
 * @param list<string> $rootRequires
 * @param array<string, array{version: string, requires: list<string>}> ...$locks
 *
 * @return array<string, true>
 */
function ta_runtime_packages(array $rootRequires, array ...$locks): array
{
    $requires = [];
    foreach ($locks as $lock) {
        foreach ($lock as $name => $package) {
            $requires[$name] = array_merge($requires[$name] ?? [], $package['requires']);
        }
    }
    $runtime = [];
    $queue = array_values(array_filter($rootRequires, static fn(string $name): bool => !preg_match(TA_PACKAGE_PATTERN, $name)));
    while ($queue !== []) {
        $name = array_pop($queue);
        if (isset($runtime[$name]) || !str_contains($name, '/')) {
            continue;
        }
        $runtime[$name] = true;
        foreach ($requires[$name] ?? [] as $dependency) {
            if (!isset($runtime[$dependency]) && !preg_match(TA_PACKAGE_PATTERN, $dependency)) {
                $queue[] = $dependency;
            }
        }
    }

    return $runtime;
}

/**
 * The release line whose change is a major step: the major, or `0.<minor>` below 1.0. Null for a
 * branch version.
 */
function ta_major_line(string $version): ?string
{
    if (!preg_match('/^v?(\d+)\.(\d+)/', $version, $m) || str_contains($version, 'dev')) {
        return null;
    }

    return $m[1] === '0' ? '0.' . $m[2] : $m[1];
}

/**
 * Packages outside the tooling set that differ between two locks. `runtime`: the project's code
 * depends on it; `major`: it crossed a major.
 *
 * @param array<string, array{version: string, requires: list<string>}> $before
 * @param array<string, array{version: string, requires: list<string>}> $after
 * @param array<string, true> $runtime
 *
 * @return list<array{package: string, before: ?string, after: ?string, runtime: bool, major: bool}>
 */
function ta_moved_outside_tooling(array $before, array $after, array $runtime): array
{
    $moved = [];
    $names = array_unique(array_merge(array_keys($before), array_keys($after)));
    sort($names);
    foreach ($names as $name) {
        $old = $before[$name]['version'] ?? null;
        $new = $after[$name]['version'] ?? null;
        if ($old === $new || preg_match(TA_PACKAGE_PATTERN, $name)) {
            continue;
        }
        $oldLine = $old === null ? null : ta_major_line($old);
        $newLine = $new === null ? null : ta_major_line($new);
        $moved[] = [
            'package' => $name,
            'before' => $old,
            'after' => $new,
            'runtime' => isset($runtime[$name]),
            'major' => $oldLine !== null && $newLine !== null && $oldLine !== $newLine,
        ];
    }

    return $moved;
}

/**
 * Tooling package constraints of a composer.json, by package name.
 *
 * @return array<string, array{constraint: string, section: string}>
 */
function ta_tooling_packages(array $composerJson): array
{
    $packages = [];
    foreach (['require', 'require-dev'] as $section) {
        foreach ($composerJson[$section] ?? [] as $name => $constraint) {
            if (is_string($name) && preg_match(TA_PACKAGE_PATTERN, $name)) {
                $packages[$name] = ['constraint' => trim((string)$constraint), 'section' => $section];
            }
        }
    }

    return $packages;
}

/**
 * Scalar values of a YAML document by dotted key path. Handles the block-mapping subset used by
 * deploy files; sequences, anchors and multi-line scalars are skipped.
 *
 * @return array<string, string>
 */
function ta_yaml_scalars(string $yaml): array
{
    $values = [];
    $stack = [];
    foreach (explode("\n", str_replace("\r\n", "\n", $yaml)) as $row) {
        if (trim($row) === '' || preg_match('/^\s*(#|---|\.\.\.)/', $row)) {
            continue;
        }
        if (!preg_match('/^(\s*)([\w.\-]+|"[^"]*"|\'[^\']*\')\s*:(?:\s+(.*))?$/', $row, $m)) {
            continue;
        }
        $indent = strlen($m[1]);
        $key = trim($m[2], '"\'');
        while ($stack !== [] && end($stack)['indent'] >= $indent) {
            array_pop($stack);
        }
        $path = implode('.', array_merge(array_column($stack, 'key'), [$key]));
        $value = trim((string)preg_replace('/\s+#.*$/', '', $m[3] ?? ''));
        if ($value === '' || $value === '|' || $value === '>') {
            $stack[] = ['indent' => $indent, 'key' => $key];

            continue;
        }
        if (!str_starts_with($value, '&') && !str_starts_with($value, '*')) {
            $values[$path] = trim($value, '"\'');
        }
    }

    return $values;
}

/**
 * The compared values of one deploy file.
 *
 * @return array<string, string|null>
 */
function ta_deploy_values(string $yaml): array
{
    $scalars = ta_yaml_scalars($yaml);
    $values = [];
    foreach (['image.tag', 'image.node.version', 'image.node.npm'] as $key) {
        if (isset($scalars[$key])) {
            $values[$key] = $scalars[$key];
        }
    }
    foreach (TA_SERVICES as $service) {
        foreach (['engine', 'version'] as $field) {
            $key = "services.$service.$field";
            if (isset($scalars[$key])) {
                $values[$key] = $scalars[$key];
            }
        }
    }

    return $values;
}

/**
 * The Node and npm versions package.json requires (engines).
 *
 * @return array<string, string>
 */
function ta_package_json_values(string $dir): array
{
    $packageJson = is_file($dir . '/package.json') ? json_decode((string)file_get_contents($dir . '/package.json'), true) : null;
    $values = [];
    foreach (['node', 'npm'] as $engine) {
        if (is_array($packageJson) && is_string($packageJson['engines'][$engine] ?? null)) {
            $values["engines.$engine"] = $packageJson['engines'][$engine];
        }
    }

    return $values;
}

/**
 * The deploy values every reference deploy file that sets them agrees on, and the keys they
 * disagree on.
 *
 * @param array<string, array<string, string>> $valuesByFile
 *
 * @return array{shared: array<string, string>, disagree: list<string>}
 */
function ta_shared_deploy_values(array $valuesByFile): array
{
    $seen = [];
    foreach ($valuesByFile as $values) {
        foreach ($values as $key => $value) {
            $seen[$key][$value] = true;
        }
    }
    $shared = [];
    $disagree = [];
    foreach ($seen as $key => $distinct) {
        if (count($distinct) === 1) {
            $shared[$key] = (string)array_key_first($distinct);
        } else {
            $disagree[] = $key;
        }
    }

    return ['shared' => $shared, 'disagree' => $disagree];
}

/**
 * All comparison rows between a project and a reference directory.
 *
 * @return list<array{group: string, item: string, project: ?string, reference: ?string, status: string}>
 */
function ta_compare(string $projectDir, string $referenceDir): array
{
    $rows = [];
    $row = static function (string $group, string $item, ?string $project, ?string $reference, ?string $status = null) use (&$rows): void {
        $status ??= match (true) {
            $project === $reference => 'same',
            $project === null => 'missing-in-project',
            $reference === null => 'project-only',
            default => 'differs',
        };
        $rows[] = ['group' => $group, 'item' => $item, 'project' => $project, 'reference' => $reference, 'status' => $status];
    };

    $projectPackages = ta_tooling_packages(json_decode((string)file_get_contents($projectDir . '/composer.json'), true) ?: []);
    $referencePackages = ta_tooling_packages(json_decode((string)file_get_contents($referenceDir . '/composer.json'), true) ?: []);
    $names = array_unique(array_merge(array_keys($projectPackages), array_keys($referencePackages)));
    sort($names);
    foreach ($names as $name) {
        $row('composer', $name, $projectPackages[$name]['constraint'] ?? null, $referencePackages[$name]['constraint'] ?? null);
    }

    $readPin = static fn(string $dir): ?string => is_file($dir . '/.git.docker') ? trim((string)file_get_contents($dir . '/.git.docker')) : null;
    $projectPin = $readPin($projectDir);
    $referencePin = $readPin($referenceDir);
    if ($projectPin !== null || $referencePin !== null) {
        $pinStatus = $projectPin !== null && $referencePin !== null ? ta_pin_status($projectDir, $projectPin, $referencePin) : null;
        $row('docker-sdk', '.git.docker', $projectPin, $referencePin, $pinStatus);
    }

    $projectNpm = ta_package_json_values($projectDir);
    $referenceNpm = ta_package_json_values($referenceDir);
    foreach (array_unique(array_merge(array_keys($projectNpm), array_keys($referenceNpm))) as $key) {
        $row('npm', "package.json $key", $projectNpm[$key] ?? null, $referenceNpm[$key] ?? null);
    }

    $referenceValuesByFile = [];
    foreach (glob($referenceDir . '/deploy*.yml') ?: [] as $referenceFile) {
        $referenceValuesByFile[basename($referenceFile)] = ta_deploy_values((string)file_get_contents($referenceFile));
    }
    $referenceShared = ta_shared_deploy_values($referenceValuesByFile);
    foreach (ta_project_deploy_files($projectDir)['files'] as $deployFile) {
        $projectValues = ta_deploy_values((string)file_get_contents($projectDir . '/' . $deployFile));
        if (isset($referenceValuesByFile[$deployFile])) {
            $referenceValues = $referenceValuesByFile[$deployFile];
            foreach (array_unique(array_merge(array_keys($projectValues), array_keys($referenceValues))) as $key) {
                $row('deploy', "$deployFile $key", $projectValues[$key] ?? null, $referenceValues[$key] ?? null);
            }

            continue;
        }
        foreach ($projectValues as $key => $value) {
            if (in_array($key, $referenceShared['disagree'], true)) {
                $row('deploy', "$deployFile $key", $value, null, 'not-compared');
            } elseif (isset($referenceShared['shared'][$key])) {
                $row('deploy', "$deployFile $key *", $value, $referenceShared['shared'][$key]);
            }
        }
    }

    return $rows;
}

/**
 * Whether the docker/ checkout is at the commit the project pins. Null when it cannot be determined.
 */
function ta_docker_checkout_matches(string $projectDir, ?string $pin): ?bool
{
    if ($pin === null || !file_exists($projectDir . '/docker/.git')) {
        return null;
    }
    [$code, $out] = ta_git($projectDir . '/docker', ['rev-parse', '--verify', '--quiet', 'HEAD^{commit}']);
    $head = $code === 0 ? trim($out) : '';
    if ($head === '') {
        return null;
    }
    $pinned = ta_is_commit_hash($pin) ? $pin : ta_resolve_docker_ref($projectDir, $pin);

    return $pinned === null ? null : str_starts_with($head, $pinned);
}

/**
 * Whether a comparison row fails the alignment check.
 *
 * @param array{group: string, item: string, project: ?string, reference: ?string, status: string} $row
 */
function ta_is_failing(array $row): bool
{
    return in_array($row['status'], ['differs', 'unknown'], true) || ($row['status'] === 'missing-in-project' && $row['group'] === 'docker-sdk');
}

/**
 * --docker-checkout: is the docker/ checkout at the commit the project pins?
 */
function ta_check_docker_checkout(string $root): int
{
    $pin = ta_docker_pin($root);
    if ($pin === null) {
        fwrite(STDOUT, "check-tooling-alignment --docker-checkout: OK no .git.docker and no docker submodule: nothing is pinned.\n");

        return 0;
    }
    if (preg_match(TA_PIN_PATTERN, $pin['pin']) !== 1) {
        fwrite(STDOUT, "check-tooling-alignment --docker-checkout: FOUND the {$pin['source']} pin is not a tag or commit name (allowed: letters, digits, `.`, `_`, `-`, starting with a letter or digit). No command printed: write the Docker SDK tag or commit into .git.docker.\n");

        return 1;
    }
    $checkout = $pin['source'] === 'submodule'
        ? 'git submodule update --init docker'
        : sprintf('git -C docker fetch --tags origin && git -C docker checkout %s', $pin['pin']);
    if (!file_exists($root . '/docker/.git')) {
        $clone = $pin['source'] === 'submodule'
            ? $checkout
            : sprintf('git clone %s docker && git -C docker checkout %s', TA_DOCKER_SDK_URL, $pin['pin']);
        fwrite(STDOUT, "check-tooling-alignment --docker-checkout: FOUND docker/ is not checked out.\n  Fix: {$clone}\n");

        return 1;
    }
    $matches = ta_docker_checkout_matches($root, $pin['pin']);
    [, $head] = ta_git($root . '/docker', ['rev-parse', '--short', 'HEAD']);
    $head = trim($head);
    if ($matches === true) {
        fwrite(STDOUT, "check-tooling-alignment --docker-checkout: OK docker/ is at {$head}, the {$pin['source']} pin {$pin['pin']}.\n");

        return 0;
    }
    if ($matches === null) {
        fwrite(STDOUT, "check-tooling-alignment --docker-checkout: FOUND UNKNOWN the {$pin['source']} pin {$pin['pin']} does not resolve in docker/ or on its remote.\n"
            . "  Fix: {$checkout}, then run this check again.\n");

        return 1;
    }
    fwrite(STDOUT, "check-tooling-alignment --docker-checkout: FOUND docker/ is at {$head}, the {$pin['source']} pin is {$pin['pin']}.\n"
        . "  Fix: {$checkout}, before any boot.\n");

    return 1;
}

/**
 * --moved-since <lock>: which packages outside the tooling set did the tooling step move?
 */
function ta_check_moved_since(string $root, string $stateDir, string $beforeLock): int
{
    if (!is_file($beforeLock) || !is_file($root . '/composer.lock')) {
        fwrite(STDERR, "--moved-since needs an existing lock file and the project's composer.lock.\n");

        return 2;
    }
    $before = ta_lock_packages($beforeLock);
    $after = ta_lock_packages($root . '/composer.lock');
    $composerJson = json_decode((string)file_get_contents($root . '/composer.json'), true);
    $rootRequires = is_array($composerJson) ? array_keys(array_merge($composerJson['require'] ?? [], $composerJson['require-dev'] ?? [])) : [];
    $moved = ta_moved_outside_tooling($before, $after, ta_runtime_packages(array_map('strval', $rootRequires), $before, $after));
    $majors = array_values(array_filter($moved, static fn(array $m): bool => $m['runtime'] && $m['major']));
    $runtimeMoved = array_values(array_filter($moved, static fn(array $m): bool => $m['runtime'] && !$m['major']));
    file_put_contents($stateDir . '/tooling-moved-report.json', json_encode([
        'createdAt' => date('c'),
        'before' => $beforeLock,
        'moved' => $moved,
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
    fwrite(STDOUT, sprintf(
        "check-tooling-alignment --moved-since: %s runtime majors %d, runtime minor/patch %d, tool dependencies %d\n",
        $majors === [] ? 'OK' : 'FOUND',
        count($majors),
        count($runtimeMoved),
        count($moved) - count($majors) - count($runtimeMoved)
    ));
    foreach ($majors as $m) {
        fwrite(STDOUT, sprintf("  MAJOR %s %s -> %s\n", $m['package'], $m['before'] ?? '-', $m['after'] ?? '-'));
    }
    foreach (array_slice($runtimeMoved, 0, 10) as $m) {
        fwrite(STDOUT, sprintf("  MOVED %s %s -> %s\n", $m['package'], $m['before'] ?? '-', $m['after'] ?? '-'));
    }
    if (count($runtimeMoved) > 10) {
        fwrite(STDOUT, sprintf("  ... %d more MOVED in tooling-moved-report.json\n", count($runtimeMoved) - 10));
    }
    if ($majors !== []) {
        fwrite(STDOUT, "  For each MAJOR: the project's code depends on it. Before Phase 2: revert the tooling step and run it right after Phase 2. After Phase 2: name it in the report; Phase 3 detects its damage.\n");
    } elseif ($runtimeMoved !== []) {
        fwrite(STDOUT, "  For each MOVED: name it in the tooling commit message and the report; the post-tooling baselines include its change.\n");
    }

    return $majors === [] ? 0 : 1;
}

function ta_main(array $argv): int
{
    require_once __DIR__ . '/bootstrap.php';

    $options = getopt('', ['reference:', 'help', 'docker-checkout', 'moved-since:']) ?: [];
    if (isset($options['help'])) {
        fwrite(STDOUT, "Usage: php check-tooling-alignment.php --reference <reference shop dir> | --docker-checkout | --moved-since <composer.lock copy>\n");

        return 0;
    }
    if (isset($options['docker-checkout'])) {
        return ta_check_docker_checkout(spryker_upgrade_project_root());
    }
    if (is_string($options['moved-since'] ?? null)) {
        $root = spryker_upgrade_project_root();

        return ta_check_moved_since($root, spryker_upgrade_state_dir($root), $options['moved-since']);
    }
    $referenceDir = is_string($options['reference'] ?? null) ? rtrim($options['reference'], '/') : '';
    if ($referenceDir === '' || !is_file($referenceDir . '/composer.json')) {
        fwrite(STDERR, "--reference <dir> is required and must contain the reference shop's composer.json.\n");

        return 2;
    }
    $referenceDir = (string)realpath($referenceDir);

    $root = spryker_upgrade_project_root();
    $stateDir = spryker_upgrade_state_dir($root);
    $reportFile = $stateDir . '/tooling-alignment-report.json';

    $rows = ta_compare($root, $referenceDir);
    $projectPin = ta_docker_pin($root)['pin'] ?? null;
    $checkoutMatches = ta_docker_checkout_matches($root, $projectPin);
    if ($checkoutMatches === false) {
        $rows[] = ['group' => 'docker-sdk', 'item' => 'docker/ checkout', 'project' => 'HEAD', 'reference' => $projectPin, 'status' => 'differs'];
    }
    $ignoredDeploys = ta_project_deploy_files($root)['ignored'];

    $failing = array_values(array_filter($rows, 'ta_is_failing'));
    file_put_contents($reportFile, json_encode([
        'createdAt' => date('c'),
        'reference' => $referenceDir,
        'differences' => count($failing),
        'dockerCheckoutMatchesPin' => $checkoutMatches,
        'ignoredDeployFiles' => $ignoredDeploys,
        'rows' => $rows,
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");

    $printed = array_values(array_filter($rows, static fn(array $r): bool => $r['status'] !== 'same'));
    fwrite(STDOUT, sprintf("Tooling alignment vs reference %s: %d row(s) ok, not listed\n\n", $referenceDir, count($rows) - count($printed)));
    $width = max(array_map(static fn(array $r): int => strlen($r['item']), $printed ?: [['item' => '']])) + 2;
    fwrite(STDOUT, sprintf("  %-11s %-{$width}s %-22s %-22s %s\n", 'group', 'item', 'project', 'reference', 'status'));
    foreach ($printed as $r) {
        fwrite(STDOUT, sprintf(
            "  %-11s %-{$width}s %-22s %-22s %s\n",
            $r['group'],
            $r['item'],
            $r['project'] ?? '-',
            $r['reference'] ?? '-',
            strtoupper($r['status'])
        ));
    }
    fwrite(STDOUT, "\n");
    if ($checkoutMatches === null && $projectPin !== null) {
        fwrite(STDOUT, "  NOTE: could not verify that the docker/ checkout matches the pin: run --docker-checkout.\n");
    }
    if (array_filter($rows, static fn(array $r): bool => str_ends_with($r['item'], ' *')) !== []) {
        fwrite(STDOUT, "  * a deploy file the reference does not have, compared with the value all reference deploy files share.\n");
    }
    if (array_filter($rows, static fn(array $r): bool => $r['status'] === 'not-compared') !== []) {
        fwrite(STDOUT, "  NOT-COMPARED: the reference deploy files disagree on this key. Take the value of the reference file for the same environment.\n");
    }
    if (array_filter($rows, static fn(array $r): bool => $r['status'] === 'unknown') !== []) {
        fwrite(STDOUT, "  UNKNOWN: the commit of the tag could not be resolved (no docker/ checkout with it, no network). Write the reference pin into .git.docker, or resolve the tag and compare.\n");
    }
    if ($ignoredDeploys !== []) {
        fwrite(STDOUT, '  Not compared, ignored by git: ' . implode(', ', $ignoredDeploys) . "\n");
    }
    fwrite(STDOUT, ($failing === []
        ? "OK: tooling matches the reference (PROJECT-ONLY, MISSING-IN-PROJECT and NOT-COMPARED rows are informational).\n"
        : sprintf("%d difference(s): align them with the reference release.\n", count($failing))));

    return $failing === [] ? 0 : 1;
}

if (realpath($argv[0] ?? '') === __FILE__) {
    exit(ta_main($argv));
}

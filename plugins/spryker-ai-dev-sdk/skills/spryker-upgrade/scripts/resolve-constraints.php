<?php

/**
 * Iterative constraint resolver (upgrade blocker: root composer.json pins individual module
 * constraints that the target release group's feature packages cannot satisfy).
 *
 * A Spryker project lists hundreds of individual modules alongside the spryker-feature/*
 * meta-packages. Bumping the feature packages surfaces a wall of composer problems — and fixing
 * them is inherently iterative: each round of bumps reveals the next layer of transitive
 * requirements.
 *
 * This script automates the loop: run `composer update --dry-run`, parse the problems, raise the
 * root constraints to what the dependency tree asks for, repeat until composer resolves or no
 * further progress is possible. Three problem shapes are parsed:
 *   - root conflict: "<pkg> requires <dep> <c> -> found ... but it conflicts with your root
 *     composer.json require (<root c>)" — the root pin of <dep> is raised to <c>;
 *   - conflict rule: "<pkg> <v> conflicts with <dep> <v or c>" — the root pin of <dep> is raised
 *     past the range <pkg> declares in its "conflict" section (from `composer show`);
 *   - cohort: "You can only install one version of a package" — two packages demand different
 *     majors of one dependency; a root-pinned holder of the lower major is raised to its first
 *     release that accepts the higher major (from `composer show`).
 * Third-party packages are raised within their major only; an exact third-party pin and a
 * third-party major stay UNRESOLVED: those are decisions for the developer.
 *
 * composer runs with --dry-run: it resolves and prints the operations, but writes neither
 * composer.lock nor vendor/. Only composer.json changes. A failure after composer printed the lock
 * operations is not a resolution failure.
 *
 * Every bump is recorded in state/constraint-resolution-log.json so the diff is reviewable, and
 * bumps that cross a MAJOR boundary are flagged — those are exactly the packages whose
 * migration guides must be processed (Lane 0), so the log doubles as the guide worklist. The log
 * keeps every problem line of each round; the full composer output of the last round is in
 * state/resolve-constraints-composer.txt.
 *
 * Usage:
 *   php $UP/resolve-constraints.php [--max-rounds=8] [--dry-run] [--only=<glob,glob>]
 *   [--limit N]   bump lines per round and findings printed (default 10, 0 = counts only)
 *
 * --only restricts composer to the listed package globs, leaving every other package at its locked
 * version. Use it when the policy is "upgrade Spryker only, leave third-party alone":
 *   php $UP/resolve-constraints.php --only="spryker/*,spryker-shop/*,spryker-eco/*,spryker-feature/*"
 * A filtered update also side-steps unrelated root blockers (an unsatisfiable third-party pin, a
 * package shadowed by a canonical VCS repo, an advisory-blocked version) that would otherwise abort
 * a full update before any Spryker constraint is even considered.
 *
 * Exit codes: 0 = composer resolved, 1 = unresolved conflicts remain (see report), 2 = usage.
 */

declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

$root = spryker_upgrade_project_root();
$stateDir = spryker_upgrade_state_dir($root);
$logFile = $stateDir . '/constraint-resolution-log.json';
$outputFile = $stateDir . '/resolve-constraints-composer.txt';
$composerFile = $root . '/composer.json';

$maxRounds = 8;
$dryRun = false;
$only = [];
$options = spryker_upgrade_output_options($argv);
foreach (array_slice($argv, 1) as $arg) {
    if (preg_match('/^--max-rounds=(\d+)$/', $arg, $m)) {
        $maxRounds = max(1, (int)$m[1]);
    } elseif (preg_match('/^--only=(.+)$/', $arg, $m)) {
        $only = array_values(array_filter(array_map('trim', explode(',', $m[1]))));
    } elseif ($arg === '--dry-run') {
        $dryRun = true;
    } else {
        fwrite(STDERR, "Unknown argument: $arg\n");
        exit(2);
    }
}

if (!is_dir($stateDir)) {
    mkdir($stateDir, 0775, true);
}

const RESOLVE_PACKAGE = '[a-z0-9_.-]+/[a-z0-9_.-]+';

function isSprykerPackage(string $name): bool
{
    return (bool)preg_match('#^(spryker|spryker-shop|spryker-eco|spryker-feature|spryker-sdk)/#', $name);
}

/**
 * The major of a version: "3" for 3.4.1; "0.19" for 0.19.2, because caret on 0.x is major-locked.
 */
function majorKey(string $version): string
{
    preg_match('/(\d+)(?:\.(\d+))?/', $version, $m);
    $major = (int)($m[1] ?? 0);

    return $major === 0 ? '0.' . (int)($m[2] ?? 0) : (string)$major;
}

/**
 * Composer's caret on a 0.x version is major-locked ("^0.2.1" means >=0.2.1 <0.3.0), so a
 * 0.19 -> 0.20 move is a BREAKING bump even though it looks like a minor. A disjunction counts with
 * its highest alternative ("^6.4 || ^7.4" -> "^7.4.21" crosses no major).
 */
function crossesMajorBoundary(string $from, string $to): bool
{
    return majorKey(highestVersionIn($from) ?? '0') !== majorKey(highestVersionIn($to) ?? '0');
}

/**
 * Pick the highest version mentioned in a composer requirement expression
 * (e.g. "^4.3.0 || ^5.0.0" -> "5.0.0").
 */
function highestVersionIn(string $expression): ?string
{
    $versions = versionsIn($expression);

    return $versions === [] ? null : (string)end($versions);
}

/**
 * @return list<string> the versions of an expression, ascending ("^4.3.0 || ^5.0.0" -> 4.3.0, 5.0.0)
 */
function versionsIn(string $expression): array
{
    if (!preg_match_all('/(\d+\.\d+(?:\.\d+)?|(?<![\d.])\d+(?![\d.]))/', $expression, $m)) {
        return [];
    }
    $versions = $m[1];
    usort($versions, 'version_compare');

    return $versions;
}

/**
 * True when one alternative of a requirement expression accepts the given major key.
 */
function acceptsMajor(string $constraint, string $key): bool
{
    foreach (preg_split('/\s*\|\|?\s*/', $constraint) ?: [] as $alternative) {
        $version = highestVersionIn($alternative);
        if ($version !== null && majorKey($version) === $key) {
            return true;
        }
    }

    return false;
}

function isExactPin(string $constraint): bool
{
    return !preg_match('/[\^~*<>|!]|dev-/', $constraint);
}

/**
 * Runs a FULL composer update with --dry-run, deliberately not a filtered one.
 *
 * A partial update (`composer update "spryker/*"`) re-uses the lock's view of the root
 * requirements, so a constraint you just *removed* from composer.json is still reported as a root
 * conflict — composer will insist "your root composer.json require (^3.0.0)" for a package that is
 * no longer in the file. That produces phantom, unfixable conflicts. A release-group upgrade
 * touches the whole tree anyway, so resolve against the real composer.json every time.
 * --dry-run keeps composer.lock and vendor/ as they are.
 */
function runComposerUpdate(string $root, array $only = []): array
{
    $filter = '';
    foreach ($only as $glob) {
        $filter .= escapeshellarg($glob) . ' ';
    }
    $cmd = 'cd ' . escapeshellarg($root) . ' && composer update ' . $filter
        . '--dry-run --with-all-dependencies --ignore-platform-reqs --no-scripts --no-interaction --no-progress 2>&1';
    $output = [];
    $exitCode = 0;
    exec($cmd, $output, $exitCode);

    return ['exitCode' => $exitCode, 'output' => implode("\n", $output)];
}

/**
 * composer resolved when it printed no problem and either exited 0 or reached the lock operations
 * (a later step failed: a download, a script, an install).
 */
function composerResolved(int $exitCode, string $output): bool
{
    if (str_contains($output, 'could not be resolved') || preg_match('/^\s*Problem \d+\s*$/m', $output)) {
        return false;
    }

    return $exitCode === 0
        || str_contains($output, 'Lock file operations:')
        || str_contains($output, 'Nothing to modify in lock file');
}

/**
 * @return list<string> the "Problem N" headers and their "- " lines, in full
 */
function problemLines(string $output): array
{
    $lines = [];
    $inProblem = false;
    foreach (explode("\n", $output) as $line) {
        if (preg_match('/^\s*Problem \d+\s*$/', $line)) {
            $inProblem = true;
            $lines[] = trim($line);
        } elseif ($inProblem && preg_match('/^\s*- /', $line)) {
            $lines[] = trim($line);
        } elseif (trim($line) === '') {
            $inProblem = false;
        }
    }

    return $lines;
}

/**
 * @return list<list<string>> the "- " lines of each problem, without the "- "
 */
function problemBlocks(string $output): array
{
    $blocks = [];
    $current = null;
    foreach (problemLines($output) as $line) {
        if (str_starts_with($line, 'Problem ')) {
            if ($current !== null) {
                $blocks[] = $current;
            }
            $current = [];
            continue;
        }
        $current[] = substr($line, 2);
    }
    if ($current !== null) {
        $blocks[] = $current;
    }

    return $blocks;
}

/**
 * A demand for a root constraint: the versions it names (ascending), whether it is a disjunction,
 * and where it comes from.
 *
 * @return array{versions: list<string>, flexible: bool, kind: string, reason: string}|null
 */
function demand(string $expression, string $kind, string $reason): ?array
{
    $versions = versionsIn($expression);
    if ($versions === []) {
        return null;
    }

    return ['versions' => $versions, 'flexible' => str_contains($expression, '|'), 'kind' => $kind, 'reason' => $reason];
}

/**
 * A demand can be a DISJUNCTION ("^4.0.0 || ^5.0.0"): the package accepts either major. Taking its
 * highest alternative overshoots the release group when a feature package hard-requires the lower
 * major: the next round then wants to LOWER it and the resolver oscillates. A HARD (single-branch)
 * demand therefore always wins over a disjunction; between equals the higher one wins.
 *
 * @param array<string, array{versions: list<string>, flexible: bool, kind: string, reason: string}> $demands
 * @param array{versions: list<string>, flexible: bool, kind: string, reason: string}|null $demand
 */
function addDemand(array &$demands, string $package, ?array $demand): void
{
    if ($demand === null) {
        return;
    }
    $known = $demands[$package] ?? null;
    if ($known === null || ($known['flexible'] && !$demand['flexible'])) {
        $demands[$package] = $demand;

        return;
    }
    if ($known['flexible'] === $demand['flexible'] && version_compare((string)end($demand['versions']), (string)end($known['versions']), '>')) {
        $demands[$package] = $demand;
    }
}

/**
 * The version a demand asks for, given the current root constraint: a disjunction keeps the
 * current major when one alternative is in it, else its highest alternative.
 *
 * @param array{versions: list<string>, flexible: bool, kind: string, reason: string} $demand
 */
function demandedVersion(array $demand, string $current): string
{
    if ($demand['flexible']) {
        $currentKey = majorKey(highestVersionIn($current) ?? '0');
        $sameMajor = array_values(array_filter($demand['versions'], static fn (string $v): bool => majorKey($v) === $currentKey));
        if ($sameMajor !== []) {
            return (string)end($sameMajor);
        }
    }

    return (string)end($demand['versions']);
}

/**
 * Root conflicts: "<pkg> <v> requires <dep> <c> -> found ... but it conflicts with your root
 * composer.json require (X)". Matches "requires" as well as "require" (a range of versions).
 *
 * @return array<string, array{versions: list<string>, flexible: bool, kind: string, reason: string}>
 */
function parseRootConflicts(string $output): array
{
    $demands = [];
    $pattern = '#requires?\s+(' . RESOLVE_PACKAGE . ')\s+([^\s]+(?:\s*\|\|?\s*[^\s]+)*)\s+-> found .*? but (?:it conflicts|these conflict) with your root '
        . 'composer\.json require \(([^)]+)\)#';

    foreach (explode("\n", $output) as $line) {
        if (preg_match($pattern, $line, $m)) {
            addDemand($demands, $m[1], demand($m[2], 'root', trim($line, " -\t")));
        }
    }

    return $demands;
}

/**
 * Conflict rules: "<declarer> <v> conflicts with <target> <version or constraint>."
 *
 * @return list<array{declarer: string, declarerVersion: string, target: string, spec: string, line: string}>
 */
function parsePackageConflicts(string $output): array
{
    $conflicts = [];
    foreach (problemBlocks($output) as $block) {
        foreach ($block as $line) {
            if (preg_match('#^(' . RESOLVE_PACKAGE . ') (\S+) conflicts with (' . RESOLVE_PACKAGE . ') (.+?)\.$#', $line, $m)) {
                $conflicts[] = ['declarer' => $m[1], 'declarerVersion' => $m[2], 'target' => $m[3], 'spec' => $m[4], 'line' => $line];
            }
        }
    }

    return $conflicts;
}

/**
 * Cohorts: one problem holds "You can only install one version of a package ... <dep>[...]" and two
 * or more "<src> require(s) <dep> <c> -> satisfiable by / found" lines that demand different majors.
 *
 * @return list<array{dep: string, winner: string, winnerConstraint: string, holders: array<string, string>}>
 *         holders: package => the constraint it demands of dep (lower major than the winner)
 */
function parseCohorts(string $output): array
{
    $cohorts = [];
    foreach (problemBlocks($output) as $block) {
        $contested = [];
        $edges = [];
        foreach ($block as $line) {
            if (str_starts_with($line, 'You can only install one version of a package')
                && preg_match_all('#(' . RESOLVE_PACKAGE . ')\[#', $line, $m)) {
                $contested = array_merge($contested, $m[1]);
            } elseif (preg_match('#^(' . RESOLVE_PACKAGE . ')(?:\[[^\]]*\]| \S+) requires? (' . RESOLVE_PACKAGE . ') (.+?) -> (?:satisfiable by|found) #', $line, $m)) {
                $edges[] = ['src' => $m[1], 'dep' => $m[2], 'constraint' => $m[3]];
            }
        }
        foreach (array_unique($contested) as $dep) {
            $byKey = [];
            foreach ($edges as $edge) {
                $version = highestVersionIn($edge['constraint']);
                if ($edge['dep'] === $dep && $version !== null) {
                    $byKey[majorKey($version)][] = $edge;
                }
            }
            if (count($byKey) < 2) {
                continue;
            }
            uksort($byKey, 'version_compare');
            $winner = end($byKey)[0];
            $holders = [];
            foreach (array_slice($byKey, 0, -1, true) as $edgesOfKey) {
                foreach ($edgesOfKey as $edge) {
                    $holders[$edge['src']] = $edge['constraint'];
                }
            }
            $cohorts[] = ['dep' => $dep, 'winner' => $winner['src'], 'winnerConstraint' => $winner['constraint'], 'holders' => $holders];
        }
    }

    return $cohorts;
}

/**
 * `composer show <package> [<version>] --all --format=json`, or null when composer cannot say
 * (offline, unknown package).
 *
 * @return array<string, mixed>|null
 */
function composerShow(string $root, string $package, ?string $version = null): ?array
{
    static $cache = [];
    $key = $package . ' ' . ($version ?? '');
    if (!array_key_exists($key, $cache)) {
        $cmd = 'cd ' . escapeshellarg($root) . ' && composer show ' . escapeshellarg($package)
            . ($version !== null ? ' ' . escapeshellarg($version) : '') . ' --all --format=json --no-interaction 2>/dev/null';
        $out = [];
        $code = 0;
        exec($cmd, $out, $code);
        $data = $code === 0 ? json_decode(implode("\n", $out), true) : null;
        $cache[$key] = is_array($data) ? $data : null;
    }

    return $cache[$key];
}

/**
 * The lowest version above the current constraint whose requirement of $dep accepts $key; checks
 * the newest release of each major, then the first release of the major it picked.
 */
function holderVersionAccepting(string $root, string $holder, string $current, string $dep, string $key): ?string
{
    $versions = array_values(array_filter(
        array_map(static fn (string $v): string => ltrim($v, 'v'), (array)(composerShow($root, $holder)['versions'] ?? [])),
        static fn (string $v): bool => (bool)preg_match('/^\d+(\.\d+)*$/', $v) && version_compare($v, highestVersionIn($current) ?? '0', '>')
    ));
    usort($versions, 'version_compare');
    $groups = [];
    foreach ($versions as $version) {
        $groups[majorKey($version)][] = $version;
    }
    $accepts = static function (string $version) use ($root, $holder, $dep, $key): bool {
        $requires = composerShow($root, $holder, $version)['requires'] ?? null;
        if (!is_array($requires)) {
            return false;
        }

        return !isset($requires[$dep]) || acceptsMajor((string)$requires[$dep], $key);
    };
    foreach (array_slice($groups, 0, 5) as $group) {
        $newest = (string)end($group);
        if (!$accepts($newest)) {
            continue;
        }

        return $group[0] !== $newest && $accepts($group[0]) ? $group[0] : $newest;
    }

    return null;
}

/**
 * The floor a conflict range leaves free: "<1.23.0" -> 1.23.0; null for any other shape.
 */
function conflictFloor(string $spec): ?string
{
    return preg_match('/^<\s*v?(\d+(?:\.\d+){0,2})$/', trim($spec), $m) ? $m[1] : null;
}

function currentConstraint(array $composerJson, string $package): ?string
{
    return $composerJson['require'][$package] ?? $composerJson['require-dev'][$package] ?? null;
}

/**
 * Rewrite one constraint in the raw composer.json text, preserving formatting and key order.
 */
function rewriteConstraint(string $raw, string $package, string $newConstraint): array
{
    $quoted = preg_quote($package, '#');
    $count = 0;
    $updated = preg_replace(
        '#("' . $quoted . '"\s*:\s*")[^"]+(")#',
        '${1}' . $newConstraint . '${2}',
        $raw,
        1,
        $count
    );

    return [$updated ?? $raw, $count > 0];
}

/**
 * Turn the problems of one composer run into demands on root constraints, and notes for the
 * problems no root constraint change can solve.
 *
 * @return array{0: array<string, array{versions: list<string>, flexible: bool, kind: string, reason: string}>, 1: list<array<string, mixed>>}
 */
function collectDemands(string $root, string $output, array $json): array
{
    $demands = parseRootConflicts($output);
    $notes = [];

    foreach (parsePackageConflicts($output) as $conflict) {
        $target = $conflict['target'];
        $current = currentConstraint($json, $target);
        if ($current === null) {
            $notes[] = ['package' => $target, 'from' => null, 'to' => $conflict['spec'], 'applied' => false, 'kind' => 'conflict',
                'note' => sprintf('%s %s conflicts with it and it is not a root requirement: find what holds it (composer why %s)', $conflict['declarer'], $conflict['declarerVersion'], $target)];
            continue;
        }
        $floor = conflictFloor($conflict['spec']);
        if ($floor === null) {
            $declared = composerShow($root, $conflict['declarer'], $conflict['declarerVersion'])['conflicts'][$target] ?? null;
            $floor = is_string($declared) ? conflictFloor($declared) : null;
        }
        if ($floor === null) {
            $notes[] = ['package' => $target, 'from' => $current, 'to' => $conflict['spec'], 'applied' => false, 'kind' => 'conflict',
                'note' => sprintf('%s %s conflicts with it; read the range in its "conflict" section (composer show %s %s --all) and raise the root constraint past it', $conflict['declarer'], $conflict['declarerVersion'], $conflict['declarer'], $conflict['declarerVersion'])];
            continue;
        }
        addDemand($demands, $target, demand('^' . $floor, 'conflict', $conflict['line']));
    }

    foreach (parseCohorts($output) as $cohort) {
        $key = majorKey(highestVersionIn($cohort['winnerConstraint']) ?? '0');
        foreach ($cohort['holders'] as $holder => $holderDemand) {
            $reason = sprintf('cohort %s: %s requires %s, %s requires %s', $cohort['dep'], $cohort['winner'], $cohort['winnerConstraint'], $holder, $holderDemand);
            $current = currentConstraint($json, $holder);
            if (str_starts_with($holder, 'spryker-feature/')) {
                $notes[] = ['package' => $holder, 'from' => $current, 'to' => $cohort['dep'] . ' ' . $cohort['winnerConstraint'], 'applied' => false, 'kind' => 'cohort',
                    'note' => $reason . '; the feature package holds the lower major: the target release decides, so move ' . $cohort['winner'] . ' instead'];
                continue;
            }
            if ($current === null) {
                $notes[] = ['package' => $holder, 'from' => null, 'to' => $cohort['dep'] . ' ' . $cohort['winnerConstraint'], 'applied' => false, 'kind' => 'cohort',
                    'note' => $reason . '; not a root requirement: find the root package that holds it (composer why ' . $holder . ')'];
                continue;
            }
            $version = holderVersionAccepting($root, $holder, $current, $cohort['dep'], $key);
            if ($version === null) {
                $notes[] = ['package' => $holder, 'from' => $current, 'to' => $cohort['dep'] . ' ' . $cohort['winnerConstraint'], 'applied' => false, 'kind' => 'cohort',
                    'note' => $reason . '; composer show names no release of it that accepts ' . $cohort['dep'] . ' ' . $cohort['winnerConstraint']];
                continue;
            }
            addDemand($demands, $holder, demand('^' . $version, 'cohort', $reason));
        }
    }

    return [$demands, $notes];
}

$log = [
    'createdAt' => date('c'),
    'composerOutput' => spryker_upgrade_rel($outputFile, $root),
    'rounds' => [],
    'majorBumps' => [],
    'unpinned' => [],
    'unresolved' => [],
];
$resolved = false;
$lastProblems = [];

/**
 * Constraint history per package. Two failure modes this guards against:
 *  - LOWERING: composer reports whichever demand it hit first, so a naive "set to what the tree
 *    wants" can walk a constraint *down* and undo earlier progress.
 *  - OSCILLATION: when an old cohort of modules demands "^3" and a new one demands "^4", the
 *    greedy per-package loop flips the same constraint back and forth forever. That is the
 *    signature of a cohort that must move together (e.g. the ~20 Angular-20 merchant-portal-gui
 *    modules all pinned to zed-ui ^3 while gui-table 4 needs ^4).
 */
$history = [];

for ($round = 1; $round <= $maxRounds; $round++) {
    printf("=== round %d: running composer update --dry-run ===\n", $round);
    $result = runComposerUpdate($root, $only);
    file_put_contents($outputFile, $result['output'] . "\n");
    $problems = problemLines($result['output']);
    $lastProblems = $problems;

    if (composerResolved($result['exitCode'], $result['output'])) {
        printf("composer resolved successfully in round %d.\n", $round);
        $resolved = true;
        $entry = ['round' => $round, 'status' => 'resolved', 'bumps' => []];
        if ($result['exitCode'] !== 0) {
            $entry['note'] = sprintf('composer exited %d after the resolution; the step that failed is not part of the resolution (see %s)', $result['exitCode'], spryker_upgrade_rel($outputFile, $root));
            echo '  ' . $entry['note'] . "\n";
        }
        $log['rounds'][] = $entry;
        break;
    }

    $raw = (string)file_get_contents($composerFile);
    $json = json_decode($raw, true);
    [$demands, $bumps] = collectDemands($root, $result['output'], is_array($json) ? $json : []);

    if ($demands === [] && $bumps === []) {
        echo "composer failed but no problem could be parsed — manual review needed.\n";
        $lines = array_values(array_filter(
            explode("\n", $result['output']),
            static fn (string $l): bool => trim($l) !== '' && !preg_match('/^\s*\d+\/\d+ \[/', $l)
        ));
        $log['rounds'][] = ['round' => $round, 'status' => 'unparsed-failure', 'problems' => $problems, 'outputTail' => implode("\n", array_slice($lines, -40))];
        $log['unresolved'][] = sprintf('unparsed composer failure — read the problems in the last round and %s', spryker_upgrade_rel($outputFile, $root));
        break;
    }

    foreach ($demands as $package => $demand) {
        $current = currentConstraint($json, $package);
        $wantedVersion = demandedVersion($demand, $current ?? '');
        $newConstraint = '^' . $wantedVersion;
        $base = ['package' => $package, 'from' => $current, 'to' => $newConstraint, 'applied' => false, 'kind' => $demand['kind'], 'reason' => $demand['reason']];
        if ($current === null) {
            // transitive-only package: pinning it here would add a new root requirement
            $bumps[] = $base + ['note' => 'not a root requirement — resolved transitively, no action'];
            continue;
        }
        if ($newConstraint === $current) {
            $bumps[] = $base + ['note' => 'already at requested constraint — a deeper dependency blocks this'];
            continue;
        }

        $currentVersion = highestVersionIn($current) ?? '0';
        $isMajor = crossesMajorBoundary($current, $newConstraint);

        // Never walk a constraint downwards.
        if (version_compare($wantedVersion, $currentVersion, '<')) {
            $bumps[] = $base + ['note' => 'would LOWER the constraint — an old cohort still demands this; needs a cohort bump'];
            $history[$package][] = $newConstraint;
            continue;
        }

        // Oscillation: this exact constraint was already tried for this package before.
        if (in_array($newConstraint, $history[$package] ?? [], true)) {
            $bumps[] = $base + ['note' => 'OSCILLATION — conflicting cohorts demand different majors of this package'];
            continue;
        }

        if (!isSprykerPackage($package) && isExactPin($current)) {
            $bumps[] = $base + ['note' => 'exact third-party pin — a decision for the developer (references/constraints.md)'];
            continue;
        }
        if (!isSprykerPackage($package) && $isMajor) {
            $bumps[] = $base + ['note' => 'third-party major — a decision for the developer (references/constraints.md)'];
            continue;
        }

        $history[$package][] = $newConstraint;
        [$raw, $ok] = rewriteConstraint($raw, $package, $newConstraint);
        $bumps[] = ['applied' => $ok, 'major' => $isMajor] + $base;
        if ($ok && $isMajor) {
            $log['majorBumps'][$package] = ['from' => $current, 'to' => $newConstraint, 'round' => $round];
        }
    }

    $applied = array_filter($bumps, fn ($b) => $b['applied']);
    printf("  %d problem(s) parsed, %d constraint(s) bumped\n", count($bumps), count($applied));
    foreach (array_slice($bumps, 0, $options['limit']) as $b) {
        printf(
            "    %-58s %s -> %s%s%s\n",
            $b['package'],
            $b['from'] ?? '(transitive)',
            $b['to'],
            $b['kind'] === 'root' ? '' : '  (' . $b['kind'] . ')',
            $b['applied'] ? (($b['major'] ?? false) ? '  [MAJOR]' : '') : '  [skipped: ' . ($b['note'] ?? 'no match') . ']'
        );
    }
    if (count($bumps) > $options['limit']) {
        printf("    (%d more in the log)\n", count($bumps) - $options['limit']);
    }

    $log['rounds'][] = ['round' => $round, 'status' => 'bumped', 'bumps' => array_values($bumps), 'problems' => $problems];

    if ($applied === []) {
        echo "  no further progress possible — remaining conflicts need manual decisions.\n";
        foreach ($bumps as $b) {
            $log['unresolved'][] = sprintf(
                '%s: has %s, tree wants %s (%s)',
                $b['package'],
                $b['from'] ?? '(transitive)',
                $b['to'],
                $b['note'] ?? 'constraint could not be rewritten'
            );
        }
        break;
    }

    if ($dryRun) {
        echo "  --dry-run: composer.json not written; stopping after one round.\n";
        break;
    }

    file_put_contents($composerFile, $raw);
}

if (!$resolved && $log['unresolved'] === [] && count($log['rounds']) >= $maxRounds) {
    $log['unresolved'][] = sprintf('hit --max-rounds=%d without resolving', $maxRounds);
}

file_put_contents($logFile, json_encode($log, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");

$findings = [];
foreach ($log['majorBumps'] as $package => $info) {
    $findings[] = spryker_upgrade_finding('MAJOR', sprintf('%s %s -> %s', $package, $info['from'], $info['to']));
}
foreach ($log['unresolved'] as $unresolved) {
    $findings[] = spryker_upgrade_finding('UNRESOLVED', $unresolved);
}
if (!$resolved) {
    foreach ($lastProblems as $problem) {
        if (!str_starts_with($problem, 'Problem ')) {
            $findings[] = spryker_upgrade_finding('PROBLEM', substr($problem, 2));
        }
    }
}
$notes = [];
if ($log['majorBumps'] !== []) {
    $notes[] = 'MAJOR: each bump needs its migration guide processed.';
}
if ($log['unresolved'] !== []) {
    $notes[] = 'UNRESOLVED: manual decisions required. PROBLEM: the composer problem lines of the last round, in full; the whole output is in ' . spryker_upgrade_rel($outputFile, $root) . '.';
}
spryker_upgrade_print_summary(
    'resolve-constraints ' . ($resolved ? '(resolved)' : '(not resolved)'),
    !$resolved,
    ['major bumps applied' => count($log['majorBumps']), 'unresolved' => count($log['unresolved'])],
    $findings,
    $logFile,
    $root,
    $options['limit'],
    $notes
);

exit($resolved ? 0 : 1);

<?php

/**
 * Lock-diff classifier (upgrade process requirement: every MAJOR module bump has a migration
 * guide on docs.spryker.com that MUST be located and followed; NEW packages must go through
 * the developer opt-in gate).
 *
 * Compares composer.lock.before from the state dir (saved in preflight) with the current
 * composer.lock and classifies every spryker* package change:
 *   MAJOR — migration guide mandatory (emits doc-search + GitHub compare/changelog URLs)
 *   MINOR/PATCH — changelog review sufficient
 *   NEW   — feeds the developer opt-in feature gate
 *   REMOVED — must be explained (replaced? dropped?)
 *   FEATURE_RELEASE — a spryker-feature/* metapackage moved to another release group
 *     (202512.0 -> 202610.0). It installs no code and has no migration guide: its modules are
 *     classified on their own lines. Listed apart, never as MAJOR.
 *
 * Usage:
 *   php $UP/list-major-bumps.php          # human output
 *   php $UP/list-major-bumps.php --json   # machine output only
 *   [--limit N]                           # findings printed (default 10, 0 = counts only)
 *
 * Exit code 1 when MAJOR bumps exist (reminder that guides must be processed), 0 otherwise.
 */

declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

$options = spryker_upgrade_output_options($argv);
$root = spryker_upgrade_project_root();
$stateDir = spryker_upgrade_state_dir($root);
$beforeFile = $stateDir . '/composer.lock.before';
$reportFile = $stateDir . '/lock-diff-report.json';

if (!is_file($beforeFile)) {
    fwrite(STDERR, 'No baseline at ' . spryker_upgrade_rel($beforeFile, $root) . " — copy composer.lock there during preflight.\n");
    exit(2);
}

/**
 * @param array<string, true> $metapackages filled with the names of metapackages
 *
 * @return array<string, string> package => version
 */
function lockVersions(string $file, array &$metapackages = []): array
{
    $data = json_decode((string)file_get_contents($file), true);
    $versions = [];
    foreach (array_merge($data['packages'] ?? [], $data['packages-dev'] ?? []) as $pkg) {
        $versions[$pkg['name']] = $pkg['version'];
        if (($pkg['type'] ?? '') === 'metapackage' || str_starts_with($pkg['name'], 'spryker-feature/')) {
            $metapackages[$pkg['name']] = true;
        }
    }

    return $versions;
}

function isSprykerPackage(string $name): bool
{
    return (bool)preg_match('#^(spryker|spryker-shop|spryker-eco|spryker-feature|spryker-sdk)/#', $name);
}

/** @return array{0:int,1:int,2:int} */
function semver(string $version): array
{
    preg_match('/(\d+)(?:\.(\d+))?(?:\.(\d+))?/', $version, $m);

    return [(int)($m[1] ?? 0), (int)($m[2] ?? 0), (int)($m[3] ?? 0)];
}

function moduleName(string $package): string
{
    $short = substr($package, (int)strrpos($package, '/') + 1);

    return str_replace('-', '', ucwords($short, '-'));
}

$metapackages = [];
$before = lockVersions($beforeFile, $metapackages);
$after = lockVersions($root . '/composer.lock', $metapackages);

$major = $minorPatch = $new = $removed = $featureReleases = [];

foreach ($after as $name => $version) {
    if (!isSprykerPackage($name)) {
        continue;
    }
    if (!isset($before[$name])) {
        $new[] = ['package' => $name, 'version' => $version];
        continue;
    }
    if ($before[$name] === $version) {
        continue;
    }
    [$oldMajor] = semver($before[$name]);
    [$newMajor] = semver($version);
    $entry = ['package' => $name, 'from' => $before[$name], 'to' => $version];

    if (isset($metapackages[$name])) {
        $featureReleases[] = $entry;
    } elseif ($newMajor > $oldMajor) {
        $module = moduleName($name);
        $entry += [
            'module' => $module,
            'migrationGuideSearch' => 'https://docs.spryker.com/search?q=' . rawurlencode('migration guide ' . $module),
            'changelog' => sprintf('https://github.com/%s/blob/%s/CHANGELOG.md', $name, ltrim($version, 'v')),
            'compare' => sprintf('https://github.com/%s/compare/%s...%s', $name, ltrim($before[$name], 'v'), ltrim($version, 'v')),
        ];
        $major[] = $entry;
    } else {
        $minorPatch[] = $entry;
    }
}

foreach ($before as $name => $version) {
    if (isSprykerPackage($name) && !isset($after[$name])) {
        $removed[] = ['package' => $name, 'version' => $version];
    }
}

$sort = fn (array &$list) => usort($list, fn ($a, $b) => strcmp($a['package'], $b['package']));
$sort($major);
$sort($minorPatch);
$sort($new);
$sort($removed);
$sort($featureReleases);

$report = [
    'createdAt' => date('c'),
    'major' => $major,
    'featureReleases' => $featureReleases,
    'minorPatch' => $minorPatch,
    'new' => $new,
    'removed' => $removed,
];
if (!is_dir($stateDir)) {
    mkdir($stateDir, 0775, true);
}
file_put_contents($reportFile, json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");

if (in_array('--json', $argv, true)) {
    echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
    exit($major === [] ? 0 : 1);
}

$findings = [];
foreach ($major as $m) {
    $findings[] = spryker_upgrade_finding('MAJOR', sprintf('%s %s -> %s (module %s)', $m['package'], $m['from'], $m['to'], $m['module']));
}
foreach ($new as $n) {
    $findings[] = spryker_upgrade_finding('NEW', $n['package'] . ' ' . $n['version']);
}
foreach ($removed as $r) {
    $findings[] = spryker_upgrade_finding('REMOVED', sprintf('%s (was %s)', $r['package'], $r['version']));
}
$notes = [];
if ($featureReleases !== []) {
    $notes[] = sprintf('FEATURE_RELEASE: %d spryker-feature/* metapackage(s) moved to another release group. They have no migration guide and need no Lane 0 record; the release notes of the release groups cover them (Phase 6). Report key: featureReleases.', count($featureReleases));
}
if ($new !== []) {
    $notes[] = 'NEW: developer opt-in gate before wiring anything. REMOVED: verify each was replaced or dropped on purpose.';
}
spryker_upgrade_print_summary(
    'list-major-bumps',
    $major !== [],
    ['major' => count($major), 'new' => count($new), 'removed' => count($removed), 'minor/patch' => count($minorPatch), 'feature releases' => count($featureReleases)],
    $findings,
    $reportFile,
    $root,
    $options['limit'],
    $notes,
    ['MAJOR' => 'find and follow its migration guide: https://docs.spryker.com/search?q=migration%20guide%20<module>; changelog: https://github.com/<package>/blob/<to version>/CHANGELOG.md'],
    ['MAJOR', 'NEW', 'REMOVED']
);
exit($major === [] ? 0 : 1);

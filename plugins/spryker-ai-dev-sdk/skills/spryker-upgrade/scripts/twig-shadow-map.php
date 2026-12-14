<?php

/**
 * Twig/component shadow-map detector (upgrade use case: project overrides a frontend
 * template/component and the upgrade changed the vendor version of the same file).
 *
 * Covers two shadowing surfaces. The vendor package is resolved by globbing every installed
 * package for the module path under any Spryker namespace (SprykerShop, Spryker, SprykerFeature,
 * SprykerEco), because module code ships from the spryker-shop, spryker, spryker-feature and
 * spryker-eco composer vendors alike:
 *   - Yves themes:        src/Pyz/Yves/<Module>/Theme/<theme>/<rel>
 *                         shadows vendor/<vendor>/<pkg>/src/<Ns>/Yves/<Module>/Theme/default/<rel>
 *   - Zed presentation:   src/Pyz/Zed/<Module>/Presentation/<rel>
 *                         shadows vendor/<vendor>/<pkg>/src/<Ns>/Zed/<Module>/Presentation/<rel>
 *
 * A project-level file fully shadows the vendor file via template resolution — vendor changes
 * never reach the page and can break surrounding code that expects the new markup.
 *
 * Usage:
 *   php $UP/twig-shadow-map.php snapshot   # BEFORE composer update
 *   php $UP/twig-shadow-map.php diff       # AFTER composer update
 *   php $UP/twig-shadow-map.php resolve <project file> --reason <text>   # ported by hand
 *   php $UP/twig-shadow-map.php skip-app <Yves|Zed> --reason <text>     # the project does not run it
 *   [--limit N]                            # findings printed (default 10, 0 = counts only)
 *
 * snapshot: maps every shadowing project file to its vendor counterpart, records the vendor
 *           file hash, copies the vendor file into state/vendor-baseline/ (merge base), and
 *           records the full vendor file listing of every shadowed module scope.
 * diff:     reports (exit 1) every shadowed vendor file that CHANGED or was REMOVED, with a
 *           ready three-way merge command — plus, informationally (no exit-code impact),
 *           NEW vendor files that appeared inside a module scope the project overrides.
 *           A changed file is PORTED, not a conflict, when the three-way merge of the vendor change
 *           into the project file changes nothing. A file marked with `resolve` is RESOLVED while
 *           its vendor file stays as it was when marked. Files of an application marked with
 *           `skip-app` are SKIPPED. PORTED, RESOLVED and SKIPPED do not set exit 1.
 * resolve:  records a project file whose vendor change was ported by hand (a semantic merge, or an
 *           override that extends the core file and whose blocks were checked).
 * skip-app: records an application the project does not run, after the developer confirmed it.
 * Both write twig-shadow-decisions.json. Exit 2: usage, no snapshot, or a file not in the snapshot.
 */

declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

$root = spryker_upgrade_project_root();
$stateDir = spryker_upgrade_state_dir($root);
$mapFile = $stateDir . '/twig-shadow-map.json';
$baselineDir = $stateDir . '/vendor-baseline';
$reportFile = $stateDir . '/twig-conflicts-report.json';
$decisionsFile = $stateDir . '/twig-shadow-decisions.json';

$extensions = ['twig', 'scss', 'ts', 'js', 'css'];

$options = spryker_upgrade_output_options($argv);
$mode = $argv[1] ?? '';
$usage = "Usage: twig-shadow-map.php snapshot|diff | resolve <project file> --reason <text> | skip-app <Yves|Zed> --reason <text>\n";
if (!in_array($mode, ['snapshot', 'diff', 'resolve', 'skip-app'], true)) {
    fwrite(STDERR, $usage);
    exit(2);
}

/**
 * The application (Yves or Zed) of a project or vendor path.
 */
function shadowApp(string $path): string
{
    return preg_match('#(^|/)src/[^/]+/(Yves|Zed)/#', $path, $m) ? $m[2] : '';
}

/**
 * Whether the vendor change is already in the project file: the three-way merge of baseline -> new
 * vendor into the project file returns the project file unchanged and without a conflict.
 */
function shadowChangePorted(string $projectFile, string $baselineFile, string $vendorFile): bool
{
    if (!is_file($baselineFile)) {
        return false;
    }
    $process = proc_open(['git', 'merge-file', '-p', $projectFile, $baselineFile, $vendorFile], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) {
        return false;
    }
    $merged = (string)stream_get_contents($pipes[1]);
    stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return proc_close($process) === 0 && $merged === (string)file_get_contents($projectFile);
}

/**
 * @return array{resolved: array<string, array{vendorHash: string, reason: string}>, skippedApps: array<string, string>}
 */
function shadowDecisions(string $file): array
{
    $data = is_file($file) ? json_decode((string)file_get_contents($file), true) : null;

    return [
        'resolved' => is_array($data['resolved'] ?? null) ? $data['resolved'] : [],
        'skippedApps' => is_array($data['skippedApps'] ?? null) ? $data['skippedApps'] : [],
    ];
}

if (in_array($mode, ['resolve', 'skip-app'], true)) {
    $subject = $argv[2] ?? '';
    $reasonAt = array_search('--reason', $argv, true);
    $reason = $reasonAt === false ? '' : trim((string)($argv[$reasonAt + 1] ?? ''));
    if ($subject === '' || $subject === '--reason' || $reason === '') {
        fwrite(STDERR, $usage);
        exit(2);
    }
    $decisions = shadowDecisions($decisionsFile);
    if ($mode === 'skip-app') {
        if (!in_array($subject, ['Yves', 'Zed'], true)) {
            fwrite(STDERR, "skip-app takes Yves or Zed\n");
            exit(2);
        }
        $decisions['skippedApps'][$subject] = $reason;
        $done = "Recorded: $subject files are skipped";
    } else {
        $snapshot = is_file($mapFile) ? json_decode((string)file_get_contents($mapFile), true) : null;
        $relPath = str_starts_with($subject, $root . '/') ? substr($subject, strlen($root) + 1) : $subject;
        $entry = null;
        foreach ($snapshot['entries'] ?? [] as $candidate) {
            if ($candidate['project'] === $relPath) {
                $entry = $candidate;
            }
        }
        if ($entry === null) {
            fwrite(STDERR, "$relPath is not a shadowing file of the snapshot ($mapFile)\n");
            exit(2);
        }
        $vendorAbs = $root . '/' . $entry['vendor'];
        $decisions['resolved'][$relPath] = ['vendorHash' => is_file($vendorAbs) ? (string)md5_file($vendorAbs) : '', 'reason' => $reason];
        $done = "Recorded: $relPath is resolved while its vendor file stays as it is now";
    }
    ksort($decisions['resolved']);
    file_put_contents($decisionsFile, json_encode($decisions, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
    echo $done . "\n";
    exit(0);
}

/**
 * @return list<string> relative paths under $dir with matching extensions
 */
function listFiles(string $dir, array $extensions): array
{
    if (!is_dir($dir)) {
        return [];
    }
    $files = [];
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)
    );
    foreach ($iterator as $file) {
        if (in_array($file->getExtension(), $extensions, true)) {
            $files[] = substr($file->getPathname(), strlen($dir) + 1);
        }
    }
    sort($files);

    return $files;
}

/**
 * Shadowing scopes: pairs of (project root that shadows, vendor root being shadowed).
 *
 * @return list<array{module: string, projectRoot: string, vendorRoot: string}>
 */
function collectScopes(string $root): array
{
    $scopes = [];

    // Vendor packages ship module code under several namespaces (SprykerShop, Spryker,
    // SprykerEco, SprykerFeature) and several composer vendors (spryker-shop/*, spryker/*,
    // spryker-eco/*, spryker-feature/*). Rather than assuming one mapping, resolve the vendor
    // root for a module by globbing every installed package for the expected suffix path.
    $namespaces = ['SprykerShop', 'Spryker', 'SprykerFeature', 'SprykerEco'];

    /**
     * @return list<string> matching vendor roots, repo-relative
     */
    $resolveVendorRoots = function (string $suffix) use ($root, $namespaces): array {
        $found = [];
        foreach ($namespaces as $ns) {
            // vendor/<composerVendor>/<package>/src/<Ns>/<Layer>/<Module>/<...>
            foreach (glob(sprintf('%s/vendor/*/*/src/%s/%s', $root, $ns, $suffix)) ?: [] as $dir) {
                if (is_dir($dir)) {
                    $found[] = str_replace($root . '/', '', $dir);
                }
            }
        }

        return array_values(array_unique($found));
    };

    // Yves themes: any project theme dir falls back onto the vendor module's Theme/default.
    $yvesDir = $root . '/src/Pyz/Yves';
    if (is_dir($yvesDir)) {
        foreach (new DirectoryIterator($yvesDir) as $moduleDir) {
            if ($moduleDir->isDot() || !$moduleDir->isDir()) {
                continue;
            }
            $module = $moduleDir->getFilename();
            $projectThemeRoot = $moduleDir->getPathname() . '/Theme';
            if (!is_dir($projectThemeRoot)) {
                continue;
            }
            $vendorRoots = $resolveVendorRoots(sprintf('Yves/%s/Theme/default', $module));
            if ($vendorRoots === []) {
                continue; // project-only module — shadows nothing
            }
            foreach (new DirectoryIterator($projectThemeRoot) as $themeDir) {
                if ($themeDir->isDot() || !$themeDir->isDir()) {
                    continue;
                }
                foreach ($vendorRoots as $vendorRoot) {
                    $scopes[] = [
                        'module' => $module,
                        'projectRoot' => str_replace($root . '/', '', $themeDir->getPathname()),
                        'vendorRoot' => $vendorRoot,
                    ];
                }
            }
        }
    }

    // Zed presentation (Backoffice twig, OMS mail templates, ...)
    $zedDir = $root . '/src/Pyz/Zed';
    if (is_dir($zedDir)) {
        foreach (new DirectoryIterator($zedDir) as $moduleDir) {
            if ($moduleDir->isDot() || !$moduleDir->isDir()) {
                continue;
            }
            $module = $moduleDir->getFilename();
            $projectRoot = $moduleDir->getPathname() . '/Presentation';
            if (!is_dir($projectRoot)) {
                continue;
            }
            foreach ($resolveVendorRoots(sprintf('Zed/%s/Presentation', $module)) as $vendorRoot) {
                $scopes[] = [
                    'module' => $module,
                    'projectRoot' => str_replace($root . '/', '', $projectRoot),
                    'vendorRoot' => $vendorRoot,
                ];
            }
        }
    }

    return $scopes;
}

/**
 * @return array{entries: list<array{project: string, vendor: string, hash: string}>,
 *               scopes: array<string, list<string>>}
 */
function buildShadowMap(string $root, array $extensions): array
{
    $entries = [];
    $scopeListings = [];

    foreach (collectScopes($root) as $scope) {
        // Full vendor listing per scope — needed to spot NEW vendor files later.
        $scopeListings[$scope['vendorRoot']] = listFiles($root . '/' . $scope['vendorRoot'], $extensions);

        foreach (listFiles($root . '/' . $scope['projectRoot'], $extensions) as $relPath) {
            $vendorFile = $scope['vendorRoot'] . '/' . $relPath;
            if (!is_file($root . '/' . $vendorFile)) {
                continue; // project-new file, shadows nothing
            }
            $entries[] = [
                'project' => $scope['projectRoot'] . '/' . $relPath,
                'vendor' => $vendorFile,
                'hash' => md5_file($root . '/' . $vendorFile),
            ];
        }
    }

    usort($entries, fn ($a, $b) => strcmp($a['project'], $b['project']));
    ksort($scopeListings);

    return ['entries' => $entries, 'scopes' => $scopeListings];
}

$current = buildShadowMap($root, $extensions);

if ($mode === 'snapshot') {
    if (is_dir($baselineDir)) {
        exec('rm -rf ' . escapeshellarg($baselineDir));
    }
    foreach ($current['entries'] as $entry) {
        $target = $baselineDir . '/' . $entry['vendor'];
        if (!is_dir(dirname($target))) {
            mkdir(dirname($target), 0775, true);
        }
        copy($root . '/' . $entry['vendor'], $target);
    }
    if (!is_dir($stateDir)) {
        mkdir($stateDir, 0775, true);
    }
    file_put_contents($mapFile, json_encode([
        'createdAt' => date('c'),
        'entries' => $current['entries'],
        'scopes' => $current['scopes'],
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");

    spryker_upgrade_print_summary(
        sprintf(
            'twig-shadow-map snapshot (%d project files shadow a vendor counterpart across %d module scopes; vendor copies in %s)',
            count($current['entries']),
            count($current['scopes']),
            spryker_upgrade_rel($baselineDir, $root)
        ),
        false,
        [],
        [],
        $mapFile,
        $root,
        $options['limit']
    );
    exit(0);
}

// diff
if (!is_file($mapFile)) {
    fwrite(STDERR, "No snapshot found at $mapFile — run 'snapshot' before upgrading.\n");
    exit(2);
}

$snapshot = json_decode((string)file_get_contents($mapFile), true);
$decisions = shadowDecisions($decisionsFile);
$conflicts = [];
$settled = [];
$skipped = [];
$info = [];

foreach ($snapshot['entries'] as $entry) {
    if (!is_file($root . '/' . $entry['project'])) {
        continue; // project override was removed meanwhile
    }
    if (isset($decisions['skippedApps'][shadowApp($entry['project'])])) {
        $skipped[] = $entry;
        continue;
    }
    $vendorAbs = $root . '/' . $entry['vendor'];
    $baseline = spryker_upgrade_rel($baselineDir, $root) . '/' . $entry['vendor'];
    $vendorHash = is_file($vendorAbs) ? (string)md5_file($vendorAbs) : '';
    if ($vendorHash === $entry['hash']) {
        continue;
    }
    $type = $vendorHash === '' ? 'VENDOR_FILE_REMOVED' : 'VENDOR_FILE_CHANGED';
    $resolved = $decisions['resolved'][$entry['project']] ?? null;
    if ($resolved !== null && $resolved['vendorHash'] === $vendorHash) {
        $settled[] = $entry + ['type' => 'RESOLVED', 'was' => $type, 'reason' => $resolved['reason']];
        continue;
    }
    if ($type === 'VENDOR_FILE_CHANGED' && shadowChangePorted($root . '/' . $entry['project'], $root . '/' . $baseline, $vendorAbs)) {
        $settled[] = $entry + ['type' => 'PORTED', 'was' => $type, 'reason' => 'the three-way merge of the vendor change changes nothing'];
        continue;
    }

    if ($type === 'VENDOR_FILE_REMOVED') {
        $conflicts[] = $entry + [
            'type' => 'VENDOR_FILE_REMOVED',
            'mergeCommand' => null,
            'detail' => 'The vendor template/component this file shadows was removed or renamed. '
                . 'Check the module changelog/migration guide; the project override may now be fully detached.',
        ];
        continue;
    }

    $conflicts[] = $entry + [
        'type' => 'VENDOR_FILE_CHANGED',
        'mergeCommand' => sprintf('git merge-file -p %s %s %s', $entry['project'], $baseline, $entry['vendor']),
        'detail' => 'Vendor changed this file, but the project override shadows it — '
            . 'the change is NOT active in the shop. Port it via three-way merge.',
    ];
}

// NEW vendor files inside scopes the project overrides (informational: often a template was
// split, or a new sub-component must be referenced by the overridden parent).
foreach ($snapshot['scopes'] ?? [] as $vendorRoot => $oldListing) {
    if (isset($decisions['skippedApps'][shadowApp($vendorRoot)])) {
        continue;
    }
    $newListing = listFiles($root . '/' . $vendorRoot, $extensions);
    foreach (array_diff($newListing, $oldListing) as $added) {
        $info[] = [
            'type' => 'NEW_VENDOR_FILE',
            'vendor' => $vendorRoot . '/' . $added,
            'detail' => 'New vendor file appeared in a module scope the project overrides — '
                . 'check whether overridden templates must reference/include it.',
        ];
    }
}

file_put_contents($reportFile, json_encode([
    'createdAt' => date('c'),
    'conflicts' => $conflicts,
    'settled' => $settled,
    'skippedApps' => $decisions['skippedApps'],
    'skipped' => array_column($skipped, 'project'),
    'info' => $info,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");

$counts = ['VENDOR_FILE_CHANGED' => 0, 'VENDOR_FILE_REMOVED' => 0, 'PORTED' => 0, 'RESOLVED' => 0, 'SKIPPED' => count($skipped)];
foreach (array_merge($conflicts, $settled) as $c) {
    $counts[$c['type']]++;
}
$findings = array_map(
    static fn (array $c): array => spryker_upgrade_finding($c['type'], $c['project'] . ' vendor: ' . $c['vendor']),
    $conflicts
);
foreach ($info as $i) {
    $findings[] = spryker_upgrade_finding('NEW_VENDOR_FILE', $i['vendor']);
}
$actions = [
    'VENDOR_FILE_CHANGED' => sprintf('port the vendor change with a three-way merge: git merge-file -p <project file> %s/<vendor file> <vendor file>; a port by hand: twig-shadow-map.php resolve <project file> --reason <text>', spryker_upgrade_rel($baselineDir, $root)),
    'VENDOR_FILE_REMOVED' => 'the vendor file is gone: see the module changelog; when the override is re-pointed or dropped: twig-shadow-map.php resolve <project file> --reason <text>',
    'NEW_VENDOR_FILE' => 'informational: check whether the overridden templates must reference or include it',
];
$notes = $decisions['skippedApps'] === [] ? [] : [sprintf('Skipped applications (skip-app): %s', implode(', ', array_keys($decisions['skippedApps'])))];
spryker_upgrade_print_summary(
    sprintf('twig-shadow-map diff (%d shadowed vendor files, %d new vendor files)', count($snapshot['entries']), count($info)),
    $conflicts !== [],
    $counts,
    $findings,
    $reportFile,
    $root,
    $options['limit'],
    $notes,
    $actions,
    ['VENDOR_FILE_CHANGED', 'VENDOR_FILE_REMOVED', 'NEW_VENDOR_FILE']
);
exit($conflicts === [] ? 0 : 1);

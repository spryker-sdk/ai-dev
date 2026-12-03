<?php

/**
 * Vendor-class replacement detector (upgrade use case: the project declares a class in a vendor's
 * own namespace and force-loads it, so the vendor's implementation is never loaded at all).
 *
 * No other detector sees this override style. `check-dead-overrides.php` looks for Pyz classes extending a vendor parent;
 * `check-typed-members.php` compares a child against its parent. A file that simply *is*
 * `Spryker\Zed\Gui\Communication\Table\AbstractTable` has no parent to compare against — it replaces
 * the class outright, usually as a frozen copy of some older version.
 *
 * Why it matters on upgrade: the copy keeps working, so nothing turns red, but
 *   - every upstream change to that class (bug fixes, security fixes, new API) is silently discarded;
 *   - the frozen copy can break against new callers in core that expect the current implementation;
 *   - if a later release moves the class, the replacement becomes an orphan nobody notices.
 *
 * Detection is structural: read the project's own autoload map from composer.json, then flag any
 * class declared under src/ whose namespace belongs to somebody else.
 *
 * Usage:
 *   php $UP/check-vendor-class-replacement.php [<scanDir> ...]     # defaults to src/
 *   [--limit N]                                                     # findings printed (default 10, 0 = counts only)
 *
 * Exit code 1 when a vendor-owned class is replaced.
 */

declare(strict_types=1);

error_reporting(E_ALL & ~E_DEPRECATED);

require __DIR__ . '/bootstrap.php';

$options = spryker_upgrade_output_options($argv);
$root = spryker_upgrade_project_root();
$stateDir = spryker_upgrade_state_dir($root);
$reportFile = $stateDir . '/vendor-class-replacement-report.json';

$dirs = array_values(array_filter(array_slice($argv, 1), static fn(string $a): bool => !str_starts_with($a, '--')));
if ($dirs === []) {
    $dirs = ['src'];
}

$composer = json_decode((string)file_get_contents($root . '/composer.json'), true);

/**
 * Namespace roots the project legitimately owns, from its own autoload declarations. Anything else
 * declared under src/ is somebody else's namespace.
 *
 * @return list<string>
 */
function projectNamespaceRoots(array $composer): array
{
    $roots = [];
    foreach (['autoload', 'autoload-dev'] as $section) {
        foreach (['psr-4', 'psr-0'] as $standard) {
            foreach (array_keys($composer[$section][$standard] ?? []) as $prefix) {
                $roots[] = rtrim((string)$prefix, '\\');
            }
        }
    }

    return array_values(array_unique(array_filter($roots)));
}

/**
 * Files composer includes EAGERLY (`autoload.files`). A class listed here always wins: it is
 * declared before the autoloader ever gets a chance to load the vendor file.
 *
 * @return array<string, true>
 */
function eagerlyIncludedFiles(array $composer): array
{
    $files = [];
    foreach (['autoload', 'autoload-dev'] as $section) {
        foreach ($composer[$section]['files'] ?? [] as $file) {
            $files[ltrim((string)$file, './')] = true;
        }
    }

    return $files;
}

/**
 * Where the vendor tree would put a given FQCN, according to composer's generated PSR-4 map.
 *
 * @return list<string> candidate absolute file paths
 */
function vendorCandidatePaths(string $fqcn, array $psr4): array
{
    $candidates = [];
    foreach ($psr4 as $prefix => $dirs) {
        $prefix = (string)$prefix;
        if ($prefix === '' || !str_starts_with($fqcn, $prefix)) {
            continue;
        }
        $relative = str_replace('\\', '/', substr($fqcn, strlen($prefix))) . '.php';
        foreach ((array)$dirs as $dir) {
            $candidates[] = rtrim((string)$dir, '/') . '/' . $relative;
        }
    }

    return $candidates;
}

$projectRoots = projectNamespaceRoots($composer);
$eagerFiles = eagerlyIncludedFiles($composer);

$psr4Map = is_file($root . '/vendor/composer/autoload_psr4.php')
    ? (array)require $root . '/vendor/composer/autoload_psr4.php'
    : [];
$classMap = is_file($root . '/vendor/composer/autoload_classmap.php')
    ? (array)require $root . '/vendor/composer/autoload_classmap.php'
    : [];

$problems = [];
$scanned = 0;

foreach ($dirs as $dir) {
    $abs = str_starts_with($dir, '/') ? $dir : $root . '/' . $dir;
    if (!is_dir($abs)) {
        fwrite(STDERR, "Skipping missing directory: $dir\n");
        continue;
    }

    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($abs, FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }
        $relPath = str_replace($root . '/', '', $file->getPathname());
        // Generated code legitimately lives in its own namespaces and is regenerated, not maintained.
        if (str_starts_with($relPath, 'src/Generated/') || str_starts_with($relPath, 'src/Orm/')) {
            continue;
        }

        $src = (string)file_get_contents($file->getPathname());
        if (!preg_match('/^(?:final\s+|abstract\s+)?(class|interface|trait|enum)\s+(\w+)/m', $src, $cm)) {
            continue;
        }
        $scanned++;

        $namespace = preg_match('/^namespace\s+([^;{]+)[;{]/m', $src, $ns) ? trim($ns[1]) : '';
        $shortName = $cm[2];
        $fqcn = $namespace === '' ? $shortName : $namespace . '\\' . $shortName;
        $isEager = isset($eagerFiles[$relPath]);

        // A class copied WITHOUT its namespace replaces nothing — it lands in the global namespace.
        if ($namespace === '') {
            $problems[] = [
                'kind' => 'GLOBAL_NAMESPACE_COPY',
                'class' => '\\' . $shortName,
                'file' => $relPath,
                'lines' => substr_count($src, "\n") + 1,
                'eagerlyIncluded' => $isEager,
                'vendorFile' => null,
                'detail' => 'Declared in the GLOBAL namespace, so it overrides nothing — the vendor class '
                    . 'of the same short name is still the one in use. Either it is dead code that is '
                    . 'nevertheless parsed on every request, or something references it as \\' . $shortName . '.',
            ];

            continue;
        }

        $nsRoot = explode('\\', $namespace)[0];
        if (in_array($nsRoot, $projectRoots, true) || in_array($namespace, $projectRoots, true)) {
            continue; // project's own namespace — normal customisation, other detectors cover it
        }
        // A project root may be deeper than one segment (e.g. "Custom\CodeSniffer").
        foreach ($projectRoots as $projectRoot) {
            if (str_starts_with($namespace . '\\', $projectRoot . '\\')) {
                continue 3;
            }
        }

        $vendorFile = null;
        foreach (vendorCandidatePaths($fqcn, $psr4Map) as $candidate) {
            if (is_file($candidate)) {
                $vendorFile = str_replace($root . '/', '', $candidate);
                break;
            }
        }
        if ($vendorFile === null && isset($classMap[$fqcn])) {
            $mapped = str_replace($root . '/', '', (string)$classMap[$fqcn]);
            if ($mapped !== $relPath) {
                $vendorFile = $mapped;
            }
        }

        if ($vendorFile !== null) {
            $vendorLines = substr_count((string)file_get_contents($root . '/' . $vendorFile), "\n") + 1;
            $problems[] = [
                'kind' => 'VENDOR_CLASS_REPLACED',
                'class' => $fqcn,
                'file' => $relPath,
                'lines' => substr_count($src, "\n") + 1,
                'eagerlyIncluded' => $isEager,
                'vendorFile' => $vendorFile,
                'vendorLines' => $vendorLines,
                'diffCommand' => sprintf('diff -u %s %s', $vendorFile, $relPath),
                'detail' => $isEager
                    ? 'Force-loaded via composer autoload.files, so THIS file wins and the vendor '
                        . 'implementation is never loaded. Every upstream change to the class — including '
                        . 'anything the target release ships — is silently discarded.'
                    : 'Both this file and the vendor file declare the class; which one wins depends on '
                        . 'autoload order, which makes behaviour dependent on how the autoloader was dumped.',
            ];

            continue;
        }

        $problems[] = [
            'kind' => 'VENDOR_NAMESPACE_ADDITION',
            'class' => $fqcn,
            'file' => $relPath,
            'lines' => substr_count($src, "\n") + 1,
            'eagerlyIncluded' => $isEager,
            'vendorFile' => null,
            'detail' => 'Declared inside a namespace the project does not own, but no vendor file '
                . 'currently provides this class. It works today; the day upstream adds a class of the '
                . 'same name, the two collide.',
        ];
    }
}

usort($problems, static function (array $a, array $b): int {
    $rank = ['VENDOR_CLASS_REPLACED' => 0, 'VENDOR_NAMESPACE_ADDITION' => 1, 'GLOBAL_NAMESPACE_COPY' => 2];

    return [$rank[$a['kind']], -$a['lines']] <=> [$rank[$b['kind']], -$b['lines']];
});

file_put_contents($reportFile, json_encode([
    'createdAt' => date('c'),
    'scannedDirs' => $dirs,
    'projectNamespaceRoots' => $projectRoots,
    'classesScanned' => $scanned,
    'problems' => $problems,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");

$counts = [];
foreach ($problems as $p) {
    $counts[$p['kind']] = ($counts[$p['kind']] ?? 0) + 1;
}
$replaced = array_filter($problems, static fn(array $p): bool => $p['kind'] === 'VENDOR_CLASS_REPLACED');
spryker_upgrade_print_summary(
    sprintf('check-vendor-class-replacement (%d class declaration(s); project namespace roots: %s)', $scanned, implode(', ', $projectRoots)),
    $replaced !== [],
    $counts === [] ? ['classes outside the project namespaces' => 0] : $counts,
    array_map(
        static fn (array $p): array => spryker_upgrade_finding($p['kind'], sprintf(
            '%s (%d lines%s)%s%s',
            $p['class'],
            $p['lines'],
            $p['eagerlyIncluded'] ? ', force-loaded via autoload.files' : '',
            spryker_upgrade_file_suffix($p['class'], $p['file']),
            isset($p['vendorFile']) ? ' vendor: ' . $p['vendorFile'] : ''
        )),
        $problems
    ),
    $reportFile,
    $root,
    $options['limit'],
    $replaced === [] ? [] : [sprintf(
        'VENDOR_CLASS_REPLACED: %d class(es) need a decision BEFORE the upgrade: diff the copy against the current vendor file;'
        . ' re-express the delta as a subclass or a plugin where an extension point exists; else re-copy from the target release, re-apply the delta,'
        . ' and record it as upgrade debt with an extension-point request to the vendor.',
        count($replaced)
    )],
    ['VENDOR_CLASS_REPLACED' => 'diff -u <vendor file> <class file>'],
    ['VENDOR_CLASS_REPLACED', 'VENDOR_NAMESPACE_ADDITION', 'GLOBAL_NAMESPACE_COPY']
);

exit($replaced === [] ? 0 : 1);

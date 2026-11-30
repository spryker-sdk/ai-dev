<?php

/**
 * Config-constants detector (upgrade use case: configuration development strategy —
 * config/Shared/config_*.php sets values keyed by vendor *Constants interfaces; an upgrade
 * can remove/rename an interface or a constant, breaking bootstrap of every application).
 *
 * Scans all PHP files under config/ for references to vendor classes/interfaces
 * (via `use` imports and inline FQCNs) and `Alias::CONSTANT` usages, then verifies through
 * reflection that the type and the constant still exist.
 *
 * Usage:
 *   php $UP/check-config-constants.php --baseline   # Phase 0: also keeps the result in config-constants-baseline.json
 *   php $UP/check-config-constants.php              # any time — exit 1 on missing; marks findings inBaseline
 *   [--limit N]                                     # findings printed (default 10, 0 = counts only)
 */

declare(strict_types=1);

error_reporting(E_ALL & ~E_DEPRECATED);

require __DIR__ . '/bootstrap.php';

$options = spryker_upgrade_output_options($argv, true);
$root = spryker_upgrade_project_root();
require $root . '/vendor/autoload.php';

$stateDir = spryker_upgrade_state_dir($root);
$reportFile = $stateDir . '/config-constants-report.json';
if ($options['baseline']) {
    spryker_upgrade_guard_baseline($stateDir, 'config-constants', $options['force']);
}

function isVendorClass(string $fqcn): bool
{
    foreach (['Spryker\\', 'SprykerShop\\', 'SprykerEco\\', 'SprykerSdk\\', 'SprykerFeature\\', 'Generated\\'] as $prefix) {
        if (str_starts_with($fqcn, $prefix)) {
            return true;
        }
    }

    return false;
}

/**
 * Generated\ classes (transfer objects) do not exist until `transfer:generate` has run, so
 * their absence is not upgrade damage. They are reported separately: after regeneration a
 * still-missing transfer DOES mean the definition was dropped upstream.
 */
function isGeneratedClass(string $fqcn): bool
{
    return str_starts_with($fqcn, 'Generated\\');
}

$problems = [];
$generatedMissing = [];
$checkedTypes = 0;
$checkedConstants = 0;

$iterator = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($root . '/config', FilesystemIterator::SKIP_DOTS)
);

foreach ($iterator as $file) {
    if ($file->getExtension() !== 'php') {
        continue;
    }
    $relFile = str_replace($root . '/', '', $file->getPathname());
    $code = (string)file_get_contents($file->getPathname());

    // Build alias => FQCN map from use statements.
    $aliases = [];
    if (preg_match_all('/^use\s+([A-Za-z0-9_\\\\]+?)(?:\s+as\s+(\w+))?;/m', $code, $m, PREG_SET_ORDER)) {
        foreach ($m as $u) {
            $fqcn = $u[1];
            $alias = $u[2] ?? substr($fqcn, (int)strrpos($fqcn, '\\') + 1);
            $aliases[$alias] = $fqcn;
        }
    }

    // 1. Verify every imported vendor type still exists.
    foreach ($aliases as $alias => $fqcn) {
        if (!isVendorClass($fqcn)) {
            continue;
        }
        $checkedTypes++;
        $exists = false;
        try {
            $exists = class_exists($fqcn) || interface_exists($fqcn) || enum_exists($fqcn);
        } catch (Throwable) {
        }
        if (!$exists) {
            if (isGeneratedClass($fqcn)) {
                $generatedMissing[] = ['file' => $relFile, 'subject' => $fqcn];
            } else {
                $problems[] = [
                    'type' => 'TYPE_MISSING',
                    'file' => $relFile,
                    'subject' => $fqcn,
                    'detail' => 'Imported vendor class/interface no longer exists — config file will fatal on bootstrap.',
                ];
            }
            unset($aliases[$alias]); // constant checks below would be redundant noise
        }
    }

    // 2. Verify every Alias::CONSTANT / \Fqcn::CONSTANT reference.
    if (preg_match_all('/(\\\\?[A-Za-z_][A-Za-z0-9_\\\\]*)::([A-Z][A-Z0-9_]+)\b/', $code, $m, PREG_SET_ORDER)) {
        $seen = [];
        foreach ($m as $ref) {
            [$full, $typeRef, $constant] = $ref;
            if (in_array($constant, ['CLASS', 'PHP_EOL'], true) || str_ends_with($typeRef, '::')) {
                continue;
            }
            $fqcn = str_starts_with($typeRef, '\\')
                ? substr($typeRef, 1)
                : ($aliases[$typeRef] ?? null);
            if ($fqcn === null || !isVendorClass($fqcn) || isset($seen[$fqcn . '::' . $constant])) {
                continue;
            }
            $seen[$fqcn . '::' . $constant] = true;
            $checkedConstants++;

            try {
                if (!class_exists($fqcn) && !interface_exists($fqcn) && !enum_exists($fqcn)) {
                    continue; // already reported as TYPE_MISSING above (or non-loadable inline FQCN)
                }
                if (!(new ReflectionClass($fqcn))->hasConstant($constant)) {
                    $problems[] = [
                        'type' => 'CONSTANT_MISSING',
                        'file' => $relFile,
                        'subject' => $fqcn . '::' . $constant,
                        'detail' => 'Vendor constant referenced by project config no longer exists — '
                            . 'config will fatal, or a renamed setting silently stops applying.',
                    ];
                }
            } catch (Throwable) {
                // unloadable type on an inline FQCN
                $problems[] = [
                    'type' => 'TYPE_MISSING',
                    'file' => $relFile,
                    'subject' => $fqcn,
                    'detail' => 'Vendor type referenced inline no longer loads.',
                ];
            }
        }
    }
}

if (!is_dir($stateDir)) {
    mkdir($stateDir, 0775, true);
}
$report = [
    'createdAt' => date('c'),
    'checkedTypes' => $checkedTypes,
    'checkedConstants' => $checkedConstants,
    'problems' => $problems,
    'generatedMissing' => $generatedMissing,
];
$report = spryker_upgrade_compare_with_baseline(
    $stateDir,
    'config-constants',
    $report,
    ['problems'],
    static fn (string $list, array $entry): string => implode(' | ', [$entry['type'] ?? '', $entry['file'] ?? '', $entry['subject'] ?? '', $entry['detail'] ?? '']),
    $options['baseline']
) ?? $report;
file_put_contents($reportFile, json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");

$notes = [];
if ($generatedMissing !== []) {
    $notes[] = sprintf(
        'NOTE: %d Generated\\ transfer class(es) referenced by config are absent. Run vendor/bin/console transfer:generate'
        . ' and re-run this check; any that are still missing then were dropped upstream.',
        count($generatedMissing)
    );
}
$baselineNote = spryker_upgrade_baseline_note($stateDir, 'config-constants', $options['baseline'], $problems !== []);
if ($baselineNote !== null) {
    $notes[] = $baselineNote;
}
$counts = [];
foreach ($problems as $p) {
    $counts[$p['type']] = ($counts[$p['type']] ?? 0) + 1;
}
spryker_upgrade_print_summary(
    'check-config-constants',
    $problems !== [],
    $counts === [] ? ['problems' => 0] : $counts,
    array_map(static fn (array $p): array => spryker_upgrade_finding($p['type'], $p['subject'] . ' in ' . $p['file'] . (str_contains($p['detail'], 'inline') ? ' (inline reference)' : ''), $p), $report['problems']),
    $reportFile,
    $root,
    $options['limit'],
    $notes,
    [
        'TYPE_MISSING' => 'the vendor class or interface no longer exists or loads: the config file fatals on bootstrap',
        'CONSTANT_MISSING' => 'the vendor constant no longer exists: the config fatals, or a renamed setting stops applying',
    ],
    ['TYPE_MISSING', 'CONSTANT_MISSING']
);
exit($problems === [] ? 0 : 1);

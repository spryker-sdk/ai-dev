<?php

/**
 * Platform-alignment detector: does the platform composer resolves for match the platform the
 * project runs on, and does vendor/ hold what composer.lock records?
 *
 * For example, a Spryker project declares `require.php: ">=8.3"` and runs
 * `image.tag: spryker/php:8.3`. A host on PHP 8.5 satisfies `">=8.3"`, so composer raises no
 * objection and resolves dependencies (usually dev tooling: doctrine/instantiator, symfony/*,
 * phpunit) to versions that require PHP 8.4+. The resulting `composer.lock` installs on that host and
 * fails in every container:
 *
 *     Your lock file does not contain a compatible set of packages.
 *     doctrine/instantiator 2.1.0 requires php ^8.4 -> your php version (8.3.32) does not satisfy that
 *
 * Checked:
 *   1. the deployment PHP: the spryker/php image tag of every deploy*.yml that git does not ignore;
 *      the files must agree;
 *   2. config.platform.php: it must satisfy require.php and must not be newer than the deployment PHP
 *      (major.minor when the target is an image tag). Composer then resolves only packages the
 *      container can install. The reference demo shops set it to the lowest PHP their require.php
 *      allows;
 *   3. the lock: every locked package must install on the deployment PHP;
 *   4. vendor/: vendor/composer/installed.json must hold every locked package at its locked version
 *      and reference, and nothing else. A detector baseline taken on a stale vendor/ is wrong;
 *   5. extensions the lock needs that this host lacks (a note: composer cannot resolve here at all).
 *
 * Run this in Phase 0, before the first composer update. It is static: it reads composer.json,
 * composer.lock, vendor/composer/installed.json and the deploy files. No container needed.
 *
 * Usage:
 *   php $UP/check-platform-alignment.php                 # report
 *   php $UP/check-platform-alignment.php --vendor        # only check 4 (vendor/ vs composer.lock)
 *   php $UP/check-platform-alignment.php --target=8.3.2  # override the detected deployment PHP
 *   [--limit N]                                          # findings printed (default 10, 0 = counts only)
 *
 * The full result goes to platform-alignment-report.json in the state directory.
 *
 * Exit 1 on any misalignment that can produce an uninstallable lock or a wrong baseline, 0 when
 * aligned.
 */

declare(strict_types=1);

error_reporting(E_ALL & ~E_DEPRECATED);

require __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/check-tooling-alignment.php';

/**
 * Packages of vendor/ that differ from composer.lock: [package, locked, installed]; `missing` when a
 * side lacks it. Null when the project has no composer.lock.
 *
 * @return list<array{0: string, 1: string, 2: string}>|null
 */
function pa_vendor_drift(string $root): ?array
{
    $lockFile = $root . '/composer.lock';
    if (!is_file($lockFile)) {
        return null;
    }
    $installedFile = $root . '/vendor/composer/installed.json';
    if (!is_file($installedFile)) {
        return [['vendor/', 'composer.lock', 'not installed (no vendor/composer/installed.json)']];
    }
    $installed = json_decode((string)file_get_contents($installedFile), true);
    $devInstalled = !is_array($installed) || ($installed['dev'] ?? true) !== false;
    $installedPackages = is_array($installed) ? $installed['packages'] ?? $installed : [];
    $lock = json_decode((string)file_get_contents($lockFile), true);

    $describe = static function (array $package): string {
        $reference = $package['dist']['reference'] ?? $package['source']['reference'] ?? null;

        return (string)($package['version'] ?? '?') . (is_string($reference) && $reference !== '' ? '#' . $reference : '');
    };
    $sameVersion = static function (array $locked, array $present): bool {
        if (($locked['version'] ?? null) !== ($present['version'] ?? null)) {
            return false;
        }
        $lockedReference = $locked['dist']['reference'] ?? $locked['source']['reference'] ?? null;
        $presentReference = $present['dist']['reference'] ?? $present['source']['reference'] ?? null;

        return $lockedReference === null || $presentReference === null || $lockedReference === $presentReference;
    };

    $present = [];
    foreach (is_array($installedPackages) ? $installedPackages : [] as $package) {
        if (isset($package['name'])) {
            $present[(string)$package['name']] = $package;
        }
    }
    $expected = [];
    foreach ($devInstalled ? ['packages', 'packages-dev'] : ['packages'] as $section) {
        foreach (is_array($lock) ? $lock[$section] ?? [] : [] as $package) {
            if (isset($package['name'])) {
                $expected[(string)$package['name']] = $package;
            }
        }
    }

    $drift = [];
    foreach ($expected as $name => $package) {
        if (!isset($present[$name])) {
            $drift[] = [$name, $describe($package), 'missing'];
        } elseif (!$sameVersion($package, $present[$name])) {
            $drift[] = [$name, $describe($package), $describe($present[$name])];
        }
    }
    foreach ($present as $name => $package) {
        if (!isset($expected[$name])) {
            $drift[] = [$name, 'missing', $describe($package)];
        }
    }

    return $drift;
}

/**
 * Is the platform version newer than the target? Compared by major.minor when the target names a
 * release line only (an image tag like 8.4).
 */
function pa_newer_than_target(string $platform, string $target, bool $lineOnly): bool
{
    $line = static fn(string $version): string => implode('.', array_slice(explode('.', $version), 0, 2));

    return $lineOnly
        ? version_compare($line($platform), $line($target), '>')
        : version_compare($platform, $target, '>');
}

$output = spryker_upgrade_output_options($argv);
$root = spryker_upgrade_project_root();
$options = getopt('', ['target:', 'help', 'limit:', 'category:', 'vendor']) ?: [];

if (isset($options['help'])) {
    fwrite(STDOUT, "Usage: php check-platform-alignment.php [--vendor] [--target=8.3.2]\n");
    exit(0);
}

$composerJsonPath = $root . '/composer.json';
if (!is_file($composerJsonPath)) {
    fwrite(STDERR, "No composer.json at {$composerJsonPath}\n");
    exit(2);
}

$composerJson = json_decode((string)file_get_contents($composerJsonPath), true);
if (!is_array($composerJson)) {
    fwrite(STDERR, "composer.json is not valid JSON\n");
    exit(2);
}

$stateDir = spryker_upgrade_state_dir($root);
$reportFile = $stateDir . '/platform-alignment-report.json';
$vendorDrift = pa_vendor_drift($root) ?? [];
$vendorAction = ['VENDOR' => 'vendor/ does not match composer.lock: run `script -q /dev/null docker/sdk cli composer install`, then this check again, before any baseline'];
$vendorFindings = array_map(
    static fn(array $d): array => spryker_upgrade_finding('VENDOR', sprintf('%s lock %s vendor %s', $d[0], $d[1], $d[2])),
    $vendorDrift
);

if (isset($options['vendor'])) {
    file_put_contents($reportFile, json_encode([
        'createdAt' => date('c'),
        'vendorDrift' => array_map(static fn(array $d): array => ['package' => $d[0], 'lock' => $d[1], 'vendor' => $d[2]], $vendorDrift),
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
    spryker_upgrade_print_summary(
        'check-platform-alignment --vendor',
        $vendorDrift !== [],
        ['vendor packages not matching composer.lock' => count($vendorDrift)],
        $vendorFindings,
        $reportFile,
        $root,
        $output['limit'],
        [],
        $vendorAction,
        ['VENDOR']
    );
    exit($vendorDrift === [] ? 0 : 1);
}

$declaredPlatform = $composerJson['config']['platform']['php'] ?? null;
$requirePhp = $composerJson['require']['php'] ?? null;
$hostPhp = PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . '.' . PHP_RELEASE_VERSION;

$autoload = $root . '/vendor/autoload.php';
$haveSemver = false;
if (is_file($autoload)) {
    require_once $autoload;
    $haveSemver = class_exists(\Composer\Semver\Semver::class);
}

/**
 * The deployment PHP, read from the image tag of every deploy file git does not ignore (a developer's
 * local deploy file is not a deployment). Disagreement between environments is itself a problem.
 */
$deployFiles = ta_project_deploy_files($root);
$imageTags = [];
foreach ($deployFiles['files'] as $deployFile) {
    $contents = (string)file_get_contents($root . '/' . $deployFile);
    if (preg_match('#tag:\s*[\'"]?spryker/php:([0-9]+\.[0-9]+(?:\.[0-9]+)?)#', $contents, $m)) {
        $imageTags[$deployFile] = $m[1];
    }
}

$distinctTags = array_values(array_unique($imageTags));

/**
 * The target is `--target` when given, otherwise the deploy image tag.
 */
$targetPhp = $options['target'] ?? null;
$targetSource = $targetPhp !== null ? '--target' : null;
$targetIsLine = $targetPhp !== null && substr_count($targetPhp, '.') === 1;

if ($targetPhp === null && count($distinctTags) === 1) {
    // "8.3" from a tag is a release line, not a version. Assume .0 — the conservative floor for that line.
    $targetIsLine = substr_count($distinctTags[0], '.') === 1;
    $targetPhp = $targetIsLine ? $distinctTags[0] . '.0' : $distinctTags[0];
    $targetSource = 'deploy image tag (assumed floor)';
} elseif ($targetIsLine) {
    $targetPhp .= '.0';
}

$problems = [];
$notes = [];

$platform = sprintf(
    'host PHP %s; deploy image tag(s) %s; composer require.php %s; config.platform.php %s; target %s%s',
    $hostPhp,
    $imageTags === [] ? '(none found in deploy*.yml)' : implode(', ', array_map(
        static fn(string $f, string $v): string => "{$f}={$v}",
        array_keys($imageTags),
        array_values($imageTags),
    )),
    $requirePhp ?? '(absent)',
    $declaredPlatform ?? '(absent)',
    $targetPhp ?? '(undetermined)',
    $targetSource !== null ? " (from {$targetSource})" : '',
);

if (count($distinctTags) > 1) {
    $problems[] = 'deploy files disagree on the PHP image tag (' . implode(' vs ', $distinctTags)
        . ') — there is no single platform to resolve for. Reconcile them first.';
}

if ($imageTags === []) {
    $notes[] = 'No spryker/php image tag found in any deploy*.yml, so the deployment PHP could not be '
        . 'derived. Pass --target=<version> to check against the real one.';
}

if ($deployFiles['ignored'] !== []) {
    $notes[] = 'Not read, ignored by git: ' . implode(', ', $deployFiles['ignored']) . '.';
}

$platformFix = sprintf(
    'Set config.platform.php to a PHP version that require.php %s allows and that is not newer than the deployment PHP %s; the reference demo shops set the lowest version require.php allows.',
    $requirePhp ?? '(absent)',
    $targetPhp !== null && $targetIsLine ? substr($targetPhp, 0, -2) : ($targetPhp ?? '<deployment php>'),
);
if ($declaredPlatform !== null) {
    if ($targetPhp !== null && pa_newer_than_target((string)$declaredPlatform, $targetPhp, $targetIsLine)) {
        $problems[] = "composer.json sets config.platform.php to {$declaredPlatform}, newer than the deployment PHP: composer "
            . 'resolves packages the container cannot install. ' . $platformFix;
    }
    if ($requirePhp !== null && $haveSemver) {
        try {
            if (!\Composer\Semver\Semver::satisfies((string)$declaredPlatform, (string)$requirePhp)) {
                $problems[] = "composer.json sets config.platform.php to {$declaredPlatform}, which require.php {$requirePhp} does not allow. " . $platformFix;
            }
        } catch (Throwable) {
            // an unparseable constraint is skipped, not reported
        }
    }
    if ($targetPhp === null) {
        $notes[] = "config.platform.php {$declaredPlatform} was not compared with the deployment PHP, which is undetermined.";
    }
}

/**
 * The decisive check: does the current lock install on the target PHP? Without it, `docker/sdk up`
 * discovers this at install time.
 */
$lockPath = $root . '/composer.lock';
$incompatible = [];
$extensionsRequired = [];

if (is_file($lockPath) && $targetPhp !== null) {
    $lock = json_decode((string)file_get_contents($lockPath), true);
    foreach (['packages', 'packages-dev'] as $section) {
        foreach ($lock[$section] ?? [] as $package) {
            foreach ($package['require'] ?? [] as $dependency => $constraint) {
                if ($dependency === 'php' && $haveSemver) {
                    try {
                        if (!\Composer\Semver\Semver::satisfies($targetPhp, $constraint)) {
                            $incompatible[] = [$section, $package['name'], $package['version'], $constraint];
                        }
                    } catch (Throwable) {
                        // an unparseable constraint is skipped, not reported
                    }
                }
                if (str_starts_with($dependency, 'ext-')) {
                    $extensionsRequired[$dependency] = true;
                }
            }
        }
    }

    if (!$haveSemver) {
        $notes[] = 'composer/semver not autoloadable (run composer install), so the lock could not be '
            . 'checked against the target PHP — the most important check here was skipped.';
    }
}

if ($incompatible !== []) {
    $problems[] = sprintf(
        '%d locked package(s) cannot install on PHP %s — this lock is already broken for the container:',
        count($incompatible),
        $targetPhp,
    );
}

// Extensions the lock needs that this host lacks: the host cannot resolve these packages at all.
$missingExtensions = [];
foreach (array_keys($extensionsRequired) as $extension) {
    $name = substr($extension, 4);
    if (!extension_loaded($name)) {
        $missingExtensions[] = $extension;
    }
}
foreach ($composerJson['require'] ?? [] as $dependency => $_) {
    if (str_starts_with($dependency, 'ext-') && !extension_loaded(substr($dependency, 4))) {
        $missingExtensions[] = $dependency;
    }
}
$missingExtensions = array_values(array_unique($missingExtensions));

if ($missingExtensions !== []) {
    $notes[] = sprintf(
        'this host is missing %d required extension(s): %s. Composer cannot resolve the packages needing them here at all.'
        . ' Run composer in the container (`docker/sdk cli composer …`). Do not use --ignore-platform-req: it fakes the requirement and'
        . ' re-creates the uninstallable lock.',
        count($missingExtensions),
        implode(', ', array_slice($missingExtensions, 0, 8)) . (count($missingExtensions) > 8 ? ', …' : '')
    );
}
file_put_contents($reportFile, json_encode([
    'createdAt' => date('c'),
    'platform' => $platform,
    'problems' => $problems,
    'incompatiblePackages' => array_map(
        static fn(array $i): array => ['section' => $i[0], 'package' => $i[1], 'version' => $i[2], 'php' => $i[3]],
        $incompatible
    ),
    'vendorDrift' => array_map(static fn(array $d): array => ['package' => $d[0], 'lock' => $d[1], 'vendor' => $d[2]], $vendorDrift),
    'missingExtensions' => $missingExtensions,
    'ignoredDeployFiles' => $deployFiles['ignored'],
    'notes' => $notes,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");

$findings = array_map(static fn(string $problem): array => spryker_upgrade_finding('PROBLEM', $problem), $problems);
foreach ($incompatible as [$section, $name, $version, $constraint]) {
    $findings[] = spryker_upgrade_finding('INCOMPATIBLE', sprintf('%s %s %s php=%s', $section, $name, $version, $constraint));
}
$findings = array_merge($findings, $vendorFindings);
$found = $problems !== [] || $vendorDrift !== [];
$closing = array_map(static fn(string $note): string => 'NOTE: ' . $note, $notes);
if (!$found) {
    $closing[] = 'Aligned: a composer update run in the container resolves for the deployment platform.'
        . ($missingExtensions !== [] ? ' (Still prefer the container: the extension gap above still applies.)' : '');
} elseif ($problems !== []) {
    $closing[] = 'Fix each PROBLEM before any composer update. Then resolve in the container and confirm with '
        . '`docker/sdk cli composer check-platform-reqs` (0 failures). A lock resolved for another platform is suspect, '
        . 'and so is any test result produced against it.';
}
spryker_upgrade_print_summary(
    sprintf('check-platform-alignment (host PHP %s, target %s)', $hostPhp, $targetPhp ?? 'undetermined'),
    $found,
    [
        'problems' => count($problems),
        'packages not installable on the target PHP' => count($incompatible),
        'vendor packages not matching composer.lock' => count($vendorDrift),
    ],
    $findings,
    $reportFile,
    $root,
    $output['limit'],
    $closing,
    $vendorAction + ['INCOMPATIBLE' => 'resolve the lock again in the container, with config.platform.php not newer than the deployment PHP'],
    ['PROBLEM', 'INCOMPATIBLE', 'VENDOR']
);

exit($found ? 1 : 0);

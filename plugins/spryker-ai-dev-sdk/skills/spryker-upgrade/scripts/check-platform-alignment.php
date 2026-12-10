<?php

/**
 * Platform-alignment detector: does the host composer resolves on match the platform the project
 * runs on?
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
 * Without this check the damage surfaces only when `docker/sdk up` fails at `composer install`,
 * several phases later, and any test suite run on the host in the meantime ran on the wrong PHP
 * minor, so a passing host run does not cover the deployed runtime.
 *
 * The fix is two-part, because a host can be wrong in two independent ways:
 *   1. wrong PHP version      -> run composer inside the container, which has the deployment PHP;
 *      a `config.platform.php` in composer.json is not used and is reported for removal;
 *   2. wrong extension set    -> resolve inside the container; a host without ext-redis cannot
 *                                resolve spryker/redis at all, and `--ignore-platform-req` only
 *                                re-creates problem 1 by pretending the requirement is met.
 *
 * Run this in Phase 0, before the first composer update. It is static: it reads composer.json,
 * composer.lock and the deploy files, and compares against the running PHP. No container needed.
 *
 * Usage:
 *   php $UP/check-platform-alignment.php               # report
 *   php $UP/check-platform-alignment.php --target=8.3.2 # override the detected deployment PHP
 *   [--limit N]                                         # findings printed (default 10, 0 = counts only)
 *
 * The full result goes to platform-alignment-report.json in the state directory.
 *
 * Exit 1 on any misalignment that can produce an uninstallable lock, 0 when aligned.
 */

declare(strict_types=1);

error_reporting(E_ALL & ~E_DEPRECATED);

require __DIR__ . '/bootstrap.php';

$output = spryker_upgrade_output_options($argv);
$root = spryker_upgrade_project_root();
$options = getopt('', ['target:', 'help', 'limit:', 'category:']) ?: [];

if (isset($options['help'])) {
    fwrite(STDOUT, "Usage: php check-platform-alignment.php [--target=8.3.2]\n");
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

$declaredPlatform = $composerJson['config']['platform']['php'] ?? null;
$requirePhp = $composerJson['require']['php'] ?? null;
$hostPhp = PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . '.' . PHP_RELEASE_VERSION;

/**
 * The deployment PHP, read from every deploy file's image tag. Disagreement between environments is
 * itself worth reporting — it means there is no single platform to resolve for.
 */
$imageTags = [];
foreach (glob($root . '/deploy*.yml') ?: [] as $deployFile) {
    $contents = (string)file_get_contents($deployFile);
    if (preg_match('#tag:\s*spryker/php:([0-9]+\.[0-9]+(?:\.[0-9]+)?)#', $contents, $m)) {
        $imageTags[basename($deployFile)] = $m[1];
    }
}

$distinctTags = array_values(array_unique($imageTags));

/**
 * The target is `--target` when given, otherwise the deploy image tag.
 */
$targetPhp = $options['target'] ?? null;
$targetSource = $targetPhp !== null ? '--target' : null;


if ($targetPhp === null && count($distinctTags) === 1) {
    // "8.3" from a tag is a release line, not a version. Assume .0 — the conservative floor for that line.
    $targetPhp = substr_count($distinctTags[0], '.') === 1 ? $distinctTags[0] . '.0' : $distinctTags[0];
    $targetSource = 'deploy image tag (assumed floor)';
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

if ($declaredPlatform !== null) {
    $problems[] = "composer.json sets config.platform.php to {$declaredPlatform}. Remove it: composer runs "
        . 'inside the container, which has the deployment PHP.';
}

/**
 * The decisive check: does the current lock install on the target PHP? Without it, `docker/sdk up`
 * discovers this at install time.
 */
$lockPath = $root . '/composer.lock';
$incompatible = [];
$extensionsRequired = [];

if (is_file($lockPath) && $targetPhp !== null) {
    $autoload = $root . '/vendor/autoload.php';
    $haveSemver = false;
    if (is_file($autoload)) {
        require_once $autoload;
        $haveSemver = class_exists(\Composer\Semver\Semver::class);
    }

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
$stateDir = spryker_upgrade_state_dir($root);
$reportFile = $stateDir . '/platform-alignment-report.json';
file_put_contents($reportFile, json_encode([
    'createdAt' => date('c'),
    'platform' => $platform,
    'problems' => $problems,
    'incompatiblePackages' => array_map(
        static fn(array $i): array => ['section' => $i[0], 'package' => $i[1], 'version' => $i[2], 'php' => $i[3]],
        $incompatible
    ),
    'missingExtensions' => $missingExtensions,
    'notes' => $notes,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");

$findings = array_map(static fn(string $problem): array => spryker_upgrade_finding('PROBLEM', $problem), $problems);
foreach ($incompatible as [$section, $name, $version, $constraint]) {
    $findings[] = spryker_upgrade_finding('INCOMPATIBLE', sprintf('%s %s %s php=%s', $section, $name, $version, $constraint));
}
$closing = array_map(static fn(string $note): string => 'NOTE: ' . $note, $notes);
if ($problems === []) {
    $closing[] = 'Aligned: a composer update run here resolves for the deployment platform.'
        . ($missingExtensions !== [] ? ' (Still prefer the container: the extension gap above still applies.)' : '');
} else {
    $suggested = $targetPhp ?? '<deployment php>';
    $closing[] = <<<TEXT
Fix before running any composer update:

    "config": { "platform": { "php": "{$suggested}" } }

Prefer the lowest patch that satisfies the lock over the image's current patch — spryker/php:8.x is
a floating tag, so environments pull different patches. Then re-resolve inside the container and
confirm with `docker/sdk cli composer check-platform-reqs` (must report 0 failures).

Anything already resolved on a mismatched host must be re-resolved: the existing lock is suspect,
and so is any test result produced against it.
TEXT;
}
spryker_upgrade_print_summary(
    sprintf('check-platform-alignment (host PHP %s, target %s)', $hostPhp, $targetPhp ?? 'undetermined'),
    $problems !== [],
    ['problems' => count($problems), 'packages not installable on the target PHP' => count($incompatible)],
    $findings,
    $reportFile,
    $root,
    $output['limit'],
    $closing,
    [],
    ['PROBLEM', 'INCOMPATIBLE']
);

exit($problems === [] ? 0 : 1);

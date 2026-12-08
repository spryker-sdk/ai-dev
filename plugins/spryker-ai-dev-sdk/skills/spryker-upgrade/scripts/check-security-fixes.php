<?php

/**
 * Checks security-fixes.md against composer.lock and against the project overrides.
 *
 * Usage:
 *   php $UP/check-security-fixes.php                       each row against composer.lock
 *   php $UP/check-security-fixes.php --overrides [--old-vendor <dir>]   each `fixed` row against the project overrides
 *
 * Row format: `| <issue> | <package>: <fixed version>, <package>: <fixed version> | <extra steps> | <status> |`.
 * A package is `vendor/name`. Statuses: `fixed`, `fixed, release step`, `not fixed: <why>`, `not affected: <why>`.
 *
 * Default mode: every package of a row in composer.lock at or above its fixed version -> `fixed` is
 * right; one below -> `not fixed`; none installed -> `not affected`. A status that claims more than
 * the lock proves, or a row that does not follow the format, is a problem.
 *
 * --overrides: the files of vendor/<package>/ that differ from <old-vendor>/<package>/ (a copy of the
 * old version; default <state>/vendor-baseline) are the files the fix changed. A project class under
 * src/ that extends a changed class, or a project file at the path of a changed Twig file, is an
 * override: the status of that row must be `not fixed: project override <file>`.
 *
 * Exit codes: 0 no problem, 1 problems (detail in security-check.txt), 2 usage error or no input.
 */

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

/** @return array<string, string> package => version */
function sec_lock(string $file): array
{
    $lock = is_file($file) ? json_decode((string)file_get_contents($file), true) : null;
    $versions = [];
    foreach (array_merge((array)($lock['packages'] ?? []), (array)($lock['packages-dev'] ?? [])) as $p) {
        $versions[(string)$p['name']] = ltrim((string)$p['version'], 'v');
    }

    return $versions;
}

/** @return array<string, string>|null package => fixed version, null when the cell has no valid pair */
function sec_pairs(string $cell): ?array
{
    $pairs = [];
    foreach (preg_split('/[,;]|<br\s*\/?>/', $cell) ?: [] as $part) {
        if (trim($part) === '') {
            continue;
        }
        if (!preg_match('~^\s*`?([a-z0-9_.-]+/[a-z0-9_.-]+)`?\s*:\s*v?(\d+(?:\.\d+)*)\s*$~i', $part, $m)) {
            return null;
        }
        $pairs[strtolower($m[1])] = $m[2];
    }

    return $pairs === [] ? null : $pairs;
}

if (!(PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__)) {
    return;
}

if (in_array('--help', $argv, true) || in_array('-h', $argv, true)) {
    echo "Usage: check-security-fixes.php [--overrides [--old-vendor <dir>]]\n";
    exit(0);
}
$root = spryker_upgrade_project_root();
$stateDir = spryker_upgrade_state_dir($root);
$rows = spryker_upgrade_md_rows($stateDir . '/security-fixes.md');
if ($rows === []) {
    fwrite(STDERR, "No rows in .spryker-upgrade/state/security-fixes.md\n");
    exit(2);
}
$lock = sec_lock($root . '/composer.lock');
if ($lock === []) {
    fwrite(STDERR, "composer.lock not found or empty\n");
    exit(2);
}
$problems = [];

if (!in_array('--overrides', $argv, true)) {
    foreach ($rows as $row) {
        $pairs = sec_pairs($row[1] ?? '');
        $status = $row[3] ?? '';
        if (count($row) < 4 || $pairs === null) {
            $problems[] = "{$row[0]}: row does not follow | issue | package: version | steps | status |";
            continue;
        }
        if (!preg_match('/^(fixed(, release step)?|not fixed: .+|not affected: .+)$/', $status)) {
            $problems[] = "{$row[0]}: status \"$status\" is not in the vocabulary";
            continue;
        }
        $below = [];
        $installed = 0;
        foreach ($pairs as $package => $fixed) {
            if (isset($lock[$package])) {
                $installed++;
                if (version_compare($lock[$package], $fixed, '<')) {
                    $below[] = "$package {$lock[$package]} < $fixed";
                }
            }
        }
        $proposal = $installed === 0 ? 'not affected' : ($below === [] ? 'fixed' : 'not fixed');
        if (str_starts_with($status, 'fixed') && $proposal !== 'fixed') {
            $problems[] = "{$row[0]}: status is fixed, lock says $proposal " . implode('; ', $below);
        } elseif (str_starts_with($status, 'not fixed') && $proposal === 'fixed' && !str_contains($status, 'override')) {
            $problems[] = "{$row[0]}: status is not fixed, lock has every package at the fixed version";
        } elseif (str_starts_with($status, 'not affected') && $installed > 0) {
            $problems[] = "{$row[0]}: status is not affected, but the project installs a package of the row";
        }
    }
    exit(spryker_upgrade_verdict('Security fixes against composer.lock', $problems, $stateDir . '/security-check.txt', $root, count($rows)));
}

$at = array_search('--old-vendor', $argv, true);
$oldVendor = $at === false ? $stateDir . '/vendor-baseline' : (string)($argv[$at + 1] ?? '');
if (!is_dir($oldVendor)) {
    fwrite(STDERR, "Old vendor copy not found: $oldVendor\n");
    exit(2);
}
$projectFiles = [];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/src', FilesystemIterator::SKIP_DOTS)) as $f) {
    if ($f->isFile()) {
        $projectFiles[] = $f->getPathname();
    }
}
foreach ($rows as $row) {
    if (!str_starts_with($row[3] ?? '', 'fixed')) {
        continue;
    }
    foreach (array_keys(sec_pairs($row[1] ?? '') ?? []) as $package) {
        $new = $root . '/vendor/' . $package;
        if (!is_dir($new) || !is_dir($oldVendor . '/' . $package)) {
            continue;
        }
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($new, FilesystemIterator::SKIP_DOTS)) as $f) {
            $rel = substr($f->getPathname(), strlen($new) + 1);
            $oldFile = $oldVendor . '/' . $package . '/' . $rel;
            if (!$f->isFile() || (is_file($oldFile) && md5_file($oldFile) === md5_file($f->getPathname()))) {
                continue;
            }
            $override = null;
            if (preg_match('~^src/(.+)\.php$~', $rel, $m)) {
                $class = str_replace('/', '\\', $m[1]);
                foreach ($projectFiles as $p) {
                    if (str_ends_with($p, '.php') && preg_match('/\buse\s+' . preg_quote($class, '/') . '(\s+as\s+\w+)?;/', (string)file_get_contents($p))
                        && preg_match('/\bextends\s+' . preg_quote(substr($class, (int)strrpos('\\' . $class, '\\')), '/') . '\b/', (string)file_get_contents($p))) {
                        $override = $p;
                        break;
                    }
                }
            } elseif (str_ends_with($rel, '.twig') && preg_match('~/(?:Yves|Zed)/([^/]+)/(?:Theme/[^/]+|Presentation)/(.+)$~', $rel, $m)) {
                foreach ($projectFiles as $p) {
                    if (str_contains($p, '/src/Pyz/') && str_ends_with($p, '/' . $m[2]) && str_contains($p, '/' . $m[1] . '/')) {
                        $override = $p;
                        break;
                    }
                }
            }
            if ($override !== null && !str_contains($row[3], 'project override')) {
                $problems[] = "{$row[0]}: $package changed $rel, overridden in " . spryker_upgrade_rel($override, $root) . '; status must be "not fixed: project override <file>"';
            }
        }
    }
}
exit(spryker_upgrade_verdict('Security fixes against project overrides', $problems, $stateDir . '/security-check.txt', $root, count($rows)));

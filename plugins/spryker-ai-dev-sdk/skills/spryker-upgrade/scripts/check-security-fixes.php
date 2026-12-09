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
 * old version; default <state>/vendor-baseline/vendor, the layout of twig-shadow-map.php snapshot, else
 * <state>/vendor-baseline) are the files the fix changed. A file without an old copy counts as added.
 * A project class under src/ that extends a changed class (through `use`, an alias or a full name), or
 * a file under src/<project namespace>/ at the path of a changed Twig file, is an override: the status
 * of that row must be `not fixed: project override <file>`. A `fixed` row whose installed package has
 * no old copy is a problem. A `not fixed` status on a package at the fixed version is right only as
 * `not fixed: project override <file>`.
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

/**
 * The parent classes of the classes declared in a PHP file, as lower-case fully qualified names.
 * Resolves `use X as Y`, `use X`, a leading `\` and the file's own namespace.
 *
 * @return list<string>
 */
function sec_parent_classes(string $code): array
{
    $code = (string)preg_replace(['~/\*.*?\*/~s', '~(?<![:"\'])//[^\n]*|#[^\n\[]*~'], '', $code);
    $namespace = preg_match('/^\s*namespace\s+([A-Za-z0-9_\\\\]+)\s*;/m', $code, $m) ? $m[1] : '';
    $uses = [];
    if (preg_match_all('/^\s*use\s+\\\\?([A-Za-z0-9_\\\\]+)(?:\s+as\s+([A-Za-z0-9_]+))?\s*;/mi', $code, $all, PREG_SET_ORDER)) {
        foreach ($all as $u) {
            $alias = $u[2] ?? '';
            $alias = $alias !== '' ? $alias : substr($u[1], (int)strrpos('\\' . $u[1], '\\'));
            $uses[strtolower($alias)] = $u[1];
        }
    }
    $parents = [];
    if (preg_match_all('/\bclass\s+[A-Za-z0-9_]+\s+extends\s+(\\\\?[A-Za-z0-9_\\\\]+)/i', $code, $all)) {
        foreach ($all[1] as $name) {
            if ($name[0] === '\\') {
                $fqcn = substr($name, 1);
            } else {
                $first = strtolower(explode('\\', $name)[0]);
                $fqcn = isset($uses[$first])
                    ? $uses[$first] . substr($name, strlen($first))
                    : ($namespace === '' ? $name : $namespace . '\\' . $name);
            }
            $parents[] = strtolower($fqcn);
        }
    }

    return $parents;
}

function sec_has_php(string $dir): bool
{
    if (!is_dir($dir)) {
        return false;
    }
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)) as $f) {
        if (str_ends_with($f->getFilename(), '.php')) {
            return true;
        }
    }

    return false;
}

if (!(PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__)) {
    return;
}

if (in_array('--help', $argv, true) || in_array('-h', $argv, true)) {
    echo "Usage: check-security-fixes.php [--overrides [--old-vendor <dir>]]\n";
    exit(0);
}
$root = spryker_upgrade_project_root();
$rows = spryker_upgrade_md_rows(spryker_upgrade_state_path($root) . '/security-fixes.md');
if ($rows === []) {
    fwrite(STDERR, "No rows in .spryker-upgrade/state/security-fixes.md\n");
    exit(2);
}
$lock = sec_lock($root . '/composer.lock');
if ($lock === []) {
    fwrite(STDERR, "composer.lock not found or empty\n");
    exit(2);
}
$stateDir = spryker_upgrade_state_dir($root);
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
        } elseif (str_starts_with($status, 'not fixed') && $proposal === 'fixed' && !preg_match('/^not fixed: project override \S/', $status)) {
            $problems[] = "{$row[0]}: status is not fixed, lock has every package at the fixed version";
        } elseif (str_starts_with($status, 'not affected') && $installed > 0) {
            $problems[] = "{$row[0]}: status is not affected, but the project installs a package of the row";
        }
    }
    exit(spryker_upgrade_verdict('Security fixes against composer.lock', $problems, $stateDir . '/security-check.txt', $root, count($rows)));
}

$at = array_search('--old-vendor', $argv, true);
if ($at !== false && (string)($argv[$at + 1] ?? '') === '') {
    fwrite(STDERR, "--old-vendor needs a directory\n");
    exit(2);
}
$oldVendor = $at !== false
    ? (string)$argv[$at + 1]
    : (is_dir($stateDir . '/vendor-baseline/vendor') ? $stateDir . '/vendor-baseline/vendor' : $stateDir . '/vendor-baseline');
if (!is_dir($oldVendor)) {
    fwrite(STDERR, "Old vendor copy not found: $oldVendor\n");
    exit(2);
}
$namespaces = spryker_upgrade_project_namespaces($root);
$projectFiles = [];
foreach (is_dir($root . '/src') ? new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/src', FilesystemIterator::SKIP_DOTS)) : [] as $f) {
    if ($f->isFile()) {
        $projectFiles[] = $f->getPathname();
    }
}
$parents = [];
foreach ($projectFiles as $p) {
    if (str_ends_with($p, '.php')) {
        foreach (sec_parent_classes((string)file_get_contents($p)) as $parent) {
            $parents[$parent][] = $p;
        }
    }
}
$compared = 0;
foreach ($rows as $row) {
    if (!str_starts_with($row[3] ?? '', 'fixed')) {
        continue;
    }
    foreach (array_keys(sec_pairs($row[1] ?? '') ?? []) as $package) {
        $new = $root . '/vendor/' . $package;
        if (!is_dir($new)) {
            continue;
        }
        if (!is_dir($oldVendor . '/' . $package)) {
            $problems[] = "{$row[0]}: no old copy of $package in " . spryker_upgrade_rel($oldVendor, $root) . '; the changed files cannot be found (give --old-vendor <dir> with the old version of the package)';
            continue;
        }
        $compared++;
        if (sec_has_php($new . '/src') && !sec_has_php($oldVendor . '/' . $package . '/src')) {
            $problems[] = "{$row[0]}: the old copy of $package has no PHP file (a Twig-only baseline); PHP overrides are not checked (give --old-vendor <dir> with the full old package)";
        }
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($new, FilesystemIterator::SKIP_DOTS)) as $f) {
            $rel = substr($f->getPathname(), strlen($new) + 1);
            $oldFile = $oldVendor . '/' . $package . '/' . $rel;
            // A file without an old copy was added by the new version (or is not in the copy): no project file can override it.
            if (!$f->isFile() || !is_file($oldFile) || md5_file($oldFile) === md5_file($f->getPathname())) {
                continue;
            }
            $overrides = [];
            if (preg_match('~^src/(.+)\.php$~', $rel, $m)) {
                $overrides = $parents[strtolower(str_replace('/', '\\', $m[1]))] ?? [];
            } elseif (str_ends_with($rel, '.twig') && preg_match('~/(?:Yves|Zed)/([^/]+)/(?:Theme/[^/]+|Presentation)/(.+)$~', $rel, $m)) {
                foreach ($projectFiles as $p) {
                    foreach ($namespaces as $ns) {
                        if (str_starts_with($p, $root . '/src/' . $ns . '/') && str_ends_with($p, '/' . $m[2]) && str_contains($p, '/' . $m[1] . '/')) {
                            $overrides[] = $p;
                        }
                    }
                }
            }
            foreach (array_unique($overrides) as $override) {
                $relOverride = spryker_upgrade_rel($override, $root);
                if (!preg_match('/^not fixed: project override /', $row[3])) {
                    $problems[] = "{$row[0]}: $package changed $rel, overridden in $relOverride; status must be \"not fixed: project override <file>\"";
                }
            }
        }
    }
}
exit(spryker_upgrade_verdict('Security fixes against project overrides', $problems, $stateDir . '/security-check.txt', $root, $compared));

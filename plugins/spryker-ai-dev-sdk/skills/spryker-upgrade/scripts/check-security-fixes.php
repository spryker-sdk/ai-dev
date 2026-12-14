<?php

/**
 * Checks security-fixes.md against the security feed, the lock files and the project overrides.
 *
 * Usage:
 *   php $UP/check-security-fixes.php [--feed <file>]      the release list and each row against the lock files
 *   php $UP/check-security-fixes.php --save-old-vendor    copy the old version of each composer package of the rows
 *   php $UP/check-security-fixes.php --overrides [--old-vendor <dir>]   each `fixed` row against the project overrides
 *
 * security-fixes.md starts with the line `Security releases <installed> -> <target>: <release>, <release>`
 * (`none` when no security release is in the range, `not checked (offline)` without the notes).
 * Row format: `| <issue> (<release>) | <package>: <fixed version>, ... | <extra steps> | <status> |`.
 * A package is composer `vendor/name`, or npm `@scope/name` or `name`. Statuses: `fixed`,
 * `fixed, release step`, `not fixed: <why>`, `not affected: <why>`. A row with composer and npm
 * packages can give one status per part: `composer: <status>; npm: <status>`.
 *
 * Default mode: the recorded range must cover the spryker-feature/* release of
 * <state>/composer.lock.before up to the one of composer.lock. Each release of the security feed
 * (--feed, default <state>/feed-security.xml) in that range must be in the list, and each listed
 * release needs a row. Every package of a part in composer.lock or package-lock.json at or above
 * its fixed version -> `fixed` is right; one below -> `not fixed`; none installed -> `not affected`.
 * A status that claims more than the locks prove, or a row that does not follow the format, is a problem.
 *
 * --save-old-vendor: copies vendor/<package> of each composer package of the rows to
 * <state>/old-vendor/<package>, when the installed version is the one of <state>/composer.lock.before.
 * An existing copy is kept. Run it before the composer update.
 *
 * --overrides: the old copy is --old-vendor, else <state>/old-vendor, else <state>/vendor-baseline/vendor
 * (the layout of twig-shadow-map.php snapshot), else <state>/vendor-baseline. A changed PHP file is
 * overridden when a project class extends it and declares a method or constant that the new version
 * changed or added, without a call to the parent method of the same name. Generated classes
 * (src/Orm, src/Generated) and DependencyProvider classes do not count. A Twig file is overridden when
 * a file under src/<project namespace>/ has its path. An override needs the status
 * `not fixed: project override <file>`, or a row `| <issue> | <file> | reviewed: <why the override does
 * not hide the fix> |` in <state>/security-overrides.md. A namespace list in config_default.php that
 * cannot be read with certainty (a call, a block, `+=`) is exit 2. A `fixed` row whose installed
 * package has no old copy is a problem.
 *
 * Exit codes: 0 no problem, 1 problems (detail in security-check.txt), 2 usage error or no input.
 */

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

const SEC_RELEASE = '\d{6}\.\d+';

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

/**
 * Every installed version of each npm package, from the `packages` (lockfile v2/v3) or the
 * `dependencies` (lockfile v1) of package-lock.json.
 *
 * @return array<string, list<string>>|null package => versions, null when the file is missing
 */
function sec_npm_lock(string $file): ?array
{
    $lock = is_file($file) ? json_decode((string)file_get_contents($file), true) : null;
    if (!is_array($lock)) {
        return null;
    }
    $versions = [];
    foreach ((array)($lock['packages'] ?? []) as $path => $p) {
        if (preg_match('~(?:^|/)node_modules/((?:@[^/]+/)?[^/]+)$~', (string)$path, $m) && isset($p['version'])) {
            $versions[strtolower($m[1])][] = (string)$p['version'];
        }
    }
    $walk = static function (array $deps) use (&$walk, &$versions): void {
        foreach ($deps as $name => $p) {
            if (isset($p['version'])) {
                $versions[strtolower((string)$name)][] = (string)$p['version'];
            }
            $walk((array)($p['dependencies'] ?? []));
        }
    };
    if (!isset($lock['packages'])) {
        $walk((array)($lock['dependencies'] ?? []));
    }

    return $versions;
}

function sec_is_npm(string $package): bool
{
    return str_starts_with($package, '@') || !str_contains($package, '/');
}

/** @return array<string, string>|null package => fixed version, null when the cell has no valid pair */
function sec_pairs(string $cell): ?array
{
    $pairs = [];
    foreach (preg_split('/[,;]|<br\s*\/?>/', $cell) ?: [] as $part) {
        if (trim($part) === '') {
            continue;
        }
        if (!preg_match('~^\s*`?((?:@[a-z0-9_.-]+/)?[a-z0-9_.-]+(?:/[a-z0-9_.-]+)?)`?\s*:\s*v?(\d+(?:\.\d+)*)\s*$~i', $part, $m)) {
            return null;
        }
        $pairs[strtolower($m[1])] = $m[2];
    }

    return $pairs === [] ? null : $pairs;
}

/**
 * The status of each part of a row: one status for all packages, or `composer: <status>; npm: <status>`.
 *
 * @param array<string, string> $pairs
 *
 * @return array<string, array{0: string, 1: array<string, string>}>|string part => [status, pairs], or the problem
 */
function sec_parts(string $status, array $pairs): array|string
{
    if (!preg_match('/^(composer|npm): /', $status)) {
        return ['row' => [$status, $pairs]];
    }
    $parts = [];
    foreach (preg_split('/;\s*(?=(?:composer|npm): )/', $status) ?: [] as $chunk) {
        [$kind, $partStatus] = explode(': ', $chunk, 2) + [1 => ''];
        if (isset($parts[$kind])) {
            return "the status names the $kind part twice";
        }
        $parts[$kind] = [trim($partStatus), array_filter($pairs, static fn (string $p): bool => sec_is_npm($p) === ($kind === 'npm'), ARRAY_FILTER_USE_KEY)];
    }
    foreach (['composer' => false, 'npm' => true] as $kind => $npm) {
        $has = array_filter(array_keys($pairs), static fn (string $p): bool => sec_is_npm($p) === $npm) !== [];
        if ($has !== isset($parts[$kind])) {
            return $has ? "the row has $kind packages, but the status has no $kind part" : "the status has a $kind part, but the row has no $kind package";
        }
    }

    return $parts;
}

/**
 * The first line `Security releases <installed> -> <target>: <list>`.
 *
 * @return array{0: string, 1: string, 2: list<string>|null, 3: list<string>}|null [installed, target, releases (null: offline), bad entries]
 */
function sec_release_header(string $file): ?array
{
    foreach (is_file($file) ? (file($file, FILE_IGNORE_NEW_LINES) ?: []) : [] as $line) {
        if (!preg_match('/^Security releases\s+(' . SEC_RELEASE . ')\s*->\s*(' . SEC_RELEASE . ')\s*:\s*(.*)$/i', trim($line), $m)) {
            continue;
        }
        $list = trim($m[3]);
        if (strcasecmp($list, 'not checked (offline)') === 0) {
            return [$m[1], $m[2], null, []];
        }
        $releases = [];
        $bad = [];
        foreach (strcasecmp($list, 'none') === 0 ? [] : array_map('trim', explode(',', $list)) as $release) {
            if (preg_match('/^' . SEC_RELEASE . '$/', $release)) {
                $releases[] = $release;
            } else {
                $bad[] = $release;
            }
        }

        return [$m[1], $m[2], $releases, $bad];
    }

    return null;
}

/**
 * The releases of the security feed: each item whose title or description names a release number.
 * Items with an empty title and description (redirects) and image releases name none.
 *
 * @return list<string>|null null when the file cannot be read as a feed
 */
function sec_feed_releases(string $file): ?array
{
    $text = is_file($file) ? (string)file_get_contents($file) : '';
    if (!preg_match_all('~<item\b.*?</item>~s', $text, $items)) {
        return null;
    }
    $releases = [];
    foreach ($items[0] as $item) {
        if (preg_match('~<link>(.*?)</link>~s', $item, $m) && !str_contains($m[1], 'security-release')) {
            continue;
        }
        $words = '';
        foreach (['title', 'description'] as $tag) {
            if (preg_match('~<' . $tag . '>(.*?)</' . $tag . '>~s', $item, $m)) {
                $words .= ' ' . strip_tags(html_entity_decode((string)preg_replace('~<!\[CDATA\[|\]\]>~', '', $m[1])));
            }
        }
        if (preg_match('/\b(' . SEC_RELEASE . ')\b/', $words, $m)) {
            $releases[] = $m[1];
        }
    }

    return array_values(array_unique($releases));
}

/** The highest spryker-feature/* release of a lock file, null when it has none. */
function sec_feature_release(string $lockFile): ?string
{
    $release = null;
    foreach (sec_lock($lockFile) as $package => $version) {
        if (str_starts_with($package, 'spryker-feature/') && preg_match('/^' . SEC_RELEASE . '$/', $version)
            && ($release === null || version_compare($version, $release, '>'))) {
            $release = $version;
        }
    }

    return $release;
}

/** Whether a release is after $from, up to and including $to. */
function sec_in_range(string $release, string $from, string $to): bool
{
    return version_compare($release, $from, '>') && version_compare($release, $to, '<=');
}

/**
 * The range rule, shared with the release-notes check of check-upgrade-report.php: a recorded range
 * `<from> -> <to>` must start at or before the spryker-feature/* release of $lockBefore
 * (<state>/composer.lock.before) and end at or after the one of $lock (composer.lock).
 * A lock file without a spryker-feature/* release sets no limit.
 *
 * @return list<string>
 */
function sec_range_problems(string $label, string $from, string $to, string $lockBefore, string $lock): array
{
    $problems = [];
    $installedRelease = sec_feature_release($lockBefore);
    $targetRelease = sec_feature_release($lock);
    if ($installedRelease !== null && version_compare($from, $installedRelease, '>')) {
        $problems[] = "$label start after $from, but composer.lock.before has spryker-feature/* $installedRelease";
    }
    if ($targetRelease !== null && version_compare($to, $targetRelease, '<')) {
        $problems[] = "$label end at $to, but composer.lock has spryker-feature/* $targetRelease";
    }

    return $problems;
}

/**
 * The methods and constants a class body declares: `m:<name>` / `c:<name>` => the declaration as
 * code tokens, without whitespace and comments, whether a method calls its parent method, and the name.
 *
 * @return array<string, array{0: string, 1: bool, 2: string}>
 */
function sec_members(string $code): array
{
    $tokens = token_get_all($code);
    $members = [];
    $depth = 0;
    $count = count($tokens);
    for ($i = 0; $i < $count; $i++) {
        $t = $tokens[$i];
        if ($t === '{' || (is_array($t) && in_array($t[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) {
            $depth++;
            continue;
        }
        if ($t === '}') {
            $depth--;
            continue;
        }
        if ($depth !== 1 || !is_array($t) || !in_array($t[0], [T_FUNCTION, T_CONST], true)) {
            continue;
        }
        $kind = $t[0] === T_FUNCTION ? 'm' : 'c';
        $name = null;
        $text = [];
        $inner = 0;
        for ($j = $i; $j < $count; $j++) {
            $u = $tokens[$j];
            if (is_array($u) && in_array($u[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            $value = is_array($u) ? $u[1] : $u;
            $text[] = $value;
            if ($kind === 'm' && $name === null && is_array($u) && $u[0] === T_STRING) {
                $name = $value;
            }
            if ($kind === 'c' && $value === '=' && $name === null) {
                for ($k = count($text) - 2; $k >= 0 && $name === null; $k--) {
                    $name = preg_match('/^\w+$/', $text[$k]) ? $text[$k] : null;
                }
            }
            if ($value === '{' || (is_array($u) && in_array($u[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) {
                $inner++;
            } elseif ($value === '}' && --$inner === 0) {
                break;
            } elseif ($value === ';' && $inner === 0) {
                break;
            }
        }
        $i = $j;
        if ($name !== null) {
            $body = implode(' ', $text);
            $callsParent = $kind === 'm' && (bool)preg_match('/\bparent :: ' . preg_quote($name, '/') . ' \(/i', $body);
            $members[$kind . ':' . ($kind === 'm' ? strtolower($name) : $name)] = [$body, $callsParent, $name];
        }
    }

    return $members;
}

/**
 * The methods and constants that the new version of a class changed or added.
 *
 * @return list<string>
 */
function sec_changed_members(string $oldCode, string $newCode): array
{
    $old = sec_members($oldCode);
    $changed = [];
    foreach (sec_members($newCode) as $key => [$body]) {
        if (($old[$key][0] ?? null) !== $body) {
            $changed[] = $key;
        }
    }

    return $changed;
}

/**
 * The changed members that a project class replaces: declared there, and for a method without a
 * call to the parent method of the same name.
 *
 * @param list<string> $changed
 *
 * @return list<string>
 */
function sec_replaced_members(string $projectCode, array $changed): array
{
    $replaced = [];
    foreach (sec_members($projectCode) as $key => [, $callsParent, $name]) {
        if (in_array($key, $changed, true) && !$callsParent) {
            $replaced[] = $name . ($key[0] === 'm' ? '()' : '');
        }
    }

    return $replaced;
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

/** @return array<string, string> package => installed version, from vendor/composer/installed.json */
function sec_installed(string $root): array
{
    $data = json_decode((string)@file_get_contents($root . '/vendor/composer/installed.json'), true);
    $versions = [];
    foreach ((array)($data['packages'] ?? $data ?? []) as $p) {
        if (isset($p['name'], $p['version'])) {
            $versions[(string)$p['name']] = ltrim((string)$p['version'], 'v');
        }
    }

    return $versions;
}

function sec_copy_dir(string $from, string $to): void
{
    @mkdir($to, 0775, true);
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($from, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST) as $f) {
        $target = $to . '/' . substr($f->getPathname(), strlen($from) + 1);
        if ($f->isDir()) {
            @mkdir($target, 0775, true);
        } else {
            copy($f->getPathname(), $target);
        }
    }
}

if (!(PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__)) {
    return;
}

if (in_array('--help', $argv, true) || in_array('-h', $argv, true)) {
    echo "Usage: check-security-fixes.php [--feed <file>] | --save-old-vendor | --overrides [--old-vendor <dir>]\n";
    exit(0);
}
$root = spryker_upgrade_project_root();
$statePath = spryker_upgrade_state_path($root);
$secFile = $statePath . '/security-fixes.md';
$rows = spryker_upgrade_md_rows($secFile);
$header = sec_release_header($secFile);
if ($rows === [] && $header === null) {
    fwrite(STDERR, "No rows in .spryker-upgrade/state/security-fixes.md\n");
    exit(2);
}
$lock = sec_lock($root . '/composer.lock');
if ($lock === []) {
    fwrite(STDERR, "composer.lock not found or empty\n");
    exit(2);
}
foreach (['--feed', '--old-vendor'] as $option) {
    $at = array_search($option, $argv, true);
    if ($at !== false && (string)($argv[$at + 1] ?? '') === '') {
        fwrite(STDERR, "$option needs a path\n");
        exit(2);
    }
}
$problems = [];

if (in_array('--save-old-vendor', $argv, true)) {
    $before = sec_lock($statePath . '/composer.lock.before');
    if ($before === []) {
        fwrite(STDERR, "Phase 0 lock not found: .spryker-upgrade/state/composer.lock.before\n");
        exit(2);
    }
    $stateDir = spryker_upgrade_state_dir($root);
    $installed = sec_installed($root) ?: $lock;
    $saved = 0;
    foreach ($rows as $row) {
        foreach (array_keys(sec_pairs($row[1] ?? '') ?? []) as $package) {
            if (sec_is_npm($package) || !isset($before[$package])) {
                continue;
            }
            $copy = $stateDir . '/old-vendor/' . $package;
            if (is_dir($copy)) {
                $saved++;
                continue;
            }
            if (!is_dir($root . '/vendor/' . $package) || ($installed[$package] ?? null) !== $before[$package]) {
                $problems[] = "$package: vendor/ has " . ($installed[$package] ?? 'no copy') . ", composer.lock.before has {$before[$package]}; run composer install on the Phase 0 lock first";
                continue;
            }
            sec_copy_dir($root . '/vendor/' . $package, $copy);
            $saved++;
        }
    }
    exit(spryker_upgrade_verdict('Old vendor copies for the security check', $problems, $stateDir . '/security-check.txt', $root, $saved));
}

$stateDir = spryker_upgrade_state_dir($root);

if (!in_array('--overrides', $argv, true)) {
    $at = array_search('--feed', $argv, true);
    $feedFile = $at !== false ? (string)$argv[$at + 1] : $stateDir . '/feed-security.xml';
    $listed = [];
    if ($header === null) {
        $problems[] = 'security-fixes.md has no line "Security releases <installed> -> <target>: <release>, <release>"';
    } else {
        [$from, $to, $releases, $bad] = $header;
        foreach ($bad as $entry) {
            $problems[] = "Security releases: \"$entry\" is not a release number";
        }
        $problems = array_merge($problems, sec_range_problems('Security releases', $from, $to, $stateDir . '/composer.lock.before', $root . '/composer.lock'));
        if ($releases !== null) {
            $listed = $releases;
            $feed = sec_feed_releases($feedFile);
            if ($feed === null) {
                $problems[] = 'no security feed at ' . spryker_upgrade_rel($feedFile, $root) . ' (save https://docs.spryker.com/feed-security.xml there, or give --feed <file>)';
            } else {
                foreach ($feed as $release) {
                    if (sec_in_range($release, $from, $to) && !in_array($release, $releases, true)) {
                        $problems[] = "security release $release of the feed is after $from and up to $to, but not in the Security releases line";
                    }
                }
                foreach (array_diff($releases, $feed) as $release) {
                    $problems[] = "security release $release is not in the security feed";
                }
            }
            foreach ($releases as $release) {
                if (array_filter($rows, static fn (array $row): bool => (bool)preg_match('/(?<![\d.])' . preg_quote($release, '/') . '(?![\d.])/', $row[0])) === []) {
                    $problems[] = "security release $release has no row (name the release in the issue cell: <issue> ($release))";
                }
            }
        }
    }
    foreach ($rows as $row) {
        $pairs = sec_pairs($row[1] ?? '');
        if (count($row) < 4 || $pairs === null) {
            $problems[] = "{$row[0]}: row does not follow | issue (release) | package: version | steps | status |";
            continue;
        }
        if ($header !== null && $header[2] !== null) {
            preg_match_all('/(?<![\d.])(' . SEC_RELEASE . ')(?![\d.])/', $row[0], $named);
            if ($named[1] === []) {
                $problems[] = "{$row[0]}: the issue cell names no release; write <issue> (<release>)";
            } elseif (array_diff($named[1], $listed) !== []) {
                $problems[] = "{$row[0]}: release " . implode(', ', array_diff($named[1], $listed)) . ' is not in the Security releases line';
            }
        }
        $parts = sec_parts($row[3], $pairs);
        if (is_string($parts)) {
            $problems[] = "{$row[0]}: $parts";
            continue;
        }
        foreach ($parts as $kind => [$status, $partPairs]) {
            $label = $kind === 'row' ? $row[0] : "{$row[0]} ($kind)";
            if (!preg_match('/^(fixed(, release step)?|not fixed: .+|not affected: .+)$/', $status)) {
                $problems[] = "$label: status \"$status\" is not in the vocabulary";
                continue;
            }
            $below = [];
            $installed = 0;
            foreach ($partPairs as $package => $fixed) {
                if (sec_is_npm($package)) {
                    $npmLock ??= sec_npm_lock($root . '/package-lock.json');
                    if ($npmLock === null) {
                        $problems[] = "$label: package-lock.json not found; npm package $package cannot be checked";
                        continue 2;
                    }
                    $versions = $npmLock[$package] ?? [];
                } else {
                    $versions = isset($lock[$package]) ? [$lock[$package]] : [];
                }
                $installed += $versions === [] ? 0 : 1;
                foreach ($versions as $version) {
                    if (version_compare($version, $fixed, '<')) {
                        $below[] = "$package $version < $fixed";
                    }
                }
            }
            $proposal = $installed === 0 ? 'not affected' : ($below === [] ? 'fixed' : 'not fixed');
            if (str_starts_with($status, 'fixed') && $proposal !== 'fixed') {
                $problems[] = "$label: status is fixed, lock says $proposal " . implode('; ', array_unique($below));
            } elseif (str_starts_with($status, 'not fixed') && $proposal === 'fixed' && !preg_match('/^not fixed: project override \S/', $status)) {
                $problems[] = "$label: status is not fixed, lock has every package at the fixed version";
            } elseif (str_starts_with($status, 'not affected') && $installed > 0) {
                $problems[] = "$label: status is not affected, but the project installs a package of the row";
            }
        }
    }
    exit(spryker_upgrade_verdict('Security fixes against the security feed and the lock files', $problems, $stateDir . '/security-check.txt', $root, count($rows)));
}

$at = array_search('--old-vendor', $argv, true);
$oldVendor = match (true) {
    $at !== false => (string)$argv[$at + 1],
    is_dir($stateDir . '/old-vendor') => $stateDir . '/old-vendor',
    is_dir($stateDir . '/vendor-baseline/vendor') => $stateDir . '/vendor-baseline/vendor',
    default => $stateDir . '/vendor-baseline',
};
if (!is_dir($oldVendor)) {
    fwrite(STDERR, "Old vendor copy not found: $oldVendor\n");
    exit(2);
}
$namespaces = spryker_upgrade_project_namespaces($root, true);
$reviewed = [];
foreach (spryker_upgrade_md_rows($stateDir . '/security-overrides.md') as $review) {
    if (preg_match('/^reviewed: \S/', $review[2] ?? '')) {
        $reviewed[$review[0] . "\0" . ($review[1] ?? '')] = true;
    }
}
$projectFiles = [];
foreach (is_dir($root . '/src') ? new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/src', FilesystemIterator::SKIP_DOTS)) : [] as $f) {
    if ($f->isFile()) {
        $projectFiles[] = $f->getPathname();
    }
}
$parents = [];
foreach ($projectFiles as $p) {
    // Generated classes and plugin wiring do not hide a fix: a plugin that the fix adds is an extra step of the row.
    if (str_ends_with($p, '.php') && !preg_match('~^src/(Orm|Generated)/|DependencyProvider\.php$~', spryker_upgrade_rel($p, $root))) {
        foreach (spryker_upgrade_parent_classes((string)file_get_contents($p)) as $parent) {
            $parents[$parent][] = $p;
        }
    }
}
$compared = 0;
foreach ($rows as $row) {
    $pairs = sec_pairs($row[1] ?? '') ?? [];
    $parts = sec_parts($row[3] ?? '', $pairs);
    foreach (is_array($parts) ? $parts : [] as [$status, $partPairs]) {
        if (!str_starts_with($status, 'fixed')) {
            continue;
        }
        foreach (array_keys($partPairs) as $package) {
            $new = $root . '/vendor/' . $package;
            if (sec_is_npm($package) || !is_dir($new)) {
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
                    $changed = sec_changed_members((string)file_get_contents($oldFile), (string)file_get_contents($f->getPathname()));
                    foreach ($parents[strtolower(str_replace('/', '\\', $m[1]))] ?? [] as $p) {
                        $replaced = sec_replaced_members((string)file_get_contents($p), $changed);
                        if ($replaced !== []) {
                            $overrides[$p] = ' (replaces ' . implode(', ', $replaced) . ')';
                        }
                    }
                } elseif (str_ends_with($rel, '.twig') && preg_match('~/(?:Yves|Zed)/([^/]+)/(?:Theme/[^/]+|Presentation)/(.+)$~', $rel, $m)) {
                    foreach ($projectFiles as $p) {
                        foreach ($namespaces as $ns) {
                            if (str_starts_with($p, $root . '/src/' . $ns . '/') && str_ends_with($p, '/' . $m[2]) && str_contains($p, '/' . $m[1] . '/')) {
                                $overrides[$p] = '';
                            }
                        }
                    }
                }
                foreach ($overrides as $override => $what) {
                    $relOverride = spryker_upgrade_rel($override, $root);
                    if (!isset($reviewed[$row[0] . "\0" . $relOverride])) {
                        $problems[] = "{$row[0]}: $package changed $rel, overridden in $relOverride$what; status must be \"not fixed: project override <file>\", or record \"| {$row[0]} | $relOverride | reviewed: <why the override does not hide the fix> |\" in security-overrides.md";
                    }
                }
            }
        }
    }
}
exit(spryker_upgrade_verdict('Security fixes against project overrides', $problems, $stateDir . '/security-check.txt', $root, $compared));

<?php

/**
 * The fixed procedures of the cypress-migration skill: the scope and inventory (Steps 1, 3, 5, 6), the
 * Composer removal (Step 2), the vendoring of tests/cypress-boilerplate/ (Step 7), the checks of the
 * vendored copy (Step 7, adapt), and the rendering of the project's cypress-tests skill (Step 10).
 *
 * Usage (from the project root):
 *   php migrate.php scope
 *   php migrate.php composer [--write]
 *   php migrate.php remove-dir --path <dir> [--confirmed]
 *   php migrate.php vendor (--from <clone-dir> | --clone [--branch <branch>]) [--dest <dir>]
 *   php migrate.php check [--dir <dir>]
 *   php migrate.php render-skill --harness <claude|copilot|vscode> --locator <attribute> [--ci-jobs <a,b>] [--dir <dir>]
 *
 * The script writes only inside the project: composer.json (composer --write), the deleted leftover
 * folder (remove-dir --confirmed), the vendored folder
 * (vendor), the clone under .ai-dev/cypress-migration/ (vendor --clone, the only network use), the
 * rendered skill (render-skill), and its detail file .ai-dev/cypress-migration/<mode>.md. It never runs
 * composer or npm: it prints the commands.
 *
 * Test seam: SPRYKER_CYPRESS_MIGRATION_PROBES names a JSON file that replaces every git call. It counts
 * only when AIDEV_HOOK_TEST=1 is set too; see
 * tests/plugins/spryker-ai-dev-sdk/skills/cypress-migration/scripts/migrate.test.php.
 *
 * Exit codes: 0 good (nothing left to do in that mode); 1 findings, or work left; 2 the script could not
 * run (usage, no composer.json in the working folder, a source that is not there).
 */

declare(strict_types=1);

const CM_PROBE_ENV = 'SPRYKER_CYPRESS_MIGRATION_PROBES';
const CM_DETAIL_DIR = '.ai-dev/cypress-migration';
const CM_PACKAGES = ['spryker/cypress-tests', 'spryker/robotframework-suite-tests'];
const CM_SOURCE_REPO = 'https://github.com/spryker-shop/b2b-demo-marketplace.git';
const CM_SOURCE_BRANCH = 'add-cypress-boilerplate';
const CM_DEST = 'tests/cypress-boilerplate';
const CM_CLONE_DIR = '.ai-dev/cypress-migration/b2b-demo-marketplace';
const CM_LOCATORS = ['data-qa', 'data-testid', 'data-cy'];
const CM_REQUIRED_ENV = ['BACK_OFFICE_URL', 'STOREFRONT_URL', 'GLUE_URL', 'MP_URL', 'GLUE_BACKEND_URL', 'PROJECT_LOCATION', 'DEFAULT_PASSWORD', 'PRODUCT_PRICE_ABOVE_THRESHOLD'];
const CM_URL_ENV = ['BACK_OFFICE_URL', 'STOREFRONT_URL', 'GLUE_URL', 'MP_URL', 'GLUE_BACKEND_URL'];
const CM_STORE_ENV = ['STORE_NAME', 'LOCALE_NAME', 'LOCALE_PREFIX', 'CURRENCY_CODE', 'COUNTRY_ISO2'];
const CM_REFERENCE_NAME = 'b2b-demo-marketplace-e2e';
const CM_FIXTURES_YML = 'tests/PyzTest/Zed/TestifyBackendApi/codeception.dynamic.fixtures.yml';
const CM_TEMPLATE = __DIR__ . '/../templates/cypress-tests-skill.md.tpl';
const CM_SKILL_DIRS = ['claude' => '.claude/skills', 'copilot' => '.github/skills'];
const CM_MAX_LINES = 12;

const CM_HELP = <<<'HELP'
Usage (from the project root):
  php migrate.php scope
  php migrate.php composer [--write]
  php migrate.php remove-dir --path <dir> [--confirmed]
  php migrate.php vendor (--from <clone-dir> | --clone [--branch <branch>]) [--dest <dir>]
  php migrate.php check [--dir <dir>]
  php migrate.php render-skill --harness <claude|copilot|vscode> --locator <attribute> [--ci-jobs <a,b>] [--dir <dir>]

scope         Steps 1, 3, 5, 6, read-only: spryker/cypress-tests and spryker/robotframework-suite-tests
              in composer.json (require, require-dev, repositories, installer-types, installer-paths),
              composer.lock and vendor/; each installer path and its git state (untracked or ignored =
              a stale build artifact, remove it with remove-dir; tracked = investigate); old-suite residue in
              .github/workflows, config/install, .github/deploy (project-ci-generator owns that removal:
              report it); .gitignore lines that name the removed suites (candidates only); the locator
              attributes in use in src/**/*.twig (data-qa, data-testid, data-cy).
composer      Step 2. The composer.json entries of the two packages: the require/require-dev entries,
              the repositories entries whose url names them, their installer-paths, and an
              installer-type no other package in composer.lock uses. --write removes them (only when
              composer.json is in Composer's own format) and prints the sync commands; it never runs
              Composer. With vendor/ present the sync is a pending step: exit 1 until composer.lock
              and vendor/ no longer hold the packages.
remove-dir    Step 2, a leftover installer folder. Without --confirmed it deletes nothing: it lists
              every file of --path with its git state (untracked or ignored). Show the list to the
              developer; after the developer's yes, run it again with --confirmed. It refuses a folder
              that holds a tracked file, a folder outside the project, a symlink and .git.
vendor        Step 7. Copies <clone>/tests/cypress-boilerplate/ to --dest (default
              tests/cypress-boilerplate), without .git and node_modules; each file keeps its mode
              (an executable script stays executable). The destination must be absent
              or empty, must not be an installer path of the removed packages, and must not be
              git-ignored. --clone runs `git clone --depth 1` of spryker-shop/b2b-demo-marketplace into
              .ai-dev/cypress-migration/ (network). A clone without the folder prints the commands to
              find and clone the branch that has it.
check         Step 7, adapt: package.json name and description changed from the reference; every
              .envs/.env.<environment> sets BACK_OFFICE_URL, STOREFRONT_URL, GLUE_URL, MP_URL,
              GLUE_BACKEND_URL, PROJECT_LOCATION, DEFAULT_PASSWORD, PRODUCT_PRICE_ABOVE_THRESHOLD (values
              are never printed); each URL host is in a deploy*.yml of the project; no store fact
              (STORE_NAME, LOCALE_NAME, LOCALE_PREFIX, CURRENCY_CODE, COUNTRY_ISO2) in .envs when
              cypress.config.ts resolves them (resolveStoreContext); cy.formatDisplayPrice exists, reads
              CURRENCY_CODE and LOCALE_NAME, passes currencyDisplay 'narrowSymbol'; the CurrencyDataHelper
              file and its enable line exist together; the folder is not git-ignored.
render-skill  Step 10. Renders cypress-tests/SKILL.md into the project skills folder (an existing
              .claude/skills or .github/skills, else the one of --harness; vscode uses the copilot
              folder) from the skill's template and the values it reads: the folder, the e2e areas and
              spec suffix, the npm scripts, the .envs files and key names. --locator is the convention
              of Step 6, --ci-jobs the jobs of Step 9: required when .github/workflows has a workflow
              file, and each must exist there; without a workflow file --ci-jobs is optional and its
              ids are rendered as given. An existing file with other content is kept; the rendered
              file goes to .ai-dev/cypress-migration/ for comparison.

Output: at most 12 lines; the detail goes to .ai-dev/cypress-migration/<mode>.md.

Exit codes: 0 good (nothing left to do in that mode); 1 findings, or work left; 2 the script could not run
(usage, no composer.json in the working folder, a source that is not there).

HELP;

// --- probes ----------------------------------------------------------------------------------------

/**
 * A git call: exit code and output. The test seam replaces it by key.
 *
 * @param list<string> $command
 * @return array{exit: int, out: string}
 */
function cm_git(string $key, array $command, string $cwd): array
{
    $path = getenv(CM_PROBE_ENV);
    if (getenv('AIDEV_HOOK_TEST') === '1' && is_string($path) && $path !== '' && is_file($path)) {
        $canned = ((array) json_decode((string) file_get_contents($path), true))[$key] ?? null;

        return is_array($canned) ? ['exit' => (int) ($canned['exit'] ?? 0), 'out' => (string) ($canned['out'] ?? '')] : ['exit' => 127, 'out' => 'git: not available'];
    }
    $process = @proc_open(array_merge(['git'], $command), [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cwd);
    if (!is_resource($process)) {
        return ['exit' => 127, 'out' => 'git: not available'];
    }
    $out = (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return ['exit' => proc_close($process), 'out' => $out];
}

// --- helpers ---------------------------------------------------------------------------------------

/**
 * @param list<string> $lines
 */
function cm_write_detail(string $root, string $mode, array $lines): string
{
    $rel = CM_DETAIL_DIR . "/{$mode}.md";
    @mkdir($root . '/' . CM_DETAIL_DIR, 0777, true);
    file_put_contents($root . '/' . $rel, "# cypress-migration {$mode} — " . date('Y-m-d H:i:s') . "\n\n" . implode("\n", array_map(static fn (string $l): string => "- {$l}", $lines)) . "\n");

    return $rel;
}

/**
 * @param list<string> $lines
 */
function cm_print(array $lines, string $detail): void
{
    if (count($lines) > CM_MAX_LINES - 1) {
        $more = count($lines) - (CM_MAX_LINES - 2);
        $lines = array_slice($lines, 0, CM_MAX_LINES - 2);
        $lines[] = "… {$more} more line(s) in {$detail}";
    }
    foreach ($lines as $line) {
        echo $line . "\n";
    }
    echo "detail: {$detail}\n";
}

/**
 * The project-relative path of a write target given as an option, or null when it does not resolve
 * inside the project root. Existing parts are resolved with their symlinks (realpath); the parts that
 * do not exist yet cannot be symlinks and are resolved by their names. The root itself is not inside.
 */
function cm_inside(string $root, string $path): ?string
{
    $rootReal = realpath($root);
    if ($rootReal === false || $path === '') {
        return null;
    }
    $parts = explode('/', str_starts_with($path, '/') ? $path : $root . '/' . $path);
    $missing = [];
    while (true) {
        $candidate = implode('/', $parts);
        $candidate = $candidate === '' ? '/' : $candidate;
        if (file_exists($candidate)) {
            $base = realpath($candidate);
            break;
        }
        if (is_link($candidate) || count($parts) <= 1) {
            return null;
        }
        array_unshift($missing, (string) array_pop($parts));
    }
    if ($base === false) {
        return null;
    }
    $resolved = explode('/', rtrim($base, '/'));
    foreach ($missing as $part) {
        if ($part === '' || $part === '.') {
            continue;
        }
        if ($part === '..') {
            array_pop($resolved);
            continue;
        }
        $resolved[] = $part;
    }
    $full = implode('/', $resolved);

    return str_starts_with($full, $rootReal . '/') ? substr($full, strlen($rootReal) + 1) : null;
}

/** @return array<string, mixed>|null */
function cm_json(string $path): ?array
{
    if (!is_file($path)) {
        return null;
    }
    $data = json_decode((string) file_get_contents($path), true);

    return is_array($data) ? $data : null;
}

function cm_mentions_package(string $text): ?string
{
    foreach (CM_PACKAGES as $package) {
        if (stripos($text, $package) !== false) {
            return $package;
        }
    }

    return null;
}

/**
 * The composer.json entries that exist only for the two packages.
 *
 * @param array<string, mixed> $composer
 * @param array<string, mixed>|null $lock
 * @return array{require: list<string>, repositories: list<array{key: int|string, url: string}>, paths: array<string, list<string>>, dropPaths: list<string>, types: list<string>, keepTypes: list<string>, unknownTypes: list<string>}
 */
function cm_inventory(array $composer, ?array $lock): array
{
    $require = [];
    foreach (['require', 'require-dev'] as $section) {
        foreach (CM_PACKAGES as $package) {
            if (isset($composer[$section][$package])) {
                $require[] = "{$section}.{$package}";
            }
        }
    }
    $repositories = [];
    foreach ((array) ($composer['repositories'] ?? []) as $key => $repo) {
        if (is_array($repo) && cm_mentions_package((string) ($repo['url'] ?? '')) !== null) {
            $repositories[] = ['key' => $key, 'url' => (string) $repo['url']];
        }
    }
    $paths = [];
    $dropPaths = [];
    foreach ((array) ($composer['extra']['installer-paths'] ?? []) as $path => $names) {
        $ours = array_values(array_intersect((array) $names, CM_PACKAGES));
        if ($ours !== []) {
            $paths[(string) $path] = $ours;
            if (array_diff((array) $names, CM_PACKAGES) === []) {
                $dropPaths[] = (string) $path;
            }
        }
    }
    $types = [];
    $keepTypes = [];
    $unknownTypes = [];
    $ourTypes = [];
    $otherTypes = [];
    foreach (['packages', 'packages-dev'] as $section) {
        foreach ((array) ($lock[$section] ?? []) as $package) {
            if (!is_array($package)) {
                continue;
            }
            if (in_array($package['name'] ?? '', CM_PACKAGES, true)) {
                $ourTypes[] = (string) ($package['type'] ?? '');
            } else {
                $otherTypes[] = (string) ($package['type'] ?? '');
            }
        }
    }
    foreach ((array) ($composer['extra']['installer-types'] ?? []) as $type) {
        $type = (string) $type;
        if ($lock === null) {
            $unknownTypes[] = $type;
        } elseif (in_array($type, $otherTypes, true)) {
            $keepTypes[] = $type;
        } elseif (in_array($type, $ourTypes, true) || $require !== []) {
            $types[] = $type;
        } else {
            $keepTypes[] = $type;
        }
    }

    return ['require' => $require, 'repositories' => $repositories, 'paths' => $paths, 'dropPaths' => $dropPaths, 'types' => $types, 'keepTypes' => $keepTypes, 'unknownTypes' => $unknownTypes];
}

/** @return list<string> */
function cm_files(string $root, string $dir, string $pattern): array
{
    if (!is_dir($root . '/' . $dir)) {
        return [];
    }
    $found = [];
    $iterator = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(
        new RecursiveDirectoryIterator($root . '/' . $dir, FilesystemIterator::SKIP_DOTS),
        static fn (SplFileInfo $f): bool => !$f->isDir() || !in_array($f->getFilename(), ['node_modules', '.git', 'Generated', 'Orm', 'vendor'], true),
    ));
    foreach ($iterator as $file) {
        if (preg_match($pattern, $file->getFilename())) {
            $found[] = substr($file->getPathname(), strlen($root) + 1);
        }
    }
    sort($found);

    return $found;
}

// --- scope -----------------------------------------------------------------------------------------

function cm_mode_scope(string $root): int
{
    $composer = cm_json($root . '/composer.json');
    if ($composer === null) {
        fwrite(STDERR, "composer.json does not parse.\n");

        return 2;
    }
    $lock = cm_json($root . '/composer.lock');
    $inv = cm_inventory($composer, $lock);
    $lines = [];
    $detail = [];
    $work = 0;
    $found = array_values(array_unique(array_map(static fn (string $r): string => substr($r, strpos($r, '.') + 1), $inv['require'])));
    if ($found === []) {
        $lines[] = 'packages: neither package in composer.json — skip Step 2; continue with Step 6 and Step 7';
    } else {
        $work++;
        $lines[] = 'packages: ' . implode(', ', $inv['require']) . ' — Step 2 (php migrate.php composer)';
    }
    $installed = [];
    foreach (CM_PACKAGES as $package) {
        if (is_dir($root . '/vendor/' . $package)) {
            $installed[] = $package;
        }
    }
    $inLock = false;
    foreach (['packages', 'packages-dev'] as $section) {
        foreach ((array) ($lock[$section] ?? []) as $locked) {
            $inLock = $inLock || (is_array($locked) && in_array($locked['name'] ?? '', CM_PACKAGES, true));
        }
    }
    $lines[] = 'install state: ' . (is_dir($root . '/vendor') ? 'vendor/ exists (standalone: sync the lock and vendor/ after the edit)' : 'no vendor/ (pre-boot: edit composer.json only; the first boot syncs)') . '; composer.lock ' . ($inLock ? 'lists them' : 'does not list them');
    foreach ($inv['repositories'] as $repo) {
        $detail[] = "repositories[{$repo['key']}]: {$repo['url']}";
    }
    foreach ($inv['paths'] as $path => $names) {
        $detail[] = "installer-paths {$path}: " . implode(', ', $names);
    }
    // Leftover installer directories.
    foreach (array_keys($inv['paths']) as $path) {
        $dir = rtrim($path, '/');
        if (!is_dir($root . '/' . $dir)) {
            continue;
        }
        $status = cm_git('status', ['status', '--porcelain', '--ignored', '--', $dir], $root);
        $code = substr(ltrim($status['out']), 0, 2);
        $state = match (true) {
            $status['exit'] !== 0 => 'git state not read (' . mb_strimwidth(trim($status['out']), 0, 80, '…') . ')',
            in_array($code, ['??', '!!'], true) => ($code === '!!' ? 'untracked and ignored' : 'untracked') . " — a stale build artifact: php migrate.php remove-dir --path {$dir} lists its files; ask the developer before --confirmed",
            trim($status['out']) === '' => 'tracked — investigate before touching it',
            default => 'tracked, changed — investigate before touching it',
        };
        $work++;
        $lines[] = "installer dir: {$dir}/ {$state}";
    }
    // Step 3 residue: project-ci-generator owns the removal.
    $residue = [];
    foreach (['config/install', '.github/deploy'] as $dir) {
        foreach (cm_files($root, $dir, '/\.ya?ml$/') as $file) {
            if (preg_match('/robot|cypress/i', basename($file)) && !str_contains($file, 'cypress-boilerplate')) {
                $residue[] = $file;
            }
        }
    }
    foreach (cm_files($root, '.github/workflows', '/\.ya?ml$/') as $file) {
        foreach (preg_split('/\r\n|\r|\n/', (string) file_get_contents($root . '/' . $file)) ?: [] as $n => $line) {
            if (preg_match('/cypress-tests|robotframework|REMOVE FOR PROJECT|\brobot\b/i', $line)) {
                $residue[] = $file . ':' . ($n + 1) . ' ' . trim($line);
            }
        }
    }
    if ($residue !== []) {
        $work++;
        $lines[] = 'old-suite residue: ' . count($residue) . ' (first: ' . mb_strimwidth($residue[0], 0, 100, '…') . ') — removal is project-ci-generator\'s: under the wizard report it as its gap';
        foreach ($residue as $r) {
            $detail[] = "residue: {$r}";
        }
    } else {
        $lines[] = 'old-suite residue: none in .github/workflows, config/install, .github/deploy';
    }
    // Step 5 candidates.
    $ignore = is_file($root . '/.gitignore') ? (preg_split('/\r\n|\r|\n/', (string) file_get_contents($root . '/.gitignore')) ?: []) : [];
    $candidates = [];
    foreach ($ignore as $n => $line) {
        foreach (array_merge(['cypress-tests', 'robot'], array_map(static fn (string $p): string => rtrim($p, '/'), array_keys($inv['paths']))) as $needle) {
            if ($needle !== '' && stripos($line, $needle) !== false && !str_contains($line, 'cypress-boilerplate')) {
                $candidates[] = '.gitignore:' . ($n + 1) . ' ' . trim($line);
                break;
            }
        }
    }
    $lines[] = '.gitignore: ' . ($candidates === [] ? 'no line names the removed suites' : count($candidates) . ' candidate line(s) (' . implode('; ', array_slice($candidates, 0, 2)) . ') — remove only lines you confirm are dead');
    foreach ($candidates as $c) {
        $detail[] = "gitignore candidate: {$c}";
    }
    // Step 6 locator convention.
    $counts = array_fill_keys(CM_LOCATORS, 0);
    foreach (cm_files($root, 'src', '/\.twig$/') as $file) {
        $text = (string) file_get_contents($root . '/' . $file);
        foreach (CM_LOCATORS as $attr) {
            if (str_contains($text, $attr . '=')) {
                $counts[$attr]++;
            }
        }
    }
    arsort($counts);
    $used = array_filter($counts);
    $summary = implode(', ', array_map(static fn (string $a, int $c): string => "{$a} {$c}", array_keys($counts), $counts));
    if ($used === []) {
        $lines[] = "locators (twig files): {$summary} — none in use: data-qa is the default; confirm it with the person";
    } else {
        $lines[] = "locators (twig files): {$summary} — use " . array_key_first($used) . (count($used) > 1 ? ' (several in use: the most used one)' : '');
    }
    $path = cm_write_detail($root, 'scope', array_merge($lines, $detail));
    cm_print($lines, $path);

    return $work === 0 ? 0 : 1;
}

// --- composer --------------------------------------------------------------------------------------

function cm_mode_composer(string $root, bool $write): int
{
    $original = (string) file_get_contents($root . '/composer.json');
    $composer = json_decode($original, true);
    $object = json_decode($original, false);
    if (!is_array($composer) || !$object instanceof stdClass) {
        fwrite(STDERR, "composer.json does not parse.\n");

        return 2;
    }
    $lock = cm_json($root . '/composer.lock');
    $inv = cm_inventory($composer, $lock);
    $plan = [];
    foreach ($inv['require'] as $entry) {
        $plan[] = "remove {$entry}";
    }
    foreach ($inv['repositories'] as $repo) {
        $plan[] = "remove repositories[{$repo['key']}] ({$repo['url']})";
    }
    foreach ($inv['paths'] as $path => $names) {
        $plan[] = in_array($path, $inv['dropPaths'], true) ? "remove extra.installer-paths \"{$path}\"" : "remove " . implode(', ', $names) . " from extra.installer-paths \"{$path}\" (other packages stay)";
    }
    foreach ($inv['types'] as $type) {
        $plan[] = "remove extra.installer-types \"{$type}\" (no other package in composer.lock has it)";
    }
    $lines = [];
    $sync = 'next (standalone, network): composer update --lock, then composer install — the lock and vendor/ still hold the packages';
    if ($plan === []) {
        $lines[] = 'composer.json: nothing of the two packages left';
        $pending = false;
        foreach (CM_PACKAGES as $package) {
            $pending = $pending || is_dir($root . '/vendor/' . $package);
        }
        foreach (['packages', 'packages-dev'] as $section) {
            foreach ((array) ($lock[$section] ?? []) as $locked) {
                $pending = $pending || (is_array($locked) && in_array($locked['name'] ?? '', CM_PACKAGES, true));
            }
        }
        $pending = $pending && is_dir($root . '/vendor');
        if ($pending) {
            $lines[] = $sync;
        }
        $path = cm_write_detail($root, 'composer', $lines);
        cm_print($lines, $path);

        return $pending ? 1 : 0;
    }
    $notes = [];
    foreach ($inv['keepTypes'] as $type) {
        $notes[] = "keep extra.installer-types \"{$type}\": another package in composer.lock has it";
    }
    foreach ($inv['unknownTypes'] as $type) {
        $notes[] = "extra.installer-types \"{$type}\": no composer.lock to tell whether another package uses it — decide by hand";
    }
    $flags = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;
    $composerFormat = json_encode($object, $flags) . "\n" === $original;
    if (!$write) {
        $lines[] = 'composer.json: ' . count($plan) . ' change(s) planned — run with --write (' . implode('; ', array_slice($plan, 0, 2)) . (count($plan) > 2 ? '; …' : '') . ')';
        if (!$composerFormat) {
            $lines[] = "composer.json is not in Composer's own format: --write refuses; make the changes by hand";
        }
        foreach ($notes as $note) {
            $lines[] = $note;
        }
        $path = cm_write_detail($root, 'composer', array_merge($lines, $plan));
        cm_print($lines, $path);

        return 1;
    }
    if (!$composerFormat) {
        $lines[] = "composer.json is not in Composer's own format, so the script does not rewrite it — make these changes by hand:";
        foreach ($plan as $p) {
            $lines[] = "  {$p}";
        }
        $path = cm_write_detail($root, 'composer', $lines);
        cm_print($lines, $path);

        return 1;
    }
    foreach (['require', 'require-dev'] as $section) {
        foreach (CM_PACKAGES as $package) {
            if (isset($object->{$section}) && property_exists($object->{$section}, $package)) {
                unset($object->{$section}->{$package});
            }
        }
    }
    if (isset($object->repositories)) {
        $drop = array_column($inv['repositories'], 'key');
        if (is_array($object->repositories)) {
            $object->repositories = array_values(array_filter($object->repositories, static fn ($k): bool => !in_array($k, $drop, true), ARRAY_FILTER_USE_KEY));
        } else {
            foreach ($drop as $key) {
                unset($object->repositories->{$key});
            }
        }
        if ((array) $object->repositories === []) {
            unset($object->repositories);
        }
    }
    if (isset($object->extra->{'installer-paths'})) {
        foreach ($inv['paths'] as $path => $names) {
            if (in_array($path, $inv['dropPaths'], true)) {
                unset($object->extra->{'installer-paths'}->{$path});
            } else {
                $object->extra->{'installer-paths'}->{$path} = array_values(array_diff($object->extra->{'installer-paths'}->{$path}, CM_PACKAGES));
            }
        }
        if ((array) $object->extra->{'installer-paths'} === []) {
            unset($object->extra->{'installer-paths'});
        }
    }
    if (isset($object->extra->{'installer-types'}) && $inv['types'] !== []) {
        $object->extra->{'installer-types'} = array_values(array_diff($object->extra->{'installer-types'}, $inv['types']));
        if ($object->extra->{'installer-types'} === []) {
            unset($object->extra->{'installer-types'});
        }
    }
    file_put_contents($root . '/composer.json', json_encode($object, $flags) . "\n");
    $lines[] = 'composer.json: ' . count($plan) . ' change(s) written';
    foreach ($notes as $note) {
        $lines[] = $note;
    }
    $pending = is_dir($root . '/vendor');
    $lines[] = $pending ? $sync : 'next: nothing now — pre-boot, the first boot\'s composer install syncs composer.lock and vendor/';
    $path = cm_write_detail($root, 'composer', array_merge($lines, $plan));
    cm_print($lines, $path);

    return $pending ? 1 : 0;
}

// --- remove-dir ------------------------------------------------------------------------------------

/**
 * A leftover installer folder: list every file with its git state; delete only with --confirmed.
 *
 * @param array<string, string|bool> $options
 */
function cm_mode_remove_dir(string $root, array $options): int
{
    $given = is_string($options['path'] ?? null) ? rtrim((string) $options['path'], '/') : '';
    $dir = $given === '' ? null : cm_inside($root, $given);
    if ($dir === null || is_link(str_starts_with($given, '/') ? $given : $root . '/' . $given) || in_array('.git', explode('/', $dir), true)) {
        fwrite(STDERR, "remove-dir needs --path <folder> inside the project root (not a symlink, not .git): nothing deleted.\n");

        return 2;
    }
    $lines = [];
    if (!is_dir($root . '/' . $dir)) {
        $lines[] = "{$dir}/: no such folder — nothing to delete";
        $path = cm_write_detail($root, 'remove-dir', $lines);
        cm_print($lines, $path);

        return 0;
    }
    $tracked = cm_git('ls-files', ['ls-files', '-z', '--', $dir], $root);
    $ignoredOut = cm_git('ls-files-ignored', ['ls-files', '-z', '--others', '--ignored', '--exclude-standard', '--', $dir], $root);
    if ($tracked['exit'] !== 0 || $ignoredOut['exit'] !== 0) {
        $failed = $tracked['exit'] !== 0 ? $tracked : $ignoredOut;
        $lines[] = "{$dir}/: git state not read (" . mb_strimwidth(trim($failed['out']), 0, 80, '…') . ') — nothing deleted; investigate by hand';
        $path = cm_write_detail($root, 'remove-dir', $lines);
        cm_print($lines, $path);

        return 1;
    }
    $trackedFiles = array_values(array_filter(explode("\0", $tracked['out'])));
    if ($trackedFiles !== []) {
        $lines[] = "{$dir}/ holds " . count($trackedFiles) . " tracked file(s) (first: {$trackedFiles[0]}) — nothing deleted; investigate before touching it";
        $path = cm_write_detail($root, 'remove-dir', array_merge($lines, array_map(static fn (string $f): string => "tracked: {$f}", $trackedFiles)));
        cm_print($lines, $path);

        return 1;
    }
    $ignored = array_flip(array_filter(explode("\0", $ignoredOut['out'])));
    $files = [];
    $entries = [];
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/' . $dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($iterator as $item) {
        // A symlink is a file here: it is removed, never followed.
        $leaf = $item->isLink() || !$item->isDir();
        $entries[] = [$item->getPathname(), $leaf];
        if ($leaf) {
            $rel = substr($item->getPathname(), strlen($root) + 1);
            $files[] = (isset($ignored[$rel]) ? 'ignored: ' : 'untracked: ') . $rel;
        }
    }
    sort($files);
    $countIgnored = count(array_filter($files, static fn (string $f): bool => str_starts_with($f, 'ignored: ')));
    $summary = "{$dir}/ holds " . count($files) . ' file(s), none tracked: ' . (count($files) - $countIgnored) . " untracked, {$countIgnored} ignored";
    if (($options['confirmed'] ?? false) !== true) {
        $lines[] = "{$summary} — nothing deleted";
        foreach (array_slice($files, 0, 5) as $file) {
            $lines[] = "  {$file}";
        }
        $lines[] = 'show the list to the developer and ask; after a yes: php migrate.php remove-dir --path ' . $dir . ' --confirmed';
        $path = cm_write_detail($root, 'remove-dir', array_merge($lines, $files));
        cm_print($lines, $path);

        return 1;
    }
    foreach ($entries as [$entry, $leaf]) {
        $leaf ? unlink($entry) : rmdir($entry);
    }
    rmdir($root . '/' . $dir);
    $lines[] = "deleted: {$summary}";
    $path = cm_write_detail($root, 'remove-dir', array_merge($lines, $files));
    cm_print($lines, $path);

    return 0;
}

// --- vendor ----------------------------------------------------------------------------------------

/**
 * @param array<string, string|bool> $options
 */
function cm_mode_vendor(string $root, array $options): int
{
    $given = rtrim(is_string($options['dest'] ?? null) ? (string) $options['dest'] : CM_DEST, '/');
    $dest = cm_inside($root, $given);
    if ($dest === null) {
        fwrite(STDERR, "--dest {$given} is not inside the project root (symlinks resolved): nothing copied.\n");

        return 2;
    }
    $lines = [];
    $composer = cm_json($root . '/composer.json') ?? [];
    $inv = cm_inventory($composer, cm_json($root . '/composer.lock'));
    foreach (array_keys($inv['paths']) as $path) {
        if (rtrim($path, '/') === $dest) {
            fwrite(STDERR, "--dest {$dest} is the installer path of a removed package: pick another folder (tests/cypress-boilerplate is the convention).\n");

            return 2;
        }
    }
    if (is_dir($root . '/' . $dest) && array_diff(scandir($root . '/' . $dest) ?: [], ['.', '..']) !== []) {
        $lines[] = "{$dest}/ exists and is not empty — nothing copied; compare it with the source by hand";
        $path = cm_write_detail($root, 'vendor', $lines);
        cm_print($lines, $path);

        return 1;
    }
    $ignored = cm_git('check-ignore', ['check-ignore', '-v', '--no-index', $dest], $root);
    if ($ignored['exit'] === 0) {
        $lines[] = "{$dest}/ is git-ignored (" . trim($ignored['out']) . ') — remove the stale .gitignore rule (Step 5) or pick another folder; nothing copied';
        $path = cm_write_detail($root, 'vendor', $lines);
        cm_print($lines, $path);

        return 1;
    }
    if (($options['clone'] ?? false) === true) {
        if (file_exists($root . '/' . CM_CLONE_DIR)) {
            fwrite(STDERR, CM_CLONE_DIR . " exists: pass --from " . CM_CLONE_DIR . ", or delete it and clone again.\n");

            return 2;
        }
        @mkdir(dirname($root . '/' . CM_CLONE_DIR), 0777, true);
        $branch = is_string($options['branch'] ?? null) ? ['--branch', (string) $options['branch']] : [];
        $clone = cm_git('clone', array_merge(['clone', '--depth', '1'], $branch, [CM_SOURCE_REPO, CM_CLONE_DIR]), $root);
        if ($clone['exit'] !== 0) {
            fwrite(STDERR, 'git clone failed (exit ' . $clone['exit'] . '): ' . mb_strimwidth(trim($clone['out']), 0, 300, '…') . "\n");

            return 2;
        }
        $from = $root . '/' . CM_CLONE_DIR;
        $lines[] = 'cloned: ' . CM_SOURCE_REPO . ($branch === [] ? '' : " (branch {$branch[1]})") . ' into ' . CM_CLONE_DIR . '/ — delete it after the copy';
    } elseif (is_string($options['from'] ?? null)) {
        $from = (string) realpath((string) $options['from']);
        if ($from === '' || !is_dir($from)) {
            fwrite(STDERR, "--from {$options['from']}: no such folder.\n");

            return 2;
        }
    } else {
        fwrite(STDERR, "vendor needs --from <clone-dir> or --clone.\n");

        return 2;
    }
    $source = $from . '/' . CM_DEST;
    if (!is_file($source . '/package.json')) {
        $lines[] = 'the source has no ' . CM_DEST . '/package.json — the boilerplate is not on this branch. Find the branch and clone it:';
        $lines[] = '  git ls-remote --heads ' . CM_SOURCE_REPO . '   (it was developed on ' . CM_SOURCE_BRANCH . ')';
        $lines[] = '  php migrate.php vendor --clone --branch <branch-with-the-boilerplate>   (delete ' . CM_CLONE_DIR . '/ first)';
        $path = cm_write_detail($root, 'vendor', $lines);
        cm_print($lines, $path);

        return 1;
    }
    $copied = 0;
    $iterator = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(
        new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS),
        static fn (SplFileInfo $f): bool => !in_array($f->getFilename(), ['.git', 'node_modules'], true),
    ), RecursiveIteratorIterator::SELF_FIRST);
    @mkdir($root . '/' . $dest, 0777, true);
    foreach ($iterator as $item) {
        $target = $root . '/' . $dest . '/' . substr($item->getPathname(), strlen($source) + 1);
        if ($item->isDir()) {
            @mkdir($target, 0777, true);
        } else {
            copy($item->getPathname(), $target);
            @chmod($target, fileperms($item->getPathname()) & 0777);
            $copied++;
        }
    }
    $lines[] = "copied: {$copied} file(s) to {$dest}/ (no .git, no node_modules)";
    $lines[] = 'next: adapt the copy (SKILL.md Step 7), then php migrate.php check' . ($dest === CM_DEST ? '' : " --dir {$dest}");
    $path = cm_write_detail($root, 'vendor', $lines);
    cm_print($lines, $path);

    return 0;
}

// --- check -----------------------------------------------------------------------------------------

/** @return array<string, string> key => value of a dotenv file */
function cm_env(string $path): array
{
    $values = [];
    foreach (preg_split('/\r\n|\r|\n/', (string) file_get_contents($path)) ?: [] as $line) {
        if (preg_match('/^\s*(?:export\s+)?([A-Z][A-Z0-9_]*)\s*=\s*(.*?)\s*$/', $line, $m)) {
            $values[$m[1]] = trim($m[2], "\"'");
        }
    }

    return $values;
}

function cm_mode_check(string $root, string $dir): int
{
    $base = $root . '/' . $dir;
    if (!is_file($base . '/package.json')) {
        fwrite(STDERR, "No {$dir}/package.json: vendor the boilerplate first (php migrate.php vendor), or pass --dir.\n");

        return 2;
    }
    $findings = [];
    $info = [];
    $package = cm_json($base . '/package.json') ?? [];
    if (($package['name'] ?? '') === CM_REFERENCE_NAME || stripos((string) ($package['description'] ?? ''), 'Demo Shop') !== false) {
        $findings[] = "{$dir}/package.json: name or description is still the reference's (" . ($package['name'] ?? '') . ') — set the project\'s own';
    }
    // .envs files.
    $envFiles = glob($base . '/.envs/.env.*') ?: [];
    sort($envFiles);
    $hosts = '';
    foreach (glob($root . '/deploy*.yml') ?: [] as $deploy) {
        $hosts .= (string) file_get_contents($deploy) . "\n";
    }
    $config = is_file($base . '/cypress.config.ts') ? (string) file_get_contents($base . '/cypress.config.ts') : '';
    $resolves = str_contains($config, 'resolveStoreContext');
    if ($envFiles === []) {
        $findings[] = "{$dir}/.envs/: no .env.<environment> file";
    }
    foreach ($envFiles as $file) {
        $rel = $dir . '/.envs/' . basename($file);
        $env = cm_env($file);
        $missing = array_values(array_filter(CM_REQUIRED_ENV, static fn (string $k): bool => ($env[$k] ?? '') === ''));
        if ($missing !== []) {
            $findings[] = "{$rel}: not set: " . implode(', ', $missing);
        }
        foreach (CM_URL_ENV as $key) {
            $host = parse_url($env[$key] ?? '', PHP_URL_HOST);
            if (is_string($host) && $host !== '' && $hosts !== '' && !str_contains($hosts, $host)) {
                $findings[] = "{$rel}: {$key} host {$host} is in no deploy*.yml of the project";
            }
        }
        $store = array_values(array_intersect(CM_STORE_ENV, array_keys($env)));
        if ($store !== [] && $resolves) {
            $findings[] = "{$rel}: sets " . implode(', ', $store) . ' — cypress.config.ts resolves them (resolveStoreContext); remove them';
        } elseif ($store !== []) {
            $info[] = "{$rel}: sets " . implode(', ', $store) . ' — this copy has no resolveStoreContext and reads them from .envs';
        }
    }
    if ($hosts === '') {
        $info[] = 'no deploy*.yml at the project root: the URL hosts are not compared';
    }
    // cy.formatDisplayPrice.
    $price = null;
    foreach (cm_files($root, $dir . '/cypress/support', '/\.[jt]s$/') as $file) {
        $text = (string) file_get_contents($root . '/' . $file);
        $at = strpos($text, 'formatDisplayPrice');
        if ($at !== false && !str_ends_with($file, '.d.ts')) {
            $price = [$file, implode("\n", array_slice(preg_split('/\r\n|\r|\n/', substr($text, $at)) ?: [], 0, 40))];
            break;
        }
    }
    if ($price === null) {
        $findings[] = 'cy.formatDisplayPrice: not found under cypress/support/ — add it before a spec asserts a price';
    } else {
        foreach (['CURRENCY_CODE' => 'does not read the currency from CURRENCY_CODE', 'LOCALE_NAME' => 'does not read the locale from LOCALE_NAME', 'narrowSymbol' => "does not pass currencyDisplay: 'narrowSymbol'"] as $needle => $what) {
            if (!str_contains($price[1], $needle)) {
                $findings[] = "cy.formatDisplayPrice ({$price[0]}) {$what}";
            }
        }
    }
    // CurrencyDataHelper pair.
    $helpers = glob($root . '/tests/*Test/Shared/Currency/_support/Helper/CurrencyDataHelper.php') ?: [];
    $fixturesYml = is_file($root . '/' . CM_FIXTURES_YML) ? (string) file_get_contents($root . '/' . CM_FIXTURES_YML) : null;
    $enabled = $fixturesYml !== null && preg_match('/^\s*-\s*\\\\?\w+Test\\\\Shared\\\\Currency\\\\Helper\\\\CurrencyDataHelper\s*$/m', $fixturesYml) === 1;
    if ($helpers === [] && !$enabled) {
        $findings[] = 'CurrencyDataHelper: neither the project helper nor its enable line in ' . CM_FIXTURES_YML;
    } elseif ($helpers === []) {
        $findings[] = 'CurrencyDataHelper: enabled in ' . CM_FIXTURES_YML . ' but no tests/<Ns>Test/Shared/Currency/_support/Helper/CurrencyDataHelper.php';
    } elseif (!$enabled) {
        $findings[] = 'CurrencyDataHelper: ' . substr($helpers[0], strlen($root) + 1) . ' exists but ' . ($fixturesYml === null ? CM_FIXTURES_YML . ' is absent' : 'is not enabled in ' . CM_FIXTURES_YML);
    }
    // Not git-ignored.
    $ignored = cm_git('check-ignore', ['check-ignore', '-v', '--no-index', $dir], $root);
    if ($ignored['exit'] === 0) {
        $findings[] = "{$dir}/ is git-ignored: " . trim($ignored['out']);
    }
    $lines = [$findings === [] ? "check: {$dir} — no finding" : 'check: ' . count($findings) . " finding(s) in {$dir}"];
    foreach ($findings as $f) {
        $lines[] = "  {$f}";
    }
    $path = cm_write_detail($root, 'check', array_merge($lines, array_map(static fn (string $i): string => "info: {$i}", $info)));
    cm_print($lines, $path);

    return $findings === [] ? 0 : 1;
}

// --- render-skill ----------------------------------------------------------------------------------

/** @return list<string> the job ids of a workflow: the keys directly under `jobs:` */
function cm_job_ids(string $workflow): array
{
    $ids = [];
    $indent = null;
    $inJobs = false;
    foreach (preg_split('/\r\n|\r|\n/', $workflow) ?: [] as $line) {
        if (trim($line) === '' || str_starts_with(ltrim($line), '#')) {
            continue;
        }
        $width = strlen($line) - strlen(ltrim($line, ' '));
        if ($width === 0) {
            $inJobs = preg_match('/^jobs:\s*$/', $line) === 1;
            $indent = null;
            continue;
        }
        if (!$inJobs) {
            continue;
        }
        $indent ??= $width;
        if ($width === $indent && preg_match('/^\s*([A-Za-z0-9_-]+):\s*$/', $line, $m)) {
            $ids[] = $m[1];
        }
    }

    return $ids;
}

/**
 * @param array<string, string|bool> $options
 */
function cm_mode_render(string $root, string $dir, array $options): int
{
    // VS Code Copilot reads the same skills folder as GitHub Copilot.
    $harness = ($options['harness'] ?? null) === 'vscode' ? 'copilot' : ($options['harness'] ?? null);
    $locator = $options['locator'] ?? null;
    $jobs = is_string($options['ci-jobs'] ?? null) ? array_values(array_filter(array_map('trim', explode(',', (string) $options['ci-jobs'])))) : [];
    $workflows = cm_files($root, '.github/workflows', '/\.ya?ml$/');
    if (!is_string($harness) || !isset(CM_SKILL_DIRS[$harness]) || !is_string($locator) || preg_match('/^data-[a-z0-9-]+$/', $locator) !== 1 || ($jobs === [] && $workflows !== [])) {
        fwrite(STDERR, "render-skill needs --harness claude|copilot|vscode, --locator data-<name> and, when .github/workflows has a workflow file, --ci-jobs <a,b>.\n");

        return 2;
    }
    $base = $root . '/' . $dir;
    $package = cm_json($base . '/package.json');
    if ($package === null) {
        fwrite(STDERR, "No {$dir}/package.json: vendor the boilerplate first, or pass --dir.\n");

        return 2;
    }
    $lines = [];
    $known = [];
    foreach ($workflows as $file) {
        $known = array_merge($known, cm_job_ids((string) file_get_contents($root . '/' . $file)));
    }
    // Without a workflow file the job ids belong to another CI system: they are rendered as given.
    $unknown = $workflows === [] ? [] : array_values(array_diff($jobs, $known));
    if ($unknown !== []) {
        $lines[] = 'not rendered: no job ' . implode(', ', $unknown) . ' in .github/workflows — pass the job ids of Step 9';
        $path = cm_write_detail($root, 'render-skill', $lines);
        cm_print($lines, $path);

        return 1;
    }
    $scripts = (array) ($package['scripts'] ?? []);
    $scriptRows = '';
    foreach ($scripts as $name => $command) {
        $scriptRows .= '| `npm run ' . $name . '` | `' . str_replace('|', '\\|', (string) $command) . "` |\n";
    }
    $areas = array_values(array_filter(array_map('basename', glob($base . '/cypress/e2e/*', GLOB_ONLYDIR) ?: [])));
    $suffixes = [];
    foreach (cm_files($root, $dir . '/cypress/e2e', '/\.(cy|spec)\.[jt]s$/') as $spec) {
        preg_match('/(\.(?:cy|spec)\.[jt]s)$/', $spec, $m);
        $suffixes[$m[1]] = ($suffixes[$m[1]] ?? 0) + 1;
    }
    arsort($suffixes);
    $suffix = (string) (array_key_first($suffixes) ?? '.cy.ts');
    $envFiles = array_map('basename', glob($base . '/.envs/.env.*') ?: []);
    sort($envFiles);
    $keys = [];
    foreach (glob($base . '/.envs/.env.*') ?: [] as $file) {
        $keys = array_merge($keys, array_keys(cm_env($file)));
    }
    $keys = array_values(array_unique($keys));
    sort($keys);
    $gate = array_values(array_filter(['lint:check', 'prettier:check'], static fn (string $s): bool => isset($scripts[$s])));
    $gateText = $gate === [] ? '      (no lint:check or prettier:check script in package.json: add them, then render again)' : implode("\n", array_map(static fn (string $s): string => "      npm run {$s}", $gate));
    $replace = [
        '{{DIR}}' => $dir,
        '{{LOCATOR}}' => $locator,
        '{{AREAS}}' => $areas === [] ? '(none yet)' : implode(', ', array_map(static fn (string $a): string => "`{$a}`", $areas)),
        '{{SPEC_SUFFIX}}' => $suffix,
        '{{SCRIPTS}}' => rtrim($scriptRows, "\n"),
        '{{ENV_FILES}}' => $envFiles === [] ? '(none)' : implode(', ', array_map(static fn (string $f): string => "`.envs/{$f}`", $envFiles)),
        '{{ENV_KEYS}}' => $keys === [] ? '(none)' : implode(', ', array_map(static fn (string $k): string => "`{$k}`", $keys)),
        '{{CI}}' => $jobs === []
            ? 'No CI job runs this suite yet. When a CI job runs it, name the job here.'
            : 'The jobs ' . implode(', ', array_map(static fn (string $j): string => "`{$j}`", $jobs)) . " run the lint and format checks and the E2E suite. A failure in one of them blocks\nthe pull request.",
        '{{GATE}}' => $gateText,
        '{{RUN}}' => isset($scripts['cy:run']) ? 'npm run cy:run' : 'npx cypress run',
    ];
    $content = strtr((string) file_get_contents(CM_TEMPLATE), $replace);
    $folder = is_dir($root . '/' . CM_SKILL_DIRS[$harness]) ? CM_SKILL_DIRS[$harness] : null;
    foreach (CM_SKILL_DIRS as $candidate) {
        $folder ??= is_dir($root . '/' . $candidate) ? $candidate : null;
    }
    $folder ??= CM_SKILL_DIRS[$harness];
    $target = $folder . '/cypress-tests/SKILL.md';
    if (is_file($root . '/' . $target) && (string) file_get_contents($root . '/' . $target) !== $content) {
        @mkdir($root . '/' . CM_DETAIL_DIR, 0777, true);
        file_put_contents($root . '/' . CM_DETAIL_DIR . '/cypress-tests.SKILL.md', $content);
        $lines[] = "{$target} exists with other content — kept; the rendered file is " . CM_DETAIL_DIR . '/cypress-tests.SKILL.md: compare and merge by hand';
        $path = cm_write_detail($root, 'render-skill', $lines);
        cm_print($lines, $path);

        return 1;
    }
    @mkdir(dirname($root . '/' . $target), 0777, true);
    file_put_contents($root . '/' . $target, $content);
    $lines[] = "rendered: {$target} — locator {$locator}, " . count($scripts) . ' npm script(s), ' . count($areas) . ' e2e area(s), CI jobs ' . ($jobs === [] ? 'none' : implode(', ', $jobs));
    $lines[] = 'if the other skills of ' . $folder . '/ use another frontmatter or layout, align the file to them';
    $path = cm_write_detail($root, 'render-skill', $lines);
    cm_print($lines, $path);

    return 0;
}

// --- main ------------------------------------------------------------------------------------------

/**
 * @param list<string> $argv
 */
function cm_main(array $argv): int
{
    $args = array_slice($argv, 1);
    if ($args === [] || array_intersect($args, ['--help', '-h', 'help']) !== []) {
        echo CM_HELP;

        return $args === [] ? 2 : 0;
    }
    $mode = array_shift($args);
    if (!in_array($mode, ['scope', 'composer', 'remove-dir', 'vendor', 'check', 'render-skill'], true)) {
        fwrite(STDERR, "Unknown mode {$mode}. Run: php migrate.php --help\n");

        return 2;
    }
    $options = [];
    $valued = ['--from', '--branch', '--dest', '--dir', '--path', '--harness', '--locator', '--ci-jobs'];
    $flags = ['--write', '--clone', '--confirmed'];
    for ($i = 0, $n = count($args); $i < $n; $i++) {
        if (in_array($args[$i], $valued, true) && isset($args[$i + 1])) {
            $options[substr($args[$i], 2)] = $args[++$i];
        } elseif (in_array($args[$i], $flags, true)) {
            $options[substr($args[$i], 2)] = true;
        } else {
            fwrite(STDERR, "Unknown argument {$args[$i]}. Run: php migrate.php --help\n");

            return 2;
        }
    }
    $root = (string) realpath((string) getcwd());
    if (!is_file($root . '/composer.json')) {
        fwrite(STDERR, "No composer.json in {$root}: run from the project root.\n");

        return 2;
    }
    $dir = rtrim(is_string($options['dir'] ?? null) ? (string) $options['dir'] : CM_DEST, '/');

    return match ($mode) {
        'scope' => cm_mode_scope($root),
        'composer' => cm_mode_composer($root, ($options['write'] ?? false) === true),
        'remove-dir' => cm_mode_remove_dir($root, $options),
        'vendor' => cm_mode_vendor($root, $options),
        'check' => cm_mode_check($root, $dir),
        'render-skill' => cm_mode_render($root, $dir, $options),
    };
}

if (realpath($argv[0] ?? '') === __FILE__) {
    exit(cm_main($argv));
}

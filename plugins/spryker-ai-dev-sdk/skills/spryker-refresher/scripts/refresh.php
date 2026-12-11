<?php

/**
 * The post-change command chain of a Spryker project: which console commands a set of changed files
 * needs, in which order, and running them.
 *
 * Usage (from the project root):
 *   php refresh.php plan [<file>...] [--base <ref>] [--store <STORE>]... [--router <app>[,<app>]]
 *                        [--symptom yves-twig-stale|zed-twig-stale]... [--deploy-file <file>] [--print-only]
 *   php refresh.php run [--from <step>] [--only <step>[,<step>]] [--skip <step>[,<step>]] [--force]
 *   php refresh.php table
 *   php refresh.php full
 *
 * plan: the changed files come from the arguments, or from git (the working tree and untracked files
 *   against HEAD, or against --base); with --symptom and no file, git is not read. An argument is a
 *   path (relative, or absolute under the project root), or <status>:<path> with status A, M or D,
 *   or R:<old>-><new>. A bare path is A when the base commit does not have it, D when it is gone, M
 *   when it differs from the base commit; a bare path in the base commit without a diff is a
 *   "status unknown" decision, and a bare path that is neither on disk nor in the base commit is
 *   "not found": neither gets a command. Prints the commands in the order of the mapping groups
 *   (several data imports: in the order of the data/import/**\/*.yml file that lists the most of
 *   them, else in the order of the files), each with the files and rows that caused it; "manual"
 *   items the skill never runs; "needs a decision" items that a flag resolves. Writes
 *   .ai-dev/refresher/plan.json (--print-only: writes nothing, and `run` does not use the printed
 *   plan). A plan call that ends with exit 2 removes plan.json. A changed project *.schema.xml that
 *   is deleted, or whose diff against the base removes a table or a column (or cannot be read),
 *   gives a decision and no propel:install. A composer.lock package name that is not vendor/name
 *   gives a decision; vendor/ is not read for it. With frontend:yves:build, a line names the
 *   docker/sdk up --assets fallback of `run`.
 * Writes: plan, run and their logs refuse a file under .ai-dev/refresher that is a symlink, or that
 *   resolves outside the project root (exit 2, nothing written there).
 * run: prints the creation time, file count and step count of plan.json, then runs its steps
 *   (--from, --only and --skip select them) through docker/sdk (inside `script` for a
 *   pseudo-terminal), one log file per step under .ai-dev/refresher/logs/, one line per step; stops
 *   at the first non-zero exit and prints the last 20 lines of its log. Each step is rebuilt from the
 *   mapping by its key: a command the mapping does not hold does not run. With --from or --only, a
 *   first step whose log has no `exit` line stops the run (the step may still run), unless --force.
 *   At its end it prints the decisions the plan left open and the count of the manual items. A step
 *   that exited 0 is recorded in plan.json and does not run again: a plan runs one time, and a run
 *   that selects a step that already ran exits 2 (plan again, or select the steps that did not run).
 *   With .ai-dev/gate-baseline.json in the project, the run runs `validate.php gate` (of
 *   spryker-import-tools) before the first data import or `docker/sdk up` step. A gating finding
 *   (gate exit 2), or a gate that does not run, stops the run before that step with exit 1. When
 *   /data/node_modules is absent in the cli container, frontend:yves:build becomes
 *   `docker/sdk up --assets`: the run prints a line for it before the gate and before the command.
 * table: prints the mapping for a reader.
 * full: prints the full refresh (docker/sdk up --build --assets) for the caller to run in the
 *   background, what it runs, what it does to data and what it does not cover. It runs nothing and
 *   writes nothing: the command restarts containers and can outlast the timeout of a shell call.
 *
 * Exit codes. plan: 0 written (also with open decisions), 2 usage error, no file or a refused write
 * (also a --base value that starts with -). run: 0 every step exited 0 and no decision is open, 1 a
 * step failed or the data gate stopped the run, 2 no plan, a step that already ran, a step outside
 * the mapping or a refused write, 3 every step exited 0 and the plan has open decisions (the refresh is not
 * complete). table: 0. full: 0, 2 an option given.
 */

declare(strict_types=1);

require_once __DIR__ . '/../../spryker-upgrade/scripts/run-tools.php';
require_once __DIR__ . '/../../spryker-runtime/scripts/deploy-file.php';

const RF_STATE = '.ai-dev/refresher';
/** With this file in the project, `run` runs `validate.php gate` before a data import or `docker/sdk up` step. */
const RF_GATE_BASELINE = '.ai-dev/gate-baseline.json';
const RF_TAIL_LINES = 20;
const RF_EXIT_OPEN_DECISIONS = 3;
const RF_GROUPS = [
    1 => 'cache removes',
    2 => 'codegen',
    3 => 'autoload',
    4 => 'IDE/locator stubs',
    5 => 'cache builds / warmups',
    6 => 'class resolver build',
    7 => 'data imports',
    8 => 'frontend builds',
    9 => 'stale-analysis cache clear',
];

/**
 * Every command the skill runs, in run order: group, then the order in this list. `call` is the
 * docker/sdk argument list; `{app}`, `{entity}` and `{store}` are filled from the step's parameters.
 */
const RF_COMMANDS = [
    'cache:empty-all' => ['group' => 1, 'call' => ['console', 'cache:empty-all']],
    'navigation:cache:remove' => ['group' => 1, 'call' => ['console', 'navigation:cache:remove']],
    'rest-api:remove-validation-cache' => ['group' => 1, 'call' => ['console', 'rest-api:remove-validation-cache']],
    'search:source-map:remove' => ['group' => 1, 'call' => ['console', 'search:source-map:remove']],
    'yves-twig-cache:remove' => ['group' => 1, 'call' => ['cli', 'rm -rf src/Generated/Yves/Twig/codeBucket']],
    'zed-twig-path-cache:remove' => ['group' => 1, 'call' => ['cli', 'rm -f src/Generated/Zed/Twig/codeBucket/.pathCache']],
    'transfer:generate' => ['group' => 2, 'call' => ['console', 'transfer:generate']],
    'propel:install' => ['group' => 2, 'call' => ['console', 'propel:install']],
    'transfer:entity:generate' => ['group' => 2, 'call' => ['console', 'transfer:entity:generate']],
    'glue:api:generate' => ['group' => 2, 'call' => ['cli', '{glue} api:generate'], 'param' => 'app'],
    'composer:dump-autoload' => ['group' => 3, 'call' => ['cli', 'composer', 'dump-autoload']],
    'composer:dumpautoload-apcu' => ['group' => 3, 'call' => ['cli', 'composer', 'dumpautoload', '--apcu']],
    'dev:ide-auto-completion:generate' => ['group' => 4, 'call' => ['console', 'dev:ide-auto-completion:generate']],
    'twig:cache:warmer' => ['group' => 5, 'call' => ['console', 'twig:cache:warmer']],
    'navigation:build-cache' => ['group' => 5, 'call' => ['console', 'navigation:build-cache']],
    'rest-api:build-request-validation-cache' => ['group' => 5, 'call' => ['console', 'rest-api:build-request-validation-cache']],
    'search:setup:source-map' => ['group' => 5, 'call' => ['console', 'search:setup:source-map']],
    'search:setup:sources' => ['group' => 5, 'call' => ['console', 'search:setup:sources']],
    'oms:process-cache:warm-up' => ['group' => 5, 'call' => ['console', 'oms:process-cache:warm-up']],
    'translator:generate-cache' => ['group' => 5, 'call' => ['console', 'translator:generate-cache'], 'verify' => 'translator:generate-cache'],
    'router:cache:warm-up' => ['group' => 5, 'call' => ['console', '{router}'], 'param' => 'router'],
    'glue:cache:clear' => ['group' => 5, 'call' => ['cli', '{glue} cache:clear'], 'param' => 'app'],
    'glue:cache:warmup' => ['group' => 5, 'call' => ['cli', '{glue} cache:warmup'], 'param' => 'app'],
    'cache:class-resolver:build' => ['group' => 6, 'call' => ['console', 'cache:class-resolver:build']],
    'data:import:glossary' => ['group' => 7, 'call' => ['console', 'data:import:glossary']],
    'data:import' => ['group' => 7, 'call' => ['console', 'data:import:{entity}'], 'param' => 'entity', 'verify' => 'data:import:{entity}'],
    'queue:drain' => ['group' => 7, 'call' => ['cli', 'APPLICATION_STORE={store} vendor/bin/console queue:worker:start --stop-when-empty'], 'param' => 'store'],
    'frontend:project:install-dependencies' => ['group' => 8, 'call' => ['console', 'frontend:project:install-dependencies']],
    'frontend:yves:build' => ['group' => 8, 'call' => ['console', 'frontend:yves:build'], 'nodeModules' => true],
    'frontend:zed:build' => ['group' => 8, 'call' => ['console', 'frontend:zed:build']],
    'frontend:mp:build' => ['group' => 8, 'call' => ['console', 'frontend:mp:build']],
    'phpstan:clear-result-cache' => ['group' => 9, 'call' => ['cli', 'vendor/bin/phpstan clear-result-cache']],
];

/**
 * The Glue applications the skill knows: public/<dir>/index.php → GLUE_APPLICATION value ('' = the
 * default application).
 */
const RF_GLUE_APPS = ['Glue' => '', 'GlueBackend' => 'GLUE_BACKEND', 'GlueStorefront' => 'GLUE_STOREFRONT'];

const RF_ROUTERS = [
    'zed' => 'router:cache:warm-up',
    'backoffice' => 'router:cache:warm-up:backoffice',
    'backend-gateway' => 'router:cache:warm-up:backend-gateway',
    'merchant-portal' => 'router:cache:warm-up:merchant-portal',
];

/**
 * Data import entities whose importer looks rows up by value: a changed value is not re-imported.
 */
const RF_VALUE_KEYED_IMPORTS = ['product-price', 'product-price-schedule', 'discount-amount', 'cms-block'];

const RF_ENTITY_PATTERN = '/^[a-z0-9][a-z0-9-]*$/';
/** A package name of composer.lock that the plan reads under vendor/: vendor/name, no `.` or `..` part. */
const RF_PACKAGE_PATTERN = '#^[a-z0-9][a-z0-9_.-]*/[a-z0-9][a-z0-9_.-]*$#';
const RF_LIST_CAP = 10;
const RF_ASSETS_FALLBACK = 'docker/sdk up --assets runs in place of frontend:yves:build: it builds the assets and starts the containers again, and it can take several minutes';

/**
 * The mapping: trigger → commands, for the table and for the plan reasons. The matching itself is
 * rf_match_file(); each row id there is a row here.
 */
const RF_ROWS = [
    'transfer' => ['*.transfer.xml changed', 'transfer:generate'],
    'schema' => ['*.schema.xml changed (project layer)', 'propel:install; a deleted schema file, a diff against the base that removes a table or a column, or a diff that cannot be read: decision, no propel:install (it drops the tables and columns that left the schema)'],
    'php-layout' => ['.php added, renamed, moved or deleted under a project namespace in src/', 'composer dumpautoload --apcu'],
    'php-class-resolver' => ['.php added, changed, renamed or deleted under a project namespace in src/ (an override of a vendor class is named)', 'cache:class-resolver:build'],
    'new-module' => ['new module directory under src/<Ns>/{Shared,Zed,Client,Yves,Glue,Service}/<Module>/ (a file added or renamed into it)', 'dev:ide-auto-completion:generate, then vendor/bin/phpstan clear-result-cache (last)'],
    'dependency-provider' => ['*DependencyProvider.php changed (body or new file)', 'cache:empty-all'],
    'config' => ['config/**/*.php or config_default*.php changed', 'cache:empty-all'],
    'yves-twig' => ['Yves Twig changed; added, renamed or deleted also warms the path map', 'rm -rf src/Generated/Yves/Twig/codeBucket (+ twig:cache:warmer). Never data/cache/Yves/<env>'],
    'yves-assets' => ['Yves Theme/** JS, TS, SCSS or LESS changed', 'frontend:yves:build when /data/node_modules exists in the cli container, else docker/sdk up --assets (the plan and the run announce it)'],
    'zed-assets' => ['Back Office assets/Zed/** JS, TS, SCSS or LESS changed', 'frontend:zed:build'],
    'mp-assets' => ['Merchant Portal Presentation/Components/** changed', 'frontend:mp:build'],
    'zed-twig-layout' => ['Twig file added, renamed or deleted in Zed or Merchant Portal', 'twig:cache:warmer'],
    'navigation' => ['navigation.xml or config/Zed/navigation*.xml changed', 'navigation:cache:remove, navigation:build-cache'],
    'rest-api' => ['Glue / SAPI / BAPI route, *RestApi* plugin or GlueApplicationDependencyProvider.php changed', 'rest-api:remove-validation-cache, rest-api:build-request-validation-cache'],
    'api-platform' => ['resources/api/{storefront,backend}/*.resource.yml added or changed, or a *RestApi dependency provider changed, and src/Generated/Api/<App> exists', 'per Glue application: glue api:generate, glue cache:clear, glue cache:warmup'],
    'composer-lock' => ['composer.lock changed', 'transfer:generate; propel:install (a changed module ships *.schema.xml); transfer:entity:generate; composer dump-autoload; dev:ide-auto-completion:generate + phpstan cache clear; cache:class-resolver:build; glue api:generate (module ships API resources); router:cache:warm-up* (module ships route providers: decision); frontend:project:install-dependencies (changed module has a package.json in vendor/<package>/**: decision); 0 package(s) changed against the base: decision; a package name that is not vendor/name: decision, vendor/ is not read for it'],
    'frontend-dependencies' => ['a frontend build after vendor modules were added or updated', 'run: every dependency of the changed vendor package.json files exists in /data/node_modules, else stop (frontend:project:install-dependencies; a lock update needs the user)'],
    'router' => ['RouteProvider plugin added, changed or deleted, or a new Zed controller or action', 'router:cache:warm-up and/or :backoffice / :backend-gateway / :merchant-portal (decision: --router)'],
    'oms' => ['OMS XML (config/Zed/oms/*.xml) changed', 'oms:process-cache:warm-up'],
    'glossary' => ['glossary CSV changed (data/import/**/glossary*.csv)', 'data:import:glossary (Yves translations only, not Zed Back Office labels)'],
    'translator' => ['Zed translator CSV (src/<Ns>/Zed/Translator/data/<Module>/*.csv) changed', 'translator:generate-cache (run checks console list first)'],
    'search-schema' => ['search schema / index-map JSON (src/<Ns>/Shared/Search/Schema/*.json) changed', 'search:source-map:remove, search:setup:source-map, search:setup:sources'],
    'data-import' => ['data import CSV changed, rows added only (decided from the diff)', 'data:import:<entity> (run checks console list first; several: in the order of the data import config, else of the files given; a file name that is no plain entity: decision); a removed row, or a changed value of product-price, product-price-schedule, discount-amount or cms-block: manual (project-data reset ladder)'],
    'dms-drain' => ['a data import runs in a DMS project (SPRYKER_DYNAMIC_STORE_MODE in the deploy file)', 'per store: APPLICATION_STORE=<STORE> vendor/bin/console queue:worker:start --stop-when-empty (decision: --store); then the broker depth check: manual'],
    'publisher' => ['publisher plugin, queue config, src/<Ns>/Client/RabbitMq/** or *RabbitMq*Config.php changed', 'manual: queue workers need a restart'],
    'wiring' => ['a DependencyProvider, ApplicationServices.php or other container wiring changed', 'manual: the wiring smoke check (one Back Office route, one backend-gateway route)'],
    'symptom-zed-twig' => ['--symptom zed-twig-stale: Back Office shows a stale template after a clean refresh', 'rm -f src/Generated/Zed/Twig/codeBucket/.pathCache, twig:cache:warmer'],
    'symptom-yves-twig' => ['--symptom yves-twig-stale: a Yves template fix shows no effect, the file is right on disk and in the container', 'rm -rf src/Generated/Yves/Twig/codeBucket (+ twig:cache:warmer for a new override file)'],
];

/**
 * @return array{0: int, 1: string, 2: string}
 */
function rf_git(string $root, array $args): array
{
    return spryker_upgrade_git($root, $args);
}

function rf_has_git(string $root): bool
{
    return rf_git($root, ['rev-parse', '--git-dir'])[0] === 0;
}

function rf_in_base(string $root, string $base, string $path): bool
{
    return rf_git($root, ['cat-file', '-e', $base . ':' . $path])[0] === 0;
}

/**
 * The changed files with their status, from git: working tree and untracked files against $base.
 *
 * @return list<array{status: string, path: string, old: ?string}>
 */
function rf_files_from_git(string $root, string $base): array
{
    [$code, $out, $err] = rf_git($root, ['diff', '--name-status', '-M', $base, '--']);
    if ($code !== 0) {
        throw new RuntimeException('git diff failed: ' . trim($err));
    }
    $files = [];
    foreach (array_filter(explode("\n", $out)) as $line) {
        $parts = explode("\t", $line);
        $status = $parts[0][0];
        if ($status === 'R' || $status === 'C') {
            $files[] = ['status' => 'R', 'path' => $parts[2], 'old' => $parts[1]];
        } else {
            $files[] = ['status' => in_array($status, ['A', 'D'], true) ? $status : 'M', 'path' => $parts[1], 'old' => null];
        }
    }
    [, $untracked] = rf_git($root, ['ls-files', '--others', '--exclude-standard']);
    foreach (array_filter(explode("\n", $untracked)) as $path) {
        $files[] = ['status' => 'A', 'path' => $path, 'old' => null];
    }

    return $files;
}

/**
 * A path relative to the project root: a leading ./ is removed, and an absolute path under the root
 * loses the root.
 */
function rf_relative(string $root, string $path): string
{
    while (str_starts_with($path, './')) {
        $path = substr($path, 2);
    }
    if (!str_starts_with($path, '/')) {
        return $path;
    }
    $candidates = [$path];
    $real = realpath($path);
    if ($real === false && ($dir = realpath(dirname($path))) !== false) {
        $real = $dir . '/' . basename($path);
    }
    if ($real !== false) {
        $candidates[] = $real;
    }
    foreach ($candidates as $candidate) {
        if (str_starts_with($candidate, $root . '/')) {
            return substr($candidate, strlen($root) + 1);
        }
    }

    return $path;
}

/**
 * The absolute path of a file the script writes, from its path relative to the project root. The
 * rule of spryker_upgrade_outside_root(): the file must not be a symlink, and the file and its
 * folders must not resolve outside the project root.
 *
 * @throws RuntimeException when the write is refused
 */
function rf_write_path(string $root, string $rel): string
{
    $why = spryker_upgrade_outside_root($root, $root . '/' . $rel);
    if ($why !== null) {
        throw new RuntimeException(sprintf('Refused to write %s: %s. Nothing was written there. Remove the link, then run the call again.', $rel, $why));
    }

    return $root . '/' . $rel;
}

/**
 * A bare path that is not on disk is a deleted file when the base commit has it. With git, a path
 * that is in neither place goes to $notFound: it never existed, so nothing is planned for it. A bare
 * path that is in the base commit and has no diff against it goes to $unknown: its status cannot be
 * read, so nothing is planned for it.
 *
 * @param list<string> $args
 * @param list<string> $notFound
 * @param list<string> $unknown
 *
 * @return list<array{status: string, path: string, old: ?string}>
 */
function rf_files_from_args(string $root, array $args, string $base, bool $git, array &$notFound = [], array &$unknown = []): array
{
    $files = [];
    foreach ($args as $arg) {
        if (preg_match('/^R:(.+)->(.+)$/', $arg, $m)) {
            $files[] = ['status' => 'R', 'path' => rf_relative($root, $m[2]), 'old' => rf_relative($root, $m[1])];
            continue;
        }
        if (preg_match('/^([AMD]):(.+)$/', $arg, $m)) {
            $files[] = ['status' => $m[1], 'path' => rf_relative($root, $m[2]), 'old' => null];
            continue;
        }
        $path = rf_relative($root, $arg);
        $onDisk = file_exists($root . '/' . $path);
        $inBase = $git && rf_in_base($root, $base, $path);
        if ($git && !$onDisk && !$inBase) {
            $notFound[] = $path;
            continue;
        }
        if ($onDisk && $inBase && rf_git($root, ['diff', '--quiet', $base, '--', $path])[0] === 0) {
            $unknown[] = $path;
            continue;
        }
        $status = match (true) {
            !$onDisk => 'D',
            $git && !$inBase => 'A',
            default => 'M',
        };
        $files[] = ['status' => $status, 'path' => $path, 'old' => null];
    }

    return $files;
}

/**
 * Everything the matching needs to know about the project.
 *
 * @return array<string, mixed>
 */
function rf_context(string $root, string $base, string $deployFile, bool $git): array
{
    $loaded = df_load($root, $deployFile);
    $deploy = is_array($loaded) ? $loaded : null;

    return [
        'root' => $root,
        'base' => $base,
        'git' => $git,
        'namespaces' => spryker_upgrade_project_namespaces($root),
        'deployFile' => $deployFile,
        'deploy' => $deploy,
        'deployError' => is_string($loaded) ? $loaded : null,
        'entryPoints' => $deploy === null ? [] : df_glue_entry_points($deploy),
        'dms' => $deploy !== null && df_dynamic_store($deploy),
        'apiPlatform' => glob($root . '/src/Generated/Api/*', GLOB_ONLYDIR) !== [],
    ];
}

/**
 * The resolved Glue applications: name => GLUE_APPLICATION value, plus decisions and skipped notes.
 *
 * @return array{apps: array<string, string>, decisions: list<string>, skipped: list<string>}
 */
function rf_glue_apps(array $context): array
{
    $apps = [];
    $decisions = [];
    $skipped = [];
    $found = [];
    foreach (glob($context['root'] . '/public/Glue*/index.php') ?: [] as $index) {
        $found[] = basename(dirname($index));
    }
    foreach (RF_GLUE_APPS as $dir => $env) {
        $hasIndex = in_array($dir, $found, true);
        $declared = in_array($dir, $context['entryPoints'], true);
        if ($hasIndex && $declared) {
            $apps[$dir] = $env;
        } elseif ($hasIndex) {
            $decisions[] = sprintf('Glue application %s: public/%s/index.php exists, but %s declares no entry-point %s. Pass --deploy-file with the active deploy file, or leave it out.', $dir, $dir, $context['deployFile'], $dir);
        } else {
            $skipped[] = sprintf('%s steps: skipped (no such Glue application: no public/%s/index.php)', $env === '' ? 'default Glue application' : 'GLUE_APPLICATION=' . $env, $dir);
        }
    }
    foreach (array_diff($found, array_keys(RF_GLUE_APPS)) as $dir) {
        $decisions[] = sprintf('Glue application %s (public/%s/index.php): not a known application; run its glue commands by hand if it needs them.', $dir, $dir);
    }

    return ['apps' => $apps, 'decisions' => $decisions, 'skipped' => $skipped];
}

/**
 * The project namespace, layer and module of a path under src/, or null.
 *
 * @return array{ns: string, layer: string, module: string, rest: string}|null
 */
function rf_src_parts(array $context, string $path): ?array
{
    if (!preg_match('#^src/([^/]+)/([^/]+)/([^/]+)/(.+)$#', $path, $m) || !in_array($m[1], $context['namespaces'], true)) {
        return null;
    }

    return ['ns' => $m[1], 'layer' => $m[2], 'module' => $m[3], 'rest' => $m[4]];
}

/**
 * The vendor class a project PHP file overrides (same class name below the vendor root), or null.
 */
function rf_vendor_class(array $context, string $path): ?string
{
    if (!preg_match('#^src/[^/]+/(.+)\.php$#', $path, $m)) {
        return null;
    }
    foreach (['Spryker', 'SprykerShop', 'SprykerEco', 'SprykerFeature'] as $vendorNs) {
        $hits = glob($context['root'] . '/vendor/spryker*/*/src/' . $vendorNs . '/' . $m[1] . '.php') ?: [];
        if ($hits !== []) {
            return $vendorNs . '\\' . str_replace('/', '\\', $m[1]);
        }
    }

    return null;
}

/**
 * Is the module directory of a path new: no file of it in the base commit (with git), or every file
 * in it is in the added list (added or renamed into it)?
 *
 * @param list<string> $added
 */
function rf_new_module(array $context, array $parts, array $added): bool
{
    $dir = sprintf('src/%s/%s/%s', $parts['ns'], $parts['layer'], $parts['module']);
    if ($context['git'] && !rf_in_base($context['root'], $context['base'], $dir)) {
        return true;
    }
    $present = [];
    if (is_dir($context['root'] . '/' . $dir)) {
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($context['root'] . '/' . $dir, FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            $present[] = substr($file->getPathname(), strlen($context['root']) + 1);
        }
    }

    return $present !== [] && array_diff($present, $added) === [];
}

/**
 * The diff of one file against the base: added and removed lines (without the +++ / --- headers).
 *
 * @return array{added: list<string>, removed: list<string>}|null null when there is no diff to read
 */
function rf_line_diff(array $context, string $path): ?array
{
    if (!$context['git']) {
        return null;
    }
    [$code, $out] = rf_git($context['root'], ['diff', '-U0', $context['base'], '--', $path]);
    if ($code !== 0) {
        return null;
    }
    $added = [];
    $removed = [];
    foreach (explode("\n", $out) as $line) {
        if (str_starts_with($line, '+++') || str_starts_with($line, '---')) {
            continue;
        }
        if (str_starts_with($line, '+')) {
            $added[] = substr($line, 1);
        } elseif (str_starts_with($line, '-')) {
            $removed[] = substr($line, 1);
        }
    }

    return ['added' => $added, 'removed' => $removed];
}

/**
 * The tables of a Propel schema XML, each with its column names; null when the XML does not parse.
 *
 * @return array<string, list<string>>|null
 */
function rf_schema_tables(string $xml): ?array
{
    $doc = new DOMDocument();
    if (trim($xml) === '' || !@$doc->loadXML($xml, LIBXML_NONET)) {
        return null;
    }
    $tables = [];
    foreach ($doc->getElementsByTagName('table') as $table) {
        $columns = [];
        foreach ($table->getElementsByTagName('column') as $column) {
            $columns[] = $column->getAttribute('name');
        }
        $tables[$table->getAttribute('name')] = $columns;
    }

    return $tables;
}

/**
 * Why propel:install must not run for a changed project schema file, or null when it may: the file
 * was deleted, its diff against the base removes a table or a column, or that diff cannot be read.
 * An added file removes nothing.
 *
 * @param array{status: string, path: string, old: ?string} $file
 */
function rf_schema_drop(array $context, array $file): ?string
{
    if ($file['status'] === 'D') {
        return $file['path'] . ' was deleted';
    }
    if ($file['status'] === 'A') {
        return null;
    }
    $unreadable = sprintf('%s: the diff against %s cannot be read (no git, the file is not in %s, or the XML does not parse)', $file['path'], $context['base'], $context['base']);
    if (!$context['git']) {
        return $unreadable;
    }
    [$code, $old] = rf_git($context['root'], ['show', $context['base'] . ':./' . ($file['old'] ?? $file['path'])]);
    $new = @file_get_contents($context['root'] . '/' . $file['path']);
    $before = $code === 0 ? rf_schema_tables($old) : null;
    $after = $new !== false ? rf_schema_tables($new) : null;
    if ($before === null || $after === null) {
        return $unreadable;
    }
    $removed = [];
    foreach ($before as $table => $columns) {
        if (!isset($after[$table])) {
            $removed[] = 'table ' . $table;

            continue;
        }
        foreach (array_diff($columns, $after[$table]) as $column) {
            $removed[] = 'column ' . $table . '.' . $column;
        }
    }

    return $removed === [] ? null : $file['path'] . ' removes ' . implode(', ', rf_cap($removed));
}

/**
 * The data import entity of a CSV: the file name, with underscores as dashes.
 */
function rf_entity(string $path): string
{
    return str_replace('_', '-', strtolower(basename($path, '.csv')));
}

/**
 * The packages composer.lock changed against the base: name => [old version or null, new version].
 *
 * @return array<string, array{0: ?string, 1: string}>|null null when the old lock cannot be read
 */
function rf_lock_changes(array $context): ?array
{
    if (!$context['git']) {
        return null;
    }
    [$code, $old] = rf_git($context['root'], ['show', $context['base'] . ':composer.lock']);
    $new = @file_get_contents($context['root'] . '/composer.lock');
    if ($code !== 0 || $new === false) {
        return null;
    }
    $versions = static function (string $json): array {
        $lock = json_decode($json, true);
        $map = [];
        foreach (array_merge((array)($lock['packages'] ?? []), (array)($lock['packages-dev'] ?? [])) as $package) {
            $name = is_array($package) && is_scalar($package['name'] ?? null) ? (string)$package['name'] : '(no name)';
            $map[$name] = is_array($package) && is_scalar($package['version'] ?? null) ? (string)$package['version'] : '';
        }

        return $map;
    };
    $before = $versions($old);
    $changes = [];
    foreach ($versions($new) as $name => $version) {
        if (($before[$name] ?? null) !== $version) {
            $changes[$name] = [$before[$name] ?? null, $version];
        }
    }

    return $changes;
}

/**
 * Files of a vendor package whose path matches $pattern (a regular expression), at most one. A
 * package name that is not vendor/name (RF_PACKAGE_PATTERN) has none.
 */
function rf_package_has(string $root, string $package, string $pattern): bool
{
    $dir = $root . '/vendor/' . $package;
    if (!preg_match(RF_PACKAGE_PATTERN, $package) || !is_dir($dir)) {
        return false;
    }
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $file) {
        if (preg_match($pattern, substr($file->getPathname(), strlen($dir)))) {
            return true;
        }
    }

    return false;
}

/**
 * The package.json files of a vendor package (vendor/<package>/**, without node_modules), relative to
 * the project root. A package name that is not vendor/name (RF_PACKAGE_PATTERN) has none.
 *
 * @return list<string>
 */
function rf_package_json_files(string $root, string $package): array
{
    $dir = $root . '/vendor/' . $package;
    if (!preg_match(RF_PACKAGE_PATTERN, $package) || !is_dir($dir)) {
        return [];
    }
    $filter = new RecursiveCallbackFilterIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        static fn (SplFileInfo $file): bool => !($file->isDir() && $file->getFilename() === 'node_modules')
    );
    $files = [];
    foreach (new RecursiveIteratorIterator($filter) as $file) {
        if ($file->getFilename() === 'package.json') {
            $files[] = substr($file->getPathname(), strlen($root) + 1);
        }
    }
    sort($files);

    return $files;
}

/**
 * The run order of data import entities from the project's data import config: the
 * data/import/**\/*.yml file that lists the most of $entities. Entities it does not list keep their
 * given order after the listed ones.
 *
 * @param list<string> $entities in the order of the files given
 *
 * @return array{order: list<string>, source: ?string}
 */
function rf_import_order(string $root, array $entities): array
{
    $best = [];
    $source = null;
    if (is_dir($root . '/data/import')) {
        $configs = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/data/import', FilesystemIterator::SKIP_DOTS)) as $file) {
            if (in_array(strtolower($file->getExtension()), ['yml', 'yaml'], true)) {
                $configs[] = $file->getPathname();
            }
        }
        sort($configs);
        foreach ($configs as $config) {
            preg_match_all('/data_entity:\s*[\'"]?([\w-]+)/', (string)file_get_contents($config), $m);
            $listed = array_values(array_intersect(array_unique($m[1]), $entities));
            if (count($listed) > count($best)) {
                $best = $listed;
                $source = substr($config, strlen($root) + 1);
            }
        }
    }

    return ['order' => array_values(array_unique(array_merge($best, $entities))), 'source' => $source];
}

/**
 * A list of at most RF_LIST_CAP lines, then "(+N more)".
 *
 * @param list<string> $lines
 *
 * @return list<string>
 */
function rf_cap(array $lines): array
{
    if (count($lines) <= RF_LIST_CAP) {
        return $lines;
    }

    return array_merge(array_slice($lines, 0, RF_LIST_CAP), [sprintf('(+%d more)', count($lines) - RF_LIST_CAP)]);
}

/**
 * Match one changed file to the mapping rows.
 *
 * @param array{status: string, path: string, old: ?string} $file
 * @param list<string> $added
 *
 * @return list<array{row: string, steps?: list<array{0: string, 1?: string}>, manual?: string, decision?: string, note?: string}>
 */
function rf_match_file(array $context, array $file, array $added, array $glue): array
{
    $path = $file['path'];
    $status = $file['status'];
    $base = basename($path);
    $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
    $parts = rf_src_parts($context, $path);
    $layoutChange = $status !== 'M';
    $hits = [];

    if (str_ends_with($base, '.transfer.xml')) {
        $hits[] = ['row' => 'transfer', 'steps' => [['transfer:generate']]];
    }
    if (str_ends_with($base, '.schema.xml') && $parts !== null) {
        $drop = rf_schema_drop($context, $file);
        $hits[] = $drop === null ? ['row' => 'schema', 'steps' => [['propel:install']]] : ['row' => 'schema', 'schemaDrop' => $drop];
    }
    if ($ext === 'php' && $parts !== null) {
        if ($layoutChange) {
            $hits[] = ['row' => 'php-layout', 'steps' => [['composer:dumpautoload-apcu']]];
        }
        $vendorClass = rf_vendor_class($context, $path) ?? ($file['old'] !== null ? rf_vendor_class($context, $file['old']) : null);
        $hits[] = ['row' => 'php-class-resolver', 'steps' => [['cache:class-resolver:build']], 'note' => $vendorClass !== null ? 'overrides ' . $vendorClass : null];
    }
    if ($parts !== null && in_array($status, ['A', 'R'], true) && in_array($parts['layer'], ['Shared', 'Zed', 'Client', 'Yves', 'Glue', 'Service'], true) && rf_new_module($context, $parts, $added)) {
        $hits[] = ['row' => 'new-module', 'steps' => [['dev:ide-auto-completion:generate'], ['phpstan:clear-result-cache']], 'note' => 'new module ' . $parts['layer'] . '/' . $parts['module']];
    }
    if (str_ends_with($base, 'DependencyProvider.php')) {
        $hits[] = ['row' => 'dependency-provider', 'steps' => [['cache:empty-all']]];
    }
    if ($ext === 'php' && (str_starts_with($path, 'config/') || str_starts_with($base, 'config_default'))) {
        $hits[] = ['row' => 'config', 'steps' => [['cache:empty-all']]];
    }
    if ($ext === 'twig' && $parts !== null && $parts['layer'] === 'Yves') {
        $steps = [['yves-twig-cache:remove']];
        if ($layoutChange) {
            $steps[] = ['twig:cache:warmer'];
        }
        $hits[] = ['row' => 'yves-twig', 'steps' => $steps];
    }
    if (in_array($ext, ['js', 'ts', 'scss', 'less'], true) && $parts !== null && $parts['layer'] === 'Yves' && str_contains($path, '/Theme/')) {
        $hits[] = ['row' => 'yves-assets', 'steps' => [['frontend:yves:build']]];
    }
    if (in_array($ext, ['js', 'ts', 'scss', 'less'], true) && str_contains($path, '/assets/Zed/')) {
        $hits[] = ['row' => 'zed-assets', 'steps' => [['frontend:zed:build']]];
    }
    if (str_contains($path, '/Presentation/Components/')) {
        $hits[] = ['row' => 'mp-assets', 'steps' => [['frontend:mp:build']]];
    }
    if ($ext === 'twig' && $parts !== null && $parts['layer'] === 'Zed' && $layoutChange) {
        $hits[] = ['row' => 'zed-twig-layout', 'steps' => [['twig:cache:warmer']]];
    }
    if ($base === 'navigation.xml' || preg_match('#^config/Zed/navigation[\w-]*\.xml$#', $path)) {
        $hits[] = ['row' => 'navigation', 'steps' => [['navigation:cache:remove'], ['navigation:build-cache']]];
    }
    $restApiModule = $parts !== null && str_contains($parts['module'], 'RestApi');
    if ($ext === 'php' && $parts !== null && (($parts['layer'] === 'Glue' && str_contains($base, 'Route')) || ($restApiModule && str_contains($path, '/Plugin/')) || preg_match('/RestApi\w*Plugin\.php$/', $base) || $base === 'GlueApplicationDependencyProvider.php')) {
        $hits[] = ['row' => 'rest-api', 'steps' => [['rest-api:remove-validation-cache'], ['rest-api:build-request-validation-cache']]];
    }
    $apiResource = preg_match('#resources/api/(storefront|backend)/[^/]+\.resource\.yml$#', $path) === 1 && $status !== 'D';
    $restApiProvider = $restApiModule && str_ends_with($base, 'DependencyProvider.php');
    if (($apiResource || $restApiProvider) && $context['apiPlatform']) {
        $steps = [];
        foreach (array_keys($glue['apps']) as $app) {
            $steps[] = ['glue:api:generate', $app];
            $steps[] = ['glue:cache:clear', $app];
            $steps[] = ['glue:cache:warmup', $app];
        }
        $hits[] = ['row' => 'api-platform', 'steps' => $steps, 'glue' => true];
    } elseif ($apiResource || $restApiProvider) {
        $hits[] = ['row' => 'api-platform', 'skipped' => 'API Platform steps: skipped (no src/Generated/Api/<App>: the project does not generate API Platform resources)'];
    }
    $newAction = false;
    if ($ext === 'php' && $parts !== null && $parts['layer'] === 'Zed' && str_ends_with($base, 'Controller.php')) {
        $diff = $status === 'M' ? rf_line_diff($context, $path) : null;
        $newAction = $status === 'A' || ($diff !== null && preg_grep('/function\s+\w+Action\s*\(/', $diff['added']) !== []);
    }
    if (($ext === 'php' && str_contains($base, 'RouteProvider')) || $newAction) {
        $hits[] = ['row' => 'router', 'router' => true];
    }
    if (preg_match('#^config/Zed/oms/.+\.xml$#', $path)) {
        $hits[] = ['row' => 'oms', 'steps' => [['oms:process-cache:warm-up']]];
    }
    if ($ext === 'csv' && str_starts_with($path, 'data/import/') && str_starts_with($base, 'glossary')) {
        $hits[] = ['row' => 'glossary', 'steps' => [['data:import:glossary']], 'import' => true];
    } elseif ($ext === 'csv' && $parts !== null && $parts['layer'] === 'Zed' && $parts['module'] === 'Translator') {
        $hits[] = ['row' => 'translator', 'steps' => [['translator:generate-cache']]];
    } elseif ($ext === 'csv' && str_starts_with($path, 'data/import/')) {
        $hits[] = rf_match_import($context, $file);
    }
    if ($ext === 'json' && $parts !== null && $parts['layer'] === 'Shared' && $parts['module'] === 'Search' && str_starts_with($parts['rest'], 'Schema/')) {
        $hits[] = ['row' => 'search-schema', 'steps' => [['search:source-map:remove'], ['search:setup:source-map'], ['search:setup:sources']]];
    }
    $rabbitMq = ($parts !== null && $parts['layer'] === 'Client' && $parts['module'] === 'RabbitMq') || preg_match('/RabbitMq\w*Config\.php$/', $base) === 1;
    if ((preg_match('/Publisher|QueueDependencyProvider|QueueConfig/', $path) && $ext === 'php') || $rabbitMq) {
        $hits[] = ['row' => 'publisher', 'manual' => 'queue workers need a manual restart (publisher plugin or queue config changed); project-specific'];
    }
    if (str_ends_with($base, 'DependencyProvider.php') || $base === 'ApplicationServices.php' || preg_match('#^config/Shared/.*[Ss]ervices?\.php$#', $path)) {
        $hits[] = ['row' => 'wiring', 'manual' => 'a clean exit code does not prove the application still serves: run the wiring smoke check (one Back Office route and one backend-gateway route)'];
    }

    return $hits;
}

/**
 * The data import row: rows added only → import; a removed row or a changed value of a value-keyed
 * importer → manual.
 *
 * @param array{status: string, path: string, old: ?string} $file
 *
 * @return array<string, mixed>
 */
function rf_match_import(array $context, array $file): array
{
    $entity = rf_entity($file['path']);
    if ($file['status'] === 'D') {
        return ['row' => 'data-import', 'manual' => sprintf('%s was deleted: no importer deletes rows. Hand it to project-data (reset ladder).', $file['path'])];
    }
    if (!preg_match(RF_ENTITY_PATTERN, $entity)) {
        return ['row' => 'data-import', 'decision' => sprintf('%s: the file name gives no plain data import entity ("%s"). Find the importer of this file in the data import config (data/import/**/*.yml) and run it by hand.', $file['path'], $entity)];
    }
    if ($file['status'] === 'A') {
        return ['row' => 'data-import', 'steps' => [['data:import', $entity]], 'import' => true, 'note' => 'new file'];
    }
    $diff = rf_line_diff($context, $file['path']);
    if ($diff === null) {
        return ['row' => 'data-import', 'decision' => sprintf('%s: no diff to read; import with data:import:%s only when rows were added and none removed or changed (a changed value of %s is never re-imported).', $file['path'], $entity, implode(', ', RF_VALUE_KEYED_IMPORTS))];
    }
    if ($diff['removed'] === []) {
        return ['row' => 'data-import', 'steps' => [['data:import', $entity]], 'import' => true, 'note' => sprintf('%d row(s) added only', count($diff['added']))];
    }
    $key = static fn (string $line): string => (string)strtok($line, ',');
    $changedKeys = array_intersect(array_map($key, $diff['removed']), array_map($key, $diff['added']));
    $removedOnly = array_diff(array_map($key, $diff['removed']), $changedKeys);
    if ($removedOnly !== []) {
        return ['row' => 'data-import', 'manual' => sprintf('%s: %d row(s) removed; no importer deletes rows. Hand it to project-data (reset ladder).', $file['path'], count($removedOnly))];
    }
    if (in_array($entity, RF_VALUE_KEYED_IMPORTS, true)) {
        return ['row' => 'data-import', 'manual' => sprintf('%s: a changed value on %s; a re-import duplicates the row or fails on a unique key. Hand it to project-data (reset ladder).', $file['path'], $entity)];
    }

    return ['row' => 'data-import', 'steps' => [['data:import', $entity]], 'import' => true, 'note' => sprintf('%d row(s) changed, %d added', count($changedKeys), count($diff['added']) - count($changedKeys))];
}

/**
 * The plan for a set of changed files.
 *
 * @param list<array{status: string, path: string, old: ?string}> $files
 * @param array{store: list<string>, router: list<string>, symptom: list<string>} $flags
 * @param list<string> $unknown bare paths whose status cannot be read (in the base commit, no diff)
 *
 * @return array{steps: list<array<string, mixed>>, manual: list<string>, decisions: list<string>, skipped: list<string>, unmatched: list<string>}
 */
function rf_plan(array $context, array $files, array $flags, array $unknown = []): array
{
    $glue = rf_glue_apps($context);
    $added = array_column(array_filter($files, static fn (array $f): bool => in_array($f['status'], ['A', 'R'], true)), 'path');
    $steps = [];
    $manual = [];
    $decisions = [];
    if (($context['deployError'] ?? null) !== null) {
        $decisions[] = sprintf('%s. The plan does not use the deploy file (Glue entry points, dynamic store mode): pass --deploy-file with a file the reader parses, or check the Glue and per-store steps by hand.', $context['deployError']);
    }
    $skipped = [];
    $unmatched = [];
    $imports = false;
    $glueNeeded = false;
    $routerFiles = [];
    $vendorFrontend = [];
    $schemaDrops = [];
    $add = static function (array $step, string $reason) use (&$steps): void {
        $key = $step[0] . '|' . ($step[1] ?? '');
        $steps[$key] ??= ['key' => $step[0], 'param' => $step[1] ?? null, 'reasons' => []];
        if (!in_array($reason, $steps[$key]['reasons'], true)) {
            $steps[$key]['reasons'][] = $reason;
        }
    };
    $addManual = static function (string $text, ?string $path = null) use (&$manual): void {
        $manual[$text] ??= [];
        if ($path !== null && !in_array($path, $manual[$text], true)) {
            $manual[$text][] = $path;
        }
    };

    if ($unknown !== []) {
        $decisions[] = sprintf('status unknown for %s: in %s and no diff against it, so nothing is planned. Name each file with its status (A:<path>, M:<path>, D:<path>), or plan with --base <the commit before the change>.', implode(', ', rf_cap($unknown)), $context['base']);
    }
    foreach ($files as $file) {
        $label = ($file['old'] !== null ? $file['old'] . ' -> ' : '') . $file['path'] . ' (' . $file['status'] . ')';
        if ($file['path'] === 'composer.lock') {
            $changes = rf_lock_changes($context);
            if ($changes === null) {
                $decisions[] = 'composer.lock: the previous lock cannot be read from git, so the changed modules are unknown; name them, or plan with --base <ref>.';
                continue;
            }
            if ($changes === []) {
                $decisions[] = sprintf('composer.lock: 0 package(s) changed against %s, so nothing is planned. Plan with --base <the commit before the lock change>.', $context['base']);
                continue;
            }
            $badNames = array_values(array_filter(array_map('strval', array_keys($changes)), static fn (string $name): bool => !preg_match(RF_PACKAGE_PATTERN, $name)));
            if ($badNames !== []) {
                $decisions[] = sprintf(
                    'composer.lock: %d package name(s) are not vendor/name (%s): the plan does not read vendor/ for them and plans nothing for them. Check composer.lock.',
                    count($badNames),
                    implode(', ', rf_cap(array_map(static fn (string $name): string => (string)json_encode(mb_substr($name, 0, 80), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), $badNames)))
                );
                $changes = array_diff_key($changes, array_flip($badNames));
                if ($changes === []) {
                    continue;
                }
            }
            $reason = sprintf('%s [composer-lock: %d package(s) changed]', $label, count($changes));
            foreach (['transfer:generate', 'transfer:entity:generate', 'composer:dump-autoload', 'dev:ide-auto-completion:generate', 'phpstan:clear-result-cache', 'cache:class-resolver:build'] as $key) {
                $add([$key], $reason);
            }
            $lockFrontend = [];
            foreach (array_keys($changes) as $package) {
                if (rf_package_has($context['root'], $package, '/\.schema\.xml$/')) {
                    $add(['propel:install'], sprintf('%s [composer-lock: %s ships *.schema.xml]', $label, $package));
                    $addManual(sprintf('propel:install runs for %s: it changes the database schema; say so in the report.', $package));
                }
                if (rf_package_has($context['root'], $package, '#/resources/api/(storefront|backend)/[^/]+\.resource\.yml$#')) {
                    $glueNeeded = true;
                    foreach (array_keys($glue['apps']) as $app) {
                        $add(['glue:api:generate', $app], sprintf('%s [composer-lock: %s ships API resources]', $label, $package));
                    }
                }
                if (rf_package_has($context['root'], $package, '/RouteProvider\w*\.php$/')) {
                    $routerFiles[] = sprintf('composer.lock (%s ships route providers)', $package);
                }
                if (rf_package_json_files($context['root'], $package) !== []) {
                    $vendorFrontend[] = $package;
                    $lockFrontend[] = $package;
                }
            }
            if ($lockFrontend !== []) {
                $decisions[] = sprintf('frontend:project:install-dependencies: run it when a package.json of a changed module changed (%s have one). Plan again with the changed vendor/<package>/**/package.json named.', implode(', ', rf_cap($lockFrontend)));
            }
            continue;
        }
        if (preg_match('#^vendor/([^/]+/[^/]+)/(.+/)?package\.json$#', $file['path'], $m) && preg_match(RF_PACKAGE_PATTERN, $m[1])) {
            $add(['frontend:project:install-dependencies'], $label . ' [composer-lock: package.json of a changed module]');
            $vendorFrontend[] = $m[1];
            continue;
        }
        $hits = rf_match_file($context, $file, $added, $glue);
        if ($hits === []) {
            $unmatched[] = $file['path'];
        }
        foreach ($hits as $hit) {
            $reason = $label . ' [' . $hit['row'] . (isset($hit['note']) && $hit['note'] !== null ? ': ' . $hit['note'] : '') . ']';
            foreach ($hit['steps'] ?? [] as $step) {
                $add($step, $reason);
            }
            if (isset($hit['manual'])) {
                $addManual($hit['manual'], $file['path']);
            }
            if (isset($hit['decision'])) {
                $decisions[] = $hit['decision'];
            }
            if (isset($hit['skipped'])) {
                $skipped[] = $hit['skipped'];
            }
            if (!empty($hit['router'])) {
                $routerFiles[] = $file['path'];
            }
            if (isset($hit['schemaDrop'])) {
                $schemaDrops[] = $hit['schemaDrop'];
            }
            $imports = $imports || !empty($hit['import']);
            $glueNeeded = $glueNeeded || !empty($hit['glue']);
        }
    }

    foreach ($flags['symptom'] as $symptom) {
        if ($symptom === 'zed-twig-stale') {
            $add(['zed-twig-path-cache:remove'], 'symptom zed-twig-stale [symptom-zed-twig]');
            $add(['twig:cache:warmer'], 'symptom zed-twig-stale [symptom-zed-twig]');
        } else {
            $add(['yves-twig-cache:remove'], 'symptom yves-twig-stale [symptom-yves-twig]');
        }
    }
    if ($schemaDrops !== []) {
        $others = count($steps['propel:install|']['reasons'] ?? []);
        unset($steps['propel:install|']);
        $manual = array_filter($manual, static fn (string $text): bool => !str_starts_with($text, 'propel:install runs for '), ARRAY_FILTER_USE_KEY);
        $decisions[] = sprintf(
            'propel:install is not planned: %s. propel:install drops the tables and columns that left the schema (drops are out of scope for this skill)%s. Decide with the developer: restore what left the schema, or run `docker/sdk console propel:install` by hand.',
            implode('; ', rf_cap($schemaDrops)),
            $others > 0 ? sprintf('; propel:install was also needed for %d other change(s)', $others) : ''
        );
    }
    if ($routerFiles !== []) {
        $routerList = implode(', ', rf_cap(array_values(array_unique($routerFiles))));
        if ($flags['router'] === []) {
            $decisions[] = sprintf('router cache warm-up for %s: name the applications the routes belong to with --router %s.', $routerList, implode('|', array_keys(RF_ROUTERS)));
        }
        foreach ($flags['router'] as $router) {
            $add(['router:cache:warm-up', $router], $routerList . ' [router: --router ' . $router . ']');
        }
    }
    if ($context['deploy'] === null && ($context['deployError'] ?? null) === null && ($glueNeeded || $imports)) {
        $decisions[] = sprintf('deploy file %s not found: the Glue applications and the DMS mode (the per-store queue drain after an import) come from it, so their steps are not planned. Plan again with --deploy-file <the active deploy file>.', $context['deployFile']);
    } elseif ($glueNeeded) {
        $decisions = array_merge($decisions, $glue['decisions']);
        if ($glue['apps'] === []) {
            $decisions[] = sprintf('API Platform resources changed, but no Glue application is resolved (public/Glue*/index.php and an entry point in %s), so no glue step is planned. Plan again with --deploy-file <the active deploy file>, or run the glue commands by hand.', $context['deployFile']);
        }
        $skipped = array_merge($skipped, $glue['skipped']);
    }
    if ($imports && $context['dms']) {
        if ($flags['store'] === []) {
            $decisions[] = 'DMS project (SPRYKER_DYNAMIC_STORE_MODE in ' . $context['deployFile'] . '): the queue drain after the import runs once per store. Name each store with --store <STORE>.';
        }
        foreach ($flags['store'] as $store) {
            $add(['queue:drain', $store], 'data import in a DMS project [dms-drain: --store ' . $store . ']');
        }
        $addManual('after the per-store drain, confirm the queues are empty: the broker container from `docker ps` (name contains `broker`), `rabbitmqctl list_queues -p /<vhost> name messages` all 0');
    }
    $hasFrontendBuild = array_filter($steps, static fn (array $s): bool => str_starts_with($s['key'], 'frontend:') && $s['key'] !== 'frontend:project:install-dependencies') !== [];
    if (array_filter($files, static fn (array $f): bool => preg_match('#^src/[^/]+/Yves/.+\.(twig|js|ts|scss|less)$#', $f['path']) === 1) !== []) {
        $addManual('the storefront may need a browser hard refresh');
    }

    $importEntities = array_values(array_map(static fn (array $s): string => (string)$s['param'], array_filter($steps, static fn (array $s): bool => $s['key'] === 'data:import')));
    $importOrder = count($importEntities) > 1 ? rf_import_order($context['root'], $importEntities) : ['order' => $importEntities, 'source' => null];
    $importRank = array_flip($importOrder['order']);
    $commandOrder = array_flip(array_keys(RF_COMMANDS));
    $sortKey = static fn (array $s): array => [RF_COMMANDS[$s['key']]['group'], $commandOrder[$s['key']], $s['key'] === 'data:import' ? $importRank[$s['param']] : 0, (string)$s['param']];
    uasort($steps, static fn (array $a, array $b): int => $sortKey($a) <=> $sortKey($b));

    $manualLines = [];
    foreach ($manual as $text => $paths) {
        $manualLines[] = $text . ($paths !== [] ? ' — ' . $paths[0] . (count($paths) > 1 ? sprintf(' (+%d files)', count($paths) - 1) : '') : '');
    }

    $steps = array_values($steps);
    $yvesBuild = array_search('frontend:yves:build', array_column($steps, 'key'), true);

    return [
        'steps' => $steps,
        'assetsFallback' => $yvesBuild === false ? null : $yvesBuild + 1,
        'importOrder' => count($importEntities) > 1 ? ($importOrder['source'] ?? 'the order of the files given') : null,
        'vendorFrontend' => $hasFrontendBuild ? array_values(array_unique($vendorFrontend)) : [],
        'manual' => $manualLines,
        'decisions' => array_values(array_unique($decisions)),
        'skipped' => array_values(array_unique($skipped)),
        'unmatched' => $unmatched,
    ];
}

/**
 * The docker/sdk arguments of a step, rebuilt from the mapping; null when the step is not in it.
 *
 * @return list<string>|null
 */
function rf_call(array $step): ?array
{
    $command = RF_COMMANDS[$step['key'] ?? ''] ?? null;
    if ($command === null) {
        return null;
    }
    $param = $step['param'] ?? null;
    $kind = $command['param'] ?? null;
    if (($kind === null) !== ($param === null)) {
        return null;
    }
    $value = match ($kind) {
        'app' => array_key_exists((string)$param, RF_GLUE_APPS) ? (RF_GLUE_APPS[$param] === '' ? 'vendor/bin/glue' : 'GLUE_APPLICATION=' . RF_GLUE_APPS[$param] . ' vendor/bin/glue') : null,
        'router' => RF_ROUTERS[(string)$param] ?? null,
        'entity' => preg_match(RF_ENTITY_PATTERN, (string)$param) ? $param : null,
        'store' => preg_match('/^[A-Z][A-Z0-9_]*$/', (string)$param) ? $param : null,
        default => '',
    };
    if ($value === null) {
        return null;
    }

    return array_map(static fn (string $part): string => str_replace(['{glue}', '{router}', '{entity}', '{store}'], (string)$value, $part), $command['call']);
}

function rf_print_plan(array $plan, int $fileCount, string $planFile): void
{
    printf("Refresh plan: %d file(s), %d step(s)\n", $fileCount, count($plan['steps']));
    foreach ($plan['steps'] as $i => $step) {
        $reasons = $step['reasons'];
        printf(
            "%2d. docker/sdk %s  — %s%s\n",
            $i + 1,
            implode(' ', array_map(static fn (string $p): string => str_contains($p, ' ') ? '"' . $p . '"' : $p, (array)rf_call($step))),
            $reasons[0],
            count($reasons) > 1 ? sprintf(' (+%d more)', count($reasons) - 1) : ''
        );
    }
    if (($plan['importOrder'] ?? null) !== null) {
        printf("Data import order: %s.\n", $plan['importOrder']);
    }
    if (($plan['assetsFallback'] ?? null) !== null) {
        printf("Step %d (frontend:yves:build): when /data/node_modules is absent in the cli container, %s. With %s the data gate runs first.\n", $plan['assetsFallback'], RF_ASSETS_FALLBACK, RF_GATE_BASELINE);
    }
    if ($plan['vendorFrontend'] !== []) {
        printf("Before the frontend build the run checks the dependencies of %s in /data/node_modules.\n", implode(', ', $plan['vendorFrontend']));
    }
    foreach (['manual' => 'Manual (the skill does not run these)', 'decisions' => 'Needs a decision', 'skipped' => 'Skipped', 'unmatched' => 'No row matches', 'notFound' => 'Not found (not on disk and not in the base commit; nothing planned. A deleted file is named D:<path>)'] as $key => $title) {
        if (($plan[$key] ?? []) !== []) {
            echo $title . ":\n";
            foreach (in_array($key, ['unmatched', 'notFound'], true) ? rf_cap($plan[$key]) : $plan[$key] as $line) {
                echo '  - ' . $line . "\n";
            }
            if ($key === 'unmatched') {
                echo "  The table does not know project-specific steps. When a file above needs a step of config/install/*.yml, run that step by hand, or use the full refresh: `refresh.php full` prints it.\n";
            }
        }
    }
    echo 'Plan: ' . $planFile . "\n";
}

/**
 * @param list<string> $command
 */
function rf_execute(array $command, string $root, string $logFile): int
{
    return rt_execute(rt_wrap(array_merge(['docker/sdk'], $command), PHP_OS_FAMILY), $root, [], $logFile);
}

function rf_tail(string $logFile): string
{
    $lines = explode("\n", rtrim(to_plain_text((string)file_get_contents($logFile))));

    return implode("\n", array_slice($lines, -RF_TAIL_LINES)) . "\n";
}

/**
 * The log file of a step, relative to the project root.
 */
function rf_log_file(int $number, array $step): string
{
    return sprintf('%s/logs/%02d-%s.log', RF_STATE, $number, trim((string)preg_replace('/[^a-z0-9]+/i', '-', $step['key'] . '-' . ($step['param'] ?? '')), '-'));
}

/**
 * Has the log of a step no closing `exit <code>` line: the step started and did not end?
 */
function rf_log_unfinished(string $root, string $logFile): bool
{
    if (!is_file($root . '/' . $logFile)) {
        return false;
    }

    return !preg_match('/(^|\n)exit -?\d+\s*$/', (string)file_get_contents($root . '/' . $logFile));
}

/**
 * The `validate.php` of the data gate, or ''. First next to this skill (`<skill-dir>/../spryker-import-tools`:
 * the plugin install and the setup install), then the harness skills folders of the project.
 * `AIDEV_HOOK_GATE_SCRIPT` is a test seam: it counts only when `AIDEV_HOOK_TEST=1` is set too.
 */
function rf_gate_script(string $root): string
{
    if (getenv('AIDEV_HOOK_TEST') === '1' && (string)getenv('AIDEV_HOOK_GATE_SCRIPT') !== '') {
        return (string)getenv('AIDEV_HOOK_GATE_SCRIPT');
    }
    $rel = '/spryker-import-tools/scripts/validate.php';
    foreach ([dirname(__DIR__, 2) . $rel, $root . '/.claude/skills' . $rel, $root . '/.github/skills' . $rel] as $candidate) {
        if (is_file($candidate)) {
            return $candidate;
        }
    }

    return '';
}

/**
 * Run `validate.php gate` from the project root; its output goes to $logFile.
 *
 * @return array{code: int, count: int, first: string, why: string} why: '' when the gate ran; first: the first
 *   failing check, '' when none
 */
function rf_run_gate(string $root, string $gateScript, string $logFile): array
{
    $fail = static fn (string $why, int $code = -1): array => ['code' => $code, 'count' => 0, 'first' => '', 'why' => $why];
    if ($gateScript === '' || !is_file($gateScript)) {
        return $fail('no validate.php found');
    }
    $proc = @proc_open([PHP_BINARY, $gateScript, 'gate'], [1 => ['pipe', 'w'], 2 => ['file', $logFile, 'w']], $pipes, $root);
    if (!is_resource($proc)) {
        return $fail('the gate could not start');
    }
    $out = (string)stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $code = proc_close($proc);
    file_put_contents($logFile, $out . "\nexit " . $code . "\n", FILE_APPEND);
    $json = json_decode($out, true);
    if (!is_array($json)) {
        return $fail(sprintf('the gate exited %d without a JSON report', $code), $code);
    }
    $first = '';
    foreach ((array)($json['checks'] ?? []) as $name => $check) {
        if (is_array($check) && ($check['status'] ?? '') === 'error') {
            $finding = $check['findings'][0] ?? null;
            $text = is_array($finding) ? (string)json_encode($finding, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : (is_scalar($finding) ? (string)$finding : '');
            $first = $name . ': ' . ($text !== '' ? $text : (int)($check['findingCount'] ?? 0) . ' finding(s)');

            break;
        }
    }
    $errors = array_values(array_filter((array)($json['errors'] ?? []), 'is_string'));
    if ($code === 2 && $first === '') {
        return $fail($errors !== [] ? 'the gate could not run: ' . $errors[0] : 'the gate exited 2 and named no failing check', $code);
    }
    if (!in_array($code, [0, 1, 2], true)) {
        return $fail(sprintf('the gate exited %d', $code), $code);
    }

    return ['code' => $code, 'count' => (int)($json['gatingCount'] ?? 0), 'first' => $first, 'why' => ''];
}

/**
 * The data gate before a data import or `docker/sdk up` step, when the project has
 * `.ai-dev/gate-baseline.json`. True when the gate passed (exit 0 or 1); false when it has a gating
 * finding or did not run: the step does not run (no gate, no import).
 */
function rf_gate_passes(string $root, int $number): bool
{
    $gateScript = rf_gate_script($root);
    $log = sprintf('%s/logs/%02d-data-gate.log', RF_STATE, $number);
    $gate = rf_run_gate($root, $gateScript, rf_write_path($root, $log));
    $byHand = $gateScript !== '' ? $gateScript : '<skill-dir>/../spryker-import-tools/scripts/validate.php';
    if ($gate['why'] !== '') {
        printf("%2d  data gate (validate.php gate)  not run  %s\n", $number, is_file($root . '/' . $log) ? $log : '-');
        printf("The data gate did not run: %s. The step does not run without the gate (%s exists). Run `php %s gate` from the project root; when it passes, resume with --from %d.\n", $gate['why'], RF_GATE_BASELINE, $byHand, $number);

        return false;
    }
    printf("%2d  data gate (validate.php gate)  exit %d  %s\n", $number, $gate['code'], $log);
    if ($gate['code'] === 2) {
        printf("The data gate has %d gating finding(s) (first: %s). The step does not run. Run `php %s gate` from the project root, fix the findings, then resume with --from %d.\n", $gate['count'], mb_substr($gate['first'], 0, 200), $byHand, $number);

        return false;
    }

    return true;
}

/**
 * Run the selected steps of the plan (step numbers, 1-based). Container checks: console list for
 * importers and translator:generate-cache, /data/node_modules for the Yves build, the vendor frontend
 * dependencies before a build.
 *
 * @param list<int> $selected
 */
function rf_run(string $root, array $plan, array $selected, string $planFile): int
{
    rf_write_path($root, $planFile);
    $logDir = dirname(rf_write_path($root, RF_STATE . '/logs/console-list.log'));
    if (!is_dir($logDir)) {
        mkdir($logDir, 0775, true);
    }
    foreach ($plan['steps'] as $i => $step) {
        if (rf_call($step) === null) {
            fwrite(STDERR, sprintf("Step %d is not a command of the mapping: %s. Nothing ran.\n", $i + 1, json_encode($step)));

            return 2;
        }
    }
    $consoleList = null;
    $checkedFrontend = false;
    $gatePassed = false;
    $number = 0;
    $ran = 0;
    foreach ($plan['steps'] as $i => $step) {
        $number = $i + 1;
        if (!in_array($number, $selected, true)) {
            continue;
        }
        $call = rf_call($step);
        $logFile = rf_write_path($root, rf_log_file($number, $step));
        $slug = basename($logFile, '.log');
        $verify = RF_COMMANDS[$step['key']]['verify'] ?? null;
        if ($verify !== null) {
            if ($consoleList === null) {
                rf_execute(['console', 'list', '--raw'], $root, rf_write_path($root, RF_STATE . '/logs/console-list.log'));
                $consoleList = (string)file_get_contents($logDir . '/console-list.log');
            }
            $name = str_replace('{entity}', (string)$step['param'], $verify);
            if (!preg_match('/^' . preg_quote($name, '/') . '\s/m', to_plain_text($consoleList))) {
                printf("%2d  %s  not run: `%s` is not in docker/sdk console list  %s\n", $number, implode(' ', $call), $name, RF_STATE . '/logs/console-list.log');

                return 1;
            }
        }
        if (str_starts_with($step['key'], 'frontend:') && $step['key'] !== 'frontend:project:install-dependencies' && !$checkedFrontend && ($plan['vendorFrontend'] ?? []) !== []) {
            $checkedFrontend = true;
            $paths = [];
            foreach ($plan['vendorFrontend'] as $package) {
                foreach (rf_package_json_files($root, $package) as $packageJson) {
                    $json = json_decode((string)@file_get_contents($root . '/' . $packageJson), true);
                    foreach (array_keys(array_merge($json['dependencies'] ?? [], $json['devDependencies'] ?? [])) as $dependency) {
                        $paths[] = '/data/node_modules/' . $dependency;
                    }
                }
            }
            if ($paths !== []) {
                $checkLog = rf_write_path($root, RF_STATE . '/logs/' . $slug . '-dependencies.log');
                $code = rf_execute(['cli', 'ls -d ' . implode(' ', array_map('escapeshellarg', array_unique($paths)))], $root, $checkLog);
                printf("%2d  frontend dependency check  exit %d  %s\n", $number, $code, RF_STATE . '/logs/' . basename($checkLog));
                if ($code !== 0) {
                    echo "A dependency of a changed vendor module is missing: run frontend:project:install-dependencies first (plan again with the changed vendor/<package>/**/package.json); a package missing from the lock needs a lock update the user approves.\n" . rf_tail($checkLog);

                    return 1;
                }
            }
        }
        if (!empty(RF_COMMANDS[$step['key']]['nodeModules'])) {
            $code = rf_execute(['cli', 'ls -d /data/node_modules'], $root, rf_write_path($root, RF_STATE . '/logs/' . $slug . '-node-modules.log'));
            if ($code !== 0) {
                $call = ['up', '--assets'];
                printf("%2d  /data/node_modules is absent in the cli container: %s.\n", $number, RF_ASSETS_FALLBACK);
            }
        }
        $gated = $call[0] === 'up' || in_array($step['key'], ['data:import', 'data:import:glossary'], true);
        if ($gated && !$gatePassed && is_file($root . '/' . RF_GATE_BASELINE)) {
            $gatePassed = rf_gate_passes($root, $number);
            if (!$gatePassed) {
                $left = array_values(array_filter($selected, static fn (int $n): bool => $n >= $number));
                printf("Stopped at step %d. Steps %s did not run (resume with --from %d).\n", $number, rf_ranges($left), $number);

                return 1;
            }
        }
        $code = rf_execute($call, $root, $logFile);
        $ran++;
        printf("%2d  docker/sdk %s  exit %d  %s\n", $number, implode(' ', $call), $code, RF_STATE . '/logs/' . basename($logFile));
        if ($code === 0) {
            $plan['ranSteps'] = array_values(array_unique(array_merge((array)($plan['ranSteps'] ?? []), [$number])));
            $plan['ranAt'] = date('c');
            file_put_contents(rf_write_path($root, $planFile), json_encode($plan, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
        }
        if ($code !== 0) {
            printf("--- last %d lines of %s\n%s", RF_TAIL_LINES, RF_STATE . '/logs/' . basename($logFile), rf_tail($logFile));
            $left = array_values(array_filter($selected, static fn (int $n): bool => $n > $number));
            printf("Stopped at step %d.%s\n", $number, $left !== [] ? sprintf(' Steps %s did not run (resume with --from %d).', rf_ranges($left), $number) : '');

            return 1;
        }
    }
    return 0;
}

/**
 * After a run: the decisions the plan left open (their steps are not in the run) and the count of the
 * manual items.
 */
function rf_print_open(array $plan): void
{
    $decisions = (array)($plan['decisions'] ?? []);
    if ($decisions !== []) {
        echo "Open decisions (their steps did not run: plan again with the flag, or settle each by hand):\n";
        foreach ($decisions as $line) {
            echo '  - ' . $line . "\n";
        }
    }
    $manual = count((array)($plan['manual'] ?? []));
    if ($manual > 0) {
        printf("Manual items: %d (the skill does not run these; see the plan output or %s/plan.json).\n", $manual, RF_STATE);
    }
}

/**
 * The closing line of a run in which every selected step exited 0, and its exit code: 0, or
 * RF_EXIT_OPEN_DECISIONS when the plan has open decisions.
 */
function rf_close_run(array $plan, int $stepCount): int
{
    $open = count((array)($plan['decisions'] ?? []));
    if ($open > 0) {
        printf("The steps exited 0, but the refresh is not complete: %d open decision(s).\n", $open);

        return RF_EXIT_OPEN_DECISIONS;
    }
    printf("All %d step(s) exited 0.\n", $stepCount);

    return 0;
}

/**
 * Step numbers as ranges: [1, 2, 3, 5] → "1-3,5".
 *
 * @param list<int> $numbers ascending
 */
function rf_ranges(array $numbers): string
{
    $parts = [];
    $start = null;
    $previous = null;
    foreach (array_merge($numbers, [null]) as $number) {
        if ($start !== null && $number !== $previous + 1) {
            $parts[] = $start === $previous ? (string)$start : $start . '-' . $previous;
            $start = null;
        }
        $start ??= $number;
        $previous = $number;
    }

    return implode(',', $parts);
}

/**
 * The step numbers of a list argument such as "3,5".
 *
 * @return list<int>|null null when an item is not a step number of the plan
 */
function rf_step_list(string $value, int $stepCount): ?array
{
    $numbers = [];
    foreach (explode(',', $value) as $item) {
        if (!ctype_digit($item) || (int)$item < 1 || (int)$item > $stepCount) {
            return null;
        }
        $numbers[] = (int)$item;
    }

    return $numbers;
}

function rf_print_table(): void
{
    echo "| Row | Trigger | Commands |\n|---|---|---|\n";
    foreach (RF_ROWS as $id => [$trigger, $commands]) {
        printf("| %s | %s | %s |\n", $id, $trigger, $commands);
    }
    echo "\nRun order (groups): ";
    $parts = [];
    foreach (RF_GROUPS as $group => $name) {
        $keys = array_keys(array_filter(RF_COMMANDS, static fn (array $c): bool => $c['group'] === $group));
        $parts[] = sprintf('%d %s (%s)', $group, $name, implode(', ', $keys));
    }
    echo implode('; ', $parts) . "\n";
}

/**
 * The full refresh command, inside `script` for the pseudo-terminal docker/sdk up needs, with its log.
 */
function rf_full_command(string $osFamily): string
{
    $log = RF_STATE . '/logs/full-refresh.log';
    if ($osFamily === 'Linux') {
        return sprintf("script -q -e -c 'docker/sdk up --build --assets' %s", $log);
    }

    return sprintf('script -q %s docker/sdk up --build --assets', $log);
}

function rf_print_full(string $osFamily): void
{
    echo "Full refresh (opt-in; the targeted plan stays the default). This script does not run it.\n";
    echo 'Command: mkdir -p ' . RF_STATE . '/logs, then ' . rf_full_command($osFamily) . "\n";
    echo "Run it in the background (it can outlast the 10-minute timeout of a shell call), then read the log.\n";
    echo "It runs: the application images; composer install and dump-autoload; the build and build-development sections of config/install/<pipeline>.yml (pipeline docker by default); the build-static and build-static-<mode> sections; docker compose up -d (a container with a changed image or config is created again) and a restart of frontend and gateway. A project step in these sections runs too.\n";
    echo "Data: whether the command loads data without --data depends on the Docker SDK version of the project; on a project with real data, check it before the command. Not offered: --data. It runs init-storages-per-region and demodata again: the stock recipe drops every table (propel:tables:drop) and imports the demo data. That is destructive and outside this skill (boot-and-verify, destructive-command gate).\n";
    echo "Not covered: data imports of changed CSVs, the per-store queue drain (DMS), a queue worker restart (scheduler jobs are set up again only with --jobs), the phpstan result cache, a project step in any other section (for example demodata), and, in the stock recipe, cache:empty-all and cache:class-resolver:build (build-production only).\n";
    echo "After it: confirm the mutagen sync is connected (`mutagen sync list`), then verify the change.\n";
}

function rf_main(array $argv): int
{
    $mode = $argv[1] ?? '';
    $args = array_slice($argv, 2);
    $root = (string)realpath((string)getcwd());
    if ($mode === 'table') {
        rf_print_table();

        return 0;
    }
    if ($mode === 'full') {
        if ($args !== []) {
            fwrite(STDERR, "Usage: php refresh.php full (no options: --data is not offered)\n");

            return 2;
        }
        rf_print_full(PHP_OS_FAMILY);

        return 0;
    }
    $planFile = RF_STATE . '/plan.json';
    if ($mode === 'run') {
        $usage = "Usage: php refresh.php run [--from <step>] [--only <step>[,<step>]] [--skip <step>[,<step>]] [--force]\n";
        $options = ['--from' => null, '--only' => null, '--skip' => null];
        $force = false;
        for ($i = 0; $i < count($args); $i++) {
            if ($args[$i] === '--force') {
                $force = true;
            } elseif (array_key_exists($args[$i], $options) && isset($args[$i + 1])) {
                $options[$args[$i]] = $args[++$i];
            } else {
                fwrite(STDERR, $usage);

                return 2;
            }
        }
        $plan = json_decode((string)@file_get_contents($root . '/' . $planFile), true);
        if (!is_array($plan) || !is_array($plan['steps'] ?? null)) {
            fwrite(STDERR, "No plan at $planFile: run `refresh.php plan` first.\n");

            return 2;
        }
        $stepCount = count($plan['steps']);
        $ranSteps = array_values(array_map('intval', (array)($plan['ranSteps'] ?? [])));
        if ($stepCount > 0 && count(array_intersect(range(1, $stepCount), $ranSteps)) === $stepCount) {
            fwrite(STDERR, sprintf("The plan of %s ran to its end (%s): a plan runs one time. Plan again with `refresh.php plan`.\n", (string)($plan['createdAt'] ?? 'unknown'), (string)($plan['ranAt'] ?? 'unknown')));

            return 2;
        }
        $lists = [];
        foreach ($options as $option => $value) {
            $lists[$option] = $value === null ? null : rf_step_list($value, $stepCount);
            if ($value !== null && ($lists[$option] === null || ($option === '--from' && count($lists[$option]) !== 1))) {
                fwrite(STDERR, sprintf("%s takes %s between 1 and %d (the plan has %d step(s)).\n", $option, $option === '--from' ? 'one step number' : 'step numbers', $stepCount, $stepCount));

                return 2;
            }
        }
        $from = $lists['--from'][0] ?? 1;
        $selected = array_values(array_filter(range(1, max(1, $stepCount)), static fn (int $n): bool => $n <= $stepCount && $n >= $from
            && ($lists['--only'] === null || in_array($n, $lists['--only'], true))
            && ($lists['--skip'] === null || !in_array($n, $lists['--skip'], true))));
        $again = array_values(array_intersect($selected, $ranSteps));
        if ($again !== []) {
            $left = array_values(array_diff(range(1, $stepCount), $ranSteps));
            fwrite(STDERR, sprintf("Steps %s of this plan already exited 0 and do not run again. Select the steps that did not run (%s) with --from, --only or --skip, or plan again with `refresh.php plan`.\n", rf_ranges($again), rf_ranges($left)));

            return 2;
        }
        printf("Plan: created %s, %d file(s), %d step(s); this run: %s.\n", (string)($plan['createdAt'] ?? 'unknown'), count((array)($plan['files'] ?? [])), $stepCount, $selected === [] ? 'no step' : 'steps ' . rf_ranges($selected));
        if (!$force && ($options['--from'] !== null || $options['--only'] !== null) && $selected !== []) {
            $first = $selected[0];
            $firstLog = rf_log_file($first, $plan['steps'][$first - 1]);
            if (rf_log_unfinished($root, $firstLog)) {
                fwrite(STDERR, sprintf("The log of step %d (%s) has no exit line: the step may still run. Wait for it to end, or pass --force when it no longer runs.\n", $first, $firstLog));

                return 2;
            }
        }

        try {
            $code = rf_run($root, $plan, $selected, $planFile);
        } catch (RuntimeException $e) {
            fwrite(STDERR, $e->getMessage() . "\n");

            return 2;
        }
        if ($code !== 2) {
            rf_print_open($plan);
        }

        return $code === 0 ? rf_close_run($plan, count($selected)) : $code;
    }
    if ($mode === 'plan') {
        $code = rf_plan_main($root, $args, $planFile);
        if ($code === 2 && spryker_upgrade_outside_root($root, $root . '/' . $planFile) === null) {
            @unlink($root . '/' . $planFile);
        }

        return $code;
    }
    fwrite(STDERR, "Usage: php refresh.php plan [<file>...] [--base <ref>] [--store <STORE>]... [--router <app>[,<app>]] [--symptom yves-twig-stale|zed-twig-stale]... [--deploy-file <file>] [--print-only]\n"
            . "       php refresh.php run [--from <step>] [--only <step>[,<step>]] [--skip <step>[,<step>]] [--force]\n       php refresh.php table\n       php refresh.php full\n");

    return 2;
}

/**
 * The plan call: 0 written (or printed with --print-only), 2 usage error or no file.
 */
function rf_plan_main(string $root, array $args, string $planFile): int
{
    $paths = [];
    $base = 'HEAD';
    $flags = ['store' => [], 'router' => [], 'symptom' => []];
    $deployFile = 'deploy.dev.yml';
    $printOnly = false;
    for ($i = 0; $i < count($args); $i++) {
        $arg = $args[$i];
        $value = static function () use ($args, &$i, $arg): string {
            if (!isset($args[$i + 1])) {
                throw new InvalidArgumentException("$arg needs a value");
            }

            return $args[++$i];
        };
        try {
            match ($arg) {
                '--base' => $base = $value(),
                '--deploy-file' => $deployFile = $value(),
                '--store' => $flags['store'][] = strtoupper($value()),
                '--router' => $flags['router'] = array_merge($flags['router'], explode(',', $value())),
                '--symptom' => $flags['symptom'][] = $value(),
                '--print-only' => $printOnly = true,
                default => $paths[] = $arg,
            };
        } catch (InvalidArgumentException $e) {
            fwrite(STDERR, $e->getMessage() . "\n");

            return 2;
        }
    }
    if ($base === '' || str_starts_with($base, '-')) {
        fwrite(STDERR, "--base takes a git ref such as HEAD~1; a value that starts with - is not accepted\n");

        return 2;
    }
    foreach ($flags['router'] as $router) {
        if (!isset(RF_ROUTERS[$router])) {
            fwrite(STDERR, "--router takes " . implode(', ', array_keys(RF_ROUTERS)) . "\n");

            return 2;
        }
    }
    foreach ($flags['symptom'] as $symptom) {
        if (!in_array($symptom, ['yves-twig-stale', 'zed-twig-stale'], true)) {
            fwrite(STDERR, "--symptom takes yves-twig-stale or zed-twig-stale\n");

            return 2;
        }
    }
    foreach ($flags['store'] as $store) {
        if (!preg_match('/^[A-Z][A-Z0-9_]*$/', $store)) {
            fwrite(STDERR, "--store takes a store name such as DE\n");

            return 2;
        }
    }
    foreach ($paths as $path) {
        if (str_starts_with($path, '--')) {
            fwrite(STDERR, "Unknown option: $path\n");

            return 2;
        }
    }

    $git = rf_has_git($root);
    $notFound = [];
    $unknown = [];
    try {
        $files = match (true) {
            $paths !== [] => rf_files_from_args($root, $paths, $base, $git, $notFound, $unknown),
            $git && $flags['symptom'] === [] => rf_files_from_git($root, $base),
            default => [],
        };
    } catch (RuntimeException $e) {
        fwrite(STDERR, $e->getMessage() . "\n");

        return 2;
    }
    if ($files === [] && $unknown === [] && $flags['symptom'] === []) {
        fwrite(STDERR, match (true) {
            $notFound !== [] => sprintf("Not found (not on disk and not in %s): %s. Check the paths; a deleted file is named D:<path>.\n", $base, implode(', ', $notFound)),
            $git => "No changed files against $base.\n",
            default => "No files given and no git repository: name the changed files.\n",
        });

        return 2;
    }
    $context = rf_context($root, $base, $deployFile, $git);
    $plan = rf_plan($context, $files, $flags, $unknown);
    $plan['notFound'] = $notFound;
    $plan['files'] = $files;
    $plan['createdAt'] = date('c');
    if ($printOnly) {
        rf_print_plan($plan, count($files) + count($unknown), 'not written (--print-only): `run` does not use this plan');

        return 0;
    }
    try {
        $ignoreFile = rf_write_path($root, RF_STATE . '/.gitignore');
        $planPath = rf_write_path($root, $planFile);
    } catch (RuntimeException $e) {
        fwrite(STDERR, $e->getMessage() . "\n");

        return 2;
    }
    if (!is_dir(dirname($planPath))) {
        mkdir(dirname($planPath), 0775, true);
    }
    if (!is_file($ignoreFile)) {
        file_put_contents($ignoreFile, "*\n");
    }
    file_put_contents($planPath, json_encode($plan, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
    rf_print_plan($plan, count($files) + count($unknown), $planFile);

    return 0;
}

if (realpath($argv[0] ?? '') === __FILE__) {
    exit(rf_main($argv));
}

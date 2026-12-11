<?php

/**
 * The fixed edits and the static verification of the configure-codebase skill: register a custom project
 * namespace (Edits 1-3), add the runnable seed test module with its include lines (Edit 4, seed), and
 * check the registration and the test scoping (§ Verify).
 *
 * Usage (from the project root):
 *   php namespace.php register [--namespace <Ns>] [--plan]
 *   php namespace.php seed [--namespace <Ns>] [--plan]
 *   php namespace.php check [--namespace <Ns>]
 *
 * Without --namespace the script reads `namespace: { mode: …, name: … }` from .ai-dev/project-setup.md.
 * mode keep-shipped (alias keep-pyz) prints the skip line and exits 0. The namespace the clone ships
 * (<Shipped>, Pyz on a stock demoshop) is read from config_default.php and composer.json.
 *
 * register and seed write only inside the project and only additively; a file of an unknown shape is
 * left as it is and listed for a hand edit. With --plan they write nothing and print the edits they
 * would make. check only reads. Each mode, except with --plan, writes its detail to
 * .ai-dev/configure-codebase/<mode>.md.
 *
 * Exit codes: 0 good (register, seed: every edit in place; check: no finding); 1 findings, an edit
 * left for a hand edit, a kept seed file with other content, or (--plan) an edit to make; 2 the script
 * could not run (usage, no composer.json in the working folder, no namespace, an invalid namespace).
 */

declare(strict_types=1);

const CC_DETAIL_DIR = '.ai-dev/configure-codebase';
const CC_STATE_FILE = '.ai-dev/project-setup.md';
const CC_TEMPLATES = __DIR__ . '/../templates/seed';
const CC_RESERVED = ['Pyz', 'Spryker', 'SprykerShop', 'SprykerEco', 'SprykerFeature', 'SprykerSdk', 'SprykerMiddleware', 'SprykerTest', 'SprykerConfig', 'Orm', 'Generated', 'Propel'];
const CC_BASE_CONFIG = 'config/Shared/config_default.php';
const CC_BASE_ASSIGNMENTS = ['KernelConstants::PROJECT_NAMESPACE', 'KernelConstants::PROJECT_NAMESPACES', 'GlueBackendApiApplicationConstants::PROJECT_NAMESPACES'];
const CC_API_PLATFORM = ['config/Glue/packages/spryker_api_platform.php', 'config/GlueBackend/packages/spryker_api_platform.php', 'config/GlueStorefront/packages/spryker_api_platform.php'];
const CC_SRC_LAYERS = ['Client', 'Glue', 'Service', 'Shared', 'Yves', 'Zed/Translator/data', 'Zed'];
const CC_TEST_LAYERS = ['Zed', 'Yves', 'Glue', 'Shared'];
const CC_SEED_DIR = 'tests/%sTest/Shared/Example';
const CC_SEED_FILES = ['codeception.yml' => 'codeception.yml.tpl', 'Example/ExampleCest.php' => 'ExampleCest.php.tpl', 'Example/ProjectNamespaceCest.php' => 'ProjectNamespaceCest.php.tpl'];
const CC_CORE_STORE_HELPER = '\\SprykerTest\\Shared\\Store\\Helper\\StoreDependencyHelper';
const CC_PROJECT_STORE_HELPER = 'tests/%sTest/Shared/Store/_support/Helper/StoreDependencyHelper.php';
const CC_MAX_LINES = 12;

const CC_HELP = <<<'HELP'
Usage (from the project root):
  php namespace.php register [--namespace <Ns>] [--plan]
  php namespace.php seed [--namespace <Ns>] [--plan]
  php namespace.php check [--namespace <Ns>]

The namespace: --namespace, else `namespace: { mode: custom, name: <Ns> }` in .ai-dev/project-setup.md.
mode keep-shipped (alias keep-pyz): prints `skipped (keep-shipped: <name>)` and exits 0. <Ns> is
CamelCase and is not Pyz, the shipped namespace or a core namespace.

<Shipped> is the namespace the clone ships (Pyz on a stock demoshop): the first KernelConstants::
PROJECT_NAMESPACES item of config/Shared/config_default.php, other than <Ns>, that composer.json
autoloads from src/<Shipped>/; else the first such autoload psr-4 key; else that first item; else Pyz.

--plan     register and seed: write nothing, not even the detail file; print every edit the mode
           would make. Exit 0 when nothing is left to do, else 1.

register  Edits 1-3, additive and idempotent:
          - every PROJECT_NAMESPACES assignment in config/Shared/config_default*.php (the base file and
            each -<env> overlay) gets <Ns> first: ['<Ns>', '<Shipped>']; KernelConstants::
            PROJECT_NAMESPACE becomes '<Ns>';
          - 'src/<Ns>' after 'src/<Shipped>' in sourceDirectories() of config/{Glue,GlueBackend,
            GlueStorefront}/packages/spryker_api_platform.php;
          - composer.json: autoload psr-4 "<Ns>\\": "src/<Ns>/", autoload-dev "<Ns>Test\\":
            "tests/<Ns>Test/" (only when composer.json is in Composer's own format);
          - .gitkeep skeletons: src/<Ns>/{Client,Glue,Service,Shared,Yves,Zed,Zed/Translator/data},
            tests/<Ns>Test/{Zed,Yves,Glue,Shared}.
seed      Edit 4, the seed module: tests/<Ns>Test/Shared/Example/ (codeception.yml, ExampleCest,
          ProjectNamespaceCest) from the skill's templates/seed/, then <Ns>Test/*/* next to
          <Shipped>Test/*/* in the include and src/<Ns>/*.php next to src/<Shipped>/*.php in the
          coverage whitelist of codeception.yml and of every tests/codeception.*.yml. The include
          lines are added only when a module codeception.yml exists under tests/<Ns>Test/*/*. An
          existing seed file with other content is kept and listed (exit 1): compare it with the
          template by hand.
check     § Verify, read-only: <Ns> first in every PROJECT_NAMESPACES assignment; the API Platform
          source directories; composer autoload; the skeletons; BOTH namespaces in the include and the
          whitelist of every codeception config; a module under each <Ns>Test include; the seed
          module; no projectNamespaces list without <Ns> under tests/; no suite on the core
          StoreDependencyHelper; the <Ns>Test branch of test-autoload.php; the edited PHP parses;
          composer.json, package.json and tsconfig*.json parse.

Output: at most 12 lines; the detail goes to .ai-dev/configure-codebase/<mode>.md (--plan: every line,
no file).

Exit codes: 0 good; 1 findings, an edit left for a hand edit, a kept seed file with other content, or
(--plan) an edit to make; 2 the script could not run (usage, no composer.json in the working folder, no
namespace, an invalid namespace).

HELP;

// --- helpers ---------------------------------------------------------------------------------------

/**
 * @param list<string> $lines
 */
function cc_write_detail(string $root, string $mode, string $ns, array $lines): string
{
    $rel = CC_DETAIL_DIR . "/{$mode}.md";
    @mkdir($root . '/' . CC_DETAIL_DIR, 0777, true);
    file_put_contents($root . '/' . $rel, "# configure-codebase {$mode} — namespace {$ns} — " . date('Y-m-d H:i:s') . "\n\n" . implode("\n", array_map(static fn (string $l): string => "- {$l}", $lines)) . "\n");

    return $rel;
}

/**
 * @param list<string> $lines
 */
function cc_print(array $lines, string $detail): void
{
    if (count($lines) > CC_MAX_LINES - 1) {
        $more = count($lines) - (CC_MAX_LINES - 2);
        $lines = array_slice($lines, 0, CC_MAX_LINES - 2);
        $lines[] = "… {$more} more line(s) in {$detail}";
    }
    foreach ($lines as $line) {
        echo $line . "\n";
    }
    echo "detail: {$detail}\n";
}

/**
 * The output of register and seed: the detail file and the short output, or with --plan every line
 * and no file. The last line of $lines is the status line; with --plan the detail goes before it.
 *
 * @param list<string> $lines
 * @param list<string> $detail
 */
function cc_finish(string $root, string $mode, string $ns, array $lines, array $detail, bool $plan): void
{
    if (!$plan) {
        cc_print($lines, cc_write_detail($root, $mode, $ns, array_merge($lines, $detail)));

        return;
    }
    $status = (string) array_pop($lines);
    $planned = array_filter($detail, static fn (string $l): bool => !str_starts_with($l, 'already') && !str_ends_with($l, ': ok'));
    foreach (array_merge($lines, $planned, [$status]) as $line) {
        echo $line . "\n";
    }
}

/**
 * The namespace the clone ships: the first KernelConstants::PROJECT_NAMESPACES item of the base config,
 * other than $ns, that composer.json autoloads from src/<name>/; else the first such autoload key; else
 * that first item; else null.
 */
function cc_shipped(string $root, string $ns): ?string
{
    $autoload = [];
    $composer = json_decode((string) file_get_contents($root . '/composer.json'), true);
    foreach ((array) ($composer['autoload']['psr-4'] ?? []) as $prefix => $path) {
        $name = rtrim((string) $prefix, '\\');
        $generated = in_array($name, CC_RESERVED, true) && $name !== 'Pyz';
        if ($name !== $ns && !$generated && is_string($path) && rtrim($path, '/') === "src/{$name}" && preg_match('/^[A-Z][A-Za-z0-9]*$/', $name) === 1 && !str_starts_with($name, 'Spryker')) {
            $autoload[] = $name;
        }
    }
    $configured = [];
    $base = $root . '/' . CC_BASE_CONFIG;
    foreach (is_file($base) ? cc_assignments((string) file_get_contents($base)) : [] as $a) {
        if ($a['const'] === 'KernelConstants::PROJECT_NAMESPACES' && $a['items'] !== null) {
            $configured = array_values(array_diff($a['items'], [$ns]));
        }
    }
    foreach ($configured as $name) {
        if (in_array($name, $autoload, true)) {
            return $name;
        }
    }

    return $autoload[0] ?? $configured[0] ?? null;
}

function cc_line(string $source, int $offset): int
{
    return substr_count(substr($source, 0, $offset), "\n") + 1;
}

function cc_parses(string $code): bool
{
    try {
        PhpToken::tokenize($code, TOKEN_PARSE);

        return true;
    } catch (ParseError) {
        return false;
    }
}

/** @return list<string> project-relative paths of config_default.php and its overlays */
function cc_config_files(string $root): array
{
    $files = glob($root . '/config/Shared/config_default*.php') ?: [];
    sort($files);

    return array_map(static fn (string $p): string => substr($p, strlen($root) + 1), $files);
}

/** @return list<string> codeception.yml and every tests/codeception.*.yml */
function cc_codeception_configs(string $root): array
{
    $files = is_file($root . '/codeception.yml') ? ['codeception.yml'] : [];
    $aggregate = glob($root . '/tests/codeception.*.yml') ?: [];
    sort($aggregate);
    foreach ($aggregate as $file) {
        $files[] = substr($file, strlen($root) + 1);
    }

    return $files;
}

/**
 * The namespace to use, or the reason the step is skipped.
 *
 * @return array{ns: ?string, skip: ?string, error: ?string}
 */
function cc_namespace(string $root, ?string $option): array
{
    $ns = $option;
    if ($ns === null) {
        $state = is_file($root . '/' . CC_STATE_FILE) ? (string) file_get_contents($root . '/' . CC_STATE_FILE) : '';
        if (!preg_match('/^namespace:\s*\{([^}]*)\}/m', $state, $m)) {
            return ['ns' => null, 'skip' => null, 'error' => 'no --namespace and no `namespace: { mode: …, name: … }` line in ' . CC_STATE_FILE];
        }
        $mode = preg_match('/mode:\s*([\w-]+)/', $m[1], $mm) ? $mm[1] : '';
        $name = preg_match('/name:\s*([\w-]+)/', $m[1], $nm) ? $nm[1] : '';
        if (in_array($mode, ['keep-shipped', 'keep-pyz'], true)) {
            return ['ns' => null, 'skip' => "skipped (keep-shipped: {$name})", 'error' => null];
        }
        $ns = $name;
    }
    if (preg_match('/^[A-Z][A-Za-z0-9]*$/', $ns) !== 1) {
        return ['ns' => null, 'skip' => null, 'error' => "namespace \"{$ns}\" is not CamelCase (letters and digits, first an upper-case letter)"];
    }
    if (in_array($ns, CC_RESERVED, true) || str_starts_with($ns, 'Spryker')) {
        return ['ns' => null, 'skip' => null, 'error' => "namespace \"{$ns}\" collides with Pyz or a core namespace"];
    }

    return ['ns' => $ns, 'skip' => null, 'error' => null];
}

// --- register: config, API Platform, composer.json, skeletons --------------------------------------

/**
 * The PROJECT_NAMESPACE(S) assignments of a config file.
 *
 * @return list<array{const: string, list: bool, offset: int, length: int, prefix: string, rhs: string, items: ?list<string>}>
 */
function cc_assignments(string $source): array
{
    $found = [];
    preg_match_all('/(\$config\[\s*\\\\?([\w\\\\]+)::(PROJECT_NAMESPACES?)\s*\]\s*=\s*)([^;]*);/', $source, $all, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
    foreach ($all as $m) {
        $class = substr((string) strrchr('\\' . $m[2][0], '\\'), 1);
        $rhs = trim($m[4][0]);
        $items = null;
        if ($m[3][0] === 'PROJECT_NAMESPACES' && preg_match('/^\[(.*)\]$/s', $rhs, $inner)) {
            $items = [];
            foreach (explode(',', $inner[1]) as $part) {
                $part = trim($part);
                if ($part === '') {
                    continue;
                }
                if (!preg_match('/^([\'"])(\w+)\1$/', $part, $q)) {
                    $items = null;
                    break;
                }
                $items[] = $q[2];
            }
        } elseif ($m[3][0] === 'PROJECT_NAMESPACE' && preg_match('/^([\'"])(\w+)\1$/', $rhs, $q)) {
            $items = [$q[2]];
        }
        $found[] = ['const' => "{$class}::{$m[3][0]}", 'list' => $m[3][0] === 'PROJECT_NAMESPACES', 'offset' => $m[0][1], 'length' => strlen($m[0][0]), 'prefix' => $m[1][0], 'rhs' => $rhs, 'items' => $items];
    }

    return $found;
}

/**
 * @return array{source: string, changed: list<string>, manual: list<string>, ok: list<string>}
 */
function cc_patch_config(string $source, string $file, string $ns): array
{
    $changed = [];
    $manual = [];
    $ok = [];
    $assignments = cc_assignments($source);
    if ($file === CC_BASE_CONFIG) {
        $present = array_column($assignments, 'const');
        foreach (CC_BASE_ASSIGNMENTS as $wanted) {
            if (!in_array($wanted, $present, true)) {
                $manual[] = "{$file}: no \$config[{$wanted}] assignment — add it by hand";
            }
        }
    }
    foreach (array_reverse($assignments) as $a) {
        $line = cc_line($source, $a['offset']);
        if ($a['items'] === null) {
            $manual[] = "{$file}:{$line} {$a['const']} is not a literal — edit by hand";
            continue;
        }
        if (!$a['list']) {
            if ($a['items'] === [$ns]) {
                $ok[] = "{$file}:{$line} {$a['const']}";
                continue;
            }
            $new = $a['prefix'] . "'{$ns}';";
        } else {
            if (($a['items'][0] ?? null) === $ns) {
                $ok[] = "{$file}:{$line} {$a['const']}";
                continue;
            }
            $items = array_merge([$ns], array_values(array_diff($a['items'], [$ns])));
            if (str_contains($a['rhs'], "\n")) {
                $indent = preg_match('/\n([ \t]+)\S/', $a['rhs'], $im) ? $im[1] : '    ';
                $lineStart = strrpos(substr($source, 0, $a['offset']), "\n");
                $outer = preg_match('/^[ \t]*/', substr($source, $lineStart === false ? 0 : $lineStart + 1), $om) ? $om[0] : '';
                $rhs = "[\n" . implode('', array_map(static fn (string $i): string => "{$indent}'{$i}',\n", $items)) . "{$outer}]";
            } else {
                $rhs = '[' . implode(', ', array_map(static fn (string $i): string => "'{$i}'", $items)) . ']';
            }
            $new = $a['prefix'] . $rhs . ';';
        }
        $source = substr($source, 0, $a['offset']) . $new . substr($source, $a['offset'] + $a['length']);
        $changed[] = "{$file}:{$line} {$a['const']}";
    }

    return ['source' => $source, 'changed' => array_reverse($changed), 'manual' => $manual, 'ok' => $ok];
}

/**
 * @return array{source: string, status: string}
 */
function cc_patch_api_platform(string $source, string $ns, string $shipped): array
{
    $quoted = preg_quote($shipped, '/');
    if (!preg_match('/sourceDirectories\(\s*\[(.*?)\]\s*\)/s', $source, $m, PREG_OFFSET_CAPTURE)) {
        return ['source' => $source, 'status' => 'manual: no sourceDirectories([...]) call'];
    }
    $inner = $m[1][0];
    if (preg_match('/([\'"])src\/' . $ns . '\/?\1/', $inner) === 1) {
        return ['source' => $source, 'status' => 'ok'];
    }
    $start = $m[1][1];
    if (preg_match('/^([ \t]*)([\'"])src\/' . $quoted . '\/?\2(,?)[ \t]*$/m', $inner, $pyz, PREG_OFFSET_CAPTURE)) {
        $lineEnd = $start + $pyz[0][1] + strlen($pyz[0][0]);
        $comma = $pyz[3][0] === '' ? ',' : '';
        $insert = $comma . "\n" . $pyz[1][0] . "'src/{$ns}'" . ($pyz[3][0] === '' ? '' : ',');

        return ['source' => substr($source, 0, $lineEnd) . $insert . substr($source, $lineEnd), 'status' => 'changed'];
    }
    if (preg_match('/([\'"])src\/' . $quoted . '\/?\1/', $inner, $pyz, PREG_OFFSET_CAPTURE)) {
        $at = $start + $pyz[0][1] + strlen($pyz[0][0]);

        return ['source' => substr($source, 0, $at) . ", 'src/{$ns}'" . substr($source, $at), 'status' => 'changed'];
    }

    return ['source' => $source, 'status' => "manual: no 'src/{$shipped}' entry to place 'src/{$ns}' next to"];
}

/** @return array{status: string, text: ?string} */
function cc_patch_composer(string $root, string $ns): array
{
    $path = $root . '/composer.json';
    $original = (string) file_get_contents($path);
    $data = json_decode($original, false);
    if (!$data instanceof stdClass) {
        return ['status' => 'manual: composer.json does not parse', 'text' => null];
    }
    $wanted = ['autoload' => ["{$ns}\\" => "src/{$ns}/"], 'autoload-dev' => ["{$ns}Test\\" => "tests/{$ns}Test/"]];
    $missing = [];
    foreach ($wanted as $section => $pair) {
        $key = (string) array_key_first($pair);
        $current = $data->{$section}->{'psr-4'}->{$key} ?? null;
        if ($current === $pair[$key]) {
            continue;
        }
        if ($current !== null) {
            return ['status' => "manual: {$section}.psr-4 \"{$key}\" maps to {$current}, not {$pair[$key]}", 'text' => null];
        }
        $missing[$section] = [$key, $pair[$key]];
    }
    if ($missing === []) {
        return ['status' => 'ok', 'text' => null];
    }
    $flags = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;
    if (json_encode($data, $flags) . "\n" !== $original) {
        $list = implode('; ', array_map(static fn (string $s, array $p): string => "{$s}.psr-4 \"" . str_replace('\\', '\\\\', $p[0]) . "\": \"{$p[1]}\"", array_keys($missing), $missing));

        return ['status' => "manual: composer.json is not in Composer's own format, so the script does not rewrite it — add by hand: {$list}", 'text' => null];
    }
    foreach ($missing as $section => [$key, $value]) {
        if (!isset($data->{$section}) || !$data->{$section} instanceof stdClass) {
            $data->{$section} = new stdClass();
        }
        if (!isset($data->{$section}->{'psr-4'}) || !$data->{$section}->{'psr-4'} instanceof stdClass) {
            $data->{$section}->{'psr-4'} = new stdClass();
        }
        $data->{$section}->{'psr-4'}->{$key} = $value;
    }

    return ['status' => 'changed', 'text' => json_encode($data, $flags) . "\n"];
}

function cc_mode_register(string $root, string $ns, string $shipped, bool $plan): int
{
    $verb = $plan ? 'to change' : 'changed';
    $lines = [];
    $detail = [];
    $manual = [];
    $changedFiles = [];
    $configs = cc_config_files($root);
    if (!in_array(CC_BASE_CONFIG, $configs, true)) {
        $manual[] = CC_BASE_CONFIG . ' is absent — ask where the namespace is configured';
    }
    $assignmentCount = 0;
    foreach ($configs as $file) {
        $source = (string) file_get_contents($root . '/' . $file);
        $result = cc_patch_config($source, $file, $ns);
        $assignmentCount += count($result['changed']) + count($result['ok']);
        $manual = array_merge($manual, $result['manual']);
        foreach ($result['changed'] as $c) {
            $detail[] = "{$verb}: {$c}";
        }
        foreach ($result['ok'] as $c) {
            $detail[] = "already: {$c}";
        }
        if ($result['changed'] !== []) {
            if (!cc_parses($result['source'])) {
                $manual[] = "{$file}: the edit would not parse — nothing written";
                continue;
            }
            if (!$plan) {
                file_put_contents($root . '/' . $file, $result['source']);
            }
            $changedFiles[] = $file;
        }
    }
    $lines[] = 'config: ' . count($configs) . ' file(s), ' . $assignmentCount . " namespace assignment(s); {$verb}: " . ($changedFiles === [] ? 'none' : implode(', ', array_map('basename', $changedFiles)));

    $api = [];
    $apiChanged = 0;
    foreach (CC_API_PLATFORM as $file) {
        if (!is_file($root . '/' . $file)) {
            $api[] = basename(dirname($file, 2)) . ' absent';
            continue;
        }
        $source = (string) file_get_contents($root . '/' . $file);
        $result = cc_patch_api_platform($source, $ns, $shipped);
        $status = $result['status'] === 'changed' ? $verb : $result['status'];
        if (str_starts_with($status, 'manual')) {
            $manual[] = "{$file}: " . substr($status, 8);
        } elseif ($result['status'] === 'changed') {
            $apiChanged++;
            if (!$plan) {
                file_put_contents($root . '/' . $file, $result['source']);
            }
        }
        $api[] = basename(dirname($file, 2)) . ' ' . (str_starts_with($status, 'manual') ? 'by hand' : $status);
        $detail[] = "{$file}: {$status}";
    }
    $lines[] = "api platform sourceDirectories 'src/{$ns}' after 'src/{$shipped}': " . implode(', ', $api);

    $composer = cc_patch_composer($root, $ns);
    if ($composer['text'] !== null && !$plan) {
        file_put_contents($root . '/composer.json', $composer['text']);
    }
    if (str_starts_with($composer['status'], 'manual')) {
        $manual[] = substr($composer['status'], 8);
    }
    $composerStatus = match (true) {
        str_starts_with($composer['status'], 'manual') => 'by hand',
        $composer['status'] === 'changed' => $verb,
        default => $composer['status'],
    };
    $lines[] = "composer.json autoload: {$composerStatus} ({$ns}\\ → src/{$ns}/, {$ns}Test\\ → tests/{$ns}Test/; the dump runs at boot)";

    $created = 0;
    $dirs = array_merge(array_map(static fn (string $l): string => "src/{$ns}/{$l}", CC_SRC_LAYERS), array_map(static fn (string $l): string => "tests/{$ns}Test/{$l}", CC_TEST_LAYERS));
    foreach ($dirs as $dir) {
        if ($plan) {
            $empty = !is_dir($root . '/' . $dir) || (scandir($root . '/' . $dir) ?: []) === ['.', '..'];
            $child = array_filter($dirs, static fn (string $d): bool => str_starts_with($d, $dir . '/')) !== [];
            $created += $empty && !$child ? 1 : 0;
            continue;
        }
        if (!is_dir($root . '/' . $dir)) {
            mkdir($root . '/' . $dir, 0777, true);
        }
        if ((scandir($root . '/' . $dir) ?: []) === ['.', '..']) {
            touch($root . '/' . $dir . '/.gitkeep');
            $created++;
        }
    }
    $lines[] = "skeletons: {$created} .gitkeep " . ($plan ? 'to create' : 'created') . " (src/{$ns}/…, tests/{$ns}Test/…)";
    foreach ($manual as $m) {
        $lines[] = "by hand: {$m}";
    }
    $todo = count($changedFiles) + $apiChanged + ($composer['status'] === 'changed' ? 1 : 0) + $created;
    if ($plan) {
        $lines[] = $todo + count($manual) === 0 ? "plan: {$ns} is registered — nothing to change" : "plan: nothing written; {$todo} edit(s) to make, " . count($manual) . ' for a hand edit — run register without --plan to apply';
    } else {
        $lines[] = $manual === [] ? "register: {$ns} registered — run check after the seed" : 'register: ' . count($manual) . ' edit(s) left for a hand edit';
    }
    cc_finish($root, 'register', $ns, $lines, $detail, $plan);

    return $manual === [] && (!$plan || $todo === 0) ? 0 : 1;
}

// --- seed: the seed module and the include lines ---------------------------------------------------

/**
 * Add <Ns>Test/*\/* next to <Shipped>Test/*\/* (include) and src/<Ns>/*.php next to src/<Shipped>/*.php
 * (whitelist).
 *
 * @return array{source: string, include: string, whitelist: string}
 */
function cc_patch_codeception(string $source, string $ns, string $shipped): array
{
    $result = ['source' => $source, 'include' => 'ok', 'whitelist' => 'ok'];
    $quoted = preg_quote($shipped, '/');
    if (!str_contains($source, "{$ns}Test/*/*")) {
        if (preg_match('/^([ \t]*-[ \t]*)([\'"]?)((?:tests\/)?)' . $quoted . 'Test\/\*\/\*\2[ \t]*$/m', $source, $m, PREG_OFFSET_CAPTURE)) {
            $line = "{$m[1][0]}{$m[2][0]}{$m[3][0]}{$ns}Test/*/*{$m[2][0]}\n";
            $source = substr($source, 0, $m[0][1]) . $line . substr($source, $m[0][1]);
            $result['include'] = 'changed';
        } elseif (preg_match('/([\'"]?)((?:tests\/)?)' . $quoted . 'Test\/\*\/\*\1/', $source, $m, PREG_OFFSET_CAPTURE)) {
            $insert = "{$m[1][0]}{$m[2][0]}{$ns}Test/*/*{$m[1][0]}, ";
            $source = substr($source, 0, $m[0][1]) . $insert . substr($source, $m[0][1]);
            $result['include'] = 'changed';
        } else {
            $result['include'] = "manual: no {$shipped}Test/*/* include entry";
        }
    }
    if (!str_contains($source, "src/{$ns}/*.php")) {
        if (preg_match('/^([ \t]*-[ \t]*)([\'"]?)((?:\.\.\/)*)src\/' . $quoted . '\/\*\.php\2[ \t]*$/m', $source, $m, PREG_OFFSET_CAPTURE)) {
            $line = "{$m[1][0]}{$m[2][0]}{$m[3][0]}src/{$ns}/*.php{$m[2][0]}\n";
            $source = substr($source, 0, $m[0][1]) . $line . substr($source, $m[0][1]);
            $result['whitelist'] = 'changed';
        } elseif (preg_match('/([\'"]?)((?:\.\.\/)*)src\/' . $quoted . '\/\*\.php\1/', $source, $m, PREG_OFFSET_CAPTURE)) {
            $insert = "{$m[1][0]}{$m[2][0]}src/{$ns}/*.php{$m[1][0]}, ";
            $source = substr($source, 0, $m[0][1]) . $insert . substr($source, $m[0][1]);
            $result['whitelist'] = 'changed';
        } else {
            $result['whitelist'] = "manual: no src/{$shipped}/*.php whitelist entry";
        }
    }
    $result['source'] = $source;

    return $result;
}

function cc_mode_seed(string $root, string $ns, string $shipped, bool $plan): int
{
    $verb = $plan ? 'to change' : 'changed';
    $lines = [];
    $detail = [];
    $manual = [];
    $kept = [];
    $seedDir = sprintf(CC_SEED_DIR, $ns);
    $written = [];
    foreach (CC_SEED_FILES as $target => $template) {
        $content = str_replace(['{{NS}}', '{{SHIPPED}}'], [$ns, $shipped], (string) file_get_contents(CC_TEMPLATES . '/' . $template));
        $path = $root . '/' . $seedDir . '/' . $target;
        if (is_file($path)) {
            if ((string) file_get_contents($path) !== $content) {
                $kept[] = "{$seedDir}/{$target}";
            } else {
                $detail[] = "already: {$seedDir}/{$target}";
            }
            continue;
        }
        if (!$plan) {
            @mkdir(dirname($path), 0777, true);
            if (!is_dir(dirname($path)) || @file_put_contents($path, $content) === false) {
                $manual[] = "could not write {$seedDir}/{$target}";
                continue;
            }
        }
        $written[] = $target;
        $detail[] = ($plan ? 'to write' : 'written') . ": {$seedDir}/{$target}";
    }
    $lines[] = "seed: {$seedDir}/ — " . ($written === [] ? 'already in place' : ($plan ? 'to write: ' : 'written: ') . implode(', ', $written));
    foreach ($kept as $k) {
        $lines[] = "kept: {$k} (other content than the template) — compare it with templates/seed/ by hand";
    }
    $modules = glob($root . "/tests/{$ns}Test/*/*/codeception.yml") ?: [];
    $changed = [];
    if ($modules === [] && !($plan && in_array('codeception.yml', $written, true))) {
        $manual[] = "no module codeception.yml under tests/{$ns}Test/*/* — no include line added (an include that matches nothing stops codecept for the whole project)";
    } else {
        foreach (cc_codeception_configs($root) as $file) {
            $result = cc_patch_codeception((string) file_get_contents($root . '/' . $file), $ns, $shipped);
            foreach (['include', 'whitelist'] as $part) {
                $detail[] = "{$file} {$part}: " . ($result[$part] === 'changed' ? $verb : $result[$part]);
                if (str_starts_with($result[$part], 'manual')) {
                    $manual[] = "{$file}: " . substr($result[$part], 8) . ' — add the ' . ($part === 'include' ? "{$ns}Test/*/* include" : "src/{$ns}/*.php whitelist entry") . ' by hand';
                }
            }
            if ($result['include'] === 'changed' || $result['whitelist'] === 'changed') {
                if (!$plan) {
                    file_put_contents($root . '/' . $file, $result['source']);
                }
                $changed[] = $file;
            }
        }
        $lines[] = 'codeception include and whitelist: ' . count(cc_codeception_configs($root)) . " config(s); {$verb}: " . ($changed === [] ? 'none' : implode(', ', $changed));
    }
    foreach ($manual as $m) {
        $lines[] = "by hand: {$m}";
    }
    $todo = count($written) + count($changed);
    if ($plan) {
        $lines[] = $todo + count($manual) + count($kept) === 0 ? "plan: the seed of {$ns} is in place — nothing to change" : "plan: nothing written; {$todo} file(s) to write or change, " . count($manual) . ' for a hand edit, ' . count($kept) . ' kept — run seed without --plan to apply';
    } else {
        $lines[] = 'next: the store helper, the projectNamespaces sweep and the test-autoload.php branch (SKILL.md Edit 4); then check. The green run is post-boot (boot-and-verify).';
    }
    cc_finish($root, 'seed', $ns, $lines, $detail, $plan);

    return $manual === [] && $kept === [] && (!$plan || $todo === 0) ? 0 : 1;
}

// --- check -----------------------------------------------------------------------------------------

/** @return list<string> project-relative paths of every codeception*.yml under tests/ */
function cc_test_yml(string $root): array
{
    if (!is_dir($root . '/tests')) {
        return [];
    }
    $found = [];
    $dirs = new RecursiveDirectoryIterator($root . '/tests', FilesystemIterator::SKIP_DOTS);
    $filter = new RecursiveCallbackFilterIterator($dirs, static fn (SplFileInfo $f): bool => !$f->isDir() || !in_array($f->getFilename(), ['node_modules', '_output', '_generated', '_data', 'vendor'], true));
    foreach (new RecursiveIteratorIterator($filter) as $file) {
        if (preg_match('/^codeception.*\.yml$/', $file->getFilename())) {
            $found[] = substr($file->getPathname(), strlen($root) + 1);
        }
    }
    sort($found);

    return $found;
}

function cc_mode_check(string $root, string $ns, string $shipped): int
{
    $findings = [];
    $passed = [];

    // 1. Namespace registration across the base file and every overlay.
    $configs = cc_config_files($root);
    $assignments = 0;
    foreach ($configs as $file) {
        $source = (string) file_get_contents($root . '/' . $file);
        if (!cc_parses($source)) {
            $findings[] = "{$file} does not parse";
        }
        foreach (cc_assignments($source) as $a) {
            $assignments++;
            $line = cc_line($source, $a['offset']);
            if (($a['items'][0] ?? null) !== $ns) {
                $value = (string) preg_replace(['/\[\s+/', '/,?\s*\]$/', '/\s+/'], ['[', ']', ' '], $a['rhs']);
                $findings[] = "{$file}:{$line} {$a['const']} = {$value} — " . ($a['list'] ? "{$ns} is not first" : "not '{$ns}'");
            }
        }
    }
    $passed[] = "config: {$assignments} namespace assignment(s) in " . count($configs) . ' file(s)';
    // 2. API Platform source directories.
    foreach (CC_API_PLATFORM as $file) {
        if (is_file($root . '/' . $file)) {
            $source = (string) file_get_contents($root . '/' . $file);
            if (cc_patch_api_platform($source, $ns, $shipped)['status'] !== 'ok') {
                $findings[] = "{$file}: sourceDirectories() lacks 'src/{$ns}'";
            }
            if (!cc_parses($source)) {
                $findings[] = "{$file} does not parse";
            }
        }
    }
    // 3. composer.json and the JSON files.
    $composer = json_decode((string) file_get_contents($root . '/composer.json'), true);
    if (!is_array($composer)) {
        $findings[] = 'composer.json does not parse';
    } else {
        if (($composer['autoload']['psr-4']["{$ns}\\"] ?? null) !== "src/{$ns}/") {
            $findings[] = "composer.json: no autoload psr-4 \"{$ns}\\\\\": \"src/{$ns}/\"";
        }
        if (($composer['autoload-dev']['psr-4']["{$ns}Test\\"] ?? null) !== "tests/{$ns}Test/") {
            $findings[] = "composer.json: no autoload-dev psr-4 \"{$ns}Test\\\\\": \"tests/{$ns}Test/\"";
        }
    }
    foreach (array_merge(['package.json'], array_map('basename', glob($root . '/tsconfig*.json') ?: [])) as $json) {
        if (is_file($root . '/' . $json)) {
            json_decode((string) file_get_contents($root . '/' . $json));
            if (json_last_error() !== JSON_ERROR_NONE) {
                $findings[] = "{$json} does not parse as JSON (" . json_last_error_msg() . ')';
            }
        }
    }
    // 4. Skeletons.
    foreach (array_merge(array_map(static fn (string $l): string => "src/{$ns}/{$l}", CC_SRC_LAYERS), array_map(static fn (string $l): string => "tests/{$ns}Test/{$l}", CC_TEST_LAYERS)) as $dir) {
        if (!is_dir($root . '/' . $dir)) {
            $findings[] = "no {$dir}/";
        }
    }
    // 5. Both trees in every codeception config; an include always has a module under it.
    $hasModule = (glob($root . "/tests/{$ns}Test/*/*/codeception.yml") ?: []) !== [];
    foreach (cc_codeception_configs($root) as $file) {
        $source = (string) file_get_contents($root . '/' . $file);
        $missing = [];
        foreach (["{$ns}Test/*/*", "{$shipped}Test/*/*"] as $include) {
            if (!str_contains($source, $include)) {
                $missing[] = "include {$include}";
            }
        }
        foreach (["src/{$ns}/*.php", "src/{$shipped}/*.php"] as $entry) {
            if (!str_contains($source, $entry)) {
                $missing[] = "whitelist {$entry}";
            }
        }
        if ($missing !== []) {
            $findings[] = "{$file}: no " . implode(', no ', $missing);
        }
        if (str_contains($source, "{$ns}Test/*/*") && !$hasModule) {
            $findings[] = "{$file}: includes {$ns}Test/*/* but no module codeception.yml exists under it — codecept stops for the whole project";
        }
    }
    // 6. The seed module.
    $seed = sprintf(CC_SEED_DIR, $ns);
    $seedConfig = is_file($root . "/{$seed}/codeception.yml") ? (string) file_get_contents($root . "/{$seed}/codeception.yml") : null;
    if ($seedConfig === null) {
        $findings[] = "no seed module {$seed}/codeception.yml";
    } else {
        if (preg_match('/^namespace:\s*' . preg_quote("{$ns}Test\\Shared\\Example", '/') . '\s*$/m', $seedConfig) !== 1) {
            $findings[] = "{$seed}/codeception.yml: namespace is not {$ns}Test\\Shared\\Example";
        }
        if (preg_match('/projectNamespaces:\s*\[\s*[\'"]' . $ns . '[\'"]\s*,\s*[\'"]' . preg_quote($shipped, '/') . '[\'"]\s*\]/', $seedConfig) !== 1) {
            $findings[] = "{$seed}/codeception.yml: LocatorHelper projectNamespaces is not ['{$ns}', '{$shipped}']";
        }
        foreach (['ExampleCest.php', 'ProjectNamespaceCest.php'] as $cest) {
            $path = $root . "/{$seed}/Example/{$cest}";
            if (!is_file($path)) {
                $findings[] = "no {$seed}/Example/{$cest}";
            } elseif (!cc_parses((string) file_get_contents($path))) {
                $findings[] = "{$seed}/Example/{$cest} does not parse";
            }
        }
    }
    // 7. Suites pinned to another namespace list; suites on the core store helper.
    $pinned = [];
    $coreHelper = [];
    $projectHelperUsed = false;
    foreach (cc_test_yml($root) as $file) {
        $source = (string) file_get_contents($root . '/' . $file);
        if (preg_match_all('/projectNamespaces:\s*\[([^\]]*)\]/', $source, $lists)) {
            foreach ($lists[1] as $list) {
                if (preg_match('/^\s*[\'"]' . $ns . '[\'"]/', $list) !== 1) {
                    $pinned[] = $file;
                    break;
                }
            }
        }
        if (str_contains($source, CC_CORE_STORE_HELPER)) {
            $coreHelper[] = $file;
        }
        $projectHelperUsed = $projectHelperUsed || str_contains($source, "\\{$shipped}Test\\Shared\\Store\\Helper\\StoreDependencyHelper");
    }
    if ($pinned !== []) {
        $findings[] = count($pinned) . " suite config(s) with a projectNamespaces list that does not start with '{$ns}' (e.g. " . $pinned[0] . ") — set ['{$ns}', '{$shipped}']";
    }
    if ($coreHelper !== []) {
        $findings[] = count($coreHelper) . ' suite config(s) on the core StoreDependencyHelper (e.g. ' . $coreHelper[0] . ') — create the project helper and repoint them';
    }
    $storeHelper = sprintf(CC_PROJECT_STORE_HELPER, $shipped);
    if ($projectHelperUsed && !is_file($root . '/' . $storeHelper)) {
        $findings[] = "suites enable \\{$shipped}Test\\Shared\\Store\\Helper\\StoreDependencyHelper but {$storeHelper} is absent";
    }
    // 8. test-autoload.php.
    $autoload = is_file($root . '/test-autoload.php') ? (string) file_get_contents($root . '/test-autoload.php') : null;
    if ($autoload !== null && !str_contains($autoload, "'{$ns}Test'")) {
        $findings[] = "test-autoload.php has no '{$ns}Test' branch";
    }
    // Info: files under tests/<Shipped>Test newer than composer.json (each must be a repointed suite or the store helper).
    $newer = [];
    $shippedTests = "tests/{$shipped}Test";
    if (is_dir($root . '/' . $shippedTests)) {
        $since = (int) filemtime($root . '/composer.json');
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/' . $shippedTests, FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->isFile() && $file->getMTime() > $since && !str_contains($file->getPathname(), '/_generated/') && !str_contains($file->getPathname(), '/_output/')) {
                $newer[] = substr($file->getPathname(), strlen($root) + 1);
            }
        }
    }

    $lines = [$findings === [] ? "check: {$ns} — no finding" : 'check: ' . count($findings) . " finding(s) for {$ns}"];
    foreach ($findings as $f) {
        $lines[] = "  {$f}";
    }
    $detail = array_merge($lines, array_map(static fn (string $p): string => "passed: {$p}", $passed));
    foreach ($pinned as $file) {
        $detail[] = "projectNamespaces does not start with '{$ns}': {$file}";
    }
    foreach ($coreHelper as $file) {
        $detail[] = "core StoreDependencyHelper enabled: {$file}";
    }
    foreach ($newer as $n) {
        $detail[] = "under {$shippedTests}, newer than composer.json (project-authored test code belongs in tests/{$ns}Test/): {$n}";
    }
    $path = cc_write_detail($root, 'check', $ns, $detail);
    if ($newer !== []) {
        $lines[] = count($newer) . " file(s) under {$shippedTests} newer than composer.json — listed in the detail file; each must be a repointed suite config or the store helper";
    }
    cc_print($lines, $path);

    return $findings === [] ? 0 : 1;
}

// --- main ------------------------------------------------------------------------------------------

/**
 * @param list<string> $argv
 */
function cc_main(array $argv): int
{
    $args = array_slice($argv, 1);
    if ($args === [] || array_intersect($args, ['--help', '-h', 'help']) !== []) {
        echo CC_HELP;

        return $args === [] ? 2 : 0;
    }
    $mode = array_shift($args);
    if (!in_array($mode, ['register', 'seed', 'check'], true)) {
        fwrite(STDERR, "Unknown mode {$mode}. Valid modes: register, seed, check. Run: php namespace.php --help\n");

        return 2;
    }
    $option = null;
    $plan = false;
    for ($i = 0, $n = count($args); $i < $n; $i++) {
        if ($args[$i] === '--namespace' && isset($args[$i + 1])) {
            $option = $args[++$i];
        } elseif ($args[$i] === '--plan' && $mode !== 'check') {
            $plan = true;
        } else {
            fwrite(STDERR, "Unknown argument {$args[$i]} for {$mode}. Valid flags: --namespace <Ns>; --plan (register and seed only). Run: php namespace.php --help\n");

            return 2;
        }
    }
    $root = (string) realpath((string) getcwd());
    if (!is_file($root . '/composer.json')) {
        fwrite(STDERR, "No composer.json in {$root}: run from the project root.\n");

        return 2;
    }
    $resolved = cc_namespace($root, $option);
    if ($resolved['skip'] !== null) {
        echo "namespace: keep-shipped — {$resolved['skip']}; nothing to do\n";

        return 0;
    }
    if ($resolved['ns'] === null) {
        fwrite(STDERR, (string) $resolved['error'] . "\n");

        return 2;
    }
    $shipped = cc_shipped($root, $resolved['ns']);
    if ($shipped === null && cc_shipped($root, '') === $resolved['ns']) {
        fwrite(STDERR, "namespace \"{$resolved['ns']}\" is the namespace the clone ships: set namespace mode keep-shipped instead\n");

        return 2;
    }
    $shipped ??= 'Pyz';

    return match ($mode) {
        'register' => cc_mode_register($root, $resolved['ns'], $shipped, $plan),
        'seed' => cc_mode_seed($root, $resolved['ns'], $shipped, $plan),
        'check' => cc_mode_check($root, $resolved['ns'], $shipped),
    };
}

if (realpath($argv[0] ?? '') === __FILE__) {
    exit(cc_main($argv));
}
